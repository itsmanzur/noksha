<?php
/**
 * Creates the real WooCommerce order for a WooCommerce product sold on a
 * landing page, and keeps both orders' statuses in step.
 *
 * WooCommerce owns the items, totals and stock. The Bepari row stays as the
 * page-level record (risk, OTP, courier, COD, funnel) and points at the WC
 * order through `wc_order_id`.
 *
 * @package Bepari
 */

namespace Bepari\Orders;

use Bepari\Catalog\WcProduct;

final class WcBridge {
    /** True while one side is writing to the other, so the hooks do not echo. */
    private static bool $syncing = false;

    /** WooCommerce emails that a status change can send. */
    private const EMAIL_IDS = [
        'new_order',
        'cancelled_order',
        'failed_order',
        'customer_on_hold_order',
        'customer_processing_order',
        'customer_completed_order',
        'customer_refunded_order',
    ];

    /**
     * Turn WooCommerce's order emails off while Bepari moves an order, when the
     * store asked for that (Settings > General).
     */
    private static function mute_emails(bool $always = false): void {
        if (!$always && !empty(\Bepari\Options::settings()['woocommerce']['emails'])) {
            return;
        }
        foreach (self::EMAIL_IDS as $id) {
            add_filter('woocommerce_email_enabled_' . $id, '__return_false', 99);
        }
    }

    private static function unmute_emails(): void {
        foreach (self::EMAIL_IDS as $id) {
            remove_filter('woocommerce_email_enabled_' . $id, '__return_false', 99);
        }
    }

    public static function register_hooks(): void {
        if (!WcProduct::active()) {
            return;
        }
        add_action('bepari_order_status_changed', [self::class, 'push'], 20, 3);
        add_action('woocommerce_order_status_changed', [self::class, 'pull'], 20, 4);
    }

