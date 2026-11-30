<?php

namespace App\Console\Commands;

use App\Models\Scopes\VisibleSiteScope;
use App\Models\Site;
use App\Operator\Coverage\DuplicatePostResolver;
use Illuminate\Console\Command;

/**
 * Resolve LIVE duplicate blog posts: 301 the redundant post → the keeper, verify serving, then remove it —
 * the post-lane twin of launchpad:resolve-live-duplicates. See {@see DuplicatePostResolver}.
 *
 * KEEPER = the earner (most impressions); on an all-zero group the clean (non-numbered) slug. A group the
 * rule can't settle — a tie at the top impression count (`ambiguous-earner`), or all-zero with no single
 * clean slug (`no-clean-keeper`) — is REPORTED, never resolved. Settle one with --keep=<content_id>: a
 * PER-GROUP override that pins that group's keeper (repeatable; one id per group). The report prints each
 * member's content id so you know what to pass.
 *
 * REPORT-ONLY by default (writes nothing). --execute applies, per loser in order: write the redirect → push
 * to WordPress → VERIFY the from_url answers a 3xx → only then remove the post. A loser whose redirect can't
 * be confirmed serving is left live and reported (never a removal before a confirmed 301). All tenants, or
 * --site; --days sets the GSC window (default 28).
 *
 * --pair=<from-slug>:<to-slug> (repeatable; `>` works too, a full URL is tolerated) resolves ONLY the named
 * pairs — the first slug 301s to the second, whatever the impressions say — and skips detection entirely
 * (nothing else is touched, --include-near / --keep do not apply). Pairs name one tenant's posts, so --site
 * is required. A pair the data can't honour (a slug that is not a live post, from = to, a keeper that is
 * itself redirected by another pair) is reported and skipped. See {@see DuplicatePostResolver::planPairs()}.
 */
class ResolveDuplicatePostsCommand extends Command
{
    protected $signature = 'launchpad:resolve-duplicate-posts
        {--site= : Limit to one site id or brand name}
        {--days=28 : GSC window in days}
        {--keep=* : Pin a keeper by content id (per group; repeatable) — settles an ambiguous group}
        {--include-near : Also resolve near-duplicates (different slugs grouped by title / shared queries); without it they are reported only}
        {--pair=* : Resolve ONLY these pairs, from-slug:to-slug (or from>to; repeatable) — detection is skipped; requires --site}
        {--execute : Apply (default: report-only — writes nothing)}';

    protected $description = 'Resolve live duplicate blog posts: 301 the redundant one → the earner, verify serving, then remove it (report-only by default; --execute to apply).';

