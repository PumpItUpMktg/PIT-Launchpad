<?php

namespace App\Publishing;

use App\ContentEngine\BlogQueue\BlogTargetQueue;
use App\ContentEngine\Questions\RefreshMarks;
use App\ContentEngine\Reconcile\PostTownTagger;
use App\Enums\AuditAction;
use App\Enums\ContentKind;
use App\Enums\ContentSource;
use App\Enums\ContentStatus;
use App\Enums\PageType;
use App\Enums\RedirectSource;
use App\Enums\SocialTrigger;
use App\Integrations\Wordpress\WordpressClientFactory;
use App\Integrations\Wordpress\WordpressException;
use App\Jobs\PingIndexNow;
use App\Jobs\PublishContent;
use App\Jobs\PublishRedirects;
use App\Jobs\SharePostSocially;
use App\Jobs\SuggestPostShare;
use App\Locations\LegacyRedirectAuditor;
use App\Models\Content;
use App\Models\Redirect;
use App\Models\Scopes\SiteScope;
use App\Models\Silo;
use App\Models\Site;
use App\PageBuilder\Validation\PublishEligibility;
use App\PageBuilder\Validation\ValidationResult;
use App\Publishing\Links\InboundLinkBooster;
use App\Security\Audit;
use App\Support\PublicUrl;
use Throwable;

/**
 * The publish entrypoint §6c's approve action calls. It drives the state machine
 * approved → rendering → publishing → published, with render_failed / publish_failed
 * as surfaced branches:
 *
 *  - honors the lock / locally-edited flag (skip, never clobber operator edits);
 *  - ensures every required image is rendered (a failed required image blocks);
 *  - assembles the consolidated meta-blob and upserts it to /content by ULID;
 *  - stores wp_post_id, flips to published, and fires §9's ContentPublished
 *    audit row (secret-free).
 *
 * §2 ends here — "pushed to WP / state recorded."
 */
class PublishContentService
{
    /**
     * The only statuses publish() will act on: approved (the normal entry) or
     * further along — the in-flight transitional states (a retry continues), the
     * retryable failures, and published (an idempotent re-push / refresh updates
     * the live page by ULID). A candidate / scored / drafted / needs_review /
     * in_review / rejected row is NEVER pushed. This is the single source of the
     * publishable set — LaunchOrchestrator filters on it too.
     *
     * @var list<ContentStatus>
     */
    public const PUBLISHABLE = [
        ContentStatus::Approved,
        ContentStatus::Rendering,
        ContentStatus::Publishing,
        ContentStatus::Published,
        ContentStatus::RenderFailed,
        ContentStatus::PublishFailed,
    ];

    public function __construct(
        private readonly RenderCoordinator $renders,
        private readonly MetaBlobAssembler $assembler,
        private readonly WordpressClientFactory $wordpress,
        private readonly Audit $audit,
        private readonly PublishEligibility $eligibility,
        private readonly PublishSiloService $silos,
        private readonly InboundLinkBooster $inboundLinks,
    ) {}

    public static function isPublishable(ContentStatus $status): bool
    {
        return in_array($status, self::PUBLISHABLE, true);
    }

    private function reasons(ValidationResult $result): string
    {
        return implode('; ', array_map(fn ($f) => $f->code->value, $result->failures));
    }

