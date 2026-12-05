# CLAUDE.md

Guidance for Claude Code (and humans) working in this repository.

## Container-reset durability protocol

The build container resets without warning to a stale checkout, destroying
anything un-pushed (this has caused work loss three times). These rules are
mandatory:

- **Push early, push always.** Create a fresh, uniquely-named branch at the
  start of every work item and `commit` + `push` after every coherent layer
  (a migration, a service, a test file). Never accumulate more than a few
  minutes of un-pushed work.
- **WIP-push before every pause.** Before asking the user anything, ending a
  turn, or arming a check-in timer, push a WIP commit — those pauses are
  exactly the reset window.
- **Verify state on every session start and after any anomaly.** `git fetch`,
  compare `HEAD` to `origin/main`, and check for missing files/branches. If the
  checkout is stale: restore to current `origin/main`, report the reset, and
  rebuild only what is genuinely lost — never build on a stale base silently.
- **PR descriptions carry the spec.** Write each PR body complete enough that
  the work could be rebuilt from it alone — it is the recovery record when both
  the container and the conversation context are gone.
- **Never force-push over unmerged commits.** Branch names are disposable;
  commits are not. Unknown unmerged work gets diffed against `main` and either
  cherry-picked to its own PR or deleted only after confirming redundancy.

## MCP write-verification protocol

MCP calls can drop mid-flight; a cut-off call's outcome is unknown (this has
caused "merged" reports for PRs that were still open). These rules are
mandatory:

- **No write is real until a read confirms it.** After every state-changing MCP
  call (merge, PR create, comment, branch op), immediately verify with an
  idempotent read — `merged: true`, the PR number exists, the comment is
  present. Never report success from the write attempt alone.
- **On any drop or error, re-read state before retrying.** Non-idempotent writes
  (PR creation) get an existence check first so a retry can't duplicate;
  idempotent writes (merge of an open PR) retry freely.
- **Status reports cite the verified read, not the attempted write** — e.g.
  "`merged: true`, squash `feae205`", not "I merged it".

## Project

PIT-Launchpad is a freshly scaffolded **Laravel 13** application. The Laravel
project lives at the repository root (`composer.json`, `artisan`, `app/`,
`routes/`, etc. are all top-level).

## Stack

| Concern        | Choice                                  |
| -------------- | --------------------------------------- |
| Language       | PHP 8.4+                                |
| Framework      | Laravel 13                              |
| Database       | PostgreSQL (`pgsql` connection)         |
| Sessions       | `database` driver                       |
| Cache          | `database` store                        |
| Queue          | `database` connection                   |
| Testing        | Pest 4 (`pestphp/pest`)                 |
| Asset bundling | Vite                                    |
| Code style     | Laravel Pint                            |

Because sessions, cache, and queues are database-backed, `php artisan migrate`
creates the supporting `sessions`, `cache`, and `jobs` tables out of the box.

## Common commands

```bash
# Dependencies
composer install
npm install

# Environment
cp .env.example .env
php artisan key:generate

# Database (PostgreSQL must be running and the database created)
php artisan migrate

# Run everything (server, queue, logs, Vite) together
composer run dev

# Tests
./vendor/bin/pest            # or: php artisan test
./vendor/bin/pest --filter=SomeTest

# Lint / format
./vendor/bin/pint            # apply fixes
./vendor/bin/pint --test     # check only

# Static analysis (Larastan)
./vendor/bin/phpstan analyse
```

## Testing conventions

- Tests are written with **Pest**, not the PHPUnit class style. Prefer the
  functional API:

  ```php
  test('it does the thing', function () {
      expect(true)->toBeTrue();
  });
  ```

- Feature tests live in `tests/Feature/`, unit tests in `tests/Unit/`.
- Shared setup, traits (e.g. `RefreshDatabase`), and custom expectations belong
  in `tests/Pest.php`.
- The test suite runs against an in-memory SQLite database and array drivers as
  configured in `phpunit.xml` — tests do not require a running PostgreSQL
  instance.

## Conventions

- Follow standard Laravel structure and naming. Run Pint before committing.
- Never commit secrets. `.env` is git-ignored; keep `.env.example` as the
  documented template (any new config key should be added there too).
- Add new database changes as migrations in `database/migrations/`.
- Before committing schema/model work, run the full gate: `migrate:fresh --seed`,
  `pint --test`, `phpstan analyse`, and `php artisan test` — all must be green.
- **Bump the version on every downloadable artifact.** When handing the user a
  new build of a distributable (the WordPress companion plugin zip, an Elementor
  template export, etc.), bump its version *first* — never ship a changed build
  under an old version. For the companion plugin that means all three in lockstep:
  the `Version:` header + `LPC_VERSION` in `launchpad-companion.php` and `Stable
  tag:` in `readme.txt`. Name the zip with the version (`launchpad-companion-<v>.zip`).

## Output format — Gutenberg blocks only (Elementor is not part of the system)

**Gutenberg core-block markup (`post_content`) rendered by the Launchpad block
theme is the ONE supported output format.** Elementor is not part of the system
going forward — do not build against it, do not add Elementor branches, and treat
any Elementor reference you find as legacy to be retired, not extended. Core,
service, hub, and location pages are all block-rendered today (via
`app/Publishing/Blocks/BlockContentAssembler`); the meta-blob's `elementor_data`
is `[]` for a block page and the companion plugin renders `post_content`.

Three **quarantined, still-live** Elementor references remain, pending their own
scoped retirement relays (each superseded but not yet removed). Do NOT expand
them; when you touch nearby code, leave them isolated:

