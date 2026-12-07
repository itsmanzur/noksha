<?php
/**
 * Reads and writes landing page documents.
 *
 * @package Noksha
 */

namespace Noksha\Pages;

use Noksha\Catalog\WcProduct;

final class Repository {
    /**
     * A slug no other Noksha page has, drafts included. WordPress only makes slugs
     * unique on publish, and a newer draft with the same slug takes over the
     * /offer/{slug}/ address: visitors get a 404 and signed-in admins see the draft.
     */
    public static function unique_slug(string $slug, int $id): string {
        if ($slug === '') {
            return '';
        }
        // "publish" makes WordPress check against every page of this type, whatever its status.
        return wp_unique_post_slug($slug, $id, 'publish', PostType::TYPE, 0);
    }

    /**
     * Repair pages that already share a slug: the published page (or the oldest)
     * keeps it, the others get a new one.
     *
     * @return int Pages renamed.
     */
    public static function fix_duplicate_slugs(): int {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_name, post_status FROM {$wpdb->posts}
             WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft') AND post_name <> ''
             ORDER BY (post_status = 'publish') DESC, ID ASC",
            PostType::TYPE
        ));
        $seen = [];
        $fixed = 0;
        foreach ((array) $rows as $row) {
            $name = (string) $row->post_name;
            if (!isset($seen[$name])) {
                $seen[$name] = true;
                continue;
            }
            $new = self::unique_slug($name, (int) $row->ID);
            if ($new !== '' && $new !== $name) {
                $wpdb->update($wpdb->posts, ['post_name' => $new], ['ID' => (int) $row->ID]);
                clean_post_cache((int) $row->ID);
                $fixed++;
            }
        }
        return $fixed;
    }

    public static function create(string $template, string $lang, string $title = ''): int|\WP_Error {
        $doc = Templates::make($template, $lang);
        if ($title !== '') {
            $doc['title'] = sanitize_text_field($title);
        }
        $id = wp_insert_post([
            'post_type' => PostType::TYPE,
            'post_status' => 'draft',
            'post_title' => $doc['title'],
            'post_name' => self::unique_slug(sanitize_title($doc['title']), 0),
        ], true);
        if (is_wp_error($id)) {
            return $id;
        }
        self::write_meta((int) $id, $doc);
        // Its first save is the template being filled in; no version for that.
        update_post_meta((int) $id, '_noksha_fresh', 1);
        return (int) $id;
    }

    /**
     * @param string $history 'auto' keeps the earlier state in the version history
     *                        (grouped while editing); 'none' skips it.
     * @param bool   $stored  True when $input is a copy of data Noksha already saved (a page,
     *                        a library item, a version), not what the user sent: its scripts
     *                        were checked when first saved, so they are kept.
     */
    public static function update(int $id, array $input, string $history = 'auto', bool $stored = false): array|\WP_Error {
        $post = get_post($id);
        if (!$post || $post->post_type !== PostType::TYPE) {
            return new \WP_Error('noksha_not_found', 'Page not found.', ['status' => 404]);
        }
        $current = self::document($id);
        $doc = Sanitizer::document($input, $current, $stored);
        $title = sanitize_text_field((string) ($input['title'] ?? $post->post_title));
        if ($title === '') {
            $title = $post->post_title;
        }
        $status = ($input['status'] ?? $post->post_status) === 'publish' ? 'publish' : 'draft';
        // A page saved for the first time has no earlier state worth keeping.
        $fresh = (bool) get_post_meta($id, '_noksha_fresh', true);
        if ($fresh) {
            delete_post_meta($id, '_noksha_fresh');
        } elseif ($history !== 'none') {
            Versions::before_save(
                $id,
                Versions::snapshot($current, $post->post_title),
                Versions::snapshot($doc, $title),
                $status === 'publish' && $post->post_status !== 'publish' ? 'publish' : 'auto'
            );
        }
        $slug = sanitize_title((string) ($input['slug'] ?? $post->post_name));
        if ($slug === '') {
            $slug = sanitize_title($title);
        }
        // The link follows the title while the page is a draft nobody has opened and the
        // shop has not chosen a link of its own. After that it stays: it is shared and printed.
        $chosen = $slug !== $post->post_name;
        if ($chosen || $status === 'publish' || $post->post_status === 'publish') {
            update_post_meta($id, '_noksha_slug_locked', 1);
        } elseif ($title !== $post->post_title && !get_post_meta($id, '_noksha_slug_locked', true) && sanitize_title($title) !== '') {
            $slug = sanitize_title($title);
        }
        $slug = self::unique_slug($slug, $id);
        $result = wp_update_post([
            'ID' => $id,
            'post_title' => $title,
            'post_status' => $status,
            'post_name' => $slug,
        ], true);
        if (is_wp_error($result)) {
            return $result;
        }
        self::write_meta($id, $doc);
        return self::payload($id);
    }

    /**
     * A full copy as a draft: sections, offer, order form, colors, SEO and A/B test.
     *
     * @return int|\WP_Error New page id.
     */
    public static function duplicate(int $id, string $title = '') {
        $post = get_post($id);
        if (!$post || $post->post_type !== PostType::TYPE) {
            return new \WP_Error('noksha_not_found', 'Page not found.', ['status' => 404]);
        }
        $doc = self::document($id);
        $title = $title !== '' ? $title : $post->post_title . ' (2)';
        $new_id = self::create('blank', $doc['language'], $title);
        if (is_wp_error($new_id)) {
            return $new_id;
        }
        $saved = self::update($new_id, [
            'status' => 'draft',
            'sections' => $doc['sections'],
            'offer' => $doc['offer'],
            'checkout' => $doc['checkout'],
            'tokens' => $doc['tokens'],
            'seo' => $doc['seo'],
            'ab' => $doc['ab'],
            'code' => $doc['code'],
        ], 'auto', true);
        if (is_wp_error($saved)) {
            wp_delete_post($new_id, true);
            return $saved;
        }
        return (int) $new_id;
    }

    /** @var array<int, array|\WP_Error> */
    private static array $payload_cache = [];

    /**
     * Drop the payload kept for this request, so the next read is fresh.
     * A request reads each page once; this is for code that changes a product
     * and then reads the page again (long scripts, tests).
     */
    public static function forget_cached(int $id): void {
        unset(self::$payload_cache[$id]);
    }

    public static function payload(int $id): array|\WP_Error {
        if (array_key_exists($id, self::$payload_cache)) {
            return self::$payload_cache[$id];
        }
        $post = get_post($id);
        if (!$post || $post->post_type !== PostType::TYPE) {
            self::$payload_cache[$id] = new \WP_Error('noksha_not_found', 'Page not found.', ['status' => 404]);
            return self::$payload_cache[$id];
        }
        $doc = self::document($id);
        self::$payload_cache[$id] = [
            'id' => $id,
            'title' => $post->post_title,
            'slug' => $post->post_name,
            'status' => $post->post_status === 'publish' ? 'publish' : 'draft',
            'link' => $post->post_status === 'publish' ? get_permalink($id) : '',
            'previewLink' => get_preview_post_link($post),
            'updatedAt' => get_post_modified_time('c', true, $post),
            'language' => $doc['language'],
            'motion' => $doc['motion'],
            'offer' => $doc['offer'],
            'checkout' => $doc['checkout'],
            'sections' => $doc['sections'],
            'tokens' => $doc['tokens'],
            'seo' => $doc['seo'],
            'ab' => $doc['ab'],
            'code' => $doc['code'],
            // The same page in the other language, if linked.
            'translation' => Translation::of($id),
        ];
        return self::$payload_cache[$id];
    }

    public static function document(int $id): array {
        $language = get_post_meta($id, '_noksha_language', true);
        $motion = get_post_meta($id, '_noksha_motion', true);
        $sections = get_post_meta($id, '_noksha_sections', true);
        $checkout = get_post_meta($id, '_noksha_checkout', true);
        $offer = get_post_meta($id, '_noksha_offer', true);
        $tokens = get_post_meta($id, '_noksha_tokens', true);
        $seo = get_post_meta($id, '_noksha_seo', true);
        $ab = get_post_meta($id, '_noksha_ab', true);
        $code = get_post_meta($id, '_noksha_code', true);
        $doc = Sanitizer::document([
            'language' => is_string($language) ? $language : 'en',
            'motion' => is_string($motion) ? $motion : 'simple',
            'sections' => is_array($sections) ? $sections : [],
            'checkout' => is_array($checkout) ? $checkout : [],
            'offer' => is_array($offer) ? $offer : [],
            'tokens' => is_array($tokens) ? $tokens : null,
            'seo' => is_array($seo) ? $seo : [],
            'ab' => is_array($ab) ? $ab : [],
            'code' => is_array($code) ? $code : [],
        ], null, true);
        // WooCommerce offers read name, price, image and stock live.
        $doc['offer'] = WcProduct::apply($doc['offer']);
        return $doc;
    }

    private static function write_meta(int $id, array $doc): void {
        // Live WooCommerce data is never stored on the page; only the ids are.
        unset($doc['offer']['wc']);
        // A saved page must not be answered from a payload cached before the save.
        unset(self::$payload_cache[$id]);
        update_post_meta($id, '_noksha_language', $doc['language']);
        update_post_meta($id, '_noksha_motion', $doc['motion'] ?? 'simple');
        // wp_slash: post meta strips one level of backslashes, and scripts and HTML need theirs.
        update_post_meta($id, '_noksha_sections', wp_slash($doc['sections']));
        update_post_meta($id, '_noksha_checkout', $doc['checkout']);
        update_post_meta($id, '_noksha_offer', $doc['offer']);
        update_post_meta($id, '_noksha_seo', $doc['seo'] ?? Sanitizer::seo([]));
        update_post_meta($id, '_noksha_ab', wp_slash($doc['ab'] ?? Sanitizer::ab([])));
        $code = $doc['code'] ?? ['css' => '', 'js' => ''];
        if ($code['css'] === '' && $code['js'] === '') {
            delete_post_meta($id, '_noksha_code');
        } else {
            update_post_meta($id, '_noksha_code', wp_slash($code));
        }
        if (is_array($doc['tokens'])) {
            update_post_meta($id, '_noksha_tokens', $doc['tokens']);
        } else {
            delete_post_meta($id, '_noksha_tokens');
        }
    }
}
