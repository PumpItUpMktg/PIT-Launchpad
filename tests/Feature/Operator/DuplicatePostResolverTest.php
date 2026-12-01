<?php

use App\Console\Commands\ResolveDuplicatePostsCommand;
use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Enums\RedirectSource;
use App\Integrations\Wordpress\WordpressClient;
use App\Integrations\Wordpress\WordpressClientFactory;
use App\Models\Content;
use App\Models\GscUrlDaily;
use App\Models\Redirect;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use App\Operator\Coverage\DuplicatePostResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

function rPost(Site $s, string $title, string $slug, int $wpId, ?string $publishedAt = '2026-08-01'): Content
{
    return Content::factory()->create([
        'site_id' => $s->id, 'kind' => ContentKind::Post, 'page_type' => null,
        'status' => ContentStatus::Published, 'title' => $title, 'slug' => $slug,
        'wp_post_id' => $wpId, 'published_at' => $publishedAt, 'body' => '<p>x</p>',
    ]);
}

function rGsc(Site $s, string $url, int $impr, ?float $pos): void
{
    GscUrlDaily::create([
        'site_id' => $s->id, 'grain_hash' => hash('sha256', $url), 'date' => now()->subDay()->toDateString(),
        'url' => $url, 'impressions' => $impr, 'clicks' => 0, 'ctr' => 0, 'position' => $pos,
    ]);
}

/** Mock the WP factory so redirect-push + delete don't hit the network. */
function rFakeWp(): void
{
    $client = Mockery::mock(WordpressClient::class);
    $client->shouldReceive('upsertRedirects')->andReturn([]);
    $client->shouldReceive('deleteContent')->andReturnTrue();
    $factory = Mockery::mock(WordpressClientFactory::class);
    $factory->shouldReceive('forSite')->andReturn($client);
    app()->instance(WordpressClientFactory::class, $factory);
}

it('keeps the earner (even when it is the -N twin) and 301s the loser → it', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $original = rPost($site, 'Prevent Flooding', 'prevent-flooding-home', 100);
    $twin = rPost($site, 'Prevent Flooding', 'prevent-flooding-home-2', 200);
    rGsc($site, 'https://spg.example/prevent-flooding-home-2/', 1, 11.0); // the -2 earns
    rGsc($site, 'https://spg.example/prevent-flooding-home/', 0, null);

    $plan = app(DuplicatePostResolver::class)->plan($site, 3650);

    expect($plan)->toHaveCount(1)
        ->and($plan[0]['resolvable'])->toBeTrue()
        ->and($plan[0]['reason'])->toBe('earner')
        ->and($plan[0]['keeper']['content_id'])->toBe($twin->id)
        ->and($plan[0]['keeper']['path'])->toBe('/prevent-flooding-home-2')
        ->and($plan[0]['losers'][0]['content_id'])->toBe($original->id)
        ->and($plan[0]['losers'][0]['from'])->toBe('/prevent-flooding-home')
        ->and($plan[0]['losers'][0]['to'])->toBe('/prevent-flooding-home-2');
});

it('keeps the clean slug when every member has zero impressions (slug quality decides)', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $clean = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding', 100);
    $twin = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding-2', 200);
    // no GSC rows → both zero

    $plan = app(DuplicatePostResolver::class)->plan($site, 3650);

    expect($plan[0]['resolvable'])->toBeTrue()
        ->and($plan[0]['reason'])->toBe('clean-slug')
        ->and($plan[0]['keeper']['content_id'])->toBe($clean->id)
        ->and($plan[0]['losers'][0]['content_id'])->toBe($twin->id)
        ->and($plan[0]['losers'][0]['from'])->toBe('/sump-pump-flooding-2')
        ->and($plan[0]['losers'][0]['to'])->toBe('/sump-pump-flooding');
});