1. **Service form-hero variant** — `PageConfig.hero_variant='form'` (operator
   toggle on `PageResource`) routes a service page through
   `MetaBlobAssembler::nativeBody` → `LibraryServiceComposer` + `FormHeroComposer`
   → a real `_elementor_data` tree (the block form-hero hasn't shipped). Every
   other service page is blocks.
2. **"Generate Brand" → Elementor Global Kit** — `app/Branding/BrandStudio` (the
   operator Generate-Brand action) pushes the Elementor Global Kit via
   `BrandKitAssembler`/`WordpressClient::upsertBrandKit`/`/brand-kit`. Superseded
   for styling by `StyleActivator` → `/style` (theme.json), but still wired.
3. **Kit-template / Theme-Builder mapping** — `app/Operator/Controls/TemplateMapping`
   (wired into `SiteResource`) + `MetaBlobAssembler::templateId` + `SiteTemplateMapping`
   + `app/PageBuilder/Template/*` + the plugin `/kit-template` route. Superseded by
   the block theme; the blob still carries a (usually null) `template_id`.

`app/PageBuilder/Native/NativeComposer` remains only as the fallback for a legacy
market-era location page pinned to neither `location_id` nor `parent_location_id`
(stored data pending re-push), and has live tests — not new-generation code.

## Domain model (§1 — foundation data layer)

The `§1` data layer is the multi-tenant control plane that builds and feeds
WordPress sites. It is schema + models only (no pillar features, WP sync, AI, or
UI). Key conventions:

- **ULID primary keys** everywhere (`HasUlids`); foreign keys use `foreignUlid`.
- **Backed enums** live in `app/Enums` and are applied as model casts — never
  store enumerated values as bare strings with magic values.
- **JSON columns** are cast to `array`.
- **Soft deletes** on `Content`, `ProofItem`, `MediaAsset`, `Silo`.

### Multi-tenancy

`Account` (1) — (N) `Site`. `Site` is the tenancy scope key; every
content-level table carries `site_id`.

- `App\Models\Concerns\BelongsToSite` applies a global `SiteScope` keyed on the
  resolved current site and auto-fills `site_id` on create. Use it on every
  site-scoped model.
- `App\Support\CurrentSite` is a request-lifetime singleton; resolve the tenant
  with `CurrentSite::id()` and set it via `CurrentSite::set($id)` (or the thin,
  swappable `ResolveCurrentSite` middleware). How a site is *selected*
  (subdomain, header, operator switch) is finalised in a later section.
- **Global records** (no `site_id`: `Account`, `User`, library-level
  `WireframeKit`) opt out by simply not using the trait. Use
  `Model::withoutGlobalScopes()` for cross-tenant/operator queries.

### Notes

- `Connection.credentials` uses the `encrypted:array` cast — no plaintext
  secrets at rest; `last_rotated_at` is the rotation hook.
- A single partial unique index enforces one `active` `VoiceProfile` per site.
- Two relationships are intentionally *not* DB-level foreign keys due to
  circular dependencies, populated after insert: `Silo.pillar_content_id` and
  `Keyword.target_content_id` (both indexed ULID columns).
- `database/seeders/DemoSeeder.php` builds one coherent demo tenant — the
  fixture later sections develop against.

## Onboarding wizard (§7a — surfaces)

`§7a` is the first §7 slice: the onboarding wizard's intake-collection flow — a
resumable, role-gated multi-step **Filament** form that populates a Site's §1
entities. The client dashboard, operator-admin observability, and the wizard's
silo-selection step (9) wait on §4/§5/§6 and are not built here. It lives under
`app/Onboarding/` (+ `app/Filament/Pages/Onboarding`) and builds on §1 alone.

- **Filament** is installed (`filament/filament`, panel at `/admin`); its
  published `public/` assets are gitignored (regenerated by
  `php artisan filament:upgrade`).
- **Vendors deferred** — GBP (`GbpProvider`, category-seeded checklist), Census
  (`CensusProvider`, demographics), and Claude voice (`VoiceSynthesizer`) sit
  behind capability-role interfaces with `Mock*` default bindings.
- **`IntakeCollector`** persists each bucket into §1 entities (Site + WP
  credential `Connection`, `SiteBranding`/`Location`, `Service`+`ServiceProblem`,
  `Market` w/ Census enrichment, `ProofItem`, targets/conversion, assets,
  `VoiceProfile` synth + activate). The WP plugin handshake is stubbed.
- **`OnboardingWizard`** tracks resumable progress (`OnboardingState`:
  current_step + completed_steps), enforces hybrid authorship via `RoleGate`
  (client does steps 2–7; operator does account/voice/launch), and gates launch
  on `CompletenessChecker` (branding, service, priority market, substantiated
  proof, conversion config, active voice, keyword anchor).
- `WizardStep` enum is the dependency-ordered step list; step 9 (silo selection)
  is a wired placeholder. The Filament page is the surface; the validation gate
  is the service layer.

## Page Builder content contract (§3a)

`§3a` is the content-contract half of the Page Builder — schema + validation
only. **No LLM generation, no WordPress communication, no SEO/render** (those
need §2 and the generation work). It lives under `app/PageBuilder/`.

- **Kits as data.** The two locked kits (`service-page`, `location-page`) are
  authored as JSON in `database/data/wireframe-kits/` and seeded as library-level
  `WireframeKit` records by `WireframeKitSeeder`. A kit's full schema lives in the
  `slot_schema` JSON column; `version`/`page_type`/template + SEO refs are also
  denormalised to columns, unique on `(site_id, page_type, version)`.
- **Typed value objects** (`app/PageBuilder/Schema`): `KitSchema` → `SlotDefinition`
  → `SlotConstraints`/`Cardinality`/`MediaConstraints`/`SlotCondition`. They
  round-trip losslessly to/from `slot_schema`. `WireframeKit::schema()` returns the
  parsed `KitSchema`; `Content` pins `wireframe_kit_version`.
- **Slot enums:** `SlotContentType`, `SlotRole`, `SlotSource`
  (`generated|grounded|entity|client|media`) in `app/Enums`.
- **Validation engine** (`app/PageBuilder/Validation`): `KitValidator` checks
  structure (required/length/cardinality/content-type), media presence/size/alt,
  and entity/grounding resolution; it returns a structured `ValidationResult`
  (never throws for expected failures). `ThinPageGuard` holds a page from publish
  when its proof slots resolve to zero entity content. `PublishEligibility`
  orchestrates both and parks a failing page in `ContentStatus::InReview`.
- **Entity resolution** (`app/PageBuilder/Entities/EntityResolver`) maps entity
  keys (e.g. `proof.substantiated`, `reviews.market`, `location.nap`,
  `conversion.primary_action`) to §1 model counts, dropping only the `SiteScope`
  for determinism. `jobcapture.radius` resolves to 0 until the Job Capture
  section ships (no such §1 model yet).
## Silo Creator (§4 — content-architecture skeleton)

`§4` turns a Site's Service Catalog + Targets into the silo tree (skeleton
only; §5 adds scored keyword targets → cluster pages). It lives under
`app/SiloCreator/` and builds on §1.

- **Auto-propose** (`AutoProposer`) runs two passes: `DeterministicProposer`
  (a `service_pillar` silo per `silo_role=pillar` service, its `ServiceProblem`s
  as candidate clusters) and `TopicalClusterer` (Claude-assisted clustering of
  problems + seed keywords into advisory themes → topical silos).
- **Proposals** are immutable value objects (`SiloProposal`, `RuleSet`,
  `ClusterCandidate`) in a reviewable `SiloProposalSet` (accept / edit / reject /
  merge), then `SiloCommitter` persists the tree (hierarchy, `Silo`↔`Service`
  mapping, rule_sets, pillars) in one transaction.
- **rule_sets** (`RuleSetSeeder`) seed `seed_terms` + `include_patterns` +
  `exclude_patterns` from service scope + problems (+ theme terms); §5 refines.
- **Viability guard** (`ViabilityGuard`) drops themes below a support threshold;
  **geo-neutral validator** (`GeoNeutralValidator`) rejects any silo/rule_set
  containing market/city/state terms (hard rule — geo lives only on location
  pages). `SiloCommitter` enforces it before writing.
