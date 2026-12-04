=== Launchpad Companion ===
Requires at least: 6.6
Requires PHP: 8.0
Stable tag: 0.9.60
License: GPLv2 or later

The receiver on each client site for the Launchpad control plane. It implements
the control-plane↔WordPress contract: authed REST upserts, consolidated
slot-blob storage, core Gutenberg block markup stored as the page's post_content
(rendered by a block theme — no page builder), native SEO, a managed sitemap,
and 301 redirects. No page builder, no SEO plugin, no ACF, no media-library
import — images are served from R2/CDN URLs in the payload.

== Changelog ==

= 0.9.60 =
* Hidden-from-search posts: a push whose `seo.robots` carries `noindex` stores `_lp_noindex = 1`; the content
  sitemap skips those posts (they stay published and reachable; the robots meta already honoured the
  directive). The undo push clears it. No contract change.

= 0.9.59 =
* Lead-form cards: a page may carry its lead form in the hero (home, office hub, town pages) as a light
  card on the primary band (`.lp-hero-form-card`); the embedded iframe fills the hero and prose form
  cards. Which form a page shows is still the control plane's `form_embed` — no contract change.

= 0.9.58 =
* A job post renders the town's official local sources (municipality, county, FEMA flood map) under
  the write-up as a short list of plain https links when the control plane sends them — the same
  citations the town page carries.

= 0.9.57 =
* A redirect push purges the full-page caches (shared CachePurge with the style push, plus Nginx
  Helper / FlyWP / a `launchpad_purge_page_cache` hook for host snippets): a cached 301 kept
  serving the OLD rule for a path after it changed. The /redirects response reports
  `page_caches_purged`.