it('reports an ambiguous earner (equal impressions) and NEVER resolves it silently — the Radon case', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $original = rPost($site, 'Radon Test Tampering', 'radon-test-tampering', 100);
    $twin = rPost($site, 'Radon Test Tampering', 'radon-test-tampering-2', 200);
    // Equal impressions, differing positions — the -2 sits better, which the impression rule can't see.
    rGsc($site, 'https://spg.example/radon-test-tampering/', 2, 7.5);
    rGsc($site, 'https://spg.example/radon-test-tampering-2/', 2, 4.5);

    $plan = app(DuplicatePostResolver::class)->plan($site, 3650);

    expect($plan[0]['resolvable'])->toBeFalse()
        ->and($plan[0]['reason'])->toBe('ambiguous-earner')
        ->and($plan[0]['keeper'])->toBeNull()
        ->and(collect($plan[0]['members'])->pluck('content_id')->sort()->values()->all())
        ->toBe(collect([$original->id, $twin->id])->sort()->values()->all())
        ->and(app(DuplicatePostResolver::class)->apply($site, 3650))->toBe([]); // nothing applied
});

it('settles an ambiguous group with a per-group --keep override (the human names the winner)', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $original = rPost($site, 'Radon Test Tampering', 'radon-test-tampering', 100);
    $twin = rPost($site, 'Radon Test Tampering', 'radon-test-tampering-2', 200);
    rGsc($site, 'https://spg.example/radon-test-tampering/', 2, 7.5);
    rGsc($site, 'https://spg.example/radon-test-tampering-2/', 2, 4.5);

    // Pin the -2 (better position) as keeper.
    $plan = app(DuplicatePostResolver::class)->plan($site, 3650, [$twin->id]);

    expect($plan[0]['resolvable'])->toBeTrue()
        ->and($plan[0]['reason'])->toBe('operator-override')
        ->and($plan[0]['keeper']['content_id'])->toBe($twin->id)
        ->and($plan[0]['losers'][0]['content_id'])->toBe($original->id)
        ->and($plan[0]['losers'][0]['to'])->toBe('/radon-test-tampering-2');
});

it('applies: writes the 301, verifies it is SERVING, then removes the loser post', function () {
    rFakeWp();
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $clean = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding', 100);
    $twin = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding-2', 200);

    Http::fake([
        'spg.example/sump-pump-flooding-2/*' => Http::response('', 301, ['Location' => 'https://spg.example/sump-pump-flooding/']), // trailing * matches the ?__lpverify= cache-buster
        '*' => Http::response('', 200),
    ]);

    $out = app(DuplicatePostResolver::class)->apply($site, 3650);

    expect($out)->toHaveCount(1)
        ->and($out[0]['redirected'])->toBeTrue()
        ->and($out[0]['verified'])->toBeTrue()
        ->and($out[0]['removed'])->toBeTrue()
        ->and(Redirect::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->where('from_url', '/sump-pump-flooding-2')->first()->to_url)->toBe('/sump-pump-flooding')
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($twin->id))->toBeNull()       // loser removed
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($clean->id))->not->toBeNull(); // keeper stays
});

it('NEVER removes the post when the redirect is not confirmed serving (no 404 gap)', function () {
    rFakeWp();
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding', 100);
    $twin = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding-2', 200);

    // The loser URL still serves 200 (redirect NOT live yet) — removal must be withheld.
    Http::fake(['*' => Http::response('', 200)]);

    $out = app(DuplicatePostResolver::class)->apply($site, 3650);

    expect($out[0]['redirected'])->toBeTrue()
        ->and($out[0]['verified'])->toBeFalse()
        ->and($out[0]['removed'])->toBeFalse()
        ->and($out[0]['note'])->toContain('left live')
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($twin->id))->not->toBeNull(); // post kept
});

