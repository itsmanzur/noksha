<?php
/**
 * One offer right after the order: the buyer taps "Yes" on the thank-you
 * message and the product joins the same order and parcel, with nothing to
 * fill in again.
 *
 * Each order can take the offer once, only for a short while after it was
 * placed and before it ships. The tap must carry the order's key, so nobody
 * else can add to an order. The courier collects the extra amount.
 *
 * @package Bepari
 */

namespace Bepari\Orders;

use Bepari\Catalog\WcProduct;
use Bepari\Pages\Repository as Pages;

final class Upsell {
    public const MINUTES = [15, 30, 60, 1440];
    /** Orders that can still take the offer. */
    private const OPEN = ['pending', 'no_answer', 'awaiting_payment', 'confirmed', 'paid'];

    /**
     * The page's offer setting, cleaned.
     *
     * @return array<string, mixed>
     */
    public static function clean($upsell, bool $store_main): array {
        $upsell = is_array($upsell) ? $upsell : [];
        $product_id = max(0, (int) ($upsell['productId'] ?? 0));
        // A store product only when the main product is one too (one WooCommerce order carries both).
        $from_store = $store_main && ($upsell['source'] ?? '') === 'woocommerce' && $product_id > 0;
        $minutes = (int) ($upsell['minutes'] ?? 30);
        return [
            'enabled' => !empty($upsell['enabled']),
            'source' => $from_store ? 'woocommerce' : 'custom',
            'productId' => $from_store ? $product_id : 0,
            'name' => bepari_clip(sanitize_text_field((string) ($upsell['name'] ?? '')), 120),
            'price' => round(max(0.0, min(1000000.0, (float) ($upsell['price'] ?? 0))), 2),
            'compareAt' => round(max(0.0, min(1000000.0, (float) ($upsell['compareAt'] ?? 0))), 2),
            'imageUrl' => esc_url_raw((string) ($upsell['imageUrl'] ?? '')),
            'title' => bepari_clip(sanitize_text_field((string) ($upsell['title'] ?? '')), 120),
            'text' => bepari_clip(sanitize_textarea_field((string) ($upsell['text'] ?? '')), 300),
            'minutes' => in_array($minutes, self::MINUTES, true) ? $minutes : 30,
        ];
    }

    /**
     * What this order may still add, with its live name and price; null when nothing.
     *
     * @return array{name:string,price:float,compareAt:float,imageUrl:string,productId:int,title:string,text:string,deadline:int}|null
     */
    public static function offer_for(array $order): ?array {
        if ((string) ($order['upsell'] ?? '') !== '' || !in_array((string) $order['status'], self::OPEN, true)) {
            return null;
        }
        $page_id = (int) $order['page_id'];
        if ($page_id <= 0 || get_post_status($page_id) === false) {
            return null;
        }
        $upsell = Pages::document($page_id)['offer']['upsell'] ?? null;
        if (!is_array($upsell) || empty($upsell['enabled'])) {
            return null;
        }
        $deadline = (int) strtotime((string) $order['created_at']) + (int) $upsell['minutes'] * MINUTE_IN_SECONDS;
        if (current_time('timestamp') > $deadline) {
            return null;
        }
        $name = (string) $upsell['name'];
        $price = (float) $upsell['price'];
        $compare = (float) $upsell['compareAt'];
        $image = (string) $upsell['imageUrl'];
        $product_id = 0;
        if ($upsell['source'] === 'woocommerce') {
            $product = WcProduct::active() ? wc_get_product((int) $upsell['productId']) : null;
            if (!$product || !$product->is_type('simple') || $product->get_status() !== 'publish'
                || !$product->is_purchasable() || !$product->is_in_stock()) {
                return null;
            }
            $store_price = (float) $product->get_price();
            $name = $product->get_name();
            // The page's special price, or the store's own.
            $price = $price > 0 ? min($price, $store_price) : $store_price;
            $compare = $store_price > $price ? $store_price : (float) $product->get_regular_price();
            $image = $image !== '' ? $image : (string) wp_get_attachment_image_url((int) $product->get_image_id(), 'medium');
            $product_id = $product->get_id();
        }
        if ($name === '' || $price <= 0) {
            return null;
        }
        return [
            'name' => $name,
            'price' => round($price, 2),
            'compareAt' => $compare > $price ? round($compare, 2) : 0.0,
            'imageUrl' => $image,
            'productId' => $product_id,
            'title' => (string) $upsell['title'],
            'text' => (string) $upsell['text'],
            'deadline' => $deadline,
        ];
    }

    /**
     * The buyer said yes: the product joins the order once.
     *
     * @return array{name:string,price:float,total:float}|\WP_Error
     */
    public static function accept(array $order) {
        $offer = self::offer_for($order);
        if ($offer === null || !self::claim((int) $order['id'], 'taken')) {
            return new \WP_Error('bepari_upsell_gone', 'This offer is no longer available.', ['status' => 409]);
        }
        global $wpdb;
        $id = (int) $order['id'];
        $wpdb->insert(Repository::items_table(), [
            'order_id' => $id,
            'name' => $offer['name'],
            'qty' => 1,
            'price' => $offer['price'],
            'product_id' => $offer['productId'],
            'variation_id' => 0,
        ]);
        $row = Repository::find($id) ?: $order;
        $before = (float) $row['total'];
        $total = round($before + $offer['price'], 2);
        if ((int) ($row['wc_order_id'] ?? 0) > 0) {
            // WooCommerce works the new total out (and holds the stock); the Bepari row follows it.
            $wc_total = WcBridge::add_line((int) $row['wc_order_id'], $offer['productId'], $offer['name'], $offer['price']);
            if ($wc_total !== null) {
                $total = $wc_total;
            }
        }
        $extra = round($total - $before, 2);
        Repository::update($id, [
            'subtotal' => round((float) $row['subtotal'] + $extra, 2),
            'total' => $total,
            // Same parcel: the courier collects the extra too.
            'collect_amount' => round((float) $row['collect_amount'] + $extra, 2),
            'qty' => (int) $row['qty'] + 1,
        ], false);
        Repository::add_note($id, sprintf('The buyer added "%s" (%s) after the order.', $offer['name'], number_format($offer['price'], 2)));
        return ['name' => $offer['name'], 'price' => $offer['price'], 'total' => $total];
    }

    /** The buyer said no: the offer is not shown again for this order. */
    public static function decline(array $order): bool {
        return self::claim((int) $order['id'], 'declined');
    }

    /** Set the answer only if there is none yet, so two taps cannot add twice. */
    private static function claim(int $order_id, string $answer): bool {
        global $wpdb;
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE %i SET upsell = %s WHERE id = %d AND upsell = ''",
            Repository::table(),
            $answer,
            $order_id
        )) === 1;
    }

    /**
     * Answers in the last days for a page, for the editor.
     *
     * @return array{taken:int,declined:int}
     */
    public static function stats(int $page_id, int $days = 30): array {
        global $wpdb;
        $since = wp_date('Y-m-d H:i:s', current_time('timestamp') - $days * DAY_IN_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT upsell, COUNT(*) AS n FROM %i WHERE page_id = %d AND created_at >= %s AND upsell <> '' GROUP BY upsell",
            Repository::table(),
            $page_id,
            $since
        ), ARRAY_A);
        $count = array_column((array) $rows, 'n', 'upsell');
        return [
            'taken' => (int) ($count['taken'] ?? 0),
            'declined' => (int) ($count['declined'] ?? 0),
        ];
    }
}
