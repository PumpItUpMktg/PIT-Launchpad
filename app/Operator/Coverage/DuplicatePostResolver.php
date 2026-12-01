<?php

namespace App\Operator\Coverage;

use App\Console\Commands\ResolveDuplicatePostsCommand;
use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Enums\RedirectSource;
use App\Models\Content;
use App\Models\Redirect;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use App\Publishing\DeleteFromWordpress;
use App\Publishing\PublishRedirectsService;
use App\Publishing\Redirects\ServingCheck;

/**
 * Resolves LIVE duplicate blog POSTS (the "…-what" / "…-what-2" pairs {@see DuplicatePostMetrics} surfaces)
 * by pointing the redundant one at the keeper with a 301 and removing it — the post-lane twin of
 * {@see LiveDuplicateResolver} (location pages). The SOURCE of the duplication is closed separately (the
 * near-dup gap in the funnel); this clears what already shipped.
 *
 * KEEPER — keep the EARNER (the page that holds the Search Console equity), NOT the elder:
 *   - Exactly one member carries the most impressions (> 0) → keep it, 301 the rest → it.
 *   - Every member has zero impressions → no equity either way, so slug quality decides: keep the single
 *     clean (non-numbered) slug, 301 the "-N" twin(s) → it.
 * A group the rule CANNOT settle is reported, NEVER resolved silently:
 *   - Two or more members tie at the top impression count (equal impressions, whatever their positions) —
 *     the earner is ambiguous, a human must choose (e.g. equal impressions but a better position on the
 *     "-N" twin, which the impression rule can't see). Reason `ambiguous-earner`.
 *   - Zero impressions with no single clean slug (all numbered) — no keeper the rule can name.
 *     Reason `no-clean-keeper`.
 *
 * The apply order is strict, because the loser's URL is indexed and a gap would 404 it (identical to
 * {@see LiveDuplicateResolver}): 1) write the Redirect row; 2) push it to WordPress; 3) VERIFY it is
 * serving (a live 3xx → the keeper); 4) only then remove the loser. Verification failure leaves the post
 * live and reports it. Report-only by planning; {@see ResolveDuplicatePostsCommand} writes nothing without
 * --execute. Retiring a loser that is ITSELF a redirect target repoints those redirects to the new keeper (no
 * two-hop chains; a redirect from the keeper to the loser would loop and is retired instead).
 */
final class DuplicatePostResolver
{
    public function __construct(
        private readonly DuplicatePostMetrics $metrics,
        private readonly PublishRedirectsService $publishRedirects,
        private readonly DeleteFromWordpress $deleteFromWordpress,
    ) {}

    /**
     * `$keep` is a per-group operator override: a list of content ids, at most one per group, each PINNING
     * that group's keeper (overriding the impression rule — this is how an `ambiguous-earner` group like a
     * tie is settled: the operator names the winner). Two ids landing in one group is an `override-conflict`
     * (reported, never resolved); an id in no group is ignored (surfaced by the command).
     *
     * @param  list<string>  $keep  content ids to pin as keepers (per group)
     * @return list<array{
     *   title: string, key: string, kind: string, signals: list<string>, resolvable: bool, reason: string,
     *   keeper: ?array{content_id:string, slug:string, path:string, url:?string, impressions:int},
     *   losers: list<array{content_id:string, slug:string, from:string, to:string, url:?string, impressions:int}>,
     *   members: list<array{content_id:string, slug:string, impressions:int, position:?float, numbered:bool}>
     * }>
     */
    public function plan(Site $site, int $days = 28, array $keep = [], bool $includeNear = false): array
    {
        $rows = [];
        foreach ($this->metrics->report($site, $days) as $group) {
            $members = $group['members'];
            $kind = $group['kind'];
            $signals = $group['signals'];
            $maxImpr = max(array_map(fn (array $m): int => $m['impressions'], $members));
            $topEarners = array_values(array_filter($members, fn (array $m): bool => $m['impressions'] === $maxImpr));

            // A per-group operator override wins over the rule; two overrides in one group can't be settled.
            $pinned = array_values(array_filter($members, fn (array $m): bool => in_array($m['content_id'], $keep, true)));
            [$keeperMember, $reason] = match (true) {
                // A near group this large is a chain, whatever the signals say — a human splits it.
                $group['oversized'] => [null, 'oversized near-duplicate group — split it by hand'],
                // A near-duplicate (different slugs, grouped by title / shared queries) is reported, never
                // resolved, until the operator opts in: a wrong merge deletes a real post.
                $kind !== 'slug' && ! $includeNear && count($pinned) !== 1 => [null, 'near-duplicate (pass --include-near, or pin with --keep)'],
                count($pinned) === 1 => [$pinned[0], 'operator-override'],
                count($pinned) > 1 => [null, 'override-conflict'],
                default => $this->selectKeeper($members, $maxImpr, $topEarners),
            };

            $memberView = array_map(fn (array $m): array => [
                'content_id' => $m['content_id'], 'slug' => $m['slug'],
                'impressions' => $m['impressions'], 'position' => $m['position'], 'numbered' => $m['numbered'],
            ], $members);

            if ($keeperMember === null) {
                $rows[] = [
                    'title' => $group['title'], 'key' => $group['key'], 'kind' => $kind, 'signals' => $signals, 'resolvable' => false, 'reason' => $reason,
                    'keeper' => null, 'losers' => [], 'members' => $memberView,
                ];

                continue;
            }

            $toPath = $this->normalizePath((string) $keeperMember['slug']);
            $losers = [];
            foreach ($members as $m) {
                if ($m['content_id'] === $keeperMember['content_id']) {
                    continue;
                }
                $losers[] = [
                    'content_id' => $m['content_id'], 'slug' => $m['slug'],
                    'from' => $this->normalizePath((string) $m['slug']), 'to' => $toPath,
                    'url' => $m['url'], 'impressions' => $m['impressions'],
                ];
            }

            $rows[] = [
                'title' => $group['title'], 'key' => $group['key'], 'kind' => $kind, 'signals' => $signals, 'resolvable' => true, 'reason' => $reason,
                'keeper' => [
                    'content_id' => $keeperMember['content_id'], 'slug' => $keeperMember['slug'],
                    'path' => $toPath, 'url' => $keeperMember['url'], 'impressions' => $keeperMember['impressions'],
                ],
                'losers' => $losers, 'members' => $memberView,
            ];
        }

        return $rows;
    }

