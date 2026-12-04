<?php

namespace App\Operator\Coverage;

use App\Activity\ActivityRecorder;
use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Jobs\PublishContent;
use App\Models\Content;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Hide live blog posts from search engines — and bring them back. The post stays published and reachable;
 * only `Content.noindex` flips, and a re-push carries it to WordPress where the companion plugin emits
 * `<meta name="robots" content="noindex, follow">` and drops the post from the sitemap. Nothing is deleted,
 * unpublished or redirected. Reversible per post ({@see undo()}); the hidden list is the column
 * ({@see hidden()}), with when and why.
 *
 * {@see plan()} is read-only and settles every slug before anything is written: a slug that is not one of this
 * tenant's LIVE posts, a slug named twice, or a post WordPress would refuse to overwrite (locked / locally
 * edited — the flag could never reach the page) is BLOCKED, and a plan with any BLOCKED line applies nothing.
 * {@see apply()} / {@see undo()} write the columns in one transaction and queue one PublishContent per post in
 * throttled waves (the launchpad:repush-published cadence) so the tenant's WordPress never sees a burst.
 */
final class PostNoindexer
{
    public const OK = 'ok';

    public const ALREADY = 'already';

    public const BLOCKED = 'blocked';

    public function __construct(private readonly ActivityRecorder $activity) {}

    /**
     * @param  list<string>  $slugs
     * @return list<array{slug: string, status: 'ok'|'already'|'blocked', content_id: ?string, title: ?string, note: string}>
     */
    public function plan(Site $site, array $slugs, bool $undo = false): array
    {
        $normalized = array_map([$this, 'normalizeSlug'], $slugs);
        $posts = $this->livePosts($site, array_values(array_unique(array_filter($normalized))));

        $seen = [];
        $rows = [];
        foreach ($normalized as $slug) {
            if ($slug === '') {
                continue;
            }
            if (isset($seen[$slug])) {
                $rows[] = ['slug' => $slug, 'status' => self::BLOCKED, 'content_id' => null, 'title' => null, 'note' => 'named twice in the list'];

                continue;
            }
            $seen[$slug] = true;

            $post = $posts->get($slug);
            if ($post === null) {
                $rows[] = ['slug' => $slug, 'status' => self::BLOCKED, 'content_id' => null, 'title' => null, 'note' => 'not a live published post of this site'];

                continue;
            }
            $base = ['slug' => $slug, 'content_id' => (string) $post->id, 'title' => (string) $post->title];
            if ($post->locked || $post->locally_edited) {
                $rows[] = $base + ['status' => self::BLOCKED, 'note' => ($post->locked ? 'locked' : 'locally edited').' in WordPress — the push would be refused, so the flag could not reach the page'];

                continue;
            }
            if ($post->wp_post_id === null) {
                $rows[] = $base + ['status' => self::BLOCKED, 'note' => 'no WordPress post id recorded — never pushed'];

                continue;
            }
            if ($undo ? ! $post->noindex : $post->noindex) {
                $rows[] = $base + ['status' => self::ALREADY, 'note' => $undo ? 'already indexable' : 'already hidden since '.($post->noindexed_at?->toDateString() ?? '—').($post->noindex_reason !== null ? ' ('.$post->noindex_reason.')' : '')];

                continue;
            }
            $rows[] = $base + ['status' => self::OK, 'note' => $undo ? 'will be indexable again and re-pushed' : 'will be hidden (noindex, follow; out of the sitemap) and re-pushed'];
        }

        return $rows;
    }

    /** @param  list<array{slug: string, status: string, content_id: ?string, title: ?string, note: string}>  $plan */
    public static function isClean(array $plan): bool
    {
        return $plan !== [] && array_filter($plan, fn (array $r): bool => $r['status'] === self::BLOCKED) === [];
    }

