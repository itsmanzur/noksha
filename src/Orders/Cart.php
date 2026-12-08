<?php
/**
 * The product lines of an order.
 *
 * A page sells one product, or several: the page owner lists store products
 * and the buyer ticks any of them and sets each quantity. Checkout, delivery,
 * coupons and the WooCommerce order all read the same lines from here.
 *
 * The delivery area the buyer picks (when the page asks them to) is here too.
 *
 * @package Noksha
 */

namespace Noksha\Orders;

use Noksha\I18n\Catalog;

final class Cart {
    /** Products one page can list. */
    public const MAX_ITEMS = 20;
    /** Pieces of one product per order. */
    public const MAX_QTY = 10;
    /** Delivery areas the buyer can pick from. */
    public const MAX_AREAS = 6;

    /**
     * Whether the buyer chooses among several store products.
     *
     * @param array<string, mixed> $offer
     */
    public static function is_multi(array $offer): bool {
        if (empty($offer['multi'])) {
            return false;
        }
        if (($offer['source'] ?? '') === 'woocommerce') {
            return is_array($offer['items'] ?? null) && $offer['items'] !== [];
        }
        foreach ((array) ($offer['customItems'] ?? []) as $item) {
            if ((string) ($item['name'] ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Hand-written products in the same shape as store products, so the page and
     * the checkout treat both alike. They have no stock to run out.
     */
    public static function apply_custom(array $offer): array {
        $items = [];
        $lead = null;
        foreach ((array) ($offer['customItems'] ?? []) as $item) {
            if ((string) ($item['name'] ?? '') === '') {
                continue;
            }
            $items[] = [
                'buyId' => (int) $item['id'],
                'productId' => 0,
                'variationId' => 0,
                'name' => (string) $item['name'],
                'price' => (float) $item['price'],
                'regularPrice' => (float) $item['regularPrice'],
                'imageUrl' => (string) $item['imageUrl'],
                'sku' => '',
                'available' => true,
                'stock' => null,
                'stockId' => 0,
                'maxQty' => self::MAX_QTY,
                'selected' => !empty($item['selected']),
                'required' => !empty($item['required']),
            ];
            // The first ticked product stands as the page's product; without one, the first.
            if ($lead === null || (!empty($item['selected']) && empty($items[$lead]['selected']))) {
                $lead = count($items) - 1;
            }
        }
        $offer['items'] = $items;
        if ($lead !== null) {
            $row = $items[$lead];
            $offer['productName'] = $row['name'];
            $offer['price'] = $row['price'];
            $offer['compareAt'] = $row['regularPrice'] > $row['price'] ? $row['regularPrice'] : 0.0;
            if ($row['imageUrl'] !== '') {
                $offer['imageUrl'] = $row['imageUrl'];
            }
        }
        return $offer;
    }

    /**
     * The lines to charge. On a several-products page these are the buyer's
     * picks (put on the offer by `from_input`); otherwise the one product.
     *
     * @param array<string, mixed> $offer Resolved offer (WcProduct::apply).
     * @return list<array{buyId:int,productId:int,variationId:int,name:string,price:float,qty:int}>
     */
    public static function lines(array $offer, int $qty): array {
        if (is_array($offer['cart'] ?? null)) {
            return $offer['cart'];
        }
        if (self::is_multi($offer)) {
            return [];
        }
        $product_id = (int) ($offer['productId'] ?? 0);
        $variation_id = (int) ($offer['variationId'] ?? 0);
        return [[
            'buyId' => $variation_id ?: $product_id,
            'productId' => $product_id,
            'variationId' => $variation_id,
            'name' => (string) ($offer['productName'] ?? ''),
            'price' => round((float) ($offer['price'] ?? 0), 2),
            'qty' => max(1, $qty),
        ]];
    }

    /** @param list<array{price:float,qty:int}> $lines */
    public static function total(array $lines): float {
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += (float) $line['price'] * (int) $line['qty'];
        }
        return round($sum, 2);
    }

    /** @param list<array{qty:int}> $lines */
    public static function pieces(array $lines): int {
        return (int) array_sum(array_column($lines, 'qty'));
    }

    /**
     * What the browser says it picked, as buy id => quantity. Accepts
     * [{id, qty}] (checkout, coupon) and "id:qty" strings (delivery quote).
     *
     * @param mixed $input
     * @return array<int, int>
     */
    public static function picks($input): array {
        $out = [];
        foreach (array_slice((array) $input, 0, self::MAX_ITEMS) as $row) {
            if (is_string($row) && str_contains($row, ':')) {
                [$id, $qty] = explode(':', $row, 2);
                $row = ['id' => $id, 'qty' => $qty];
            }
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $out[$id] = max(1, (int) ($row['qty'] ?? 1));
            }
        }
        return $out;
    }

    /**
     * The picked products, with live names and prices. Nothing but the id and
     * the quantity is taken from the browser.
     *
     * @param array<string, mixed> $offer Resolved offer (WcProduct::apply).
     * @param mixed                $input See `picks`.
     * @param list<array{productId:int}> $bumps Chosen add-ons; they use stock too.
     * @return array{lines:list<array>,problem:string} problem: '', 'choose_product', 'required_item', 'out_of_stock' or 'stock_limit'.
     */
    public static function from_input(array $offer, $input, array $bumps = []): array {
        $picks = self::picks($input);
        $lines = [];
        $wanted = [];
        $limits = [];
        $found = 0;
        foreach ((array) ($offer['items'] ?? []) as $item) {
            $id = (int) ($item['buyId'] ?? 0);
            if ($id <= 0 || !isset($picks[$id])) {
                // A required product left out: an old copy of the page, or a made-up request.
                if (!empty($item['required'])) {
                    return ['lines' => [], 'problem' => empty($item['available']) ? 'out_of_stock' : 'required_item'];
                }
                continue;
            }
            $found++;
            if (empty($item['available'])) {
                return ['lines' => [], 'problem' => 'out_of_stock'];
            }
            $qty = $picks[$id];
            if ($qty > (int) $item['maxQty']) {
                return ['lines' => [], 'problem' => 'stock_limit'];
            }
            // Options of one product can share its stock.
            $stock_id = (int) ($item['stockId'] ?? $id);
            if (($item['stock'] ?? null) !== null) {
                $wanted[$stock_id] = ($wanted[$stock_id] ?? 0) + $qty;
                $limits[$stock_id] = (int) $item['stock'];
            }
            $lines[] = [
                'buyId' => $id,
                'productId' => (int) $item['productId'],
                'variationId' => (int) $item['variationId'],
                'name' => (string) $item['name'],
                'price' => round((float) $item['price'], 2),
                'qty' => $qty,
            ];
        }
        // A product that is no longer on the page: the page the buyer sees is old.
        if ($found < count($picks)) {
            return ['lines' => [], 'problem' => 'out_of_stock'];
        }
        if ($lines === []) {
            return ['lines' => [], 'problem' => 'choose_product'];
        }
        foreach ($bumps as $bump) {
            $id = (int) ($bump['productId'] ?? 0);
            if (isset($wanted[$id])) {
                $wanted[$id]++;
            }
        }
        foreach ($wanted as $id => $qty) {
            if ($qty > $limits[$id]) {
                return ['lines' => [], 'problem' => 'stock_limit'];
            }
        }
        return ['lines' => $lines, 'problem' => ''];
    }

    /**
     * One short name for the order: "Book A +2".
     *
     * @param list<array{name:string}> $lines
     */
    public static function title(array $lines): string {
        $first = (string) ($lines[0]['name'] ?? '');
        return count($lines) > 1 ? $first . ' +' . (count($lines) - 1) : $first;
    }

    /**
     * The delivery areas the buyer picks from, or none when the page works the
     * charge out from the address.
     *
     * @param array<string, mixed> $offer
     * @return list<array{id:string,label:string,price:float}>
     */
    public static function areas(array $offer, string $lang): array {
        if (empty($offer['shippingChoice'])) {
            return [];
        }
        $out = [];
        foreach ((array) ($offer['shippingOptions'] ?? []) as $area) {
            if (is_array($area) && (string) ($area['label'] ?? '') !== '') {
                $out[] = [
                    'id' => (string) $area['id'],
                    'label' => (string) $area['label'],
                    'price' => round((float) $area['price'], 2),
                ];
            }
        }
        if ($out !== []) {
            return $out;
        }
        // Switched on without any area written: the page's inside and outside Dhaka charges.
        return [
            ['id' => 'inside_dhaka', 'label' => Catalog::line($lang, 'area_inside'), 'price' => round((float) ($offer['shippingInside'] ?? 0), 2)],
            ['id' => 'outside_dhaka', 'label' => Catalog::line($lang, 'area_outside'), 'price' => round((float) ($offer['shippingOutside'] ?? 0), 2)],
        ];
    }
}