    /**
     * The keeper rule. Returns [keeperMember|null, reason].
     *
     * @param  list<array<string, mixed>>  $members
     * @param  list<array<string, mixed>>  $topEarners
     * @return array{0: ?array<string, mixed>, 1: string}
     */
    private function selectKeeper(array $members, int $maxImpr, array $topEarners): array
    {
        if ($maxImpr > 0) {
            // A single top-earner keeps it; a tie at the top is the human's call (impressions can't break it).
            return count($topEarners) === 1 ? [$topEarners[0], 'earner'] : [null, 'ambiguous-earner'];
        }

        // Every member is at zero impressions — no equity either way, so slug quality decides.
        $clean = array_values(array_filter($members, fn (array $m): bool => ! $m['numbered']));

        return count($clean) === 1 ? [$clean[0], 'clean-slug'] : [null, 'no-clean-keeper'];
    }

    /**
     * Apply every resolvable group. Returns per-loser outcomes; a removal only ever follows a verified
     * redirect. Mirrors {@see LiveDuplicateResolver::apply()} — same verify-before-remove order.
     *
     * @param  list<string>  $keep  content ids to pin as keepers (per group), threaded to {@see plan()}
     * @return list<array{title:string, from:string, to:string, redirected:bool, verified:bool, removed:bool, repointed:int, note:string}>
     */
    public function apply(Site $site, int $days = 28, array $keep = [], bool $includeNear = false): array
    {
        return $this->applyPlan($site, $this->plan($site, $days, $keep, $includeNear));
    }

    /**
     * Plan an operator-NAMED set of pairs — `[from slug, to slug]`, the first 301s to the second — WITHOUT
     * detection: nothing the metrics would group is touched unless it is named here, and a named pair resolves
     * whatever the impressions say (the operator has already chosen the keeper, reason `operator-pair`). A
     * pair the data can't honour is reported, never guessed:
     *   - a slug that is not a LIVE post of this site (`from` or `to` unknown, unpublished, or a page);
     *   - `from` and `to` naming the same slug;
     *   - a keeper that is itself the loser of another pair in the same run (a chain: A→B→C is two hops,
     *     and removing B would strand A's redirect — name A→C instead).
     *
     * @param  list<array{0: string, 1: string}>  $pairs  [from slug, to slug]; a full URL or a leading slash is tolerated
     * @return list<array{
     *   title: string, key: string, kind: string, signals: list<string>, resolvable: bool, reason: string,
     *   keeper: ?array{content_id:string, slug:string, path:string, url:?string, impressions:int},
     *   losers: list<array{content_id:string, slug:string, from:string, to:string, url:?string, impressions:int}>,
     *   members: list<array{content_id:string, slug:string, impressions:int, position:?float, numbered:bool}>
     * }>
     */
    public function planPairs(Site $site, array $pairs, int $days = 28): array
    {
        $slugs = [];
        foreach ($pairs as [$from, $to]) {
            $slugs[] = $this->normalizeSlug($from);
            $slugs[] = $this->normalizeSlug($to);
        }
        $posts = Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $site->id)
            ->where('kind', ContentKind::Post->value)
            ->where('status', ContentStatus::Published->value)
            ->whereIn('slug', array_values(array_unique($slugs)))
            ->get(['id', 'site_id', 'title', 'slug', 'published_at', 'created_at']);
        $bySlug = $posts->keyBy(fn (Content $c): string => $this->normalizeSlug((string) $c->slug));

