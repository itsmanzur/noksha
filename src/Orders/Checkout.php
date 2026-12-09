<?php
/**
 * Validates a public order and starts the chosen gateway.
 *
 * @package Bepari
 */

namespace Bepari\Orders;

use Bepari\Analytics\Capi;
use Bepari\Analytics\Tracker;
use Bepari\Catalog\WcCoupon;
use Bepari\Catalog\WcProduct;
use Bepari\Fraud\Blacklist;
use Bepari\I18n\Catalog;
use Bepari\Leads\Repository as Leads;
use Bepari\Notify\Otp;
use Bepari\Orders\Advance;
use Bepari\Orders\Prepaid;
use Bepari\Notify\Sms;
use Bepari\Pages\PostType;
use Bepari\Pages\Renderer;
use Bepari\Pages\Repository as Pages;
use Bepari\Payments\Manager;
use Bepari\Payments\WalletVerifier;
use Bepari\Support\RateLimit;
use Bepari\Region\Geo;
use Bepari\Region\Phone;
use Bepari\Shipping\WcRates;

final class Checkout {
    public function place(array $input) {
        $lang = 'en';
        if (RateLimit::hit('checkout')) {
            return $this->error('rate', $lang, 429);
        }
        if (!empty($input['company_website'])) {
            return $this->error('invalid_payment', $lang, 400);
        }
        if (!\Bepari\Support\PublicNonce::verify((string) ($input['nonce'] ?? ''))) {
            return $this->error('nonce', $lang, 403);
        }

        $page_id = (int) ($input['page_id'] ?? 0);
        $post = get_post($page_id);
        if (!$post || $post->post_type !== PostType::TYPE || $post->post_status !== 'publish') {
            return $this->error('page_closed', $lang, 409);
        }
        $doc = Pages::document($page_id);
        $lang = $doc['language'];
        $fields = $doc['checkout']['fields'];

        // Columns are varchar(191); a longer value would make the insert fail. Names also go into SMS.
        $name = trim(bepari_clip(sanitize_text_field((string) ($input['name'] ?? '')), 100));
        if ($name === '') {
            return $this->error('invalid_name', $lang, 400);
        }
        $phone = Phone::normalize((string) ($input['phone'] ?? ''));
        if (Phone::error($phone)) {
            return $this->error('invalid_phone', $lang, 400);
        }
        if (Blacklist::has($phone)) {
            return $this->error('invalid_phone', $lang, 403);
        }
        $limits = RateLimit::limits();
        if (RateLimit::hit_phone('phone_checkout', $phone, (int) $limits['phone_checkout'])) {
            return $this->error('rate', $lang, 429);
        }

        $email = sanitize_email(bepari_clip((string) ($input['email'] ?? ''), 190));
        if (!empty($fields['email']['enabled']) && !empty($fields['email']['required']) && $email === '') {
            return $this->error('invalid_email', $lang, 400);
        }
        if ($email !== '' && !is_email($email)) {
            return $this->error('invalid_email', $lang, 400);
        }

        $geo = [
            'division_id' => '',
            'division_name' => '',
            'district_id' => '',
            'district_name' => '',
            'upazila_id' => '',
            'upazila_name' => '',
        ];
        $needs_geo = !empty($fields['division']['enabled']) || !empty($fields['district']['enabled']);
        if ($needs_geo) {
            $resolved = Geo::resolve(
                sanitize_text_field((string) ($input['division_id'] ?? '')),
                sanitize_text_field((string) ($input['district_id'] ?? '')),
                sanitize_text_field((string) ($input['upazila_id'] ?? '')),
                !empty($fields['upazila']['enabled']) && !empty($fields['upazila']['required'])
            );
            if ($resolved === null) {
                return $this->error('invalid_geo', $lang, 400);
            }
            $geo = $resolved;
        }

        $address = bepari_clip(sanitize_textarea_field((string) ($input['address'] ?? '')), 1000);
        if (!empty($fields['address']['enabled']) && !empty($fields['address']['required']) && $address === '') {
            return $this->error('invalid_address', $lang, 400);
        }
        $note = !empty($fields['note']['enabled'])
            ? bepari_clip(sanitize_textarea_field((string) ($input['note'] ?? '')), 1000)
            : '';

        // Fields the page owner added: checked against the page's settings, kept with their labels.
        $extra = [];
        $custom_input = is_array($input['custom'] ?? null) ? $input['custom'] : [];
        foreach ((array) ($doc['checkout']['customFields'] ?? []) as $custom) {
            $raw = (string) ($custom_input[$custom['id']] ?? '');
            $value = $custom['type'] === 'textarea' ? sanitize_textarea_field($raw) : sanitize_text_field($raw);
            if ($custom['type'] === 'select' && $value !== '' && !in_array($value, (array) $custom['options'], true)) {
                $value = '';
            }
            if ($custom['type'] === 'date' && $value !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $value = '';
            }
            if (!empty($custom['required']) && $value === '') {
                return new \WP_Error('bepari_required_field', sprintf(Catalog::line($lang, 'field_required'), $custom['label']), [
                    'status' => 400,
                    'field' => 'custom[' . $custom['id'] . ']',
                ]);
            }
            if ($value !== '') {
                $extra[] = ['label' => (string) $custom['label'], 'value' => bepari_clip($value, 500)];
            }
        }

        $method = sanitize_key((string) ($input['payment_method'] ?? ''));
        $available = (new Manager())->available($doc['checkout']['payments']);
        if (!in_array($method, $available, true)) {
            return $this->error('invalid_payment', $lang, 400);
        }
        $gateway = (new Manager())->get($method);
        if ($gateway === null) {
            return $this->error('invalid_payment', $lang, 400);
        }

        $qty = (int) ($input['qty'] ?? 1);
        $qty = max(1, min(Cart::MAX_QTY, $qty));

        // WooCommerce offers: price, name and stock come from the product now,
        // never from what the browser sent.
        $requested_variation = max(0, (int) ($input['variation_id'] ?? 0));
        $doc['offer'] = WcProduct::apply($doc['offer'], $requested_variation);
        $multi = Cart::is_multi($doc['offer']);
        if (!$multi && WcProduct::is_wc_offer($doc['offer'])) {
            $wc = $doc['offer']['wc'];
            if (empty($wc['available'])) {
                return $this->error('out_of_stock', $lang, 409);
            }
            if ($requested_variation > 0 && (int) $doc['offer']['variationId'] !== $requested_variation) {
                return $this->error('out_of_stock', $lang, 409);
            }
            $limit = WcProduct::max_qty($doc['offer']);
            if ($limit !== null && $qty > $limit) {
                return $this->error('stock_limit', $lang, 409);
            }
        }

        $price = round((float) $doc['offer']['price'], 2);
        $shipping = self::shipping_for(
            $doc['offer'],
            (string) ($geo['district_id'] ?? ''),
            (string) ($geo['upazila_id'] ?? '')
        );
        $chosen_bumps = Pricing::chosen_bumps($doc['offer'], $input);
        $want_bump = $chosen_bumps !== [];
        $bump_price = round(array_sum(array_column($chosen_bumps, 'price')), 2);
        $bump_indexes = array_column($chosen_bumps, 'index');

        // Several products: the buyer's picks, priced from the store now.
        if ($multi) {
            $cart = Cart::from_input($doc['offer'], $input['items'] ?? [], $chosen_bumps);
            if ($cart['problem'] !== '') {
                return $this->error($cart['problem'], $lang, $cart['problem'] === 'choose_product' ? 400 : 409);
            }
            $doc['offer']['cart'] = $cart['lines'];
            $qty = Cart::pieces($cart['lines']);
        }
        $lines = Cart::lines($doc['offer'], $qty);
        $lines_total = Cart::total($lines);

        // A coupon is checked by WooCommerce before anything is saved.
        $coupon_code = '';
        if (WcCoupon::enabled_for($doc) && !empty($input['coupon'])) {
            $checked = WcCoupon::preview($doc['offer'], $qty, $bump_indexes, (string) $input['coupon']);
            if (is_wp_error($checked)) {
                return $this->coupon_error($checked, $lang);
            }
            $coupon_code = $checked['code'];
        }

        // The page may come from a cache and show an old price. Never charge a price
        // the buyer did not see: send the new one back and let them confirm.
        $expected = isset($input['expected_price']) ? round((float) $input['expected_price'], 2) : 0.0;
        $expected_bump = isset($input['expected_bumps_total'])
            ? round((float) $input['expected_bumps_total'], 2)
            : (isset($input['expected_bump_price']) ? round((float) $input['expected_bump_price'], 2) : 0.0);
        $expected_items = isset($input['expected_items_total']) ? round((float) $input['expected_items_total'], 2) : 0.0;
        if (($multi && $expected_items > 0 && abs($expected_items - $lines_total) > 0.009)
            || (!$multi && $expected > 0 && abs($expected - $price) > 0.009)
            || ($want_bump && $expected_bump > 0 && abs($expected_bump - $bump_price) > 0.009)) {
            return new \WP_Error('bepari_price_changed', Catalog::line($lang, 'price_changed'), [
                'status' => 409,
                'price' => $price,
                'bump_price' => $bump_price,
                'bump_prices' => self::bump_prices($doc['offer']),
                'item_prices' => $multi ? (object) array_column($doc['offer']['items'], 'price', 'buyId') : null,
            ]);
        }
        // Quantity discount from the page's steps. A cached page may show old steps;
        // like the price, a different amount is sent back for the buyer to confirm.
        $tier = Pricing::tier_discount($doc['offer'], $qty, $lines_total);
        if (isset($input['expected_tier_discount']) && abs(round((float) $input['expected_tier_discount'], 2) - $tier) > 0.009) {
            return new \WP_Error('bepari_price_changed', Catalog::line($lang, 'price_changed'), [
                'status' => 409,
                'price' => $price,
                'bump_price' => $bump_price,
                'tiers' => $doc['offer']['tiers'] ?? [],
            ]);
        }
        // Delivery from the store's WooCommerce zones, when the page asks for it.
        $ship_rate = [];
        $ship_source = WcRates::source($doc['offer']);
        if ($ship_source !== WcRates::SOURCE_BEPARI && ($geo['district_id'] ?? '') !== '') {
            $coupon_discount = ($coupon_code !== '' && isset($checked) && is_array($checked)) ? (float) $checked['discount'] : 0.0;
            $quote = WcRates::quote($doc['offer'], $qty, $chosen_bumps, (string) $geo['district_id'], (string) $geo['district_name'], (string) $geo['upazila_name'], $tier + $coupon_discount, $coupon_code);
            if ($quote !== null) {
                $shipping = $quote['cost'];
                $ship_rate = $quote;
            } elseif ($ship_source === WcRates::SOURCE_WC) {
                return $this->error('no_delivery', $lang, 400);
            }
        }
        // The delivery area the buyer picked, when the page asks them to.
        $areas = Cart::areas($doc['offer'], $lang);
        $picked = '';
        if ($areas !== []) {
            $picked = sanitize_key((string) ($input['shipping_zone'] ?? ''));
            $area = array_column($areas, null, 'id')[$picked] ?? null;
            if ($area === null) {
                return $this->error('choose_delivery', $lang, 400);
            }
            $shipping = $area['price'];
            $ship_rate = ['label' => $area['label']];
            $extra[] = ['label' => Catalog::line($lang, 'delivery_area'), 'value' => $area['label']];
        }
        // Free delivery above the amount the page promises, counted on the goods after discounts.
        $free_over = round((float) ($doc['offer']['freeShippingOver'] ?? 0), 2);
        if ($free_over > 0 && round($lines_total + $bump_price - $tier, 2) >= $free_over) {
            $shipping = 0.0;
        }
        // A page that showed another delivery charge (old cache, or the charge was still loading).
        if (isset($input['expected_shipping']) && $input['expected_shipping'] !== '' && abs(round((float) $input['expected_shipping'], 2) - $shipping) > 0.009) {
            return new \WP_Error('bepari_price_changed', Catalog::line($lang, 'shipping_changed'), [
                'status' => 409,
                'price' => $price,
                'shipping' => $shipping,
            ]);
        }
        $subtotal = round($lines_total + $bump_price, 2);
        $total = round($subtotal - $tier + $shipping, 2);
        // Paying everything now (bKash, Nagad, online) takes the page's discount off the products.
        $prepaid = Prepaid::amount($doc['checkout'], $method, round($subtotal - $tier, 2));
        if (isset($input['expected_prepaid']) && abs(round((float) $input['expected_prepaid'], 2) - $prepaid) > 0.009) {
            return new \WP_Error('bepari_price_changed', Catalog::line($lang, 'price_changed'), [
                'status' => 409,
                'price' => $price,
                'prepaid' => $prepaid,
            ]);
        }
        $total = round($total - $prepaid, 2);
        $event_id = self::event_id((string) ($input['event_id'] ?? ''), $number = Repository::next_number());
        $attribution = self::attribution($input);
        $variant = self::variant((string) ($input['variant'] ?? ''));

        $since = wp_date('Y-m-d H:i:s', current_time('timestamp') - 7 * DAY_IN_SECONDS);
        $repeat = Repository::phone_count($phone, $since);
        $risk = ($repeat >= 2 || \Bepari\Fraud\History::risky($phone)) ? 'review' : 'ok';
        $fraud = Blacklist::score($phone, $risk);
        if ($fraud['blocked']) {
            return $this->error('invalid_phone', $lang, 403);
        }
        $otp_verified = 0;
        if (Otp::required($risk)) {
            if (!Otp::verify($phone, (string) ($input['otp_code'] ?? ''))) {
                return new \WP_Error('bepari_otp_required', Catalog::line($lang, 'otp_required'), [
                    'status' => 403,
                    'otp_required' => true,
                ]);
            }
            $otp_verified = 1;
        }
        $session = $this->session((string) ($input['session_id'] ?? ''));

        // An advance on cash on delivery: sent by bKash or Nagad now, the rest to the courier.
        $advance = $method === 'cod'
            ? Advance::amount($doc['checkout'], $shipping, $total, (string) $geo['district_id'], $picked, $risk)
            : 0.0;
        $advance_method = '';
        $advance_trx = '';
        if ($advance > 0) {
            $wallets = Advance::wallets();
            $advance_method = sanitize_key((string) ($input['advance_method'] ?? ''));
            if (!in_array($advance_method, $wallets, true)) {
                $advance_method = $wallets[0];
            }
            $advance_trx = strtoupper((string) preg_replace('/\s+/', '', (string) ($input['advance_trx'] ?? '')));
            $shown = isset($input['expected_advance']) ? round((float) $input['expected_advance'], 2) : 0.0;
            // Not shown yet (a risky buyer), shown with another amount, or no transaction id:
            // send the amount back for the buyer to pay first.
            if (!preg_match('/^[A-Z0-9]{6,40}$/', $advance_trx) || abs($shown - $advance) > 0.009) {
                return new \WP_Error('bepari_advance_required', sprintf(Catalog::line($lang, 'advance_required'), Renderer::money($advance, $lang)), [
                    'status' => 402,
                    'advance' => $advance,
                    'field' => 'advance_trx',
                ]);
            }
            if (Repository::trx_exists($advance_trx)) {
                return new \WP_Error('bepari_trx_required', Catalog::line($lang, 'trx_required'), ['status' => 400, 'field' => 'advance_trx']);
            }
        }

        // Validate wallet TrxID before insert so bad attempts do not create junk rows.
        $trx_pre = '';
        if (in_array($method, ['manual_bkash', 'manual_nagad'], true)) {
            $trx_pre = strtoupper((string) preg_replace('/\s+/', '', (string) ($input['trx_id'] ?? '')));
            if (!preg_match('/^[A-Z0-9]{6,40}$/', $trx_pre)) {
                return $this->error('trx_required', $lang, 400);
            }
            if (Repository::trx_exists($trx_pre)) {
                return $this->error('trx_required', $lang, 400);
            }
        }

        $is_wc = WcProduct::is_wc_offer($doc['offer']);
        $items = [];
        foreach ($lines as $line) {
            $items[] = [
                'name' => $line['name'] !== '' ? $line['name'] : $post->post_title,
                'qty' => $line['qty'],
                'price' => $line['price'],
                'product_id' => $is_wc ? $line['productId'] : 0,
                'variation_id' => $is_wc ? $line['variationId'] : 0,
            ];
        }
        $product_name = Cart::title($lines);
        $product_name = $product_name !== '' ? $product_name : $post->post_title;
        foreach ($chosen_bumps as $chosen) {
            $items[] = [
                'name' => $chosen['name'],
                'qty' => 1,
                'price' => $chosen['price'],
                'product_id' => $chosen['productId'],
                'variation_id' => 0,
            ];
        }

        global $wpdb;
        $wpdb->query('START TRANSACTION');
        $id = Repository::insert([
            'page_id' => $page_id,
            'order_number' => $number,
            'status' => 'pending',
            'customer_name' => $name,
            'phone' => $phone,
            'email' => $email,
            'division_id' => $geo['division_id'],
            'division_name' => $geo['division_name'],
            'district_id' => $geo['district_id'],
            'district_name' => $geo['district_name'],
            'upazila_id' => $geo['upazila_id'],
            'upazila_name' => $geo['upazila_name'],
            'address' => $address,
            'payment_method' => $method,
            'currency' => 'BDT',
            'subtotal' => $subtotal,
            'shipping' => $shipping,
            'discount' => round($tier + $prepaid, 2),
            'total' => $total,
            // The courier collects what is left after the advance.
            'collect_amount' => round($total - $advance, 2),
            'advance' => $advance,
            'advance_method' => $advance_method,
            'cod_settled' => 0,
            'qty' => $qty,
            'risk' => $risk,
            'trx_id' => $advance_trx,
            'trx_verified' => 0,
            'otp_verified' => $otp_verified,
            'variant' => $variant,
            'attribution' => wp_json_encode($attribution),
            'event_id' => $event_id,
            'customer_note' => $note,
            'extra' => $extra !== [] ? (string) wp_json_encode($extra) : '',
            'session_id' => $session,
            'language' => $lang,
        ], $items);

        if ($id <= 0) {
            $wpdb->query('ROLLBACK');
            return $this->error('page_closed', $lang, 500);
        }

        $order = Repository::find($id);
        if (!$order) {
            $wpdb->query('ROLLBACK');
            return $this->error('page_closed', $lang, 500);
        }
        $order['product_name'] = $product_name;

        // WooCommerce product: create the real WC order (items, totals, stock) now,
        // inside the same transaction, so a failure leaves nothing behind.
        if ($is_wc) {
            $created = WcBridge::create(
                $order,
                $doc['offer'],
                $qty,
                $chosen_bumps,
                $method,
                $coupon_code,
                $tier,
                $ship_rate,
                $prepaid
            );
            if (is_wp_error($created)) {
                $wpdb->query('ROLLBACK');
                return $created->get_error_code() === 'bepari_coupon_invalid'
                    ? $this->coupon_error($created, $lang)
                    : $this->error('out_of_stock', $lang, 409);
            }
            // WooCommerce worked out the discount and the total; the Bepari row follows it.
            $total = (float) $created['total'];
            Repository::update($id, [
                'wc_order_id' => $created['id'],
                'discount' => round($created['discount'] + $tier + $prepaid, 2),
                'coupon' => $coupon_code,
                'total' => $total,
                'collect_amount' => max(0.0, round($total - $advance, 2)),
            ], false);
            $order = Repository::find($id) ?: $order;
            $order['product_name'] = $product_name;
        }

        // Network gateways: commit insert first so row locks are not held during HTTP.
        $network_gateway = ($method === 'sslcommerz');
        if ($network_gateway) {
            $wpdb->query('COMMIT');
        }

        try {
            $result = $gateway->start($order, $input);
        } catch (\Throwable $e) {
            // Never leave a committed order dangling as "pending" when the gateway blows up.
            if ($network_gateway) {
                Repository::update($id, ['status' => 'cancelled'], true, 'sslcommerz');
                Repository::add_note($id, 'Gateway exception: ' . bepari_clip($e->getMessage(), 300));
            } else {
                $wpdb->query('ROLLBACK');
                // Normally the rollback removed it; cancel it if WooCommerce kept it.
                WcBridge::discard((int) ($order['wc_order_id'] ?? 0), 'checkout failed');
            }
            return $this->error('payment_failed', $lang, 500);
        }
        // Cash on delivery with an advance waits for the advance.
        if ($advance > 0 && empty($result['error'])) {
            $result['status'] = 'awaiting_payment';
            $result['transaction_id'] = $advance_trx;
        }

        Repository::add_payment([
            'order_id' => $id,
            'gateway' => $method,
            'amount' => $total,
            'status' => $result['payment_status'] ?? 'failed',
            'transaction_id' => $result['transaction_id'] ?? '',
            'gateway_ref' => isset($result['gateway_ref']) ? bepari_clip((string) $result['gateway_ref'], 191) : '',
            'raw_response' => isset($result['raw_response']) ? bepari_clip((string) $result['raw_response'], 20000) : '',
        ]);

        if ($advance > 0) {
            Repository::add_payment([
                'order_id' => $id,
                'gateway' => $advance_method,
                'amount' => $advance,
                'status' => 'pending',
                'transaction_id' => $advance_trx,
            ]);
        }

        if ($network_gateway) {
            if (!empty($result['error'])) {
                Repository::update($id, ['status' => 'cancelled'], true, 'sslcommerz');
                Repository::add_note($id, 'Gateway failed: ' . (string) $result['error']);
                return $this->error((string) $result['error'], $lang, 422);
            }
            Repository::update($id, [
                'status' => $result['status'],
                'trx_id' => $result['transaction_id'] ?? '',
            ], true, 'sslcommerz');
        } else {
            if (!empty($result['error'])) {
                $wpdb->query('ROLLBACK');
                WcBridge::discard((int) ($order['wc_order_id'] ?? 0), 'checkout failed');
                return $this->error((string) $result['error'], $lang, 422);
            }
            Repository::update($id, [
                'status' => $result['status'],
                'trx_id' => $result['transaction_id'] ?? '',
            ]);
            $wpdb->query('COMMIT');
        }
        if ($is_wc) {
            // The order is final now: give the WooCommerce order its status and transaction id.
            WcBridge::finalize(Repository::find($id) ?: $order);
        }
        if ($advance > 0 || in_array($method, ['manual_bkash', 'manual_nagad'], true)) {
            WalletVerifier::maybe_auto_verify($id);
        }
        Tracker::record($page_id, 'order_placed', $session, $variant);
        Tracker::ensure($page_id, 'checkout_start', $session, $variant);
        $order = Repository::find($id) ?: $order;
        if ($method !== 'sslcommerz') {
            // At the order, or later (confirmed, delivered) from the status change.
            Capi::maybe_purchase($order, $doc['offer']);
        }
        Leads::mark_converted($page_id, $phone, $id);
        if (($order['status'] ?? '') !== 'cancelled') {
            Sms::order_placed($order);
        }
        $onboarding = \Bepari\Options::onboarding();
        if (empty($onboarding['test_order'])) {
            \Bepari\Options::update_onboarding(['test_order' => true]);
        }
        $thanks = \Bepari\Front\Confirmation::url($order);

        $payload = [
            'ok' => true,
            'orderNumber' => $order['order_number'],
            'status' => $order['status'],
            'redirect' => $result['redirect'] ?? '',
            'thanksUrl' => $thanks,
            'eventId' => $order['event_id'],
            'value' => (float) $order['total'],
            'currency' => 'BDT',
            'heading' => Catalog::line($lang, 'thank_you'),
            'message' => Catalog::line($lang, 'thank_you_text'),
            'key' => Renderer::order_key($order),
        ];
        // The same ids as ViewContent and InitiateCheckout, so the ad platform joins them up.
        $content_id = \Bepari\Analytics\ContentId::for_offer($doc['offer'], $page_id);
        // Do not fire Purchase before an external payment redirect completes,
        // nor when the store counts a sale only once the order is confirmed or delivered.
        if (empty($result['redirect']) && Capi::browser_purchase()) {
            $contents = \Bepari\Analytics\ContentId::contents(Repository::items($id), $page_id);
            $payload['purchase'] = [
                'value' => (float) $order['total'],
                'currency' => 'BDT',
                'event_id' => $order['event_id'],
                'order_number' => $order['order_number'],
                'content_name' => $product_name,
                'content_ids' => $multi ? array_column($contents, 'id') : [$content_id],
                'num_items' => (int) $order['qty'],
                'contents' => $contents,
            ];
        }
        return $payload;
    }

