<?php
/**
 * Reviews from buyers whose parcel arrived.
 *
 * A while after an order is delivered, one SMS asks for a review with a link
 * (or {review} in the seller's own text). The link opens a small page: stars,
 * a few words, a name and an optional photo. A review of a store product is a
 * WooCommerce product review marked as from a verified buyer; one of a written
 * product is kept with the landing page. Every review waits for the seller's
 * approval on the Reviews screen, which can also put it on the page.
 *
 * @package Bepari
 */

namespace Bepari\Reviews;

use Bepari\Front\BuyerConfirm;
use Bepari\I18n\Catalog;
use Bepari\Notify\Sms;
use Bepari\Options;
use Bepari\Orders\Repository as Orders;
use Bepari\Pages\PostType;
use Bepari\Support\PublicNonce;
use Bepari\Support\RateLimit;

final class Reviews {
    public const PARAM = 'bprrv';
    public const HOOK = 'bepari_review_requests';
    /** Hours after delivery before the SMS. */
    public const DELAYS = [2, 24, 72];
    /** Orders delivered longer ago than this are not asked any more. */
    private const MAX_AGE = 14 * DAY_IN_SECONDS;
    private const PHOTO_BYTES = 4 * MB_IN_BYTES;

    public static function register(): void {
        add_action('template_redirect', [self::class, 'handle'], 0);
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', [self::class, 'ensure_scheduled']);
    }

    // ---- The link and its page -------------------------------------------------

    public static function key(array $order): string {
        return substr(hash_hmac('sha256', 'review|' . $order['order_number'] . '|' . $order['phone'], wp_salt('auth')), 0, 10);
    }

    /** The buyer's review link; '' until the parcel is delivered. */
    public static function link(array $order): string {
        if ((string) ($order['status'] ?? '') !== 'delivered') {
            return '';
        }
        return add_query_arg(self::PARAM, $order['order_number'] . '.' . self::key($order), home_url('/'));
    }

    public static function order_for(string $code): ?array {
        $dot = strrpos($code, '.');
        if ($dot === false) {
            return null;
        }
        $order = Orders::find_by_number(substr($code, 0, $dot));
        return $order && hash_equals(self::key($order), substr($code, $dot + 1)) ? $order : null;
    }