it('command --execute confirms at ORIGIN and prints a CDN purge reminder naming the removed URLs', function () {
    rFakeWp();
    $site = Site::factory()->create(['brand_name' => 'SPG', 'domain_url' => 'https://spg.example']);
    $clean = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding', 100);
    $twin = rPost($site, 'Sump Pump Maintenance Tips', 'sump-pump-flooding-2', 200);
    Http::fake([
        'spg.example/sump-pump-flooding-2/*' => Http::response('', 301, ['Location' => 'https://spg.example/sump-pump-flooding/']),
        '*' => Http::response('', 200),
    ]);

    $code = Artisan::call('launchpad:resolve-duplicate-posts', ['--site' => $site->id, '--days' => 3650, '--execute' => true]);
    $out = Artisan::output();

    expect($code)->toBe(0)
        ->and($out)->toContain('PURGE')                                       // "verified" no longer overstates
        ->and($out)->toContain('https://spg.example/sump-pump-flooding-2/')   // the exact URL to purge
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($twin->id))->toBeNull(); // and it was removed
});

it('command is report-only by default, prints blocked members with their content id, and writes nothing', function () {
    $site = Site::factory()->create(['brand_name' => 'SPG', 'domain_url' => 'https://spg.example']);
    $original = rPost($site, 'Radon Test Tampering', 'radon-test-tampering', 100);
    $twin = rPost($site, 'Radon Test Tampering', 'radon-test-tampering-2', 200);
    rGsc($site, 'https://spg.example/radon-test-tampering/', 2, 7.5);
    rGsc($site, 'https://spg.example/radon-test-tampering-2/', 2, 4.5);

    $code = Artisan::call('launchpad:resolve-duplicate-posts', ['--site' => $site->id, '--days' => 3650]);
    $out = Artisan::output();

    expect($code)->toBe(0)
        ->and($out)->toContain('BLOCKED (ambiguous-earner)')
        ->and($out)->toContain($twin->id)          // the content id to pass to --keep is printed
        ->and($out)->toContain('pin one with --keep')
        ->and(Redirect::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->count())->toBe(0)
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($original->id))->not->toBeNull();
});

it('a near-duplicate group (different slugs) is reported but not resolved until --include-near, or a --keep pin', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $a = rPost($site, 'Sump Pump Vent: What It Does and Why It Matters', 'sump-pump-vent-what-it-does-and-why-it-matters', 300);
    $b = rPost($site, 'Sump Pump Vent: What It Is and Why It Matters', 'sump-pump-vent-what-it-is-and-why-it-matters', 301);
    rGsc($site, 'https://spg.example/sump-pump-vent-what-it-does-and-why-it-matters/', 250, 5.0);
    rGsc($site, 'https://spg.example/sump-pump-vent-what-it-is-and-why-it-matters/', 40, 7.0);

    $plan = app(DuplicatePostResolver::class)->plan($site, 28);
    expect($plan)->toHaveCount(1)
        ->and($plan[0]['kind'])->toBe('title')
        ->and($plan[0]['resolvable'])->toBeFalse()
        ->and($plan[0]['reason'])->toContain('near-duplicate');

    $opted = app(DuplicatePostResolver::class)->plan($site, 28, [], includeNear: true);
    expect($opted[0]['resolvable'])->toBeTrue()
        ->and($opted[0]['reason'])->toBe('earner')
        ->and($opted[0]['keeper']['content_id'])->toBe($a->id)
        ->and($opted[0]['losers'][0]['from'])->toBe('/sump-pump-vent-what-it-is-and-why-it-matters')
        ->and($opted[0]['losers'][0]['to'])->toBe('/sump-pump-vent-what-it-does-and-why-it-matters');

    // A pin settles it without the flag — the operator named the winner.
    $pinned = app(DuplicatePostResolver::class)->plan($site, 28, [$b->id]);
    expect($pinned[0]['resolvable'])->toBeTrue()->and($pinned[0]['reason'])->toBe('operator-override')->and($pinned[0]['keeper']['content_id'])->toBe($b->id);

    // Nothing is written without the flag, even with --execute.
    rFakeWp();
    Artisan::call('launchpad:resolve-duplicate-posts', ['--site' => $site->id, '--days' => 28, '--execute' => true]);
    expect(Redirect::withoutGlobalScope(SiteScope::class)->count())->toBe(0)
        ->and(Artisan::output())->toContain('BLOCKED')->toContain('near-duplicate');
});