    /**
     * Declare compatibility with High-Performance Order Storage.
     */
    public static function declare_hpos_compat(): void {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', BEPARI_FILE, true);
        }
    }

    /**
     * Bepari status → WooCommerce status (without the "wc-" prefix).
     *
     * `shipped` stays "processing" unless a site registers a status for it
     * (filter `bepari_wc_shipped_status`), so WooCommerce's "completed" email
     * is not sent before the parcel arrives.
     */
    public static function wc_status_for(string $status): string {
        $shipped = (string) apply_filters('bepari_wc_shipped_status', 'processing');
        return match ($status) {
            'pending', 'no_answer' => 'on-hold',
            'awaiting_payment' => 'pending',
            'confirmed', 'paid' => 'processing',
            'shipped' => $shipped,
            'delivered' => 'completed',
            'returned' => 'refunded',
            'cancelled', 'fake' => 'cancelled',
            default => 'on-hold',
        };
    }

    /**
     * WooCommerce status → Bepari status, or '' when nothing should change.
     */
    public static function bepari_status_for(string $wc_status, string $current): string {
        $shipped = (string) apply_filters('bepari_wc_shipped_status', 'processing');
        if ($shipped !== 'processing' && $wc_status === $shipped) {
            return 'shipped';
        }
        return match ($wc_status) {
            'processing' => in_array($current, ['pending', 'no_answer', 'awaiting_payment'], true) ? 'confirmed' : '',
            'completed' => 'delivered',
            'cancelled', 'failed' => 'cancelled',
            'refunded' => 'returned',
            default => '',
        };
    }

    /**
     * Create the WooCommerce order for a Bepari order row.
     *
     * @param array<string, mixed>      $row   Bepari order row (already inserted).
     * @param array<string, mixed>      $offer Resolved offer (WcProduct::apply).
     * @param list<array{name:string,price:float,productId:int}> $bumps Paid add-ons chosen.
     * @param string                    $coupon WooCommerce coupon code, or ''.
     * @return array{id:int,discount:float,total:float}|\WP_Error
     */
    public static function create(array $row, array $offer, int $qty, array $bumps, string $method, string $coupon = '', float $tier = 0.0, array $rate = [], float $prepaid = 0.0) {
        if (!WcProduct::active()) {
            return new \WP_Error('bepari_wc_inactive', 'WooCommerce is not active.');
        }
        $lines = [];
        foreach (Cart::lines($offer, $qty) as $line) {
            $product = wc_get_product($line['buyId']);
            if (!$product) {
                return new \WP_Error('bepari_out_of_stock', 'Product not found.');
            }
            $lines[] = [$product, (int) $line['qty'], (float) $line['price'] * (int) $line['qty']];
        }
        if ($lines === []) {
            return new \WP_Error('bepari_out_of_stock', 'Product not found.');
        }

        self::$syncing = true;
        self::mute_emails();
        try {
            $order = wc_create_order([
                'status' => 'pending',
                'customer_note' => (string) ($row['customer_note'] ?? ''),
                'created_via' => 'bepari',
            ]);
            if (is_wp_error($order)) {
                return $order;
            }

            foreach ($lines as [$product, $count, $amount]) {
                $order->add_product($product, $count, ['subtotal' => $amount, 'total' => $amount]);
            }

            foreach ($bumps as $bump) {
            $bump_product = (int) ($bump['productId'] ?? 0) > 0 ? wc_get_product((int) $bump['productId']) : null;
            if ($bump_product) {
                $order->add_product($bump_product, 1, ['subtotal' => (float) $bump['price'], 'total' => (float) $bump['price']]);
            } elseif ((float) $bump['price'] > 0) {
                $fee = new \WC_Order_Item_Fee();
                $fee->set_name((string) $bump['name']);
                $fee->set_amount((float) $bump['price']);
                $fee->set_total((float) $bump['price']);
                $fee->set_tax_status('none');
                $order->add_item($fee);
            }
            }

            $shipping = (float) ($row['shipping'] ?? 0);
            $ship_item = new \WC_Order_Item_Shipping();
            // A WooCommerce zone rate keeps its own name and id; otherwise it is the page's delivery charge.
            $rate_id = (string) ($rate['id'] ?? '');
            $ship_item->set_method_title((string) ($rate['label'] ?? '') !== '' ? (string) $rate['label'] : __('Delivery', 'bepari'));
            $ship_item->set_method_id($rate_id !== '' ? (string) strtok($rate_id, ':') : 'bepari_delivery');
            if ($rate_id !== '' && str_contains($rate_id, ':')) {
                $ship_item->set_instance_id((string) substr($rate_id, strpos($rate_id, ':') + 1));
            }
            $ship_item->set_total($shipping);
            $order->add_item($ship_item);

            if ($tier > 0) {
                $saving = new \WC_Order_Item_Fee();
                $saving->set_name(__('Quantity discount', 'bepari'));
                $saving->set_amount(-$tier);
                $saving->set_total(-$tier);
                $saving->set_tax_status('none');
                $order->add_item($saving);
            }
            if ($prepaid > 0) {
                $early = new \WC_Order_Item_Fee();
                $early->set_name(__('Prepaid discount', 'bepari'));
                $early->set_amount(-$prepaid);
                $early->set_total(-$prepaid);
                $early->set_tax_status('none');
                $order->add_item($early);
            }

            $address = self::address($row);
            $order->set_address($address, 'billing');
            $order->set_address($address, 'shipping');

            $order->set_currency('BDT');
            $order->set_payment_method($method === 'cod' ? 'cod' : 'bepari_' . $method);
            $order->set_payment_method_title(self::method_title($method));
            if (($row['trx_id'] ?? '') !== '') {
                $order->set_transaction_id((string) $row['trx_id']);
            }

            $order->update_meta_data('_bepari_order_id', (int) $row['id']);
            $order->update_meta_data('_bepari_order_number', (string) $row['order_number']);
            $order->update_meta_data('_bepari_page_id', (int) $row['page_id']);
            $order->update_meta_data('_bepari_risk', (string) $row['risk']);
            $order->update_meta_data('_bepari_otp_verified', (int) $row['otp_verified']);
            $order->update_meta_data('_bepari_variant', (string) $row['variant']);
            $order->update_meta_data('_bepari_attribution', (string) ($row['attribution'] ?? ''));
            // The page's own order-form fields, with their labels.
            $extra = json_decode((string) ($row['extra'] ?? ''), true);
            if (is_array($extra) && $extra !== []) {
                $order->update_meta_data('_bepari_extra', $extra);
                $order->add_order_note(implode("\n", array_map(static fn($item) => $item['label'] . ': ' . $item['value'], $extra)));
            }

            $order->calculate_totals(false);
            if ($coupon !== '') {
                // WooCommerce checks the coupon again on the real order (usage, dates, emails).
                $applied = $order->apply_coupon($coupon);
                if (is_wp_error($applied)) {
                    return new \WP_Error('bepari_coupon_invalid', wp_strip_all_tags($applied->get_error_message()));
                }
                $order->calculate_totals(false);
            }
            // Stays "pending payment" until the gateway has run; finalize() then sets the real
            // status and transaction id, so nothing announces an order that may still fail.
            $order->set_status('pending');
            $order->add_order_note(sprintf(
                /* translators: %s: Bepari order number. */
                __('Placed on a Bepari landing page. Order %s.', 'bepari'),
                (string) $row['order_number']
            ));
            $order->save();

            // Hold the stock now, whatever the status, so two buyers cannot take the last unit.
            wc_reduce_stock_levels($order->get_id());

            return [
                'id' => $order->get_id(),
                'discount' => round((float) $order->get_discount_total(), 2),
                'total' => round((float) $order->get_total(), 2),
            ];
        } catch (\Throwable $error) {
            return new \WP_Error('bepari_wc_order_failed', $error->getMessage());
        } finally {
            self::unmute_emails();
            self::$syncing = false;
        }
    }

    /**
     * After the gateway succeeded and the Bepari order is saved: give the WooCommerce
     * order its real status and the payment's transaction id.
     *
     * @param array<string, mixed> $row Final Bepari order row.
     */
    public static function finalize(array $row): void {
        $wc_id = (int) ($row['wc_order_id'] ?? 0);
        $order = $wc_id > 0 && WcProduct::active() ? wc_get_order($wc_id) : null;
        if (!$order) {
            return;
        }
        self::$syncing = true;
        self::mute_emails();
        try {
            $trx = (string) ($row['trx_id'] ?? '');
            if ($trx !== '' && $order->get_transaction_id() !== $trx) {
                $order->set_transaction_id($trx);
            }
            $target = self::wc_status_for((string) ($row['status'] ?? 'pending'));
            if ($order->get_status() !== $target) {
                $order->set_status($target);
            }
            $advance = (float) ($row['advance'] ?? 0);
            if ($advance > 0 && $order->get_meta('_bepari_advance') === '') {
                $order->update_meta_data('_bepari_advance', $advance);
                $order->update_meta_data('_bepari_advance_method', (string) ($row['advance_method'] ?? ''));
                $order->add_order_note(sprintf(
                    /* translators: 1: amount, 2: wallet name, 3: transaction id, 4: amount the courier collects. */
                    __('Advance %1$s by %2$s, transaction %3$s. The courier collects %4$s.', 'bepari'),
                    wc_price($advance),
                    self::method_title((string) ($row['advance_method'] ?? '')),
                    $trx,
                    wc_price((float) ($row['collect_amount'] ?? 0))
                ));
            }
            $order->save();
        } finally {
            self::unmute_emails();
            self::$syncing = false;
        }
    }

    /**
     * Add one line to a WooCommerce order after it was placed (the offer after the
     * order): a store product, or a fee line for a written one. WooCommerce works out
     * the new total and holds the stock for the new line.
     *
     * @return float|null The order's new total, or null when the order is gone.
     */
    public static function add_line(int $wc_id, int $product_id, string $name, float $price): ?float {
        $order = $wc_id > 0 && WcProduct::active() ? wc_get_order($wc_id) : null;
        if (!$order) {
            return null;
        }
        self::$syncing = true;
        self::mute_emails();
        try {
            $product = $product_id > 0 ? wc_get_product($product_id) : null;
            if ($product) {
                $order->add_product($product, 1, ['subtotal' => $price, 'total' => $price]);
            } else {
                $fee = new \WC_Order_Item_Fee();
                $fee->set_name($name);
                $fee->set_amount($price);
                $fee->set_total($price);
                $fee->set_tax_status('none');
                $order->add_item($fee);
            }
            $order->calculate_totals(false);
            $order->add_order_note(sprintf(
                /* translators: 1: product name, 2: price. */
                __('The buyer added %1$s (%2$s) after the order.', 'bepari'),
                $name,
                wc_price($price)
            ));
            $order->save();
            // Only the new line's stock: lines already counted are skipped.
            wc_reduce_stock_levels($order->get_id());
            return round((float) $order->get_total(), 2);
        } finally {
            self::unmute_emails();
            self::$syncing = false;
        }
    }

    /**
     * The checkout failed after the WooCommerce order was made: cancel it (WooCommerce
     * gives the held stock back). Does nothing if a rollback already removed it.
     */
    public static function discard(int $wc_id, string $reason): void {
        $order = $wc_id > 0 && WcProduct::active() ? wc_get_order($wc_id) : null;
        if (!$order || $order->get_status() === 'cancelled') {
            return;
        }
        self::$syncing = true;
        // The buyer never had this order, so no email about it, whatever the store setting.
        self::mute_emails(true);
        try {
            $order->update_status('cancelled', 'Bepari: ' . $reason);
            // Give the held stock back. Safe to call twice: it only restores items
            // still marked as reduced.
            wc_increase_stock_levels($order->get_id());
        } finally {
            self::unmute_emails();
            self::$syncing = false;
        }
    }

    /**
     * Bepari changed status → move the WooCommerce order.
     */
    public static function push(int $id, string $old, string $new): void {
        if (self::$syncing) {
            return;
        }
        $row = Repository::find($id);
        $wc_id = (int) ($row['wc_order_id'] ?? 0);
        if ($wc_id <= 0) {
            return;
        }
        $order = wc_get_order($wc_id);
        if (!$order) {
            return;
        }
        $target = self::wc_status_for($new);
        if ($order->get_status() === $target) {
            return;
        }
        self::$syncing = true;
        self::mute_emails();
        try {
            /**
             * Fires before the WooCommerce order follows a Bepari status change.
             * A store can copy the courier and tracking code onto the order here.
             *
             * @param \WC_Order            $order WooCommerce order.
             * @param array<string, mixed> $row   Bepari order row.
             * @param string               $new   New Bepari status.
             */
            do_action('bepari_wc_before_push', $order, $row, $new);
            $trx = (string) ($row['trx_id'] ?? '');
            if ($trx !== '' && $order->get_transaction_id() !== $trx) {
                $order->set_transaction_id($trx);
            }
            $order->update_status($target, sprintf('Bepari: %s → %s. ', $old, $new));
            if ($new === 'paid' && !$order->get_date_paid()) {
                $order->set_date_paid(time());
                $order->save();
            }
            // Stock comes back for every order that will not ship. Calling it again is safe.
            if (in_array($new, ['returned', 'fake', 'cancelled'], true)) {
                wc_increase_stock_levels($order->get_id());
            }
        } finally {
            self::unmute_emails();
            self::$syncing = false;
        }
    }

    /**
     * WooCommerce changed status → move the Bepari order.
     *
     * @param \WC_Order $order
     */
    public static function pull(int $wc_id, string $from, string $to, $order): void {
        if (self::$syncing || !$order instanceof \WC_Order) {
            return;
        }
        $bepari_id = (int) $order->get_meta('_bepari_order_id');
        if ($bepari_id <= 0) {
            return;
        }
        $row = Repository::find($bepari_id);
        if (!$row) {
            return;
        }
        $target = self::bepari_status_for($to, (string) $row['status']);
        if ($target === '' || $target === $row['status']) {
            return;
        }
        self::$syncing = true;
        try {
            // Completing in WooCommerce means the parcel arrived. Bepari only allows
            // … → confirmed → shipped → delivered, so walk the missing steps quietly
            // (no SMS for each), then make the delivered change as usual.
            if ($target === 'delivered') {
                $steps = match ((string) $row['status']) {
                    'pending', 'no_answer', 'awaiting_payment' => ['confirmed', 'shipped'],
                    'confirmed', 'paid' => ['shipped'],
                    default => [],
                };
                foreach ($steps as $step) {
                    Repository::update($bepari_id, ['status' => $step], false, 'wc');
                }
                if ($steps !== []) {
                    Repository::add_note($bepari_id, sprintf('Completed in WooCommerce: %s → %s → delivered', (string) $row['status'], implode(' → ', $steps)));
                }
            }
            Repository::update($bepari_id, ['status' => $target], true, 'wc');
        } finally {
            self::$syncing = false;
        }
    }

    /**
     * Link for the Bepari order screen.
     */
    public static function edit_url(int $wc_id): string {
        if ($wc_id <= 0 || !WcProduct::active()) {
            return '';
        }
        $order = wc_get_order($wc_id);
        return $order ? html_entity_decode($order->get_edit_order_url()) : '';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function address(array $row): array {
        $name = trim((string) $row['customer_name']);
        $parts = explode(' ', $name, 2);
        $district = (string) ($row['district_name'] ?? '');
        $upazila = (string) ($row['upazila_name'] ?? '');
        return [
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? '',
            'company' => '',
            'address_1' => (string) ($row['address'] ?? ''),
            'address_2' => $upazila,
            'city' => $district !== '' ? $district : $upazila,
            'state' => \Bepari\Region\WcStates::code((string) ($row['district_id'] ?? '')),
            'postcode' => '',
            'country' => 'BD',
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
        ];
    }

    private static function method_title(string $method): string {
        return match ($method) {
            'cod' => __('Cash on delivery', 'bepari'),
            'manual_bkash' => 'bKash',
            'manual_nagad' => 'Nagad',
            'sslcommerz' => 'SSLCommerz',
            default => $method,
        };
    }
}