    public static function handle(): void {
        $code = isset($_GET[self::PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PARAM])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($code === '') {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        $order = self::order_for($code);
        if ($order !== null && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- PublicNonce is checked in submit().
            self::submit($order, wp_unslash($_POST), $_FILES['bpr_photo'] ?? null);
            wp_safe_redirect(add_query_arg(self::PARAM, rawurlencode($code), home_url('/')), 303);
            exit;
        }
        status_header($order === null ? 404 : 200);
        header('Content-Type: text/html; charset=utf-8');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page() escapes everything it prints.
        echo self::page($order, $code);
        exit;
    }

    /**
     * The buyer's review, kept once per order and waiting for approval.
     *
     * @param array<string, mixed>      $post
     * @param array<string, mixed>|null $file An uploaded photo, from $_FILES.
     * @return int|\WP_Error The comment id.
     */
    public static function submit(array $order, array $post, ?array $file = null) {
        if (!PublicNonce::verify((string) ($post['bpr_token'] ?? '')) || RateLimit::hit('review', 20)) {
            return new \WP_Error('bepari_review_refused', 'Refused.');
        }
        if ((string) $order['status'] !== 'delivered' || self::existing((int) $order['id']) !== null) {
            return new \WP_Error('bepari_review_refused', 'Not open.');
        }
        $rating = (int) ($post['bpr_rating'] ?? 0);
        $text = bepari_clip(trim(sanitize_textarea_field((string) ($post['bpr_text'] ?? ''))), 1000);
        $name = bepari_clip(trim(sanitize_text_field((string) ($post['bpr_name'] ?? ''))), 60);
        if ($rating < 1 || $rating > 5) {
            return new \WP_Error('bepari_review_refused', 'No rating.');
        }
        $target = self::target($order);
        $id = wp_insert_comment([
            'comment_post_ID' => $target,
            'comment_author' => $name !== '' ? $name : self::first_name((string) $order['customer_name']),
            'comment_author_email' => '',
            'comment_content' => $text,
            'comment_type' => 'review',
            // Waits for the seller.
            'comment_approved' => 0,
        ]);
        if (!$id) {
            return new \WP_Error('bepari_review_failed', 'Not saved.');
        }
        update_comment_meta($id, 'rating', $rating);
        // WooCommerce shows "verified owner" for this.
        update_comment_meta($id, 'verified', 1);
        update_comment_meta($id, '_bepari_order', (int) $order['id']);
        $photo = self::photo($file, $target);
        if ($photo > 0) {
            update_comment_meta($id, '_bepari_photo', $photo);
        }
        Orders::add_note((int) $order['id'], sprintf('The buyer left a %d-star review.', $rating));
        return (int) $id;
    }

    /** The post the review belongs to: the store product, else the landing page. */
    private static function target(array $order): int {
        foreach (Orders::items((int) $order['id']) as $item) {
            $product_id = (int) ($item['product_id'] ?? 0);
            if ($product_id > 0 && get_post_type($product_id) === 'product') {
                return $product_id;
            }
        }
        return (int) $order['page_id'];
    }

    /** A photo the buyer added: a picture of 4 MB at most, kept in the media library. */
    private static function photo(?array $file, int $post_id): int {
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) ($file['size'] ?? 0) <= 0) {
            return 0;
        }
        if ((int) $file['size'] > self::PHOTO_BYTES) {
            return 0;
        }
        $type = wp_check_filetype_and_ext((string) $file['tmp_name'], (string) $file['name'], ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp']);
        if (empty($type['type'])) {
            return 0;
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $_FILES['bpr_photo'] = $file;
        $id = media_handle_upload('bpr_photo', $post_id, [], ['test_form' => false, 'mimes' => ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp']]);
        return is_wp_error($id) ? 0 : (int) $id;
    }

    /** The review already left for this order, if any. */
    public static function existing(int $order_id): ?\WP_Comment {
        $found = get_comments([
            'meta_key' => '_bepari_order', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value' => $order_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'status' => 'all',
            'type' => 'review',
            'number' => 1,
        ]);
        return $found[0] ?? null;
    }

    private static function first_name(string $name): string {
        $parts = preg_split('/\s+/', trim($name)) ?: [''];
        return bepari_clip((string) $parts[0], 60);
    }

    public static function page(?array $order, string $code): string {
        $lang = ($order['language'] ?? (Options::settings()['default_language'] ?? 'en')) === 'bn' ? 'bn' : 'en';
        $say = static fn(string $key): string => esc_html(Catalog::line($lang, $key));
        if ($order === null) {
            return BuyerConfirm::document($lang, '<p>' . $say('confirm_bad') . '</p>');
        }
        $items = Orders::items((int) $order['id']);
        $product = esc_html((string) ($items[0]['name'] ?? ''));
        $title = '<h1>' . esc_html(sprintf(Catalog::line($lang, 'review_title'), $product)) . '</h1>';
        if (self::existing((int) $order['id']) !== null) {
            return BuyerConfirm::document($lang, $title . '<p class="done">' . $say('review_thanks') . '</p>');
        }
        if ((string) $order['status'] !== 'delivered') {
            return BuyerConfirm::document($lang, $title . '<p class="note">' . $say('review_not_yet') . '</p>');
        }
        $stars = '';
        for ($i = 5; $i >= 1; $i--) {
            $stars .= '<input type="radio" name="bpr_rating" id="bpr-star-' . $i . '" value="' . $i . '"' . ($i === 5 ? ' checked' : '') . ' required>'
                . '<label for="bpr-star-' . $i . '" title="' . $i . '">★</label>';
        }
        $form = '<form method="post" enctype="multipart/form-data" action="' . esc_url(add_query_arg(self::PARAM, rawurlencode($code), home_url('/'))) . '" class="bpr-rv">'
            . '<input type="hidden" name="bpr_token" value="' . esc_attr(PublicNonce::create()) . '">'
            . '<fieldset class="bpr-rv-stars"><legend>' . $say('review_stars') . '</legend><div>' . $stars . '</div></fieldset>'
            . '<label for="bpr-rv-text">' . $say('review_text') . '</label>'
            . '<textarea id="bpr-rv-text" name="bpr_text" rows="4" maxlength="1000"></textarea>'
            . '<label for="bpr-rv-name">' . $say('review_name') . '</label>'
            . '<input id="bpr-rv-name" name="bpr_name" maxlength="60" value="' . esc_attr(self::first_name((string) $order['customer_name'])) . '">'
            . '<label for="bpr-rv-photo">' . $say('review_photo') . '</label>'
            . '<input id="bpr-rv-photo" name="bpr_photo" type="file" accept="image/jpeg,image/png,image/webp">'
            . '<button type="submit" class="yes">' . $say('review_send') . '</button>'
            . '</form>';
        return BuyerConfirm::document($lang, '<style>' . self::STYLE . '</style>' . $title . '<p class="note">' . $say('review_help') . '</p>' . $form);
    }

    private const STYLE = '.bpr-rv{display:flex;flex-direction:column;gap:8px}'
        . '.bpr-rv label{font-weight:600;margin-top:6px}'
        . '.bpr-rv textarea,.bpr-rv input[type=text],.bpr-rv input:not([type]){padding:10px 12px;border:1px solid var(--bepari-color-border,#cfd6d0);border-radius:var(--bepari-radius,10px);font:inherit;background:#fff;color:#1c2420}'
        . '.bpr-rv-stars{border:0;margin:0;padding:0}.bpr-rv-stars legend{font-weight:600;padding:0}'
        . '.bpr-rv-stars div{display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:4px}'
        . '.bpr-rv-stars input{position:absolute;opacity:0;width:1px;height:1px}'
        . '.bpr-rv-stars label{margin:0;font-size:38px;line-height:1;color:#cfd6d0;cursor:pointer}'
        . '.bpr-rv-stars input:checked~label,.bpr-rv-stars label:hover,.bpr-rv-stars label:hover~label{color:#f5a623}'
        . '.bpr-rv-stars input:focus-visible+label{outline:3px solid var(--bepari-color-brand,#0f6b52);outline-offset:2px}';

    // ---- The SMS a while after delivery -----------------------------------------

    public static function enabled(): bool {
        $sms = Options::settings()['sms'];
        return !empty($sms['enabled']) && !empty($sms['events']['review']['enabled']);
    }

    public static function delay(): int {
        $hours = (int) (Options::settings()['sms']['review_delay'] ?? 24);
        return in_array($hours, self::DELAYS, true) ? $hours : 24;
    }

    /** The task runs only while the review SMS is on. */
    public static function ensure_scheduled(): void {
        $next = wp_next_scheduled(self::HOOK);
        if (self::enabled() && !$next) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK);
        } elseif (!self::enabled() && $next) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    /** @return int How many were sent. */
    public static function run(): int {
        if (!self::enabled()) {
            return 0;
        }
        global $wpdb;
        $table = Orders::table();
        $now = time();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = 'delivered' AND review_asked_at IS NULL AND delivered_at IS NOT NULL AND delivered_at <= %s AND delivered_at >= %s ORDER BY id LIMIT 100",
            wp_date('Y-m-d H:i:s', $now - self::delay() * HOUR_IN_SECONDS),
            wp_date('Y-m-d H:i:s', $now - self::MAX_AGE)
        ), ARRAY_A);
        $sent = 0;
        foreach ((array) $rows as $order) {
            // Marked first, so a failed send is never repeated.
            $wpdb->update($table, ['review_asked_at' => current_time('mysql')], ['id' => (int) $order['id']]);
            if (self::existing((int) $order['id']) !== null) {
                continue;
            }
            $message = Sms::message('review', $order);
            if ($message !== null && Sms::send((string) $order['phone'], $message, Sms::about('review', $order))) {
                $sent++;
            }
        }
        return $sent;
    }

