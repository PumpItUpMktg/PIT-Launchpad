<?php

namespace App\Social\Rules;

use App\Enums\ContentKind;
use App\Enums\ContentStatus;
use App\Enums\DraftTrigger;
use App\Enums\SocialTrigger;
use App\Models\Content;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use App\Operator\Coverage\DuplicatePostMetrics;
use App\Social\SuggestionBoard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Upward movement in Search Console → a re-share suggestion. Any one fires: trailing-7-day impressions at
 * least `impressions_ratio`× the prior 7 days with `impressions_min` or more; average position improved
 * by `position_gain` or more and now inside `position_within`; or first clicks — `clicks_min` in the
 * window after none before. The suggestion carries the numbers, so the card reads "impressions 14 → 41,
 * position 18 → 9". Search Console lags about two days; the windows end at the latest synced day.
 *
 * What does NOT read as momentum (a core update's reshuffle + a bulk publish fired 23 cards in two days):
 *   - a position or first-clicks swing on fewer than `floor_impressions` trailing impressions — one impression
 *     at position 1 is not a climb (the impressions signal has its own `impressions_min`);
 *   - a post published inside `min_age_days` — a new URL always "moves up" from nothing;
 *   - a post with a LIVE twin (any member of a {@see DuplicatePostMetrics} group) — HELD on the report, never
 *     suggested, so neither member of a family is amplified until the pair is merged;
 *   - anything past `max_per_day` suggestions per site per run — the strongest trailing-impression movers go
 *     first, the rest are held as "over the daily cap".
 * A news-lane post (`draft_trigger` news) is marked in the reason ("· news post, Oct 3") so a dated story is
 * not approved as evergreen by accident.
 */
final class MomentumRule
{
    public function __construct(private readonly SuggestionBoard $board, private readonly DuplicatePostMetrics $duplicates) {}

    /**
     * @return list<array{content_id: string, title: string, reason: string, snapshot: array<string, mixed>, suggested: bool, held: ?string}>
     *                                                                                                                                        `held` names why a mover was NOT suggested (a live twin, over the cap); null when it was, or could be.
     */
    public function run(Site $site, bool $execute = true): array
    {
        $domain = rtrim((string) $site->domain_url, '/');
        if ($domain === '') {
            return [];
        }
        $cfg = (array) config('launchpad.social.momentum', []);
        $latest = DB::table('gsc_url_daily')->where('site_id', $site->id)->max('date');
        if ($latest === null) {
            return [];
        }
        $end = Carbon::parse((string) $latest);
        $recentFrom = $end->copy()->subDays(6);
        $priorFrom = $end->copy()->subDays(13);
        $priorTo = $end->copy()->subDays(7);
        $minAge = max(0, (int) ($cfg['min_age_days'] ?? 28));
        $cap = max(0, (int) ($cfg['max_per_day'] ?? 3));
        $twins = $this->twins($site);

        $posts = Content::withoutGlobalScope(SiteScope::class)
            ->where('site_id', $site->id)->where('kind', ContentKind::Post->value)->where('status', ContentStatus::Published->value)
            ->whereNotNull('slug')->with('site')->get();
        /** @var list<array{post: Content, content_id: string, title: string, reason: string, snapshot: array<string, mixed>, suggested: bool, held: ?string}> $hits */
        $hits = [];
        foreach ($posts as $post) {
            // A post younger than the comparison has nothing to move up FROM — its first weeks always read as a climb.
            if ($post->published_at !== null && $post->published_at->gt(Carbon::now()->subDays($minAge))) {
                continue;
            }
            $path = '/'.trim((string) $post->slug, '/').'/';
            $recent = $this->window($site, $domain, $path, $recentFrom, $end);
            $prior = $this->window($site, $domain, $path, $priorFrom, $priorTo);
            $fired = $this->fired($recent, $prior, $cfg);
            if ($fired === null) {
                continue;
            }
            $news = $post->draft_trigger === DraftTrigger::News;
            $snapshot = [
                'impressions' => [$prior['impressions'], $recent['impressions']],
                'clicks' => [$prior['clicks'], $recent['clicks']],
                'position' => [$prior['position'], $recent['position']],
                'window' => [$recentFrom->toDateString(), $end->toDateString()],
                'rule' => $fired,
                'lane' => $news ? 'news' : 'evergreen',
            ];
            $reason = $this->reason($fired, $recent, $prior)
                .($news ? ' · news post, '.($post->published_at?->format('M j') ?? 'undated') : '');
            $twin = $twins[(string) $post->id] ?? null;
            $hits[] = [
                'post' => $post, 'content_id' => (string) $post->id, 'title' => (string) $post->title, 'reason' => $reason,
                'snapshot' => $snapshot, 'suggested' => false, 'held' => $twin !== null ? 'live twin: /'.$twin : null,
            ];
        }

        // The strongest trailing-impression movers first; the cap counts suggestions actually written.
        usort($hits, fn (array $a, array $b): int => [$b['snapshot']['impressions'][1], $a['title']] <=> [$a['snapshot']['impressions'][1], $b['title']]);
        $taken = 0;
        foreach ($hits as $i => $hit) {
            if ($hit['held'] !== null) {
                continue;
            }
            if ($cap > 0 && $taken >= $cap) {
                $hits[$i]['held'] = sprintf('over the daily cap (%d)', $cap);

                continue;
            }
            if (! $execute) {
                $taken++;

                continue;
            }
            $ok = $this->board->suggest($hit['post'], SocialTrigger::Momentum, $hit['reason'], $hit['snapshot']) !== null;
            $hits[$i]['suggested'] = $ok;
            if ($ok) {
                $taken++;
            }
        }

        return array_map(fn (array $h): array => [
            'content_id' => $h['content_id'], 'title' => $h['title'], 'reason' => $h['reason'],
            'snapshot' => $h['snapshot'], 'suggested' => $h['suggested'], 'held' => $h['held'],
        ], $hits);
    }

    /**
     * Every post that sits in a live duplicate group ({@see DuplicatePostMetrics::report()} — -N slug families
     * and title / shared-query near-groups) → the slug of one of its twins. Neither member is amplified.
     *
     * @return array<string, string>
     */
    private function twins(Site $site): array
    {
        $out = [];
        foreach ($this->duplicates->report($site) as $group) {
            foreach ($group['members'] as $m) {
                foreach ($group['members'] as $other) {
                    if ($other['content_id'] !== $m['content_id']) {
                        $out[$m['content_id']] = $other['slug'];

                        break;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{impressions: int, clicks: int, position: float|null} */
    private function window(Site $site, string $domain, string $path, Carbon $from, Carbon $to): array
    {
        $row = DB::table('gsc_url_daily')
            ->where('site_id', $site->id)
            ->whereRaw('date(date) BETWEEN ? AND ?', [$from->toDateString(), $to->toDateString()])   // the column is a date on the sync's rows and a datetime on model-saved ones
            ->where(fn ($q) => $q->where('url', $domain.$path)->orWhere('url', rtrim($domain.$path, '/')))
            ->selectRaw('COALESCE(SUM(impressions),0) AS imp, COALESCE(SUM(clicks),0) AS clk, SUM(position * impressions) AS pw, SUM(impressions) AS pwd')
            ->first();
        $imp = (int) ($row->imp ?? 0);
        $pwd = (float) ($row->pwd ?? 0);

        return [
            'impressions' => $imp,
            'clicks' => (int) ($row->clk ?? 0),
            'position' => $pwd > 0 ? round((float) $row->pw / $pwd, 1) : null,
        ];
    }

    /**
     * @param  array{impressions: int, clicks: int, position: float|null}  $recent
     * @param  array{impressions: int, clicks: int, position: float|null}  $prior
     * @param  array<string, mixed>  $cfg
     */
    private function fired(array $recent, array $prior, array $cfg): ?string
    {
        $ratio = (float) ($cfg['impressions_ratio'] ?? 2.0);
        $min = (int) ($cfg['impressions_min'] ?? 30);
        if ($recent['impressions'] >= $min && $recent['impressions'] >= $ratio * max(1, $prior['impressions'])) {
            return 'impressions';
        }
        // A position or first-clicks swing on a handful of impressions is noise, not movement.
        if ($recent['impressions'] < (int) ($cfg['floor_impressions'] ?? 20)) {
            return null;
        }
        $gain = (float) ($cfg['position_gain'] ?? 3.0);
        $within = (float) ($cfg['position_within'] ?? 20.0);
        if ($recent['position'] !== null && $prior['position'] !== null && $recent['position'] <= $within && $gain <= $prior['position'] - $recent['position']) {
            return 'position';
        }
        if ($prior['clicks'] === 0 && $recent['clicks'] >= (int) ($cfg['clicks_min'] ?? 3)) {
            return 'first_clicks';
        }

        return null;
    }

    /**
     * @param  array{impressions: int, clicks: int, position: float|null}  $recent
     * @param  array{impressions: int, clicks: int, position: float|null}  $prior
     */
    private function reason(string $rule, array $recent, array $prior): string
    {
        return match ($rule) {
            'impressions' => sprintf('Impressions %d → %d this week', $prior['impressions'], $recent['impressions']),
            'position' => sprintf('Position %s → %s', $prior['position'] ?? '—', $recent['position'] ?? '—'),
            default => sprintf('First clicks: %d this week', $recent['clicks']),
        };
    }
}