    public function publish(Content $content, ?string $actorId = null, ContentSource $source = ContentSource::Generated): PublishResult
    {
        // State guard (the desync fix): only publish from a publishable status. An
        // unreviewed row — candidate / scored / drafted / needs_review / in_review,
        // or a rejected one — must NEVER be pushed; a desynced dispatch on a
        // needs_review row published page 196. No-op WITHOUT mutating status, so the
        // row stays exactly where it is and the review flow is untouched.
        if (! self::isPublishable($content->status)) {
            return PublishResult::skipped(
                $content,
                'Content is '.$content->status->value.', not a publishable state; publish skipped.'
            );
        }

        // Operator-edit protection: never overwrite a locked / locally-edited page.
        if ($content->isPublishProtected()) {
            return $this->resolveSkip(
                $content,
                'Content is locked or locally edited in WordPress; publish skipped to protect operator edits.'
            );
        }

        // Publish-hold (location-integrity): a page whose owning Location is publish-held is drafted and
        // reviewed normally but never pushed — the hold defers publishing (and IndexNow discovery); it does
        // NOT unpublish what is already live. No status mutation (PublishResult::skipped is a pure no-op),
        // so the row stays approved and a later release re-publishes it. This is the convergent chokepoint
        // for all content push (every dispatcher funnels here) and the on-publish IndexNow ping (dispatched
        // below, so it never fires for a held page).
        if ($content->isPublishHeld()) {
            return PublishResult::skipped(
                $content,
                'Owning location is on publish-hold; publish deferred until the location is released.'
            );
        }

        // §3a review gate: a LOCATION page must know its market (fail closed) and
        // have ≥1 market-scoped/site-wide review; a service page publishes without
        // a review gate (its testimonial slot is conditional). A failing page is
        // parked in in_review by evaluateForPublish() — never pushed.
        if ($content->kind === ContentKind::Page) {
            $eligibility = $this->eligibility->evaluateForPublish($content);
            if ($eligibility->failed()) {
                return PublishResult::blocked($content, 'Publish eligibility failed: '.$this->reasons($eligibility));
            }
        }

        $content->forceFill(['status' => ContentStatus::Rendering])->save();

        $outcome = $this->renders->render($content);

        if ($outcome->isBlocked()) {
            $message = 'Required image(s) failed to render: '.implode(', ', $outcome->failedRequiredSlots);
            $content->forceFill([
                'status' => ContentStatus::RenderFailed,
                'last_publish_error' => $message,
            ])->save();

            return PublishResult::blocked($content, $message);
        }

        $content->forceFill(['status' => ContentStatus::Publishing])->save();

        // Ensure this content's silo exists as a WP category — with its REAL name — before the content
        // push. Otherwise the plugin lazily creates a "Silo {ulid}" placeholder category (a post that
        // publishes before /silo has run). Idempotent: only fires until the silo has a wp_category_id.
        $this->ensureSiloCategory($content);

        $site = Site::withoutGlobalScope(SiteScope::class)->findOrFail($content->site_id);
        $payload = $this->assembler->assemble($content, $outcome->jobs, $source);

        try {
            $response = $this->wordpress->forSite($site)->upsertContent($payload);
        } catch (WordpressException $e) {
            $content->forceFill([
                'status' => ContentStatus::PublishFailed,
                'last_publish_error' => $e->getMessage(),
            ])->save();

            return PublishResult::failed($content, $e->getMessage());
        }

        // The plugin upserts by ULID and reports a skip when the page is locked
        // in WordPress — honor it as a locally-edited signal, then resolve the
        // transitional status (the live page stays; never strand at publishing).
        if (! empty($response['skipped'])) {
            $content->forceFill(['locally_edited' => true])->save();

            return $this->resolveSkip($content, 'WordPress reports the page is locked; not overwritten.');
        }

        $wpPostId = (int) ($response['wp_post_id'] ?? 0);
        $firstPublish = $content->published_at === null;
        $content->forceFill([
            'wp_post_id' => $wpPostId,
            'status' => ContentStatus::Published,
            // First-publish date only: a repush is a MODIFICATION, not a new publish — preserve the
            // original so the dashboard's "Published" date / days-live / ordering don't reset to today
            // on every re-push. The repush recency is tracked by updated_at (the "Updated" column).
            'published_at' => $content->published_at ?? now(),
            'last_publish_error' => null,
        ])->save();

        $this->audit->log(AuditAction::ContentPublished, $content, $actorId, [
            'wp_post_id' => $wpPostId,
            'slug' => $content->slug,
        ]);

        // Longtail lane: any blog target this article consumed is now live — drafted → published.
        app(BlogTargetQueue::class)->markPublishedByArticle($content);

        // Legacy revival: a post regenerated from an old-site URL (meta.revived_from_url) 301s that
        // old URL to this new page now that it's live — equity moves to the specific successor.
        $this->writeRevivalRedirect($content);

        // Location page-drip: a newly-live TOWN page adds a link to its parent hub's "Areas we serve"
        // grid — but that grid is BAKED into the hub at publish time, so the hub would stay stale as
        // towns drip in. Re-publish the already-live parent hub so its town links stay complete.
        $this->republishParentHub($content);

        // A location page's legacy URLs (the bare town slug, and its old top-level slug for a page nested
        // under its hub) 301 to it from the moment it is live — create-only, pushed only when a row was
        // actually created, so the 400-page re-push never storms the redirect endpoint.
        $this->writeLocationLegacyRedirects($content);

        // A freshly-published POST auto-tags itself with the towns it names and repushes the live
        // location pages whose blog feed just changed — so the article lands on those pages without a
        // manual reconcile. No-op for a page, or a post that names no coverage town.
        $this->refreshLocationFeeds($content);

        // Faster indexing: link this newly-live POST from the strongest already-indexed pages in its own
        // silo (GSC-impression-ranked, natural anchors only). Never blocks the publish — the post is live.
        try {
            $this->inboundLinks->boost($content);
        } catch (Throwable $e) {
            report($e);
        }

        // Instant "please crawl" ping to Bing/Yandex/etc (IndexNow). Its own queued job, config-gated,
        // swallow-all — never affects this publish. Google doesn't participate (sitemap covers it).
        // Never for a page hidden from search (noindex): there is nothing to ask the engines to crawl.
        if (! $content->noindex && (bool) config('services.indexnow.enabled', true) && (bool) config('services.indexnow.ping_on_publish', true)) {
            PingIndexNow::dispatch($content->id);
        }

        // Social: a POST's first publish shares on its own (the approval that got it here is the approval);
        // a re-push carrying a question refresh goes to the re-share board as a suggestion for the operator.
        // Never for a page; never for a plain re-push.
        // A refreshed post's refresh is now LIVE: stamp the moment on its mark(s) — the crawl check and the
        // progress windows key off when Google could first see the change, not when the refresh hit review.
        if ($content->kind === ContentKind::Post) {
            RefreshMarks::stampRepublished($content);
        }

        if ($content->kind === ContentKind::Post && (bool) config('launchpad.social.enabled', true)) {
            $refreshed = is_array($content->meta['question_refresh'] ?? null) && isset($content->meta['question_refresh']['refreshed_at']);
            if ($firstPublish) {
                SharePostSocially::dispatch($content->id, SocialTrigger::PostPublished->value);
            } elseif ($refreshed) {
                $question = (string) ($content->meta['question_refresh']['question'] ?? '');
                SuggestPostShare::dispatch($content->id, SocialTrigger::PostRefreshed->value, $question !== '' ? "Refreshed to answer “{$question}”" : 'Refreshed for a search question');
            }
        }

        return PublishResult::published($content, $wpPostId);
    }