        /** @var array<string, array{content_id:string, title:string, slug:string, url:?string, numbered:bool, impressions:int, clicks:int, position:?float, index:string, published_at:?string, age_keeper:bool, top_impressions:bool}> $memberById */
        $memberById = [];
        foreach ($this->metrics->membersFor($site, $posts, $days) as $m) {
            $memberById[$m['content_id']] = $m;
        }
        $fromSlugs = array_map(fn (array $pair): string => $this->normalizeSlug($pair[0]), $pairs);

        $rows = [];
        foreach ($pairs as [$fromRaw, $toRaw]) {
            $from = $this->normalizeSlug($fromRaw);
            $to = $this->normalizeSlug($toRaw);
            /** @var ?Content $fromPost */
            $fromPost = $bySlug->get($from);
            /** @var ?Content $toPost */
            $toPost = $bySlug->get($to);

            $reason = match (true) {
                $from === $to => 'from and to name the same slug',
                $fromPost === null => "no live post at /{$from} (nothing to redirect)",
                $toPost === null => "no live post at /{$to} (the keeper must be live)",
                in_array($to, $fromSlugs, true) => "keeper /{$to} is itself redirected by another pair — a chain; point this pair at the final keeper",
                default => '',
            };

            $memberView = [];
            foreach ([$fromPost, $toPost] as $post) {
                if ($post !== null && isset($memberById[(string) $post->id])) {
                    $m = $memberById[(string) $post->id];
                    $memberView[] = [
                        'content_id' => $m['content_id'], 'slug' => $m['slug'],
                        'impressions' => $m['impressions'], 'position' => $m['position'], 'numbered' => $m['numbered'],
                    ];
                }
            }
            $title = $fromPost !== null ? (string) $fromPost->title : ($toPost !== null ? (string) $toPost->title : $from);
            $base = ['title' => $title, 'key' => "{$from}>{$to}", 'kind' => 'pair', 'signals' => ['operator pair'], 'members' => $memberView];

            if ($reason !== '' || $fromPost === null || $toPost === null || ! isset($memberById[(string) $fromPost->id], $memberById[(string) $toPost->id])) {
                $rows[] = $base + ['resolvable' => false, 'reason' => $reason !== '' ? $reason : 'pair could not be read', 'keeper' => null, 'losers' => []];

                continue;
            }

            $keeper = $memberById[(string) $toPost->id];
            $loser = $memberById[(string) $fromPost->id];
            $toPath = $this->normalizePath($keeper['slug']);
            $rows[] = $base + [
                'resolvable' => true, 'reason' => 'operator-pair',
                'keeper' => [
                    'content_id' => $keeper['content_id'], 'slug' => $keeper['slug'],
                    'path' => $toPath, 'url' => $keeper['url'], 'impressions' => $keeper['impressions'],
                ],
                'losers' => [[
                    'content_id' => $loser['content_id'], 'slug' => $loser['slug'],
                    'from' => $this->normalizePath($loser['slug']), 'to' => $toPath,
                    'url' => $loser['url'], 'impressions' => $loser['impressions'],
                ]],
            ];
        }