- **Pillars** (`PillarFactory`) create/link a pillar `Content` stub per silo and
  pin `Silo.pillar_content_id`. **Internal linking** (`InternalLinking` +
  `silo_links` table) persists controlled cross-silo links; intra-silo
  pillar↔cluster/sibling links are derivable.
- **`wp_category_id` is left unset** — the §2 publish pipeline fills it (no WP
  push here).

### Integrations

- `App\Integrations\Claude\ClaudeClient` is the thin, swappable Claude seam
  (first use of the §2 adapter pattern). The default binding,
  `AnthropicClaudeClient`, uses the official Anthropic PHP SDK
  (`anthropic-ai/sdk`) with `claude-opus-4-8` + adaptive thinking; the model is
  configurable via `config/services.php` (`ANTHROPIC_API_KEY` / `ANTHROPIC_MODEL`).
  Tests bind a `FakeClaudeClient`, so no network call is made.
## Keyword Generator (§5 — directed targeting + tracking)

`§5` turns silos + rule_sets into a prioritized, revenue-weighted plan of
cluster targets and tracks whether they win. It lives under
`app/KeywordGenerator/` and builds on §1 (and §4's silos/rule_sets — read from
`Silo.rule_set`, seeded as fixtures here).

- **Vendors are deferred.** All external data flows through capability-role
  interfaces with a **normalized contract**: `App\Integrations\Serp\SerpProvider`
  and `App\Integrations\LocalGrid\LocalGridProvider`, with normalized DTOs
  (`KeywordMetrics`, `SerpResult(Set)`, `GridMetrics`). `Mock*` implementations
  are the default container bindings; real adapters bind later with no change to
  scoring/beatability/tracking.
- **Opportunity** = `(w_d·Demand + w_i·Intent + w_v·BusinessValue) × Beatability`
  (`OpportunityScorer`, weights default `.35/.25/.45`, value-heavy). Demand is
  log-scaled volume; a vanity guard down-weights high-volume / no-revenue
  informational keywords. Quick-win build order ≈ `Opportunity × (1 − Difficulty)`.
- **Beatability is lane-aware** (`BeatabilityEngine`): `LaneClassifier` →
  local_pack vs organic; `CompetitorClassifier` (national/aggregator/local/
  editorial); local lane scored **per (keyword × market)** from grid data;
  organic gated by a coarse, self-calibrating `SiteAuthority` tier (derived from
  `PositionSnapshot` history). Below a floor a keyword is parked unless flagged a
  long-play. Output: 0–1 multiplier + lane tag + rationale.
- **Gap coverage** surfaces uncovered keywords through the §7b `TargetQueue`
  (keywords with no `target_content_id`); the blog lane is fed by
  `BlogTargetQueue::sync` from the confirmed blueprint. (An earlier prescriptive
  `GapBrief`/`GapBriefQueue` subsystem — produced by `KeywordPipeline` but never
  consumed — was removed as dead code; the pipeline still writes opportunity /
  beatability scores back onto the `Keyword` rows.)
- **Position tracking** — `PositionSnapshot` time-series (organic series +
  per-market local series carrying `market_id`); `CannibalizationDetector` flags
  multiple owned URLs on one keyword.
- **Sampling cadence** — `Tiering` (value + market priority + lifecycle +
  volatility bump) and `CadenceScheduler` honor a per-tenant **budget ceiling**,
  degrading coverage/low tiers first and keeping forced event-triggers.
- `KeywordPipeline` runs discover → bucket (`Bucketer`, rule_set include/exclude)
  → score → gap end-to-end and writes scores back onto `Keyword` rows.

## Content Engine — Candidate funnel (§6a)

`§6a` is the first §6 sub-unit: it turns raw news intake (+ on-demand/backfill
sources) into scored, deduped, silo-routed, **draft-ready candidates** with angle
hints. Drafting (§6b), the review queue and publish (§6c) are **not** built here.
It lives under `app/ContentEngine/` and builds on §1 + §4.

- **Vendors deferred** — `App\Integrations\News\NewsProvider` and
  `App\Integrations\Embedding\EmbeddingProvider` (+ `OnDemandSourcePull`) with
  normalized DTOs and `Mock*` default bindings. Relevance scoring uses the §4
  `ClaudeClient` seam, contextually bound to the cheaper `scoring_model`
  (Haiku) for `RelevanceScorer`.
- **Pipeline** (`CandidateFunnel`): pre-filter (`PreFilter`) → same-story
  clustering (`SameStoryClusterer`) → relevance scoring → near-dup → routed
  candidates. `ingest()` for steady state; `backfill()` for first run.
- **Relevance** (`RelevanceScorer`, Haiku) is triple-duty: score + matched-silo
  routing (against §4 rule_sets, passed in-prompt) + advisory-angle hint, with a
  silo-match gate, a brand-safety/sensitivity gate, and a draft/borderline/drop
  band.
- **Geography** (`app/ContentEngine/Geography/`): `Footprint::forSite` reads the tenant's states + towns
  from its own records (offices, corporate state, markets, coverage towns) and rings them with the bordering
  states (`reactive.geography.ring`). The scorer prompt names the service area and asks for the story's
  `story_place`/`story_state`; `Footprint::classify` decides the `PlaceVerdict` IN CODE (footprint / region /
  outside / unknown — the model names the place, never the verdict). A named place sets `local_relevance`;
  `outside` drops at ingest (`reactive.geography.drop_outside`, reason `out_of_footprint`, the Omaha sewer
  backup on an NJ/PA brand); `region` is kept `general`; a placeless how-to is `unknown` and never a geography
  drop. Stamped on `meta.story_place` / `meta.place_scope`. `launchpad:report-candidate-geography` (read-only)
  scores the current backlog against the footprint — one narrow `PlaceExtractor` call per un-stamped row.
  **Generated feeds are state-scoped** (`feeds.generated.scope=states`, default): `GeneratedFeedReconciler`
  makes ONE Google News search per routable keyword over the footprint states by full name (`sump pump
  (Maryland OR "New Jersey" OR Pennsylvania)`) — a city-scoped search returns 0–3 items and a bare keyword
  returns national noise. `markets` is the legacy keyword × "City ST" shape; an unknown footprint falls back
  to it; every-market-held still generates nothing.