it('an oversized near group is blocked even with --include-near', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    for ($i = 0; $i < 5; $i++) {
        rPost($site, 'Flood Watch NJ: What It Means', 'flood-watch-nj-take-'.chr(97 + $i), 400 + $i);
    }
    rGsc($site, 'https://spg.example/flood-watch-nj-take-a/', 50, 9.0);

    $plan = app(DuplicatePostResolver::class)->plan($site, 28, [], includeNear: true);
    expect($plan)->toHaveCount(1)->and($plan[0]['resolvable'])->toBeFalse()->and($plan[0]['reason'])->toContain('oversized');
});

it('--pair plans ONLY the named pairs: keeper = the second slug whatever the impressions say, detection skipped', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    // The new copy EARNS more right now (fresh crawl), the operator still names the elder as keeper.
    $copy = rPost($site, 'Car Wash Oil Water Separator', 'car-wash-oil-water-separator-what-every-owner-should-know', 500);
    $elder = rPost($site, 'Car Wash Oil Water Separator', 'car-wash-oil-water-separator-a-complete-owners-guide', 501, '2026-03-01');
    rGsc($site, 'https://spg.example/car-wash-oil-water-separator-what-every-owner-should-know/', 300, 9.0);
    rGsc($site, 'https://spg.example/car-wash-oil-water-separator-a-complete-owners-guide/', 20, 11.0);
    // An unrelated -2 family detection WOULD group — it must not appear in a pair run.
    rPost($site, 'Sump Pump Oil', 'sump-pump-oil', 600);
    rPost($site, 'Sump Pump Oil', 'sump-pump-oil-2', 601);

    $plan = app(DuplicatePostResolver::class)->planPairs($site, [
        ['https://spg.example/car-wash-oil-water-separator-what-every-owner-should-know/', '/car-wash-oil-water-separator-a-complete-owners-guide'],
    ], 28);

    expect($plan)->toHaveCount(1)
        ->and($plan[0]['kind'])->toBe('pair')
        ->and($plan[0]['resolvable'])->toBeTrue()
        ->and($plan[0]['reason'])->toBe('operator-pair')
        ->and($plan[0]['keeper']['content_id'])->toBe($elder->id)
        ->and($plan[0]['keeper']['impressions'])->toBe(20)
        ->and($plan[0]['losers'])->toHaveCount(1)
        ->and($plan[0]['losers'][0]['content_id'])->toBe($copy->id)
        ->and($plan[0]['losers'][0]['from'])->toBe('/car-wash-oil-water-separator-what-every-owner-should-know')
        ->and($plan[0]['losers'][0]['to'])->toBe('/car-wash-oil-water-separator-a-complete-owners-guide')
        ->and($plan[0]['losers'][0]['impressions'])->toBe(300)
        ->and(collect($plan[0]['members'])->pluck('slug')->all())->not->toContain('sump-pump-oil-2');
});

it('--pair reports a pair it cannot honour (unknown slug, unpublished keeper, from = to, a chain) and never guesses', function () {
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    rPost($site, 'A', 'post-a', 700);
    rPost($site, 'B', 'post-b', 701);
    rPost($site, 'C', 'post-c', 702);
    Content::factory()->create([
        'site_id' => $site->id, 'kind' => ContentKind::Post, 'page_type' => null,
        'status' => ContentStatus::Drafted, 'title' => 'Draft', 'slug' => 'post-draft', 'body' => '<p>x</p>',
    ]);

    $plan = app(DuplicatePostResolver::class)->planPairs($site, [
        ['post-missing', 'post-a'],   // from is not a live post
        ['post-a', 'post-draft'],     // keeper is not live
        ['post-b', 'post-b'],         // same slug
        ['post-a', 'post-b'],         // chain: b is redirected by the next pair
        ['post-b', 'post-c'],         // fine
    ], 28);

    expect($plan)->toHaveCount(5)
        ->and($plan[0]['resolvable'])->toBeFalse()->and($plan[0]['reason'])->toContain('no live post at /post-missing')
        ->and($plan[1]['resolvable'])->toBeFalse()->and($plan[1]['reason'])->toContain('keeper must be live')
        ->and($plan[2]['resolvable'])->toBeFalse()->and($plan[2]['reason'])->toContain('same slug')
        ->and($plan[3]['resolvable'])->toBeFalse()->and($plan[3]['reason'])->toContain('chain')
        ->and($plan[4]['resolvable'])->toBeTrue()->and($plan[4]['losers'][0]['from'])->toBe('/post-b')->and($plan[4]['losers'][0]['to'])->toBe('/post-c');
});