    // ---- The Reviews screen ---------------------------------------------------

    /**
     * Reviews that came through Bepari links, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(string $status): array {
        $comments = get_comments([
            'meta_key' => '_bepari_order', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'status' => $status === 'approved' ? 'approve' : 'hold',
            'type' => 'review',
            'number' => 100,
            'orderby' => 'comment_date_gmt',
            'order' => 'DESC',
        ]);
        return array_map([self::class, 'row'], (array) $comments);
    }

    /** @return array<string, mixed> */
    public static function row(\WP_Comment $comment): array {
        $id = (int) $comment->comment_ID;
        $order = Orders::find((int) get_comment_meta($id, '_bepari_order', true));
        $photo = (int) get_comment_meta($id, '_bepari_photo', true);
        return [
            'id' => $id,
            'rating' => (int) get_comment_meta($id, 'rating', true),
            'text' => (string) $comment->comment_content,
            'name' => (string) $comment->comment_author,
            'date' => mysql2date('c', (string) $comment->comment_date_gmt . ' +00:00', false),
            'approved' => (string) $comment->comment_approved === '1',
            'photo' => $photo > 0 ? (string) wp_get_attachment_image_url($photo, 'medium') : '',
            'about' => get_the_title((int) $comment->comment_post_ID),
            'store' => get_post_type((int) $comment->comment_post_ID) === 'product',
            'orderNumber' => (string) ($order['order_number'] ?? ''),
            'pageId' => (int) ($order['page_id'] ?? 0),
            'onPage' => (bool) get_comment_meta($id, '_bepari_on_page', true),
        ];
    }

