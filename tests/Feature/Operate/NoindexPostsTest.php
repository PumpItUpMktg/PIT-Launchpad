<?php

use App\Activity\ActivityRecorder;
use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Jobs\PublishContent;
use App\Models\ActivityEvent;
use App\Models\Content;
use App\Models\Site;
use App\Operator\Coverage\PostNoindexer;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * PublishContent is ShouldBeUnique: the faked queue never runs a push, so its unique lock would swallow the
 * next dispatch for the same content (an undo right after an apply). Release them as a worker would have.
 *
 * @param  list<string>  $contentIds
 */
function releasePublishLocks(array $contentIds): void
{
    foreach ($contentIds as $id) {
        (new UniqueLock(Cache::store()))->release(new PublishContent($id));
    }
}

function livePost(Site $site, string $slug, array $over = []): Content
{
    return Content::factory()->post()->published()->create(['site_id' => $site->id, 'slug' => $slug, 'title' => ucfirst(str_replace('-', ' ', $slug))] + $over);
}

it('plans one line per slug and blocks everything it cannot settle, writing nothing', function () {
    Queue::fake();
    $site = Site::factory()->create(['brand_name' => 'Apex Plumbing']);
    $other = Site::factory()->create();
    livePost($site, 'sewer-rate-hikes-what-to-do');
    livePost($site, 'already-hidden', ['noindex' => true, 'noindexed_at' => now()->subDay(), 'noindex_reason' => 'off-topic']);
    livePost($site, 'locked-post', ['locked' => true]);
    livePost($site, 'edited-post', ['locally_edited' => true]);
    livePost($site, 'never-pushed', ['wp_post_id' => null]);
    livePost($site, 'a-draft', ['status' => ContentStatus::NeedsReview, 'wp_post_id' => null]);
    livePost($other, 'other-tenant-post');
    Content::factory()->published()->create(['site_id' => $site->id, 'slug' => 'a-service-page', 'kind' => ContentKind::Page]);

    $plan = app(PostNoindexer::class)->plan($site, [
        'https://apex.example/sewer-rate-hikes-what-to-do/', 'Already-Hidden', 'locked-post', 'edited-post', 'never-pushed',
        'a-draft', 'other-tenant-post', 'a-service-page', 'no-such-slug', 'sewer-rate-hikes-what-to-do',
    ]);

    $by = collect($plan)->keyBy('slug');
    expect(array_column($plan, 'slug'))->toHaveCount(10)
        ->and($plan[0]['slug'])->toBe('sewer-rate-hikes-what-to-do')   // keyBy keeps the duplicate's BLOCKED row; the first is the ok one
        ->and($plan[0]['status'])->toBe('ok')
        ->and($by['already-hidden']['status'])->toBe('already')
        ->and($by['already-hidden']['note'])->toContain('off-topic')
        ->and($by['locked-post']['status'])->toBe('blocked')
        ->and($by['edited-post']['status'])->toBe('blocked')
        ->and($by['never-pushed']['status'])->toBe('blocked')
        ->and($by['a-draft']['status'])->toBe('blocked')
        ->and($by['other-tenant-post']['status'])->toBe('blocked')
        ->and($by['a-service-page']['status'])->toBe('blocked')
        ->and($by['no-such-slug']['status'])->toBe('blocked')
        ->and(collect($plan)->last()['note'])->toBe('named twice in the list')
        ->and(PostNoindexer::isClean($plan))->toBeFalse()
        ->and(Content::withoutGlobalScopes()->where('noindex', true)->count())->toBe(1);

    expect(fn () => app(PostNoindexer::class)->apply($site, ['sewer-rate-hikes-what-to-do', 'no-such-slug'], 'x'))->toThrow(InvalidArgumentException::class);
    expect(Content::withoutGlobalScopes()->where('slug', 'sewer-rate-hikes-what-to-do')->value('noindex'))->toBeFalsy();
    Queue::assertNothingPushed();
});

