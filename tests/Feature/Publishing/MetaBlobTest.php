<?php

use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Enums\PageType;
use App\Models\Content;
use App\Models\ContentTown;
use App\Models\CoverageArea;
use App\Models\Silo;
use App\Operator\Controls\TemplateMapping;
use App\Publishing\MetaBlobAssembler;
use App\Publishing\RenderCoordinator;
use Illuminate\Support\Collection;
use Tests\Support\PublishHarness;

test('the assembled meta-blob matches the companion-plugin /content contract', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site);

    $outcome = app(RenderCoordinator::class)->render($content);
    $payload = app(MetaBlobAssembler::class)->assemble($content, $outcome->jobs);

    // Top-level contract keys (per samples/content-service.json).
    expect($payload)->toHaveKeys([
        'content_id', 'kind', 'page_type', 'kit', 'kit_version',
        'silo_id', 'slug', 'parent_content_id', 'status', 'locked', 'slot_payload', 'kit_definition', 'template_id', 'images', 'seo',
    ]);

    // The trimmed kit contract travels with the push (feeds the plugin's
    // Slots & Shortcodes reference): key / label / content_type / cardinality / required.
    expect($payload['kit_definition'])->toBeArray()->not->toBeEmpty();
    $intro = collect($payload['kit_definition'])->firstWhere('key', 'svc_intro');
    expect($intro)->not->toBeNull()
        ->and($intro)->toHaveKeys(['key', 'label', 'content_type', 'cardinality', 'required'])
        ->and($intro['required'])->toBeTrue();
    $faq = collect($payload['kit_definition'])->firstWhere('key', 'faq');
    expect($faq['cardinality']['type'])->toBe('repeater');

    expect($payload['content_id'])->toBe($content->id)
        ->and($payload['kind'])->toBe('page')
        ->and($payload['page_type'])->toBe('service')
        ->and($payload['kit'])->toBe('service-page')
        ->and($payload['kit_version'])->toBe('1')
        ->and($payload['status'])->toBe('published')
        ->and($payload['locked'])->toBeFalse();

    // Slots pass through keyed by slot key — the plugin's dynamic tags read them.
    expect($payload['slot_payload']['hero_problem'])->toContain('Leaking')
        ->and($payload['slot_payload']['service_features'])->toBeArray();

    // Image map keyed by slot, with the R2 URL the lp/image tag renders.
    expect($payload['images']['hero_image'])->toHaveKey('url')
        ->and($payload['images']['hero_image']['alt'])->not->toBeEmpty();

    // The featured image the plugin sets as the WP post thumbnail = the og/hero image.
    expect($payload['featured_image'])->toBe($payload['images']['hero_image']['url']);

    // Engine-owned SEO, with canonical + the OG image driven by the kit's
    // og_image seo_binding (the hero).
    // The stored "| Apex" source suffix is stripped by normalize; the tenant brand is then composed back
    // in as the render-time suffix (brand on every page title).
    expect($payload['seo'])->toHaveKeys(['title', 'meta_description', 'canonical', 'robots', 'og', 'schema_type', 'breadcrumbs'])
        ->and($payload['seo']['title'])->toBe('Water Heater Repair in Austin | '.$site->brand_name)
        ->and($payload['seo']['canonical'])->toBe('https://apex.example/water-heater-repair-austin/')
        ->and($payload['seo']['og']['image'])->toBe($payload['images']['hero_image']['url'])
        ->and($payload['seo']['schema_type'])->toBe('Service');
});

test('the blob carries the operator-mapped template id for the page kit (null when unmapped)', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site);
    $outcome = app(RenderCoordinator::class)->render($content);

    // Unmapped → null (the plugin falls back to the kit's suggestion).
    expect(app(MetaBlobAssembler::class)->assemble($content, $outcome->jobs)['template_id'])->toBeNull();

    // Map the page's kit (service-page) → an Elementor template id; it rides the blob.
    app(TemplateMapping::class)->map($site, 'service-page', 77, 'Service Template');

    expect(app(MetaBlobAssembler::class)->assemble($content, $outcome->jobs)['template_id'])->toBe(77);
});