    /**
     * If this content was regenerated from old-site URLs (the legacy reviver stamped
     * meta.revived_from_urls — an old article plus its numbered duplicates), 301 every one of them to
     * this now-live post. Idempotent upsert on from_url; never self-redirects (from == to) and never
     * fires for ordinary content. The companion plugin serves them and §2 pushes them like any other
     * Redirect row. Also honors the legacy single-URL `revived_from_url` shape.
     */
    private function writeRevivalRedirect(Content $content): void
    {
        $meta = $content->meta ?? [];
        $froms = (array) ($meta['revived_from_urls'] ?? []);
        if (is_string($meta['revived_from_url'] ?? null)) {
            $froms[] = $meta['revived_from_url'];
        }
        if ($froms === []) {
            return;
        }

        $site = Site::withoutGlobalScopes()->find($content->site_id);
        if (! $site instanceof Site) {
            return;
        }

        $to = PublicUrl::forContent($site->domain_url, $content);
        if ($to === null) {
            return;
        }
        $toPath = $this->redirectPath($to);

        foreach ($froms as $from) {
            if (! is_string($from)) {
                continue;
            }
            $fromPath = $this->redirectPath($from);
            if ($fromPath === '' || $fromPath === $toPath) {
                continue; // nothing to redirect / would self-redirect
            }
            Redirect::withoutGlobalScopes()->updateOrCreate(
                ['site_id' => $site->id, 'from_url' => $fromPath],
                ['to_url' => $toPath, 'code' => 301, 'status' => 'active', 'source' => RedirectSource::Migration->value],
            );
        }
    }

    private function writeLocationLegacyRedirects(Content $content): void
    {
        if ($content->page_type !== PageType::Location) {
            return;
        }
        if (app(LegacyRedirectAuditor::class)->forPage($content->fresh() ?? $content) > 0) {
            PublishRedirects::dispatch((string) $content->site_id);
        }
    }