    /**
     * Hide every OK post in the plan: stamp the columns, then queue the re-pushes in waves.
     *
     * @param  list<string>  $slugs
     * @return array{flagged: int, already: int, waves: int, minutes: float}
     */
    public function apply(Site $site, array $slugs, string $reason, int $chunk = 10, int $intervalSeconds = 15): array
    {
        $plan = $this->plan($site, $slugs);
        if (! self::isClean($plan)) {
            throw new \InvalidArgumentException('The plan has BLOCKED lines — nothing applied.');
        }
        $ids = $this->ids($plan);
        $reason = trim($reason);

        Content::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->whereKey($ids)
            ->update(['noindex' => true, 'noindexed_at' => Carbon::now(), 'noindex_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null]);

        $waves = $this->repush($ids, $chunk, $intervalSeconds);
        if ($ids !== []) {
            $this->activity->record((string) $site->id, ActivityRecorder::REPUSH,
                sprintf('Hid %s blog %s from search engines (noindex; still live)', number_format(count($ids)), count($ids) === 1 ? 'post' : 'posts'),
                ['posts' => count($ids), 'reason' => $reason], clientVisible: false);
        }

        return ['flagged' => count($ids), 'already' => $this->count($plan, self::ALREADY), 'waves' => $waves, 'minutes' => self::minutes($waves, $intervalSeconds)];
    }

    /**
     * Make every OK post in the plan indexable again and re-push it. An empty slug list undoes the whole
     * hidden list for the site.
     *
     * @param  list<string>  $slugs
     * @return array{restored: int, already: int, waves: int, minutes: float}
     */
    public function undo(Site $site, array $slugs, int $chunk = 10, int $intervalSeconds = 15): array
    {
        if ($slugs === []) {
            $slugs = $this->hidden($site)->map(fn (Content $c): string => (string) $c->slug)->all();
        }
        $plan = $this->plan($site, $slugs, undo: true);
        if (! self::isClean($plan)) {
            throw new \InvalidArgumentException('The plan has BLOCKED lines — nothing applied.');
        }
        $ids = $this->ids($plan);

        Content::withoutGlobalScope(SiteScope::class)->where('site_id', $site->id)->whereKey($ids)
            ->update(['noindex' => false, 'noindexed_at' => null, 'noindex_reason' => null]);

        $waves = $this->repush($ids, $chunk, $intervalSeconds);
        if ($ids !== []) {
            $this->activity->record((string) $site->id, ActivityRecorder::REPUSH,
                sprintf('Made %s blog %s indexable again', number_format(count($ids)), count($ids) === 1 ? 'post' : 'posts'),
                ['posts' => count($ids)], clientVisible: false);
        }

        return ['restored' => count($ids), 'already' => $this->count($plan, self::ALREADY), 'waves' => $waves, 'minutes' => self::minutes($waves, $intervalSeconds)];
    }

    /**
     * The site's hidden list, oldest first.
     *
     * @return Collection<int, Content>
     */
    public function hidden(Site $site): Collection
    {
        return Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $site->id)
            ->where('noindex', true)
            ->orderBy('noindexed_at')
            ->get(['id', 'site_id', 'slug', 'title', 'status', 'noindex', 'noindexed_at', 'noindex_reason']);
    }

    /**
     * @param  list<string>  $slugs
     * @return Collection<string, Content> keyed by normalized slug
     */
    private function livePosts(Site $site, array $slugs): Collection
    {
        if ($slugs === []) {
            return collect();
        }

        return Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $site->id)
            ->where('kind', ContentKind::Post->value)
            ->where('status', ContentStatus::Published->value)
            ->whereIn('slug', $slugs)
            ->get(['id', 'site_id', 'title', 'slug', 'wp_post_id', 'locked', 'locally_edited', 'noindex', 'noindexed_at', 'noindex_reason'])
            ->keyBy(fn (Content $c): string => $this->normalizeSlug((string) $c->slug));
    }

    /**
     * @param  list<array{slug: string, status: string, content_id: ?string, title: ?string, note: string}>  $plan
     * @return list<string>
     */
    private function ids(array $plan): array
    {
        $ids = [];
        foreach ($plan as $r) {
            if ($r['status'] === self::OK && $r['content_id'] !== null) {
                $ids[] = $r['content_id'];
            }
        }

        return $ids;
    }

    /** @param  list<array{slug: string, status: string, content_id: ?string, title: ?string, note: string}>  $plan */
    private function count(array $plan, string $status): int
    {
        return count(array_filter($plan, fn (array $r): bool => $r['status'] === $status));
    }

    /**
     * @param  list<string>  $ids
     * @return int waves queued
     */
    private function repush(array $ids, int $chunk, int $intervalSeconds): int
    {
        $chunk = max(1, $chunk);
        $intervalSeconds = max(0, $intervalSeconds);
        foreach (array_values($ids) as $index => $id) {
            PublishContent::dispatch($id)->delay(Carbon::now()->addSeconds(intdiv($index, $chunk) * $intervalSeconds));
        }

        return (int) ceil(count($ids) / $chunk);
    }

    private static function minutes(int $waves, int $intervalSeconds): float
    {
        return round(max(0, $waves - 1) * $intervalSeconds / 60, 1);
    }

    /** A bare slug, a path, or a full URL → the slug WordPress serves (lower-cased, no slashes). */
    private function normalizeSlug(string $slug): string
    {
        $path = (string) preg_replace('#^\s*https?://[^/\s]+#i', '', $slug);

        return mb_strtolower(trim($path, " \t\r\n/"));
    }
}
