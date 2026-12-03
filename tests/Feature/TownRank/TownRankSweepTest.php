<?php

use App\Enums\SiteStatus;
use App\Jobs\CollectTownRankScan;
use App\Jobs\IngestCoverageScans;
use App\Jobs\IngestTownRankScans;
use App\Jobs\RunTownRankSweep;
use App\Models\CoverageArea;
use App\Models\Keyword;
use App\Models\Location;
use App\Models\Site;
use App\Models\TownRankPoint;
use App\Models\TownRankScan;
use App\TownRank\TownRankSweep;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function sweepSite(int $towns = 2): array
{
    $site = Site::factory()->create(['brand_name' => 'SPG', 'domain_url' => 'https://spg.com', 'status' => SiteStatus::Live]);
    $loc = Location::factory()->create(['site_id' => $site->id, 'lat' => 40.0, 'lng' => -74.0]);
    for ($i = 0; $i < $towns; $i++) {
        CoverageArea::factory()->create(['site_id' => $site->id, 'name' => "Town {$i}", 'population' => 100, 'lat' => 40.0 + $i / 100, 'lng' => -74.0, 'source_location_ids' => [$loc->id]]);
    }
    $grid = Keyword::factory()->create(['site_id' => $site->id, 'query' => 'sump pump service', 'is_grid_keyword' => true]);
    $scanned = Keyword::factory()->create(['site_id' => $site->id, 'query' => 'sump pump repair', 'is_grid_keyword' => false]);
    Keyword::factory()->create(['site_id' => $site->id, 'query' => 'unrelated', 'is_grid_keyword' => false, 'track_town_rank' => false]);   // never scanned, not grid, not tracked → not in the set

    return [$site, $grid, $scanned];
}

function sweepFakeQueue(int $count): void
{
    $ids = collect(range(0, max(0, $count - 1)))->map(fn ($i): string => "stask-{$i}");
    Http::fake([
        '*/serp/google/organic/task_post' => Http::response(['status_code' => 20000, 'tasks' => $ids->map(fn ($id): array => ['id' => $id, 'status_code' => 20000])->all()]),
        '*/serp/google/organic/tasks_ready' => Http::response(['status_code' => 20000, 'tasks' => [['id' => 'r', 'status_code' => 20000, 'result' => $ids->map(fn ($id): array => ['id' => $id])->all()]]]),
        '*/serp/google/organic/task_get/advanced/*' => Http::response(['status_code' => 20000, 'tasks' => [['id' => 'g', 'status_code' => 20000, 'result' => [['items' => [['type' => 'organic', 'rank_absolute' => 2, 'url' => 'https://spg.com/x', 'domain' => 'spg.com']]]]]]]),
    ]);
}

it('a pair is due when never scanned or past the cadence; fresh and pending scans are not re-posted', function () {
    config()->set('launchpad.town_rank.cadence_days', 7);
    [$site, $grid, $scanned] = sweepSite();
    // "repair" is in the set because it was scanned before — the scanner flags what it spends requests on,
    // and the 2027_04_27 migration backfilled the keywords scanned before that rule existed.
    $scanned->forceFill(['track_town_rank' => true])->save();
    TownRankScan::create(['site_id' => $site->id, 'keyword_id' => $scanned->id, 'mode' => 'local', 'status' => 'complete', 'scanned_at' => now()->subDays(2)]);
    TownRankScan::create(['site_id' => $site->id, 'keyword_id' => $scanned->id, 'mode' => 'town_query', 'status' => 'complete', 'scanned_at' => now()->subDays(9)]);
    // grid keyword: local pending (not due), town_query never scanned (due).
    TownRankScan::create(['site_id' => $site->id, 'keyword_id' => $grid->id, 'mode' => 'local', 'status' => 'pending', 'scanned_at' => now()->subDays(20)]);

    // A keyword tracked on the Town Rank wall (never scanned, not grid) is in the set: both modes due.
    Keyword::factory()->create(['site_id' => $site->id, 'query' => 'battery backup', 'is_grid_keyword' => false, 'track_town_rank' => true]);

    $due = app(TownRankSweep::class)->due($site);

    // Fill order: grid keywords first, then never-scanned, then the longest-unscanned.
    expect(array_map(fn (array $p): string => $p['keyword']->query.'·'.$p['mode'], $due))
        ->toBe(['sump pump service·town_query', 'battery backup·local', 'battery backup·town_query', 'sump pump repair·town_query']);
});

it('plans requests = towns × due pairs and fills the ceiling in order — what does not fit rolls to the next sweep, never a whole-site skip', function () {
    sweepFakeQueue(2);
    [$site] = sweepSite(2);   // grid keyword never scanned → 2 pairs due → 4 requests, 2 per pair

    // Ceiling 3: one pair (2 requests) fits, the second (another 2) would cross it and waits.
    config()->set('launchpad.town_rank.request_ceiling', 3);
    $plan = app(TownRankSweep::class)->plan($site);
    expect($plan['requests'])->toBe(4)->and($plan['over_ceiling'])->toBeTrue()
        ->and($plan['posting'])->toHaveCount(1)->and($plan['deferred'])->toHaveCount(1)
        ->and($plan['posting_requests'])->toBe(2)
        ->and($plan['posting'][0]['mode'])->toBe('local');
    expect(app(TownRankSweep::class)->run($site))->toMatchArray(['posted' => 1, 'requests' => 2, 'deferred' => 1]);
    expect(TownRankScan::query()->withoutGlobalScopes()->where('site_id', $site->id)->where('status', 'pending')->count())->toBe(1);

    // The next sweep: the posted pair is pending (not due), the deferred one now fits.
    expect(app(TownRankSweep::class)->run($site))->toMatchArray(['posted' => 1, 'requests' => 2, 'deferred' => 0]);
    expect(TownRankScan::query()->withoutGlobalScopes()->where('site_id', $site->id)->where('status', 'pending')->count())->toBe(2);
    expect(app(TownRankSweep::class)->due($site))->toBe([]);
});