    public static function shipping_for(array $offer, string $district_id, string $upazila_id = ''): float {
        $default = round((float) ($offer['shippingDefault'] ?? $offer['shippingOutside'] ?? $offer['shipping'] ?? 0), 2);
        $zones = is_array($offer['shippingZones'] ?? null) ? $offer['shippingZones'] : [];
        if ($zones !== []) {
            foreach ($zones as $zone) {
                if (!is_array($zone)) {
                    continue;
                }
                $upazilas = array_map('strval', (array) ($zone['upazilaIds'] ?? []));
                if ($upazila_id !== '' && in_array($upazila_id, $upazilas, true)) {
                    return round((float) ($zone['price'] ?? $default), 2);
                }
            }
            foreach ($zones as $zone) {
                if (!is_array($zone)) {
                    continue;
                }
                $districts = array_map('strval', (array) ($zone['districtIds'] ?? []));
                if ($district_id !== '' && in_array($district_id, $districts, true)) {
                    return round((float) ($zone['price'] ?? $default), 2);
                }
            }
            // Catch-all zone with empty district/upazila lists (e.g. outside Dhaka).
            foreach ($zones as $zone) {
                if (!is_array($zone)) {
                    continue;
                }
                $districts = (array) ($zone['districtIds'] ?? []);
                $upazilas = (array) ($zone['upazilaIds'] ?? []);
                if ($districts === [] && $upazilas === []) {
                    return round((float) ($zone['price'] ?? $default), 2);
                }
            }
            return $default;
        }
        $outside = round((float) ($offer['shippingOutside'] ?? $offer['shipping'] ?? 0), 2);
        $inside = round((float) ($offer['shippingInside'] ?? $outside), 2);
        return $district_id === '47' ? $inside : $outside;
    }