it('hides, lists and undoes — columns stamped, posts still published, one throttled re-push each', function () {
    Queue::fake();
    $site = Site::factory()->create(['brand_name' => 'Apex Plumbing']);
    $a = livePost($site, 'flash-flood-warning-is-your-drainage-ready');
    $b = livePost($site, 'nj-flood-watch-protect-your-basement');
    $keep = livePost($site, 'how-a-sump-pump-works');

    $result = app(PostNoindexer::class)->apply($site, ['flash-flood-warning-is-your-drainage-ready', 'nj-flood-watch-protect-your-basement'], 'dated storm alert', chunk: 1, intervalSeconds: 15);
    expect($result['flagged'])->toBe(2)->and($result['waves'])->toBe(2)->and($result['minutes'])->toBe(0.3);

    foreach ([$a, $b] as $post) {
        $post->refresh();
        expect($post->noindex)->toBeTrue()
            ->and($post->noindexed_at)->not->toBeNull()
            ->and($post->noindex_reason)->toBe('dated storm alert')
            ->and($post->status)->toBe(ContentStatus::Published)   // never unpublished
            ->and($post->wp_post_id)->not->toBeNull();
    }
    expect($keep->fresh()->noindex)->toBeFalse();
    Queue::assertPushed(PublishContent::class, 2);
    Queue::assertPushed(PublishContent::class, fn (PublishContent $j): bool => $j->contentId === $a->id);
    Queue::assertPushed(PublishContent::class, fn (PublishContent $j): bool => $j->contentId === $b->id);
    expect(ActivityEvent::withoutGlobalScopes()->where('kind', ActivityRecorder::REPUSH)->count())->toBe(1);

    $hidden = app(PostNoindexer::class)->hidden($site);
    expect($hidden->pluck('slug')->all())->toBe(['flash-flood-warning-is-your-drainage-ready', 'nj-flood-watch-protect-your-basement']);

    // Hiding again is 'already', not a second write.
    $plan = app(PostNoindexer::class)->plan($site, ['nj-flood-watch-protect-your-basement']);
    expect($plan[0]['status'])->toBe('already');

    // Undo one by slug, then the rest with no slugs.
    releasePublishLocks([$a->id, $b->id]);
    $undo = app(PostNoindexer::class)->undo($site, ['nj-flood-watch-protect-your-basement']);
    expect($undo['restored'])->toBe(1)
        ->and($b->fresh()->noindex)->toBeFalse()->and($b->fresh()->noindexed_at)->toBeNull()->and($b->fresh()->noindex_reason)->toBeNull()
        ->and($a->fresh()->noindex)->toBeTrue();
    $undoAll = app(PostNoindexer::class)->undo($site, []);
    expect($undoAll['restored'])->toBe(1)->and($a->fresh()->noindex)->toBeFalse()
        ->and(app(PostNoindexer::class)->hidden($site))->toHaveCount(0);
    Queue::assertPushed(PublishContent::class, 4);
});

it('runs from the command: plan fails on BLOCKED, execute applies from --slug and --file, --list and --undo round-trip', function () {
    Queue::fake();
    $site = Site::factory()->create(['brand_name' => 'Apex Plumbing']);
    livePost($site, 'post-one');
    livePost($site, 'post-two');
    $file = tempnam(sys_get_temp_dir(), 'slugs');
    file_put_contents($file, "# Off-topic\npost-two\n\n");

    $this->artisan('launchpad:noindex-posts', ['--site' => 'Apex Plumbing', '--slug' => ['post-one', 'missing'], '--reason' => 'off-topic'])
        ->expectsOutputToContain('PLAN')
        ->expectsOutputToContain('BLOCKED')
        ->assertFailed();
    expect(Content::withoutGlobalScopes()->where('noindex', true)->count())->toBe(0);

    $this->artisan('launchpad:noindex-posts', ['--site' => $site->id, '--slug' => ['post-one'], '--file' => $file, '--reason' => 'off-topic'])
        ->expectsOutputToContain('2 ok · 0 already · 0 BLOCKED')
        ->expectsOutputToContain('Plan only')
        ->assertSuccessful();
    expect(Content::withoutGlobalScopes()->where('noindex', true)->count())->toBe(0);
    Queue::assertNothingPushed();

    $this->artisan('launchpad:noindex-posts', ['--site' => $site->id, '--slug' => ['post-one'], '--file' => $file, '--reason' => 'off-topic', '--execute' => true])
        ->expectsOutputToContain('Hid 2 post(s)')
        ->assertSuccessful();
    expect(Content::withoutGlobalScopes()->where('noindex', true)->count())->toBe(2);
    Queue::assertPushed(PublishContent::class, 2);

    $this->artisan('launchpad:noindex-posts', ['--site' => $site->id, '--list' => true])
        ->expectsOutputToContain('2 hidden post(s)')
        ->expectsOutputToContain('post-two')
        ->expectsOutputToContain('off-topic')
        ->assertSuccessful();

    releasePublishLocks(Content::withoutGlobalScopes()->where('site_id', $site->id)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    $this->artisan('launchpad:noindex-posts', ['--site' => $site->id, '--undo' => true, '--execute' => true])
        ->expectsOutputToContain('Restored 2 post(s)')
        ->assertSuccessful();
    expect(Content::withoutGlobalScopes()->where('noindex', true)->count())->toBe(0);
    Queue::assertPushed(PublishContent::class, 4);

    $this->artisan('launchpad:noindex-posts', ['--site' => $site->id])->assertFailed();           // no slugs
    $this->artisan('launchpad:noindex-posts', ['--slug' => ['post-one']])->assertFailed();         // no site
    @unlink($file);
});