test('a service page ships block post_content AND retains slot_payload for schema (send-half)', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site); // page_type = service

    // Add a faq so we can prove the FAQPage schema SOURCE survives alongside the block body.
    $content->slot_payload = array_merge($content->slot_payload, [
        'faq' => [['question' => 'How long does it take?', 'answer' => 'Same <strong>day</strong>.']],
    ]);
    $content->save();

    $outcome = app(RenderCoordinator::class)->render($content);
    $payload = app(MetaBlobAssembler::class)->assemble($content->fresh(), $outcome->jobs);

    // Service pages are now pure Gutenberg blocks (migrated off the Elementor library): the body is
    // core-block post_content and elementor_data is empty — neither the wf-block-* library tree nor the
    // legacy lp-zone composer.
    expect($payload['elementor_data'])->toBe([])
        ->and($payload['post_content'])->toBeString()
        ->toContain('lp-features')          // block section markup
        ->not->toContain('wf-block-')
        ->not->toContain('lp-zone');

    // FAQ → the native <details> accordion baked from the slot (kses-safe, no JS), with the question verbatim.
    expect($payload['post_content'])
        ->toContain('lp-faq-list')
        ->toContain('How long does it take?');

    // ...AND the faq slot is RETAINED in slot_payload — the FAQPage JSON-LD source the
    // plugin reads (schema survival, verified not assumed), with SEO still travelling.
    expect($payload['slot_payload']['faq'])->toBe([
        ['question' => 'How long does it take?', 'answer' => 'Same <strong>day</strong>.'],
    ])->and($payload['seo'])->toHaveKey('schema_type');
});

test('a post ships its article body as post_content (the single-post template renders it) with no native body', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();

    $post = Content::factory()->create([
        'site_id' => $site->id,
        'kind' => ContentKind::Post,
        'status' => ContentStatus::Approved,
        'body' => '<p>A reactive news post body.</p>',
    ]);

    $payload = app(MetaBlobAssembler::class)->assemble($post->fresh(), new Collection);

    // The article body IS the WP post_content — without this the post publishes blank (the block
    // composers only handle pages). elementor_data stays empty; a post is a native WP post.
    expect($payload['post_content'])->toContain('A reactive news post body.')
        ->and($payload['elementor_data'])->toBe([]);
});

test('the pushed slug equals the assigned permalink exactly — the live URL cannot drift', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site);
    $content->forceFill(['slug' => 'drain-cleaning-austin'])->save(); // the materialized permalink

    $payload = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection);

    // The WordPress slug is the Launchpad permalink, verbatim — so every internal link that points
    // at /drain-cleaning-austin resolves to this page once it publishes.
    expect($payload['slug'])->toBe('drain-cleaning-austin')
        ->and($payload['seo']['canonical'])->toEndWith('/drain-cleaning-austin/');
});

test('the meta-blob carries parent_content_id so the plugin can nest a town under its hub', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();

    $hub = PublishHarness::approvedPage($site);
    $hub->forceFill(['slug' => 'montclair-nj'])->save();

    $town = PublishHarness::approvedPage($site);
    $town->forceFill(['slug' => 'montclair-nj/springfield', 'parent_content_id' => $hub->id])->save();

    expect(app(MetaBlobAssembler::class)->assemble($town->fresh(), new Collection)['parent_content_id'])->toBe($hub->id)
        // a flat page carries a null parent
        ->and(app(MetaBlobAssembler::class)->assemble($hub->fresh(), new Collection)['parent_content_id'])->toBeNull();
});

test('the breadcrumb silo crumb links to its pillar page and the leaf uses the SEO title', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site(); // domain_url https://apex.example

    // A silo whose landing page is its pillar Content.
    $silo = Silo::factory()->create(['site_id' => $site->id, 'name' => 'Water Heater']);
    $pillar = Content::factory()->page()->published()->create([
        'site_id' => $site->id,
        'silo_id' => $silo->id,
        'slug' => 'water-heater',
    ]);
    $silo->forceFill(['pillar_content_id' => $pillar->id])->save();

    $content = PublishHarness::approvedPage($site);
    // A stale internal title proves the leaf takes the normalized SEO title, not Content.title.
    $content->forceFill(['silo_id' => $silo->id, 'title' => 'STALE INTERNAL TITLE'])->save();

    $crumbs = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection)['seo']['breadcrumbs'];

    // Position 2 (silo) now carries the pillar page URL — not an empty, unlinked crumb.
    expect($crumbs[1])->toBe(['name' => 'Water Heater', 'url' => 'https://apex.example/water-heater/']);

    // Leaf = the current page's normalized SEO title (branding suffix stripped), unlinked,
    // NOT the stale Content.title.
    $leaf = $crumbs[array_key_last($crumbs)];
    expect($leaf)->toBe(['name' => 'Water Heater Repair in Austin', 'url' => ''])
        ->and($leaf['name'])->not->toBe('STALE INTERNAL TITLE');
});