= 0.9.56 =
* /redirects/foreign: a hit / 404 log table (301 Redirects Pro's wf301_redirect_logs) is never read as
  rules (reported under skipped_tables); the regex flag is trusted only for a real truthy value — "no",
  "0", "off" and "" are plain rules (every one of 262 real rules was being flagged as a pattern).

= 0.9.55 =
* GET /redirects/foreign (authed, read-only): the redirect rules OTHER plugins on the site hold, read
  straight from their database storage — 301 Redirects / 301 Redirects Pro tables, Redirection items
  (JSON destinations, regex flag), Safe Redirect Manager rules, and any `*redirect*` table or option
  by shape — normalized to {from, to, code, hits, source, regex}. The migration path off a third-party
  redirect plugin whose UI is broken; the companion's own map is excluded.

= 0.9.54 =
* SECURITY — the REST write gate now refuses any request WordPress resolved to no user, whatever
  an install-side capability filter says (observed live: every launchpad/v1 route accepting
  unauthenticated requests on one site). GET /auth-check (public) reports `gate`: the current user
  id, whether the raw capability check passes for THIS request, the gate verdict, and the names of
  the callbacks hooked to user_has_cap / map_meta_cap / determine_current_user /
  rest_authentication_errors — so an open gate is diagnosed with a read, never a write.

= 0.9.53 =
* GET /status reports `footer_hq` (the corporate state + Contact link the footer swaps on, from the
  stored profile) and, with `?path=/trooper-pa/`, that page's stored post id / status / page type /
  state / whether a push has landed — read-only, no secrets; the ground truth for a "footer did not
  swap" diagnosis.

= 0.9.52 =
* Conditional footer address: on a location page whose state (`_lp_state`, pushed with the
  content blob) is not the corporate state (site profile `hq.state`), the footer shows the
  headquarters line — "{Brand} corporate headquarters. For billing and mailing inquiries, please
  visit our Contact & Billing page." (linked) — instead of the corporate street address, so an
  out-of-state office page carries no competing home-state geo signal. Every other page keeps
  the address line exactly as before.

= 0.9.51 =
* POST /post/retire: trash an unmanaged (legacy) post by its path — the remove step of the legacy-twin
  consolidation (`/foo-2/`, `/foo-8/` → the earner). Refuses a Launchpad-owned post (that is
  /content/delete) and any path the redirect map does not cover, so a retire can never 404 a URL Google
  holds; trashes rather than force-deletes, so it is recoverable. Resolves the post through the rewrite
  rules, falling back to the slug hierarchy on a site with plain permalinks. (Supersedes an unreleased 0.9.50.)

= 0.9.49 =
* /content/diagnose no longer fatals: the diagnostics class imported EditGuard from the wrong namespace,
  so every read of a found post answered HTTP 500 (the control plane's "Live URL matches: ?"). It also
  reports post_type, the parent WordPress actually holds (id / slug / status / type / Launchpad id) beside
  the parent Launchpad asked for, and whether WordPress serves the permalink it prints
  (`permalink_resolves`) — the facts behind a nested town URL that 404s while the flat one loads.

= 0.9.48 =
* Job capture: past jobs from the phone — a typed address places the job, the work date dates the post.

= 0.9.47 =
* "Areas we serve" map: drawn server-side as inline SVG from the pushed county/town geometry, replacing
  Leaflet over CARTO basemap tiles. CARTO now requires an API key for those tiles and was stamping
  "API KEY REQUIRED" across live customer maps. The geometry is ours (Census TIGERweb, on the meta blob),
  so nothing is fetched to draw it: no 147KB script, no stylesheet, no tile CDN, no key. Counties and
  towns take the brand's own colour tokens, town click-through becomes a real crawlable link rather than
  a JS handler, and names ride as <title> for hover and screen readers alike. It renders into the mount
  the control plane already publishes, so every existing page gets the new map on its next request with
  no re-publish. A page with no geometry renders no figure and keeps its text town list.

= 0.9.46 =
* Air quality: the card is now per-tenant opt-in. The block theme carries a "Local conditions" template
  part in the footer, so without a switch the card would appear on every site the theme updates —
  including the ones an air reading says nothing useful to. The control plane pushes `air.enabled` on the
  site profile (Console → Corrections → Local air quality card), and the shortcode renders nothing until
  it is on. A shortcode carrying its own lat/lng is a deliberate placement and still renders.
* Site profile: `air` added to the profile whitelist — an un-whitelisted key is dropped silently, and the
  card would never have rendered.

= 0.9.45 =
* Air quality: new `[lp_air_quality]` shortcode — a live local air-quality card for any widget area,
  block or template. Reads the coordinates the control plane already pushes for the weather banner,
  fetches Open-Meteo's air-quality API itself (free, no key) and holds the reading in a one-hour
  transient, so a busy site makes one request an hour rather than one a visit. Shows the US AQI with the
  EPA's own band and colour, PM2.5 and ozone, and the hour the reading was taken — an index is a
  measurement with a timestamp, so the card says when, never "the air here is good" as a standing claim.
  A failed fetch renders nothing and is cached briefly so a down API is not hammered.

= 0.9.44 =
* Redirects: disable WordPress core's 404 "guess permalink" redirect. It 301'd any unknown URL to a live
  page whose slug matched the last segment, so a dead `/bedminster-nj/washington-nj` landed on
  `/hackensack-nj/washington-nj` — a different town (Washington exists in four NJ counties). The control
  plane's redirect map is the only redirect authority; a dead path it does not cover now 404s.
* Sitemap: render `/sitemap.xml` (and the content / jobs children) before core's canonical redirect, so the
  URL robots.txt advertises answers 200 directly instead of a 301 to `/sitemap.xml/`.

= 0.9.38 =
* Job Capture sitemap: publish a dedicated `/sitemap-jobs.xml` child (added to the sitemap index) listing
  only quality-passing published `pig_job` posts — a real photo (featured image), a substantive write-up,
  and a resolved city. Thin jobs are kept out so Google is never handed doorway-style stubs, and operators
  can watch job indexation in isolation in Search Console without it diluting the core-content coverage.
  Rewrite rules are re-registered + flushed on upgrade so the new URL resolves without a manual permalink
  re-save. No behavior change for page/post content.

= 0.9.37 =
* Elementor cleanup: remove the legacy Elementor lp/* dynamic-tags subsystem (the `elementor/dynamic_tags/register`
  hook, `TagManager`, and the `render/dynamic-tags/*` tag classes). It was a guarded no-op superseded by the
  block shortcodes (the version-independent binding path) — Gutenberg blocks are the only supported output
  format. No behavior change on a block theme; no content repush needed.

= 0.9.36 =
* Self-heal the service capability on a MIGRATED/cloned site. The existing upgrade repair only re-runs on
  a version change, but a site migration (e.g. Duplicator) copies the `lpc_version` option in the DB dump,
  so the version matches and the gated repair never fires — leaving a service role that carried over without
  `lp_manage_content`, which 403s the `launchpad/v1/*` endpoints ("Sorry, you are not allowed to do that")
  even though the Application Password is valid. A cheap roles-only re-grant now runs on every request
  (`init`, so REST too), repairing that case with no manual reactivate. Fixes Job Capture pushes 403-ing
  after a client-hosting migration.

= 0.9.35 =
* Job Capture (§10): register the `pig_job` custom post type + prefixed `pig_city` / `pig_service`
  taxonomies (public, has_archive, show_in_rest — so jobs are indexable URLs and appear natively in
  block-theme and page-builder query loops). Adds the authed `launchpad/v1/job` + `/job/delete` REST
  endpoints (ULID-keyed, idempotent upsert; images sideloaded to the media library and deduped, primary
  becomes the featured image), and two render paths — the `[pig_jobs]` shortcode and the server-rendered
  `launchpad/pig-jobs` block (both filterable by city/service). Job posts carry a "managed by Launchpad"
  editor notice, since control-plane edits win on the next sync.

= 0.9.34 =
* Mobile header menu: the header now emits a CSS-only hamburger toggle (a checkbox + label beside the
  brand), so the main nav is reachable on phones — previously the nav was simply hidden below 860px with
  nothing to open it. No JavaScript (works even with the script-delay optimizer active); pairs with the
  Launchpad Blocks theme 0.44.0 CSS that shows the hamburger and drawers the nav on small screens. Renders
  live from the pushed site profile — no content repush needed after updating the plugin + theme.

= 0.9.33 =
* Connection diagnostics: the public `launchpad/v1/auth-check` response is now sent `no-store` /
  no-cache. It's a public GET, so an edge/CDN (Cloudflare) or a WP page cache could store it and later
  serve a STALE body — reporting a phantom "Authorization header stripped" long after the real cause was
  fixed. The no-cache headers keep every layer from storing it, so each probe reflects the live request.

= 0.9.32 =
* Connection diagnostics: new PUBLIC `launchpad/v1/auth-check` endpoint reports whether the
  `Authorization` header actually reached WordPress, so the control plane can tell a header STRIPPED in
  transit (Cloudflare edge, or nginx / FastCGI / some managed hosts) apart from a genuinely wrong
  Application Password — two causes that both surface as an opaque HTTP 401. It returns only arrival +
  environment flags (scheme, reflected username, Application-Passwords-available, SSL, version); never a
  secret, and no more of an auth oracle than WordPress's own Basic-auth 401/200.

= 0.9.31 =
* Redirects: honor a 4xx code (e.g. 410 Gone) in the redirect map — the handler now emits the status +
  no-cache headers and stops, instead of attempting a destination-less `wp_safe_redirect`. Lets the
  control plane FLUSH a dead or out-of-footprint legacy URL from the index (Stage 8.2), not only 301 it.
  A row with `code >= 400` needs no `to_url`; 301/302 behavior is unchanged.

= 0.9.30 =
* Accessibility (iframe title): every rendered `<iframe>` now carries a title (its accessible name) —
  WCAG 4.1.2 / Lighthouse "frame has no accessible name". The Launchpad-generated map embed gets
  `title="Location map"`, and an operator-pasted lead-form embed that omits a title has `title="Contact
  form"` injected (a provider that already set one is left untouched). Both render live, so this applies
  site-wide on update with no content repush.

= 0.9.29 =
* Accessibility (heading order): footer column headings are now `<h2>` (were `<h5>`), so the footer no
  longer skips heading levels after the page content — a WCAG 1.3.1 / Lighthouse "headings not in
  sequentially-descending order" fix. The visual size is unchanged (a new `.lp-fcol-title` class carries
  the styling, independent of the heading level). Footer renders live, so this applies site-wide on
  update with no content repush. (Page-body heading fixes — location "areas" county h5→h3 and legal
  subheads h3→h2 — ship control-plane side and take effect on the next repush.)

= 0.9.28 =
* Accessibility (brand contrast): the palette gains an `accent-ink` role — the brand accent darkened
  just enough to read as small TEXT on the light page surface — and BrandPaint now re-declares it as
  `--wp--preset--color--accent-ink`. Eyebrows, meta lines, review stars, team roles and contact labels
  bind to it instead of the raw accent (a mid-tone that failed WCAG 4.5:1 as text). On-accent / on-button
  text is now the WCAG max-contrast choice, so a CTA button with a mid-tone fill (e.g. orange) gets
  legible near-black text rather than a sub-4.5:1 white. Bundled curated-palette mirror updated in lockstep.

= 0.9.27 =
* Performance: delay heavy THIRD-PARTY scripts until first user interaction, so they stop starving the
  critical path on throttled connections (the download — not execution — is what blocks first paint).
  Default host allowlist: Google Maps JS API, the LeadConnector chat widget CDNs, Google Tag Manager,
  and Cloudflare Insights. Matched `<script src>` tags become inert `type="text/plain"` placeholders and
  a tiny loader re-runs them, in order, on the first scroll/click/key/touch (idle + 8s fallback). Only
  full frontend HTML GET responses are touched; first-party/theme/critical scripts are never matched.
  Filterable: `lpc_delay_script_hosts` (adjust the list) and `lpc_delay_scripts_enabled` (off to disable).

= 0.9.26 =
* Footer: replace the platform tagline in the footer bottom bar with an agency credit
  ("Site designed & managed by Pump It Up Marketing"). Filterable via `launchpad_footer_credit`
  (return '' to remove, or HTML to link/white-label).

= 0.9.25 =
* IndexNow: serve the control plane's verification key at /{key}.txt (received via the authed
  launchpad/v1/indexnow-key endpoint) so IndexNow (Bing / Yandex / Seznam / Naver) accepts URL pings.
  No SEO plugin required; complements the existing /sitemap.xml.

= 0.9.24 =
* Fix (continuation of 0.9.23): on a MIGRATED site the `launchpad-sync` service user already exists, so
  the installer never recreated it with the service role — and its role/caps could have drifted in the
  move, so the control plane still hit a 403 even after 0.9.23 patched the role. The installer now
  re-asserts `lp_manage_content` directly on the service USER (usermeta — independent of the role and
  immune to role-cache staleness) and re-adds the service role if missing. The self-heal now runs on
  `init` (not just `admin_init`), so it fires for REST requests too — the connect attempt itself repairs
  the user. No manual role editing, no rebuilding the user.

= 0.9.23 =
* Fix: the service capability (`lp_manage_content`) could be lost when a site is migrated to a new host
  (Duplicator re-imports the DB, so the `launchpad_service` role's stored caps come along, but a plugin
  re-activation never re-writes an existing role — `add_role()` is a no-op when the role exists). The
  control plane then failed to connect with a 403 despite a valid app password. Activation now patches an
  existing role's capability explicitly, and the plugin self-heals on update (re-runs the install routine
  once when the stored version changes) — so a moved site is repaired by updating or reactivating the
  plugin, no manual role editing.

= 0.9.22 =
* New `lp_area` town taxonomy (§B). A blog post is now tagged, at publish, with every coverage town it
  references — the control plane extracts these and sends them in the meta-blob's `towns` array, and the
  plugin registers the queryable `lp_area` taxonomy and assigns the town terms (find-or-create, re-push
  authoritative). This makes the town a queryable dimension so a location / areas-served page can list the
  posts about its town alongside its reviews and jobs. Registered on activation and `init`.

= 0.9.21 =
* Grouped services menu — the header services bar now renders a hub's child service pages (its spokes)
  as a hover/focus dropdown beneath it, reflecting the operator's service grouping. Driven by a nested
  `services` payload from the control plane (each item may carry a `children` list); the footer and main
  nav stay flat. On touch/mobile the spokes fold inline after their hub instead of a dropdown. Pairs
  with the control-plane author-declared grouping (block-theme CSS bump to 0.37.0).

= 0.9.20 =
* Page diagnostics — an answer to "I pushed it but the live page is wrong / the URL has a -2/-3 suffix."
  New read-only endpoint GET launchpad/v1/content/diagnose (by control-plane ULID + expected slug)
  reports the actual post state: id / status / slug / permalink, whether a push would be SKIPPED
  (locked or locally-edited — the #1 cause of "content never updates AND the slug never gets reclaimed",
  because the upsert bails before writing the body or reclaiming the slug when a page is protected),
  slug DRIFT and which post is squatting the clean slug (and whether the reclaim can take it back), and
  the duplicate-by-ULID count. Nothing is mutated.
* The /content upsert now returns `skip_reason` (`locked` | `locally_edited`) whenever it skips a
  protected page, so a repush that no-ops explains itself instead of silently doing nothing.

= 0.9.19 =
* Severe-weather alert bar now paints in the brand's ACCENT (highlight) role instead of a fixed dark
  blue, so it stands out and tracks the active variation — the orange in Bold & Direct (#E4572E), the
  safety-orange in Slate, etc. It uses the same --wp--preset--color--accent / --on-accent variables
  BrandPaint emits (with a strong-orange fallback for classic themes), plus a heavier weight and a drop
  shadow to make it pop. The CTA chip inverts to accent-on-white for contrast.

= 0.9.18 =
* Brand push now paints deterministically. On some installs the /style write into WordPress's USER
  global-styles post never surfaced in the computed global stylesheet — the front end (and the
  server-side readback) kept emitting the theme's BASE theme.json palette, so an operator picked a
  variation (e.g. Forest) and the site stayed on the base blue while every push flag read green (the
  write genuinely succeeded; the merge just didn't reflect it). /style now also stores the resolved
  palette + shape tokens (lp_brand_paint), and a new front-end layer (BrandPaint) re-declares them as a
  late :root override of the block theme's --wp--preset--color--* / --wp--custom--* variables — which the
  theme's blocks already consume — so the chosen colors render regardless of the global-styles merge.
* The /style response now reports active_colors as what the front end will actually paint (the stored
  palette), with the raw computed stylesheet kept alongside as merged_colors for diagnostics.
* Resilience: when a push arrives as a bare slug and the deployed theme's styles/{slug}.json carries no
  palette to read, the paint falls back to a bundled mirror of the locked curated palettes, so colors
  land without a control-plane or theme redeploy.

= 0.9.17 =
* Brand push now purges the full-page caches so the new colors actually re-render. A block theme inlines
  its global-styles CSS into every page's <head>, so a caching plugin (or host/CDN page cache) kept
  serving the OLD colors after a /style write even though the write took and the theme.json caches were
  clear — the "colors didn't change from the dashboard, but editing in wp-admin works" report (a wp-admin
  save runs the editor's purge path; our REST write did not). After writing the global styles, /style now
  fires the well-known page-cache purges (LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest
  Cache, Cache Enabler, SG Optimizer, Breeze, Autoptimize, Kinsta) defensively — a no-op on a site with no
  cache plugin — and returns `page_caches_purged` (the layers it cleared) in the readback, so a still-stale
  page pins on a cache we don't control (an external CDN / the browser) rather than on the write.

= 0.9.16 =
* Style-variation push now self-verifies. After writing the theme.json global styles, /style thoroughly
  invalidates the merged-theme.json caches via the canonical wp_clean_theme_json_cache() (the previous
  partial clear left a persistent object cache serving the OLD global styles — a push that "succeeded"
  while the site kept its old colors), then reads back the live preset colors WordPress will actually
  paint and returns them plus an `is_block_theme` flag. /status reports the same two fields. This makes
  a "colors didn't change" report decidable at the source: the readback either reflects the new
  variation (so any remaining old hue is a page/CDN cache) or it doesn't (the write didn't take), and a
  non-block theme — where theme.json global styles are inert — is flagged instead of reported as a
  phantom success.

= 0.9.15 =
* Canonical permalink is now enforced on every /content upsert. WordPress' wp_unique_post_slug()
  silently appended -2/-3 to post_name whenever a stray post still held the desired slug, drifting the
  live URL away from the control-plane permalink after a take-down / re-push (e.g. `doylestown-pa-3`
  with nothing in Trash). Fix: (1) keep exactly one post per control-plane ULID — force-delete any
  duplicate strays on upsert; (2) reclaim the exact slug from any remaining squatter (control-plane-
  owned / draft / trashed) and set post_name back to the canonical value in the final post_parent
  scope; (3) /content/delete now removes EVERY post carrying the ULID, not just the first. A re-push of
  an already-drifted page corrects its URL. The upsert response now echoes the final `slug`.

= 0.9.12 =
* URL nesting for location pages. /content now accepts `parent_content_id` (the parent hub's
  control-plane ULID); the store sets WordPress post_parent from it so a town page nests under its
  location hub (e.g. /montclair-nj/springfield), and post_name is now taken from the slug's LAST
  segment (the full path rides in `slug`). Order-independent: a child pushed before its parent stores
  the parent ULID as meta and is adopted when the hub arrives; a cleared parent detaches to root. This
  is what lets duplicate town names across locations coexist at distinct nested URLs.

= 0.9.11 =
* [lp_footer] bottom bar renders the profile's `legal_links` (Privacy / Terms) beside the
  copyright line — data-driven, only pages that exist. The control plane's site profile now
  also puts Areas We Serve in the header main nav.

= 0.9.10 =
* /content now accepts `form_embed` — the page's lead-form embed (a GHL iframe, operator-configured
  on the control plane). Stored as post meta (`_lp_form_embed`) and rendered by the new [lp_form]
  shortcode, which the pushed block markup places in the Contact form section. Kept out of
  post_content because kses strips iframes on save. Absent/empty clears it.

= 0.9.9 =
* New authed endpoint POST launchpad/v1/content/delete — force-deletes a Launchpad-managed post by
  its control-plane ULID (server-side wp_delete_post, bypassing trash to free the slug). The control
  plane's take-down / reset / site-delete now route through this instead of the core /wp/v2 DELETE,
  which the launchpad_service role can't authorize (it holds lp_manage_content, not delete_post) and
  which security plugins commonly block. Idempotent: an already-absent post reports success.

= 0.9.8 =
* /content now sets the home page as WordPress' static front page (show_on_front=page,
  page_on_front) once it's PUBLISHED — a preview-push (draft) never repoints the front page.
* [lp_footer] drops the "Service Areas" column — the home page's areas map + grouped cities
  cover it, so the footer no longer repeats a curated county/town list.

= 0.9.7 =
* [lp_header] now renders a slim SERVICES sub-bar below the main menu (.lp-header-services)
  from the site profile's `services` links — direct navigation to service pages without
  cluttering the primary nav. Hidden when there are no service pages. Inherits the header
  tone (dark/light).

= 0.9.6 =
* [lp_header] now renders a `lp-tone-dark` / `lp-tone-light` class from the site profile's
  `header_tone` (control-plane picks dark vs light for the uploaded logo). The block theme
  styles the whole bar off it (`.lp-header:has(.lp-tone-dark)`). Defaults to light.

= 0.9.5 =
* /content now accepts `service_area_map` — the "Areas we serve" interactive-map geometry
  (served-county polygons + tiered town points). Stored as post meta (`_lp_area_map`) and
  printed as a `window.lpAreaMap` global in the footer for the block theme's Leaflet init.
  Kept out of post_content because kses strips embedded geometry. Absent/null clears it.

= 0.9.4 =
* POST /style now also accepts an inline `theme_json` payload — a per-tenant DYNAMIC style
  variation (the logo-derived "Your brand colors") that has no styles/{slug}.json file in
  the theme. When `theme_json` is present it is written to the user global-styles post
  directly; otherwise the curated slug is read from the active theme as before. Idempotent.

= 0.9.3 =
* Added the universal header/footer chrome. New POST /site-profile stores the pushed
  per-tenant brand + NAP + navigation (phone, emergency flag, hours, service/area/
  company links) into the lp_site_profile option; new [lp_header] / [lp_footer]
  shortcodes render it as semantic .lp-* markup for the block theme's header/footer
  template parts (styled by the theme's assets/theme.css). A block-theme template part
  can't express per-tenant NAP statically — this is the injection path. Degrades to the
  WordPress site title with no phone/nav when no profile has been pushed.

= 0.9.2 =
* Stop fighting the block theme on the front end. On a BLOCK theme the plugin no
  longer enqueues the Elementor-era baseline stylesheets (launchpad.css / wireframe.css)
  or the brand-token Google Fonts — those were the classic/Elementor styling system and
  loaded the wrong fonts (Merriweather / Source Sans) over a block theme whose styling
  is theme.json + the theme's own stylesheet. The legacy enqueue now runs only on a
  non-block (classic) theme, where it is still the render layer.

= 0.9.1 =
* Added POST /style — activate a block-theme theme.json style variation (bold/clean/
  warm) as the site's global styles (writes the user global-styles post, same as
  picking it in Appearance → Editor → Styles). This is the pivot's brand "push":
  brand styling is a theme.json variation, not the Elementor Global Kit. The legacy
  /brand-kit endpoint remains for backward compatibility but is no longer the path
  the Brand step uses.

= 0.9.0 =
* Elementor → Gutenberg pivot. The /content endpoint now stores core-block markup
  (the push's `post_content`) as the WP post_content, rendered by the Launchpad
  block theme; brand styling lives in the theme's theme.json, not an Elementor
  Global Kit. Dropped the `Requires Plugins: elementor` dependency so Elementor can
  be deactivated/removed on managed sites. A page re-pushed to the block path strips
  any stale `_elementor_data`. Pushes without `post_content` still fall back to the
  legacy Elementor-body path. Requires a block theme (a Twenty Twenty-Five child).

== Contract endpoints (namespace launchpad/v1) ==
* POST /silo       — ensure a hierarchical category mirrors a Silo
* POST /content    — upsert a page/post (idempotent on content_id)
* POST /redirects  — upsert 301s (idempotent on from_url)
* POST /kit-template — import a bound Elementor template into Theme Builder
                     (idempotent per kit): creates/updates an `elementor_library`
                     "single" template from the pushed _elementor_data, ensures the
                     `lp_kit` term, and sets its Display Condition (Singular → By
                     Term → Launchpad Kit → {kit}) when Elementor Pro is present
                     (advisory meta + condition_set:false when it is not)
* POST /style      — activate a block-theme theme.json style variation (bold/clean/
                     warm) as the site's global styles. The pivot's brand push:
                     writes the variation's settings+styles to the user global-styles
                     post; brand styling lives in theme.json. Idempotent.
* POST /brand-kit  — [legacy] write the tenant's brand. Sets the Elementor Global Kit system
                     colors + typography by _id (primary/secondary/text/accent) for the
                     __globals__/dynamic-tag path; AND stores the native wf-* layer —
                     `wf_tokens` ("--wf-*" => value) into the lp_brand_tokens option and
                     `structure` (trust|bold|warm) into lp_structure_preset — which the
                     base wf-* stylesheet + body class consume. The wf-* layer is stored
                     even with no active Elementor kit. Idempotent (overwrites the same
                     slots/options)
* GET  /status     — environment introspection (WP/PHP/Elementor/theme/plugin versions)
* GET  /templates  — inventory of ALL Elementor saved templates across every Theme
                     Builder group (single-page / single-post / header / footer / page /
                     container …), any status, each with its actual _elementor_template_type
                     (taxonomy fallback for v4), so the control plane maps kits to real templates
* POST /site-profile — store the per-tenant brand + NAP + navigation (phone, emergency,
                     hours, service/area/company links) into lp_site_profile for the
                     universal [lp_header]/[lp_footer] chrome. Idempotent

Authentication: WordPress application password for the dedicated `launchpad-sync`
service user (role `launchpad_service`, capability `lp_manage_content`).

== Binding pushed content ==
Two surfaces, both reading the pushed slot blob:

Shortcodes (recommended; no Elementor dependency — works on the Atomic Editor V4,
the classic editor, or none). Place these in a Theme Builder template:
* [lp_slot key="hero_problem"]   scalar / HTML (also infers list / cta / map)
* [lp_repeater key="faq"]        faq / features / testimonials / stats
* [lp_cta key="cta"]             a {label,url} call-to-action
* [lp_map key="service_area"]    a {embed_url} or {lat,lng} map
* [lp_image key="hero_image"]    an <img> from the R2/CDN image map
Each accepts an optional id="<post_id>"; renders nothing for a non-managed post.
Scalar slots also mirror to readable `lp_slot_<key>` post meta for native binding.

Rendered markup (designer CSS hooks). Repeaters emit semantic, brand-neutral HTML
the designer styles — Launchpad never inlines look-and-feel:
* plain lists  → <ul class="lp-repeater lp-repeater--{key} lp-list"><li class="lp-list__item">
* faq          → <details class="lp-faq"><summary class="lp-faq__q">…<div class="lp-faq__a">
* stats        → <div class="lp-stat"><span class="lp-stat__value">…<span class="lp-stat__label">
* testimonials → <figure class="lp-testimonial"><blockquote>…<figcaption>
* nap / call   → .lp-nap (+ __name/__address/__phone/__hours) ; .lp-conversion-block (+ __call/__form)

Featured image: the push carries `featured_image` (the og/hero image URL); the
plugin sideloads it (reusing the already-imported attachment) and sets it as the
post thumbnail — so posts, which have no kit hero slot, still get a featured image.
Image URLs must be absolute (the control plane's R2 public base) to resolve.

Posts (news / reactive content) carry no kit: the article is the `body` slot. Bind
it once in the single-post template with [lp_slot key="body"] (or the native Post
Custom Field `lp_slot_body`). SEO (title, meta description, canonical, robots,
OpenGraph/Twitter) is engine-owned and emitted into the document <head>
automatically — there is no tag to place. Both are documented under
Launchpad → Slots & Shortcodes (a built-in "Posts" section, independent of kit pushes).

Dynamic tags (classic V3 editor only): lp/text, lp/image, lp/cta, lp/map,
lp/repeater render the same content via the shared SlotRenderer. They are skipped
safely when Elementor's classic dynamic-tag API is absent (e.g. Atomic-only), so
they can never fatal page rendering — use the shortcodes there.

== Templates ==
Brand-neutral Elementor templates are built by the designer. Map each page type
to a template via the `lp_templates` option (page_type => template); pages also
carry `lp-page-type-{type}` and `lp-kit-{kit}` body classes.

A page carrying a per-page native Elementor body (`_elementor_data`) gets the
Elementor Full-Width template (`elementor_header_footer`): the theme header/footer
render, but the theme's `.page-header` entry-title is dropped (so the hero H1 is the
page's only H1) and the content is full-width. An explicit `lp_templates` file
mapping still wins over it.

Otherwise managed content gets NO page template (posts AND dynamic-tag kit pages):
`elementor_canvas` is a full-page Elementor template that bypasses Theme Builder
*single* templates, so the content is left on the theme default and the Theme
Builder single template (mapped via the lp_kit display condition) drives it. The
document <title> is emitted once via core title-tag (filtered through
pre_get_document_title), never a second hand-printed tag.

Kit → template mapping is chosen in Launchpad (operator panel → Portfolio →
Templates), against this site's live template inventory (GET /templates). Every
kit page is tagged with its kit in the `lp_kit` taxonomy — a stable per-kit marker
that an Elementor Pro Theme Builder "single" template can target as a Display
Condition (Singular → By Taxonomy → Launchpad Kit → {kit}). Set that condition
once per template and the mapped kit renders through it; Launchpad → Slots &
Shortcodes → "Kit templates" lists the exact condition + the resolved template id
per kit. (A taxonomy term is the condition target because Pro conditions match
terms/post-types, not body classes; this is version-independent and works on the
Atomic Editor where per-post page-template assignment does not.)

== Brand system (wf-* native pages) ==
Native library pages (per-page _elementor_data) render as wireframe widgets carrying
stable `wf-*` hook classes and NO baked color/font/radius. The look is supplied by
assets/wireframe.css, parameterized entirely by CSS custom properties in two tiers:

* Structure tokens (--wf-radius / -shadow / -section-gap / -pad-block / -button-radius
  / -heading-transform|weight|tracking) — one of three preset bundles selected by the
  `body.wf-structure-{slug}` class (trust / bold / warm). The chosen slug is the
  `lp_structure_preset` option, emitted as a body class on managed kit pages.
* Brand tokens (--wf-color-* / --wf-font-*) — per-tenant values from the
  `lp_brand_tokens` option, printed as a sanitized `:root { --wf-* }` inline block
  before wireframe.css and survive republish. Only valid `--wf-*` names are emitted;
  values are charset-restricted (no CSS breakout). The tenant's heading/body Google
  Fonts are enqueued so the --wf-font-* tokens render. Both options are written by
  push-brand-kit. Every token has a safe fallback, so an un-branded page is presentable.

The brand tokens carry the COLOR SCHEME (Light or Dark) in their surface values — a
light token set renders a light page, a dark set a dark page. Every surface paints
both its background and foreground; foregrounds are ONLY the gated tokens
(--wf-color-text / -text-muted / -on-accent — the CTA text the engine picks white-or-
dark per accent). The brand hues --wf-color-primary/-secondary are fills/accents and
--wf-color-accent is the CTA button fill — never a readable-text foreground. So both
schemes render coherently and no element falls back to the theme white bg or the WP
default #32373c button.

Style only the `wf-*` classes — never the id-tied `.elementor-element-{id}` classes,
which are rebuilt on every compose.
