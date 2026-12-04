<?php

namespace App\Publishing;

use App\Build\Permalinks;
use App\Console\Commands\RepushBreadcrumbsCommand;
use App\ContentEngine\Reconcile\PostTownTagger;
use App\Enums\ContentKind;
use App\Enums\ContentSource;
use App\Enums\PageType;
use App\Enums\SlotContentType;
use App\Enums\StandardPageType;
use App\Models\Content;
use App\Models\ContentTown;
use App\Models\ConversionConfig;
use App\Models\CoverageArea;
use App\Models\Location;
use App\Models\PageConfig;
use App\Models\RenderJob;
use App\Models\Scopes\SiteScope;
use App\Models\Silo;
use App\Models\Site;
use App\Models\SiteTemplateMapping;
use App\PageBuilder\Library\FormHeroComposer;
use App\PageBuilder\Library\LibraryServiceComposer;
use App\PageBuilder\Native\NativeComposer;
use App\PageBuilder\Schema\KitSchema;
use App\PageBuilder\Validation\PublishEligibility;
use App\Publishing\Blocks\BlockContentAssembler;
use App\Publishing\Blocks\BlogFeeds;
use App\Publishing\Blocks\LocationSubject;
use App\Publishing\Blocks\NapPin;
use App\Publishing\Blocks\ServiceAreaMap;
use App\Publishing\Breadcrumbs\SiloIndexResolver;
use App\Publishing\Forms\LeadFormResolver;
use App\Publishing\Schema\LocationSchemaBuilder;
use App\Publishing\Schema\ServiceSchemaBuilder;
use App\Publishing\Seo\LocationTitle;
use App\Support\PublicUrl;
use App\Support\SeoTitle;
use App\Support\ServiceAreaTitle;
use App\TownPages\PrioritySections;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Assembles a Content (its §3a kit slots, rendered images, and engine-owned SEO)
 * into the single consolidated meta-blob the companion plugin's /content
 * endpoint upserts — NO ACF. Slot values pass through keyed by slot key (the
 * plugin's dynamic tags read them by key); the kit's seo_binding picks the OG
 * image; SEO is the engine's. Shape matches the companion-plugin contract.
 */
class MetaBlobAssembler
{
    /** A neutral gray SVG box (data URI) the placeholder preview uses for image slots. */
    private const PLACEHOLDER_IMAGE = "data:image/svg+xml,%3Csvg%20xmlns='http://www.w3.org/2000/svg'%20width='1200'%20height='800'%3E%3Crect%20width='100%25'%20height='100%25'%20fill='%23e2e8f0'/%3E%3Ctext%20x='50%25'%20y='50%25'%20fill='%23475569'%20font-size='52'%20font-family='sans-serif'%20text-anchor='middle'%20dominant-baseline='middle'%3EImage%3C/text%3E%3C/svg%3E";

    /** @var array<string, PageConfig|null> memoized per content id */
    private array $pageConfigs = [];

    /** @var array<string, array{0: string, 1: list<string>}> memoized service-area region per site id */
    private array $serviceAreaRegionCache = [];

    /** @var array<string, string> memoized brand name per site id */
    private array $brandNameCache = [];

    /** Practical <title> display limit; the brand suffix is protected, the page portion shortens to fit. */
    private const TITLE_MAX = 60;

    public function __construct(
        private readonly PublishEligibility $eligibility,
        private readonly NativeComposer $composer,
        private readonly LibraryServiceComposer $libraryService,
        private readonly ServiceSchemaBuilder $serviceSchema,
        private readonly LocationSchemaBuilder $locationSchema,
        private readonly BlockContentAssembler $blockContent,
        private readonly ServiceAreaMap $serviceAreaMap,
        private readonly NapPin $napPin,
        private readonly SiloIndexResolver $siloIndex,
        private readonly LocationTitle $locationTitle,
        private readonly BlogFeeds $feeds,
        private readonly PrioritySections $prioritySections,
        private readonly LocationSubject $locationSubject,
        private readonly LeadFormResolver $forms = new LeadFormResolver,
    ) {}

    /** The two-letter state a location page belongs to, or null for any other page / an unresolvable one. */
    private function pageState(Content $content): ?string
    {
        if ($content->kind !== ContentKind::Page || $content->page_type !== PageType::Location) {
            return null;
        }
        $state = strtoupper(trim((string) $this->locationSubject->resolve($content)['state']));

        return $state !== '' ? $state : null;
    }

    /**
     * "Related articles" HTML for a post — its silo siblings ({@see BlogFeeds::related}), or '' when it has
     * none. Plain list markup in the body's own idiom (the post body is classic HTML, not blocks).
     */
    private function relatedArticles(Content $content): string
    {
        $related = $this->feeds->related($content);
        if ($related->isEmpty()) {
            return '';
        }
        $items = $related->map(fn (Content $p): string => '<li><a href="/'.e(Permalinks::slugPath((string) $p->slug)).'">'.e((string) $p->title).'</a></li>')->implode('');

        return "\n<h2 class=\"lp-related-heading\">Related articles</h2>\n<ul class=\"lp-related-articles\">{$items}</ul>";
    }

    /**
     * The page's user-owned config (operator overrides). Read by content_id on every
     * compose so a repush re-injects it verbatim. Memoized per content.
     */
    private function pageConfig(Content $content): ?PageConfig
    {
        if (! array_key_exists($content->id, $this->pageConfigs)) {
            $this->pageConfigs[$content->id] = PageConfig::query()->where('content_id', $content->id)->first();
        }

        return $this->pageConfigs[$content->id];
    }

    /**
     * The page's embedded lead-capture form the plugin's [lp_form] renders — resolved by
     * {@see LeadFormResolver}: the page override, else the owning service / office's library form, else
     * the site default, else the legacy paste, else null. Any provider's embed snippet; verbatim.
     */
    private function formEmbed(Content $content): ?string
    {
        return $this->forms->embedFor($content);
    }

    /**
     * Length-representative placeholder slots for the page's kit (or a body stand-in
     * for a post) — fed to the SAME composer so the preview is the real skeleton.
     *
     * @return array<string, mixed>
     */
    private function placeholderSlots(Content $content): array
    {
        $schema = $this->schema($content);
        if ($schema !== null) {
            return (new PlaceholderSlots)->forSchema($schema);
        }

        return ['body' => '<p>This is length-representative body copy that runs a realistic paragraph so the layout reads as it will with the real article in place.</p>'];
    }

    /**
     * Placeholder image map — a stand-in box for each image slot the kit renders.
     *
     * @return array<string, array<string, mixed>>
     */
    private function placeholderImages(Content $content): array
    {
        $schema = $this->schema($content);
        $images = [];
        if ($schema !== null) {
            foreach ($schema->slots as $slot) {
                if (in_array($slot->contentType, [SlotContentType::Image, SlotContentType::Gallery], true)) {
                    $images[$slot->key] = ['url' => self::PLACEHOLDER_IMAGE, 'alt' => 'Placeholder image'];
                }
            }
        }

        if ($images === []) {
            $images['hero_image'] = ['url' => self::PLACEHOLDER_IMAGE, 'alt' => 'Placeholder image'];
        }

        return $images;
    }

    /**
     * Apply the per-page hero image override (user-owned) onto the rendered image
     * map — the operator-set URL wins over the generated hero. Alt text is preserved.
     *
     * @param  array<string, array<string, mixed>>  $images
     * @return array<string, array<string, mixed>>
     */
    private function heroImageOverride(Content $content, array $images): array
    {
        $override = $this->pageConfig($content)?->hero_image_override;
        if (is_string($override) && trim($override) !== '') {
            $images['hero_image'] = [
                'url' => trim($override),
                'alt' => (string) ($images['hero_image']['alt'] ?? ''),
            ];
        }

        return $images;
    }

    /**
     * @param  Collection<int, RenderJob>  $renderJobs
     * @param  bool  $preview  operator proof-view context — the composed page builds ALL recommended
     *                         sections with labeled example placeholders for missing data; publish
     *                         (default false) keeps the data-gating so placeholders never go live.
     * @return array<string, mixed>
     */
    public function assemble(Content $content, Collection $renderJobs, ContentSource $source = ContentSource::Generated, string $wpStatus = 'published', bool $preview = false): array
    {
        // Placeholder = the SAME composed page with length-representative stand-ins +
        // image/form boxes (preview = reality; only slot content differs).
        $placeholder = $source === ContentSource::Placeholder;
        $images = $placeholder
            ? $this->placeholderImages($content)
            : $this->heroImageOverride($content, $this->images($renderJobs));
        $slots = $placeholder ? $this->placeholderSlots($content) : $this->slotPayload($content);

        // Location hub "find us" map: a pinned Location with real coordinates rides a `location_map`
        // slot ({lat,lng}) the composer's [lp_map] shortcode reads. Gated on coords so a location with
        // no GBP geo simply gets no map section (never an empty box). Same key both sides.
        if ($content->page_type === PageType::Location && $content->location_id !== null) {
            $mapSlot = $this->locationMapSlot($content);
            if ($mapSlot !== null) {
                $slots['location_map'] = $mapSlot;
            }
        }

        // The "Areas we serve" interactive map's geometry — the served-county polygons + tiered town
        // points. It rides the blob (NOT post_content — kses would strip embedded geometry); the plugin
        // stores it and prints it for the theme's Leaflet init. The map surfaces on the home page's areas
        // section AND the dedicated Areas We Serve page; null elsewhere / when there's no coverage.
        $wantsAreaMap = $content->page_type?->value === 'home'
            || $content->standard_type === StandardPageType::AreasWeServe
            || $content->standard_type === StandardPageType::Contact;
        $areaMap = $wantsAreaMap ? $this->serviceAreaMap->for((string) $content->site_id) : null;

        // Location hub: a LOCATION-scoped areas map — this location's county + the towns it serves as
        // clickable points (each links its town page) + a pin. Rides the same service_area_map slot, so
        // the theme's Leaflet init draws it; the town list beneath stays the crawlable fallback.
        if ($areaMap === null && $content->page_type === PageType::Location && $content->location_id !== null) {
            $hubLocation = Location::withoutGlobalScope(SiteScope::class)->find($content->location_id);
            if ($hubLocation !== null) {
                $areaMap = $this->serviceAreaMap->forLocation($hubLocation);
            }
        }

        // Contact: a STOREFRONT gets a location pin — it joins the coverage geometry (or forms the
        // whole payload for a tenant with no coverage captured), and the pin wins the map center
        // ("find us"). A mobile-only business keeps the pure coverage footprint; its base address is
        // never mapped. No pin + no coverage → null → no map section (never an empty box).
        if ($content->standard_type === StandardPageType::Contact) {
            $pin = $this->napPin->for((string) $content->site_id);
            if ($pin !== null) {
                $areaMap ??= ['counties' => [], 'cities' => []];
                $areaMap['pin'] = $pin;
                $areaMap['center'] = ['lat' => $pin['lat'], 'lng' => $pin['lng']];
            }
        }

        // The Gutenberg block body. Core / service / hub / location pages are ALL block-rendered now — a
        // non-null body here means the page is pure blocks: the plugin renders post_content and ignores
        // elementor_data. (Only a legacy market-era location page with neither location_id nor
        // parent_location_id still falls through to the native fallback — stored data pending re-push.)
        //
        // EXCEPTION — the form-hero variant (PageConfig.hero_variant=form) is an Elementor-only feature
        // (a hero with an embedded lead-form iframe kses would strip from block post_content). The block
        // path's lead form is still a preview-only placeholder (delivery deferred), so a service page
        // that opts into the form hero stays on the Elementor library path until a block form-hero ships
        // — every other service page migrates to blocks.
        $keepsElementorForm = $content->page_type === PageType::Service && $this->pageConfig($content)?->usesFormHero();
        $postContent = $keepsElementorForm
            ? null
            : $this->blockContent->compose($content, $slots, $images, $preview, $areaMap !== null);

        // A blog POST is a native WordPress post: its article body IS the post_content, which the block
        // theme's single template renders via <!-- wp:post-content -->. The block composers only handle
        // pages (compose() returns null for a post), so without this a published post lands with EMPTY
        // post_content and renders blank. The body is the drafted HTML (paragraphs + internal links),
        // already normalized into the `body` slot; kses-safe (no iframes/scripts).
        if ($postContent === null && $content->kind === ContentKind::Post) {
            $body = is_string($slots['body'] ?? null) ? trim((string) $slots['body']) : '';
            // Related articles under the body — three silo siblings, assembled at push time (never stored),
            // so every post links onward and an older post keeps collecting inbound links as newer ones
            // publish. Idempotent by construction: rebuilt from the body on each push.
            $postContent = $body !== '' ? $body.$this->relatedArticles($content) : null;
        }

        return [
            'content_id' => $content->id,
            'kind' => $content->kind->value,
            // The finer page identity when one exists: a standard page sends its standard_type
            // ('about' / 'contact' / 'faq' / ...) rather than the coarse shared 'utility' bucket, so the
            // plugin's lp-page-type-{type} body class can target About without also hitting Privacy.
            // Home still resolves 'home' (the plugin's static-front-page check); service/location/hub
            // have no standard_type and send their page_type unchanged.
            'page_type' => $content->standard_type->value ?? $content->page_type?->value,
            // A location page's US state (the office's for a hub, the town's for a town page) — the plugin's
            // footer swaps the corporate street address for the headquarters line on a page whose state is
            // not the corporate one (an out-of-state office page must not carry the HQ city's geo signal).
            // Null for every other page kind.
            'state' => $this->pageState($content),
            'kit' => $this->kitName($content),
            'kit_version' => (string) ($content->wireframe_kit_version ?? ''),
            // Fall back to the routed silo when a post never had its silo_id promoted — the plugin
            // categorizes off this, so an empty silo publishes Uncategorized (§B post→silo edge).
            'silo_id' => $content->silo_id ?? $content->matched_silo_id,
            // §B — the towns this post references, assigned as the WP `lp_area` taxonomy (so location
            // pages can list their town's posts). Empty for content with no town tags.
            'towns' => $this->townTerms($content),
            'slug' => $content->slug,
            // URL nesting: the parent hub's control-plane ULID. The plugin sets WP post_parent from it
            // (resolving the parent post by content_id) and derives post_name from the slug's LAST
            // segment — so a town page slugged `montclair-nj/springfield` lands at /montclair-nj/
            // springfield under its hub. Null for a flat/top-level page.
            'parent_content_id' => $content->parent_content_id,
            // 'published' → live; anything else → a WP draft (the plugin's mapping). The proof-step
            // preview-push sends 'draft' so the page renders in WP without going live.
            'status' => $wpStatus,
            'locked' => (bool) $content->locked,
            // The RESOLVED slots stay the source of truth the plugin keys SEO/schema
            // off (FAQPage reads slot_payload.faq) — retained ALONGSIDE the native
            // body below, never replaced by it.
            'slot_payload' => $slots,
            'kit_definition' => $this->kitDefinition($content),
            'template_id' => $this->templateId($content),
            'images' => $images,
            'featured_image' => $this->ogImageUrl($content, $images),
            'seo' => $this->seo($content, $images),
            // Native Elementor body — now ONLY the quarantined form-hero service variant (and a legacy
            // unpinned-location fallback) reach this; every block page emits [] here (pure Gutenberg, no
            // Elementor payload, native pass skipped). Posts are [] too.
            'elementor_data' => $postContent !== null ? [] : $this->nativeBody($content, $slots, $images, $source),
            // Gutenberg pivot: core-block markup for the WP post_content. Non-null once a page type's
            // block composer has shipped; the Layer-5 plugin prefers this over elementor_data.
            'post_content' => $postContent,
            // Service-area map geometry for the theme's Leaflet init (home only; null = no map). The
            // block markup carries only the mount container + text fallback; the geometry travels here.
            'service_area_map' => $areaMap,
            // The page's embedded lead form (any provider's snippet, operator-configured on PageConfig).
            // It rides the blob — NOT post_content, where kses would strip the iframe — and the plugin's
            // [lp_form] shortcode renders it server-side at the form section's position.
            'form_embed' => $this->formEmbed($content),
        ];
    }

    /**
     * The towns this content references (§B slice 2), assigned as the WordPress `lp_area` taxonomy so a
     * location page can query the posts that mention its town. Sourced from the {@see ContentTown} rows
     * {@see PostTownTagger} writes; empty for content with no town tags.
     *
     * @return list<array{slug: string, name: string}>
     */
    private function townTerms(Content $content): array
    {
        return ContentTown::query()
            ->where('content_id', $content->id)
            ->orderBy('town_display')
            ->get()
            ->map(fn (ContentTown $t): array => [
                'slug' => Str::slug((string) $t->town_display),
                'name' => (string) $t->town_display,
            ])
            ->all();
    }

    /**
     * The per-page NATIVE Elementor body (the Tier-1 widget document) baked from the
     * resolved slots — composed from the SAME values as slot_payload, so the native
     * render and the SEO/schema source never diverge. Pages only; posts and
     * schema-less content return [] (the plugin then writes no native body).
     *
     * @param  array<string, mixed>  $slots
     * @param  array<string, array<string, mixed>>  $images
     * @return list<array<string, mixed>>
     */
    private function nativeBody(Content $content, array $slots, array $images, ContentSource $source = ContentSource::Generated): array
    {
        if ($content->kind !== ContentKind::Page) {
            return [];
        }

        // Service pages render off the verified wireframe library (Tier-1 migration).
        // NativeComposer stays the fallback for not-yet-migrated page types — it is
        // NOT retired until the published service page confirms the publish path.
        if ($content->page_type?->value === 'service') {
            $tree = $this->libraryService->compose($slots, $images);

            // Form-hero variant (user-owned): swap the standard hero for the media
            // hero + form card. The form embed = the page config's (or the placeholder
            // box); the phone comes from the resolved cta slot.
            $config = $this->pageConfig($content);
            if ($config?->usesFormHero()) {
                $cta = is_array($slots['cta'] ?? null) ? $slots['cta'] : [];
                $formEmbed = $source === ContentSource::Placeholder
                    ? PlaceholderSlots::FORM_BOX
                    : ($config->form_embed ?: PlaceholderSlots::FORM_BOX);
                $tree = (new FormHeroComposer)->swapHero(
                    $tree, $slots, $images, $formEmbed,
                    is_string($cta['phone'] ?? null) ? $cta['phone'] : null,
                    is_string($cta['tel'] ?? null) ? $cta['tel'] : null,
                );
            }

            return $tree;
        }

        $schema = $this->schema($content);
        if ($schema === null) {
            return [];
        }

        return $this->composer->compose($schema, $slots, $images, $content->id);
    }

    /**
     * The operator's resolved Elementor template for this page's kit (§7b
     * mapping), or null when unmapped / not a page. The companion plugin stamps
     * the page's kit marker (`lp_kit` term) and surfaces this id as the template
     * whose Theme Builder display condition should target that marker — explicit
     * mapping over the kit's elementor_template_ref suggestion. Posts carry no kit
     * template, so they resolve to null.
     */
    private function templateId(Content $content): ?int
    {
        if ($content->kind !== ContentKind::Page) {
            return null;
        }

        $mapping = SiteTemplateMapping::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $content->site_id)
            ->where('kit', $this->kitName($content))
            ->first();

        return $mapping?->template_id;
    }

    /**
     * The slot blob pushed to WordPress. A POST's article body is not a kit slot
     * (it lives in the `body` column), so it would never reach WP and the post
     * would render blank. Carry it as the `body` slot — the plugin then mirrors it
     * to the readable `lp_slot_body` meta and renders it via [lp_slot key="body"]
     * (the single-post template's content section). Pages pass their kit slots
     * through unchanged.
     *
     * @return array<string, mixed>
     */
    private function slotPayload(Content $content): array
    {
        $slots = is_array($content->slot_payload) ? $content->slot_payload : [];

        if ($content->kind === ContentKind::Post
            && is_string($content->body)
            && trim($content->body) !== ''
            && ! array_key_exists('body', $slots)) {
            $slots['body'] = $this->normalizeBody($content->body);
        }

        // Page slots get the same placeholder-token guarantee (a re-push cleans an
        // existing page's FAQ answers / copy of stray <sup>[…]</sup> or [token]
        // markers — page 196's FAQPage schema carried them). Recurses the slot
        // tree, leaving structure intact and only scrubbing string leaves.
        if ($content->kind === ContentKind::Page) {
            $slots = $this->scrubTokens($slots);

            $schema = $content->wireframe_kit_id !== null ? $content->wireframeKit?->schema() : null;
            if ($schema !== null) {
                // Honor the kit's conditions: a slot whose condition isn't met by the
                // publish-time flags is omitted (why_us with no proof, testimonial
                // with no reviews, …) — generated copy for an unmet section never ships.
                $slots = $this->dropUnmetConditionalSlots($content, $slots, $schema);
                // Resolve the derived conversion slots AFTER the scrub so the GHL
                // form-embed HTML is never token-stripped.
                $slots = $this->resolveConversionSlots($content, $slots, $schema);
            }

            // A town page's priority-keyword Q&As join its FAQ slot HERE, the one list the rendered
            // accordion and the plugin's FAQPage schema both read — the stored slot stays the drafter's.
            if ($content->page_type === PageType::Location && $content->location_id === null && $content->parent_location_id !== null) {
                $faqs = is_array($slots['faq'] ?? null) ? array_values($slots['faq']) : [];
                $merged = $this->prioritySections->withFaqs($content, $faqs);
                if ($merged !== $faqs) {
                    $slots['faq'] = $merged;
                }
            }
        }

        return $slots;
    }

    /**
     * The `location_map` slot for a location hub — {lat,lng} from the pinned Location's GBP geo, which
     * the [lp_map] shortcode turns into a keyless Google embed. Returns null when the location isn't
     * found or has no coordinates (then no map section renders). Only lat/lng are carried — no place_id
     * or address, so nothing sensitive rides the slot.
     *
     * @return array{lat: float, lng: float}|null
     */
    private function locationMapSlot(Content $content): ?array
    {
        $location = Location::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $content->site_id)
            ->find($content->location_id);

        if ($location === null || $location->lat === null || $location->lng === null) {
            return null;
        }

        return ['lat' => (float) $location->lat, 'lng' => (float) $location->lng];
    }

    /**
     * Drop any slot whose kit condition is not satisfied by the page's publish-time
     * flags (reusing §3a's single flag source). Entity slots the model never emits
     * are already absent; this matters for generated/grounded conditional slots
     * (e.g. why_us), so an unearned section's copy doesn't render.
     *
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    private function dropUnmetConditionalSlots(Content $content, array $slots, KitSchema $schema): array
    {
        $flags = $this->eligibility->contextFor($content)->flags;

        foreach ($schema->slots as $slot) {
            if (! $slot->appliesTo($flags) && array_key_exists($slot->key, $slots)) {
                unset($slots[$slot->key]);
            }
        }

        return $slots;
    }

    /**
     * Fill the structural conversion slots from §1 data — these are platform-derived,
     * not model copy, so they overwrite whatever the drafter emitted:
     *
     *  - `cta` → the dual conversion block: a "Call Now" tel: link derived from the
     *    primary location's phone (the always-present floor) PLUS, when configured,
     *    the site's embedded lead-capture form. No phone → the slot is omitted
     *    (the has_location_phone floor wasn't met); no form → call-button-only.
     *  - `contact_block` → the primary location's NAP. No location → omitted.
     *
     * Applied only when the page's kit declares the slot, so it is a no-op for kits
     * that don't (e.g. a post body).
     *
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    private function resolveConversionSlots(Content $content, array $slots, KitSchema $schema): array
    {
        $slotKeys = array_map(fn ($slot) => $slot->key, $schema->slots);
        $location = Location::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $content->site_id)
            ->orderBy('created_at')
            ->first();

        if (in_array('cta', $slotKeys, true)) {
            $slots = $this->resolveCtaSlot($content, $location, $slots);
        }

        if (in_array('contact_block', $slotKeys, true)) {
            $slots = $this->resolveContactBlock($location, $slots);
        }

        if (in_array('sibling_services', $slotKeys, true)) {
            $slots = $this->resolveSiblingServices($content, $slots);
        }

        return $slots;
    }

    /**
     * Fill the hub page's `sibling_services` grid from the silo's child service pages —
     * the §4 structure, not drafted copy. Each card is a {title, body} where the body
     * carries a "Learn more" link to the child page (the grid card is a text hook, so
     * the link rides inside its HTML). Capped at 3 (the service-hub block is 3 cards);
     * an empty result drops the slot and the block self-prunes. The hub page itself is
     * its silo's pillar, so it's excluded.
     *
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    private function resolveSiblingServices(Content $content, array $slots): array
    {
        if ($content->silo_id === null) {
            unset($slots['sibling_services']);

            return $slots;
        }

        $home = is_string($this->site($content)?->domain_url) ? rtrim((string) $this->site($content)->domain_url, '/').'/' : '/';

        $siblings = Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $content->site_id)
            ->where('silo_id', $content->silo_id)
            ->where('kind', ContentKind::Page->value)
            ->where('page_type', 'service')
            ->whereKeyNot($content->id)
            ->orderBy('created_at')
            ->limit(3)
            ->get();

        $cards = [];
        foreach ($siblings as $sibling) {
            $title = trim((string) $sibling->title);
            if ($title === '') {
                continue;
            }
            $metaSeo = is_array($sibling->meta['seo'] ?? null) ? $sibling->meta['seo'] : [];
            $blurb = trim((string) ($metaSeo['meta_description'] ?? ''));
            $url = $home.Permalinks::slugPath((string) $sibling->slug);
            // Descriptive anchor: a visually-hidden suffix names the target service so sibling cards
            // aren't identical "Learn more" links (link-purpose a11y + SEO anchor text). Crawlers read it.
            $body = ($blurb !== '' ? '<p>'.e($blurb).'</p>' : '')
                .'<p><a href="'.e($url).'">Learn more<span class="lp-sr-only"> about '.e($title).'</span> →</a></p>';

            $cards[] = ['title' => $title, 'body' => $body];
        }

        if ($cards === []) {
            unset($slots['sibling_services']);

            return $slots;
        }

        $slots['sibling_services'] = $cards;

        return $slots;
    }

    /**
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    private function resolveCtaSlot(Content $content, ?Location $location, array $slots): array
    {
        $config = $this->pageConfig($content);

        // The per-page phone override (user-owned) wins over the §1 location phone; a geo-neutral page
        // with no pinned location falls back to the site-wide CORPORATE number (SiteContact) — so the
        // CTA matches the chrome/schema instead of diverging (the three-phone bug).
        $override = $config?->phone_override;
        $phone = is_string($override) && trim($override) !== '' ? $override : $location?->phone;
        if ($phone === null || trim($phone) === '') {
            $site = Site::withoutGlobalScope(SiteScope::class)->find($content->site_id);
            $phone = $site !== null ? app(SiteContact::class)->phone($site) : null;
        }

        if ($phone === null || trim($phone) === '') {
            unset($slots['cta']); // no derivable phone → no conversion block

            return $slots;
        }

        // The per-page form embed (user-owned) wins over the site form config.
        $formEmbed = $config?->form_embed;
        if (! is_string($formEmbed) || trim($formEmbed) === '') {
            $formEmbed = ConversionConfig::withoutGlobalScope(SiteScope::class)
                ->where('site_id', $content->site_id)
                ->value('form_embed');
        }

        $slots['cta'] = array_filter([
            'type' => 'conversion_block',
            'call_label' => 'Call Now',
            'phone' => PhoneNumber::display($phone),
            'tel' => PhoneNumber::tel($phone),
            'form_embed' => is_string($formEmbed) && trim($formEmbed) !== '' ? $formEmbed : null,
        ], static fn ($v) => $v !== null);

        return $slots;
    }

    /**
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    private function resolveContactBlock(?Location $location, array $slots): array
    {
        if ($location === null) {
            unset($slots['contact_block']);

            return $slots;
        }

        $slots['contact_block'] = array_filter([
            'type' => 'nap',
            'name' => $location->name,
            'address' => $location->address,
            'phone' => $location->phone,
            'hours' => $location->hours,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);

        return $slots;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function scrubTokens(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $value[$key] = $this->stripPlaceholderTokens($item);
            } elseif (is_array($item)) {
                $value[$key] = $this->scrubTokens($item);
            }
        }

        return $value;
    }

    /**
     * Normalize the article body at publish — the GUARANTEE that re-pushing cleans
     * existing posts (no re-draft). Idempotent: a clean body is returned unchanged.
     */
    private function normalizeBody(string $body): string
    {
        return $this->stripPlaceholderTokens($this->stripLeadingH1($body));
    }

    /**
     * Drop the article's own opening <h1>: the native Post Title widget renders the
     * title, so a body <h1> duplicates it. The <h1> is removed wherever it is the
     * FIRST content — including inside a wrapper (`<article>`, `<section>`, …),
     * which the old position-0 match missed (post 181 opened `<article><h1>…`).
     * Leading wrappers/whitespace are preserved; an <h1> after real content stays.
     */
    private function stripLeadingH1(string $body): string
    {
        return (string) preg_replace(
            '/^(\s*(?:<(?:article|section|div|header|main|body)\b[^>]*>\s*)*)<h1\b[^>]*>.*?<\/h1>\s*/is',
            '$1',
            $body,
            1,
        );
    }

    /**
     * Strip placeholder / citation / annotation markers the drafter must never emit
     * — `<sup>[review]</sup>` / `<sup>[warranty]</sup>` annotation tokens (post 174)
     * and bare single-word bracket tokens like `[warranty]`. Substantiated proof is
     * written as natural prose, never spliced as a marker; the prompt enforces it,
     * this guarantees it.
     */
    private function stripPlaceholderTokens(string $body): string
    {
        $body = (string) preg_replace('/<sup>\s*\[[^\]]*\]\s*<\/sup>/i', '', $body);

        return (string) preg_replace('/\[[a-z][a-z0-9_-]*\]/', '', $body);
    }

    /**
     * A trimmed, contract-level definition of the kit's slots (key / label /
     * content_type / cardinality / required) so the companion plugin's reference
     * screen reflects the CONTRACT, not just observed slot data. Empty when the
     * content has no resolvable kit.
     *
     * @return list<array<string, mixed>>
     */
    private function kitDefinition(Content $content): array
    {
        $schema = $this->schema($content);
        if ($schema === null) {
            return [];
        }

        $defs = [];
        foreach ($schema->slots as $slot) {
            $defs[] = [
                'key' => $slot->key,
                'label' => $slot->label,
                'content_type' => $slot->contentType->value,
                'cardinality' => [
                    'type' => $slot->cardinality->type,
                    'min' => $slot->cardinality->min,
                    'max' => $slot->cardinality->max,
                ],
                'required' => $slot->isRequired(),
            ];
        }

        return $defs;
    }

    /**
     * @param  Collection<int, RenderJob>  $renderJobs
     * @return array<string, array<string, mixed>>
     */
    private function images(Collection $renderJobs): array
    {
        $images = [];
        foreach ($renderJobs as $job) {
            $object = $job->toImageObject();
            if ($object !== null && $job->slot !== null) {
                $images[$job->slot] = $object;
            }
        }

        return $images;
    }

    /**
     * @param  array<string, array<string, mixed>>  $images
     * @return array<string, mixed>
     */
    private function seo(Content $content, array $images): array
    {
        $metaSeo = is_array($content->meta['seo'] ?? null) ? $content->meta['seo'] : [];
        $ogImage = $this->ogImageUrl($content, $images);

        [$schemaType, $schemaPayload] = $this->seoSchema($content);

        return array_filter([
            'title' => $this->seoTitle($content),
            'meta_description' => $metaSeo['meta_description'] ?? null,
            'canonical' => $this->canonical($content),
            // A post hidden from search (Content.noindex) keeps its links crawlable: noindex, follow. The plugin's
            // Head honours the directive and its sitemap drops the post; every push re-reads the column, so a
            // repush / regenerate can't reset it.
            'robots' => $content->noindex ? 'noindex, follow' : 'index, follow',
            'og' => $ogImage !== null ? ['image' => $ogImage] : [],
            'schema_type' => $schemaType,
            'schema_payload' => $schemaPayload,
            'breadcrumbs' => $this->breadcrumbs($content),
        ], fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /**
     * The OG image is the rendered image for the slot the kit binds to og_image
     * (typically the hero), falling back to the first rendered image.
     *
     * @param  array<string, array<string, mixed>>  $images
     */
    private function ogImageUrl(Content $content, array $images): ?string
    {
        if ($images === []) {
            return null;
        }

        $schema = $this->schema($content);
        if ($schema !== null) {
            foreach ($schema->slots as $slot) {
                if ($slot->seoBinding === 'og_image' && isset($images[$slot->key]['url'])) {
                    return (string) $images[$slot->key]['url'];
                }
            }
        }

        $first = reset($images);

        return isset($first['url']) ? (string) $first['url'] : null;
    }

    private function canonical(Content $content): ?string
    {
        // Trailing-slash form (PublicUrl) so the canonical points at WordPress's real permalink, not a
        // slash-less URL that 301-redirects to it (which GSC reports as "Excluded (redirect)").
        return PublicUrl::forContent($this->site($content)?->domain_url, $content);
    }

    /**
     * The page-type schema [type, payload] pushed as seo.schema_type/schema_payload.
     * A service PAGE gets the live-composed Service node (ServiceSchemaBuilder, from
     * §1 at assemble time); a LOCATION page pinned to a §1 Location gets the
     * live-composed LocalBusiness node; every other content keeps its stored
     * Content columns.
     *
     * @return array{0: string|null, 1: array<string, mixed>|null}
     */
    private function seoSchema(Content $content): array
    {
        if ($content->kind === ContentKind::Page && $content->page_type?->value === 'service') {
            $site = $this->site($content);
            if ($site !== null) {
                // Referral-mode service: OMIT the Service node entirely (emitting it asserts an offering the
                // tenant doesn't make). No stored fallback — the page keeps only its WebPage / BreadcrumbList
                // + the sitewide Organization node (plugin-side, untouched).
                if ($this->serviceSchema->isReferral($content, $site)) {
                    return [null, null];
                }
                $home = is_string($site->domain_url) ? rtrim($site->domain_url, '/').'/' : '/';

                return ['Service', $this->serviceSchema->build($content, $site, $home, $this->canonical($content))];
            }
        }

        if ($content->kind === ContentKind::Page && $content->page_type?->value === 'hub') {
            $site = $this->site($content);
            if ($site !== null) {
                // A hub whose subject (pillar) service is referral-mode omits its Service node too.
                if ($this->serviceSchema->isReferral($content, $site)) {
                    return [null, null];
                }
                $home = is_string($site->domain_url) ? rtrim($site->domain_url, '/').'/' : '/';

                return ['Service', $this->serviceSchema->buildForHub($content, $site, $home, $this->canonical($content), $this->hubSpokeItems($content, $home))];
            }
        }

        if ($content->kind === ContentKind::Page && $content->page_type?->value === 'location' && $content->location_id !== null) {
            $site = $this->site($content);
            $location = Location::withoutGlobalScope(SiteScope::class)
                ->where('site_id', $content->site_id)
                ->find($content->location_id);
            if ($site !== null && $location !== null) {
                $home = is_string($site->domain_url) ? rtrim($site->domain_url, '/').'/' : '/';

                return ['LocalBusiness', $this->locationSchema->buildForLocation($content, $location, $site, $home, $this->canonical($content))];
            }
        }

        $payload = is_array($content->schema_payload) ? $content->schema_payload : null;

        return [$content->schema_type, $payload];
    }

    /**
     * The hub's child spokes for the schema catalog — the silo's service pages (title + permalink),
     * the same set the composed services grid links. Fresh on every assemble.
     *
     * @return list<array{name: string, url: string}>
     */
    private function hubSpokeItems(Content $content, string $home): array
    {
        if ($content->silo_id === null) {
            return [];
        }

        return Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $content->site_id)
            ->where('silo_id', $content->silo_id)
            ->where('kind', ContentKind::Page->value)
            ->where('page_type', PageType::Service->value)
            ->whereNotNull('slug')
            ->orderBy('title')
            ->limit(12)
            ->get(['title', 'slug'])
            ->map(fn (Content $p): array => ['name' => trim((string) $p->title), 'url' => $home.Permalinks::slugPath((string) $p->slug)])
            ->filter(fn (array $i): bool => $i['name'] !== '')
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    private function breadcrumbs(Content $content): array
    {
        $site = $this->site($content);
        $home = is_string($site?->domain_url) ? rtrim($site->domain_url, '/').'/' : '/';

        $crumbs = [['name' => 'Home', 'url' => $home]];

        // Skip the silo crumb when this page IS its silo's pillar — the crumb would
        // link to (and be named the same as) this very page. Collapse to Home → Leaf.
        // A HUB page is its silo's head by definition (guided silos don't pin
        // pillar_content_id), so it collapses the same way: hub = Home → {Hub}.
        $silo = $this->crumbSilo($content);
        if ($silo !== null && ! $this->isOwnSiloPillar($content) && $content->page_type !== PageType::Hub) {
            $siloUrl = $this->siloUrl($content, $home);
            // Never emit an intermediate crumb without a resolvable URL — drop it when the silo has
            // no live top page rather than link an unpublished (or wrong) one.
            if ($siloUrl !== '') {
                $crumbs[] = ['name' => (string) $silo->name, 'url' => $siloUrl];
            }
        }

        // A TOWN page nests under its physical-location (GBP) hub page — insert that hub as the middle
        // crumb: Home → {Location hub} → Town. The silo branch above never fires for a town page (its
        // silo_id is null), which is exactly the level the breadcrumb was missing.
        $parentCrumb = $this->parentLocationCrumb($content, $home);
        if ($parentCrumb !== null) {
            $crumbs[] = $parentCrumb;
        }

        // Leaf = the page's SHORT name — the head of the SEO title before a subtitle separator, so the
        // breadcrumb reads "Basement Waterproofing", not the full "…: Rules, Violations & Fixes".
        $crumbs[] = ['name' => $this->breadcrumbShortName($content), 'url' => ''];

        return $crumbs;
    }

    /**
     * READ-ONLY probe for {@see RepushBreadcrumbsCommand}: would this content's silo
     * middle crumb resolve to a live top page (→ a valid THREE-item breadcrumb), or drop (→ a valid TWO-item
     * Home → leaf)? Mirrors the {@see breadcrumbs()} silo-crumb branch exactly; changes nothing.
     */
    public function resolvesSiloTop(Content $content): bool
    {
        if ($this->crumbSilo($content) === null
            || $this->isOwnSiloPillar($content) || $content->page_type === PageType::Hub) {
            return false;
        }

        return $this->liveSiloTopSlug($content) !== '';
    }

    /**
     * The silo for a breadcrumb, resolved INCLUDING soft-deleted. Content can carry a live `silo_id` whose
     * Silo row is soft-deleted; the crumb must still render, because {@see liveSiloTopSlug} resolves the
     * silo's live index page by the `silo_id` COLUMN (indifferent to the relation). So gate the crumb on the
     * id + a trashed-tolerant lookup, never the soft-deletable relation — otherwise a dangling-but-live
     * `silo_id` silently collapses a valid 3-item crumb to a 2-item one (and under-reports in the dry-run).
     */
    private function crumbSilo(Content $content): ?Silo
    {
        if ($content->silo_id === null) {
            return null;
        }

        return $content->silo ?? Silo::withTrashed()->find($content->silo_id);
    }

    /**
     * The middle breadcrumb for a town page: its parent GBP location hub page (Home → {Location} → Town).
     * Resolves the parent by `parent_content_id` (the URL-nesting parent), falling back to the location
     * hub that owns `parent_location_id`. Null for any non-town page (or a town with no resolvable
     * parent) so the crumb trail stays 2-level there.
     *
     * @return array{name: string, url: string}|null
     */
    private function parentLocationCrumb(Content $content, string $home): ?array
    {
        if ($content->page_type !== PageType::Location) {
            return null;
        }

        $parent = null;
        if ($content->parent_content_id !== null) {
            $parent = Content::withoutGlobalScope(SiteScope::class)
                ->where('site_id', $content->site_id)
                ->whereKey($content->parent_content_id)
                ->first(['title', 'slug']);
        } elseif ($content->parent_location_id !== null) {
            $parent = Content::withoutGlobalScope(SiteScope::class)
                ->where('site_id', $content->site_id)
                ->where('page_type', PageType::Location->value)
                ->where('location_id', $content->parent_location_id)
                ->whereNull('parent_location_id')
                ->first(['title', 'slug']);
        }

        if ($parent === null || trim((string) $parent->slug) === '') {
            return null;
        }

        $name = trim((string) $parent->title);

        return ['name' => $name !== '' ? $name : 'Location', 'url' => $home.Permalinks::slugPath((string) $parent->slug)];
    }

    /** The breadcrumb leaf's short name: the SEO title's head segment before a colon/pipe/dash subtitle. */
    private function breadcrumbShortName(Content $content): string
    {
        $title = $this->seoTitle($content);

        // Cut at the EARLIEST-position separator, not the first one in list order. A title that carries both
        // a subtitle and the brand ("Foo: Bar | Brand") must yield the short name "Foo" — stripping the brand
        // pipe first (it appears later in the string) would wrongly leave "Foo: Bar".
        $cut = null;
        foreach ([' — ', ' – ', ' | ', ': ', ' - '] as $sep) {
            $pos = mb_strpos($title, $sep);
            if ($pos !== false && $pos > 0) {
                $cut = $cut === null ? $pos : min($cut, $pos);
            }
        }

        return $cut !== null ? trim(mb_substr($title, 0, $cut)) : $title;
    }

    /**
     * Is this page its own silo's pillar? Then the silo crumb resolves to this very
     * page (same name, same URL) — a self-referential crumb. pillarContent is a
     * belongsTo on pillar_content_id, so it equals the current page only when the
     * silo's pillar IS this page (never a child page).
     */
    private function isOwnSiloPillar(Content $content): bool
    {
        return $content->silo?->pillarContent?->id === $content->id;
    }

    /**
     * The silo crumb's link — the silo's LIVE top page (its published index), regardless of page
     * type: the pinned pillar when it is published, else the top-ranked published page in the silo
     * (a Hub — the index — before a Service). Empty when nothing in the silo is live, so the crumb
     * is dropped rather than pointed at an unpublished (or wrong) page.
     */
    private function siloUrl(Content $content, string $home): string
    {
        $slug = $this->liveSiloTopSlug($content);

        return $slug !== '' ? $home.$slug.'/' : '';
    }

    /**
     * The slug (no surrounding slashes) of the silo's live INDEX page, or '' when none resolves. Delegates to
     * {@see SiloIndexResolver}, which identifies the index by pillar → Hub → NAME match → similarity → none —
     * never the first sibling by arbitrary DB order (the defect that named a crumb for the silo but linked it
     * at a different service page). A wrong target is worse than no crumb, so an unresolved silo drops the
     * crumb (Home → Leaf) rather than link a coin-flip sibling.
     */
    private function liveSiloTopSlug(Content $content): string
    {
        return $this->siloIndex->topSlug($content);
    }

    /**
     * The page's fully-composed document title exactly as it ships — normalize + (service/hub) service-area
     * qualifier + brand suffix and length guard. Public so a report can measure the REAL rendered title
     * (`<title>`/og:title carry this same value), never a re-derived length proxy.
     */
    public function documentTitle(Content $content): string
    {
        return $this->seoTitle($content);
    }

    /**
     * The page's normalized SEO/document title — the single source for the <title>,
     * the OG title, and the breadcrumb leaf, so they never drift.
     */
    private function seoTitle(Content $content): string
    {
        $metaSeo = is_array($content->meta['seo'] ?? null) ? $content->meta['seo'] : [];

        // A location page's title is DETERMINISTIC — "{Trade} in {Town}, {ST}" composed from the page's
        // authoritative structured subject, NOT the drafter-authored stored title (which has hallucinated
        // the wrong town / no town). An un-anchored page has no authoritative subject → compose() returns
        // null and we fall through to the stored-title behaviour below.
        if ($content->page_type === PageType::Location) {
            $deterministic = $this->locationTitle->compose($content);
            if ($deterministic !== null) {
                return $this->withBrand($content, $deterministic);
            }

            // Un-anchored, but keep the stored title UNLESS it fails to name the page's OWN place — a
            // storefront-hub/market landing whose stored SEO title was clobbered to a geography-less phrase
            // (e.g. "Sump & sewage pump service and replacement" on the Hoboken market page). Then compose
            // the deterministic title from the page's own "{City}, {ST}" identity so the <title> still leads
            // with the place. A good stored title (already names the place), an un-anchored TOWN (whose
            // title may be a hallucination), or a page with no reliable place is left untouched.
            $identity = $this->locationTitle->fromIdentity($content);
            if ($identity !== null && mb_stripos((string) ($metaSeo['title'] ?? ''), $identity['city']) === false) {
                return $this->withBrand($content, $identity['title']);
            }
        }

        $title = SeoTitle::normalize((string) ($metaSeo['title'] ?? $content->title), $content->source_name);

        // Service + hub (commercial) titles carry the tenant's service-area REGION so they aren't
        // geo-blind; location pages already lead with their city, so they're left as-is.
        if (in_array($content->page_type?->value, ['service', 'hub'], true)) {
            [$full, $abbrevs] = $this->serviceAreaRegion($content);
            $title = ServiceAreaTitle::qualify($title, $full, $abbrevs);
        }

        return $this->withBrand($content, $title);
    }

    /**
     * Compose the tenant brand into the title: brand-FIRST on the home page (the page that should win the
     * brand query — the brand belongs at the front), suffixed " | {brand}" on every other page type. This
     * is render-time only — the stored title is untouched, so the operator field keeps showing what they
     * wrote and the rule can change without re-editing content. `seoTitle()` is the single source, so the
     * suffix flows to the <title>, og:title and twitter:title alike.
     *
     * Length guard: if the composed title runs past {@see TITLE_MAX}, the PAGE portion shortens (dropping a
     * trailing subtitle at a real separator) — the brand is never dropped. A page portion with no safe
     * shortening point is left whole rather than truncated mid-word; those are surfaced by
     * `launchpad:report-title-lengths`, not mangled here.
     */
    private function withBrand(Content $content, string $title): string
    {
        $brand = $this->brandName($content);
        if ($brand === '' || $title === '') {
            return $title;
        }
        // Idempotent: a stored title that already carries the brand is not doubled.
        if (str_contains($title, $brand)) {
            return $title;
        }

        $brandFirst = $content->page_type === PageType::Home;
        $compose = fn (string $page): string => $brandFirst ? $brand.' | '.$page : $page.' | '.$brand;

        $composed = $compose($title);
        if (mb_strlen($composed) <= self::TITLE_MAX) {
            return $composed;
        }

        // Over length — shorten the PAGE portion at a real title/subtitle separator (never the brand,
        // never mid-word). A sentence title with no separator is returned whole (see the report command).
        foreach ([' | ', ' — ', ' – ', ': '] as $sep) {
            $pos = mb_strpos($title, $sep);
            if ($pos !== false && $pos > 0) {
                $head = trim(mb_substr($title, 0, $pos));
                if ($head !== '' && mb_strlen($compose($head)) <= self::TITLE_MAX) {
                    return $compose($head);
                }
            }
        }

        return $composed;
    }

    /** The tenant's brand name (`sites.brand_name`), memoized per site so a bulk assemble hits it once. */
    private function brandName(Content $content): string
    {
        $siteId = (string) $content->site_id;

        return $this->brandNameCache[$siteId] ??= trim((string) (
            Site::withoutGlobalScope(SiteScope::class)->whereKey($siteId)->value('brand_name') ?? ''
        ));
    }

    /**
     * The tenant's service-area region for the SEO-title qualifier: the configured `service_area` phrase
     * (home slot — the same string the header/footer use) + the tenant's state abbreviations (distinct
     * coverage states, else the corporate state). Memoized per site — a bulk assemble hits it once.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function serviceAreaRegion(Content $content): array
    {
        $siteId = (string) $content->site_id;
        if (isset($this->serviceAreaRegionCache[$siteId])) {
            return $this->serviceAreaRegionCache[$siteId];
        }

        $home = Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $siteId)
            ->where('page_type', PageType::Home->value)
            ->first(['slot_payload']);
        $slots = is_array($home?->slot_payload) ? $home->slot_payload : [];
        $area = $slots['service_area'] ?? '';
        $full = trim(is_array($area) ? (string) ($area[0] ?? '') : (string) $area);

        $abbrevs = CoverageArea::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $siteId)
            ->whereNotNull('state')
            ->distinct()
            ->pluck('state')
            ->map(fn ($s): string => strtoupper(trim((string) $s)))
            ->filter(fn (string $s): bool => $s !== '')
            ->values()
            ->all();

        if ($abbrevs === []) {
            $corp = strtoupper(trim((string) $this->site($content)?->corporate_state));
            if ($corp !== '') {
                $abbrevs = [$corp];
            }
        }

        return $this->serviceAreaRegionCache[$siteId] = [$full, $abbrevs];
    }

    private function kitName(Content $content): string
    {
        // A post has no kit — never synthesize a 'page-page' kit for it (that
        // leaked into the plugin's lp-kit-* body class and a bogus kit marker).
        if ($content->kind === ContentKind::Post) {
            return '';
        }

        $kit = $content->wireframe_kit_id !== null ? $content->wireframeKit : null;

        if ($kit !== null && $kit->name !== '') {
            return (string) $kit->name;
        }

        $pageType = $content->page_type !== null ? $content->page_type->value : 'page';

        return $pageType.'-page';
    }

    private function schema(Content $content): ?KitSchema
    {
        return $content->wireframe_kit_id !== null ? $content->wireframeKit?->schema() : null;
    }

    private function site(Content $content): ?Site
    {
        return Site::withoutGlobalScope(SiteScope::class)->find($content->site_id);
    }
}