    /** Leading-slash path, trailing slash + query/fragment stripped, lowercased — the plugin's key form. */
    private function redirectPath(string $value): string
    {
        $parsed = parse_url(trim($value), PHP_URL_PATH);
        $path = is_string($parsed) ? $parsed : $value;
        $path = strtolower(trim($path, '/'));

        return $path === '' ? '' : '/'.$path;
    }

    /**
     * Re-publish a town page's parent location hub so its baked "Areas we serve" link grid picks up the
     * newly-live town. Fires only for a TOWN page — a location page nested under a hub (parent set,
     * no own location, no service pin, matching the hub grid's inclusion rule) — and only when the
     * parent hub is already published. The hub itself has its own location_id and no parent, so it
     * never re-triggers this: no loop. Idempotent by ULID (a re-push updates, never duplicates).
     */
    /**
     * Push the content's silo to WordPress as a category (its real name) if it hasn't been mapped yet.
     * Runs before the content push so the plugin never has to lazily invent a "Silo {ulid}" placeholder
     * category. Idempotent by the silo ULID; the /silo response fills wp_category_id, so this fires at
     * most once per silo. A non-silo page (silo_id null) or an already-mapped silo is a no-op. Any WP
     * error here is swallowed — a category-sync hiccup must never block the content publish itself
     * (the plugin's placeholder path still keeps the post categorized).
     */
    private function ensureSiloCategory(Content $content): void
    {
        if ($content->silo_id === null) {
            return;
        }

        $silo = Silo::withoutGlobalScope(SiteScope::class)
            ->where('id', $content->silo_id)
            ->whereNull('wp_category_id')
            ->first();

        if ($silo === null) {
            return;
        }

        try {
            $this->silos->publish($silo);
        } catch (WordpressException) {
            // Non-fatal: fall through to the content push; the silo can be synced later.
        }
    }

    private function republishParentHub(Content $town): void
    {
        if ($town->page_type !== PageType::Location
            || $town->parent_location_id === null
            || $town->location_id !== null
            || $town->primary_service_id !== null) {
            return;
        }

        $hub = Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $town->site_id)
            ->where('page_type', PageType::Location->value)
            ->where('location_id', $town->parent_location_id)
            ->where('status', ContentStatus::Published->value)
            ->whereNotNull('wp_post_id')
            ->first();

        if ($hub !== null) {
            PublishContent::dispatch($hub->id);
        }
    }

    /**
     * On a POST going live: auto-tag it with the coverage towns it names ({@see PostTownTagger}), then
     * repush the LIVE location pages whose local blog feed just changed — so the article appears on those
     * town/hub pages with no manual `reconcile-post-silos`. Matched on the location page's normalized town
     * (title minus a trailing ", ST"), which is the same key the feed reads. Repushes are queued +
     * idempotent by ULID; a page is a location page, never a post, so this never loops. No-op for a page
     * or a post that names no coverage town.
     */
    private function refreshLocationFeeds(Content $content): void
    {
        if ($content->kind !== ContentKind::Post) {
            return;
        }

        $changed = app(PostTownTagger::class)->tagPost($content);
        if ($changed === []) {
            return;
        }

        $changedSet = array_flip($changed);
        $pages = Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $content->site_id)
            ->where('kind', ContentKind::Page->value)
            ->where('page_type', PageType::Location->value)
            ->where('status', ContentStatus::Published->value)
            ->whereNotNull('wp_post_id')
            ->get(['id', 'title']);

        foreach ($pages as $page) {
            if (isset($changedSet[$this->townKey((string) $page->title)])) {
                PublishContent::dispatch($page->id);
            }
        }
    }

    /** Normalize a location page's town (drop a trailing ", ST", lower) — mirrors the tagger + feed key. */
    private function townKey(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/,\s*[A-Za-z]{2}\.?$/', '', trim($name))));
    }

    /**
     * Resolve a by-design skip: the live page is kept (push declined), so the row
     * returns to published rather than stranding in rendering/publishing — every
     * transitional state needs an exit for every outcome, not just success. The
     * skip reason is surfaced on last_publish_error (and carried in the result for
     * the UI notification); published_at is preserved if the page was already live.
     */
    private function resolveSkip(Content $content, string $message): PublishResult
    {
        $content->forceFill([
            'status' => ContentStatus::Published,
            'published_at' => $content->published_at ?? now(),
            'last_publish_error' => $message,
        ])->save();

        return PublishResult::skipped($content, $message);
    }
}