    private static function attribution(array $input): array {
        $keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'ttclid', 'gclid', 'fbp', 'fbc'];
        $out = [];
        $source = is_array($input['attribution'] ?? null) ? $input['attribution'] : $input;
        foreach ($keys as $key) {
            $value = sanitize_text_field((string) ($source[$key] ?? ''));
            if ($value !== '') {
                $out[$key] = bepari_clip($value, 191);
            }
        }
        // Customer IP and browser, kept so server-side events (Meta CAPI) can match the buyer.
        $ip = \Bepari\Support\RateLimit::client_ip();
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $out['cip'] = $ip;
        }
        $agent = sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
        if ($agent !== '') {
            $out['cua'] = bepari_clip($agent, 300);
        }
        return $out;
    }

    private static function event_id(string $incoming, string $order_number): string {
        $incoming = preg_replace('/[^A-Za-z0-9_-]/', '', $incoming) ?? '';
        if (strlen($incoming) >= 8 && strlen($incoming) <= 64) {
            return $incoming;
        }
        return 'bpr_' . preg_replace('/[^A-Za-z0-9]/', '', $order_number);
    }

    private static function variant(string $value): string {
        $value = strtolower($value);
        return in_array($value, ['a', 'b'], true) ? $value : '';
    }

    /**
     * Each add-on's current price, by index, for a page that showed old ones.
     *
     * @return list<float>
     */
    private static function bump_prices(array $offer): array {
        $list = is_array($offer['bumps'] ?? null) ? $offer['bumps'] : [];
        return array_map(static fn($bump) => round((float) ($bump['price'] ?? 0), 2), $list);
    }

    /**
     * A coupon that cannot be used. WooCommerce's own reason is shown when it gave one.
     */
    private function coupon_error(\WP_Error $error, string $lang): \WP_Error {
        $message = $error->get_error_message();
        return new \WP_Error('bepari_coupon_invalid', $message !== '' ? $message : Catalog::line($lang, 'coupon_invalid'), ['status' => 400]);
    }

    private function error(string $code, string $lang, int $status): \WP_Error {
        return new \WP_Error('bepari_' . $code, Catalog::line($lang, $code), ['status' => $status]);
    }

    private function session(string $value): string {
        $value = preg_replace('/[^A-Za-z0-9_-]/', '', $value) ?? '';
        if (strlen($value) < 8 || strlen($value) > 64) {
            return '';
        }
        return $value;
    }
}