- **Coverage verdict** (`app/ContentEngine/Coverage/`): before any draft, `CandidateCoverage` checks every
  candidate for a LIVE post whose title reads as its topic (the candidate's headline AND its advisory angle
  are each tried against the live titles, the stronger passing match wins — a news headline rarely reads like
  an evergreen title, its angle usually does; each detector signal to its own floor — `coverage.twin_semantic`
  / `twin_overlap`; the funnel's `near_dup_of_content_id` counts when neither pairs; `meta.coverage.matched_on`
  records title | angle | link) and that post's Search Console standing (`PostStanding`, `gsc_url_daily` by path).
  No twin → `author`; a STRONG twin (`covered_semantic` 0.85 / `covered_overlap` 0.6) near the top
  (`covered_max_position`, `covered_min_impressions`) and no topical hook → `covered`; any other twin →
  `refresh`. The twin floor is `twin_semantic` 0.70 — read from a production `--nearest` pass (angle against a
  same-topic title scores 0.68–0.80 on the live model, an unrelated neighbour 0.61–0.67; overlap never clears
  0.31 for news). `launchpad:assess-coverage --nearest` prints every candidate's closest live post with both
  scores, floors ignored. Stamped on `meta.coverage` at ingest (`launchpad:assess-coverage`
  backfills, report-first); re-stamped daily (`--all --execute`, 05:40, after the GSC sync) and on demand from
  the Candidates board's **Re-check coverage** (`RecheckCandidateCoverage`, one queued job per site, state on
  the panel, polls while it runs — never inside a web request). The Candidates card shows the pill + twin + standing; a plain Promote is HELD on
  refresh/covered ("Promote anyway" overrides; `launchpad:generate-post --force` likewise). **"Refresh
  existing post"** → `RefreshPostForNewsAngle` → `NewsAngleRefresher`: ONE model call → a dated
  `.lp-news-update` block at the top (after the question-answer block when present) citing the outlet, a
  title/SEO proposal kept in `meta.news_refresh.proposal`, version +1, `RefreshEvent` NewsDevelopment,
  `needs_review`; the candidate is rejected "Folded into …" (`meta.coverage.folded_into`). Never automatic.
  A refreshed post carries a **refresh chip** through Approved → Publishing → Published
  (`BlogBoard::refreshBadge`: the latest of `meta.news_refresh` / `meta.question_refresh` names the kind, the
  row's `refresh_count` the count, "↻ Refreshed ×2 · news hook · Nov 20", detail on hover; the shared
  `ContentCard` carries it as `refreshed`). The Review card shows the full diff.
