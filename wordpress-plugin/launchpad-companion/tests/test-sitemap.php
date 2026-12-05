<?php
/**
 * @package Launchpad\Companion
 */

use Launchpad\Companion\Content\JobCpt;
use Launchpad\Companion\Meta;
use Launchpad\Companion\Sitemap;

class Test_Sitemap extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        JobCpt::register();
    }

    /** Invoke one of the Sitemap's private render methods and return its XML. */
    private function render(string $method): string
    {
        $r = new ReflectionMethod(Sitemap::class, $method);
        $r->setAccessible(true);

        return (string) $r->invoke(new Sitemap());
    }

    /**
     * Create a pig_job post, defaulting to a quality one (published, body, city, featured image). Pass
     * overrides to strip a signal: 'status', 'content', 'city' (null = none), 'thumb' (false = none).
     *
     * @param  array<string, mixed>  $over
     */
    private function make_job(array $over = []): int
    {
        static $seq = 0;
        $seq++;

        $id = (int) self::factory()->post->create([
            'post_type' => JobCpt::POST_TYPE,
            'post_status' => $over['status'] ?? 'publish',
            'post_title' => 'Completed Job ' . $seq,
            'post_content' => array_key_exists('content', $over) ? (string) $over['content'] : '<p>A real, specific write-up of the completed job.</p>',
        ]);

        update_post_meta($id, Meta::JOB_ID, 'JOB' . str_pad((string) $seq, 23, '0', STR_PAD_LEFT));

        $city = array_key_exists('city', $over) ? $over['city'] : 'Bedminster';
        if ($city !== null) {
            JobCpt::assign($id, JobCpt::TAX_CITY, [['name' => (string) $city]]);
        }

        if (($over['thumb'] ?? true)) {
            $att = (int) self::factory()->attachment->create_object('photo-' . $seq . '.jpg', $id, ['post_mime_type' => 'image/jpeg']);
            set_post_thumbnail($id, $att);
        }

        return $id;
    }

    public function test_content_sitemap_skips_a_post_hidden_from_search_and_keeps_the_rest(): void
    {
        $listed = (int) self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Listed']);
        update_post_meta($listed, Meta::CONTENT_ID, '01LISTED0000000000000000001');
        $legacy = (int) self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Legacy']);
        update_post_meta($legacy, Meta::CONTENT_ID, '01LEGACY0000000000000000001');   // pushed before the key existed: no NOINDEX row
        $indexable = (int) self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Indexable']);
        update_post_meta($indexable, Meta::CONTENT_ID, '01INDEXABLE00000000000000001');
        update_post_meta($indexable, Meta::NOINDEX, '0');
        $hidden = (int) self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Hidden']);
        update_post_meta($hidden, Meta::CONTENT_ID, '01HIDDEN0000000000000000001');
        update_post_meta($hidden, Meta::NOINDEX, '1');
        $unmanaged = (int) self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Unmanaged']);

        $xml = $this->render('render_content');
        $this->assertStringContainsString(get_permalink($listed), $xml);
        $this->assertStringContainsString(get_permalink($legacy), $xml);
        $this->assertStringContainsString(get_permalink($indexable), $xml);
        $this->assertStringNotContainsString(get_permalink($hidden), $xml, 'A noindex post must not be listed.');
        $this->assertStringNotContainsString(get_permalink($unmanaged), $xml);
        $this->assertSame('publish', get_post_status($hidden), 'Hidden is still live.');
    }

    public function test_jobs_sitemap_lists_a_quality_published_job(): void
    {
        $id = $this->make_job();

        $xml = $this->render('render_jobs');

        $this->assertStringContainsString('<urlset', $xml);
        $this->assertStringContainsString((string) get_permalink($id), $xml);
    }

    public function test_jobs_sitemap_excludes_thin_and_unpublished_jobs(): void
    {
        $draft = $this->make_job(['status' => 'draft']);
        $noPhoto = $this->make_job(['thumb' => false]);
        $noBody = $this->make_job(['content' => '']);
        $noCity = $this->make_job(['city' => null]);
        $good = $this->make_job();

        $xml = $this->render('render_jobs');

        $this->assertStringContainsString((string) get_permalink($good), $xml);
        foreach ([$draft, $noPhoto, $noBody, $noCity] as $excluded) {
            $this->assertStringNotContainsString((string) get_permalink($excluded), $xml);
        }
    }

    public function test_index_references_the_jobs_sitemap_only_when_a_quality_job_exists(): void
    {
        // No jobs → the index lists content only.
        $this->assertStringNotContainsString('sitemap-jobs.xml', $this->render('render_index'));
        $this->assertStringContainsString('sitemap-content.xml', $this->render('render_index'));

        // A quality job → the index now advertises the jobs child.
        $this->make_job();
        $this->assertStringContainsString('sitemap-jobs.xml', $this->render('render_index'));
    }

    public function test_sitemap_renders_before_core_canonical_redirect_and_refuses_it(): void
    {
        $sitemap = new Sitemap();
        $sitemap->register();

        // Registered ahead of redirect_canonical (priority 10) so the XML answers before any trailing-slash 301.
        $this->assertSame(0, has_action('template_redirect', [$sitemap, 'maybe_render']));

        // And a canonical redirect of a sitemap request is refused outright.
        set_query_var('lp_sitemap', 'index');
        $this->assertFalse($sitemap->skip_canonical('https://example.test/sitemap.xml/', 'https://example.test/sitemap.xml'));

        // Any other request keeps core's decision.
        set_query_var('lp_sitemap', '');
        $this->assertSame('https://example.test/page/', $sitemap->skip_canonical('https://example.test/page/', 'https://example.test/page'));
    }

    public function test_index_ignores_a_thin_only_job_set(): void
    {
        $this->make_job(['thumb' => false]); // only a thin job exists → still no jobs sitemap advertised

        $this->assertStringNotContainsString('sitemap-jobs.xml', $this->render('render_index'));
    }
}
