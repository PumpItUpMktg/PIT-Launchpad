<?php

namespace App\Models;

use App\ContentEngine\Drafting\DraftFailure;
use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Enums\DraftTrigger;
use App\Enums\IntakeType;
use App\Enums\PageType;
use App\Enums\StandardPageType;
use App\Geo\GeoGapBridge;
use App\Models\Concerns\BelongsToSite;
use App\Models\Scopes\ActiveLocationScope;
use App\Models\Scopes\SiteScope;
use App\Observers\ContentObserver;
use Database\Factories\ContentFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property ContentStatus $status
 * @property ContentKind $kind
 * @property PageType|null $page_type
 * @property StandardPageType|null $standard_type
 * @property DraftTrigger|null $draft_trigger
 * @property bool $locked
 * @property bool $locally_edited
 * @property bool $noindex hidden from search engines (robots noindex + out of the sitemap); the page stays live. Set by launchpad:noindex-posts, read by MetaBlobAssembler on every push
 * @property Carbon|null $noindexed_at
 * @property string|null $noindex_reason
 * @property string|null $parent_location_id the physical Location serving this TOWN page (Live board grouping; distinct from location_id)
 * @property string|null $geo_id census GEOID (place-7 / cousub-10) a TOWN page belongs to — the shared key with coverage_areas.geo_id / JobCity.place_geoid; null until anchored (launchpad:anchor-town-pages)
 * @property string|null $parent_content_id the parent hub landing Content this page nests under (URL nesting; distinct from parent_location_id)
 * @property bool $nav_featured operator-pinned into the header main menu
 * @property int|null $nav_order manual sort within the header menu (ascending, nulls last)
 * @property string|null $nav_label header-only short menu label (hub terms stripped); null = use the title
 * @property bool $nav_label_confirmed true once an operator set nav_label — the deriver won't re-seed over it
 * @property IntakeType|null $intake_type
 * @property int|null $wp_post_id
 * @property string|null $near_dup_of_content_id
 * @property string|null $primary_service_id
 * @property string|null $last_publish_error
 * @property Carbon|null $published_at
 * @property Carbon|null $indexnow_submitted_at
 * @property array<string, mixed>|null $meta
 * @property array<string, mixed>|null $slot_payload
 * @property array<string, mixed>|null $schema_payload
 * @property array<string, mixed>|null $verification
 */
#[ObservedBy([ContentObserver::class])]
class Content extends Model
{
    /** @use HasFactory<ContentFactory> */
    use BelongsToSite, HasFactory, HasUlids, SoftDeletes;

    protected $guarded = [];

    /**
     * Whether a re-publish must NOT overwrite the live page — the operator
     * locked it, or the plugin reported it edited directly in WordPress.
     */
    public function isPublishProtected(): bool
    {
        return $this->locked || $this->locally_edited;
    }

    /**
     * Whether a real draft has been produced. A post needs body HTML; a page
     * needs filled kit slots. A candidate whose status was flipped without a
     * persisted draft (the silent-failure case) is NOT drafted — it must never
     * approve or publish (it would push an empty post to WordPress).
     */
    public function hasDraft(): bool
    {
        if ($this->kind === ContentKind::Page) {
            return is_array($this->slot_payload) && $this->slot_payload !== [];
        }

        return is_string($this->body) && trim($this->body) !== '';
    }

    /**
     * A HUB page that will render thin/empty until it (or its silo) is generated. Two independent
     * causes, both surfaced under one "needs generation" signal:
     *   1. the hub's own body was never drafted (`!hasDraft()`) — its intro/why/FAQ slots are empty,
     *      so the page is a bare shell. Enriching a §1 Service does NOT fix this — a hub's body is
     *      drafted, not derived from Service enrichment; only generating the hub fills it.
     *   2. the hub has zero materialized spoke pages in its silo — the "The services" internal-link
     *      grid resolves to nothing and drops entirely, so the hub can't route to its children.
     * Only hubs qualify; every other page type returns false (spokes have their own build-state).
     */
    public function needsGeneration(): bool
    {
        if ($this->page_type !== PageType::Hub) {
            return false;
        }

        if (! $this->hasDraft()) {
            return true;
        }

        return $this->siloSpokeCount() === 0;
    }