it('command --pair requires --site, parses from:to / from>to / URLs, and --execute applies exactly the named pairs', function () {
    rFakeWp();
    $site = Site::factory()->create(['brand_name' => 'SPG', 'domain_url' => 'https://spg.example']);
    $copy = rPost($site, 'How Often Should a Sump Pump Run', 'how-often-should-a-sump-pump-run-and-when-to-worry', 800);
    $elder = rPost($site, 'How Often Should a Sump Pump Run', 'how-often-should-a-sump-pump-run-and-whats-normal', 801, '2026-02-01');
    $untouched = rPost($site, 'Sump Pump Oil', 'sump-pump-oil', 802);
    $untouchedTwin = rPost($site, 'Sump Pump Oil', 'sump-pump-oil-2', 803);
    Http::fake([
        'spg.example/how-often-should-a-sump-pump-run-and-when-to-worry/*' => Http::response('', 301, ['Location' => 'https://spg.example/how-often-should-a-sump-pump-run-and-whats-normal/']),
        '*' => Http::response('', 200),
    ]);

    expect(ResolveDuplicatePostsCommand::parsePair('a-b:c-d'))->toBe(['a-b', 'c-d'])
        ->and(ResolveDuplicatePostsCommand::parsePair(' /a-b/ > https://spg.example/c-d/ '))->toBe(['a-b', 'c-d'])
        ->and(ResolveDuplicatePostsCommand::parsePair('https://spg.example/a-b/:https://spg.example/c-d'))->toBe(['a-b', 'c-d'])
        ->and(ResolveDuplicatePostsCommand::parsePair('just-one-slug'))->toBeNull();

    // No --site → refused before anything is read.
    $code = Artisan::call('launchpad:resolve-duplicate-posts', ['--pair' => ['how-often-should-a-sump-pump-run-and-when-to-worry:how-often-should-a-sump-pump-run-and-whats-normal'], '--execute' => true]);
    expect($code)->toBe(1)->and(Artisan::output())->toContain('pass --site')
        ->and(Redirect::withoutGlobalScope(SiteScope::class)->count())->toBe(0);

    $code = Artisan::call('launchpad:resolve-duplicate-posts', [
        '--site' => $site->id, '--execute' => true,
        '--pair' => ['how-often-should-a-sump-pump-run-and-when-to-worry > how-often-should-a-sump-pump-run-and-whats-normal'],
    ]);
    $out = Artisan::output();

    expect($code)->toBe(0)
        ->and($out)->toContain('Resolving ONLY the 1 named pair(s)')
        ->and($out)->toContain('[--pair]')
        ->and($out)->toContain('https://spg.example/how-often-should-a-sump-pump-run-and-when-to-worry/')   // purge reminder names the removed URL
        ->and($out)->toContain('Remaining resolvable duplicate-post group(s) after re-read: 0')
        ->and(Redirect::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->where('from_url', '/how-often-should-a-sump-pump-run-and-when-to-worry')->first()?->to_url)->toBe('/how-often-should-a-sump-pump-run-and-whats-normal')
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($copy->id))->toBeNull()            // the named loser is gone
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($elder->id))->not->toBeNull()      // the named keeper stays
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($untouched->id))->not->toBeNull()  // the un-named -2 family …
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($untouchedTwin->id))->not->toBeNull()   // … is left exactly as it was
        ->and(Redirect::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->count())->toBe(1);
});