test('the silo crumb is DROPPED when the silo has no live top page (never emitted unlinked)', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $silo = Silo::factory()->create(['site_id' => $site->id, 'name' => 'Plumbing']); // no pillar, nothing live

    $content = PublishHarness::approvedPage($site);
    $content->forceFill(['silo_id' => $silo->id])->save();

    $crumbs = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection)['seo']['breadcrumbs'];

    // Home → Leaf only — no unlinked/broken intermediate crumb.
    expect($crumbs)->toHaveCount(2)
        ->and($crumbs[0]['name'])->toBe('Home')
        ->and(collect($crumbs)->pluck('name'))->not->toContain('Plumbing');
});

test('the silo crumb resolves to the live top page, not a stale unpublished hub', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $silo = Silo::factory()->create(['site_id' => $site->id, 'name' => 'Water Heaters']);

    // A stale, UNPUBLISHED hub in the silo (the duplicate-hub shape) — must never be linked.
    Content::factory()->page()->create([
        'site_id' => $site->id, 'silo_id' => $silo->id,
        'page_type' => PageType::Hub, 'status' => ContentStatus::Candidate, 'slug' => 'water-heaters-stale-hub',
    ]);
    // The silo's LIVE top page is a published Service.
    Content::factory()->page()->published()->create([
        'site_id' => $site->id, 'silo_id' => $silo->id,
        'page_type' => PageType::Service, 'slug' => 'water-heaters',
    ]);

    $content = PublishHarness::approvedPage($site);
    $content->forceFill(['silo_id' => $silo->id])->save();

    $crumbs = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection)['seo']['breadcrumbs'];

    expect($crumbs[1])->toBe(['name' => 'Water Heaters', 'url' => 'https://apex.example/water-heaters/']);
});

test('a pillar page collapses its own silo crumb (no self-referential crumb)', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();

    // This page IS its silo's pillar — the silo crumb would link to (and be named
    // the same as) this very page.
    $silo = Silo::factory()->create(['site_id' => $site->id, 'name' => 'Sump Pump Installation']);
    $content = PublishHarness::approvedPage($site);
    $content->forceFill(['silo_id' => $silo->id])->save();
    $silo->forceFill(['pillar_content_id' => $content->id])->save();

    $crumbs = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection)['seo']['breadcrumbs'];

    // Collapsed to Home → Leaf — the self-referential silo crumb is dropped.
    expect($crumbs)->toHaveCount(2)
        ->and($crumbs[0]['name'])->toBe('Home')
        ->and($crumbs[1])->toBe(['name' => 'Water Heater Repair in Austin', 'url' => ''])
        ->and(collect($crumbs)->pluck('name'))->not->toContain('Sump Pump Installation');
});

test('the meta-blob carries the content towns as the lp_area taxonomy payload', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site);

    // §B — the post is tagged with the towns it references; the blob carries them for lp_area.
    ContentTown::query()->create([
        'content_id' => $content->id, 'site_id' => $site->id, 'town' => 'new brunswick', 'town_display' => 'New Brunswick',
    ]);
    ContentTown::query()->create([
        'content_id' => $content->id, 'site_id' => $site->id, 'town' => 'edison', 'town_display' => 'Edison',
    ]);

    $payload = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection);

    expect($payload)->toHaveKey('towns')
        ->and($payload['towns'])->toEqual([
            ['slug' => 'edison', 'name' => 'Edison'],
            ['slug' => 'new-brunswick', 'name' => 'New Brunswick'],
        ]);
});

test('the meta-blob towns key is an empty array when the content has no town tags', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site);

    $payload = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection);

    expect($payload['towns'])->toBe([]);
});

test('a service-page <title> carries the tenant service-area region (fork A: full region when it fits)', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    // The tenant's configured region (home service_area slot) + its coverage states.
    Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Home,
        'slug' => 'home', 'slot_payload' => ['service_area' => 'New Jersey & Eastern Pennsylvania'],
    ]);
    CoverageArea::factory()->create(['site_id' => $site->id, 'geo_id' => '3402700001', 'name' => 'Morristown', 'state' => 'NJ']);
    CoverageArea::factory()->create(['site_id' => $site->id, 'geo_id' => '4209100001', 'name' => 'Reading', 'state' => 'PA']);

    $content = PublishHarness::approvedPage($site); // page_type = service
    $content->forceFill(['meta' => ['seo' => ['title' => 'Basement Waterproofing', 'meta_description' => 'x']]])->save();

    $payload = app(MetaBlobAssembler::class)->assemble($content->fresh(), new Collection);

    // Region-qualified, then the brand composed on (this one runs past 60 with no safe shorten point — the
    // brand is preserved whole; report-title-lengths surfaces it as over-length, PR 2's concern).
    expect($payload['seo']['title'])->toBe('Basement Waterproofing in New Jersey & Eastern Pennsylvania | '.$site->brand_name);
});

