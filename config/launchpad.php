<?php

use App\Local\Grounding\AirQualityProvider;
use App\Local\Grounding\CensusAcsProvider;
use App\Local\Grounding\ClimateNormalsProvider;
use App\Local\Grounding\GoogleElevationProvider;
use App\Local\Grounding\HumidityProvider;
use App\Local\Grounding\PollenProvider;
use App\Local\Grounding\WaterProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Platform super-users (god mode across every panel)
    |--------------------------------------------------------------------------
    |
    | Emails that get EVERY capability and access to EVERY panel — the operator
    | console AND the white-labeled client portal (with an all-clients switcher).
    | The platform owner's account, independent of the stored role, so it survives
    | any permission change. Comma-separated in LAUNCHPAD_SUPER_USERS.
    */
    'super_users' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('LAUNCHPAD_SUPER_USERS', 'pumpitupmktg@gmail.com')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Client-dashboard metric sync queue
    |--------------------------------------------------------------------------
    |
    | The SyncSiteMetrics jobs (GSC / index / DataForSEO) default to a queue PER
    | provider (metrics:gsc, metrics:index, metrics:dataforseo) so a slow provider
    | can't starve a fast one at scale. That needs a worker consuming those queues.
    |
    | For a single-worker deployment, set LAUNCHPAD_METRICS_QUEUE=default and every
    | metric sync rides the normal `default` queue your standing worker already
    | processes — no per-queue worker configuration required. Leave it unset to keep
    | the per-provider isolation.
    */
    'metrics' => [
        'queue' => env('LAUNCHPAD_METRICS_QUEUE'),

        // Per-run wall-clock budget for the index sync's LIVE URL-Inspection calls (one Google call per
        // URL). A large site can't inspect every URL inside a job timeout, so each run inspects live until
        // this budget is spent, then uses cached verdicts — repeated daily runs + the inspector cache fill
        // coverage over days. Kept well under the queue retry_after / job timeout.
        'index_budget_seconds' => (float) env('LAUNCHPAD_INDEX_BUDGET_SECONDS', 240),

        // The Refresh-button rollup window (days). The one-time ~16-month history is loaded by
        // launchpad:backfill-gsc; the on-demand button only needs to refresh recent data, so it rolls up
        // this trailing window — keeping each chained step small and well inside its job timeout.
        'refresh_window_days' => (int) env('LAUNCHPAD_METRICS_REFRESH_DAYS', 90),
    ],

    'indexing' => [
        // Whether the index sync also inspects the URLs Google has shown that Launchpad did NOT publish
        // (legacy posts, numbered twins, WP archives — App\Operator\Coverage\DiscoveredUrls, built from the
        // search-analytics series since Google exposes no API for its known-URL list). On, the Indexing
        // board's "All known pages" panel is Google's verdict on real legacy URLs — the figure a client sees
        // on Search Console's Pages screen; off, the panel says it is off rather than mirror the sitemap.
        // Costs URL-Inspection quota: legacy URLs are inspected AFTER every submitted page on each run.
        'all_known_capture' => (bool) env('LAUNCHPAD_ALL_KNOWN_CAPTURE', true),

        // The Indexing board's watchlist: every published page until it is indexed, then a few more days
        // as a green "landed" row before it falls off. Days after the index date a page stays listed.
        'watch_days' => (int) env('LAUNCHPAD_INDEX_WATCH_DAYS', 5),

        // A page Google CRAWLED and declined is a rework candidate after this many days (a rewrite is never
        // the lever for a page Google has not fetched). The three-way check: a near-duplicate post is merged,
        // an off-topic post dropped, everything else — and every town page, always — reworked with the index brief.
        'rework_days' => (int) env('LAUNCHPAD_INDEX_REWORK_DAYS', 30),
        // Title-word overlap at/above which two published posts are near-duplicates (the merge verdict).
        'duplicate_overlap' => (float) env('LAUNCHPAD_INDEX_DUPLICATE_OVERLAP', 0.6),
        // A post's ingest relevance below this is off-topic for the site (the drop verdict).
        'off_topic_relevance' => (float) env('LAUNCHPAD_INDEX_OFF_TOPIC_RELEVANCE', 0.4),
        // A published page still not indexed after this many days is "stuck" — the count the operator acts on.
        // Under this a discovered page is simply waiting (Google often takes two to three weeks on a small
        // crawl budget); from here the operator acts. The timeline below says what the action is.
        'stuck_days' => (int) env('LAUNCHPAD_INDEX_STUCK_DAYS', 30),
        // The 30 / 60 / 90-day timeline for a page Google has NOT crawled (discovered, or never met):
        //   < decide_days  → ask: link it from a ranking page, resubmit the sitemap, request indexing by hand;
        //   < budget_days  → decide: keep it with a stronger inbound link, or fold a small town into its hub;
        //   ≥ budget_days  → budget: Google has judged the site's crawl budget, not this page — fewer, better
        //                    pages first (prune off-topic posts, rework thin ones), then this page gets its turn.
        // A crawled-and-declined page follows the rework window instead (rework_days).
        'timeline' => [
            'decide_days' => (int) env('LAUNCHPAD_INDEX_DECIDE_DAYS', 60),
            'budget_days' => (int) env('LAUNCHPAD_INDEX_BUDGET_DAYS', 90),
        ],
        // "Request today": Google has no API to request indexing for an ordinary page — the operator presses
        // Request indexing in Search Console, about `quota_per_day` a day per property. The board lists the
        // `limit` most valuable not-crawled pages waiting `after_days`+, skipping any requested within
        // `cooldown_days`, each with its inspect link; "Requested" stamps the page so it rotates off.
        'request' => [
            'limit' => (int) env('LAUNCHPAD_INDEX_REQUEST_LIMIT', 10),
            'quota_per_day' => (int) env('LAUNCHPAD_INDEX_REQUEST_QUOTA', 10),
            'after_days' => (int) env('LAUNCHPAD_INDEX_REQUEST_AFTER_DAYS', 14),
            'cooldown_days' => (int) env('LAUNCHPAD_INDEX_REQUEST_COOLDOWN_DAYS', 14),
        ],

        // Hosts Google will never index: the build/staging domains a site lives on before its real one.
        // A site whose domain matches one of these is told so on the Indexing board rather than left
        // "waiting on Google" for data that cannot come.
        'test_domain_suffixes' => ['flywp.xyz', '.test', '.local', 'localhost'],
    ],

    'geo' => [
        // AI-search visibility (GEO) audit. Each active prompt is one web-search answer + a Haiku judge,
        // so a run measures prompts until this wall-clock budget is spent; the weekly sweep + a per-prompt
        // freshness window fill coverage over time (mirrors the vitals/index audits).
        'budget_seconds' => (float) env('LAUNCHPAD_GEO_BUDGET_SECONDS', 240),
        'freshness_days' => (int) env('LAUNCHPAD_GEO_FRESHNESS_DAYS', 6),

        // Plausible US service-area bounding box (CONUS + AK + HI + PR). A market coordinate outside it is
        // corruption, not a real market — the intake guard drops such a pair to null rather than let it
        // centre a local grid over open ocean (a South-Pacific -29.6,-175.4 pair did exactly that). Tunable
        // if the footprint ever extends beyond the US. See App\Support\GeoBounds.
        'service_area_bounds' => [
            'lat_min' => (float) env('LAUNCHPAD_GEO_LAT_MIN', 17.0),
            'lat_max' => (float) env('LAUNCHPAD_GEO_LAT_MAX', 72.0),
            'lng_min' => (float) env('LAUNCHPAD_GEO_LNG_MIN', -180.0),
            'lng_max' => (float) env('LAUNCHPAD_GEO_LNG_MAX', -64.0),
        ],

        // Auto-seed bounding — geo prompts multiply fast (services × towns × intents × engines × cadence),
        // so cap the town fan-out (biggest published towns first) and the total prompts seeded per tenant.
        'seed' => [
            'max_towns' => (int) env('LAUNCHPAD_GEO_SEED_MAX_TOWNS', 40),
            'max_prompts' => (int) env('LAUNCHPAD_GEO_SEED_MAX_PROMPTS', 60),
        ],

        // Assisted weakness top-ups — one Claude call per absent gap, so cap the gaps addressed, variants
        // per gap, and total prompts added per run.
        'topup' => [
            'max_gaps' => (int) env('LAUNCHPAD_GEO_TOPUP_MAX_GAPS', 8),
            'max_variants_per_gap' => (int) env('LAUNCHPAD_GEO_TOPUP_MAX_VARIANTS', 2),
            'max_prompts' => (int) env('LAUNCHPAD_GEO_TOPUP_MAX_PROMPTS', 20),
        ],

        // Check activity log — one row per (prompt × engine) step so the operator can see what the engine
        // is doing; append-only, pruned past this retention window so the table doesn't grow unbounded.
        'events' => [
            'retention_days' => (int) env('LAUNCHPAD_GEO_EVENTS_RETENTION_DAYS', 7),
        ],

        // Gap → content bridge bounding — an absent gap (a prompt no engine cites) becomes ONE directed
        // content candidate that flows through the normal §6 review → publish path and gets re-measured on
        // the next GEO check. Cap how many gaps are bridged per run (priority-market first); idempotent by
        // external_id, so re-running only fills what's newly gone absent.
        'bridge' => [
            'max_gaps' => (int) env('LAUNCHPAD_GEO_BRIDGE_MAX_GAPS', 8),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Data cadence — expected refresh interval per dataset (DAYS)
    |--------------------------------------------------------------------------
    | The single source the freshness stamps read (via App\Support\Cadence) so a
    | panel's "as of {date}" escalation uses the REAL cadence, not a per-surface
    | number. These match the scheduled work in routes/console.php:
    |   - gsc / index — DAILY (free / already-daily, budget-capped)
    |   - geo — WEEKLY (DataForSEO bills per task; geo doesn't move enough daily)
    | SERP positions are intentionally NOT listed here — their interval is the §5
    | tracking gate (content_engine.pipeline.tracking_cadence_days), read directly
    | by App\Support\Cadence so the two can never drift.
    */
    'cadence' => [
        'gsc' => (float) env('LAUNCHPAD_CADENCE_GSC_DAYS', 1),
        'index' => (float) env('LAUNCHPAD_CADENCE_INDEX_DAYS', 1),
        'geo' => (float) env('LAUNCHPAD_CADENCE_GEO_DAYS', 7),
    ],

    'vitals' => [
        // Core Web Vitals (PageSpeed Insights) audit. Each URL is one PSI call (~seconds), so a run
        // measures until this wall-clock budget is spent, then leaves the rest for the next run — the
        // weekly sweep + the freshness window fill coverage over time without burning quota.
        'budget_seconds' => (float) env('LAUNCHPAD_VITALS_BUDGET_SECONDS', 240),
        // A URL measured within this many days is skipped (its stored reading is still fresh).
        'freshness_days' => (int) env('LAUNCHPAD_VITALS_FRESHNESS_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tiered town rollout — the tier gate (advisory)
    |--------------------------------------------------------------------------
    |
    | Towns build tier-by-tier within a market (major → large → medium → small →
    | ungrouped). A tier is buildable once the tier ABOVE it clears an indexing
    | threshold — build the largest tier, get it indexed, then let its links pull
    | the next tier into the index faster. Advisory: the drip honors the gate, but
    | an operator can still override by selecting a town by hand.
    |
    | `indexed_pct`: fraction of the tier-above's built pages that must be indexed
    |   (0.80 = 80%; a single stubborn page must not hold a tier hostage).
    | `stale_days`: time-based escape — if the last page in the tier above was
    |   submitted this many days ago, the tier below unlocks regardless of index %.
    | Whichever comes first. Per-tenant overrides live in the `sites.tier_gate` JSON
    | column (see Site::tierGate()).
    */
    'tier_gate' => [
        'indexed_pct' => (float) env('LAUNCHPAD_TIER_INDEXED_PCT', 0.80),
        'stale_days' => (int) env('LAUNCHPAD_TIER_STALE_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Publish drip
    |--------------------------------------------------------------------------
    | First-time publishes don't all go live at once. With the drip on, "Publish"
    | queues the page and the drip releases `batch` pages at a time: a new page
    | goes out only when fewer than `batch` recently published pages are still
    | waiting for Google to index them. A page waiting longer than `stale_days`
    | stops counting (the Indexing board owns it), so one stubborn page never
    | blocks the queue. Re-pushes of live pages are never queued. Per-tenant
    | overrides live in `sites.publish_drip` (see Site::publishDrip()).
    */
    'publish_drip' => [
        'enabled' => (bool) env('LAUNCHPAD_PUBLISH_DRIP_ENABLED', false),
        'batch' => (int) env('LAUNCHPAD_PUBLISH_DRIP_BATCH', 10),
        'stale_days' => (int) env('LAUNCHPAD_PUBLISH_DRIP_STALE_DAYS', 21),
    ],

    /*
    |--------------------------------------------------------------------------
    | Link plan on tier unlock
    |--------------------------------------------------------------------------
    |
    | When a tier unlocks and its town pages are built, a plan of proposed inbound
    | links is generated from five sources (market page, neighbouring indexed towns,
    | blog mentions, job/review back-links, Areas-We-Serve). The operator approves,
    | then links are written and IndexNow is submitted.
    |
    | `max_links_per_source`: cap on links ADDED to any one source page per plan, so
    |   no page becomes a link farm (mirrors internal_linking.index_boost). Default 3.
    | `neighbour_radius_miles`: how near an indexed town must be to propose a mesh link.
    */
    'link_plan' => [
        'max_links_per_source' => (int) env('LAUNCHPAD_LINK_PLAN_MAX_PER_SOURCE', 3),
        'neighbour_radius_miles' => (float) env('LAUNCHPAD_LINK_PLAN_NEIGHBOUR_MILES', 20.0),
        // Mesh (town→town) is constrained to a real relationship, not every neighbour in the radius:
        // each target receives from at most its N NEAREST indexed neighbours, and never beyond the inbound
        // floor below. Proximity is not relevance, so the mesh is held hard.
        'mesh_nearest' => (int) env('LAUNCHPAD_LINK_PLAN_MESH_NEAREST', 3),
        // The inbound floor mesh fills to (not a hard cap on stronger sources): a page already carrying this
        // many inbound links gets no mesh edge — mesh feeds the starved, it doesn't circulate among winners.
        'max_inbound_per_target' => (int) env('LAUNCHPAD_LINK_PLAN_MAX_INBOUND', 3),

        // The STRENGTHEN pass (App\Publishing\Links\StrengthenPlanner) — links for pages already found
        // but not yet winning, the inverse of the mesh's unindexed-target rule. The band's floor is the
        // existing top-3 skip drawn wider: inside it a page needs no help, past the ceiling a link is not
        // what is wrong. Demand is required because lifting a page nobody searches for from 18 to 8 spends
        // equity a page it would move never gets.
        'strengthen' => [
            'position_min' => (float) env('LAUNCHPAD_STRENGTHEN_POSITION_MIN', 8),
            'position_max' => (float) env('LAUNCHPAD_STRENGTHEN_POSITION_MAX', 20),
            'min_volume' => (int) env('LAUNCHPAD_STRENGTHEN_MIN_VOLUME', 20),
            'max_inbound_per_target' => (int) env('LAUNCHPAD_STRENGTHEN_MAX_INBOUND', 3),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Local town references on blog posts
    |--------------------------------------------------------------------------
    |
    | A blog post stays relevant to ONE locale: its town tags/links are held to
    | the dominant (county, state) cluster and capped. `ambiguous_town_names`
    | lists extra common-English-word municipality names that must be
    | state-qualified in the copy to count (on top of the built-in list) —
    | prevents "a good deal" tagging Deal, NJ.
    */
    'local_town_cap' => (int) env('LAUNCHPAD_LOCAL_TOWN_CAP', 4),
    'ambiguous_town_names' => [],

    /*
    |--------------------------------------------------------------------------
    | New Setup group (gathering relay) — CUT OVER, default ON
    |--------------------------------------------------------------------------
    |
    | Gates the NEW Setup nav group (the nine-step /admin/setup2/* flow). The
    | cutover is done: this defaults ON, so the final IA (Setup steps 1–9 →
    | Operate → Advanced) is the live menu and the superseded legacy items leave
    | the sidebar. Set LAUNCHPAD_NEW_SETUP=false to fall back to the old menu
    | (every legacy route is still registered). The test suite pins it off in
    | phpunit.xml so flag-off assertions stay the baseline.
    */
    'new_setup_enabled' => (bool) env('LAUNCHPAD_NEW_SETUP', true),

    /*
    |--------------------------------------------------------------------------
    | Client interview link — lifetime
    |--------------------------------------------------------------------------
    |
    | How long a client-facing interview link stays live from the day it is
    | issued. Multi-use (never spent by opening it) so the client can come back;
    | 30 days is long enough that a link picked up next week still works and
    | short enough that one in an old email does not stay live indefinitely.
    | Issuing a new link revokes the previous one regardless.
    */
    'interview_invite_ttl_days' => (int) env('LAUNCHPAD_INTERVIEW_INVITE_TTL_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | New Operate group (operate relay) — CUT OVER, default ON
    |--------------------------------------------------------------------------
    |
    | Sibling flag to new_setup_enabled: gates the Operate nav group (Portfolio,
    | Dashboard, the unified Blog pipeline, and the Core/Service/Location pages
    | boards). Defaults ON — Grow and the Local Blog / Live Pages legacy trios
    | leave the sidebar. Set LAUNCHPAD_NEW_OPERATE=false to fall back.
    */
    'new_operate_enabled' => (bool) env('LAUNCHPAD_NEW_OPERATE', true),

    /*
    |--------------------------------------------------------------------------
    | Published board — live-metrics render budget
    |--------------------------------------------------------------------------
    |
    | Seconds a single Published-page render may spend fetching live tracking
    | (GSC / GA4 / Bing) before the remaining cards fall back to a "Refreshing…"
    | state and a background warm pass (WarmLiveMetrics) fills the caches. Keeps a
    | cold-cache, content-heavy page well under the origin/proxy request timeout.
    */
    'published_metrics_budget_seconds' => (float) env('LAUNCHPAD_PUBLISHED_METRICS_BUDGET_SECONDS', 6.0),

    /*
    |--------------------------------------------------------------------------
    | Standard pages
    |--------------------------------------------------------------------------
    |
    | Data-gating thresholds for the optional standard pages (Step 4). A toggle is
    | only offered when the site clears the bar — e.g. Gallery needs photos.
    */
    'standard_pages' => [
        'reviews_min' => 1,
        'gallery_min' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Credential rotation
    |--------------------------------------------------------------------------
    |
    | Staleness thresholds (in days) per Connection provider. The scheduled
    | staleness check flags credentials whose last_rotated_at exceeds the
    | threshold for the admin connections panel. This is advisory only — the
    | pre-client launch gate is the hard requirement, and nothing here ever
    | auto-rotates a credential.
    |
    */

    'rotation' => [
        'staleness_days' => [
            'wp_app_password' => env('LAUNCHPAD_STALE_WP_DAYS', 90),
            'gbp' => env('LAUNCHPAD_STALE_GBP_DAYS', 180),
            'ga4' => env('LAUNCHPAD_STALE_GA4_DAYS', 180),
            'ghl' => env('LAUNCHPAD_STALE_GHL_DAYS', 180),
        ],

        'default_staleness_days' => env('LAUNCHPAD_STALE_DEFAULT_DAYS', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | §6a feeds (client-managed + generated)
    |--------------------------------------------------------------------------
    |
    | client_soft_cap is the generous per-site limit on client-added direct
    | feeds (advisory friction, not a hard wall). unhealthy_after_days is how
    | long a feed can go without yielding an item before the panel flags it
    | unhealthy. The generated.* locale builds the Google News RSS search URL
    | the reconcile job materializes — it mirrors the GOOGLE_NEWS_* provider
    | config so generated feeds and the §6a default source stay in lockstep.
    |
    */

    'feeds' => [
        'client_soft_cap' => (int) env('LAUNCHPAD_CLIENT_FEED_CAP', 25),
        'unhealthy_after_days' => (int) env('LAUNCHPAD_FEED_UNHEALTHY_DAYS', 21),
        'fetch_timeout' => (int) env('LAUNCHPAD_FEED_TIMEOUT', 30),
        'fetch_max_items' => (int) env('LAUNCHPAD_FEED_MAX_ITEMS', 100),

        // Dead-feed pruning (launchpad:prune-dead-feeds). The per-keyword×market feed cross-product mints
        // thousands of feeds Google News has no results for; most of every run is spent fetching feeds that
        // produce nothing. A feed is DEAD when it has been fetched but never returned an item and has had a
        // fair chance (older than prune_grace_days — days-since-creation is the retroactive proxy for "N
        // fetch attempts" on the hourly schedule); SILENT when it once produced but nothing in
        // prune_silence_days. Both are DISABLED (never deleted) so a prune is reversible.
        'prune_grace_days' => (int) env('LAUNCHPAD_FEED_PRUNE_GRACE_DAYS', 14),
        'prune_silence_days' => (int) env('LAUNCHPAD_FEED_PRUNE_SILENCE_DAYS', 30),

        // Per-run wall-clock budget (seconds) for the hourly ingest. The run processes feeds stalest-first
        // (last_fetched_at asc) across all tenants until this is spent, then stops cleanly — the untouched
        // feeds lead the next tick. Kept well under the hourly beat so a large keyword×geo fan-out can't
        // overrun the hour and get its next tick skipped by withoutOverlapping (the stall this fixes). 40m
        // budget under a 55m lock expiry (see routes/console.php) leaves ~20m headroom.
        'ingest_budget_seconds' => (float) env('LAUNCHPAD_FEED_INGEST_BUDGET_SECONDS', 2400),

        'generated' => [
            // Search shape: `states` = one feed per keyword scoped to the tenant's footprint states (full
            // names OR'd — the shape that returns footprint-anchored items); `markets` = the legacy one feed
            // per keyword × market with "City ST" in the query (returns almost nothing for a small town).
            'scope' => env('LAUNCHPAD_FEED_SCOPE', 'states'),
            'base_url' => env('GOOGLE_NEWS_BASE_URL', 'https://news.google.com'),
            'hl' => env('GOOGLE_NEWS_HL', 'en-US'),
            'gl' => env('GOOGLE_NEWS_GL', 'US'),
            'ceid' => env('GOOGLE_NEWS_CEID', 'US:en'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Internal linking (blog posts → the page mesh)
    |--------------------------------------------------------------------------
    |
    | A drafted post weaves internal links into its body: a geographic link to a
    | LIVE location page for each town it names (send juice to the Trooper page),
    | plus the topical link to its silo pillar. Both drill to the most specific
    | live page and are skipped when none exists — never a dead link. Toggle off
    | to fall back to name-only local mentions.
    |
    */

    'internal_linking' => [
        'local_posts' => (bool) env('LAUNCHPAD_LINK_LOCAL_POSTS', true),

        // Inbound-link boost: when a blog post goes live, weave an inbound link to it FROM the strongest
        // already-indexed pages in its own silo (ranked by real GSC impressions), so it inherits their
        // crawl path and indexes faster. Only wraps a phrase the source page ALREADY uses — never
        // fabricates a sentence. `mode`: 'revivals' fires solely for regenerated legacy posts (the initial
        // wave), 'all' generalizes to every published post, 'off' disables it. Tight by default.
        'inbound_boost' => [
            'mode' => env('LAUNCHPAD_INBOUND_BOOST_MODE', 'revivals'),
            'max_sources' => (int) env('LAUNCHPAD_INBOUND_BOOST_MAX_SOURCES', 2),
            'min_source_impressions' => (int) env('LAUNCHPAD_INBOUND_BOOST_MIN_IMPRESSIONS', 1),
        ],

        // Index boost (operator-run, launchpad:boost-indexing): help NEWLY-published PAGES that Google
        // hasn't indexed yet get discovered, by adding a controlled "Related" link to each from a few
        // ALREADY-INDEXED pages (index_verdict=PASS in page_index_states), same silo preferred. The source
        // pages are re-pushed (idempotent by ULID), so Google follows the new crawl path. Bounded so it
        // never bloats a page or reads as a link scheme.
        'index_boost' => [
            'window_days' => (int) env('LAUNCHPAD_INDEX_BOOST_WINDOW_DAYS', 30),  // "newly published" cutoff
            'max_targets' => (int) env('LAUNCHPAD_INDEX_BOOST_MAX_TARGETS', 25),  // new pages boosted per run
            'max_sources_per_target' => (int) env('LAUNCHPAD_INDEX_BOOST_MAX_SOURCES', 3),
            'max_links_per_source' => (int) env('LAUNCHPAD_INDEX_BOOST_MAX_LINKS_PER_SOURCE', 3),  // anti-bloat
            // After a publish-drip release: link the new pages from the highest-ranking relevant indexed pages
            // (office hub, silo pillar, sibling towns — Search-Console-ranked) and re-push those sources once,
            // this many minutes after the release so the pushes have landed.
            'on_release' => (bool) env('LAUNCHPAD_INDEX_BOOST_ON_RELEASE', true),
            'release_delay_minutes' => (int) env('LAUNCHPAD_INDEX_BOOST_RELEASE_DELAY', 15),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Town Rank — the website's organic rank per covered town (§ Town Rank)
    |--------------------------------------------------------------------------
    | One DataForSEO organic task per town × mode × keyword, standard queue. `depth` is how deep a town's
    | results are read (30 = three pages); beyond it the site is "not found". `request_ceiling` is the hard
    | per-run abort; `cost_per_request` is an ESTIMATE for the plan output — verify against the account.
    */

    'town_rank' => [
        'depth' => (int) env('LAUNCHPAD_TOWN_RANK_DEPTH', 30),
        'device' => env('LAUNCHPAD_TOWN_RANK_DEVICE', 'desktop'),
        'request_ceiling' => (int) env('LAUNCHPAD_TOWN_RANK_REQUEST_CEILING', 2000),
        'cost_per_request' => (float) env('LAUNCHPAD_TOWN_RANK_COST_PER_REQUEST', env('DATAFORSEO_SERP_TASK_COST', 0.0012)),
        'poll_interval_seconds' => (int) env('LAUNCHPAD_TOWN_RANK_POLL_INTERVAL', 5),
        'poll_max_attempts' => (int) env('LAUNCHPAD_TOWN_RANK_POLL_ATTEMPTS', 24),   // ~2 min, then --collect
        // The weekly sweep: a (keyword × mode) is due when its newest scan is older than `cadence_days` (or
        // there is none). `request_ceiling` is the per-site budget of ONE sweep: due pairs are posted in order
        // (grid keywords first, then never-scanned, then longest-unscanned) until the next would cross it;
        // the rest roll to the next sweep — never a whole-site skip. One pair = one request per covered town. Posted scans are collected by the IngestTownRankScans sweep, `ingest_batch`
        // task_get calls per run; a scan still pending after `pending_expiry_hours` finalizes as `partial`.
        'cadence_days' => (int) env('LAUNCHPAD_TOWN_RANK_CADENCE_DAYS', 7),
        // A whole-site scan is ~700 towns per mode (1,444 points per keyword); the collector must clear that
        // in a few runs, not a day. task_get is a free call and the CLI poll collected 1,448 in ~2 min, so
        // 1,000 per five-minute run fits well inside the job's timeout (which sits under the schedule
        // interval so runs never stack). Lower it only if DataForSEO's 2,000 calls/min limit is shared.
        // Reads run at 600/min, and a pass has ~80s of wall clock inside a 120s job — so ~800 is the most it
        // could spend anyway. 400 keeps a pass comfortably short: a smaller bite finishes well inside its
        // timeout, and the every-minute cadence carries the same throughput across more passes.
        'ingest_batch' => (int) env('LAUNCHPAD_TOWN_RANK_INGEST_BATCH', 400),
        'pending_expiry_hours' => (int) env('LAUNCHPAD_TOWN_RANK_PENDING_EXPIRY_HOURS', 24),

        // The radius (METRES) sent with a from-town search's coordinate. DataForSEO's `location_coordinate`
        // is "latitude,longitude,radius" and all three parts are required — without the radius the search is
        // not placed at the town and comes back national. 1km reads as "standing in the town centre"; their
        // documented floor is ~200m. Raise it to widen what counts as local around each town.
        'coordinate_radius_m' => (int) env('LAUNCHPAD_TOWN_RANK_COORDINATE_RADIUS_M', 1000),
        // GBP reach (Service areas): pack presence by distance from the listing, the reach radius, and the
        // proximity-weighted score. `decay_miles` is the fallback when a location has no coverage radius.
        'gbp_reach' => [
            'bands' => [5, 10, 15],
            'decay_miles' => (float) env('LAUNCHPAD_GBP_REACH_DECAY_MILES', 8),
            'retry_days' => 30,   // a competitor place id Places could not resolve is tried again after this
        ],
        // Queue for the Run / sweep posting jobs AND the every-minute collector. Blank ⇒ the default queue. Set
        // it (e.g. "high") to give ranking work its own lane ahead of publishing — the worker must then be
        // started `--queue=high,default`, or these silently never run.
        'queue' => env('LAUNCHPAD_TOWN_RANK_QUEUE'),
        // DataForSEO task priority: 1 = normal queue, 2 = high priority (faster turnaround at DOUBLE the
        // per-task price). Off by default; the cost estimates shown on the wall and CLI follow it.
        'priority' => (int) env('LAUNCHPAD_TOWN_RANK_PRIORITY', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Geo Grid (operator-only, internal test build)
    |--------------------------------------------------------------------------
    |
    | Local-pack rank grid via DataForSEO Google-Maps SERP, calibrated against Local Falcon. A single-keyword
    | scan is grid_size² DataForSEO requests per location (49 at 7×7), so cost compounds fast — the scan
    | command is dry-run + hard-ceiling gated (§7). zoom and depth_cap are CALIBRATION CONSTANTS held across
    | every scan (both materially change map-pack composition); verify per-request pricing before the first
    | full cycle. spacing_miles is the default; a per-location `grid_spacing_miles` override wins.
    |
    */

    'geo_grid' => [
        'grid_size' => (int) env('LAUNCHPAD_GEO_GRID_SIZE', 7),          // odd; 7×7 = the Local Falcon parity size
        // Grid RADIUS in miles — center→edge, the way Local Falcon expresses a grid (NOT pin-to-pin spacing).
        // Pin spacing is DERIVED: spacing = radius ÷ ((grid_size−1)/2). 10mi/7×7 ⇒ 3.33mi spacing, the
        // footprint calibrated point-for-point against Local Falcon (Aug 2026). Per-location override lives
        // on locations.grid_spacing_miles.
        'radius_miles' => (float) env('LAUNCHPAD_GEO_GRID_RADIUS_MILES', 10),
        'zoom' => (int) env('LAUNCHPAD_GEO_GRID_ZOOM', 13),             // calibration constant (matches Local Falcon) — hold across scans
        'depth_cap' => (int) env('LAUNCHPAD_GEO_GRID_DEPTH', 20),       // rank depth; beyond it = not found
        'request_ceiling' => (int) env('LAUNCHPAD_GEO_GRID_REQUEST_CEILING', 5000),  // hard per-run abort (§7)
        'cost_per_request' => (float) env('LAUNCHPAD_GEO_GRID_COST_PER_REQUEST', 0.002),  // ESTIMATE — verify pricing
        'device' => env('LAUNCHPAD_GEO_GRID_DEVICE', 'desktop'),        // fixed device (calibration constant)
        'poll_interval_seconds' => (int) env('LAUNCHPAD_GEO_GRID_POLL_INTERVAL', 5),   // standard-mode task poll
        'poll_max_attempts' => (int) env('LAUNCHPAD_GEO_GRID_POLL_ATTEMPTS', 24),      // ~2 min ceiling per scan
        // Queue for scheduled coverage-scan jobs. Blank ⇒ the default queue (which the managed worker watches
        // — a named queue needs the worker's --queue list to include it, or these silently pile up).
        'queue' => env('LAUNCHPAD_GEO_GRID_QUEUE'),
        // Coverage scans are POSTED by one fast job, then COLLECTED incrementally by the IngestCoverageScans
        // sweep so a 100+ town county never overruns a single job's timeout. `ingest_batch` caps the task_get
        // calls per sweep run — reads run under `services.dataforseo.read_rate_limit_per_min` (600/min), so
        // 500 fits in under a minute and a 72-town GBP report lands in one run; the remainder is collected on
        // the next run. `pending_expiry_hours` finalizes a scan as `partial` if some tasks never became ready.
        'ingest_batch' => (int) env('LAUNCHPAD_GEO_GRID_INGEST_BATCH', 300),
        'pending_expiry_hours' => (int) env('LAUNCHPAD_GEO_GRID_PENDING_EXPIRY_HOURS', 24),
        // The coverage-plan keyword dropdown offers each silo's buyer-intent keywords (everything except
        // informational longtails), opportunity-ranked and capped to this many per silo — the main
        // transactional terms customers search, not a deep longtail dump.
        'dropdown_per_silo' => (int) env('LAUNCHPAD_GEO_GRID_DROPDOWN_PER_SILO', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Header navigation menu mode (grouped nav)
    |--------------------------------------------------------------------------
    | Global thresholds (not per-site) the companion plugin reads from the pushed
    | site profile to pick the header services-menu rendering: a flat row up to
    | `flat_max` total service links, a grouped mega-menu above it, and overflow
    | of the top-level groups into a "More" menu above `group_overflow` groups.
    */
    'nav' => [
        'flat_max' => (int) env('LAUNCHPAD_NAV_FLAT_MAX', 6),              // ≤ this many total service links → flat row
        'group_overflow' => (int) env('LAUNCHPAD_NAV_GROUP_OVERFLOW', 8), // > this many top-level groups → overflow into "More"
    ],

    /*
    |--------------------------------------------------------------------------
    | Brand generation (C5 — brand intake → Elementor Global Kit)
    |--------------------------------------------------------------------------
    |
    | The AI brand generator (BrandGenerator) returns a palette + typography that
    | is then pushed into the tenant's Elementor Global Kit. Every returned font
    | family is validated against the real loadable Google Fonts catalog; any
    | miss/hallucination falls back to a safe default below, so an invented or
    | misspelled family can never silently break the cascade. The text color is
    | also held to a WCAG-AA contrast floor against a light background.
    |
    */

    'brand' => [
        'safe_fonts' => [
            'heading' => env('LAUNCHPAD_BRAND_SAFE_HEADING_FONT', 'Poppins'),
            'body' => env('LAUNCHPAD_BRAND_SAFE_BODY_FONT', 'Inter'),
        ],
        // The full safe palette (Phase 3): every brand-token slot has a known-good,
        // AA-passing default the generator falls back to per-slot. The wf-* stylesheet
        // mirrors these as its own fallbacks. (The surface slots here are the LIGHT
        // scheme; per-scheme surfaces live in `scheme_surfaces` below.)
        'safe_colors' => [
            'primary' => '#0F62FE',
            'secondary' => '#3E6E9E',
            'accent' => '#FF6F00',
            'text' => '#1A1A1A',
            'text_muted' => '#5B6470',
            'bg' => '#FFFFFF',
            'bg_alt' => '#F4F6F8',
            'border' => '#E2E6EB',
        ],

        // Per-SCHEME surface safe defaults (the two-axis model): the generator
        // conforms a candidate's surfaces to the chosen scheme and falls back to these
        // per slot. Light = dark text on light bg; Dark = light text on dark bg. Brand
        // hues (primary/secondary/accent) are scheme-independent (safe_colors above).
        'scheme_surfaces' => [
            'light' => [
                'bg' => '#FFFFFF',
                'bg_alt' => '#F4F6F8',
                'text' => '#1A1A1A',
                'text_muted' => '#5B6470',
                'border' => '#E2E6EB',
            ],
            'dark' => [
                'bg' => '#0F172A',
                'bg_alt' => '#1E293B',
                'text' => '#F1F5F9',
                'text_muted' => '#94A3B8',
                'border' => '#334155',
            ],
        ],

        // Minimum WCAG contrast ratio for the text color against a light bg.
        'min_text_contrast' => 4.5,

        // Phase 3 — multi-candidate generator.
        //
        // Deterministic personality → structure map: the AI recommends a structure,
        // but an off-list answer falls back through this (the enforcer behind the
        // proposer). Keys are BrandBrief::PERSONALITIES.
        'structure_for_personality' => [
            'trustworthy' => 'trust',
            'modern-technical' => 'bold',
            'friendly-local' => 'warm',
            'premium' => 'trust',
            'bold-urgent' => 'bold',
        ],
        'default_structure' => 'trust',

        // The curated heading/body PAIRINGS the generator is STEERED to, per
        // structure (the model picks one pairing per candidate, varying across the
        // set). Generation is constrained to these in-prompt; every returned family
        // is still validated against the full FontCatalog. [operator-redlined]
        'font_pairings' => [
            'trust' => [
                ['heading' => 'Inter', 'body' => 'Inter'],                  // clean single-family workhorse
                ['heading' => 'Archivo', 'body' => 'Inter'],                // heading w/ more character, neutral body
                ['heading' => 'Libre Franklin', 'body' => 'Source Sans 3'],
            ],
            'bold' => [
                ['heading' => 'Sora', 'body' => 'Inter'],
                ['heading' => 'Space Grotesk', 'body' => 'Inter'],
                ['heading' => 'Poppins', 'body' => 'Work Sans'],
            ],
            'warm' => [
                ['heading' => 'Fraunces', 'body' => 'Source Sans 3'],       // serif head + humanist body
                ['heading' => 'Bitter', 'body' => 'Karla'],
                ['heading' => 'Nunito Sans', 'body' => 'Nunito Sans'],      // humanist single (warm w/o serif)
            ],
        ],

        // Candidate count surfaced by default.
        'candidate_count' => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Phase 3 — service-area-localized silo volume
    |--------------------------------------------------------------------------
    |
    | DataForSEO Google Ads search volume, summed across the covered DMAs, is the
    | relative lead-upside signal that drives the Phase 4 prune. `language` is the
    | Keyword Planner language. `fold_threshold` is the advisory granularity floor:
    | a non-pillar spoke whose aggregated monthly volume is below it is recommended
    | to fold into its pillar (own-page otherwise). Advisory only — Phase 4 + the
    | owner confirm; a low-volume core offering can still be kept.
    |
    */

    'silo_volume' => [
        'language' => env('LAUNCHPAD_SILO_VOLUME_LANGUAGE', 'en'),
        'fold_threshold' => (int) env('LAUNCHPAD_SILO_VOLUME_FOLD_THRESHOLD', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | auto-arrange — structural auto-arrangement of the silo-volume output
    |--------------------------------------------------------------------------
    |
    | auto-arrange takes the raw silo-volume tree and produces the recommended,
    | cannibalization-safe, properly-nested structure automatically: it auto-
    | resolves the mechanical decisions and flags the judgment calls for operator
    | confirm (the same advisory pattern as the dead-silo flag). Every relatedness
    | decision rides on the §6a EmbeddingProvider — never hand-rolled string match.
    | These cosine thresholds are sane starting points to tune from live output;
    | each is per-site overridable (later). Pass keys:
    |
    |  - dedup_cosine: Pass B — two spokes nearer than this are one keyword/one home.
    |  - dedup_ambiguity_margin: relative volume gap below which a dedup winner is
    |    "close" → flag for operator confirm (still applied as the default).
    |  - nest_floor: Pass A — a folded spoke nests under its most-related own-page
    |    core only above this; below it falls back to the pillar (safe) + flags.
    |
    */

    'auto_arrange' => [
        'dedup_cosine' => (float) env('LAUNCHPAD_ARRANGE_DEDUP_COSINE', 0.85),
        'dedup_ambiguity_margin' => (float) env('LAUNCHPAD_ARRANGE_DEDUP_MARGIN', 0.15),
        'nest_floor' => (float) env('LAUNCHPAD_ARRANGE_NEST_FLOOR', 0.70),

        // Pass C — fraction of a silo's spokes whose nearest neighbor sits in one other
        // silo, above which the silo is flagged to demote to a sub-hub under it (advisory).
        'sub_hub_overlap' => (float) env('LAUNCHPAD_ARRANGE_SUBHUB_OVERLAP', 0.60),

        // Pass D — two pages whose primary keywords are nearer than this collide (cannibalize).
        'collision_cosine' => (float) env('LAUNCHPAD_ARRANGE_COLLISION_COSINE', 0.90),

        // Pass A re-runs — an existing auto fold target only re-flips when a new candidate
        // beats the current score by at least this band (anti-thrash; a hair never moves it).
        'reflip_margin' => (float) env('LAUNCHPAD_ARRANGE_REFLIP_MARGIN', 0.05),
    ],

    /*
    |--------------------------------------------------------------------------
    | Locations — county-based coverage
    |--------------------------------------------------------------------------
    |
    | Covered towns are grouped by ACS population into Large / Medium / Small for
    | the operator's at-a-glance read. Thresholds are inclusive at the Medium floor:
    | Large > large, Medium >= medium, Small below.
    |
    */

    'locations' => [
        'population_buckets' => [
            'large' => (int) env('LAUNCHPAD_POP_LARGE', 25000),
            'medium' => (int) env('LAUNCHPAD_POP_MEDIUM', 15000),
        ],

        // The 4-tier page-selection grouping (major/large/medium/small + ungrouped). Per-tenant
        // overridable on the Site (coverage_thresholds JSON); these are the platform defaults.
        // Inclusive floors: Major >= major, Large >= large, Medium >= medium, else Small;
        // population null => ungrouped (no tier).
        'size_tiers' => [
            'major' => (int) env('LAUNCHPAD_TIER_MAJOR', 50000),
            'large' => (int) env('LAUNCHPAD_TIER_LARGE', 30000),
            'medium' => (int) env('LAUNCHPAD_TIER_MEDIUM', 15000),
        ],

        // Proximity mode: a location drawn by DISTANCE builds through these ring steps (miles, ascending)
        // up to its outer reach — the nearest ring first, each further ring unlocking through the same
        // indexing gate the size tiers use. Town size plays no part in a proximity territory.
        'proximity_rings' => [5, 10, 15, 25],
    ],

    /*
    |--------------------------------------------------------------------------
    | Location-page drip (per-business local relevance)
    |--------------------------------------------------------------------------
    |
    | Town pages don't all build at once. The biggest towns (by Census population)
    | build immediately; the rest sit in reserve and "drip" live as each earns
    | enough local relevance for that specific business — competitor density,
    | review footprint, and local demand resolved per (site, town) through the
    | LocalSignalProvider seam, so no two sites use the same data.
    |
    | - auto_select_tiers: which size tiers are built immediately on first setup
    |   (county-drawn territories only — a proximity territory seeds its innermost ring).
    | - drip_threshold: the 0–1 relevance score a reserve town must reach to graduate.
    | - weights: how the normalized signals blend into the relevance score.
    |
    */

    'drip' => [
        'auto_select_tiers' => ['major', 'large'],

        'drip_threshold' => (float) env('LAUNCHPAD_DRIP_THRESHOLD', 0.55),

        'weights' => [
            'population' => 0.45,
            'demand' => 0.30,
            'reviews' => 0.25,
            // Competitor saturation is subtracted from the blended score.
            'competition_penalty' => 0.20,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Location-page grounding (trade-keyed local facts)
    |--------------------------------------------------------------------------
    | Provider-agnostic enrichment for location pages: the tenant's trade picks
    | which sources fire per location; results cache on the Location record
    | (grounding_cache) and refetch only when stale. Drafter input ONLY — never
    | rendered as live page widgets. A missing key / failed fetch skips the
    | source and logs; grounding is never a generation blocker.
    */
    /*
    |--------------------------------------------------------------------------
    | Blog target queue (longtail relay)
    |--------------------------------------------------------------------------
    | The directed:reactive publishing mix — freshness stays news-led while the
    | queue closes gaps steadily. Per-tenant override: Site.directed_mix.
    */
    'blog_hub' => [
        // The Blog page lists each topic's NEWEST posts with excerpts and links "All N articles" to the
        // topic's category archive — not every post on one page. Sump Pump Gurus' hub listed all 480 posts
        // (18,500 words of meta descriptions Google already held on the posts) and was never indexed.
        'per_topic' => (int) env('LAUNCHPAD_BLOG_HUB_PER_TOPIC', 6),
    ],

    'blog_queue' => [
        'mix' => env('LAUNCHPAD_BLOG_MIX', '1:2'),
    ],

    // Keyword-first structure generation (accumulate → cluster → derive). Corpus breadth guardrails:
    // cap expansion so the corpus is hundreds of quality terms, not tens of thousands.
    'keyword_first' => [
        'per_seed_cap' => (int) env('LAUNCHPAD_KF_PER_SEED_CAP', 40),   // top-N ideas kept per seed
        'total_cap' => (int) env('LAUNCHPAD_KF_TOTAL_CAP', 600),        // corpus ceiling after merge
        'cluster_cosine' => (float) env('LAUNCHPAD_KF_CLUSTER_COSINE', 0.70), // similarity floor to join a cluster
        'serp_overlap' => (float) env('LAUNCHPAD_KF_SERP_OVERLAP', 0.4),      // head-candidate SERP overlap = same intent
        'service_match_floor' => (float) env('LAUNCHPAD_KF_SERVICE_MATCH', 0.5), // service→cluster match floor (below = flagged)
        'demand_report_volume' => (int) env('LAUNCHPAD_KF_DEMAND_VOLUME', 500), // a head above this with no service = a finding
        // Structure generation runs on the keyword-first pipeline (accumulate→cluster→derive) instead of
        // the catalog-first expander when enabled. Corpus re-accumulates only when older than the window.
        'enabled' => (bool) env('LAUNCHPAD_KEYWORD_FIRST', false),
        'corpus_stale_days' => (int) env('LAUNCHPAD_KF_STALE_DAYS', 30),
    ],

    'grounding' => [
        'stale_days' => 90,

        'sources' => [
            'climate' => ClimateNormalsProvider::class,   // seasonal normals (NOT a live weather API)
            'elevation' => GoogleElevationProvider::class, // per served town; terrain context
            'air_quality' => AirQualityProvider::class,    // stub seam
            'pollen' => PollenProvider::class,             // stub seam
            'census' => CensusAcsProvider::class,          // population / households / housing age
            'humidity' => HumidityProvider::class,         // NOAA summer dew point — the dehumidification case
            'water' => WaterProvider::class,               // stub seam (no Google source for hardness)
        ],

        'trade_map' => [
            // Deliberately NO 'humidity': a waterproofing tenant's offices sit inside one metro, where
            // every hub resolves to the same one or two NOAA stations and prints the same dew point.
            // The sentence is true and says nothing new by the second page. It stays available to the
            // trades below, whose tenants can span real climate contrast.
            'waterproofing' => ['climate', 'elevation', 'census'],
            'plumbing' => ['climate', 'census'],
            'mold_testing' => ['humidity', 'air_quality', 'climate', 'census'],
            'hvac' => ['humidity', 'climate', 'air_quality', 'pollen', 'census'],
            'dehumidification' => ['humidity', 'climate', 'census'],
            'water_treatment' => ['water', 'census'],
            '_default' => ['census'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Severe-weather alert banner (companion plugin)
    |--------------------------------------------------------------------------
    | A LIVE, dismissible "heavy rain expected — is your {noun} ready?" banner
    | the companion plugin renders when Open-Meteo's forecast shows heavy rain
    | ahead. The control plane pushes the config (coords + on/off) on the site
    | profile; the plugin fetches the forecast itself (transient-cached) so the
    | alert stays fresh without republishing. Only rain-relevant trades enable
    | it — the site's captured trade is keyword-matched against `trades`.
    */
    'weather_alert' => [
        'trades' => ['waterproof', 'basement', 'sump', 'foundation', 'drainage', 'plumb', 'flood', 'crawl space'],
        'noun' => 'sump pump',
    ],

    /*
    |--------------------------------------------------------------------------
    | City-keyword tracking (§5 Phase 2)
    |--------------------------------------------------------------------------
    | The patterns a priority-city location page is tracked for. `{head}` is the
    | page's primary/pillar service term (trade-derived, never hardcoded);
    | `{city}` is the market name. Kept deliberately small — DataForSEO local
    | tracking costs per keyword × city — and operator-tunable. The first pattern
    | is the page's headline target keyword (shown on the live card).
    */
    'city_keyword_patterns' => ['{head} {city}', '{head} service {city}'],

    /*
    |--------------------------------------------------------------------------
    | Social shares (jobs → the location's GBP + the Pages; posts → the Pages)
    |--------------------------------------------------------------------------
    | Publish-day shares fire from the job / post publishers; re-shares (weather,
    | upward movement) honour the cooldown. Links are UTM-tagged so GA4 attributes
    | the click to the network and the share. The transport is the SocialProvider
    | seam — `mock` until the SoMePoster adapter binds (`someposter`).
    */
    'social' => [
        'enabled' => (bool) env('LAUNCHPAD_SOCIAL_ENABLED', true),
        'provider' => env('LAUNCHPAD_SOCIAL_PROVIDER', 'mock'),
        'utm' => (bool) env('LAUNCHPAD_SOCIAL_UTM', true),
        'utm_medium' => 'social',
        'excerpt_chars' => (int) env('LAUNCHPAD_SOCIAL_EXCERPT_CHARS', 320),
        'reshare_cooldown_days' => (int) env('LAUNCHPAD_SOCIAL_RESHARE_COOLDOWN_DAYS', 60),
        'slot_hour' => (int) env('LAUNCHPAD_SOCIAL_SLOT_HOUR', 14),   // UTC hour a capped channel's overflow posts at
        'default_max_per_day' => (int) env('LAUNCHPAD_SOCIAL_MAX_PER_DAY', 1),   // a newly synced channel's cap: one post a day, overflow carried to the next days
        'stale_after_days' => (int) env('LAUNCHPAD_SOCIAL_STALE_DAYS', 7),      // a job share still unsent this long after it queued is skipped, not posted stale
        // Upward movement in Search Console → a suggestion on the board (any one rule fires).
        'momentum' => [
            'impressions_ratio' => (float) env('LAUNCHPAD_SOCIAL_MOMENTUM_RATIO', 2.0),   // trailing 7d ≥ ratio × prior 7d …
            'impressions_min' => (int) env('LAUNCHPAD_SOCIAL_MOMENTUM_MIN', 30),          // … with at least this many impressions
            'position_gain' => (float) env('LAUNCHPAD_SOCIAL_MOMENTUM_GAIN', 3.0),        // average position improved by ≥ this …
            'position_within' => (float) env('LAUNCHPAD_SOCIAL_MOMENTUM_WITHIN', 20.0),   // … and now inside the top N
            'clicks_min' => (int) env('LAUNCHPAD_SOCIAL_MOMENTUM_CLICKS', 3),             // first clicks: ≥ this many after none
            'floor_impressions' => (int) env('LAUNCHPAD_SOCIAL_MOMENTUM_FLOOR', 20),      // a position / first-clicks swing needs this many trailing impressions to count (one impression at #1 is not a climb)
            'min_age_days' => (int) env('LAUNCHPAD_SOCIAL_MOMENTUM_MIN_AGE', 28),         // a post younger than this has nothing to move up from — skipped
            'max_per_day' => (int) env('LAUNCHPAD_SOCIAL_MOMENTUM_MAX_PER_DAY', 3),       // suggestions per site per run, strongest trailing-impression movers first (0 = no cap)
        ],
        // Heavy rain → an automatic re-share drawn from the rain pool, one per rain event, never the same post twice.
        'weather' => [
            'inches_1d' => (float) env('LAUNCHPAD_SOCIAL_RAIN_1D', 1.0),       // observed inches in the latest day …
            'inches_2d' => (float) env('LAUNCHPAD_SOCIAL_RAIN_2D', 1.5),       // … or over the latest two days
            'event_days' => (int) env('LAUNCHPAD_SOCIAL_RAIN_EVENT_DAYS', 3),  // one share per storm: no second fire inside this window
            'cooldown_days' => (int) env('LAUNCHPAD_SOCIAL_RAIN_COOLDOWN', 30),   // a post shared to a channel inside this is out of that channel's draw
            'terms' => ['sump pump', 'flood', 'water in the basement', 'basement water', 'running constantly', 'runs constantly', 'backup', 'check valve', 'heavy rain', 'storm', 'power outage', 'french drain', 'wet basement', 'seepage'],
            'leads' => [
                'Heavy rain is hitting {area} this week.',
                'Storms are soaking {area} — a good time to check the basement.',
                'After the rain we just had in {area}, a few things are worth knowing.',
                'Wet week in {area}. If the pump is running more than usual, read this.',
                'The rain gauge filled up fast in {area}.',
            ],
        ],
        // The planner's spotlight town on a GBP share: the opening line, {town} filled in (GBP only — the Page
        // and Instagram speak to the whole footprint). Drawn with weight toward striking-distance towns.
        'spotlight' => [
            'leads' => [
                'Serving {town} homeowners.',
                'For our {town} neighbors.',
                'A note for {town} basements.',
                '{town} homeowners: this one is worth a read.',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | GSC time-series retention (rank-source split relay)
    |--------------------------------------------------------------------------
    | Search Console serves a rolling ~16-month window; anything older is gone
    | for good. We snapshot daily and NEVER overwrite, in a dual grain:
    |
    |  - gsc_url_daily        — one row per (site, date, url); GSC's NATIVE
    |    impression-weighted blended position (pulled with [date,page], so no
    |    client-side re-weighting can bias it). Retained indefinitely — the
    |    per-URL cohort series refresh signals depend on.
    |  - gsc_url_query_daily  — one row per (site, date, url, query, country,
    |    device); full grain kept for `query_grain_retention_days`, then rolled
    |    up into the monthly table and pruned.
    |  - gsc_url_query_monthly — the rollup target (impression-weighted monthly
    |    position); retained indefinitely for the long-term distinct-query and
    |    banded top-3/10/20 trends.
    |
    | Each sync re-pulls a short trailing window (`trailing_repull_days`) and
    | upserts on a grain hash, so GSC's ~3-day revisions + 2–3 day lag are
    | absorbed without ever double-counting. `row_limit` is the GSC page size
    | (max 25000); larger pulls paginate with startRow. `backfill_months` is the
    | one-time recovery depth.
    */
    // Question mining — the blog lane's demand feed. Reads the Search Console query store (gsc_url_query_daily,
    // first-party, already synced daily) for question-shaped queries real searchers typed, drops machine
    // traffic with three generic rules, clusters near-identical phrasings, and files the top N as "Questions"
    // candidates (or marks the post already ranking for a refresh). Report-first; the operator generates.
    /*
    |--------------------------------------------------------------------------
    | Coverage verdict (blog candidates against the posts already live)
    |--------------------------------------------------------------------------
    | Before any draft, every candidate is checked for a live post that already reads as its topic (title
    | against title, each detector signal to its own floor) and that post's Search Console standing. No twin →
    | author; a twin near the top with no fresh hook on the candidate → covered; any other twin → refresh (fold
    | the hook into the post that already earns). The verdict is a stamp (meta.coverage) + a board pill; the
    | operator still decides (Promote anyway / Refresh existing post / Dismiss).
    */
    'coverage' => [
        // The twin floors (each signal to its own floor, never the blend). Read from a production --nearest pass:
        // on the live embedding model a candidate's ANGLE against a same-topic live title scores 0.68–0.80, an
        // unrelated neighbour 0.61–0.67, and token overlap never clears 0.31 for news. So the refresh band opens at
        // 0.70 semantic; `covered` ("nothing to add") needs a STRONG twin on top of the standing: the stricter pair.
        'twin_semantic' => (float) env('LAUNCHPAD_COVERAGE_TWIN_SEMANTIC', 0.70),
        'twin_overlap' => (float) env('LAUNCHPAD_COVERAGE_TWIN_OVERLAP', 0.6),
        'covered_semantic' => (float) env('LAUNCHPAD_COVERAGE_COVERED_SEMANTIC', 0.85),
        'covered_overlap' => (float) env('LAUNCHPAD_COVERAGE_COVERED_OVERLAP', 0.6),
        'standing_days' => (int) env('LAUNCHPAD_COVERAGE_STANDING_DAYS', 90),
        'covered_max_position' => (float) env('LAUNCHPAD_COVERAGE_COVERED_MAX_POSITION', 5),
        'covered_min_impressions' => (int) env('LAUNCHPAD_COVERAGE_COVERED_MIN_IMPRESSIONS', 30),
        // The Refresh action (fold a news hook into the live post): one narrow model call, an "Update (Mon YYYY)"
        // block at the top of the body with the outlet cited, a title / SEO proposal kept beside the old values.
        'refresh' => [
            'update_max_chars' => (int) env('LAUNCHPAD_COVERAGE_REFRESH_UPDATE_MAX', 700),
            'title_max_chars' => (int) env('LAUNCHPAD_COVERAGE_REFRESH_TITLE_MAX', 70),
            'meta_max_chars' => (int) env('LAUNCHPAD_COVERAGE_REFRESH_META_MAX', 160),
            'body_excerpt_chars' => (int) env('LAUNCHPAD_COVERAGE_REFRESH_BODY_EXCERPT', 6000),
        ],
    ],

    'questions' => [
        'window_days' => (int) env('LAUNCHPAD_QUESTIONS_WINDOW_DAYS', 90),
        'top' => (int) env('LAUNCHPAD_QUESTIONS_TOP', 15),
        'min_words' => (int) env('LAUNCHPAD_QUESTIONS_MIN_WORDS', 3),
        'cluster_jaccard' => (float) env('LAUNCHPAD_QUESTIONS_CLUSTER_JACCARD', 0.75),
        // Bot guard — any one rule drops the query. Thresholds are generic (no query word lists): machine
        // traffic shows as impressions nobody clicks, appearing overnight, at a position that real searchers
        // would click.
        'bot' => [
            'zero_click_impressions' => (int) env('LAUNCHPAD_QUESTIONS_BOT_ZERO_CLICK_IMPRESSIONS', 50),
            'onset_days' => (int) env('LAUNCHPAD_QUESTIONS_BOT_ONSET_DAYS', 14),
            'onset_daily_impressions' => (int) env('LAUNCHPAD_QUESTIONS_BOT_ONSET_DAILY', 100),
            'ctr_position' => (float) env('LAUNCHPAD_QUESTIONS_BOT_CTR_POSITION', 10),
            'ctr_impressions' => (int) env('LAUNCHPAD_QUESTIONS_BOT_CTR_IMPRESSIONS', 200),
            'ctr_floor' => (float) env('LAUNCHPAD_QUESTIONS_BOT_CTR_FLOOR', 0.001),
        ],
        // Coverage verdict bounds (position of the URL already ranking for the question).
        // A post refreshed within this many days keeps its "refreshed" record when the next run re-marks
        // it — no second Refresh until the first has had time to be read by Google.
        'refresh_cooldown_days' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_COOLDOWN_DAYS', 30),
        // Days after a refresh republishes at which Google is asked again (URL Inspection, cache bypassed) whether
        // it has crawled the URL — the Refresh suggested panel's "crawled since refresh" read.
        'crawl_checkpoints' => [3, 10],
        'covered_max_position' => (float) env('LAUNCHPAD_QUESTIONS_COVERED_MAX_POSITION', 5),
        'refresh_max_position' => (float) env('LAUNCHPAD_QUESTIONS_REFRESH_MAX_POSITION', 30),
        // A live post counts as the question's twin (→ refresh it, not a second post) only on a strong
        // embedding match OR a near-identical title — each signal to its own floor, never the blend.
        'twin_semantic' => (float) env('LAUNCHPAD_QUESTIONS_TWIN_SEMANTIC', 0.85),
        'twin_overlap' => (float) env('LAUNCHPAD_QUESTIONS_TWIN_OVERLAP', 0.6),
        // The Refresh action on a marked post: a direct-answer block at the top of the body, a short Q&A
        // section at the end (FAQPage schema via the faq slot), and a title / SEO proposal applied to the
        // draft with the old values kept beside it for review. One narrow model call, no images.
        'refresh' => [
            'answer_max_chars' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_ANSWER_MAX', 700),
            'faq_max' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_FAQ_MAX', 4),
            'faq_answer_max_chars' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_FAQ_ANSWER_MAX', 400),
            'title_max_chars' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_TITLE_MAX', 70),
            'meta_max_chars' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_META_MAX', 160),
            'body_excerpt_chars' => (int) env('LAUNCHPAD_QUESTIONS_REFRESH_BODY_EXCERPT', 6000),
        ],
    ],

    'gsc' => [
        'trailing_repull_days' => (int) env('LAUNCHPAD_GSC_REPULL_DAYS', 4),
        'query_grain_retention_days' => (int) env('LAUNCHPAD_GSC_QUERY_RETENTION_DAYS', 180),
        'backfill_months' => (int) env('LAUNCHPAD_GSC_BACKFILL_MONTHS', 16),
        'row_limit' => (int) env('LAUNCHPAD_GSC_ROW_LIMIT', 25000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy content revival (migrated-site recovery)
    |--------------------------------------------------------------------------
    | The legacy-redirect planner's "unresolved" bucket is dominated by
    | high-traffic informational URLs the new site has no equivalent for. Rather
    | than 301 them into a service pillar (capturing the equity but losing the
    | specific long-tail ranking), the reviver seeds a REVIEWABLE blog candidate
    | for each — carrying its winning GSC query as the brief — which the operator
    | generates through the normal gated flow; on publish the old URL 301s to the
    | new post (so equity moves to the specific successor). `min_impressions` is
    | the floor for "worth reviving"; `limit` caps a single run.
    */
    // WordPress appends -2, -3, -10 to a colliding slug, contiguously from 2 — so a LARGE trailing number
    // is a title, not a copy ("Maintenance 101", "Best Pumps 2025"). Above this ceiling a suffix is left
    // alone rather than collapsed onto a base that was never its original.
    // The drafting jobs' shared $timeout (GeneratePost / GeneratePage / DraftPrioritySections). DraftCall
    // sizes its one dropped-connection retry against it: elapsed + pause + one more request timeout
    // (services.anthropic.timeout) + a margin must fit, or the drop surfaces without a retry. Must stay
    // below the queue connection's retry_after.
    'drafting' => [
        'job_budget_seconds' => (int) env('LAUNCHPAD_DRAFT_JOB_BUDGET_SECONDS', 600),
    ],

    // Queue for the WordPress-push jobs (PublishContent / PublishSilo / PublishRedirects / PublishJob /
    // UnpublishJob). Blank ⇒ the default queue. Set it (e.g. "publish") so a seconds-long push never waits
    // behind minutes-long drafts on `default` — the worker for that lane must then be started
    // (`queue:work --queue=publish`), or the Queue board shows the lane silent and nothing publishes.
    'publish' => [
        'queue' => env('LAUNCHPAD_PUBLISH_QUEUE'),
        // After a Job Capture job publishes, the pages that would show it (its services' pages, the location
        // pages within the neighbour radius) are re-pushed — once per site per window, so a batch of jobs
        // landing together re-pushes each page once. 0 = never re-push automatically.
        'job_repush_delay_minutes' => (int) env('LAUNCHPAD_JOB_REPUSH_DELAY_MINUTES', 5),
    ],

    'legacy_redirect' => [
        'max_collision_suffix' => (int) env('LAUNCHPAD_MAX_COLLISION_SUFFIX', 30),
    ],

    'legacy_revival' => [
        'min_impressions' => (int) env('LAUNCHPAD_REVIVE_MIN_IMPRESSIONS', 5000),
        // A slug_overlap family (the planner would 301 it to a pillar) is diverted to revival — keeping
        // its specific ranking instead of consolidating — only when its total impressions clear this.
        'divert_floor' => (int) env('LAUNCHPAD_REVIVE_DIVERT_FLOOR', 20000),
        'limit' => (int) env('LAUNCHPAD_REVIVE_LIMIT', 100),

        // Revival is for abandoned ARTICLES. A legacy URL is "unresolved" when Launchpad publishes nothing
        // that looks like it — a statement about our catalogue, not about the page — so a live Contact
        // page is unresolved for the same reason a dead 2019 post is. These say which paths are structural
        // so they are never rewritten as blog posts and 301'd away.
        'reserved_paths' => [
            'about', 'about-us', 'contact', 'contact-us', 'services', 'service-areas', 'areas-we-serve',
            'blog', 'privacy-policy', 'privacy', 'terms', 'terms-of-service', 'sitemap', 'careers',
            'reviews', 'testimonials', 'financing', 'faq', 'gallery',
        ],
        'service_prefixes' => ['services'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Bulk re-push throttle
    |--------------------------------------------------------------------------
    | A "Repush published" refreshes the engine-owned meta-blob (canonical / og /
    | schema) across a site's live content. To avoid hammering the client's
    | WordPress with a burst, PublishContent jobs are dispatched in waves — up to
    | `chunk` become available every `interval_seconds`. Idempotent; no fal spend.
    */
    'repush' => [
        'chunk' => (int) env('REPUSH_CHUNK', 10),
        'interval_seconds' => (int) env('REPUSH_INTERVAL_SECONDS', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reactive news lane — topical + geography gate
    |--------------------------------------------------------------------------
    | Before any LLM relevance cost, the reactive (news) funnel drops items that
    | are not buyer-intent for a water/basement/foundation brand — the Aug-4 batch
    | leaked five municipal-utility-finance stories (sewer grants, rate hikes).
    | An item must hit at least one `allow` topic; the finance/governance terms in
    | `deny_context` drop an item that ONLY matches on an incidental utility word.
    | Geography is enforced separately from the site's own footprint states.
    */
    'reactive' => [
        // Master switch for the topical + geography gate. The allow-list below is tuned for a water /
        // basement / foundation brand (Sump Pump Gurus); it is applied INSTALL-WIDE, so a future tenant in
        // a different trade needs its own list (or this off) — move to a per-tenant setting when that lands.
        // Pinned OFF in phpunit.xml so the generic funnel tests keep their pre-gate behavior.
        'enabled' => (bool) env('LAUNCHPAD_REACTIVE_GATE', true),

        // Per-silo backpressure: once a silo already holds this many UNREVIEWED candidates
        // (status candidate/in_review — the operator's un-triaged backlog), the funnel stops routing
        // NEW candidates into it. Prevents a firehose feed from burying one silo in thousands of
        // un-triaged rows (the 3,074-candidate / 258-published backlog) while the operator can only
        // work a few per day. Per silo — a saturated silo pauses while the rest keep ingesting.
        // 0 disables the gate.
        'candidate_backpressure_per_silo' => (int) env('LAUNCHPAD_CANDIDATE_BACKPRESSURE', 10),

        // Candidates board: max cards shown per silo group before a "+N more" tail (the board groups
        // candidates by silo, local-first). Keeps a firehose silo from rendering a wall of cards. 0 = show all.
        'candidate_board_group_cap' => (int) env('LAUNCHPAD_CANDIDATE_BOARD_CAP', 8),

        // Topical-candidate expiry (days). A TOPICAL hook (meta.shelf_life=topical) decays; once its article
        // is older than this it is no longer worth drafting, so the daily launchpad:expire-candidates sweep
        // rejects it (reason=expired) to keep the review backlog to live, actionable work. Aged from the
        // article's publish date (meta.source_published_at) when known, else the ingest date. Evergreen
        // candidates never expire.
        'topical_expiry_days' => (int) env('LAUNCHPAD_TOPICAL_EXPIRY_DAYS', 30),

        // Geography (per tenant, read from its own records — offices, corporate state, markets, coverage
        // towns; see App\ContentEngine\Geography\Footprint). The scorer is told the service area and names
        // the place each story is anchored to; the footprint decides the verdict in code.
        'geography' => [
            // Drop a story anchored to a named place beyond the region ring before any draft. A placeless
            // how-to / national piece is never a geography drop (it has no place) — it stays `general`.
            'drop_outside' => (bool) env('LAUNCHPAD_GEOGRAPHY_DROP_OUTSIDE', true),
            // The region ring kept as general (never local) content: `neighbors` = the states sharing a land
            // border with a footprint state (the mid-Atlantic for an NJ/PA/MD brand); `none` = footprint only.
            'ring' => env('LAUNCHPAD_GEOGRAPHY_RING', 'neighbors'),
        ],
        'allow' => [
            'flood', 'flooding', 'flooded', 'floodwater', 'flash flood', 'groundwater', 'ground water',
            'storm', 'stormwater', 'hurricane', 'nor\'easter', 'heavy rain', 'rainfall', 'snowmelt',
            'basement water', 'wet basement', 'flooded basement', 'basement flooding', 'damp basement',
            'foundation crack', 'foundation leak', 'foundation repair', 'foundation water', 'settling',
            'sump pump', 'sump', 'french drain', 'drainage', 'yard drainage', 'downspout', 'gutter',
            'water table', 'seepage', 'moisture', 'mold', 'mildew', 'crawl space', 'crawlspace',
            'waterproof', 'waterproofing', 'water damage', 'water intrusion', 'radon', 'egress window',
        ],
        'deny_context' => [
            'rate hike', 'rate increase', 'fee increase', 'utility bill', 'water bill', 'sewer bill',
            'trash', 'garbage', 'recycling', 'grant', 'grants', 'bond', 'budget', 'tax', 'ratepayer',
            'millage', 'assessment fee', 'council approves', 'authority approves', 'ordinance',
            'watershed', 'watershed plan', 'reservoir', // municipal-water governance, not a homeowner topic (§8.6)
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Footprint — the states the tenant markets in (§8.2 territory rule)
    |--------------------------------------------------------------------------
    |
    | The single source for "in-footprint": legacy-URL normalization (an
    | in-footprint legacy town → its location page or /areas-we-serve; an
    | out-of-footprint one → 410 to flush the index). Two-letter USPS codes,
    | upper-cased. SPG markets PA/NJ/MD today with NY/CT/DE planned, so all six
    | count as in-footprint (a planned-state legacy URL is parked, not flushed).
    | Install-wide for now (single tenant); per-tenant override lands with the
    | multi-tenant territory work.
    */
    'footprint' => [
        'states' => array_values(array_filter(array_map(
            fn (string $s): string => strtoupper(trim($s)),
            explode(',', (string) env('LAUNCHPAD_FOOTPRINT_STATES', 'PA,NJ,MD,NY,CT,DE'))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cross-tenant output audit (launchpad:audit)
    |--------------------------------------------------------------------------
    | The agency's own business address. A tenant whose corporate address matches
    | this (or another tenant's) is publishing the wrong NAP — NAP-001 flags it.
    | Keep it here (not hardcoded) so no per-tenant special-casing is needed.
    */
    'audit' => [
        'agency_address' => env('LAUNCHPAD_AGENCY_ADDRESS', '377 Valley Road, Clifton, NJ 07013'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Citation Management
    |--------------------------------------------------------------------------
    | `stalled_scan_threshold` is how many consecutive scans a citation may stay
    | in a work-order state (not_listed / needs_fix / submitted / pending) before
    | the differ raises a `stalled` event for the operator to escalate.
    */
    // Backlink index sync (§ Links). The index returns referring domains strongest first, 1,000 a page;
    // `max_pages` caps a sync (5 pages = the 5,000 strongest referring domains), which bounds the spend on
    // a site with a bulk-bought profile without losing anything that carries weight.
    'backlinks' => [
        'page_size' => (int) env('LAUNCHPAD_BACKLINKS_PAGE_SIZE', 1000),
        'max_pages' => (int) env('LAUNCHPAD_BACKLINKS_MAX_PAGES', 5),
    ],

    // Competitor link intersect (§ Links). `competitor_targets` = how many local competitors (strongest
    // first, by how often Town Rank finds them above us) are asked about per run — the index takes up to 20.
    // `intersect_limit` = rows asked for; `min_rank` / `spam_cap` = the door: a domain below the authority
    // floor or at the spam cap is dropped before it becomes a prospect.
    'links' => [
        'competitor_targets' => (int) env('LAUNCHPAD_LINKS_COMPETITOR_TARGETS', 10),
        'intersect_limit' => (int) env('LAUNCHPAD_LINKS_INTERSECT_LIMIT', 1000),
        // The authority floor is LOW on purpose: a local company's referrers — the county chamber, a
        // township vendor page — sit at 3-15. A floor of 10 kept 3 of 300 on Sump Pump Gurus.
        'min_rank' => (int) env('LAUNCHPAD_LINKS_MIN_RANK', 2),
        'spam_cap' => (int) env('LAUNCHPAD_LINKS_SPAM_CAP', 30),
        // A competitor above us in more than this share of all town results is not local (see CompetitorTargets).
        'max_footprint' => (float) env('LAUNCHPAD_LINKS_MAX_FOOTPRINT', 0.5),
        // Country-code TLDs that still count as local competitors (a .ca site does not serve New Jersey).
        'country_tlds' => array_values(array_filter(array_map('trim', explode(',', (string) env('LAUNCHPAD_LINKS_COUNTRY_TLDS', 'us'))))),
        // Email outreach to link prospects (§ Links). Every email is reviewed and sent one at a time by a
        // click; nothing sends on a schedule. `hard_cap` is the platform ceiling on a tenant's monthly cap
        // (the tenant may set lower, never higher); `enabled=false` refuses every send. A follow-up may go
        // only once, and only `follow_up_after_days` after the pitch. Mail goes out from the tenant's own
        // domain only — the sender address is checked against `Site.domain_url` at save AND at send.
        'outreach' => [
            'enabled' => (bool) env('LAUNCHPAD_OUTREACH_ENABLED', true),
            'hard_cap' => (int) env('LAUNCHPAD_OUTREACH_HARD_CAP', 20),
            'follow_up_after_days' => (int) env('LAUNCHPAD_OUTREACH_FOLLOW_UP_AFTER_DAYS', 5),
            'contact_timeout' => (int) env('LAUNCHPAD_OUTREACH_CONTACT_TIMEOUT', 8),
        ],
    ],

    // Office roadmap (§ Roadmap). `competitors_per_office` = how many map-pack competitors per office get a
    // Google Business Profile row (one Places call each). A town is "out of reach" for the pack when at
    // least `reach_min_closer` of the office's pack winners are closer to it than the office AND the
    // office is more than `reach_ratio` × the nearest winner's distance away, beyond `reach_floor_miles`.
    // Google reviews on the office hub (§ Reviews): the five Places returns are stored whole; the page
    // shows only those at or above this rating. The section stays honest — it never claims to be every
    // review and links to the full list on Google — so a low one is simply not quoted on the page.
    'google_reviews' => [
        'min_rating' => (int) env('LAUNCHPAD_GOOGLE_REVIEWS_MIN_RATING', 4),
    ],

    'roadmap' => [
        'competitors_per_office' => (int) env('LAUNCHPAD_ROADMAP_COMPETITORS_PER_OFFICE', 10),
        'reach_ratio' => (float) env('LAUNCHPAD_ROADMAP_REACH_RATIO', 1.5),
        'reach_floor_miles' => (float) env('LAUNCHPAD_ROADMAP_REACH_FLOOR_MILES', 10),
        'reach_min_closer' => (int) env('LAUNCHPAD_ROADMAP_REACH_MIN_CLOSER', 2),
    ],

    'citations' => [
        'stalled_scan_threshold' => (int) env('LAUNCHPAD_CITATIONS_STALLED_THRESHOLD', 3),
        // A paid directory is "worth paying" only when its cost per SEO-value point is at or below this
        // ceiling (dollars per point). Above it, the recommendation is skip_paid.
        'paid_value_point_ceiling' => (float) env('LAUNCHPAD_CITATIONS_PAID_VALUE_CEILING', 0.5),
        // Default per-batch spend ceiling for PAID citations in a work order. Paid directories beyond this
        // total are deferred to the next batch; a per-tenant override can be passed to the builder.
        'work_order_paid_budget' => (float) env('LAUNCHPAD_CITATIONS_WORK_ORDER_BUDGET', 100.0),
        // A submitted citation the scan can't confirm live after this many passes flips to `unverified`
        // (operator review). A citation issued in this many work orders without resolving flips to `stalled`.
        'verification_cycle_threshold' => (int) env('LAUNCHPAD_CITATIONS_VERIFY_THRESHOLD', 3),
        'work_order_stall_threshold' => (int) env('LAUNCHPAD_CITATIONS_WORK_ORDER_STALL', 3),
        // A listing found before but not in this scan is marked lost only after this many consecutive misses
        // (one missed SERP is noise; two in a row is a finding).
        'lost_after_misses' => (int) env('LAUNCHPAD_CITATIONS_LOST_AFTER_MISSES', 2),
        // A scan run still open after this many minutes is treated as failed (the worker died), not running.
        'stale_run_minutes' => (int) env('LAUNCHPAD_CITATIONS_STALE_RUN_MINUTES', 30),
        // Cap on per-directory `site:` presence checks per location per scan (each is one DataForSEO call).
        'directory_query_limit' => (int) env('LAUNCHPAD_CITATIONS_DIRECTORY_QUERY_LIMIT', 40),
    ],

    /*
    |--------------------------------------------------------------------------
    | Deploy lag
    |--------------------------------------------------------------------------
    | How many hours the deployed checkout may sit behind origin/main before the
    | deploy-lag severity escalates from LATE (a deploy plausibly in flight) to
    | STALE (the pipeline looks stuck) — age-driven, the freshness-stamp model.
    | STALE is what surfaces the platform-level deploy-lag notice on the lobby.
    */
    'deploy_lag_stale_hours' => (int) env('LAUNCHPAD_DEPLOY_LAG_STALE_HOURS', 6),

    /*
    |--------------------------------------------------------------------------
    | Town pages — priority keyword sections
    |--------------------------------------------------------------------------
    | Up to `max_keywords` tracked keywords per site get their own drafted H2
    | section (+ two FAQ items) on town pages. How many a town carries follows
    | its population: at or above `full_population` all of them; at or above
    | `partial_population` only the first; below that none (nobody searches
    | "{keyword} {hamlet}", and the sections would only template the page).
    */
    'town_pages' => [
        'priority' => [
            'max_keywords' => (int) env('LAUNCHPAD_TOWN_PRIORITY_MAX_KEYWORDS', 3),
            'full_population' => (int) env('LAUNCHPAD_TOWN_PRIORITY_FULL_POPULATION', 10000),
            'partial_population' => (int) env('LAUNCHPAD_TOWN_PRIORITY_PARTIAL_POPULATION', 3000),
            // Two drafted sections for the same keyword on different towns must differ by more than the
            // town's name: above this word-trigram overlap the new section is refused as templated.
            'max_similarity' => (float) env('LAUNCHPAD_TOWN_PRIORITY_MAX_SIMILARITY', 0.5),
        ],
    ],

];
