<?php
/**
 * Where a buyer lands after ordering.
 *
 * Each page chooses: below on the landing page itself, a clean screen of its
 * own at the same address, or a WordPress page the store made. On that page the
 * order details go where [bepari_order_confirmation] is written, or after the
 * page's own text. They show only with the order's number and key in the address.
 *
 * @package Bepari
 */

namespace Bepari\Front;

use Bepari\Orders\Repository as Orders;
use Bepari\Pages\Renderer;
use Bepari\Pages\Repository as Pages;

final class Confirmation {
    public const SHORTCODE = 'bepari_order_confirmation';

    public static function register(): void {
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
        add_filter('the_content', [self::class, 'append'], 20);
    }

    /** The WordPress page this landing page sends buyers to, or 0. */
    public static function chosen_page(array $checkout): int {
        if (($checkout['thanks']['mode'] ?? '') !== 'page') {
            return 0;
        }
        $id = (int) ($checkout['thanks']['pageId'] ?? 0);
        $post = $id > 0 ? get_post($id) : null;
        // A page since deleted or unpublished: the landing page's own screen is used.
        return $post && $post->post_type === 'page' && $post->post_status === 'publish' && $post->post_password === '' ? $id : 0;
    }

    /** The address of the order's confirmation. */
    public static function url(array $order): string {
        $page_id = (int) $order['page_id'];
        $chosen = self::chosen_page((array) (Pages::document($page_id)['checkout'] ?? []));
        $base = get_permalink($chosen > 0 ? $chosen : $page_id);
        return add_query_arg([
            'bpr_order' => $order['order_number'],
            'bpr_key' => Renderer::order_key($order),
        ], $base ?: home_url('/'));
    }

    /** The order named in the address, when its key is right. */
    private static function order(): ?array {
        $number = isset($_GET['bpr_order']) ? sanitize_text_field(wp_unslash($_GET['bpr_order'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $key = isset($_GET['bpr_key']) ? sanitize_text_field(wp_unslash($_GET['bpr_key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($number === '' || $key === '') {
            return null;
        }
        $order = Orders::find_by_number($number);
        return $order && hash_equals(Renderer::order_key($order), $key) ? $order : null;
    }

    /**
     * The landing page data behind this request, when it is a store page showing
     * an order's confirmation.
     */
    public static function context(): ?array {
        if (!is_page()) {
            return null;
        }
        $order = self::order();
        if ($order === null) {
            return null;
        }
        $payload = Pages::payload((int) $order['page_id']);
        if (is_wp_error($payload)) {
            return null;
        }
        $here = (int) get_queried_object_id();
        $post = get_post($here);
        $wanted = self::chosen_page((array) ($payload['checkout'] ?? [])) === $here
            || ($post && has_shortcode((string) $post->post_content, self::SHORTCODE));
        return $wanted ? $payload : null;
    }

    public static function shortcode(): string {
        $payload = self::context();
        return $payload === null ? '' : Renderer::confirmation($payload);
    }

    /** Without the shortcode, the order details follow the page's own text. */
    public static function append(string $content): string {
        if (!is_page() || !in_the_loop() || !is_main_query() || has_shortcode((string) get_post_field('post_content', get_the_ID()), self::SHORTCODE)) {
            return $content;
        }
        $payload = self::context();
        return $payload === null ? $content : $content . Renderer::confirmation($payload);
    }
}