it('folding a post that is itself a redirect target repoints those redirects to the new keeper (no chain) and retires a would-be loop', function () {
    rFakeWp();
    $site = Site::factory()->create(['domain_url' => 'https://spg.example']);
    $loser = rPost($site, 'Sump Pump Not Working and Basement Flooded', 'sump-pump-not-working-and-basement-flooded-what-to-do', 900);
    $keeper = rPost($site, 'Sump Pump Flooded Basement', 'sump-pump-flooded-basement-causes-fixes-and-prevention', 901, '2026-03-01');
    // Two earlier retirements already point at the loser (one with a trailing slash, one as a full URL) …
    Redirect::withoutGlobalScope(SiteScope::class)->create(['site_id' => $site->id, 'from_url' => '/sump-pump-not-working-and-basement-flooded-fix-it-now', 'to_url' => '/sump-pump-not-working-and-basement-flooded-what-to-do/', 'code' => 301, 'status' => 'active', 'source' => RedirectSource::Duplicate->value]);
    Redirect::withoutGlobalScope(SiteScope::class)->create(['site_id' => $site->id, 'from_url' => '/sump-pump-flooded-basement-what-to-do-and-how-to-prevent-it', 'to_url' => 'https://spg.example/sump-pump-not-working-and-basement-flooded-what-to-do', 'code' => 301, 'status' => 'active', 'source' => RedirectSource::Duplicate->value]);
    // … one would loop once repointed (keeper → loser) …
    Redirect::withoutGlobalScope(SiteScope::class)->create(['site_id' => $site->id, 'from_url' => '/sump-pump-flooded-basement-causes-fixes-and-prevention', 'to_url' => '/sump-pump-not-working-and-basement-flooded-what-to-do', 'code' => 301, 'status' => 'active', 'source' => RedirectSource::Duplicate->value]);
    // … and one unrelated redirect must not move.
    Redirect::withoutGlobalScope(SiteScope::class)->create(['site_id' => $site->id, 'from_url' => '/old-radon-post', 'to_url' => '/radon-fan-guide', 'code' => 301, 'status' => 'active', 'source' => RedirectSource::Duplicate->value]);
    Http::fake([
        'spg.example/sump-pump-not-working-and-basement-flooded-what-to-do/*' => Http::response('', 301, ['Location' => 'https://spg.example/sump-pump-flooded-basement-causes-fixes-and-prevention/']),
        '*' => Http::response('', 200),
    ]);

    $out = app(DuplicatePostResolver::class)->applyPairs($site, [['sump-pump-not-working-and-basement-flooded-what-to-do', 'sump-pump-flooded-basement-causes-fixes-and-prevention']], 28);

    $byFrom = Redirect::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->get()->keyBy('from_url');
    expect($out)->toHaveCount(1)
        ->and($out[0]['removed'])->toBeTrue()
        ->and($out[0]['repointed'])->toBe(2)
        ->and($out[0]['note'])->toContain('2 chained redirect(s) repointed')->toContain('1 looping redirect(s) retired')
        ->and($byFrom['/sump-pump-not-working-and-basement-flooded-fix-it-now']->to_url)->toBe('/sump-pump-flooded-basement-causes-fixes-and-prevention')
        ->and($byFrom['/sump-pump-flooded-basement-what-to-do-and-how-to-prevent-it']->to_url)->toBe('/sump-pump-flooded-basement-causes-fixes-and-prevention')
        ->and($byFrom['/sump-pump-flooded-basement-causes-fixes-and-prevention']->status)->toBe('inactive')
        ->and($byFrom['/old-radon-post']->to_url)->toBe('/radon-fan-guide')
        ->and($byFrom['/sump-pump-not-working-and-basement-flooded-what-to-do']->to_url)->toBe('/sump-pump-flooded-basement-causes-fixes-and-prevention')
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($loser->id))->toBeNull()
        ->and(Content::withoutGlobalScope(SiteScope::class)->find($keeper->id))->not->toBeNull();
});