        return $rows;
    }

    /**
     * Apply an operator-named pair plan ({@see planPairs()}) — the same write → push → verify → remove order
     * as {@see apply()}; a pair that could not be planned is skipped, never guessed.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return list<array{title:string, from:string, to:string, redirected:bool, verified:bool, removed:bool, repointed:int, note:string}>
     */
    public function applyPairs(Site $site, array $pairs, int $days = 28): array
    {
        return $this->applyPlan($site, $this->planPairs($site, $pairs, $days));
    }

    /**
     * @param  list<array<string, mixed>>  $plan  rows from {@see plan()} or {@see planPairs()}
     * @return list<array{title:string, from:string, to:string, redirected:bool, verified:bool, removed:bool, repointed:int, note:string}>
     */
    private function applyPlan(Site $site, array $plan): array
    {
        $out = [];
        foreach ($plan as $group) {
            if (! $group['resolvable']) {
                continue;
            }

            foreach ($group['losers'] as $loser) {
                $result = ['title' => $group['title'], 'from' => $loser['from'], 'to' => $loser['to'], 'redirected' => false, 'verified' => false, 'removed' => false, 'repointed' => 0, 'note' => ''];

                // 1. Write the redirect row (idempotent by from_url).
                Redirect::withoutGlobalScope(SiteScope::class)->updateOrCreate(
                    ['site_id' => $site->id, 'from_url' => $loser['from']],
                    ['to_url' => $loser['to'], 'code' => 301, 'status' => 'active', 'source' => RedirectSource::Duplicate->value],
                );
                // 1b. Collapse chains: every redirect already aimed at the loser now aims at the keeper, so an
                //     earlier retirement (A → loser) never becomes two hops (A → loser → keeper). A redirect FROM
                //     the keeper TO the loser would now loop on itself — it is retired instead.
                [$repointed, $looped] = $this->repointIncoming($site, $loser['from'], $loser['to']);
                $result['repointed'] = $repointed;

                // 2. Push to WordPress (throws on a failed push — leaves the post untouched).
                try {
                    $this->publishRedirects->publish($site);
                    $result['redirected'] = true;
                } catch (\Throwable $e) {
                    $result['note'] = 'redirect push failed: '.$e->getMessage().' — post left live';
                    $out[] = $result;

                    continue;
                }

                // 3. Verify the redirect is actually serving BEFORE removing the post (no 404 gap).
                if (! $this->verifyServing($site, $loser['from'], $loser['to'])) {
                    $result['note'] = 'redirect not confirmed serving — post left live';
                    $out[] = $result;

                    continue;
                }
                $result['verified'] = true;

                // 4. Only now remove the loser post from WordPress + soft-delete it.
                $content = Content::withoutGlobalScope(SiteScope::class)->find($loser['content_id']);
                if ($content !== null) {
                    $this->deleteFromWordpress->delete($content);
                    $content->delete();
                    $result['removed'] = true;
                    $result['note'] = 'redirected + removed'
                        .($repointed > 0 ? " · {$repointed} chained redirect(s) repointed to the keeper" : '')
                        .($looped > 0 ? " · {$looped} looping redirect(s) retired" : '');
                }

                $out[] = $result;
            }
        }

        return $out;
    }

    /**
     * Repoint every ACTIVE redirect of the site whose target is `$loserPath` (as a path, with or without a
     * trailing slash, or as a full URL on the site's domain) to `$keeperPath`. A redirect whose FROM is the
     * keeper itself would loop once repointed and is retired (`inactive`) instead. Returns [repointed, looped].
     *
     * @return array{0: int, 1: int}
     */
    private function repointIncoming(Site $site, string $loserPath, string $keeperPath): array
    {
        $repointed = 0;
        $looped = 0;
        $rows = Redirect::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $site->id)
            ->where('status', 'active')
            ->where('from_url', '!=', $loserPath)
            ->get();
        foreach ($rows as $row) {
            if ($this->normalizePath((string) parse_url((string) $row->to_url, PHP_URL_PATH)) !== $loserPath) {
                continue;
            }
            if ($this->normalizePath((string) parse_url((string) $row->from_url, PHP_URL_PATH)) === $keeperPath) {
                $row->forceFill(['status' => 'inactive'])->save();
                $looped++;

                continue;
            }
            $row->forceFill(['to_url' => $keeperPath])->save();
            $repointed++;
        }

        return [$repointed, $looped];
    }

    /** The shared origin-verified serving check ({@see ServingCheck}) — identical for every resolver. */
    private function verifyServing(Site $site, string $fromPath, string $toPath): bool
    {
        return app(ServingCheck::class)->confirms($site, $fromPath, $toPath);
    }

    /** A slug as the operator typed it — a full URL or a leading / trailing slash tolerated — to the stored form. */
    private function normalizeSlug(string $slug): string
    {
        $path = (string) preg_replace('#^\s*https?://[^/\s]+#i', '', $slug);

        return mb_strtolower(trim($path, " \t/"));
    }

    /** Canonical path key: leading slash, no trailing slash, lowercased. */
    private function normalizePath(?string $path): string
    {
        return mb_strtolower('/'.trim((string) $path, '/'));
    }
}