    /**
     * approve, hold, delete, or show (add to the order's landing page, approving it too).
     *
     * @return array<string, mixed>|\WP_Error The review after the change ([] when deleted).
     */
    public static function act(int $id, string $action) {
        $comment = get_comment($id);
        if (!$comment || get_comment_meta($id, '_bepari_order', true) === '') {
            return new \WP_Error('bepari_not_found', 'Review not found.', ['status' => 404]);
        }
        if ($action === 'delete') {
            wp_delete_comment($id, true);
            return [];
        }
        if ($action === 'hold') {
            wp_set_comment_status($id, 'hold');
        } elseif ($action === 'approve' || $action === 'show') {
            wp_set_comment_status($id, 'approve');
        }
        if ($action === 'show') {
            $added = self::show_on_page(self::row(get_comment($id)));
            if (is_wp_error($added)) {
                return $added;
            }
            update_comment_meta($id, '_bepari_on_page', 1);
        }
        return self::row(get_comment($id));
    }

    /** Add the review to the first Reviews section of the order's page (made when missing). */
    private static function show_on_page(array $review) {
        $page_id = (int) $review['pageId'];
        if ($page_id <= 0 || get_post_type($page_id) !== PostType::TYPE) {
            return new \WP_Error('bepari_not_found', 'The page is gone.', ['status' => 404]);
        }
        $doc = \Bepari\Pages\Repository::document($page_id);
        $sections = $doc['sections'];
        $item = [
            'name' => $review['name'],
            'text' => $review['text'],
            'rating' => max(1, min(5, (int) $review['rating'])),
            'verified' => true,
            'imageUrl' => $review['photo'],
        ];
        $found = false;
        foreach ($sections as $i => $section) {
            if ($section['type'] === 'reviews') {
                // Newest first; the section keeps eight.
                $sections[$i]['props']['items'] = array_slice(array_merge([$item], (array) $section['props']['items']), 0, 8);
                $found = true;
                break;
            }
        }
        if (!$found) {
            $lang = $doc['language'];
            $new = ['id' => 's_' . wp_generate_password(8, false, false), 'type' => 'reviews', 'hidden' => false, 'style' => [],
                'props' => ['title' => Catalog::line($lang, 'review_section'), 'items' => [$item]]];
            $form = array_search('order_form', array_column($sections, 'type'), true);
            array_splice($sections, $form === false ? count($sections) : (int) $form, 0, [$new]);
        }
        $saved = \Bepari\Pages\Repository::update($page_id, ['sections' => $sections]);
        if (!is_wp_error($saved)) {
            \Bepari\Front\CachePurge::purge($page_id);
        }
        return $saved;
    }
}