it('a single pair wider than the ceiling can never post: nothing is sent and the job says so', function () {
    Http::fake();
    [$site] = sweepSite(2);
    config()->set('launchpad.town_rank.request_ceiling', 1);   // one pair is 2 requests

    $plan = app(TownRankSweep::class)->plan($site);
    expect($plan['posting'])->toBe([])->and($plan['deferred'])->toHaveCount(2);
    expect(app(TownRankSweep::class)->run($site))->toMatchArray(['posted' => 0, 'deferred' => 2, 'over_ceiling' => true]);
    Http::assertNothingSent();

    $this->artisan('launchpad:town-rank-sweep', ['--site' => $site->id, '--dry-run' => true])
        ->expectsOutputToContain('nothing fits: one pair is 2 request(s), the ceiling is 1')
        ->assertExitCode(0);
});

it('the sweep command plans per eligible site and dispatches one job per site unless --dry-run', function () {
    Queue::fake();
    Http::fake();
    [$site] = sweepSite(2);
    Site::factory()->create(['brand_name' => 'Onboarding Co', 'status' => SiteStatus::Onboarding]);   // not eligible

    $this->artisan('launchpad:town-rank-sweep', ['--dry-run' => true])
        ->expectsOutputToContain('SPG — 2 town(s) × 2 due pair(s) = 4 request(s)')
        ->expectsOutputToContain('posting: sump pump service · local, sump pump service · town_query')
        ->expectsOutputToContain('Dry run')
        ->assertExitCode(0);
    Queue::assertNothingPushed();

    // Over the ceiling: the plan names what posts now and what rolls, and the site is still dispatched.
    config()->set('launchpad.town_rank.request_ceiling', 3);
    $this->artisan('launchpad:town-rank-sweep', ['--dry-run' => true])
        ->expectsOutputToContain('posting 1 pair(s) = 2 request(s) (~$0.00) under the ceiling (3); 1 roll to the next sweep')
        ->expectsOutputToContain('deferred: sump pump service · town_query')
        ->assertExitCode(0);
    config()->set('launchpad.town_rank.request_ceiling', 100);

    $this->artisan('launchpad:town-rank-sweep')
        ->expectsOutputToContain('Dispatched 1 site sweep(s)')
        ->assertExitCode(0);
    Queue::assertPushed(RunTownRankSweep::class, fn (RunTownRankSweep $j): bool => $j->siteId === (string) $site->id);
    Queue::assertPushed(RunTownRankSweep::class, 1);
});

it('the ingest dispatcher hands each pending scan its own collector; a task not finished yet waits, an expired scan closes as partial', function () {
    // The specific stub first: stubs match in registration order, and the queue fake's task_get is a wildcard.
    Http::fake(['*/task_get/advanced/never-ready' => Http::response(['status_code' => 20000, 'tasks' => [['id' => 'never-ready', 'status_code' => 40602, 'status_message' => 'Task In Queue.']]])]);
    sweepFakeQueue(2);
    [$site, $grid] = sweepSite(2);
    config()->set('launchpad.town_rank.request_ceiling', 100);
    app(TownRankSweep::class)->run($site);   // 2 pending scans, 2 towns each
    // A stale pending scan whose task DataForSEO never finished (406xx on a direct read).
    $stale = TownRankScan::create(['site_id' => $site->id, 'keyword_id' => $grid->id, 'mode' => 'local', 'status' => 'pending', 'points_count' => 1, 'scanned_at' => now()->subHours(30)]);
    $never = TownRankPoint::create(['site_id' => $site->id, 'scan_id' => $stale->id, 'label' => 'Old', 'lat' => 40.0, 'lng' => -74.0, 'query' => 'q', 'provider_task_id' => 'never-ready', 'collected_at' => null]);

    // The queue is sync here: the dispatcher's per-scan jobs run inline, each with its own budget.
    config()->set('launchpad.town_rank.ingest_batch', 3);
    (new IngestTownRankScans)->handle();

    expect(TownRankPoint::query()->withoutGlobalScopes()->whereNotNull('collected_at')->count())->toBe(4)   // both fresh scans, fully — per-scan budgets
        ->and(TownRankScan::query()->withoutGlobalScopes()->where('site_id', $site->id)->where('status', 'complete')->count())->toBe(2)
        ->and($never->fresh()->read_attempts)->toBe(0)         // not finished on the vendor's side is not a failed read
        ->and($stale->fresh()->status)->toBe('partial');       // expired → closed over what it has
});

it('puts the collectors on the configured ranking lane, and on the default queue when none is set', function () {
    config(['launchpad.town_rank.queue' => null, 'launchpad.geo_grid.queue' => null]);
    expect((new IngestTownRankScans)->queue)->toBeNull()
        ->and((new CollectTownRankScan('scan-1'))->queue)->toBeNull()
        ->and((new IngestCoverageScans)->queue)->toBeNull();

    config(['launchpad.town_rank.queue' => 'high', 'launchpad.geo_grid.queue' => 'high']);
    expect((new IngestTownRankScans)->queue)->toBe('high')
        ->and((new CollectTownRankScan('scan-1'))->queue)->toBe('high')
        ->and((new IngestCoverageScans)->queue)->toBe('high');
});