- **Near-dup** (`NearDuplicateDetector`): semantic similarity (embeddings, scoped
  to the matched silo) + keyword overlap; very-high vs a live page → **refresh**
  mark (don't duplicate) + operator alert; moderate → operator flag; low →
  proceed. Every dedup/refresh outcome raises an `OperatorAlert`.
- **First-run backfill** (`BackfillSplitter`): items older than the freshness
  cutoff (default 90d, tunable) become the **silo-discovery corpus**
  (`DiscoveryCluster`, never drafted); newer items flow normally.
- **§1 additions:** `RefreshEvent` (emitted later by §5/§6b/c) and
  `Content.source_name` / `source_url` + candidate fields (`matched_silo_id`,
  `angle_hint`, `relevance_score`, `local_relevance`). Candidates are `Content`
  posts (`reactive`, status `candidate`; borderline → `in_review`).

## Security, Credentials & Tenancy Ops (§9 — credential vault hardening)

`§9` makes the platform safe for real clients: how secrets are stored, rotated,
access-controlled, how tenants are isolated, and how it is all audited. It
builds on §1 only (no §2/§3/§5/§6 dependency) and lives under `app/Security/`.

- **Two secret tiers.** *Platform* secrets (`PlatformSecret`: app_key, database,
  r2, fal_key, anthropic_key) live in env, never the DB. *Per-tenant* secrets
  live on `Connection.credentials` (`encrypted:array`, `site_id`-scoped).
- **The headline — pre-client rotation gate** (`SiteLaunchGate`): a `Site` cannot
  go `live` while any `Connection` is `compromised` / unrotated-since-`exposed_at`,
  or any required `PlatformSecret` lacks a `platform_secret_rotations`
  attestation. `check()` is pure and returns a structured `GateResult`
  (per-credential `GateCheck` checklist, red-until-green). `SiteLauncher` is the
  only place a site flips to `SiteStatus::Live`, and only when the gate passes.
- **Rotation tooling.** `ConnectionRotator` does no-downtime **verify-before-revoke**
  (the new credential is checked via the `ConnectionVerifier` seam — mock default,
  real per-provider adapters bind later — *before* the old is replaced; only then
  is `last_rotated_at` stamped and `compromised` cleared). `AppKeyRotator`
  re-encrypts every `Connection` across an APP_KEY change (decrypt-old →
  re-encrypt-new at the raw column level, round-trip safe). Commands:
  `launchpad:rotate-connection`, `launchpad:rotate-app-key`,
  `launchpad:attest-platform-rotation`.
- **Staleness** (`ConnectionStaleness` + `launchpad:check-stale-connections`,
  scheduled weekly): flags credentials past a config-driven per-provider
  threshold (`config/launchpad.php`). Advisory only — **never auto-rotates**.
- **RBAC + masked reveal.** `ConnectionPolicy` gates view/reveal/rotate to
  operators (`UserRole::Operator`); clients never see credentials.
  `CredentialMasker` renders `••••` + last 4. `CredentialRevealer` is the single
  audited path to plaintext (writes `AuditAction::CredentialRevealed`, never the
  secret itself).
- **Tenancy isolation** is the §1 `site_id` global scope; §9 adds regression
  tests proving tenant A cannot read tenant B's `Connection`/`Content`/`Silo`/
  media rows.
- **Audit** (`Audit` → append-only `AuditLog`, update/delete rejected at the
  model): reveal, rotation, role change, and go-live write rows. Publish
  (`ContentPublished`) attaches at the §2 pipeline (hook noted in
  `AppServiceProvider`).
- **§1 additions:** `Connection.compromised` (default `true`) /
  `compromised_reason` / `exposed_at`; `platform_secret_rotations` and
  `audit_logs` tables; enums `PlatformSecret` / `AuditAction` / `CredentialType` /
  `SiteStatus`. RBAC `User.role` already existed (§1) — not duplicated.

## Control-Plane Publish Pipeline (§2)

`§2` is the path from an **approved** `Content` to a live WordPress page. It
renders images, assembles the consolidated meta-blob, and pushes to the
companion plugin's authed REST contract — ending at "pushed to WP / state
recorded." It builds on §1/§3a/§4/§6b/§9 and lives under `app/Publishing/` +
`app/Integrations/{Fal,Vision,Wordpress}` + `app/Jobs`.

- **Contract authority is the companion plugin** (`wordpress-plugin/`, separate
  codebase). Three upsert endpoints under `launchpad/v1`, each keyed on the
  control-plane **ULID** so retries are idempotent: `/content` (the consolidated
  meta-blob: `content_id`/kind/page_type/kit/slug/status/locked + `slot_payload`
  + `images` + `seo`), `/silo` (returns `wp_category_id`), `/redirects`.
- **WP REST transport** (`WordpressClient` + `WordpressClientFactory`): Basic
  auth from the per-site WP app-password `Connection` (decrypted via §9's vault,
  never logged); transient 5xx/timeout retry with backoff; idempotent by ULID.
- **Render pipeline** (`ImageRenderer` + `RenderCoordinator`, `RenderImage` job):
  fal generate → R2 under the **per-tenant prefix** (`TenantStorage`) → Claude
  **vision** alt-text pass → minted `ImageObject`. Hardened from the pilot: fal
  HTTP timeout + job timeout, **bounded retries → `render_failed` terminal**, and
  `launchpad:reset-render` to requeue. A failed **required** image blocks publish
  (no partial page); images serve from R2/CDN, never the WP media library.
- **Publish jobs** (Horizon-ready `ShouldQueue`, idempotent by ULID):
  `PublishContent` (the entrypoint §6c calls — drives `approved → rendering →
  publishing → published`, with `render_failed`/`publish_failed` surfaced branches;
  stores `wp_post_id`; fires §9's `ContentPublished` audit), `PublishSilo`
  (carries §4's `wp_category_id`), `PublishRedirects`.
- **Locked / locally-edited protection**: `PublishContent` never overwrites a
  `locked` or `locally_edited` page (or one the plugin reports skipped) — it skips
  with a surfaced warning.
- **Meta-blob** (`MetaBlobAssembler`): §3a slot values pass through keyed by slot
  key (the plugin's `lp/*` tags read them); the kit's `og_image` seo_binding picks
  the OG image; SEO is engine-owned (title/meta/canonical/robots/og/schema/
  breadcrumbs). NO ACF.
- **Adapters** (committed, mocked in tests): `FalClient`→`FalHttpClient`,
  `VisionClient`→`ClaudeVisionClient`, WP REST (Http-faked), R2 (Storage-faked).
  **§9's `ConnectionVerifier` is now WP-backed** (`WordpressConnectionVerifier`):
  rotation's verify-before-revoke pings live WordPress; non-WP providers stay
  permissive until their adapters land.
- **§1 additions:** `ContentStatus::Rendering`/`PublishFailed`;
  `Content.locked`/`locally_edited`/`last_publish_error`; `render_jobs` per-image
  fields (slot, seo_filename, alt/title/caption, required, attempts, width/height).
  `Silo.wp_category_id` (§4) is now filled by `PublishSilo`.

## Content Engine review queue + publish wiring (§6c)

`§6c` is the operator **review queue** — the command center where `needs_review`
drafts are triaged, edited, and approved into publish. It **closes the
pipeline**: approve → §2's `PublishContent`. So intake → draft → review →
approve → render → publish now runs end to end. It lives under
`app/ContentEngine/Review/` (logic) + `app/Filament/Resources/ContentReviewResource`
(surface) and builds on §1/§6a/§6b/§9/§2/§7a.

- **§6c ↔ §7 boundary:** §6c is the *queue itself* (the Filament resource);
  §7 is the cockpit around it (portfolio triage, dashboards, coverage
  workspace). §7 embeds this queue as its home base.
- **Logic in testable services** (UI-agnostic): `ReviewQueue` (the actionable
  status set — needs_review / in_review / render_failed / publish_failed —
  flagged-first ordering, filters), `AlertFlags` (derives the flagged-lane
  alerts from persisted upstream state + DB filters), `ReviewActions`
  (approve / reject / lock / bulk / edit-in-place).
- **Flagged-lane alert center** (`ReviewFlag`): render_failed (§2, blocks
  approve), unsupported-claim (§6b verification, warns), near-duplicate (§6a
  linkage), brand-safety (meta flag), on-demand (non-reactive trigger),
  relevance-band (in_review). Informational + filterable — never auto-rejects.
- **Approve → publish** (`ReviewActions::approve`): validates (a required-image
  `render_failed` hard-**blocks**; an unsupported claim **warns**), flips to
  `approved`, and **enqueues `PublishContent`** (§2's idempotent-by-ULID job —
  a refresh re-publish updates the same WP post). Bulk-approve applies the same
  guard per item.
- **Review detail** (`EditContentReview`): edit kit slots / body / SEO in place;
  saves route through `ReviewActions::saveEdits` so SEO merges into `meta`
  without clobbering the drafter's image specs.
- **Operator-only** (`ContentReviewResource::canAccess` → `UserRole::Operator`).
- **§1 additions:** `Content.reject_reason`, `Content.near_dup_of_content_id`
  (deferred-FK, populated by §6a's near-dup detection); `ReviewFlag` enum;
  `SiteStatus::Onboarding` (reconciling §7a's lifecycle with §9's enum).
- **Out of scope (→ §7):** portfolio triage, dashboards/funnel/stat-cards,
  coverage workspace, client performance dashboard, scheduled publishing.

### Draft-flow invariants (§6a→§6b→§6c)

- **Generation is never automatic.** A candidate becomes a draft only through an
  explicit operator action ("Generate post" on the Candidates *or* Review-queue
  screen) or the `launchpad:generate-post` command — both gated. There is no
  scheduled/auto-draft caller of `PostGenerator` / `DraftingEngine`, so the
  expensive **Sonnet** drafter + **fal** render fire only on a confirmed action.
- **The Filament action queues, the worker drafts.** "Generate post" dispatches
  the `GeneratePost` job (`GeneratePost::queue` stamps `meta.generating_at` then
  dispatches) and returns immediately — the Sonnet+fal call runs on the worker,
  off the web request, with no FPM timeout. `Content::generationState()` is the
  single state machine (`drafted`/`generating`/`failed`/`awaiting`) the surfaces
  read; the action hides while a job is in flight. The CLI command stays
  synchronous (no FPM clock on the console).
- **No draft, no transition.** `DraftingEngine` only flips a candidate to
  `needs_review` when the drafter actually produced content (post body / page
  slots). An empty payload leaves the row in place, stamps `meta.draft_error`,
  logs, and throws `DraftFailedException` (surfaced by the command + action) —
  never a silent `needs_review` with null body. `Content::hasDraft()` is the
  single drafted-vs-undrafted test; **approve and publish are both gated on it**
  (an undrafted item can never push an empty post to WordPress).
- **`draft_trigger` vs `draft_lane`.** `draft_trigger` (the `DraftTrigger` enum:
  `gap`/`news`/`on_demand`/`seasonal`/`backfill`) is *what* put the draft in the
  pipeline — directed vs reactive vs operator/calendar. `draft_lane` (free string)
  is finer provenance: the §5 quick-win **priority lane** (e.g. `local_pack` /
  `organic`) carried in from the gap brief for directed work, or `'reactive'` for
  news, else null. The review queue's "Lane" column shows `draft_trigger`.
- **Titles are original, not carried.** Google News appends `" - {Source}"` to
  item titles; it's stripped at ingest (`RssFeed::stripGoogleSourceSuffix`). The
  drafted post then takes the generated SEO title, not the publisher's headline.

### Page generation (the post flow's page sibling)

`kind=page` content generates through siblings that **share the hardened
mechanism** with the post flow and keep policy explicit per kind:

- **Shared core (single-sourced, neither kind reimplements):** `DraftCall` (the
  budget-fixed drafting client + fence/truncation-tolerant parse → `DraftAttempt`)
  and `DraftGuard` (thrown-call OR empty-payload → `DraftFailure` marker + log +
  throw, kind-aware; public `fail()` for kind-specific rejections). `VoiceResolver`
  is shared. Bound once via `ClaudeClientFactory`.
- **Page siblings:** `PageGroundingAssembler` (intake entities — services scoped
  to the page silo; offers/markets/proof/branding at the honest site level; +
  voice + kit), `PageDrafter` (kit-slot prompt → one JSON keyed by slot key),
  `PageDraftingEngine` (drafts in place, then **`KitValidator` is the acceptance
  test**: off-schema keys dropped, a structural failure surfaced via the guard;
  media presence + entity grounding stay publish-time gates), `PageGenerator`
  (draft → render image-slots via the reused `RenderCoordinator`).
- **Triggers (gated, never auto):** `launchpad:generate-page {content}` (+
  `--site=` to iterate a site's undrafted pages), the `GeneratePage` queued job
  (operator action on the `PageResource` rows; same generating-state machine as
  posts), and `launchpad:probe-drafter` works against a page via the common
  `attempt(): DraftAttempt` contract.
- Pages flow through the **same review queue + publish path** as posts
  (`hasDraft()` gates, `PublishContentService`/`MetaBlobAssembler` are slot-keyed).

### Questions lane (Search Console → blog candidates)

The blog lane's demand feed, under `app/ContentEngine/Questions/`. It reads the
first-party Search Console query store the daily `launchpad:sync-gsc` already fills
(`gsc_url_query_daily`; the platform-shared Google grant + `Site.gsc_property`) — no
vendor call, no credit.

- **`QuestionMiner`** aggregates per query over a trailing window (default 90 days)
  with GSC's own impressions/clicks/impression-weighted position (never re-weighted),
  keeps the question-shaped (`QuestionShape`: a question word or cost/vs intent, ≥3
  words, never the tenant's brand — read from the site), drops machine traffic
  (`BotQueryGuard`, any one rule: `zero_click` / `sudden_onset` / `implausible_ctr`,
  generic thresholds in `config/launchpad.php` `questions.bot`, applied per phrasing
  and again per clustered topic), attaches the ranking URLs and clusters near-identical
  phrasings (`QuestionCluster`, token-set Jaccard).
- **`QuestionCoverage`** gives each topic a verdict from where the site already ranks.
  The ranking URL resolves to our content by path — Launchpad's own active `Redirect`s
  are followed first (a retired `-N` duplicate 301s to its keeper), then exact slug, the
  slug minus a trailing `-N`, then the last segment (a category prefix). Our post in the
  top slots → *covered*; our post lower → *refresh that post*; the home page / hub /
  service page / a legacy URL / nothing → *author*, unless a live post reads as the same
  topic (embedding ≥ `twin_semantic` OR title overlap ≥ `twin_overlap`, each to its own
  floor) → refresh it. A URL whose row is retired (soft-deleted / unpublished) with no
  redirect → *orphaned*: listed, never filed (a new post would recreate the duplicate
  family).
- **`QuestionIntake`** plans (read-only) then applies: *file* a `source_name='questions'`
  post candidate (`DraftTrigger::Question`, evergreen, pinned to the silo the §5
  `Bucketer` routes it to, else the silo of the page already ranking for it
  (`routed_via` recorded); **a question neither claims is listed, never guessed**), *mark* the
  ranking post (`meta.question_refresh`), *already* re-stamps a standing candidate,
  *dismissed* (a rejected candidate) is never re-filed. Cap per run (default 15) counts
  file/mark/already only. **Nothing drafts on its own** — the operator still generates.
- **Refresh (`QuestionRefresher`, `RefreshPostForQuestion` job, `launchpad:refresh-question`)**
  on a marked post, one at a time from the board's "Refresh suggested" panel: ONE narrow
  model call → a direct-answer block at the top of the body (`.lp-question-answer`), a
  Q&A section at the end (`.lp-question-faq`) mirrored into the `faq` slot the plugin's
  FAQPage schema reads, and a title / SEO-title / meta proposal applied to the draft with
  the old values kept in `meta.question_refresh.proposal` (the review card shows the diff).
  The rest of the body is untouched; re-runs replace the blocks. Takes the drafting
  engine's refresh shape (version +1, `RefreshEvent` `SearchQuestion`, `needs_review`);
  approve → release → publish updates the same WP post. No images. Never automatic.
- **`launchpad:mine-questions {site|--all} [--execute] [--window=] [--top=] [--dropped]`**
  is report-first; the schedule runs `--all --execute` monthly (4th, 04:30). The
  Candidates board shows question candidates cap-exempt with an "Asked N× · pos" tag and
  a "Refresh suggested" panel of marked posts: open rows (idle / failed / refreshing / in review) first; a
  refreshed row inside the cooldown is folded under "N refreshed" leading with "✓ Refreshed Nov 7" and
  "Refresh again from Dec 7 · in N days"; past the cooldown it returns to the open list with a **Refresh
  again** button (the action refuses a second pass inside the cooldown). Every refreshed row carries
  **progress** (`RefreshProgress`): the question (impressions / clicks / impression-weighted position on this
  URL) and the page, over EQUAL windows — the days since the refresh (≤ 28) against the same days before —
  from `gsc_url_query_daily` / `gsc_url_daily` by path; each metric as a signed delta with direction
  (`RefreshProgress::metric`: position lower-is-better "▲ 17.2 better", counts "▲ +90 (+90%)", flat / no data
  named) and a per-row summary "N better · M worse" that colours the row; "early read" under a week;
  observed, never attributed. **Since** = `RefreshMarks::since`: the `republished_at` the publish path stamps
  on the mark when the refreshed content goes live (`RefreshMarks::stampRepublished` in
  `PublishContentService`), else the refresh itself. **Crawled since refresh** (`RefreshCrawlCheck`): Google's
  URL Inspection last-crawl time (the inspector cache + `page_index_states.last_crawled_at`, which the index
  sync now writes) against `since` → crawled / not_crawled / unchecked (inspection predates the refresh) /
  none, a "Google: …" chip with detail on hover; **Check Google now** → `ReinspectRefreshedPost` (one
  inspection, `GoogleIndexInspector::forget` bypasses the cache, verdict + crawl time written back);
  `launchpad:reinspect-refreshed --execute` daily 05:20 re-asks at `questions.crawl_checkpoints` (3, 10 days
  after the republish).

## Operator-Admin Cockpit (§7b — surfaces)

`§7b` is the operator's multi-tenant cockpit that wraps the §6c review queue:
monitor the pipeline across all tenants, and hand sites over to clients **through
the §9 gate**. Operator-only and internal. Logic lives in testable services under
`app/Operator/`; Filament surfaces are thin over them. Shipped in stages — **(a)**
portfolio triage + pipeline dashboards + the handover gate (this), then **(b)**
coverage/targeting workspace, **(c)** controls.

### Site lifecycle (locked)
`Onboarding →(wizard complete)→ Active →(operator handover, §9-gated)→ Live`.
Every install is a fresh blank WordPress instance the platform controls — so
**§2 publish is NOT gated on Live**: content flows to the blank instance from
`Active`. `Live` is the **client-handover** milestone, not a publish switch.

### Stage (a)
- **Portfolio triage** (`PortfolioHealth` → `SiteHealth`; `SiteResource`): every
  tenant with at-a-glance health — review backlog, job failures, published/week,
  §9 compromised credentials — most-urgent-first, click-through to the tenant's
  review queue.
- **Pipeline dashboards** (`PipelineMetrics`; widgets): stat cards, funnel
  (candidate → published), per-silo volume, published/week trend, job health —
  computed for the whole portfolio or a single tenant.
- **Site handover** (`SiteHandover` — THE invariant): the single guarded path to
  `Live`. Every path routes through §9's `SiteLauncher` (the sole writer of
  `SiteStatus::Live`) so the gate always runs and blocks until credentials are
  clean. **Stays-on-our-hosting** → gate → Live (same Connection). **Migrate-to-
  client-hosting** → re-point the WP Connection (new URL + fresh app password) →
  verify against the new host (a §9 rotation, verify-before-revoke) → gate → Live;
  the engine resumes there. `SiteWentLive` audited.
- **Panel gate:** the whole admin panel is operator-only via
  `User::canAccessPanel` (`FilamentUser`).

### §7b stage (b) — Coverage / targeting workspace
Manage what the engine targets. Services under `app/Operator/Coverage/`; Filament
resources are thin over them.
- **Target queue + gaps** (`TargetQueue`; `KeywordResource`): §5 keyword targets
  opportunity-sorted; **gaps** = uncovered keywords (no `target_content_id`),
  **queue** = priority-then-opportunity. Operator promote/demote sets a `priority`
  override on the keyword.
- **Silo management** (`SiloManager`; `SiloManagementResource`): view/edit §4
  silos with §4's `ViabilityGuard` surfaced — a thin silo (below the
  keyword-support floor) is flagged.
- **Position tracking** (`PositionTracking` → `KeywordStandings`): the §5 two-lane
  data — latest organic standing + per-market local-pack standings, a
  cannibalization flag (multiple owned URLs in one capture), and refresh-ROI
  markers (RefreshEvent count on the target content + the organic rank series).
- **§1 additions:** `Keyword.priority` (operator target-queue override).

### §7b stage (c) — Controls (engine configuration, per tenant)
The final §7b stage. Services under `app/Operator/Controls/`; Filament resources
thin over them. Completes the operator cockpit.
- **Connections** (`ConnectionsResource`): §9 connection management — credentials
  **masked** (`CredentialMasker`), explicit **audited reveal** (`CredentialRevealer`
  writes the audit row, plaintext only to an operator), **rotate** wired to §9's
  verify-before-revoke `ConnectionRotator`, compromised/unrotated gate flags.
- **Feeds** (`FeedControl`; `SourceResource`): view / add / remove / enable §6a
  source feeds; backfill/freshness tunables on the feed config.
- **Budget + cadence** (`BudgetControl`, `CadenceControl`; SiteResource action):
  set the §5 per-tenant budget ceiling; usage-against-budget **read-only**
  (metered billing deferred); the sampling-tier degradation order (C→B→A) shown.
- **Voice** (`VoiceControl`; `VoiceProfileResource`): view versioned profiles, the
  active version, which version is pinned on recent content; activate a version
  (archives the prior active).
- **§1 additions:** `Source.enabled`, `Site.budget_ceiling`.

## Client Performance Dashboard (§7c — surfaces)

`§7c` is the **client-facing** performance dashboard — a SEPARATE, white-labeled
Filament panel (id `client`, path `/portal`), client-gated and read-only. The one
client-facing surface. View-models under `app/Client/`; widgets under
`app/Filament/Client/Widgets/`.

- **Honest framing (hard constraint):** the dashboard demonstrates value without
  over-claiming. Refresh↔position is shown as **observed correlation** (refresh
  markers annotate the position trend) — **no causal claims, no stored/computed
  ROI-attribution field** (the `conversions` table has no roi/attribution/value
  column; `PositionTrends` emits only `series` / `refresh_markers` (dates) /
  `standings`). Leads are totals + trends, never per-action attributed. Guarded
  in code + tests.
- **Separate client panel** (`ClientPanelProvider`): client-gated via
  `User::canAccessPanel` (panel-aware — clients never reach the operator panel,
  operators never reach the client panel); **white-labeled per Account**
  (brand name / logo / primary color resolved dynamically from the client's
  Account — Launchpad is invisible); Account-scoped via `ClientAccess` +
  `ClientContext` with a Site switcher (session-selected, owned-only).
- **Leads/conversions headline** (`LeadsMetrics`; `LeadsHeadlineWidget`): total +
  weekly trend, from the **mock-first** GA4/GHL `ConversionProvider` seam →
  `Conversion` model.
- **Ranking gains + position trends** (`RankingGains`, `PositionTrends`): moved-up
  / newly-ranked keywords; organic series + SERP standings
  (primary/secondary/tertiary, as-of) with refresh markers as correlation.
- **Local grid heatmap** (`LocalGrid`; `LocalGridWidget`): per-market local-pack
  visibility.
- **Content/coverage + quick-wins** (`CoverageSummary`, `QuickWins`): published
  body of work per silo; early low-difficulty keywords that landed.
- **Performance card grid** (`PerformanceCards`; `PerformanceCardsWidget`): the
  *performance* face of the lifecycle card — per published page, its best
  position + refresh history + publish date.
- **§1 additions:** `Account` white-label fields (brand_name/logo_url/
  primary_color/accent_color); `Conversion` model + table (no attribution column,
  by design); enums `ConversionType` / `ConversionSource`; the `ConversionProvider`
  (GA4/GHL) mock-first seam.

## Social shares (jobs automatic; posts on publish, re-shares from the board; rain on its own)

`app/Social/`. Jobs are plumbing, posts are a decision. The approval that already exists is the approval:
a job share queues when the job publishes (`JobPublisher` → `ShareJobSocially`) — no interface, only a
"Shared" column on the Jobs table; a post shares on its first publish (`PublishContentService` →
`SharePostSocially`). Every other post share is a **re-share** and goes through the board
(`SuggestionBoard`, Operate → Shares), except heavy rain, which sends on its own.

- **Channels come from the posting provider, never typed in.** `SocialProvider::profiles()` →
  `ChannelSync` (daily `launchpad:sync-social-channels --all`, or Sync now on the board → the queued
  `SyncSocialChannels` job, one per site, state shown on the panel — a sync reads every listing's record and
  outruns a web request) upserts
  `SocialChannel` rows. A GBP profile is tied to a physical `Location` by place id, else address (street
  number + first street word), else the location's distinctive name words in the profile name, else the
  only location; an unplaceable GBP stays `unmatched` (location null) and never receives a share. A profile
  the provider drops is disabled, history kept. Facebook/Instagram are site-level.
- **Routing.** A job's GBP is the location serving its town (`LocationRouter`). A post's GBP locations come
  from the towns it names (`PostLocationRouter` over the `content_towns` tags: coverage area → served
  towns); a post naming no town goes to every location. Never a picker.
- **Composition** (`SocialComposer`) is deterministic from what the engine wrote: job → title + excerpt +
  brand-serving-town + primary photo + Learn-more link; post → question + direct answer + title, else title
  + meta description, + hero + link; an optional lead line first (the rain rule's storm line). Hashtags on
  Facebook/Instagram only. Every link UTM-tagged (`ShareLink`). `gbpQa()` builds the Q&A pair the card shows
  as a copy step.
- **Board** (`SocialSuggestion`: open / approved / skipped / auto). Suggested by: a question refresh
  publishing (`SuggestPostShare`), upward movement in Search Console (`Rules\MomentumRule`: trailing 7d
  impressions ≥ 2× prior with ≥ 30, position gain ≥ 3 inside the top 20, or first clicks ≥ 3 — snapshot on
  the card; a position / first-clicks swing needs `floor_impressions` (20) trailing impressions, a post inside
  `min_age_days` (28) is skipped, a post with a live twin in the duplicate report is HELD never suggested, at
  most `max_per_day` (3) per site per run strongest movers first, a news-lane post is marked "· news post, Oct 3"),
  or the operator's pick. One open suggestion per post; `reshare_cooldown_days` (60) after a
  share / decision unless manual. Approve with the ticked platforms → `SocialSharer::sharePost` (GBP to the
  TICKED offices: the card lists every office with a GBP that takes shares as a tick, pre-ticked to the post's
  routing — all when it names no town — and GBP ticked with no office is refused; the pick is saved on the
  suggestion's `location_ids`); Skip closes.
- **Plan ahead** (`SharePlanner`, Operate → Shares): re-shares laid out over a window (30 days default) — one
  published post per cadence slot (daily / alternate / Mon-Wed-Fri / weekly), the ticked networks and GBP offices,
  posts picked by hand or auto-filled (never shared first, then longest since; nothing inside the cooldown).
  Each GBP share gets a **spotlight town** (`SpotlightTowns`: a town the office serves, weighted to striking
  distance 4–15 on the latest town-rank read, a town with a page preferred, not repeated on the channel inside
  the window) as its opening line (`launchpad.social.spotlight.leads`) and, by choice, as the Learn-more
  target; the Page and Instagram keep brand copy (one audience across the footprint). `plan()` is read-only
  and every line is editable before `commit()`, which writes an approved `SocialTrigger::Planned` suggestion
  per item and dated shares (`SocialSharer::sharePost(..., $at, $perChannel)`; a capped day slides).
  "Scheduled" lists the next 30 days of queued shares, every trigger, with move / rewrite / cancel;
  `SendSocialPost` re-queues itself when `scheduled_for` moved (unique lock released before processing).
- **Rain** (`Rules\WeatherRule`, auto): the site's observed NOAA rainfall (`RainfallSeries`, the metric
  the rainfall board already syncs) ≥ `inches_1d` (1.0) or `inches_2d` (1.5) → one share per rain event
  (`event_days` 3). Per GBP location a separate weighted-random draw from the **rain pool**
  (`Rules\RainPool`: posts carrying `weather.terms`, `meta.social.weather` true/false pins), staleness-
  weighted, anything shared to that channel inside `weather.cooldown_days` (30) excluded; the Pages get
  one draw. The storm line (`weather.leads`, `{area}`) is drawn so it differs from the last one and is
  recorded in the snapshot. Recorded as an `auto` suggestion so the board shows what went and why.
  Observed rain only — there is no forecast source yet.
- **Schedule:** `launchpad:social-rules --all --execute` daily 06:10 (after sync-gsc); report-first
  without `--execute`. `SendSocialPost` (unique per row, one try) → `SocialProvider` → sent / failed.
- **Provider:** `UploadPostSocialProvider` when `UPLOAD_POST_API_KEY` is set (one agency Upload-Post account;
  a tenant's profile(s) in `Site.social_profile`, PICKED under Connections by a Super Admin from the account's
  profile list — `ProfilePicker` over `SocialProvider::accountProfiles()`, what each has connected shown, a
  profile another tenant owns greyed out, one profile per tenant; a text box only when the list can't be read.
  The account's profile list is cached a day and re-read by the sync job on the worker (`ProfilePicker::warm`);
  the Shares page reads only that cache — never a provider call inside a web request, the page polls.
  The Shares page shows the tenant's profiles and the assign-GBP-to-office control to Super Admins only; GBP per location via `gbp_location_id`, the Page
  from the profile's `facebook_page_id`, Instagram), else `MockSocialProvider` (records; `connect()` seeds
  profiles in tests). GBP rules: no phone numbers in the copy, the link is the Learn-more button not text,
  a job photo also goes to the location gallery. A new channel is capped at one post a day (overflow slides
  to the next days); a job share unsent after `stale_after_days` (7) is skipped. `SendSocialPost` retries a
  transient failure once after 10 minutes; a refusal fails at once. An unmatched GBP channel can be tied
  to an office by hand on the Shares page (`location_locked`, kept through syncs). A channel the operator
  sets aside (another brand's listing on the same Google account) is **ignored** (`ignored_at`, Super Admin,
  Shares page): listed under "Ignored", restorable, kept through syncs, never shared to — every channel
  pick goes through `SocialChannel::takesShares()` (enabled AND not ignored). The network label for Google
  Business Profile reads "GBP" on the surfaces. The Channels block is one summary row (Pages, "N GBP offices
  · M unmatched", ignored count, Sync now) with the office list behind a toggle that opens itself when a
  listing needs an office; a GBP pill reads `ChannelLabel::gbpPill` — brand initials + the office town
  ("SPG · Trooper"), Google's title kept for another brand or when it names a different town than the office
  ("SPG | Spring City → Phoenixville"); hover for Google's title + address.
- **Not yet:** share markers on the client position trend, Instagram image sizing, the GBP Q&A API, a
  forecast feed.

## Hiding posts from search (noindex, never a take-down)

`Content.noindex` (+ `noindexed_at`, `noindex_reason`) hides a LIVE post from search engines without deleting,
unpublishing or redirecting it. `MetaBlobAssembler` reads the column on every assemble (`seo.robots` =
`noindex, follow`), so a repush or regenerate never drops it; the companion plugin's `Seo\Head` emits the robots
meta, the content store writes `_lp_noindex`, and the sitemap skips `_lp_noindex = 1` (plugin ≥ 0.9.60). The
IndexNow ping and the Stuck-pages UNBLOCK lane skip hidden posts. `launchpad:noindex-posts --site= --slug=* |
--file=` is PLAN-first (one line per slug; any BLOCKED line — not a live post of the site, named twice, locked /
locally edited, never pushed — and nothing applies), `--execute` flags + re-pushes in throttled waves, `--undo`
restores (no slugs = the whole hidden list), `--list` prints the hidden list. Reversible per post.