    /**
     * The count of materialized spoke pages this hub could link to — the same shape the assembler's
     * services grid resolves from (same silo, service page-type, slug assigned). Drops the SiteScope
     * so it is correct in any operator/cross-tenant context.
     */
    public function siloSpokeCount(): int
    {
        if ($this->silo_id === null) {
            return 0;
        }

        return static::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $this->site_id)
            ->where('silo_id', $this->silo_id)
            ->where('kind', ContentKind::Page->value)
            ->where('page_type', PageType::Service->value)
            ->whereNotNull('slug')
            ->count();
    }

    /** The persisted last-draft failure reason (the silent-failure marker), if any. */
    public function draftError(): ?string
    {
        $error = $this->meta['draft_error'] ?? null;

        return is_string($error) && $error !== '' ? $error : null;
    }

    /**
     * The generation-state machine for the surfaces (single source of truth):
     * `drafted` (has body/slots) → `failed` (a recorded draft error) →
     * `generating` (a queued GeneratePost job is in flight) → `awaiting`.
     */
    public function generationState(): string
    {
        if ($this->hasDraft()) {
            return 'drafted';
        }

        if ($this->draftError() !== null) {
            return 'failed';
        }

        return ($this->meta['generating_at'] ?? null) !== null ? 'generating' : 'awaiting';
    }

    /** Whether a queued GeneratePost job is in flight for this row. */
    public function isGenerating(): bool
    {
        return $this->generationState() === 'generating';
    }

    /**
     * The operator-facing build-out label (the locked §1 vocabulary). Nothing reads "published"
     * until a page is genuinely on WordPress: a materialized-but-empty page is "Ready to generate",
     * an accepted-but-unpushed page is "Approved · ready to publish". Single source of truth for
     * the state badge across the overview, the pages list, and Grow.
     */
    public function buildStateLabel(): string
    {
        return match ($this->generationState()) {
            'generating' => 'Generating…',
            'failed' => 'Generation failed',
            'drafted' => match ($this->status) {
                ContentStatus::Approved => 'Approved · ready to publish',
                ContentStatus::Published => 'Published',
                ContentStatus::Rendering, ContentStatus::Publishing => 'Publishing…',
                ContentStatus::RenderFailed, ContentStatus::PublishFailed => 'Publish failed',
                default => 'Draft ready for review',
            },
            // Awaiting / planned (materialized, no content). A scheduled PAGE build reads "Planned"
            // (the locked candidate→planned display, in step with {@see \App\Support\Ui\StateChip});
            // any other awaiting row keeps the action-oriented "Ready to generate".
            default => $this->status === ContentStatus::Candidate && $this->kind === ContentKind::Page
                ? 'Planned'
                : 'Ready to generate',
        };
    }

    /**
     * Stamp the row "generating" (clearing any prior failure marker so a re-run
     * doesn't read as failed while it works). Set before dispatch so the UI
     * reflects it immediately.
     */
    public function markGenerating(): void
    {
        $meta = $this->meta ?? [];
        $meta['generating_at'] = now()->toIso8601String();
        unset($meta['draft_error'], $meta['draft_failure'], $meta['draft_failed_at']);

        $this->forceFill(['meta' => $meta])->save();
    }

    /**
     * Record a draft failure: stamp the human one-liner (`draft_error`, read by
     * the queue indicator) + the structured cause (`draft_failure`) AND clear the
     * generating marker — in ONE write, so a row is never simultaneously
     * "generating" and "failed" (the marker-ordering invariant). The single
     * failure-marker writer: the draft guard and a dead job's `failed()` hook both
     * route through it. A later successful draft rebuilds `meta` wholesale.
     */
    public function recordDraftFailure(DraftFailure $failure): void
    {
        $meta = $this->meta ?? [];
        $meta['draft_error'] = $failure->summary();
        $meta['draft_failure'] = $failure->toArray();
        $meta['draft_failed_at'] = now()->toIso8601String();
        unset($meta['generating_at']);

        $this->forceFill(['meta' => $meta])->save();
    }

    /**
     * Whether an approved post has been RELEASED from the operator's Approved (preview) queue to
     * the Publish queue. The two-gate split (Option B): approve parks a draft at `Approved` for
     * operator QA on the Approved page; releasing it (an explicit "Send to Publish") is what surfaces
     * it on the push-only Publish page. A `meta` flag (not a status) so it never disturbs the
     * ContentStatus state machine the publish pipeline drives.
     */
    public function isReleasedToPublish(): bool
    {
        return ($this->meta['released_to_publish_at'] ?? null) !== null;
    }

    /** Release an approved post to the Publish queue (operator "Send to Publish"). Idempotent. */
    public function releaseToPublish(): void
    {
        $meta = $this->meta ?? [];
        $meta['released_to_publish_at'] = now()->toIso8601String();

        $this->forceFill(['meta' => $meta])->save();
    }

    /** Pull a released post back to the Approved (preview) queue. Idempotent. */
    public function returnToApproved(): void
    {
        $meta = $this->meta ?? [];
        unset($meta['released_to_publish_at']);

        $this->forceFill(['meta' => $meta])->save();
    }

    /** @return BelongsTo<Silo, $this> */
    public function silo(): BelongsTo
    {
        return $this->belongsTo(Silo::class);
    }

    /** @return BelongsTo<Market, $this> The market a location page targets (reviews.market gate). */
    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }

    /**
     * Publish-hold (location-integrity): true when this page's owning physical Location is on publish-hold.
     * A page is owned by its own Location (a hub, `location_id`) or by its parent hub's Location (a town,
     * `parent_location_id`); a non-location page (service / post) has neither and is never held. Resolved
     * with the tenant + active-location scopes dropped so a held location still resolves regardless of the
     * request context (the publish job loads content unscoped). This is the single predicate the publish
     * gate and the IndexNow announce paths both consult.
     */
    public function isPublishHeld(): bool
    {
        $ids = array_values(array_filter([$this->location_id, $this->parent_location_id]));
        if ($ids === []) {
            return false;
        }

        return Location::withoutGlobalScope(ActiveLocationScope::class)
            ->withoutGlobalScope(SiteScope::class)
            ->whereIn('id', $ids)
            ->where('publish_held', true)
            ->exists();
    }

    /**
     * Exclude pages whose owning Location (own hub `location_id`, or parent hub `parent_location_id`) is on
     * publish-hold — so the IndexNow announce paths never announce a held location's URL. NULL-safe: a page
     * with no location pin (a service page / post) is kept.
     *
     * @param  Builder<Content>  $query
     * @return Builder<Content>
     */
    public function scopeWhereNotPublishHeld(Builder $query): Builder
    {
        $held = Location::withoutGlobalScope(ActiveLocationScope::class)
            ->withoutGlobalScope(SiteScope::class)
            ->where('publish_held', true)
            ->pluck('id')
            ->all();

        if ($held === []) {
            return $query;
        }

        return $query
            ->where(fn (Builder $q) => $q->whereNull('location_id')->orWhereNotIn('location_id', $held))
            ->where(fn (Builder $q) => $q->whereNull('parent_location_id')->orWhereNotIn('parent_location_id', $held));
    }

    /**
     * The page's OWN service — the specific §1 Service a service page is about, so grounding scopes
     * to its subject rather than every sibling in the silo. FK is not DB-enforced (additive ALTER;
     * §1 deferred-FK pattern); resolved at the model level.
     *
     * @return BelongsTo<Service, $this>
     */
    public function primaryService(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'primary_service_id');
    }

    /** @return BelongsTo<Source, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    /** @return BelongsTo<Keyword, $this> */
    public function targetKeyword(): BelongsTo
    {
        return $this->belongsTo(Keyword::class, 'target_keyword_id');
    }

    /** @return BelongsTo<WireframeKit, $this> */
    public function wireframeKit(): BelongsTo
    {
        return $this->belongsTo(WireframeKit::class);
    }

    /**
     * The relevance-time matched silo for a reactive candidate. FK is not
     * DB-enforced (additive ALTER); resolved at the model level.
     *
     * @return BelongsTo<Silo, $this>
     */
    public function matchedSilo(): BelongsTo
    {
        return $this->belongsTo(Silo::class, 'matched_silo_id');
    }

    /**
     * The existing content this draft was flagged a near-duplicate of (§6a).
     * FK is not DB-enforced (additive ALTER; §1 deferred-FK pattern).
     *
     * @return BelongsTo<Content, $this>
     */
    public function nearDupOf(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'near_dup_of_content_id');
    }

    /**
     * The hub landing page this page nests under (a town page → its location hub, e.g.
     * /montclair/springfield). FK is not DB-enforced (additive ALTER; §1 deferred-FK pattern) —
     * the nested slug + WP post_parent are built from it.
     *
     * @return BelongsTo<Content, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'parent_content_id');
    }

    /** @return HasMany<RefreshEvent, $this> */
    public function refreshEvents(): HasMany
    {
        return $this->hasMany(RefreshEvent::class);
    }

    /**
     * The content this draft refreshes (re-draft in place). FK is not
     * DB-enforced (additive ALTER; matches the §1 deferred-FK pattern).
     *
     * @return BelongsTo<Content, $this>
     */
    public function refreshOf(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'refresh_of_content_id');
    }

    /** @return HasMany<ContentVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(ContentVersion::class);
    }

    /** @return HasOne<SerpSnapshot, $this> */
    public function serpSnapshot(): HasOne
    {
        return $this->hasOne(SerpSnapshot::class);
    }

    /** @return HasMany<RenderJob, $this> */
    public function renderJobs(): HasMany
    {
        return $this->hasMany(RenderJob::class);
    }

    /** @return BelongsToMany<MediaAsset, $this> */
    public function media(): BelongsToMany
    {
        return $this->belongsToMany(MediaAsset::class, 'content_media');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => ContentKind::class,
            'page_type' => PageType::class,
            'standard_type' => StandardPageType::class,
            'intake_type' => IntakeType::class,
            'status' => ContentStatus::class,
            'meta' => 'array',
            'schema_payload' => 'array',
            'slot_payload' => 'array',
            'voice_profile_version' => 'integer',
            'wireframe_kit_version' => 'integer',
            'wp_post_id' => 'integer',
            'version' => 'integer',
            'published_at' => 'datetime',
            'indexnow_submitted_at' => 'datetime',
            'relevance_score' => 'decimal:4',
            'local_relevance' => 'boolean',
            'draft_trigger' => DraftTrigger::class,
            'verification' => 'array',
            'last_refreshed_at' => 'datetime',
            'refresh_count' => 'integer',
            'locked' => 'boolean',
            'locally_edited' => 'boolean',
            'noindex' => 'boolean',
            'noindexed_at' => 'datetime',
            'nav_featured' => 'boolean',
            'nav_order' => 'integer',
            'nav_label_confirmed' => 'boolean',
        ];
    }

    /**
     * The GEO growth-loop lane (`draft_lane`) — content materialized from an absent AI-search gap by
     * {@see GeoGapBridge}. Its review home is the AI section, so the blog/page queues filter it out;
     * because SQL `draft_lane != 'geo'` drops NULLs, the exclusion must OR in `whereNull('draft_lane')`.
     */
    public const GEO_LANE = 'geo';
}