test('a location page title is NOT region-qualified (it already leads with its city)', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Home,
        'slug' => 'home', 'slot_payload' => ['service_area' => 'New Jersey & Eastern Pennsylvania'],
    ]);
    CoverageArea::factory()->create(['site_id' => $site->id, 'geo_id' => '3402700002', 'name' => 'Morristown', 'state' => 'NJ']);

    $loc = Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Location,
        'slug' => 'bedminster-nj', 'title' => 'Bedminster, NJ',
        'meta' => ['seo' => ['title' => 'Sump Pump Service in Bedminster', 'meta_description' => 'x']],
    ]);

    $payload = app(MetaBlobAssembler::class)->assemble($loc->fresh(), new Collection);

    // Not region-qualified (location leads with its city), but the brand suffix still applies to every page.
    expect($payload['seo']['title'])->toBe('Sump Pump Service in Bedminster | '.$site->brand_name);
});

test('the brand is composed into every title: suffixed on inner pages, brand-FIRST on the home page', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $site->forceFill(['brand_name' => 'Sump Pump Gurus'])->save();

    // Home — brand leads (it should win the brand query); the hand-set title is the right-hand side.
    $home = Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Home,
        'slug' => 'home', 'slot_payload' => ['service_area' => 'NJ & Eastern PA'],
        'meta' => ['seo' => ['title' => 'Basement Waterproofing in NJ & Eastern PA', 'meta_description' => 'x']],
    ]);
    expect(app(MetaBlobAssembler::class)->assemble($home->fresh(), new Collection)['seo']['title'])
        ->toBe('Sump Pump Gurus | Basement Waterproofing in NJ & Eastern PA');

    // A location page — brand suffixed.
    $town = Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Location,
        'slug' => 'hoboken-nj', 'title' => 'Hoboken, NJ',
        'meta' => ['seo' => ['title' => 'Sump Pump Service in Hoboken, NJ', 'meta_description' => 'x']],
    ]);
    expect(app(MetaBlobAssembler::class)->assemble($town->fresh(), new Collection)['seo']['title'])
        ->toBe('Sump Pump Service in Hoboken, NJ | Sump Pump Gurus');
});

test('the length guard shortens the PAGE portion at a separator and never drops the brand', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $site->forceFill(['brand_name' => 'Sump Pump Gurus'])->save();

    // A long title WITH a subtitle separator → the subtitle is dropped so the brand fits under ~60.
    $withSub = Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Location,
        'slug' => 'sub', 'title' => 'Sub',
        'meta' => ['seo' => ['title' => 'Emergency Sump Pump Repair: Fast 24/7 Basement Service', 'meta_description' => 'x']],
    ]);
    expect(app(MetaBlobAssembler::class)->assemble($withSub->fresh(), new Collection)['seo']['title'])
        ->toBe('Emergency Sump Pump Repair | Sump Pump Gurus');   // subtitle after ": " dropped, brand kept

    // A long single-clause title with NO safe separator → left whole, brand still appended (never mid-word).
    $noSep = Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Page, 'page_type' => PageType::Location,
        'slug' => 'nosep', 'title' => 'NoSep',
        'meta' => ['seo' => ['title' => 'Basement Waterproofing Solutions for a Dry Protected Home', 'meta_description' => 'x']],
    ]);
    expect(app(MetaBlobAssembler::class)->assemble($noSep->fresh(), new Collection)['seo']['title'])
        ->toBe('Basement Waterproofing Solutions for a Dry Protected Home | Sump Pump Gurus');
});

test('a post hidden from search pushes noindex, follow and an indexable one index, follow — read from the column on every assemble', function () {
    PublishHarness::fakeAdapters();
    $site = PublishHarness::site();
    $content = PublishHarness::approvedPage($site);
    $outcome = app(RenderCoordinator::class)->render($content);

    expect(app(MetaBlobAssembler::class)->assemble($content, $outcome->jobs)['seo']['robots'])->toBe('index, follow');

    $content->forceFill(['noindex' => true, 'noindexed_at' => now(), 'noindex_reason' => 'off-topic'])->save();
    expect(app(MetaBlobAssembler::class)->assemble($content->fresh(), $outcome->jobs)['seo']['robots'])->toBe('noindex, follow');

    $content->forceFill(['noindex' => false])->save();
    expect(app(MetaBlobAssembler::class)->assemble($content->fresh(), $outcome->jobs)['seo']['robots'])->toBe('index, follow');
});