    public function handle(DuplicatePostResolver $resolver): int
    {
        $opt = trim((string) $this->option('site'));
        if ($opt !== '') {
            $site = Site::withoutGlobalScope(VisibleSiteScope::class)->where('id', $opt)->orWhere('brand_name', $opt)->first();
            if ($site === null) {
                $this->error("No site matches [{$opt}].");

                return self::FAILURE;
            }
            $sites = collect([$site]);
        } else {
            $sites = Site::query()->get();
        }

        $days = max(1, (int) $this->option('days'));
        /** @var list<string> $keep */
        $keep = array_values(array_filter(array_map('strval', (array) $this->option('keep'))));
        $execute = (bool) $this->option('execute');
        $includeNear = (bool) $this->option('include-near');

        /** @var list<array{0: string, 1: string}> $pairs */
        $pairs = [];
        foreach ((array) $this->option('pair') as $raw) {
            $parsed = self::parsePair((string) $raw);
            if ($parsed === null) {
                $this->error("--pair={$raw} is not <from-slug>:<to-slug> (or from>to).");

                return self::FAILURE;
            }
            $pairs[] = $parsed;
        }
        if ($pairs !== [] && $opt === '') {
            $this->error('--pair names one tenant\'s posts — pass --site as well.');

            return self::FAILURE;
        }

        $this->info($execute
            ? 'EXECUTE · resolving live duplicate blog posts (write redirect → push → verify → remove).'
            : 'Read-only · live duplicate blog-post resolution PLAN. Nothing is changed (pass --execute to apply).');
        if ($pairs !== []) {
            $this->line('Resolving ONLY the '.count($pairs).' named pair(s) — detection skipped; the first slug 301s to the second.');
        }

        $seenKeep = [];   // which --keep ids actually matched a member (to warn on typos)
        $purge = [];      // full URLs actually removed — the operator must purge these at the CDN
        $grandRedirects = 0;
        $grandBlocked = 0;
        foreach ($sites as $site) {
            $plan = $pairs !== [] ? $resolver->planPairs($site, $pairs, $days) : $resolver->plan($site, $days, $keep, $includeNear);
            if ($plan === []) {
                continue;
            }

            $this->newLine();
            $this->line("<info>{$site->brand_name}</info> ({$site->id})");
            foreach ($plan as $g) {
                foreach ($g['members'] as $m) {
                    if (in_array($m['content_id'], $keep, true)) {
                        $seenKeep[$m['content_id']] = true;
                    }
                }

                if (! $g['resolvable']) {
                    $grandBlocked++;
                    $near = $g['kind'] !== 'slug' ? ' <fg=magenta>'.implode(' · ', $g['signals']).'</>' : '';
                    $hint = $pairs !== [] ? 'fix the pair and re-run' : 'decide by hand, then pass --keep=<id>';
                    $this->line("  · <fg=yellow>BLOCKED</> ({$g['reason']}) <comment>{$g['title']}</comment>{$near} — {$hint}:");
                    foreach ($g['members'] as $m) {
                        $pos = $m['position'] !== null ? (string) $m['position'] : '—';
                        $this->line("      {$m['content_id']}  {$m['slug']}  · impr {$m['impressions']} · pos {$pos}");
                    }

                    continue;
                }

                $keeper = $g['keeper'];
                $tag = match ($g['reason']) {
                    'operator-override' => '<fg=cyan>[--keep]</>',
                    'operator-pair' => '<fg=cyan>[--pair]</>',
                    default => "[{$g['reason']}]",
                };
                $near = $g['kind'] !== 'slug' ? ' <fg=magenta>near-duplicate · '.implode(' · ', $g['signals']).'</>' : '';
                $this->line("  · <comment>{$g['title']}</comment> — keep {$tag} <info>{$keeper['path']}</info> (impr {$keeper['impressions']}):{$near}");
                foreach ($g['losers'] as $loser) {
                    $grandRedirects++;
                    $this->line("      301 {$loser['from']} → {$loser['to']} (impr {$loser['impressions']}), then remove the post.");
                }
            }

            if ($execute) {
                $base = rtrim((string) $site->domain_url, '/');
                $applied = $pairs !== [] ? $resolver->applyPairs($site, $pairs, $days) : $resolver->apply($site, $days, $keep, $includeNear);
                foreach ($applied as $r) {
                    $icon = $r['removed'] ? '<fg=green>✓</>' : '<fg=red>✗</>';
                    $this->line("      {$icon} {$r['from']} → {$r['to']} — {$r['note']}");
                    if ($r['removed'] && $base !== '') {
                        $purge[] = $base.'/'.trim($r['from'], '/').'/';
                    }
                }
            }
        }

        // Surface any --keep id that matched no post (a typo would otherwise silently no-op).
        foreach ($keep as $id) {
            if (! isset($seenKeep[$id])) {
                $this->warn("--keep={$id} matched no duplicate-post member (ignored).");
            }
        }

        $this->newLine();
        if ($grandRedirects === 0 && $grandBlocked === 0) {
            $this->info('No live duplicate blog posts found.');

            return self::SUCCESS;
        }
        if ($grandBlocked > 0) {
            $this->warn($pairs !== []
                ? "{$grandBlocked} pair(s) could not be honoured (see the reason on each) — nothing was done for them."
                : "{$grandBlocked} group(s) left for a human (near-duplicate without --include-near, ambiguous earner, or no clean keeper) — pin one with --keep=<content id>.");
        }

        if (! $execute) {
            $this->info("{$grandRedirects} redirect(s) would be written + the redundant post(s) removed. Re-run with --execute to apply (nothing was changed).");

            return self::SUCCESS;
        }

        // CDN purge reminder: verification confirms the 301 at ORIGIN; a CDN edge may keep serving the old
        // page (200) from cache until purged, so removal ≠ "visitors see the redirect" yet. Name the URLs.
        if ($purge !== []) {
            $this->newLine();
            $this->warn('Verified at ORIGIN. If a CDN (e.g. Cloudflare) fronts the site, PURGE these '.count($purge).' URL(s) — the edge may serve the old page until then:');
            foreach ($purge as $url) {
                $this->line("    • {$url}");
            }
        }

        // Write-verification: re-read and confirm no resolvable group remains unresolved.
        $remaining = 0;
        foreach ($sites as $site) {
            $fresh = $site->fresh() ?? $site;
            $replan = $pairs !== [] ? $resolver->planPairs($fresh, $pairs, $days) : $resolver->plan($fresh, $days, $keep);
            $remaining += count(array_filter($replan, fn (array $r): bool => $r['resolvable']));
        }
        $this->info("Applied. Remaining resolvable duplicate-post group(s) after re-read: {$remaining}.");

        return self::SUCCESS;
    }

    /**
     * `from-slug:to-slug` or `from>to`; a full URL (scheme + host) and leading / trailing slashes are tolerated.
     *
     * @return ?array{0: string, 1: string}
     */
    public static function parsePair(string $raw): ?array
    {
        $clean = (string) preg_replace('#https?://[^/\s]+#i', '', trim($raw));
        $parts = preg_split('/\s*[>:]\s*/', $clean, 2);
        if ($parts === false || count($parts) !== 2) {
            return null;
        }
        $from = trim($parts[0], " \t/");
        $to = trim($parts[1], " \t/");

        return ($from === '' || $to === '') ? null : [$from, $to];
    }
}
