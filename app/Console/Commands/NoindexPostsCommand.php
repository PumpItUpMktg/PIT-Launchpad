<?php

namespace App\Console\Commands;

use App\Models\Content;
use App\Models\Scopes\VisibleSiteScope;
use App\Models\Site;
use App\Operator\Coverage\PostNoindexer;
use Illuminate\Console\Command;

/**
 * Hide live blog posts from search engines (robots noindex + out of the sitemap) without deleting,
 * unpublishing or redirecting them — and undo it. See {@see PostNoindexer}.
 *
 * PLAN by default (writes nothing): one line per slug — ok / already / BLOCKED (not a live post of the site,
 * named twice, locked or locally edited, never pushed). Any BLOCKED line and nothing applies; fix the list.
 * --execute hides the ok posts and queues their re-push in throttled waves; --undo makes them indexable again
 * (no slugs = the whole hidden list); --list prints the site's hidden list. Slugs come from --slug=* and/or
 * --file= (one per line; blank lines and `#` comments skipped; a path or full URL is tolerated).
 */
class NoindexPostsCommand extends Command
{
    protected $signature = 'launchpad:noindex-posts
        {--site= : Site id or brand name (required)}
        {--slug=* : A post slug (repeatable; a path or full URL is tolerated)}
        {--file= : A file of slugs, one per line (# comments and blank lines skipped)}
        {--reason= : Why these posts are hidden (recorded on each post)}
        {--undo : Make the named posts indexable again (no slugs = the whole hidden list)}
        {--list : Print the site\'s hidden list}
        {--chunk= : Re-pushes per wave (default from launchpad.repush.chunk)}
        {--interval= : Seconds between waves (default from launchpad.repush.interval_seconds)}
        {--execute : Apply (default: plan only — writes nothing)}';

    protected $description = 'Hide live blog posts from search engines (noindex + out of the sitemap), or undo it. Plan by default; --execute to apply.';

    public function handle(PostNoindexer $noindexer): int
    {
        $opt = trim((string) $this->option('site'));
        $site = $opt === '' ? null : Site::withoutGlobalScope(VisibleSiteScope::class)->where('id', $opt)->orWhere('brand_name', $opt)->first();
        if ($site === null) {
            $this->error($opt === '' ? 'Pass --site= (id or brand name).' : "No site matches [{$opt}].");

            return self::FAILURE;
        }

        if ((bool) $this->option('list')) {
            return $this->list($noindexer, $site);
        }

        $slugs = $this->slugs();
        if ($slugs === null) {
            return self::FAILURE;
        }
        $undo = (bool) $this->option('undo');
        $execute = (bool) $this->option('execute');
        if ($slugs === [] && ! $undo) {
            $this->error('Pass the posts to hide: --slug=<slug> (repeatable) and/or --file=<path>.');

            return self::FAILURE;
        }
        if ($undo && $slugs === []) {
            $slugs = $noindexer->hidden($site)->map(fn (Content $c): string => (string) $c->slug)->all();
            if ($slugs === []) {
                $this->info("{$site->brand_name}: nothing is hidden.");

                return self::SUCCESS;
            }
        }

        $verb = $undo ? 'make indexable again' : 'hide from search engines';
        $this->info(($execute ? 'EXECUTE' : 'PLAN (read-only — nothing is written)')." · {$site->brand_name} ({$site->id}) · {$verb} · ".count($slugs).' slug(s)');
        $plan = $noindexer->plan($site, $slugs, $undo);
        $counts = [PostNoindexer::OK => 0, PostNoindexer::ALREADY => 0, PostNoindexer::BLOCKED => 0];
        foreach ($plan as $r) {
            $counts[$r['status']]++;
            $tag = match ($r['status']) {
                PostNoindexer::OK => '<info>ok     </info>',
                PostNoindexer::ALREADY => '<comment>already</comment>',
                default => '<fg=yellow>BLOCKED</>',
            };
            $title = $r['title'] !== null ? '  <comment>'.$r['title'].'</comment>' : '';
            $this->line("  {$tag} {$r['slug']}{$title} — {$r['note']}");
        }
        $this->newLine();
        $this->line(sprintf('%d ok · %d already · %d BLOCKED', $counts[PostNoindexer::OK], $counts[PostNoindexer::ALREADY], $counts[PostNoindexer::BLOCKED]));

        if (! PostNoindexer::isClean($plan)) {
            $this->error('The plan has BLOCKED lines — nothing would be applied. Fix the list and re-run.');

            return self::FAILURE;
        }
        if (! $execute) {
            $this->comment('Plan only. Re-run with --execute to apply.');

            return self::SUCCESS;
        }

        $chunk = $this->intOption('chunk', (int) config('launchpad.repush.chunk', 10));
        $interval = $this->intOption('interval', (int) config('launchpad.repush.interval_seconds', 15));
        $reason = trim((string) $this->option('reason'));
        $result = $undo ? $noindexer->undo($site, $slugs, $chunk, $interval) : $noindexer->apply($site, $slugs, $reason, $chunk, $interval);
        $n = $undo ? $result['restored'] : $result['flagged'];
        $this->info(sprintf('%s %d post(s); %d re-push(es) queued in %d wave(s) of %d (~%s min to fully queue; the worker drains them).',
            $undo ? 'Restored' : 'Hid', $n, $n, $result['waves'], $chunk, $result['minutes']));
        if (! $undo) {
            $this->comment('Verify from outside once the pushes land: each URL still answers 200, its <meta name="robots"> reads noindex, follow, and it is gone from /sitemap-content.xml (plugin ≥ 0.9.60).');
        }

        return self::SUCCESS;
    }

    private function list(PostNoindexer $noindexer, Site $site): int
    {
        $hidden = $noindexer->hidden($site);
        $this->info("{$site->brand_name} ({$site->id}) · ".$hidden->count().' hidden post(s)');
        foreach ($hidden as $c) {
            $this->line(sprintf('  %s  %s  — since %s%s', $c->id, $c->slug, $c->noindexed_at?->toDateString() ?? '—', $c->noindex_reason !== null ? ' · '.$c->noindex_reason : ''));
        }
        if ($hidden->isNotEmpty()) {
            $this->comment('Undo one: --undo --slug=<slug> --execute · undo all: --undo --execute');
        }

        return self::SUCCESS;
    }

    /** @return list<string>|null */
    private function slugs(): ?array
    {
        $slugs = array_values(array_filter(array_map('strval', (array) $this->option('slug')), fn (string $s): bool => trim($s) !== ''));
        $file = trim((string) $this->option('file'));
        if ($file !== '') {
            if (! is_readable($file)) {
                $this->error("Cannot read --file={$file}.");

                return null;
            }
            foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $slugs[] = $line;
            }
        }

        return $slugs;
    }

    private function intOption(string $name, int $default): int
    {
        $raw = $this->option($name);

        return is_numeric($raw) ? max(1, (int) $raw) : $default;
    }
}
