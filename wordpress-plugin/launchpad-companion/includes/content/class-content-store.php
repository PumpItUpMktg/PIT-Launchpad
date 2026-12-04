<?php
/**
 * Upserts a page or post from a contract /content payload (idempotent on the
 * control-plane content_id ULID): stores the consolidated slot blob + SEO under
 * single meta keys (no ACF), sideloads images, assigns the silo category (pages
 * AND posts), routes the kit template, and honors the locked / locally-edited
 * protocol — returning {skipped:true} rather than clobbering an operator's edits.
 *
 * @package Launchpad\Companion
 */

namespace Launchpad\Companion\Content;

use Launchpad\Companion\Meta;
use Launchpad\Companion\Render\TemplateRouter;

if (! defined('ABSPATH')) {
    exit;
}

final class ContentStore
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{content_id: string, wp_post_id: int, status: string, skipped: bool, error?: string}
     */
    public function upsert(array $payload): array
    {
        $content_id = (string) ($payload['content_id'] ?? '');
        $kind = ($payload['kind'] ?? 'page') === 'post' ? 'post' : 'page';

        $existing_id = $this->find($content_id);

        // Locked protocol: never overwrite an operator-locked or locally-edited
        // page. Echo the post id and report the skip WITH its reason — a skipped push is the #1 cause of
        // "content never updates AND the -2/-3 slug never gets reclaimed" (both happen below this early
        // return), so the control plane needs to know WHY to tell the operator what to do (unlock / take
        // down + repush).
        if ($existing_id > 0 && $this->is_protected($existing_id, $payload)) {
            $locked = ! empty($payload['locked']) || get_post_meta($existing_id, Meta::LOCKED, true) === '1';

            return [
                'content_id' => $content_id,
                'wp_post_id' => $existing_id,
                'status' => (string) get_post_status($existing_id),
                'skipped' => true,
                'skip_reason' => $locked ? 'locked' : 'locally_edited',
            ];
        }

        $seo = is_array($payload['seo'] ?? null) ? $payload['seo'] : [];
        $status = ($payload['status'] ?? '') === 'published' ? 'publish' : 'draft';

        // The Gutenberg body: when the push carries core-block markup, it IS the WP
        // post_content (the block theme renders it — no page builder). Absent → '' and
        // the legacy Elementor-body path takes over below (backward compatible).
        $block_content = is_string($payload['post_content'] ?? null) ? trim((string) $payload['post_content']) : '';

        $postarr = [
            'post_type' => $kind,
            'post_status' => $status,
            'post_title' => (string) ($seo['title'] ?? $payload['title'] ?? 'Untitled'),
            'post_content' => $block_content,
        ];
        $desired_slug = '';
        if (! empty($payload['slug'])) {
            // The control plane sends the FULL path as the slug (e.g. `montclair-nj/springfield` for a
            // nested town page). WordPress builds the hierarchical URL from post_parent + each post's
            // own post_name, so post_name is only the LAST segment — the parent segments come from the
            // post_parent chain (set in apply_parent below). A flat slug has one segment (itself).
            $slug_parts = explode('/', trim((string) $payload['slug'], '/'));
            $desired_slug = sanitize_title((string) end($slug_parts));
            $postarr['post_name'] = $desired_slug;
        }
        if ($existing_id > 0) {
            $postarr['ID'] = $existing_id;
        }

        // Run the write under the edit guard so the resulting save_post is not
        // mistaken for a human edit. We pass $wp_error=true, so a failure comes
        // back as a WP_Error object — it must be inspected, never (int)-cast
        // (casting a WP_Error to int is a fatal in PHP 8 and would mask the real
        // reason behind the graceful-error branch below).
        $result = EditGuard::during_write(static function () use ($postarr, $existing_id) {
            return $existing_id > 0
                ? wp_update_post(wp_slash($postarr), true)
                : wp_insert_post(wp_slash($postarr), true);
        });

        if (is_wp_error($result)) {
            return [
                'content_id' => $content_id,
                'wp_post_id' => $existing_id,
                'status' => 'error',
                'skipped' => false,
                'error' => $result->get_error_code().': '.$result->get_error_message(),
            ];
        }

        $post_id = (int) $result;
        if ($post_id <= 0) {
            return ['content_id' => $content_id, 'wp_post_id' => $existing_id, 'status' => 'error', 'skipped' => false];
        }

        // Keep exactly ONE post per ULID: force-delete any stray duplicate carrying this content_id (from
        // an incomplete delete or a double-insert). Each stray squats the canonical slug (and its -2),
        // which is what pushes a fresh publish onto -3. Do this BEFORE reclaiming the slug below.
        $this->collapse_duplicates($content_id, $post_id);

        $images = is_array($payload['images'] ?? null)
            ? ImageImporter::import_all($payload['images'], $post_id)
            : [];

        $this->store_meta($post_id, $content_id, $kind, $payload, $seo, $images);
        $this->store_body($post_id, $payload, $block_content);
        $this->apply_featured_image($post_id, $payload, $images);
        TemplateRouter::assign($post_id, (string) ($payload['kit'] ?? ''), (string) ($payload['page_type'] ?? ''));
        $this->assign_category($post_id, (string) ($payload['silo_id'] ?? ''));
        AreaTaxonomy::assign($post_id, is_array($payload['towns'] ?? null) ? $payload['towns'] : []);

        EditGuard::record_push($post_id, $this->fingerprint($payload));

        // URL nesting: resolve post_parent for a town page under its location hub (and adopt any
        // children that were pushed before this hub existed). Order-independent by design.
        $this->apply_parent($post_id, $content_id, $payload);

        // Reclaim the canonical permalink. wp_insert_post()/wp_update_post() run wp_unique_post_slug(),
        // which silently appended -2/-3 if a stray held the slug — drifting the LIVE url away from the
        // permalink the control plane sent. The ULID owns this URL, so force it back to the exact slug
        // (in the final post_parent scope set just above).
        $this->enforce_canonical_slug($post_id, $desired_slug, $kind, (int) wp_get_post_parent_id($post_id));

        // The home page becomes WordPress' static front page — but only once it's actually published
        // (a preview-push is a draft and must never repoint the site's front page).
        if (($payload['page_type'] ?? '') === 'home' && get_post_status($post_id) === 'publish') {
            update_option('show_on_front', 'page');
            update_option('page_on_front', $post_id);
        }

        return [
            'content_id' => $content_id,
            'wp_post_id' => $post_id,
            'status' => $status,
            'skipped' => false,
            'slug' => (string) get_post_field('post_name', $post_id),
        ];
    }

    /**
     * Force-delete any OTHER post carrying this same control-plane ULID, keeping only $keep_id.
     * Duplicates arise when a prior delete removed one of several strays, or a re-insert raced the
     * meta index — and each keeps squatting the canonical slug (and its -2), which is exactly what
     * pushes a fresh publish onto -3. One post per ULID is the invariant that keeps the permalink
     * stable across take-down / re-push. Idempotent (no duplicates → no-op).
     */
    private function collapse_duplicates(string $content_id, int $keep_id): void
    {
        if ($content_id === '') {
            return;
        }

        $ids = get_posts([
            'post_type'        => ['page', 'post'],
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            'meta_key'         => Meta::CONTENT_ID,
            'meta_value'       => $content_id,
            'suppress_filters' => false,
        ]);

        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id !== $keep_id) {
                wp_delete_post($id, true); // force = true → skip trash, free the slug
            }
        }
    }

    /**
     * Force the post's slug to the control-plane canonical value, reclaiming it from any stray that
     * squats it. WordPress' wp_unique_post_slug() appends -2/-3 when another post in the same
     * (post_type, post_parent) scope already holds the desired post_name — the live-URL drift the
     * operator sees after a take-down / re-push. Because the ULID owns this URL, we take the slug
     * back: rename any control-plane-owned / draft / trashed squatter out of the way, then set the
     * exact slug. A human-authored page we don't manage is left alone (its suffix is correct).
     */
    private function enforce_canonical_slug(int $post_id, string $desired, string $post_type, int $parent_id): void
    {
        if ($desired === '' || get_post_field('post_name', $post_id) === $desired) {
            return; // no desired slug, or already canonical — nothing to reclaim
        }

        $squatters = get_posts([
            'post_type'        => $post_type,
            'post_status'      => 'any',
            'post_parent'      => $parent_id,
            'name'             => $desired,
            'numberposts'      => -1,
            'fields'           => 'ids',
            'suppress_filters' => false,
        ]);

        foreach ($squatters as $sid) {
            $sid = (int) $sid;
            if ($sid === $post_id) {
                continue;
            }
            $owned = (string) get_post_meta($sid, Meta::CONTENT_ID, true) !== '';
            if ($owned || in_array(get_post_status($sid), ['draft', 'auto-draft', 'trash'], true)) {
                EditGuard::during_write(static function () use ($sid, $desired): void {
                    wp_update_post(['ID' => $sid, 'post_name' => $desired . '-stale-' . $sid]);
                });
            }
        }

        EditGuard::during_write(static function () use ($post_id, $desired): void {
            wp_update_post(['ID' => $post_id, 'post_name' => $desired]);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function is_protected(int $post_id, array $payload): bool
    {
        return ! empty($payload['locked'])
            || get_post_meta($post_id, Meta::LOCKED, true) === '1'
            || EditGuard::is_locally_edited($post_id);
    }

    /**
     * Resolve WordPress post_parent for URL nesting (a town page under its location hub). The parent is
     * identified by the control-plane ULID in `parent_content_id`; we store it as PARENT_ID meta and,
     * when the parent post already exists here, set post_parent so the permalink nests
     * (/montclair-nj/springfield). Because a child can be pushed BEFORE its parent, we ALSO reconcile
     * the other direction on every upsert: any post whose PARENT_ID meta equals THIS content_id is
     * adopted (re-parented to this post). So the nested URL self-heals regardless of push order. A
     * cleared parent (empty payload value) detaches the page back to the site root.
     *
     * @param  array<string, mixed>  $payload
     */
    private function apply_parent(int $post_id, string $content_id, array $payload): void
    {
        $parent_ulid = isset($payload['parent_content_id']) ? trim((string) $payload['parent_content_id']) : '';

        if ($parent_ulid !== '') {
            update_post_meta($post_id, Meta::PARENT_ID, $parent_ulid);
            $parent_post = $this->find($parent_ulid);
            if ($parent_post > 0) {
                $this->set_parent($post_id, $parent_post);
            }
            // Parent not pushed yet → leave post_parent untouched; the parent's own upsert adopts us
            // via the PARENT_ID meta below.
        } else {
            delete_post_meta($post_id, Meta::PARENT_ID);
            $this->set_parent($post_id, 0); // explicit detach to root
        }

        // Adopt any children pushed before this page existed (their PARENT_ID points at us).
        if ($content_id !== '') {
            $children = get_posts([
                'post_type' => ['page', 'post'],
                'post_status' => 'any',
                'numberposts' => -1,
                'fields' => 'ids',
                'meta_key' => Meta::PARENT_ID,
                'meta_value' => $content_id,
                'suppress_filters' => false,
            ]);
            foreach ($children as $child_id) {
                $this->set_parent((int) $child_id, $post_id);
            }
        }
    }

    /**
     * Set post_parent only when it actually changes (avoids a needless save + save_post churn), under
     * the edit guard so the write is not mistaken for a human edit.
     */
    private function set_parent(int $post_id, int $parent_id): void
    {
        if ((int) wp_get_post_parent_id($post_id) === $parent_id) {
            return;
        }

        EditGuard::during_write(static function () use ($post_id, $parent_id): void {
            wp_update_post(['ID' => $post_id, 'post_parent' => $parent_id]);
        });
    }

    /**
     * Dispatch the page body. A Gutenberg push (core-block markup) already landed as the WP
     * post_content at insert/update time, so here we only STRIP any stale Elementor body — a page
     * re-pushed from the old Elementor path to the new block path must render its blocks, not a
     * leftover `_elementor_data` document. A push with no block content falls back to the legacy
     * Elementor-body write, unchanged.
     *
     * @param  array<string, mixed>  $payload
     */
    private function store_body(int $post_id, array $payload, string $block_content): void
    {
        if ($block_content !== '') {
            delete_post_meta($post_id, '_elementor_data');
            delete_post_meta($post_id, '_elementor_edit_mode');
            delete_post_meta($post_id, '_elementor_version');

            return;
        }

        $this->store_elementor_body($post_id, $payload);
    }

    /**
     * Write the per-page NATIVE Elementor document (the Tier-1 native-widget body)
     * when the push carries one, stored exactly as Elementor reads it back —
     * wp_slash(wp_json_encode(...)) + builder edit-mode + version. It lives ALONGSIDE
     * the slot payload (_lp_slots), which stays the source of truth for SEO/schema
     * (e.g. FAQPage) and re-gen. Reaching here means the page was not locked or
     * locally-edited (upsert guards that first), so a native edit is never clobbered.
     * Absent `elementor_data` → no-op (backward compatible with the dynamic-template
     * render path).
     *
     * @param  array<string, mixed>  $payload
     */
    private function store_elementor_body(int $post_id, array $payload): void
    {
        $data = $payload['elementor_data'] ?? null;
        if (! is_array($data) || $data === []) {
            return;
        }

        update_post_meta($post_id, '_elementor_data', wp_slash((string) wp_json_encode($data)));
        update_post_meta($post_id, '_elementor_edit_mode', 'builder');
        update_post_meta($post_id, '_elementor_version', defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : LPC_VERSION);

        // The page template (full-width chrome for a native body) is owned by
        // TemplateRouter::assign(), the single authority on _wp_page_template — it
        // runs right after this and reads the native body we just wrote.

        // Clear Elementor's generated CSS so the new body renders without a manual
        // regenerate. No-op when Elementor is absent.
        if (class_exists('\Elementor\Plugin')) {
            $elementor = \Elementor\Plugin::$instance;
            if (isset($elementor->files_manager) && method_exists($elementor->files_manager, 'clear_cache')) {
                $elementor->files_manager->clear_cache();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $seo
     * @param  array<string, array<string, mixed>>  $images
     */
    private function store_meta(int $post_id, string $content_id, string $kind, array $payload, array $seo, array $images): void
    {
        $slots = is_array($payload['slot_payload'] ?? null) ? $payload['slot_payload'] : [];

        update_post_meta($post_id, Meta::CONTENT_ID, $content_id);
        update_post_meta($post_id, Meta::SLOTS, $slots);
        $this->mirror_slots($post_id, $slots);
        update_post_meta($post_id, Meta::SEO, $seo);
        update_post_meta($post_id, Meta::NOINDEX, str_contains(strtolower((string) ($seo['robots'] ?? '')), 'noindex') ? '1' : '0');
        update_post_meta($post_id, Meta::IMAGES, $images);
        update_post_meta($post_id, Meta::KIND, $kind);
        update_post_meta($post_id, Meta::PAGE_TYPE, (string) ($payload['page_type'] ?? ''));
        update_post_meta($post_id, Meta::STATE, strtoupper(trim((string) ($payload['state'] ?? ''))));
        update_post_meta($post_id, Meta::KIT, (string) ($payload['kit'] ?? ''));
        update_post_meta($post_id, Meta::KIT_VERSION, (string) ($payload['kit_version'] ?? ''));
        update_post_meta($post_id, Meta::SILO_ID, (string) ($payload['silo_id'] ?? ''));
        update_post_meta($post_id, Meta::LOCKED, ! empty($payload['locked']) ? '1' : '0');

        // "Areas we serve" map geometry — stored for {@see \Launchpad\Companion\Render\AreaMap} to
        // draw server-side as inline SVG. Absent / null (no coverage, non-home) → cleared so a stale map
        // can't linger after coverage is removed.
        $area_map = $payload['service_area_map'] ?? null;
        if (is_array($area_map) && ! empty($area_map)) {
            update_post_meta($post_id, Meta::AREA_MAP, $area_map);
        } else {
            delete_post_meta($post_id, Meta::AREA_MAP);
        }

        // The page's lead-form embed (GHL iframe) — [lp_form] renders it server-side (kses strips
        // iframes from post_content). Cleared when the control plane stops sending one.
        $form_embed = trim((string) ($payload['form_embed'] ?? ''));
        if ($form_embed !== '') {
            update_post_meta($post_id, Meta::FORM_EMBED, $form_embed);
        } else {
            delete_post_meta($post_id, Meta::FORM_EMBED);
        }

        // §7b template mapping: stamp the kit marker (the Theme Builder display-
        // condition target) on kit PAGES, and record the operator-resolved
        // template id. Rendering is driven by the operator's condition against the
        // lp_kit term — explicit mapping over the kit's elementor_template_ref.
        $kit = (string) ($payload['kit'] ?? '');
        if ($kind === 'page' && $kit !== '') {
            KitTaxonomy::assign($post_id, $kit);
        }

        $template_id = $payload['template_id'] ?? null;
        if (is_int($template_id) || (is_string($template_id) && ctype_digit($template_id))) {
            update_post_meta($post_id, Meta::TEMPLATE_ID, (int) $template_id);
        } else {
            delete_post_meta($post_id, Meta::TEMPLATE_ID);
        }

        $this->store_kit_definition($payload);
    }

    /**
     * Store the kit's contract definition (key/label/content_type/cardinality/
     * required per slot) per "{kit}@{version}", so the Slots & Shortcodes reference
     * reflects the contract across every push, not just one page's slot data.
     *
     * @param  array<string, mixed>  $payload
     */
    private function store_kit_definition(array $payload): void
    {
        $kit = (string) ($payload['kit'] ?? '');
        $slots = $payload['kit_definition'] ?? null;

        if ($kit === '' || ! is_array($slots) || $slots === []) {
            return;
        }

        $version = (string) ($payload['kit_version'] ?? '');
        $key = $kit . '@' . $version;

        $all = get_option(Meta::OPTION_KIT_DEFINITIONS, []);
        if (! is_array($all)) {
            $all = [];
        }

        $all[$key] = ['kit' => $kit, 'version' => $version, 'slots' => $slots];
        update_option(Meta::OPTION_KIT_DEFINITIONS, $all);
    }

    /**
     * Mirror each SCALAR slot to an individual readable meta key (`lp_slot_{key}`)
     * so a Theme Builder template can bind it via Elementor's native Post Custom
     * Field tag and it shows in the Custom Fields box. Re-push is authoritative:
     * mirrored keys absent from the new payload are removed, so a dropped slot
     * doesn't leave stale bound content. Repeaters/objects are not mirrored — they
     * bind through the lp/* dynamic tags off the consolidated blob.
     *
     * @param  array<string, mixed>  $slots
     */
    private function mirror_slots(int $post_id, array $slots): void
    {
        foreach (array_keys(get_post_meta($post_id)) as $key) {
            if (is_string($key) && str_starts_with($key, Meta::SLOT_PREFIX)) {
                delete_post_meta($post_id, $key);
            }
        }

        foreach ($slots as $slot_key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $suffix = sanitize_key((string) $slot_key);
            if ($suffix === '') {
                continue;
            }

            update_post_meta($post_id, Meta::SLOT_PREFIX.$suffix, (string) $value);
        }
    }

    /**
     * Set the post's featured image (post thumbnail) from the engine-designated
     * `featured_image` (the og/hero image URL). It is normally already sideloaded
     * in the images map — match it by source/local URL and reuse that attachment;
     * otherwise sideload it directly. This is what makes a featured image land on
     * posts (which have no kit hero slot) and gives the theme/og a real image.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<string, mixed>>  $images
     */
    private function apply_featured_image(int $post_id, array $payload, array $images): void
    {
        $featured = isset($payload['featured_image']) ? (string) $payload['featured_image'] : '';
        if ($featured === '') {
            return;
        }

        $attachment_id = 0;
        foreach ($images as $image) {
            if (! is_array($image)) {
                continue;
            }
            $source = (string) ($image['source_url'] ?? '');
            $local = (string) ($image['url'] ?? '');
            if (($source !== '' && $source === $featured) || ($local !== '' && $local === $featured)) {
                $attachment_id = (int) ($image['attachment_id'] ?? 0);
                break;
            }
        }

        if ($attachment_id === 0) {
            $imported = ImageImporter::import(['url' => $featured], $post_id);
            $attachment_id = (int) ($imported['attachment_id'] ?? 0);
        }

        if ($attachment_id > 0) {
            set_post_thumbnail($post_id, $attachment_id);
        }
    }

    /**
     * Link the silo category — for BOTH pages and posts (service/location pages
     * are kind=page and must carry it). Lazily creates a placeholder category if
     * the silo_id hasn't been pushed via /silo yet; a later /silo find-or-updates it.
     */
    private function assign_category(int $post_id, string $silo_id): void
    {
        if ($silo_id === '') {
            return;
        }

        $term_id = SiloStore::term_for_or_create($silo_id);
        if ($term_id > 0) {
            wp_set_post_categories($post_id, [$term_id], false);
        }
    }

    private function find(string $content_id): int
    {
        if ($content_id === '') {
            return 0;
        }

        $posts = get_posts([
            'post_type' => ['page', 'post'],
            'post_status' => 'any',
            'numberposts' => 1,
            'fields' => 'ids',
            'meta_key' => Meta::CONTENT_ID,
            'meta_value' => $content_id,
            'suppress_filters' => false,
        ]);

        return $posts ? (int) $posts[0] : 0;
    }

    /**
     * Force-delete the post carrying this control-plane ULID (bypassing trash so the slug frees up for a
     * re-push on the same permalink). Only ever touches a post the control plane owns — the lookup is by
     * our CONTENT_ID meta — and is idempotent: an already-absent post reports success. Runs server-side
     * via wp_delete_post(), so it does NOT need the caller to hold WordPress's core delete_post capability
     * (the endpoint's lp_manage_content gate is the authorization).
     *
     * @return array{content_id: string, wp_post_id?: int, deleted: bool, already_absent?: bool, error?: string}
     */
    public function delete(string $content_id): array
    {
        $content_id = trim($content_id);
        if ($content_id === '') {
            return ['content_id' => '', 'deleted' => false, 'error' => 'content_id required'];
        }

        // Remove EVERY post carrying this ULID, not just the first — a prior double-insert can leave
        // strays that would keep squatting the slug after a "successful" single delete.
        $ids = get_posts([
            'post_type'        => ['page', 'post'],
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            'meta_key'         => Meta::CONTENT_ID,
            'meta_value'       => $content_id,
            'suppress_filters' => false,
        ]);
        if ($ids === []) {
            // Never published here, or already removed — nothing to do.
            return ['content_id' => $content_id, 'deleted' => true, 'already_absent' => true];
        }

        $first_id = (int) $ids[0];
        foreach ($ids as $id) {
            if (! wp_delete_post((int) $id, true)) { // force = true → skip trash, free the slug
                return ['content_id' => $content_id, 'wp_post_id' => (int) $id, 'deleted' => false, 'error' => 'wp_delete_post failed'];
            }
        }

        return ['content_id' => $content_id, 'wp_post_id' => $first_id, 'deleted' => true];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fingerprint(array $payload): string
    {
        return md5((string) wp_json_encode([
            $payload['slot_payload'] ?? [],
            $payload['seo'] ?? [],
            $payload['images'] ?? [],
            $payload['slug'] ?? '',
        ]));
    }
}
