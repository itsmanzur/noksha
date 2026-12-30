<?php
/**
 * One-shot checks against a running WordPress. Not part of the public plugin.
 */

if (!defined('ABSPATH')) {
    fwrite(STDERR, "Run with wp eval-file\n");
    exit(1);
}

use Bepari\Brand\Tokens;
use Bepari\Catalog\WcSuggest;
use Bepari\Front\CachePurge;
use Bepari\Support\PublicNonce;
use Bepari\Options;
use Bepari\Orders\Checkout;
use Bepari\Orders\Pricing;
use Bepari\Region\WcStates;
use Bepari\Shipping\WcRates;
use Bepari\Orders\Repository as Orders;
use Bepari\Pages\Renderer;
use Bepari\Pages\Repository as Pages;

// The checks reuse a few phone numbers and are run again and again, so the
// per-phone and per-IP checkout limits must not turn a rerun into a failure.
add_filter('bepari_rate_limits', static function (array $limits): array {
    $limits['checkout'] = 100000;
    $limits['phone_checkout'] = 100000;
    return $limits;
});

$GLOBALS['bepari_fail'] = 0;
function check(bool $ok, string $message): void {
    if ($ok) {
        echo "ok  {$message}\n";
        return;
    }
    $GLOBALS['bepari_fail']++;
    echo "FAIL {$message}\n";
}

$id = Pages::create('single', 'en', 'Smoke mustard');
check(!is_wp_error($id), 'create page');
Pages::update($id, ['status' => 'publish', 'title' => 'Smoke mustard']);
$payload = Pages::payload($id);
check(!is_wp_error($payload) && $payload['status'] === 'publish', 'publish page');
check(count($payload['sections']) >= 5, 'template sections');

// ---- Opening a page in the editor takes one request ----
$open_admin = get_users(['role' => 'administrator', 'number' => 1])[0] ?? null;
$open_before = get_current_user_id();
if ($open_admin) {
    wp_set_current_user($open_admin->ID);
}
$open_res = rest_do_request(new WP_REST_Request('GET', '/bepari/v1/pages/' . $id . '/editor'));
$open_data = $open_res->get_data();
check($open_res->get_status() === 200 && (int) ($open_data['page']['id'] ?? 0) === $id, 'the editor opens a page in one request');
check(is_array($open_data['library'] ?? null) && is_array($open_data['settings'] ?? null) && is_array($open_data['reach'] ?? null), 'it brings the library, the settings and the scroll report');
$open_preview = new WP_REST_Request('POST', '/bepari/v1/preview');
$open_preview->set_header('content-type', 'application/json');
$open_preview->set_body((string) wp_json_encode($open_data['page'] ?? []));
// WordPress prints a stylesheet or script tag once per run, so only the first render here has them.
$open_tags = static fn(string $html): string => (string) preg_replace(["/<link rel='stylesheet'[^>]*>\\s*/", '/<script[^>]*\\ssrc=[^>]*><\\/script>\\s*/'], '', $html);
check(is_string($open_data['html'] ?? null) && str_contains($open_data['html'], 'bepari-landing-js') && $open_tags($open_data['html']) === $open_tags((string) (rest_do_request($open_preview)->get_data()['html'] ?? '')), 'and the same first preview the editor would ask for');
check(rest_do_request(new WP_REST_Request('GET', '/bepari/v1/pages/999999999/editor'))->get_status() === 404, 'a missing page is not opened');
wp_set_current_user(0);
check(in_array(rest_do_request(new WP_REST_Request('GET', '/bepari/v1/pages/' . $id . '/editor'))->get_status(), [401, 403], true), 'a visitor cannot open it');
wp_set_current_user($open_before);

$checkout = new Checkout();
$bad = $checkout->place([
    'nonce' => PublicNonce::create(),
    'page_id' => $id,
    'name' => 'Test',
    'phone' => '01700000000',
    'division_id' => '6',
    'district_id' => '47',
    'upazila_id' => 'thana-dhanmondi',
    'address' => 'Road 4',
    'payment_method' => 'cod',
    'qty' => 1,
    'session_id' => 'smokesession1',
]);
check(is_wp_error($bad) && $bad->get_error_code() === 'bepari_invalid_phone', 'reject patterned phone');

$order = $checkout->place([
    'nonce' => PublicNonce::create(),
    'page_id' => $id,
    'name' => 'Nasrin',
    'phone' => '01712345678',
    'division_id' => '6',
    'district_id' => '47',
    'upazila_id' => 'thana-dhanmondi',
    'address' => 'Road 4, Dhanmondi',
    'payment_method' => 'cod',
    'qty' => 2,
    'session_id' => 'smokesession1',
]);
check(is_array($order) && $order['status'] === 'pending', 'cod order waits for the confirmation call');
check(is_array($order) && is_string($order['orderNumber']) && str_starts_with($order['orderNumber'], 'BP-'), 'order number');
if (is_array($order)) {
    $row = Orders::find_by_number($order['orderNumber']);
    check($row && (float) $row['total'] === 1020.0, 'total is price x qty + shipping');
    check($row && $row['district_name'] === 'Dhaka', 'district stored');
}

Options::update_settings([
    'sandbox' => true,
    'default_language' => 'en',
    'pixels' => ['meta' => '123', 'ga4' => 'G-TEST123', 'tiktok' => ''],
    'gateways' => [
        'cod' => ['enabled' => true],
        'manual_bkash' => ['enabled' => true, 'number' => '01711111111', 'instructions' => 'Send and share TrxID'],
        'manual_nagad' => ['enabled' => true, 'number' => '', 'instructions' => ''],
        'sslcommerz' => ['enabled' => true],
    ],
    'sslcommerz_store_id' => '',
]);

$doc = Pages::document($id);
$doc['checkout']['payments'][] = 'sslcommerz';
Pages::update($id, $doc);
$ssl = $checkout->place([
    'nonce' => PublicNonce::create(),
    'page_id' => $id,
    'name' => 'Imran',
    'phone' => '01812345678',
    'division_id' => '6',
    'district_id' => '47',
    'address' => 'House 2',
    'payment_method' => 'sslcommerz',
    'qty' => 1,
    'session_id' => 'smokesession2',
]);
check(is_wp_error($ssl) && $ssl->get_error_code() === 'bepari_invalid_payment', 'ssl without credentials is not offered ' . (is_wp_error($ssl) ? $ssl->get_error_code() : 'not-error'));

$wallet = $checkout->place([
    'nonce' => PublicNonce::create(),
    'page_id' => $id,
    'name' => 'Rupa',
    'phone' => '01612345678',
    'division_id' => '1',
    'district_id' => '8',
    'upazila_id' => '',
    'address' => 'Halishahar',
    'payment_method' => 'manual_bkash',
    'trx_id' => 'SMK' . strtoupper(wp_generate_password(8, false, false)), // TrxIDs are unique, so a rerun needs a fresh one.
    'qty' => 1,
    'session_id' => 'smokesession3',
]);
check(is_array($wallet) && $wallet['status'] === 'awaiting_payment', 'manual bkash waits for trx ' . (is_wp_error($wallet) ? $wallet->get_error_code() . ' ' . $wallet->get_error_message() : ''));
if (is_array($wallet)) {
    $row = Orders::find_by_number($wallet['orderNumber']);
    Orders::update((int) $row['id'], ['status' => 'paid', 'trx_verified' => 1]);
    $row = Orders::find((int) $row['id']);
    check($row['status'] === 'paid' && (int) $row['trx_verified'] === 1, 'trx can be marked received');
}

// A visitor who types a phone and leaves is kept as a lead.
$lead_req = new WP_REST_Request('POST', '/bepari/v1/leads/capture');
$lead_req->set_header('content-type', 'application/json');
$lead_req->set_body(wp_json_encode(['nonce' => PublicNonce::create(), 'page_id' => $id, 'phone' => '01712340099', 'session_id' => 'smokelead1', 'name' => 'Lead']));
$lead_res = rest_do_request($lead_req);
check($lead_res->get_status() === 200 && !empty($lead_res->get_data()['ok']), 'lead capture answers (it used to fail on a missing method)');

$tokens = Tokens::save([
    'preset' => 'custom',
    'color' => ['brand' => '#112233'],
    'font' => ['sans' => 'system-ui, "Noto Sans Bengali", sans-serif'],
    'radius' => '16px',
]);
check($tokens['color']['brand'] === '#112233' && $tokens['color']['canvas'] === '#F6F4EF', 'token override keeps the ink canvas');
check(str_contains(Tokens::css($tokens), '--bepari-color-brand:#112233'), 'css variables');

$report = Bepari\Analytics\Tracker::report(7);
check($report['funnel']['orders'] >= 1, 'analytics counts orders');

$html = Bepari\Pages\Renderer::article_for_post($id);
check(str_contains($html, 'Smoke mustard') || str_contains($html, 'Pure mustard oil'), 'renderer prints the page');
check(str_contains($html, 'data-geo="division"'), 'checkout renders address fields');

// ---- WooCommerce products on a landing page ----
// ---- Money, courier words, return addresses and the clock ----
(static function () use ($id): void {
    global $wpdb;
    $zone = [get_option('timezone_string'), get_option('gmt_offset')];
    $heard = get_option('bepari_courier_hooks');
    update_option('timezone_string', 'Asia/Dhaka');
    $settings = static function ($value) {
        $value['gateways']['manual_bkash'] = ['enabled' => true, 'number' => '01711000000', 'auto_verify' => true];
        $value['sms']['enabled'] = true;
        $value['sms']['events']['abandoned']['enabled'] = true;
        $value['sms']['reminder_delay'] = 60;
        return $value;
    };
    $secrets = static fn ($value) => ['sslcommerz_store_id' => 's', 'sslcommerz_store_passwd' => 'p', 'bkash_app_key' => 'k', 'bkash_app_secret' => 'k',
        'bkash_username' => 'k', 'bkash_password' => 'k', 'sms_api_key' => 'k', 'courier_webhook_secret' => 'hook'] + (array) $value;
    $answer = [];
    $asked = [];
    $http = static function ($pre, $args, $url) use (&$answer, &$asked) {
        $asked[] = ['url' => $url, 'body' => $args['body'] ?? null];
        return ['response' => ['code' => 200, 'message' => 'OK'], 'headers' => [], 'cookies' => [], 'body' => wp_json_encode($answer + ['id_token' => 't', 'response_code' => 202])];
    };
    add_filter('option_bepari_settings', $settings);
    add_filter('option_bepari_secrets', $secrets);
    add_filter('pre_http_request', $http, 10, 3);

    $made = [];
    $make = static function (string $method, string $status, array $more = []) use (&$made, $id): array {
        $number = Orders::next_number();
        $row = Orders::insert($more + ['page_id' => $id, 'order_number' => $number, 'status' => $status, 'customer_name' => 'Money check', 'phone' => '01799' . wp_rand(100000, 999999),
            'payment_method' => $method, 'currency' => 'BDT', 'subtotal' => 1000, 'total' => 1000, 'collect_amount' => 1000, 'qty' => 1, 'risk' => 'ok', 'language' => 'en'],
            ['name' => 'Mustard', 'qty' => 1, 'price' => 1000]);
        Orders::add_payment(['order_id' => $row, 'gateway' => $method, 'amount' => 1000, 'status' => 'pending']);
        $made[] = $row;
        return Orders::find($row);
    };
    $collect = static fn (array $order): float => (float) Orders::find((int) $order['id'])['collect_amount'];
    $status = static fn (array $order): string => (string) Orders::find((int) $order['id'])['status'];
    $offer = static fn (array $order) => Orders::update((int) $order['id'], ['total' => 1200, 'collect_amount' => 1200]);
    $gateway = new Bepari\Payments\SslCommerzGateway();
    $valid = static fn (array $order): array => ['status' => 'VALID', 'tran_id' => $order['order_number'], 'currency_type' => 'BDT', 'currency_amount' => '1000.00'];
    $request = static function (array $params): WP_REST_Request {
        $request = new WP_REST_Request('POST', '/bepari/v1/x');
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        return $request;
    };

    $ssl = $make('sslcommerz', 'pending');
    $answer = $valid($ssl);
    check($gateway->handle_ipn($request(['tran_id' => $ssl['order_number'], 'val_id' => 'V1'])) === 200 && $status($ssl) === 'paid' && $collect($ssl) === 0.0, 'paid online: the courier collects nothing');
    Orders::update((int) $ssl['id'], ['status' => 'confirmed']);
    $offer($ssl);
    Orders::update((int) $ssl['id'], ['collect_amount' => 200]);
    $gateway->handle_ipn($request(['tran_id' => $ssl['order_number'], 'val_id' => 'V1']));
    check($status($ssl) === 'confirmed' && $collect($ssl) === 200.0, 'the same payment reported again changes nothing');

    $wallet = $make('manual_bkash', 'awaiting_payment', ['trx_id' => 'SMOKE' . wp_rand(10000, 99999)]);
    $offer($wallet);
    $answer = ['transactionStatus' => 'Completed', 'amount' => '1000'];
    $verified = Bepari\Payments\WalletVerifier::verify_order((int) $wallet['id']);
    check(!empty($verified['verified']) && $status($wallet) === 'paid' && $collect($wallet) === 200.0, 'bKash checked after a later offer: only the offer is left to collect');

    $before = get_current_user_id();
    $admin = get_users(['role' => 'administrator', 'number' => 1])[0] ?? null;
    wp_set_current_user($admin ? $admin->ID : 0);
    foreach ([[[], [], 0.0, 'nothing'], [['collect_amount' => 300], [], 300.0, 'the amount the shop saved'], [[], ['collect_amount' => 150], 150.0, 'the amount the shop typed']] as [$saved, $typed, $left, $what]) {
        $hand = $make('manual_bkash', 'awaiting_payment', $saved + ['trx_id' => 'SMOKE' . wp_rand(100000, 999999)]);
        $call = new WP_REST_Request('POST', '/bepari/v1/orders/' . $hand['id'] . '/confirm-trx');
        $call->set_header('content-type', 'application/json');
        $call->set_body((string) wp_json_encode((object) $typed));
        $done = rest_do_request($call);
        check($done->get_status() === 200 && $status($hand) === 'paid' && $collect($hand) === $left, '"payment received" leaves the courier ' . $what);
    }
    wp_set_current_user($before);
    $cod = $make('cod', 'confirmed');
    Orders::update((int) $cod['id'], ['status' => 'paid']);
    check($collect($cod) === 1000.0, 'cash on delivery keeps its amount');

    // Turning the plugin off and on.
    Orders::update((int) $wallet['id'], ['collect_amount' => 0]);
    $old = $make('sslcommerz', 'paid', ['trx_verified' => 1]);
    Bepari\Activator::activate();
    check($collect($wallet) === 0.0 && $collect($ssl) === 200.0 && $collect($cod) === 1000.0, 'activating again keeps what is left to collect');
    check($collect($old) === 0.0, 'an order paid online before the fix is put right');

    // Return addresses.
    $answer = [];
    $cash = $make('cod', 'pending');
    $gateway->handle_return($request(['tran_id' => $cash['order_number'], 'result' => 'cancel']));
    check($status($cash) === 'pending', 'a made-up cancel address does not touch a cash order');
    $card = $make('sslcommerz', 'pending');
    $gateway->handle_return($request(['tran_id' => $card['order_number'], 'result' => 'cancel']));
    $gateway->handle_return($request(['tran_id' => $card['order_number'], 'result' => 'cancel', 'bpr_sig' => 'guess']));
    $gateway->handle_return($request(['tran_id' => $ssl['order_number'], 'result' => 'fail']));
    check($status($card) === 'pending' && Orders::payment((int) $ssl['id'])['status'] === 'paid', 'nor an online one, nor a payment already made');
    $asked = [];
    $answer = ['status' => 'SUCCESS', 'GatewayPageURL' => 'https://example.com/pay'];
    $gateway->start($card + ['product_name' => 'Mustard'], []);
    parse_str((string) wp_parse_url((string) ($asked[0]['body']['cancel_url'] ?? ''), PHP_URL_QUERY), $query);
    $gateway->handle_return($request(['tran_id' => $card['order_number']] + $query));
    check($status($card) === 'cancelled', 'the buyer\'s own cancel button still works');

    // Courier words.
    $parcel = $make('cod', 'shipped', ['courier' => 'pathao', 'consignment_id' => 'SMOKE' . wp_rand(100000, 999999)]);
    $hook = static function (string $word) use ($parcel, $request, $status): string {
        $call = $request(['consignment_id' => $parcel['consignment_id'], 'order_status' => $word]);
        $call->set_header('x-bepari-webhook-secret', 'hook');
        Bepari\Shipping\Webhooks::handle('pathao', $call);
        return $status($parcel);
    };
    check($hook('Delivery Failed') === 'shipped' && $hook('out_for_delivery') === 'shipped' && $hook('Delivered') === 'delivered', 'only a real delivery finishes the order');

    // Each courier's own way in, in its own words.
    $hooks = Bepari\Shipping\Webhooks::setup();
    $knock = static function (string $courier, array $body, array $headers = [], string $token = ''): WP_REST_Response {
        $call = new WP_REST_Request('POST', '/bepari/v1/webhooks/' . $courier);
        $call->set_header('content-type', 'application/json');
        $call->set_body((string) wp_json_encode($body));
        foreach ($headers as $name => $value) {
            $call->set_header($name, $value);
        }
        if ($token !== '') {
            $call->set_query_params(['token' => $token]);
        }
        return rest_do_request($call);
    };
    parse_str((string) wp_parse_url($hooks['redx']['url'], PHP_URL_QUERY), $redx_query);
    $sf = $make('cod', 'shipped', ['courier' => 'steadfast', 'consignment_id' => 'SF' . wp_rand(100000, 999999), 'courier_status' => 'in_review']);
    $sf_body = ['notification_type' => 'delivery_status', 'consignment_id' => $sf['consignment_id'], 'invoice' => $sf['order_number'], 'status' => 'Delivered', 'cod_amount' => 100];
    check($knock('steadfast', $sf_body)->get_status() === 403 && $knock('steadfast', $sf_body, ['authorization' => 'Bearer wrong'])->get_status() === 403
        && $knock('steadfast', $sf_body, ['authorization' => 'Bearer ' . $hooks['pathao']['key']])->get_status() === 403 && $status($sf) === 'shipped', 'a made-up courier update, or one with another courier\'s key, changes nothing');
    $sf_ok = ['authorization' => 'Bearer ' . $hooks['steadfast']['key']];
    $knock('steadfast', ['notification_type' => 'tracking_update', 'consignment_id' => $sf['consignment_id'], 'tracking_message' => 'Delivered to the hub'], $sf_ok);
    check($status($sf) === 'shipped' && Orders::find((int) $sf['id'])['courier_status'] === 'in_review', 'a Steadfast tracking message is no delivery');
    check($knock('steadfast', $sf_body, $sf_ok)->get_status() === 200 && $status($sf) === 'delivered', 'Steadfast delivers with its Bearer token');
    $pt = $make('cod', 'shipped', ['courier' => 'pathao', 'consignment_id' => 'PT' . wp_rand(100000, 999999)]);
    $pt_ok = ['x-pathao-signature' => $hooks['pathao']['key']];
    $pt_hello = $knock('pathao', ['event' => 'webhook_integration'], $pt_ok);
    check($pt_hello->get_status() === 202 && ($pt_hello->get_headers()['X-Pathao-Merchant-Webhook-Integration-Secret'] ?? '') !== '', 'Pathao\'s own test of the address is answered as it asks');
    check($knock('pathao', ['event' => 'order.returned', 'consignment_id' => $pt['consignment_id'], 'merchant_order_id' => $pt['order_number']], $pt_ok)->get_status() === 202 && $status($pt) === 'returned', 'Pathao returns with its signature');
    $rx = $make('cod', 'shipped', ['courier' => 'redx', 'consignment_id' => 'RX' . wp_rand(100000, 999999)]);
    $rx_body = ['tracking_number' => $rx['consignment_id'], 'timestamp' => 'now', 'status' => 'delivered', 'message_en' => 'Parcel delivered', 'invoice_number' => $rx['order_number']];
    check($knock('redx', $rx_body)->get_status() === 403 && $knock('redx', $rx_body, [], (string) $redx_query['token'])->get_status() === 200 && $status($rx) === 'delivered', 'RedX delivers with the key in its address');
    $own = $make('cod', 'shipped', ['courier' => 'own_smoke1', 'tracking_code' => $rx['consignment_id'] . 'X']);
    $knock('redx', ['tracking_number' => $own['tracking_code'], 'invoice_number' => $own['order_number'], 'status' => 'delivered'], [], (string) $redx_query['token']);
    check($status($own) === 'shipped', 'one courier\'s news never touches an order sent with another');
    check(Bepari\Shipping\Webhooks::seen('redx')['ok'] > 0 && Bepari\Shipping\Webhooks::seen('redx')['refused'] > 0, 'the settings screen can say when each was heard from');

    // The clock: a lead waits its hour, and "today" is today, also in Dhaka.
    $leads = Bepari\Leads\Repository::table();
    $phones = [];
    $lead = static function (int $minutes) use ($wpdb, $leads, $id, &$phones): string {
        $phone = '01798' . wp_rand(100000, 999999);
        $session = 'smoke' . wp_generate_password(10, false, false);
        $wpdb->insert(Bepari\Analytics\Tracker::table(), ['page_id' => $id, 'session_id' => $session, 'event_name' => 'page_view', 'created_at' => wp_date('Y-m-d H:i:s', time() - ($minutes + 2) * MINUTE_IN_SECONDS)]);
        $when = wp_date('Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS);
        $wpdb->insert($leads, ['page_id' => $id, 'phone' => $phone, 'name' => 'Clock', 'session_id' => $session, 'created_at' => $when, 'updated_at' => $when]);
        return $phones[] = $phone;
    };
    $early = $lead(5);
    $due = $lead(70);
    Bepari\Leads\Reminders::run();
    $asked_at = static fn (string $phone) => $wpdb->get_var($wpdb->prepare('SELECT reminded_at FROM %i WHERE phone = %s', $leads, $phone));
    check($asked_at($early) === null && $asked_at($due) !== null, 'the reminder waits its hour, whatever the time zone');
    $today = Bepari\Analytics\Tracker::report(1)['today'];
    check((int) $today['orders'] > 0, 'an order placed now counts for today');
    // Six hours before midnight in Dhaka the old sum was already in tomorrow; a zone far ahead shows it at any hour.
    $hour = (int) gmdate('G');
    update_option('timezone_string', '');
    update_option('gmt_offset', $hour >= 12 ? 23 - $hour : 13);
    $late = $make('cod', 'pending');
    check((int) Bepari\Analytics\Tracker::report(1)['today']['orders'] > 0, 'also late in the evening');

    foreach ($made as $row) {
        foreach ([Orders::table() => 'id', Orders::items_table() => 'order_id', Orders::payments_table() => 'order_id', Orders::notes_table() => 'order_id'] as $table => $column) {
            $wpdb->delete($table, [$column => $row]);
        }
    }
    foreach ($phones as $phone) {
        $wpdb->delete($leads, ['phone' => $phone]);
    }
    Bepari\Support\Failures::clear();
    remove_filter('option_bepari_settings', $settings);
    remove_filter('option_bepari_secrets', $secrets);
    remove_filter('pre_http_request', $http, 10);
    update_option('timezone_string', $zone[0]);
    $heard === false ? delete_option('bepari_courier_hooks') : update_option('bepari_courier_hooks', $heard, false);
    update_option('gmt_offset', $zone[1]);
})();

if (Bepari\Catalog\WcProduct::active()) {
    $simple = new WC_Product_Simple();
    $simple->set_name('Smoke WC simple');
    $simple->set_regular_price('900');
    $simple->set_sale_price('750');
    $simple->set_manage_stock(true);
    $simple->set_stock_quantity(3);
    $simple->set_status('publish');
    $simple_id = $simple->save();

    $wc_page = Pages::create('single', 'en', 'Smoke WC page');
    $offer = Pages::payload($wc_page)['offer'];
    $offer['source'] = 'woocommerce';
    $offer['productId'] = $simple_id;
    $offer['price'] = 1; // A price sent by the browser must never win.
    Pages::update($wc_page, ['status' => 'publish', 'offer' => $offer]);
    $live = Pages::payload($wc_page)['offer'];
    check($live['source'] === 'woocommerce' && (float) $live['price'] === 750.0, 'wc offer reads the live sale price');
    check((float) $live['compareAt'] === 900.0 && $live['productName'] === 'Smoke WC simple', 'wc offer reads compare price and name');
    $stored = get_post_meta($wc_page, '_bepari_offer', true);
    check(is_array($stored) && (int) $stored['productId'] === $simple_id && !isset($stored['wc']), 'only the id is stored on the page');

    $base = [
        'nonce' => PublicNonce::create(),
        'page_id' => $wc_page,
        'name' => 'Rafi',
        'phone' => '01812345678',
        'division_id' => '6',
        'district_id' => '47',
        'upazila_id' => 'thana-dhanmondi',
        'address' => 'Road 9',
        'payment_method' => 'cod',
        'session_id' => 'smokesession2',
    ];
    $too_many = $checkout->place($base + ['qty' => 5]);
    check(is_wp_error($too_many) && $too_many->get_error_code() === 'bepari_stock_limit', 'qty above stock is refused');

    $placed = $checkout->place($base + ['qty' => 2]);
    check(is_array($placed), 'wc order placed');
    if (is_array($placed)) {
        $row = Orders::find_by_number($placed['orderNumber']);
        check($row && (float) $row['subtotal'] === 1500.0, 'order uses the live price, not the browser price');

        $wc_id = (int) ($row['wc_order_id'] ?? 0);
        $wo = $wc_id > 0 ? wc_get_order($wc_id) : null;
        check($wo instanceof WC_Order, 'a real WooCommerce order is created');
        if ($wo instanceof WC_Order) {
            check($wo->get_status() === 'on-hold', 'an unconfirmed COD order waits "on-hold" in WooCommerce');
            // Bepari → WooCommerce: confirming after the call moves the WC order on.
            Orders::update((int) $row['id'], ['status' => 'confirmed']);
            $wo = wc_get_order($wc_id);
            check($wo->get_status() === 'processing', 'confirmed COD order is "processing" in WooCommerce');
            check((float) $wo->get_total() === (float) $row['total'], 'WC order total matches the Bepari total');
            check((int) $wo->get_meta('_bepari_order_id') === (int) $row['id'], 'WC order carries the Bepari order id');
            $item = array_values($wo->get_items())[0] ?? null;
            check($item && $item->get_product_id() === $simple_id && $item->get_quantity() === 2, 'WC order has the product line');
            check($wo->get_billing_phone() === '01812345678' && $wo->get_billing_country() === 'BD', 'WC order carries the customer');
            check((int) wc_get_product($simple_id)->get_stock_quantity() === 1, 'stock is reduced by the order');

            // Bepari → WooCommerce: cancelling gives the stock back.
            Orders::update((int) $row['id'], ['status' => 'cancelled']);
            $wo = wc_get_order($wc_id);
            check($wo->get_status() === 'cancelled', 'cancelling in Bepari cancels the WC order');
            check((int) wc_get_product($simple_id)->get_stock_quantity() === 3, 'cancelling restores stock');
        }

        // A store product as the order bump rides on the same WooCommerce order.
        $addon = new WC_Product_Simple();
        $addon->set_name('Smoke WC addon');
        $addon->set_regular_price('200');
        $addon->set_manage_stock(true);
        $addon->set_stock_quantity(5);
        $addon->set_status('publish');
        $addon_id = $addon->save();
        $offer = Pages::payload($wc_page)['offer'];
        $offer['bump'] = ['enabled' => true, 'source' => 'woocommerce', 'productId' => $addon_id, 'name' => 'ignored', 'price' => 1, 'checkedDefault' => false];
        Pages::update($wc_page, ['offer' => $offer]);
        $live_bump = Pages::payload($wc_page)['offer']['bump'];
        check($live_bump['enabled'] && (float) $live_bump['price'] === 200.0 && $live_bump['name'] === 'Smoke WC addon', 'wc bump reads the live name and price');

        $with_bump = $checkout->place(['phone' => '01512345678'] + $base + ['qty' => 1, 'bump' => 1]);
        check(is_array($with_bump), 'order with a wc bump placed');
        if (is_array($with_bump)) {
            $row3 = Orders::find_by_number($with_bump['orderNumber']);
            $wo3 = wc_get_order((int) $row3['wc_order_id']);
            check($wo3 instanceof WC_Order && count($wo3->get_items()) === 2, 'the bump is a second product line');
            check($wo3 instanceof WC_Order && (float) $wo3->get_total() === (float) $row3['total'], 'WC total includes the bump');
            check((float) $row3['subtotal'] === 950.0, 'bump uses the live price, not the browser price');
            check((int) wc_get_product($addon_id)->get_stock_quantity() === 4, 'bump stock is reduced');
        }
        // ---- Several add-ons: a store product and a custom one ----
        $legacy = Pages::payload($wc_page)['offer'];
        check(count($legacy['bumps']) === 1 && $legacy['bumps'][0]['productId'] === $addon_id, 'an older page with one add-on reads as a list of one');
        $many = Bepari\Pages\Sanitizer::offer(['source' => 'woocommerce', 'productId' => $simple_id, 'bumps' => [
            ['enabled' => true, 'name' => 'A', 'price' => 1], ['enabled' => true, 'name' => 'B', 'price' => 2],
            ['enabled' => true, 'name' => 'C', 'price' => 3], ['enabled' => true, 'name' => 'D', 'price' => 4],
        ]]);
        check(count($many['bumps']) === 3 && $many['bump']['name'] === 'A', 'at most three add-ons; "bump" is the first');
        $two = $legacy;
        $two['bumps'] = [
            ['enabled' => true, 'source' => 'woocommerce', 'productId' => $addon_id],
            ['enabled' => true, 'source' => 'custom', 'name' => 'Gift wrap', 'price' => 30],
        ];
        Pages::update($wc_page, ['offer' => $two]);
        Pages::forget_cached($wc_page);
        $two_html = Renderer::article_for_post($wc_page);
        check(substr_count($two_html, 'data-bump-index=') === 2 && str_contains($two_html, 'Gift wrap'), 'the page shows both add-ons');
        $simple->set_stock_quantity(10);
        $simple->save();
        $both_bumps = $checkout->place(['phone' => '01712340008'] + $base + ['qty' => 1, 'bumps' => [0, 1], 'expected_bumps_total' => 230]);
        check(is_array($both_bumps), 'order with two add-ons placed ' . (is_wp_error($both_bumps) ? $both_bumps->get_error_code() : ''));
        if (is_array($both_bumps)) {
            $bb_row = Orders::find_by_number($both_bumps['orderNumber']);
            $bb_wc = wc_get_order((int) $bb_row['wc_order_id']);
            $unit_now = (float) Pages::document($wc_page)['offer']['price'];
            check((float) $bb_row['subtotal'] === round($unit_now + 200 + 30, 2), 'subtotal = product + both add-ons');
            check(count(Orders::items((int) $bb_row['id'])) === 3, 'the Bepari order has three lines');
            check($bb_wc instanceof WC_Order && count($bb_wc->get_items()) === 2 && count($bb_wc->get_fees()) === 1, 'WooCommerce: the store add-on is a product line, the custom one a fee');
            check($bb_wc instanceof WC_Order && (float) $bb_wc->get_total() === (float) $bb_row['total'], 'the WooCommerce total matches');
            // Ad-platform ids: the product for the order, each line its own.
            check(($both_bumps['purchase']['content_ids'] ?? null) === [(string) $simple_id], 'Purchase uses the product id, like ViewContent');
            check(array_column($both_bumps['purchase']['contents'] ?? [], 'id') === [(string) $simple_id, (string) $addon_id, (string) $wc_page], 'each line has its own id (a custom add-on falls back to the page)');
        }
        $one_only = $checkout->place(['phone' => '01712340009'] + $base + ['qty' => 1, 'bumps' => [1]]);
        if (is_array($one_only)) {
            $oo_row = Orders::find_by_number($one_only['orderNumber']);
            check(count(Orders::items((int) $oo_row['id'])) === 2 && Orders::items((int) $oo_row['id'])[1]['name'] === 'Gift wrap', 'choosing only the second add-on adds only that one');
        } else {
            check(false, 'order with the second add-on placed');
        }
        $old_flag = $checkout->place(['phone' => '01712340010'] + $base + ['qty' => 1, 'bump' => 1]);
        check(is_array($old_flag) && count(Orders::items((int) Orders::find_by_number($old_flag['orderNumber'])['id'])) === 2, 'the older single "bump" flag still adds the first add-on');
        $stale_bumps = $checkout->place(['phone' => '01712340011'] + $base + ['qty' => 1, 'bumps' => [0, 1], 'expected_bumps_total' => 999]);
        check(is_wp_error($stale_bumps) && $stale_bumps->get_error_code() === 'bepari_price_changed' && count((array) ($stale_bumps->get_error_data()['bump_prices'] ?? [])) === 2, 'old add-on prices on the page are caught, with each current price');

        $addon->set_stock_quantity(0);
        $addon->set_stock_status('outofstock');
        $addon->save();
        // document() reads fresh; payload() is cached for the request.
        check(Pages::document($wc_page)['offer']['bump']['enabled'] === false, 'a sold-out wc bump is hidden');
        wp_delete_post($addon_id, true);

        // WooCommerce → Bepari.
        $second = $checkout->place(['phone' => '01612345678'] + $base + ['qty' => 1]);
        if (is_array($second)) {
            $row2 = Orders::find_by_number($second['orderNumber']);
            Orders::update((int) $row2['id'], ['status' => 'confirmed']);
            $wo2 = wc_get_order((int) $row2['wc_order_id']);
            $wo2->update_status('completed');
            $row2 = Orders::find((int) $row2['id']);
            check($row2['status'] === 'delivered', 'completing the WC order marks Bepari delivered');
        } else {
            check(false, 'second wc order placed');
        }
    }

    $simple->set_stock_quantity(0);
    $simple->set_stock_status('outofstock');
    $simple->save();
    $sold = $checkout->place(['phone' => '01912345678'] + $base + ['qty' => 1]);
    check(is_wp_error($sold) && $sold->get_error_code() === 'bepari_out_of_stock', 'out of stock product is refused');

    $variable = new WC_Product_Variable();
    $variable->set_name('Smoke WC variable');
    $attr = new WC_Product_Attribute();
    $attr->set_name('Size');
    $attr->set_options(['S', 'L']);
    $attr->set_visible(true);
    $attr->set_variation(true);
    $variable->set_attributes([$attr]);
    $variable->set_status('publish');
    $variable_id = $variable->save();
    $variation_ids = [];
    foreach (['S' => '500', 'L' => '650'] as $size => $amount) {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id($variable_id);
        $variation->set_attributes(['size' => $size]);
        $variation->set_regular_price($amount);
        $variation->set_status('publish');
        $variation_ids[$size] = $variation->save();
    }
    WC_Product_Variable::sync($variable_id);

    $resolved = Bepari\Catalog\WcProduct::apply(['source' => 'woocommerce', 'productId' => $variable_id], $variation_ids['L']);
    $agg = Bepari\Pages\Schema::product(['offer' => $resolved], '', '');
    check(is_array($agg) && $agg['offers']['@type'] === 'AggregateOffer' && $agg['offers']['lowPrice'] === '500.00' && $agg['offers']['highPrice'] === '650.00', 'a product with options gives a price range');
    check((float) $resolved['price'] === 650.0 && count($resolved['wc']['variations']) === 2, 'variable product resolves the chosen variation');
    $fallback = Bepari\Catalog\WcProduct::apply(['source' => 'woocommerce', 'productId' => $variable_id], 999999);
    check((int) $fallback['variationId'] !== 999999 && $fallback['wc']['available'], 'unknown variation falls back to a real one');
    $gone = Bepari\Catalog\WcProduct::apply(['source' => 'woocommerce', 'productId' => 99999999]);
    check($gone['wc']['available'] === false, 'deleted product is not orderable');
    $custom = Bepari\Catalog\WcProduct::apply(['source' => 'custom', 'price' => 10]);
    check(!isset($custom['wc']) && $custom['price'] === 10, 'custom offer passes through untouched');

    // ---- A stale page, page cache, sale countdown and an unavailable product ----
    $simple->set_manage_stock(true);
    $simple->set_stock_quantity(5);
    $simple->set_stock_status('instock');
    $simple->set_status('publish');
    $simple->save();

    $stale = $checkout->place(['phone' => '01712340001'] + $base + ['qty' => 1, 'expected_price' => 999]);
    $stale_data = is_wp_error($stale) ? (array) $stale->get_error_data() : [];
    check(is_wp_error($stale) && $stale->get_error_code() === 'bepari_price_changed' && (float) ($stale_data['price'] ?? 0) === 750.0, 'a stale page price is refused with the live price');
    $fresh = $checkout->place(['phone' => '01712340002'] + $base + ['qty' => 1, 'expected_price' => 750]);
    check(is_array($fresh), 'the price the buyer saw is accepted');

    $purged = [];
    add_action('bepari_page_cache_purged', static function ($page_id) use (&$purged) {
        $purged[] = (int) $page_id;
    });
    check(in_array($wc_page, CachePurge::pages_using($simple_id), true), 'the page is found from its product');
    $simple->set_sale_price('700');
    $simple->save();
    check(in_array($wc_page, $purged, true), 'changing the product clears the page cache');

    // ---- Suggestions, rating and the verified mark come from the product itself ----
    $material = new WC_Product_Attribute();
    $material->set_name('Material');
    $material->set_options(['Cotton']);
    $material->set_visible(true);
    $simple->set_attributes([$material]);
    $simple->set_short_description('A very comfortable shirt for daily wear.');
    $simple->set_description('<ul><li>Soft cotton</li><li>Machine washable</li></ul>');
    $simple->save();
    foreach ([
        ['Nasrin', 'Fits well and feels great.', 5, 1, true],
        ['Imran', 'Good shirt, quick delivery.', 4, 1, false],
        ['Rupa', 'Fine, nothing special.', 3, 1, false],
        ['Karim', 'Not approved yet.', 5, 0, false],
    ] as [$who, $said, $stars, $approved, $verified]) {
        $cid = wp_insert_comment(['comment_post_ID' => $simple_id, 'comment_author' => $who, 'comment_content' => $said, 'comment_type' => 'review', 'comment_approved' => $approved]);
        update_comment_meta($cid, 'rating', $stars);
        if ($verified) {
            update_comment_meta($cid, 'verified', 1);
        }
    }
    WC_Comments::clear_transients($simple_id);

    $suggest = WcSuggest::for_product($simple_id);
    check(!is_wp_error($suggest) && $suggest['hero']['subtitle'] === 'A very comfortable shirt for daily wear.', 'the short description becomes the subtitle suggestion');
    check(!is_wp_error($suggest) && in_array('Soft cotton', $suggest['info']['bullets'], true), 'list items become key points');
    check(!is_wp_error($suggest) && ($suggest['benefits'][0]['title'] ?? '') === 'Material' && ($suggest['benefits'][0]['text'] ?? '') === 'Cotton', 'attributes become benefits');
    check(!is_wp_error($suggest) && count($suggest['reviews']) === 2, 'only approved reviews of 4 stars or more are suggested');
    check(!is_wp_error($suggest) && $suggest['reviews'][0]['name'] === 'Nasrin' && $suggest['reviews'][0]['verified'] === true, 'a verified buyer comes first');
    check(is_wp_error(WcSuggest::for_product(99999999)), 'a missing product gives an error, not a guess');

    Pages::forget_cached($wc_page);
    $rated = Pages::document($wc_page)['offer']['wc']['rating'];
    check($rated['count'] === 3 || $rated['count'] === 2, 'the review count comes from the product (' . $rated['count'] . ')');
    $rated_html = Renderer::article_for_post($wc_page);
    check(str_contains($rated_html, 'bpr-rating'), 'the page shows the rating line');
    $verified_payload = Pages::payload($wc_page);
    foreach ($verified_payload['sections'] as $i => $section) {
        if ($section['type'] === 'reviews') {
            $verified_payload['sections'][$i]['props']['items'] = [['name' => 'Nasrin', 'text' => 'Fits well.', 'rating' => 5, 'verified' => true]];
        }
    }
    check(str_contains(Renderer::article($verified_payload, false), 'bpr-verified'), 'a verified review shows the verified buyer mark');
    $kept = Bepari\Pages\Sanitizer::document(['sections' => $verified_payload['sections']], Pages::document($wc_page))['sections'];
    $kept_review = null;
    foreach ($kept as $section) {
        if ($section['type'] === 'reviews') {
            $kept_review = $section['props']['items'][0] ?? null;
        }
    }
    check(is_array($kept_review) && $kept_review['verified'] === true, 'the verified mark survives saving');

    // ---- One content id for every ad event ----
    check(Bepari\Analytics\ContentId::for_ids(10, 5, 7) === '7' && Bepari\Analytics\ContentId::for_ids(10, 5) === '5' && Bepari\Analytics\ContentId::for_ids(10) === '10', 'content id: option, else product, else page');
    $sku_ids = static fn($value, $page, $product, $variation) => $product > 0 ? 'sku_' . ($variation ?: $product) : $value;
    add_filter('bepari_content_id', $sku_ids, 10, 4);
    check(Bepari\Analytics\ContentId::for_ids(10, 5, 7) === 'sku_7', 'a store can map content ids to its catalog');
    remove_filter('bepari_content_id', $sku_ids, 10);
    Pages::forget_cached($wc_page);
    $cfg = Renderer::script_config(Pages::payload($wc_page), false);
    check($cfg['contentId'] === (string) $simple_id, 'the page tells the browser the product id for its events');

    // ---- Product structured data (JSON-LD) ----
    Pages::forget_cached($wc_page);
    $seo_payload = Pages::payload($wc_page);
    $seo = Renderer::seo_tags($seo_payload);
    $ld = null;
    if (preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $seo['html'], $found)) {
        $ld = json_decode($found[1], true);
    }
    check(is_array($ld) && $ld['@type'] === 'Product' && $ld['name'] === 'Smoke WC simple', 'the page has Product data with the product name');
    check(is_array($ld) && $ld['offers']['@type'] === 'Offer' && $ld['offers']['priceCurrency'] === 'BDT' && (float) $ld['offers']['price'] === (float) $seo_payload['offer']['price'], 'the offer has the live price in BDT');
    check(is_array($ld) && $ld['offers']['availability'] === 'https://schema.org/' . (!empty($seo_payload['offer']['wc']['available']) ? 'InStock' : 'OutOfStock'), 'availability follows the stock');
    check(is_array($ld) && (int) ($ld['aggregateRating']['reviewCount'] ?? 0) === (int) $seo_payload['offer']['wc']['rating']['count'], 'the rating uses the real review count');
    check(str_contains($seo['html'], 'product:price:amount'), 'the price is in the link-preview tags');
    $no_ld = static fn() => null;
    add_filter('bepari_product_schema', $no_ld);
    check(!str_contains(Renderer::seo_tags($seo_payload)['html'], 'ld+json'), 'a filter can leave the Product data out');
    remove_filter('bepari_product_schema', $no_ld);
    $variable_ld = Bepari\Pages\Schema::product(['offer' => Bepari\Catalog\WcProduct::apply(['source' => 'woocommerce', 'productId' => 0] + Pages::document($wc_page)['offer'])], '', '');
    check($variable_ld === null || $variable_ld['@type'] === 'Product', 'a missing product never breaks the page head');

    $simple->set_date_on_sale_to(gmdate('Y-m-d', time() + 3 * DAY_IN_SECONDS));
    $simple->save();
    $sale_end = (string) Pages::document($wc_page)['offer']['wc']['saleEndsAt'];
    check($sale_end !== '', 'the WooCommerce sale end date is read');
    $fest = Pages::create('festival', 'en', 'Smoke festival');
    $fest_doc = Pages::payload($fest);
    $fest_offer = $fest_doc['offer'];
    $fest_offer['source'] = 'woocommerce';
    $fest_offer['productId'] = $simple_id;
    $fest_sections = $fest_doc['sections'];
    foreach ($fest_sections as $i => $section) {
        if ($section['type'] === 'countdown') {
            $fest_sections[$i]['props']['endsAt'] = '';
        }
    }
    Pages::update($fest, ['status' => 'publish', 'offer' => $fest_offer, 'sections' => $fest_sections]);
    $fest_html = Renderer::article_for_post($fest);
    check(str_contains($fest_html, 'data-ends="' . substr($sale_end, 0, 10)), 'the countdown follows the sale end date');
    wp_delete_post($fest, true);

    // ---- Live price and stock for a cached page; the low-stock line ----
    $live_res = rest_do_request(new WP_REST_Request('GET', '/bepari/v1/live'));
    check($live_res->get_status() === 404, 'live answers only for a published page');
    $live_req = new WP_REST_Request('GET', '/bepari/v1/live');
    $live_req->set_param('page_id', $wc_page);
    $live_res = rest_do_request($live_req);
    $live_data = $live_res->get_data();
    Pages::forget_cached($wc_page);
    $live_offer_now = Pages::document($wc_page)['offer'];
    check(($live_data['source'] ?? '') === 'woocommerce' && (float) $live_data['price'] === (float) $live_offer_now['price'], 'live gives the current price');
    check(($live_res->get_headers()['Cache-Control'] ?? '') === 'no-store, max-age=0', 'live is never cached');
    $live_stock = (int) wc_get_product($simple_id)->get_stock_quantity();
    check((int) $live_data['stock'] === $live_stock, 'live gives the current stock');

    $hint_offer = Pages::payload($wc_page)['offer'];
    $hint_offer['stockHint'] = true;
    $hint_offer['stockHintMax'] = 10;
    Pages::update($wc_page, ['offer' => $hint_offer]);
    Pages::forget_cached($wc_page);
    $hint_html = Renderer::article_for_post($wc_page);
    check(str_contains($hint_html, 'Only ' . $live_stock . ' left in stock'), 'the low-stock line shows the real stock (' . $live_stock . ')');
    $hint_offer['stockHintMax'] = max(1, $live_stock - 1);
    Pages::update($wc_page, ['offer' => $hint_offer]);
    Pages::forget_cached($wc_page);
    check(!str_contains(Renderer::article_for_post($wc_page), 'left in stock</p>'), 'the line stays hidden above the chosen number');

    // ---- Delivery from WooCommerce shipping zones (hybrid) ----
    $find_district = static function (string $name): array {
        foreach (Bepari\Region\Geo::data()['divisions'] as $division) {
            foreach ($division['districts'] as $district) {
                if ($district['en'] === $name) {
                    return ['division_id' => (string) $division['id'], 'district_id' => (string) $district['id']];
                }
            }
        }
        return [];
    };
    $all_codes = [];
    foreach (Bepari\Region\Geo::data()['divisions'] as $division) {
        foreach ($division['districts'] as $district) {
            $all_codes[] = WcStates::code((string) $district['id']);
        }
    }
    check(count(array_filter($all_codes)) === 64 && count(array_unique($all_codes)) === 64, 'all 64 districts have their own WooCommerce state code');
    check(WcStates::code('47') === 'BD-13', 'Dhaka is BD-13');

    $sylhet = $find_district('Sylhet');
    $rangpur = $find_district('Rangpur');
    $make_zone = static function (string $name, string $state, int $order): WC_Shipping_Zone {
        $zone = new WC_Shipping_Zone();
        $zone->set_zone_name($name);
        $zone->set_zone_order($order);
        $zone->add_location('BD:' . $state, 'state');
        $zone->save();
        return $zone;
    };
    $set_method = static function (WC_Shipping_Zone $zone, string $type, array $settings): void {
        $instance = $zone->add_shipping_method($type);
        update_option('woocommerce_' . $type . '_' . $instance . '_settings', $settings + ['enabled' => 'yes']);
    };
    // New zones sort after the site's own (WooCommerce has no negative order), so while these
    // checks run the site's zones are left out of matching. Nothing is changed in the database.
    $site_zone_ids = array_map(static fn($z) => (int) $z['id'], WC_Shipping_Zones::get_zones());
    $hide_site_zones = static function ($criteria) use ($site_zone_ids) {
        if ($site_zone_ids !== []) {
            $criteria[] = 'AND zones.zone_id NOT IN (' . implode(',', $site_zone_ids) . ')';
        }
        return $criteria;
    };
    add_filter('woocommerce_get_zone_criteria', $hide_site_zones);
    $zone_s = $make_zone('Smoke Sylhet', 'BD-60', 0);
    $set_method($zone_s, 'flat_rate', ['title' => 'Smoke flat', 'cost' => '90', 'tax_status' => 'none']);
    $set_method($zone_s, 'free_shipping', ['title' => 'Smoke free', 'requires' => 'min_amount', 'min_amount' => '3000', 'ignore_discounts' => 'no']);
    $zone_r = $make_zone('Smoke Rangpur', 'BD-55', 1);
    $set_method($zone_r, 'flat_rate', ['title' => 'Smoke per piece', 'cost' => '50 + 10 * [qty]', 'tax_status' => 'none']);
    $set_method($zone_r, 'local_pickup', ['title' => 'Smoke pickup', 'cost' => '0']);
    WC_Cache_Helper::invalidate_cache_group('shipping_zones');

    $simple->set_stock_quantity(20);
    $simple->save();
    Pages::forget_cached($wc_page);
    $ship_offer = Pages::document($wc_page)['offer'];
    $unit_price = (float) $ship_offer['price'];
    $q = WcRates::quote($ship_offer, 1, [], $sylhet['district_id'], 'Sylhet', '');
    check($q !== null && $q['cost'] === 90.0 && $q['label'] === 'Smoke flat', 'Sylhet zone: flat rate 90');
    $big = (int) ceil(3000 / max(1, $unit_price));
    $q_free = WcRates::quote($ship_offer, $big, [], $sylhet['district_id'], 'Sylhet', '');
    check($q_free !== null && $q_free['cost'] === 0.0, 'free shipping once the lines reach the minimum (' . $big . ' pieces)');
    $q_disc = WcRates::quote($ship_offer, $big, [], $sylhet['district_id'], 'Sylhet', '', $big * $unit_price);
    check($q_disc !== null && $q_disc['cost'] === 90.0, 'discounts count against the free-shipping minimum');
    $q_r = WcRates::quote($ship_offer, 2, [], $rangpur['district_id'], 'Rangpur', '');
    check($q_r !== null && $q_r['cost'] === 70.0, 'a [qty] formula works (50 + 10 x 2) and local pickup is left out');
    check(WcRates::quote($ship_offer, 1, [], '', '', '') === null, 'no district, no WooCommerce quote');

    $ship_offer_save = Pages::payload($wc_page)['offer'];
    $ship_offer_save['shippingSource'] = 'woocommerce';
    Pages::update($wc_page, ['offer' => $ship_offer_save]);
    Pages::forget_cached($wc_page);
    check(Pages::document($wc_page)['offer']['shippingSource'] === 'woocommerce', 'the page keeps its delivery source');
    $custom_try = Bepari\Pages\Sanitizer::offer(['source' => 'custom', 'shippingSource' => 'woocommerce']);
    check($custom_try['shippingSource'] === 'bepari', 'a custom product always uses the page charges');

    $sylhet_input = ['phone' => '01712340012', 'division_id' => $sylhet['division_id'], 'district_id' => $sylhet['district_id'], 'upazila_id' => ''] + $base + ['qty' => 1];
    $ship_order = $checkout->place($sylhet_input);
    check(is_array($ship_order), 'order to Sylhet placed ' . (is_wp_error($ship_order) ? $ship_order->get_error_code() : ''));
    if (is_array($ship_order)) {
        $s_row = Orders::find_by_number($ship_order['orderNumber']);
        $s_wc = wc_get_order((int) $s_row['wc_order_id']);
        check((float) $s_row['shipping'] === 90.0, 'the Bepari order charges the zone rate');
        $lines = $s_wc instanceof WC_Order ? array_values($s_wc->get_shipping_methods()) : [];
        check(count($lines) === 1 && $lines[0]->get_method_title() === 'Smoke flat' && $lines[0]->get_method_id() === 'flat_rate', 'the WooCommerce order names the zone rate');
        check($s_wc instanceof WC_Order && $s_wc->get_shipping_state() === 'BD-60' && (float) $s_wc->get_total() === (float) $s_row['total'], 'state code and total are right on the WooCommerce order');
    }
    $stale_ship = $checkout->place(['phone' => '01712340013', 'expected_shipping' => 60] + $sylhet_input);
    check(is_wp_error($stale_ship) && $stale_ship->get_error_code() === 'bepari_price_changed' && (float) ($stale_ship->get_error_data()['shipping'] ?? 0) === 90.0, 'a page showing another delivery charge is told the right one');

    $ship_req = new WP_REST_Request('GET', '/bepari/v1/shipping');
    $ship_req->set_param('page_id', $wc_page);
    $ship_req->set_param('district_id', $sylhet['district_id']);
    $ship_res = rest_do_request($ship_req);
    check(($ship_res->get_data()['cost'] ?? null) === 90.0 && ($ship_res->get_headers()['Cache-Control'] ?? '') === 'no-store, max-age=0', 'the page can ask for a district\'s charge');

    // No zone delivers there: "WooCommerce" refuses, "Auto" falls back to the page charges.
    $no_methods = static fn() => [];
    add_filter('woocommerce_shipping_zone_shipping_methods', $no_methods);
    $refused = $checkout->place(['phone' => '01712340014'] + $sylhet_input);
    check(is_wp_error($refused) && $refused->get_error_code() === 'bepari_no_delivery', 'with WooCommerce zones only, an area without delivery is refused');
    $ship_offer_save['shippingSource'] = 'auto';
    Pages::update($wc_page, ['offer' => $ship_offer_save]);
    Pages::forget_cached($wc_page);
    $fallback = $checkout->place(['phone' => '01712340015'] + $sylhet_input);
    check(is_array($fallback) && (float) Orders::find_by_number($fallback['orderNumber'])['shipping'] === Checkout::shipping_for(Pages::document($wc_page)['offer'], $sylhet['district_id']), 'with Auto, an area without a zone uses the page charges');
    remove_filter('woocommerce_shipping_zone_shipping_methods', $no_methods);

    $ship_offer_save['shippingSource'] = 'bepari';
    Pages::update($wc_page, ['offer' => $ship_offer_save]);
    Pages::forget_cached($wc_page);
    $zone_s->delete();
    $zone_r->delete();
    remove_filter('woocommerce_get_zone_criteria', $hide_site_zones);
    WC_Cache_Helper::invalidate_cache_group('shipping_zones');

    // ---- Coupons: WooCommerce decides, Bepari follows ----
    $coupon = new WC_Coupon();
    $coupon->set_code('smoke10');
    $coupon->set_discount_type('percent');
    $coupon->set_amount(10);
    $coupon->set_usage_limit(5);
    $coupon_id = $coupon->save();
    $expired = new WC_Coupon();
    $expired->set_code('smokeold');
    $expired->set_discount_type('percent');
    $expired->set_amount(50);
    $expired->set_date_expires(time() - DAY_IN_SECONDS);
    $expired_id = $expired->save();

    $co_doc = Pages::payload($wc_page);
    $co_checkout = $co_doc['checkout'];
    $co_checkout['coupon'] = true;
    Pages::update($wc_page, ['checkout' => $co_checkout]);
    Pages::forget_cached($wc_page);
    check(Pages::payload($wc_page)['checkout']['coupon'] === true, 'the coupon setting is saved on the page');

    $live_offer = Pages::document($wc_page)['offer'];
    $preview = Bepari\Catalog\WcCoupon::preview($live_offer, 2, false, 'SMOKE10');
    check(!is_wp_error($preview) && (float) $preview['discount'] === round(0.10 * 2 * (float) $live_offer['price'], 2), 'the coupon preview is 10% of the lines');
    check(is_wp_error(Bepari\Catalog\WcCoupon::preview($live_offer, 1, false, 'NOPE')), 'an unknown coupon is refused');
    check(is_wp_error(Bepari\Catalog\WcCoupon::preview($live_offer, 1, false, 'smokeold')), 'an expired coupon is refused');

    $before = (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . Orders::table());
    $bad_coupon = $checkout->place(['phone' => '01712340003'] + $base + ['qty' => 1, 'coupon' => 'NOPE']);
    check(is_wp_error($bad_coupon) && $bad_coupon->get_error_code() === 'bepari_coupon_invalid', 'checkout refuses an unknown coupon');
    check((int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . Orders::table()) === $before, 'a refused coupon leaves no order behind');

    $with = $checkout->place(['phone' => '01712340004'] + $base + ['qty' => 2, 'coupon' => 'smoke10']);
    check(is_array($with), 'order with a coupon placed');
    if (is_array($with)) {
        $co_row = Orders::find_by_number($with['orderNumber']);
        $co_wc = wc_get_order((int) $co_row['wc_order_id']);
        $gross = 2 * (float) $live_offer['price'];
        check((float) $co_row['discount'] === round($gross * 0.10, 2) && $co_row['coupon'] === 'smoke10', 'the Bepari order records the discount and coupon');
        check((float) $co_row['total'] === round($gross - $gross * 0.10 + (float) $co_row['shipping'], 2), 'total = lines - discount + delivery');
        check((float) $co_row['collect_amount'] === (float) $co_row['total'], 'the courier collects the discounted total');
        check($co_wc instanceof WC_Order && (float) $co_wc->get_total() === (float) $co_row['total'], 'the WooCommerce total matches');
        check($co_wc instanceof WC_Order && in_array('smoke10', $co_wc->get_coupon_codes(), true), 'the coupon is on the WooCommerce order');
        $used = new WC_Coupon($coupon_id);
        check((int) $used->get_usage_count() === 1, 'WooCommerce counts the coupon use');
        check((float) $with['value'] === (float) $co_row['total'], 'the page is told the discounted total');
    }
    // ---- Quantity steps: "buy 2 or more, save 50" ----
    $clean = Pricing::clean_tiers([
        ['qty' => 3, 'discount' => 120], ['qty' => 2, 'discount' => 50], ['qty' => 2, 'discount' => 60],
        ['qty' => 1, 'discount' => 5], ['qty' => 11, 'discount' => 5], ['qty' => 4, 'discount' => 0],
        ['qty' => 5, 'discount' => 1], ['qty' => 6, 'discount' => 1], ['qty' => 7, 'discount' => 1],
    ]);
    check(array_column($clean, 'qty') === [2, 3, 5, 6] && $clean[0]['discount'] === 60.0, 'steps are cleaned: 2-10 pieces, one per quantity, at most 4, smallest first');
    $tier_offer = ['tiers' => [['qty' => 2, 'discount' => 50], ['qty' => 3, 'discount' => 100]]];
    check(Pricing::tier_discount($tier_offer, 1, 700) === 0.0 && Pricing::tier_discount($tier_offer, 2, 1400) === 50.0 && Pricing::tier_discount($tier_offer, 5, 3500) === 100.0, 'the largest step reached is used');
    check(Pricing::tier_discount($tier_offer, 3, 80) === 80.0, 'a step never takes more than the product lines');

    // On a custom product page.
    $custom_doc = Pages::payload($id);
    $custom_offer = $custom_doc['offer'];
    $custom_offer['tiers'] = [['qty' => 2, 'discount' => 50]];
    Pages::update($id, ['offer' => $custom_offer]);
    $tiered = $checkout->place([
        'nonce' => PublicNonce::create(), 'page_id' => $id, 'name' => 'Tier Buyer', 'phone' => '01712340005',
        'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 7',
        'payment_method' => 'cod', 'qty' => 2, 'session_id' => 'smoketier1', 'expected_tier_discount' => 50,
    ]);
    check(is_array($tiered), 'custom order with a step placed');
    if (is_array($tiered)) {
        $t_row = Orders::find_by_number($tiered['orderNumber']);
        check((float) $t_row['discount'] === 50.0 && (float) $t_row['total'] === round((float) $t_row['subtotal'] - 50 + (float) $t_row['shipping'], 2), 'custom order: total = lines - step + delivery');
        check((float) $t_row['collect_amount'] === (float) $t_row['total'], 'the courier collects the total after the step');
    }
    $stale_tier = $checkout->place([
        'nonce' => PublicNonce::create(), 'page_id' => $id, 'name' => 'Tier Buyer', 'phone' => '01712340006',
        'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 7',
        'payment_method' => 'cod', 'qty' => 2, 'session_id' => 'smoketier2', 'expected_tier_discount' => 30,
    ]);
    $stale_tier_data = is_wp_error($stale_tier) ? (array) $stale_tier->get_error_data() : [];
    check(is_wp_error($stale_tier) && $stale_tier->get_error_code() === 'bepari_price_changed' && ($stale_tier_data['tiers'][0]['discount'] ?? 0) === 50.0, 'a page showing an old step is told the current steps');

    // On a WooCommerce product page, with a coupon too.
    $wc_tier_offer = Pages::payload($wc_page)['offer'];
    $wc_tier_offer['tiers'] = [['qty' => 2, 'discount' => 50], ['qty' => 3, 'discount' => 100]];
    Pages::update($wc_page, ['offer' => $wc_tier_offer]);
    Pages::forget_cached($wc_page);
    $live_req = new WP_REST_Request('GET', '/bepari/v1/live');
    $live_req->set_param('page_id', $wc_page);
    check(count(rest_do_request($live_req)->get_data()['tiers'] ?? []) === 2, 'live gives the steps');
    // Earlier checks used up some stock; this one needs three.
    $simple->set_stock_quantity(10);
    $simple->save();
    Pages::forget_cached($wc_page);
    $unit = (float) Pages::document($wc_page)['offer']['price'];
    $both = $checkout->place(['phone' => '01712340007'] + $base + ['qty' => 3, 'coupon' => 'smoke10', 'expected_tier_discount' => 100]);
    check(is_array($both), 'WooCommerce order with a step and a coupon placed ' . (is_wp_error($both) ? $both->get_error_code() : ''));
    if (is_array($both)) {
        $b_row = Orders::find_by_number($both['orderNumber']);
        $b_wc = wc_get_order((int) $b_row['wc_order_id']);
        $coupon_part = round(3 * $unit * 0.10, 2);
        check((float) $b_row['discount'] === round(100 + $coupon_part, 2), 'the Bepari order records step + coupon (' . $b_row['discount'] . ')');
        check((float) $b_row['total'] === round(3 * $unit - 100 - $coupon_part + (float) $b_row['shipping'], 2), 'total = lines - step - coupon + delivery');
        check($b_wc instanceof WC_Order && (float) $b_wc->get_total() === (float) $b_row['total'], 'the WooCommerce total matches');
        $fees = $b_wc instanceof WC_Order ? array_values($b_wc->get_fees()) : [];
        check(count($fees) === 1 && (float) $fees[0]->get_total() === -100.0, 'the step is a "Quantity discount" line on the WooCommerce order');
        check($b_wc instanceof WC_Order && (float) $b_wc->get_discount_total() === $coupon_part, 'the coupon is worked out on the full lines');
    }
    $wc_tier_offer['tiers'] = [];
    Pages::update($wc_page, ['offer' => $wc_tier_offer]);
    Pages::forget_cached($wc_page);

    wp_delete_post($coupon_id, true);
    wp_delete_post($expired_id, true);

    $simple->set_stock_quantity(0);
    $simple->set_stock_status('outofstock');
    $simple->save();
    Pages::forget_cached($wc_page);
    $sold_html = Renderer::article_for_post($wc_page);
    check(str_contains($sold_html, 'out of stock') && !str_contains($sold_html, 'bpr-sticky-cta'), 'a sold-out page says so and has no sticky buy button');
    $simple->set_status('draft');
    $simple->save();
    Pages::forget_cached($wc_page);
    $draft_html = Renderer::article_for_post($wc_page);
    check(str_contains($draft_html, 'not available right now'), 'an unpublished product shows the unavailable message');

    // ---- Draft pages from store products ----
    $simple->set_status('publish');
    $simple->set_stock_quantity(10);
    $simple->set_stock_status('instock');
    $simple->save();
    $admin_user = get_users(['role' => 'administrator', 'number' => 1])[0] ?? null;
    $previous_user = get_current_user_id();
    if ($admin_user) {
        wp_set_current_user($admin_user->ID);
    }
    $bulk_req = new WP_REST_Request('POST', '/bepari/v1/pages/from-products');
    $bulk_req->set_header('content-type', 'application/json');
    $bulk_req->set_body(wp_json_encode(['productIds' => [$simple_id, 99999999], 'language' => 'en']));
    $bulk = rest_do_request($bulk_req)->get_data();
    check(count($bulk['made'] ?? []) === 1 && count($bulk['failed'] ?? []) === 1, 'one page made, a missing product reported');
    $made_id = (int) ($bulk['made'][0]['pageId'] ?? 0);
    if ($made_id > 0) {
        $made_post = get_post($made_id);
        $made = Pages::payload($made_id);
        check($made_post->post_status === 'draft' && $made_post->post_title === 'Smoke WC simple', 'the page is a draft named after the product');
        check($made['offer']['source'] === 'woocommerce' && (int) $made['offer']['productId'] === $simple_id, 'the page sells the store product');
        $by_type = [];
        foreach ($made['sections'] as $section) {
            $by_type[$section['type']] = $section;
        }
        check($by_type['hero']['props']['title'] === 'Smoke WC simple' && $by_type['hero']['props']['subtitle'] === 'A very comfortable shirt for daily wear.', 'the top banner has the product name and short description');
        check(in_array('Soft cotton', $by_type['product']['props']['bullets'], true), 'key points come from the description');
        check(($by_type['benefits']['props']['items'][0]['title'] ?? '') === 'Material' && empty($by_type['benefits']['hidden']), 'benefits come from the attributes');
        $review_names = array_column($by_type['reviews']['props']['items'], 'name');
        check(in_array('Nasrin', $review_names, true) && !in_array('Nasrin, Mirpur', $review_names, true), 'reviews are the product\'s own, not the samples');
        check(!empty($by_type['guarantee']['hidden']), 'the sample guarantee is hidden');
        Pages::forget_cached($made_id);
        $made_html = strtolower(Renderer::article_for_post($made_id));
        check(!str_contains($made_html, 'mustard') && !str_contains($made_html, 'broken seal') && !str_contains($made_html, 'ghani'), 'no sample text from the template is left on the page');
        $search_req = new WP_REST_Request('GET', '/bepari/v1/wc-products');
        $search_req->set_param('q', 'Smoke WC simple');
        $found = rest_do_request($search_req)->get_data()['products'][0] ?? [];
        check(($found['pages'] ?? 0) >= 1, 'the product search says the product already has a page');
        wp_delete_post($made_id, true);
    }
    wp_set_current_user($previous_user);

    // ---- My sections, my templates, and a real duplicate ----
    Pages::forget_cached($wc_page);
    $lib_source = Pages::payload($wc_page);
    $hero_section = null;
    foreach ($lib_source['sections'] as $section) {
        if ($section['type'] === 'hero') {
            $hero_section = $section;
        }
    }
    $hero_section['style']['bg'] = 'warm';
    $saved_section = Bepari\Pages\Library::save_section($hero_section, 'Smoke hero');
    check(is_array($saved_section) && !isset($saved_section['data']['id']) && $saved_section['data']['style']['bg'] === 'warm', 'a section is kept with its look, without its page id');
    $listed = array_column(Bepari\Pages\Library::all(), null, 'id');
    check(($listed[$saved_section['id']]['type'] ?? '') === 'hero' && isset($listed[$saved_section['id']]['section']['props']['title']), 'my sections list the section, ready to insert');
    check(is_wp_error(Bepari\Pages\Library::save_section($hero_section, '  ')), 'a name is required');

    Pages::update($wc_page, ['seo' => ['title' => 'Smoke SEO title', 'description' => '', 'imageUrl' => '']]);
    $saved_page = Bepari\Pages\Library::save_page($wc_page, 'Smoke template');
    check(is_array($saved_page) && $saved_page['data']['offer']['source'] === 'custom' && (int) $saved_page['data']['offer']['productId'] === 0 && !isset($saved_page['data']['offer']['wc']), 'a page template leaves the store product out');
    $from_template = Bepari\Pages\Library::create_page($saved_page['id'], 'From smoke template');
    check(is_int($from_template), 'a new page is made from my template');
    if (is_int($from_template)) {
        $made_doc = Pages::payload($from_template);
        check(get_post_status($from_template) === 'draft' && count($made_doc['sections']) === count($lib_source['sections']), 'the new page is a draft with all the sections');
        check(array_intersect(array_column($made_doc['sections'], 'id'), array_column($lib_source['sections'], 'id')) === [], 'its sections get new ids');
        check($made_doc['checkout'] == Pages::payload($wc_page)['checkout'], 'its order form settings match the template');
        wp_delete_post($from_template, true);
    }

    $copy_id = Pages::duplicate($wc_page);
    check(is_int($copy_id), 'duplicate makes a page');
    if (is_int($copy_id)) {
        $copy = Pages::payload($copy_id);
        $original = Pages::payload($wc_page);
        check(get_post_status($copy_id) === 'draft' && $copy['title'] === $original['title'] . ' (2)', 'the copy is a draft named "... (2)"');
        check((int) $copy['offer']['productId'] === (int) $original['offer']['productId'] && array_column($copy['sections'], 'type') === array_column($original['sections'], 'type'), 'the copy keeps the product and every section (it used to start from the bare template)');
        check(($copy['seo']['title'] ?? '') === 'Smoke SEO title', 'the copy keeps the SEO title');
        wp_delete_post($copy_id, true);
    }

    check(Bepari\Pages\Library::delete($saved_section['id']) && Bepari\Pages\Library::delete($saved_page['id']), 'items can be deleted from the library');
    check(!Bepari\Pages\Library::delete('l_nothere'), 'deleting a missing item says so');

    // ---- Sections for phones only / larger screens only ----
    $styled = Bepari\Pages\Sanitizer::section(['type' => 'faq', 'props' => ['title' => 'Q', 'items' => []], 'style' => ['show' => 'mobile']]);
    check(($styled['style']['show'] ?? '') === 'mobile', 'a section can be set to phones only');
    $bad_show = Bepari\Pages\Sanitizer::section(['type' => 'faq', 'props' => [], 'style' => ['show' => 'tv']]);
    check(($bad_show['style']['show'] ?? '') === 'all', 'an unknown screen choice falls back to all screens');
    $form_show = Bepari\Pages\Sanitizer::section(['type' => 'order_form', 'props' => [], 'style' => ['show' => 'desktop']]);
    check(($form_show['style']['show'] ?? '') === 'all', 'the order form always shows on every screen');
    $show_payload = Pages::payload($wc_page);
    foreach ($show_payload['sections'] as $i => $section) {
        if ($section['type'] === 'faq') {
            $show_payload['sections'][$i]['style']['show'] = 'desktop';
        }
    }
    $show_html = Renderer::article($show_payload, false);
    check((bool) preg_match('/<section [^>]*class="[^"]*bpr-only-desktop[^"]*"/', $show_html), 'the page marks the section for larger screens only');

    // ---- Live words in text: {price}, {product} ... ----
    Pages::forget_cached($wc_page);
    $tok_payload = Pages::payload($wc_page);
    foreach ($tok_payload['sections'] as $i => $section) {
        if ($section['type'] === 'hero') {
            $tok_payload['sections'][$i]['props']['title'] = 'Only {price} for {product} <b>now</b> {unknown}';
        }
    }
    $tok_price = Renderer::token_values($tok_payload, 'en')['price'];
    $tok_html = Renderer::article($tok_payload, false);
    check(str_contains($tok_html, '<span data-bpr-token="price">' . esc_html($tok_price) . '</span>'), 'a {price} in a title shows the live price');
    check(str_contains($tok_html, '<span data-bpr-token="product">Smoke WC simple</span>'), '{product} shows the product name');
    check(str_contains($tok_html, '&lt;b&gt;now&lt;/b&gt;') && str_contains($tok_html, '{unknown}'), 'the rest of the text is still escaped, and unknown words stay as written');
    $tok_preview = Renderer::article($tok_payload, true);
    check((bool) preg_match('/<h1(?![^>]*data-bpr-prop)[^>]*>Only <span data-bpr-token/', $tok_preview), 'in the editor, text with live words is not edited inline (it would lose them)');
    $tok_payload['seo'] = ['title' => '{product} at {price}', 'description' => '', 'imageUrl' => ''];
    check(Renderer::seo_tags($tok_payload)['title'] === 'Smoke WC simple at ' . $tok_price, 'live words work in the SEO title too');

    // ---- Order form: names, order and added fields ----
    $clean_custom = Bepari\Pages\Sanitizer::custom_fields([
        ['id' => 'c_size01', 'label' => 'Size note', 'type' => 'textarea', 'required' => true],
        ['label' => '', 'type' => 'text'],
        ['id' => 'c_when01', 'label' => 'Delivery time', 'type' => 'select', 'options' => ['Morning', 'Evening', '', 'Morning']],
        ['id' => 'bad id!', 'label' => 'Empty list', 'type' => 'select', 'options' => []],
        ['label' => 'A'], ['label' => 'B'], ['label' => 'C'],
    ]);
    check(count($clean_custom) === 5 && $clean_custom[0]['id'] === 'c_size01', 'added fields: at most five, empty names dropped');
    check($clean_custom[1]['options'] === ['Morning', 'Evening'] && $clean_custom[2]['type'] === 'text' && str_starts_with($clean_custom[2]['id'], 'c_'), 'choices are cleaned; a list without choices becomes text; a bad id gets a new one');
    check(Bepari\Pages\Sanitizer::field_order(['phone', 'area', 'nope', 'phone'], []) === ['phone', 'area', 'name', 'email', 'address', 'note'], 'field order: unknown keys dropped, missing ones added at the end');

    $form_payload = Pages::payload($wc_page);
    $form_checkout = $form_payload['checkout'];
    $form_checkout['fields']['name']['label'] = 'Your full name';
    $form_checkout['customFields'] = [
        ['id' => 'c_size01', 'label' => 'Size note', 'type' => 'textarea', 'required' => true],
        ['id' => 'c_when01', 'label' => 'Delivery time', 'type' => 'select', 'options' => ['Morning', 'Evening'], 'required' => false],
    ];
    $form_checkout['fieldOrder'] = ['phone', 'c_size01', 'name', 'area', 'address', 'email', 'note', 'c_when01'];
    Pages::update($wc_page, ['checkout' => $form_checkout]);
    Pages::forget_cached($wc_page);
    $form_html = Renderer::article_for_post($wc_page);
    check(str_contains($form_html, 'Your full name'), 'a field shows the page\'s own name for it');
    $pos_phone = strpos($form_html, 'data-field="phone"');
    $pos_size = strpos($form_html, 'data-field="c_size01"');
    $pos_name = strpos($form_html, 'data-field="name"');
    check($pos_phone !== false && $pos_size !== false && $pos_name !== false && $pos_phone < $pos_size && $pos_size < $pos_name, 'fields follow the chosen order');
    check(str_contains($form_html, 'name="custom[c_size01]"') && str_contains($form_html, '<option value="Evening">Evening</option>'), 'added fields are on the form');

    $missing = $checkout->place(['phone' => '01712340016'] + $base + ['qty' => 1]);
    check(is_wp_error($missing) && $missing->get_error_code() === 'bepari_required_field' && ($missing->get_error_data()['field'] ?? '') === 'custom[c_size01]', 'a required added field must be filled, and the form is told which one');
    $with_extra = $checkout->place(['phone' => '01712340017', 'custom' => ['c_size01' => 'Chest 40', 'c_when01' => 'Midnight']] + $base + ['qty' => 1]);
    check(is_array($with_extra), 'order with added fields placed ' . (is_wp_error($with_extra) ? $with_extra->get_error_code() : ''));
    if (is_array($with_extra)) {
        $ex_row = Orders::find_by_number($with_extra['orderNumber']);
        $ex_detail = Orders::detail($ex_row);
        check($ex_detail['extra'] === [['label' => 'Size note', 'value' => 'Chest 40']], 'the order keeps the answers with their names (a choice not on the list is dropped)');
        $ex_wc = wc_get_order((int) $ex_row['wc_order_id']);
        check($ex_wc instanceof WC_Order && ($ex_wc->get_meta('_bepari_extra')[0]['value'] ?? '') === 'Chest 40', 'the WooCommerce order has them too');
    }
    $form_checkout['customFields'] = [];
    $form_checkout['fieldOrder'] = [];
    $form_checkout['fields']['name']['label'] = '';
    Pages::update($wc_page, ['checkout' => $form_checkout]);
    Pages::forget_cached($wc_page);

    // ---- Bundle cards ----
    $bundle_payload = Pages::payload($wc_page);
    $bundle_price = (float) $bundle_payload['offer']['price'];
    $bundle_payload['offer']['tiers'] = [['qty' => 2, 'discount' => 50.0], ['qty' => 3, 'discount' => 100.0]];
    $bundle_payload['sections'][] = Bepari\Pages\Sanitizer::section(['type' => 'bundles', 'props' => ['title' => 'Pick a pack', 'popular' => 2]]);
    $bundle_html = Renderer::article($bundle_payload, false);
    check(substr_count($bundle_html, 'data-bundle-qty=') === 3, 'bundle cards: one for 1 piece and one per step');
    check(str_contains($bundle_html, Renderer::money($bundle_price * 2 - 50, 'en')) && str_contains($bundle_html, Renderer::money($bundle_price * 3 - 100, 'en')), 'each card shows the total after its discount');
    check((bool) preg_match('/class="bpr-bundle is-popular" data-bundle-qty="2"/', $bundle_html), 'the chosen card is marked most popular');
    $bundle_payload['offer']['tiers'] = [];
    check(!str_contains(Renderer::article($bundle_payload, false), 'bpr-bundles') && str_contains(Renderer::article($bundle_payload, true), 'Bundle cards show the quantity discounts'), 'without steps: nothing on the live page, a reminder in the editor');

    // ---- Shared blocks: edit once, every page changes ----
    $share_hero = ['type' => 'guarantee', 'props' => ['title' => 'Shared promise v1', 'text' => 'We swap it.'], 'style' => ['bg' => 'soft']];
    check(is_wp_error(Bepari\Pages\Library::save_shared(['type' => 'order_form', 'props' => []], 'Form')), 'the order form cannot be shared');
    $shared = Bepari\Pages\Library::save_shared($share_hero, 'Smoke shared promise');
    check(is_array($shared) && $shared['kind'] === 'shared', 'a shared block is saved');
    $share_payload = Pages::payload($wc_page);
    $share_payload['sections'][] = ['id' => 's_shared01', 'type' => 'shared', 'hidden' => false, 'props' => ['ref' => $shared['id'], 'name' => 'Smoke shared promise'], 'style' => []];
    Pages::update($wc_page, ['sections' => $share_payload['sections']]);
    Pages::forget_cached($wc_page);
    $share_html = Renderer::article_for_post($wc_page);
    check(str_contains($share_html, 'Shared promise v1') && str_contains($share_html, 'bpr-bg-soft'), 'the page shows the shared block with its look');
    check(!str_contains(Renderer::article(Pages::payload($wc_page), true), 'data-bpr-prop="title">Shared promise'), 'in the editor it is not edited inline (that would change every page)');
    check(in_array($wc_page, Bepari\Pages\Library::pages_using_shared($shared['id']), true), 'the pages that use it are known');
    $share_purged = [];
    $share_spy = static function ($page_id) use (&$share_purged) { $share_purged[] = (int) $page_id; };
    add_action('bepari_page_cache_purged', $share_spy);
    $share_hero['props']['title'] = 'Shared promise v2';
    $updated = Bepari\Pages\Library::update_shared($shared['id'], $share_hero + ['type' => 'hero']);
    remove_action('bepari_page_cache_purged', $share_spy);
    check(is_array($updated) && $updated['data']['type'] === 'guarantee', 'saving keeps the block\'s type');
    Pages::forget_cached($wc_page);
    check(str_contains(Renderer::article_for_post($wc_page), 'Shared promise v2'), 'editing it once changes the page');
    check(in_array($wc_page, $share_purged, true), 'and clears that page\'s cache');
    Bepari\Pages\Library::delete($shared['id']);
    Pages::forget_cached($wc_page);
    check(!str_contains(Renderer::article_for_post($wc_page), 'Shared promise'), 'a deleted shared block leaves nothing on the live page');
    check(str_contains(Renderer::article(Pages::payload($wc_page), true), 'shared block was deleted'), 'and the editor says so');
    $share_payload['sections'] = array_values(array_filter($share_payload['sections'], static fn($s) => $s['type'] !== 'shared'));
    Pages::update($wc_page, ['sections' => $share_payload['sections']]);
    Pages::forget_cached($wc_page);

    // ---- Table and formatted text sections ----
    $wide = Bepari\Pages\Sanitizer::section(['type' => 'table', 'props' => [
        'title' => 'Size chart',
        'headers' => ['Size', 'Chest', 'Length', 'A', 'B', 'C', 'D', 'E'],
        'rows' => array_fill(0, 25, ['M', '<b>38</b>']),
    ]]);
    check(count($wide['props']['headers']) === 6, 'a table keeps at most 6 columns');
    check(count($wide['props']['rows']) === 20 && count($wide['props']['rows'][0]) === 6, 'and at most 20 rows, each as wide as the headings');
    check($wide['props']['rows'][0][1] === '38', 'cells are plain text');
    $rich = Bepari\Pages\Sanitizer::section(['type' => 'text', 'props' => ['body' => '<p onclick="x()">Hi <strong>bold</strong> <a href="javascript:alert(1)">bad</a> <a href="https://example.com">ok</a></p><script>alert(1)</script><iframe src="https://x.test"></iframe><ul><li>one</li></ul>']]);
    $rb = $rich['props']['body'];
    check(str_contains($rb, '<strong>bold</strong>') && str_contains($rb, '<li>one</li>'), 'formatted text keeps bold and lists');
    check(!str_contains($rb, 'onclick') && !str_contains($rb, '<script') && !str_contains($rb, '<iframe') && !str_contains($rb, 'javascript:'), 'and drops scripts, frames, event handlers and javascript links');
    check(str_contains($rb, 'href="https://example.com"') && str_contains($rb, 'rel="noopener"'), 'normal links stay, with rel="noopener"');
    $tt_payload = Pages::payload($wc_page);
    $tt_before = $tt_payload['sections'];
    $tt_payload['sections'][] = ['id' => 's_table01', 'type' => 'table', 'hidden' => false, 'props' => ['title' => 'Smoke sizes', 'headers' => ['Size', 'Price'], 'rows' => [['M', '{price}']], 'note' => 'Measured flat.'], 'style' => []];
    $tt_payload['sections'][] = ['id' => 's_text01', 'type' => 'text', 'hidden' => false, 'props' => ['title' => 'Smoke text', 'body' => '<p>Read <em>this</em></p>'], 'style' => []];
    Pages::update($wc_page, ['sections' => $tt_payload['sections']]);
    Pages::forget_cached($wc_page);
    $tt_html = Renderer::article_for_post($wc_page);
    check(str_contains($tt_html, 'bpr-table-scroll') && str_contains($tt_html, '<th scope="col">Size</th>') && str_contains($tt_html, 'Measured flat.'), 'the page shows the table, scrollable on phones');
    preg_match('~<table.*?</table>~s', $tt_html, $tt_table);
    check(isset($tt_table[0]) && !str_contains($tt_table[0], '{price}'), 'live words work in table cells');
    check(str_contains($tt_html, '<em>this</em>') && str_contains($tt_html, 'bpr-rich'), 'the page shows the formatted text');
    Pages::update($wc_page, ['sections' => $tt_before]);
    Pages::forget_cached($wc_page);

    // ---- Version history ----
    $vh_page = Pages::create('single', 'en', 'Smoke versions');
    Pages::update($vh_page, ['title' => 'Smoke versions']);
    check(Bepari\Pages\Versions::all($vh_page) === [], 'a new page has no versions (its first save is the template)');
    $vh_doc = Pages::document($vh_page);
    $vh_count = count($vh_doc['sections']);
    Pages::update($vh_page, ['sections' => array_slice($vh_doc['sections'], 0, 2)]);
    Pages::update($vh_page, ['sections' => array_slice($vh_doc['sections'], 0, 1)]);
    $vh_rows = Bepari\Pages\Versions::all($vh_page);
    check(count($vh_rows) === 1 && $vh_rows[0]['sections'] === $vh_count && $vh_rows[0]['reason'] === 'auto', 'saves while editing are grouped into one version: the state before editing');
    add_filter('bepari_version_gap', '__return_zero');
    Pages::update($vh_page, ['sections' => array_slice($vh_doc['sections'], 0, 3)]);
    check(count(Bepari\Pages\Versions::all($vh_page)) === 2, 'a later editing session adds another');
    Pages::update($vh_page, ['sections' => array_slice($vh_doc['sections'], 0, 3)]);
    check(count(Bepari\Pages\Versions::all($vh_page)) === 2, 'a save that changes nothing adds none');
    Pages::update($vh_page, ['status' => 'publish', 'sections' => array_slice($vh_doc['sections'], 0, 2)]);
    check(Bepari\Pages\Versions::all($vh_page)[0]['reason'] === 'publish', 'going live keeps the state before it');
    $vh_restored = Bepari\Pages\Versions::restore($vh_page, $vh_rows[0]['id']);
    check(is_array($vh_restored) && count($vh_restored['sections']) === $vh_count, 'restore puts the page back');
    $vh_after = Bepari\Pages\Versions::all($vh_page);
    check($vh_after[0]['reason'] === 'restore' && $vh_after[0]['sections'] === 2, 'and keeps the state it replaced, so a restore can be undone');
    check(is_wp_error(Bepari\Pages\Versions::restore($wc_page, $vh_rows[0]['id'])), 'a version restores only its own page');
    for ($i = 0; $i < 25; $i++) {
        Pages::update($vh_page, ['sections' => array_slice($vh_doc['sections'], 0, 1 + $i % 2)]);
    }
    $vh_n = count(Bepari\Pages\Versions::all($vh_page));
    check($vh_n === Bepari\Pages\Versions::KEEP, 'the newest 20 are kept (' . $vh_n . ')');
    remove_filter('bepari_version_gap', '__return_zero');
    $vh_ids = wp_list_pluck(get_posts(['post_type' => 'bepari_version', 'post_status' => 'private', 'post_parent' => $vh_page, 'numberposts' => -1]), 'ID');
    wp_delete_post($vh_page, true);
    check($vh_ids !== [] && array_filter(array_map('get_post', $vh_ids)) === [], 'deleting the page deletes its versions');

    // ---- Bilingual pages ----
    $bl_en = Pages::create('single', 'en', 'Smoke bilingual');
    Pages::update($bl_en, ['status' => 'publish']);
    $bl_other_en = Pages::create('single', 'en', 'Smoke other en');
    check(is_wp_error(Bepari\Pages\Translation::link($bl_en, $bl_other_en)), 'two pages in the same language cannot be linked');
    $bl_bn = Bepari\Pages\Translation::create_copy($bl_en);
    check(is_int($bl_bn) && Pages::document($bl_bn)['language'] === 'bn' && get_post_status($bl_bn) === 'draft', 'the other-language copy is a Bangla draft');
    $bl_pay = Pages::payload($bl_en);
    check(($bl_pay['translation']['id'] ?? 0) === $bl_bn && (Pages::payload($bl_bn)['translation']['id'] ?? 0) === $bl_en, 'both pages know each other');
    check(!str_contains(Renderer::article_for_post($bl_en), 'bpr-lang-switch'), 'no switch while the other page is a draft');
    check(str_contains(Renderer::article($bl_pay, true), 'bpr-lang-switch'), 'the editor preview shows it already');
    $bl_purged = [];
    $bl_spy = static function ($page_id) use (&$bl_purged) { $bl_purged[] = (int) $page_id; };
    add_action('bepari_page_cache_purged', $bl_spy);
    Pages::update($bl_bn, ['status' => 'publish']);
    remove_action('bepari_page_cache_purged', $bl_spy);
    check(in_array($bl_en, $bl_purged, true), 'the Bangla page going live clears the English page\'s cache');
    $bl_html = Renderer::article_for_post($bl_en);
    check(str_contains($bl_html, 'bpr-lang-switch') && str_contains($bl_html, 'hreflang="bn"') && str_contains($bl_html, (string) get_permalink($bl_bn)), 'once both are live, the page links to the Bangla one');
    $bl_head = Renderer::seo_tags(Pages::payload($bl_en))['html'];
    check(str_contains($bl_head, 'rel="alternate" hreflang="en"') && str_contains($bl_head, 'rel="alternate" hreflang="bn"'), 'and tells search engines about both');
    $bl_third = Pages::create('single', 'bn', 'Smoke other bn');
    Bepari\Pages\Translation::link($bl_en, $bl_third);
    check(Bepari\Pages\Translation::of($bl_bn) === null && (Bepari\Pages\Translation::of($bl_third)['id'] ?? 0) === $bl_en, 'linking another page unlinks the old one');
    wp_delete_post($bl_third, true);
    check(Bepari\Pages\Translation::of($bl_en) === null, 'deleting a page removes the link');
    foreach ([$bl_en, $bl_bn, $bl_other_en] as $bl_id) {
        wp_delete_post($bl_id, true);
    }

    // ---- Export and import ----
    $tr_shared = Bepari\Pages\Library::save_shared(['type' => 'guarantee', 'props' => ['title' => 'Exported promise', 'text' => 'x']], 'Export shared');
    $tr_doc = Pages::document($wc_page);
    $tr_sections = $tr_doc['sections'];
    $tr_doc['sections'][] = ['id' => 's_trshar1', 'type' => 'shared', 'hidden' => false, 'props' => ['ref' => $tr_shared['id'], 'name' => 'Export shared'], 'style' => []];
    Pages::update($wc_page, ['sections' => $tr_doc['sections']]);
    Pages::forget_cached($wc_page);
    $tr_file = Bepari\Pages\Transfer::export($wc_page);
    check(is_array($tr_file) && $tr_file['format'] === 'bepari-page' && !isset($tr_file['offer']['wc']), 'a page exports as one file without live store data');
    check(!in_array('shared', array_column($tr_file['sections'], 'type'), true) && str_contains(wp_json_encode($tr_file), 'Exported promise'), 'shared blocks are written out as normal sections');
    check(!str_contains(wp_json_encode($tr_file), (string) home_url()), 'the file does not hold the site address');
    $tr_json = json_decode(wp_json_encode($tr_file), true);
    $tr_same = Bepari\Pages\Transfer::import($tr_json);
    check(is_array($tr_same) && $tr_same['productKept'] && get_post_status($tr_same['id']) === 'draft', 'importing on the same site keeps the product, as a draft');
    $tr_same_doc = Pages::document($tr_same['id']);
    check(count($tr_same_doc['sections']) === count($tr_file['sections']) && $tr_same_doc['sections'][0]['id'] !== $tr_file['sections'][0]['id'], 'every section comes in, with new ids');
    check($tr_same_doc['offer']['productId'] === $tr_file['offer']['productId'], 'with the same product');
    $tr_other = $tr_json;
    $tr_other['site'] = 'another-site';
    $tr_other['offer']['productSku'] = 'no-such-sku-' . wp_generate_password(6, false);
    $tr_other_result = Bepari\Pages\Transfer::import($tr_other, 'From another site');
    $tr_other_doc = Pages::document($tr_other_result['id']);
    check($tr_other_result['productDropped'] && $tr_other_doc['offer']['source'] === 'custom' && (int) $tr_other_doc['offer']['productId'] === 0, 'from another site without the SKU, the product is left out');
    check(get_the_title($tr_other_result['id']) === 'From another site', 'the import can take a new title');
    check(is_wp_error(Bepari\Pages\Transfer::import(['format' => 'other'])) && is_wp_error(Bepari\Pages\Transfer::import(['format' => 'bepari-page', 'version' => 99, 'sections' => []])), 'other files and newer formats are refused');
    $tr_bad = $tr_json;
    $tr_bad['sections'][] = ['type' => 'html', 'props' => ['html' => '<script>alert(1)</script><p>ok</p>']];
    $tr_bad_result = Bepari\Pages\Transfer::import($tr_bad);
    check(!str_contains(wp_json_encode(Pages::document($tr_bad_result['id'])['sections']), '<script'), 'imported content is cleaned like any edit');
    foreach ([$tr_same['id'], $tr_other_result['id'], $tr_bad_result['id']] as $tr_id) {
        wp_delete_post($tr_id, true);
    }
    Bepari\Pages\Library::delete($tr_shared['id']);
    Pages::update($wc_page, ['sections' => $tr_sections]);
    Pages::forget_cached($wc_page);

    // ---- Two-step order form ----
    $ms_doc = Pages::document($wc_page);
    $ms_before = $ms_doc['checkout'];
    check(Bepari\Pages\Sanitizer::checkout(['multiStep' => 1] + $ms_before)['multiStep'] === true, 'the two-step setting is kept');
    check(str_contains(Renderer::article_for_post($wc_page), '<div class="bpr-step"') === false, 'the form has one step by default');
    Pages::update($wc_page, ['checkout' => ['multiStep' => true] + $ms_before]);
    Pages::forget_cached($wc_page);
    $ms_html = Renderer::article_for_post($wc_page);
    $ms_step1 = (string) strstr((string) strstr($ms_html, 'data-step="1"'), 'data-step="2"', true);
    $ms_step2 = (string) strstr((string) strstr($ms_html, 'data-step="2"'), '</form>', true);
    check(str_contains($ms_step1, 'name="phone"') && !str_contains($ms_step1, 'payment_method'), 'step 1 holds the details');
    check(str_contains($ms_step2, 'payment_method') && str_contains($ms_step2, 'bpr-submit') && !str_contains($ms_step2, 'name="phone"'), 'step 2 holds payment and the order button');
    check(str_contains($ms_html, 'data-step="2" hidden') && str_contains($ms_html, 'Step 1 of 2'), 'step 2 starts hidden, with a step count');
    Pages::update($wc_page, ['checkout' => $ms_before]);
    Pages::forget_cached($wc_page);

    // ---- "Show when" sections ----
    $wn_style = Bepari\Pages\Sanitizer::style('text', ['when' => 'party', 'from' => 'tomorrow', 'to' => '2030-01-02T10:30']);
    check($wn_style['when'] === 'always' && $wn_style['from'] === '' && $wn_style['to'] === '2030-01-02T10:30', 'unknown conditions and bad dates are dropped');
    check(Bepari\Pages\Sanitizer::style('order_form', ['when' => 'sold_out'])['when'] === 'always', 'the order form always shows');
    $wn_payload = Pages::payload($wc_page);
    $wn_before = $wn_payload['sections'];
    $wn_text = static fn(string $title, array $style): array => ['id' => 's_' . substr(md5($title), 0, 8), 'type' => 'text', 'hidden' => false, 'props' => ['title' => $title, 'body' => '<p>x</p>'], 'style' => $style];
    $wn_payload['sections'][] = $wn_text('When past', ['when' => 'dates', 'to' => '2020-01-01T00:00']);
    $wn_payload['sections'][] = $wn_text('When open', ['when' => 'dates', 'from' => '2020-01-01T00:00']);
    $wn_payload['sections'][] = $wn_text('When sold', ['when' => 'sold_out']);
    $wn_payload['sections'][] = $wn_text('When stock', ['when' => 'in_stock']);
    Pages::update($wc_page, ['sections' => $wn_payload['sections']]);
    Pages::forget_cached($wc_page);
    $wn_html = Renderer::article_for_post($wc_page);
    $wn_hidden = static fn(string $title): bool => (bool) preg_match('/<section[^>]*hidden[^>]*>(?:(?!<\/section>).)*' . preg_quote($title, '/') . '/s', $wn_html);
    check($wn_hidden('When past') && !$wn_hidden('When open'), 'a section outside its dates starts hidden; inside them it shows');
    check($wn_hidden('When sold') && !$wn_hidden('When stock'), 'sold-out and in-stock sections follow the product stock');
    check(str_contains($wn_html, 'data-bpr-when="dates"') && str_contains($wn_html, 'data-bpr-to="'), 'the condition is on the page for the visitor\'s browser to check again');
    $wn_preview = Renderer::article(Pages::payload($wc_page), true);
    check(!preg_match('/<section[^>]*hidden[^>]*>(?:(?!<\/section>).)*When past/s', $wn_preview), 'the editor preview shows every section');
    check(str_contains($wn_preview, 'data-bpr-when-preview'), 'and marks the ones with a condition');
    Pages::update($wc_page, ['sections' => $wn_before]);
    Pages::forget_cached($wc_page);

    // ---- Sales by product ----
    $by_product = Bepari\Analytics\Tracker::by_product(wp_date('Y-m-d 00:00:00', time() - DAY_IN_SECONDS), 1000);
    $rows_by_key = array_column($by_product, null, 'key');
    $main_row = $rows_by_key['p' . $simple_id] ?? null;
    check(is_array($main_row) && $main_row['orders'] >= 3 && $main_row['units'] >= $main_row['orders'] && $main_row['revenue'] > 0, 'sales by product: the store product has orders, pieces and sales');
    check(is_array($main_row) && $main_row['name'] === 'Smoke WC simple', 'the row uses the product name');
    $addon_row = $rows_by_key['p' . $addon_id] ?? null;
    check(is_array($addon_row) && $addon_row['addonUnits'] >= 1 && $addon_row['addonUnits'] === $addon_row['units'], 'an add-on product counts as sold as an add-on ' . wp_json_encode($addon_row));
    $sum_units = array_sum(array_column(Orders::items((int) Orders::find_by_number($both_bumps['orderNumber'])['id']), 'qty'));
    check($sum_units === 3, 'an order with two add-ons has three lines to count');

    wp_delete_post($wc_page, true);
    wp_delete_post($variable_id, true);
    wp_delete_post($simple_id, true);

    // ---- Several products on one page: the buyer ticks any of them ----
    $mp_simple = static function (string $name, string $price, ?int $stock = null, string $sku = ''): int {
        $product = new WC_Product_Simple();
        $product->set_name($name);
        $product->set_regular_price($price);
        if ($stock !== null) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity($stock);
        }
        if ($sku !== '') {
            $product->set_sku($sku);
        }
        $product->set_status('publish');
        return $product->save();
    };
    $mp_sku = 'BPRMP' . wp_generate_password(6, false, false);
    $mp_a = $mp_simple('Smoke book A', '295', null, $mp_sku . 'A');
    $mp_b = $mp_simple('Smoke book B', '262', 3, $mp_sku . 'B');
    $mp_c = $mp_simple('Smoke book C', '100', 0);
    $mp_parent = new WC_Product_Variable();
    $mp_parent->set_name('Smoke shirt');
    $mp_attr = new WC_Product_Attribute();
    $mp_attr->set_name('Size');
    $mp_attr->set_options(['M', 'XL']);
    $mp_attr->set_variation(true);
    $mp_parent->set_attributes([$mp_attr]);
    // The two sizes share the product's stock.
    $mp_parent->set_manage_stock(true);
    $mp_parent->set_stock_quantity(4);
    $mp_parent->set_status('publish');
    $mp_parent_id = $mp_parent->save();
    $mp_sizes = [];
    foreach (['M' => '500', 'XL' => '600'] as $size => $amount) {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id($mp_parent_id);
        $variation->set_attributes(['size' => $size]);
        $variation->set_regular_price($amount);
        $variation->set_status('publish');
        $mp_sizes[$size] = $variation->save();
    }
    WC_Product_Variable::sync($mp_parent_id);

    $found = Bepari\Catalog\WcProduct::search('Smoke shirt', 5, false, true);
    check(count($found[0]['options'] ?? []) === 2 && str_contains($found[0]['options'][0]['name'], 'Smoke shirt - '), 'the picker lists each option of a product');

    $mp_page = Pages::create('single', 'en', 'Smoke many products');
    $mp_offer = Pages::payload($mp_page)['offer'];
    $mp_offer['source'] = 'woocommerce';
    $mp_offer['multi'] = true;
    $mp_offer['productId'] = 0;
    $mp_offer['items'] = [
        ['productId' => $mp_c, 'selected' => true],
        ['productId' => $mp_a, 'selected' => true, 'price' => 1],
        ['productId' => $mp_b],
        ['productId' => $mp_a],
        ['productId' => $mp_parent_id, 'variationId' => $mp_sizes['M']],
        ['productId' => $mp_parent_id, 'variationId' => $mp_sizes['XL']],
    ];
    $mp_offer['shippingChoice'] = true;
    $mp_offer['shippingOptions'] = [
        ['id' => 'all', 'label' => 'All Bangladesh', 'price' => 85],
        ['id' => 'city', 'label' => 'Dhaka city', 'price' => 55],
    ];
    $mp_offer['shippingSource'] = 'woocommerce';
    $mp_offer['tiers'] = [['qty' => 3, 'discount' => 50]];
    $mp_checkout = Pages::payload($mp_page)['checkout'];
    $mp_checkout['coupon'] = true;
    Pages::update($mp_page, ['status' => 'publish', 'offer' => $mp_offer, 'checkout' => $mp_checkout]);
    Pages::forget_cached($mp_page);
    $mp = Pages::payload($mp_page)['offer'];
    check($mp['multi'] === true && count($mp['items']) === 5, 'the page keeps its product list, each product once');
    check($mp['items'][1]['name'] === 'Smoke book A' && $mp['items'][1]['price'] === 295.0, 'names and prices are read live, never from the browser');
    check($mp['items'][0]['available'] === false && $mp['productId'] === $mp_a, 'the first ticked product in stock leads the page');
    $mp_stored = get_post_meta($mp_page, '_bepari_offer', true);
    check(!isset($mp_stored['items'][1]['name'], $mp_stored['items'][1]['price']), 'only ids and ticks are stored');
    check(WcRates::source($mp) === 'bepari', 'a buyer-picked area replaces the store zones');
    check(in_array($mp_page, CachePurge::pages_using($mp_b), true), 'a change to any listed product clears the page cache');

    $mp_html = Renderer::article_for_post($mp_page);
    check(substr_count($mp_html, 'data-pick="') === 5, 'the page draws one card per product');
    check(str_contains($mp_html, 'is-sold-out" data-pick="' . $mp_c . '"'), 'a sold-out product shows as sold out');
    check(str_contains($mp_html, 'name="shipping_zone" value="all"') && str_contains($mp_html, 'Dhaka city'), 'the delivery areas are on the form');
    check(!str_contains($mp_html, 'data-qty-inc') && !str_contains($mp_html, 'data-variation'), 'no single-product quantity or option box');

    $mp_base = [
        'nonce' => PublicNonce::create(), 'page_id' => $mp_page, 'name' => 'Many Buyer', 'division_id' => '6',
        'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 2', 'payment_method' => 'cod',
        'session_id' => 'smokemulti01', 'shipping_zone' => 'city',
    ];
    $mp_try = static fn(string $phone, array $more) => $checkout->place($more + ['phone' => $phone] + $mp_base);
    $code = static fn($result): string => is_wp_error($result) ? $result->get_error_code() : '';
    check($code($mp_try('01712340101', ['items' => []])) === 'bepari_choose_product', 'an order with nothing ticked is refused');
    check($code($mp_try('01712340102', ['items' => [['id' => $mp_c, 'qty' => 1]]])) === 'bepari_out_of_stock', 'a sold-out product is refused');
    check($code($mp_try('01712340103', ['items' => [['id' => $simple_id, 'qty' => 1]]])) === 'bepari_out_of_stock', 'a product that is not on the page is refused');
    check($code($mp_try('01712340104', ['items' => [['id' => $mp_b, 'qty' => 4]]])) === 'bepari_stock_limit', 'more than the stock is refused');
    check($code($mp_try('01712340105', ['items' => [['id' => $mp_sizes['M'], 'qty' => 3], ['id' => $mp_sizes['XL'], 'qty' => 2]]])) === 'bepari_stock_limit', 'options sharing stock are counted together');
    $two = [['id' => $mp_a, 'qty' => 2], ['id' => $mp_b, 'qty' => 1]];
    check($code($mp_try('01712340106', ['items' => $two, 'shipping_zone' => 'moon'])) === 'bepari_choose_delivery', 'an unknown delivery area is refused');
    check($code($mp_try('01712340107', ['items' => $two, 'expected_items_total' => 10])) === 'bepari_price_changed', 'a page showing old prices must confirm the new total');
    check($code($mp_try('01712340108', ['items' => $two, 'expected_shipping' => 85])) === 'bepari_price_changed', 'a wrong delivery charge must be confirmed');

    $mp_order = $mp_try('01712340109', ['items' => $two, 'expected_items_total' => 852, 'expected_shipping' => 55, 'expected_tier_discount' => 50]);
    check(is_array($mp_order), 'order with two products placed ' . $code($mp_order));
    if (is_array($mp_order)) {
        $row = Orders::find_by_number($mp_order['orderNumber']);
        $lines = Orders::items((int) $row['id']);
        check(count($lines) === 2 && (int) $row['qty'] === 3, 'the order has both lines and three pieces');
        check((float) $row['subtotal'] === 852.0 && (float) $row['shipping'] === 55.0 && (float) $row['total'] === 857.0, 'subtotal, chosen delivery and the three-piece discount add up ' . $row['total']);
        check(str_contains((string) $row['extra'], 'Dhaka city'), 'the chosen area is kept on the order');
        $wc_order = wc_get_order((int) $row['wc_order_id']);
        $wc_lines = $wc_order ? array_values($wc_order->get_items()) : [];
        check(count($wc_lines) === 2 && (float) $wc_order->get_total() === 857.0, 'one WooCommerce order holds both products');
        check($wc_order && (float) $wc_order->get_shipping_total() === 55.0 && $wc_order->get_shipping_method() === 'Dhaka city', 'the WooCommerce order names the delivery area');
        check((int) wc_get_product($mp_b)->get_stock_quantity() === 2, 'stock goes down for each product');
        check(count($mp_order['purchase']['content_ids']) === 2 && $mp_order['purchase']['num_items'] === 3, 'the purchase event lists both products');
        $mp_sales = array_column(Bepari\Analytics\Tracker::by_product(wp_date('Y-m-d 00:00:00', time() - DAY_IN_SECONDS), 1000), null, 'key');
        check(($mp_sales['p' . $mp_b]['units'] ?? 0) === 1 && ($mp_sales['p' . $mp_b]['addonUnits'] ?? -1) === 0, 'sales by product: a ticked product is not counted as an add-on');
    }
    $mp_mix = $mp_try('01712340110', ['items' => [['id' => $mp_sizes['XL'], 'qty' => 1]]]);
    check(is_array($mp_mix), 'an option card can be ordered ' . $code($mp_mix));
    if (is_array($mp_mix)) {
        $line = Orders::items((int) Orders::find_by_number($mp_mix['orderNumber'])['id'])[0];
        check((int) $line['product_id'] === $mp_parent_id && (int) $line['variation_id'] === $mp_sizes['XL'] && (float) $line['price'] === 600.0, 'the line records the product and option');
    }

    $mp_coupon = new WC_Coupon();
    $mp_coupon->set_code('bprmulti10');
    $mp_coupon->set_discount_type('percent');
    $mp_coupon->set_amount(10);
    $mp_coupon_id = $mp_coupon->save();
    $mp_with = $mp_try('01712340111', ['items' => [['id' => $mp_a, 'qty' => 1], ['id' => $mp_sizes['M'], 'qty' => 1]], 'coupon' => 'bprmulti10']);
    check(is_array($mp_with) && (float) $mp_with['value'] === round(795 - 79.5 + 55, 2), 'a coupon applies to all the ticked products ' . (is_array($mp_with) ? $mp_with['value'] : $code($mp_with)));
    $coupon_req = new WP_REST_Request('POST', '/bepari/v1/coupon');
    $coupon_req->set_body(wp_json_encode(['nonce' => PublicNonce::create(), 'page_id' => $mp_page, 'code' => 'bprmulti10', 'items' => [['id' => $mp_a, 'qty' => 2]]]));
    $coupon_req->set_header('content-type', 'application/json');
    $coupon_res = rest_do_request($coupon_req);
    check((float) ($coupon_res->get_data()['discount'] ?? 0) === 59.0, 'the coupon preview uses the ticked products ' . wp_json_encode($coupon_res->get_data()));

    Pages::forget_cached($mp_page);
    $live_req = new WP_REST_Request('GET', '/bepari/v1/live');
    $live_req->set_query_params(['page_id' => $mp_page]);
    $live_items = rest_do_request($live_req)->get_data()->data ?? null;
    $live_items = $live_items ?? rest_do_request($live_req)->get_data();
    check(is_array($live_items) && count($live_items['items'] ?? []) === 5, 'the live check returns each product\'s price and stock');

    // Without the area choice, the store's zones price the whole basket.
    $mp_zone_offer = Pages::payload($mp_page)['offer'];
    $mp_zone_offer['shippingChoice'] = false;
    Pages::update($mp_page, ['offer' => $mp_zone_offer]);
    Pages::forget_cached($mp_page);
    $basket = Pages::document($mp_page)['offer'];
    $basket['cart'] = Bepari\Orders\Cart::from_input($basket, [$mp_a . ':2', $mp_sizes['M'] . ':1'])['lines'];
    check(count($basket['cart']) === 2 && Bepari\Orders\Cart::total($basket['cart']) === 1090.0, 'the delivery quote reads id:qty picks');
    check(Bepari\Orders\Cart::areas($basket, 'bn') === [], 'no areas when the charge follows the address');
    $default_areas = Bepari\Orders\Cart::areas(['shippingChoice' => true, 'shippingInside' => 60, 'shippingOutside' => 120], 'bn');
    check($default_areas[0]['label'] === 'ঢাকার ভেতরে' && $default_areas[1]['price'] === 120.0, 'unnamed areas use inside and outside Dhaka in the page language');

    $mp_file = Bepari\Pages\Transfer::export($mp_page);
    check(($mp_file['offer']['items'][1]['sku'] ?? '') === $mp_sku . 'A' && !isset($mp_file['offer']['items'][1]['price']), 'export keeps ids and SKUs');
    $mp_file['site'] = 'elsewhere';
    foreach ($mp_file['offer']['items'] as $i => $item) {
        $mp_file['offer']['items'][$i]['productId'] = 999999;
        $mp_file['offer']['items'][$i]['variationId'] = 0;
    }
    $mp_in = Bepari\Pages\Transfer::import($mp_file);
    $in_items = is_array($mp_in) ? Pages::payload($mp_in['id'])['offer']['items'] : [];
    check(count($in_items) === 2 && $in_items[0]['productId'] === $mp_a && $mp_in['productDropped'] === true, 'on another site products are matched by SKU and the rest reported');
    $stripped = Bepari\Pages\Library::without_product($basket);
    check($stripped['multi'] === false && $stripped['items'] === [], 'a copy without a product drops the list');

    // ---- Easy setup and the look-over before publishing ----
    $quick_try = static function (array $input) {
        $result = Bepari\Pages\QuickSetup::create($input);
        if (!is_wp_error($result)) {
            Pages::forget_cached($result);
        }
        return $result;
    };
    $check_codes = static function (int $page): array {
        Pages::forget_cached($page);
        return array_column(Bepari\Pages\Checkup::run(Pages::document($page) + ['language' => 'en']), 'code');
    };
    check($code($quick_try(['source' => 'custom', 'price' => 100])) === 'bepari_quick_name', 'easy setup asks for the product name');
    check($code($quick_try(['source' => 'custom', 'name' => 'Honey'])) === 'bepari_quick_price', 'and the price');
    check($code($quick_try(['source' => 'woocommerce', 'productIds' => [999999]])) === 'bepari_quick_product', 'and a store product that exists');

    $hand = $quick_try(['source' => 'custom', 'name' => 'Pure honey 500 g', 'price' => 650, 'compareAt' => 500, 'description' => 'From our own bee boxes.', 'inside' => 55, 'outside' => 130, 'shortForm' => true, 'design' => 'food', 'language' => 'bn']);
    check(is_int($hand), 'easy setup makes a page from a name and a price');
    $hand_page = Pages::payload($hand);
    check($hand_page['status'] === 'draft' && $hand_page['title'] === 'Pure honey 500 g' && $hand_page['language'] === 'bn', 'it is a draft in the chosen language');
    check((float) $hand_page['offer']['price'] === 650.0 && (float) $hand_page['offer']['compareAt'] === 0.0, 'a lower earlier price is not shown as a discount');
    check($hand_page['offer']['shippingChoice'] === true && !$hand_page['checkout']['fields']['district']['enabled'] && $hand_page['checkout']['fields']['address']['enabled'], 'the short form asks for the address and lets the buyer pick the area');
    check(array_column($hand_page['sections'], 'type') === ['hero', 'product', 'faq', 'order_form'], 'only sections with the seller\'s own content');
    $hand_json = wp_json_encode($hand_page['sections'], JSON_UNESCAPED_UNICODE);
    check(!str_contains($hand_json, 'সরিষার') && !str_contains($hand_json, 'নাসরিন') && str_contains($hand_json, '৳55'), 'no template sample text or reviews; the delivery charges are in the questions');
    check(is_array($hand_page['tokens']), 'the chosen colour is applied');
    $hand_codes = $check_codes($hand);
    check($hand_codes === ['no_photo'], 'the look-over asks only for a photo ' . wp_json_encode($hand_codes));

    $one = $quick_try(['source' => 'woocommerce', 'productIds' => [$mp_a], 'inside' => 60, 'outside' => 120, 'shortForm' => false, 'language' => 'en']);
    $one_page = is_int($one) ? Pages::payload($one) : null;
    check($one_page !== null && $one_page['offer']['productId'] === $mp_a && $one_page['offer']['multi'] === false && $one_page['title'] === 'Smoke book A', 'one store product makes a one-product page');
    check($one_page['offer']['shippingChoice'] === false && $one_page['checkout']['fields']['district']['enabled'], 'the detailed form keeps the district');
    $many = $quick_try(['source' => 'woocommerce', 'productIds' => [$mp_a, $mp_parent_id], 'inside' => 0, 'outside' => 0, 'shortForm' => true, 'language' => 'en']);
    $many_page = is_int($many) ? Pages::payload($many) : null;
    check($many_page !== null && $many_page['offer']['multi'] === true && count($many_page['offer']['items']) === 3 && $many_page['offer']['items'][0]['selected'] === true, 'several products make a several-products page, one card per option');
    $many_codes = is_int($many) ? $check_codes($many) : [];
    check(in_array('free_delivery', $many_codes, true) && !in_array('sample_text', $many_codes, true), 'zero delivery is pointed out ' . wp_json_encode($many_codes));

    $sample = Pages::create('single', 'en', 'Smoke untouched template');
    $sample_issues = Bepari\Pages\Checkup::run(Pages::document($sample));
    $sample_sections = array_column(array_filter($sample_issues, static fn($issue) => $issue['code'] === 'sample_text'), 'sectionType');
    check(in_array('reviews', $sample_sections, true) && in_array('hero', $sample_sections, true), 'sample reviews and headline left in a template are pointed out');
    $bare = Pages::document($sample);
    $bare['sections'] = [];
    $bare['offer'] = array_merge($bare['offer'], ['price' => 0]);
    $bare['checkout']['payments'] = ['manual_bkash'];
    add_filter('option_bepari_settings', $no_wallet = static function ($value) {
        $value['gateways']['manual_bkash']['number'] = '';
        return $value;
    });
    $bare_issues = Bepari\Pages\Checkup::run($bare);
    remove_filter('option_bepari_settings', $no_wallet);
    check($bare_issues[0]['level'] === 'error' && in_array('no_order_form', array_column($bare_issues, 'code'), true) && in_array('no_price', array_column($bare_issues, 'code'), true), 'a page without an order form is an error, listed first');
    $check_req = new WP_REST_Request('POST', '/bepari/v1/pages/check');
    $check_req->set_header('content-type', 'application/json');
    $check_req->set_body(wp_json_encode(Pages::payload($sample)));
    wp_set_current_user(0);
    check(rest_do_request($check_req)->get_status() >= 401, 'only a manager can run the check');

    foreach ([$hand, $one, $many, $sample] as $made_id) {
        if (is_int($made_id)) {
            wp_delete_post($made_id, true);
        }
    }

    // ---- The seller's own CSS and JavaScript ----
    $cc_admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 0);
    $cc_user_before = get_current_user_id();
    wp_set_current_user($cc_admin);
    $cc_page = Pages::create('blank', 'en', 'Smoke custom code');
    $cc_doc = Pages::payload($cc_page);
    $cc_script = "var n = '12a'.replace(/\\D+/g, ''); document.body.setAttribute('data-cc', n); // </script><b>x</b>";
    $cc_sections = $cc_doc['sections'];
    $cc_sections[] = ['id' => 's_cchtml1', 'type' => 'html', 'props' => ['html' => '<div class="cc-box">Hi</div>', 'css' => '.cc-box{color:red}</style><script>alert(1)</script>', 'js' => $cc_script]];
    $cc_sections[] = ['id' => 's_cchide1', 'type' => 'html', 'hidden' => true, 'props' => ['html' => '<p>off</p>', 'css' => '.cc-hidden{}', 'js' => 'window.ccHidden=1;']];
    Pages::update($cc_page, ['status' => 'publish', 'sections' => $cc_sections, 'code' => ['css' => 'body{--cc:1}', 'js' => 'window.ccPage = "a\\b";']]);
    Pages::forget_cached($cc_page);
    $cc = Pages::payload($cc_page);
    $cc_block = array_values(array_filter($cc['sections'], static fn($s) => $s['id'] === 's_cchtml1'))[0] ?? null;
    check(is_array($cc_block) && $cc_block['props']['js'] === $cc_script, 'a block keeps its JavaScript, backslashes included');
    check($cc['code']['js'] === 'window.ccPage = "a\\b";' && $cc['code']['css'] === 'body{--cc:1}', 'the page keeps its own CSS and JavaScript');
    // CSS is kept as typed; every "<" is escaped where it is printed (Renderer::custom_code).
    $cc_printed = Renderer::custom_code($cc)['css'];
    check(!str_contains($cc_printed, '<') && str_contains($cc_printed, '.cc-box{color:red}'), 'printed CSS cannot open or close tags');
    $cc_code = Renderer::custom_code($cc);
    check(count($cc_code['js']) === 2 && $cc_code['js'][0] === $cc['code']['js'] && !str_contains($cc_code['css'], 'cc-hidden'), 'page code first, then each shown block; hidden blocks add nothing');
    $cc_live = Renderer::document($cc, false);
    check(str_contains($cc_live, '<style id="bepari-custom-css">body{--cc:1}') && str_contains($cc_live, '<\/script><b>x</b></script>'), 'the live page has the CSS and the scripts, which cannot end early');
    $cc_preview = Renderer::document($cc, true);
    check(str_contains($cc_preview, 'cc-box{color:red}') && !str_contains($cc_preview, 'data-cc'), 'the editor preview shows the CSS but runs no scripts');

    // Someone who may not post unfiltered HTML: scripts stay as they were.
    $cc_mgr = wp_insert_user(['user_login' => 'bpr_cc_mgr_' . wp_generate_password(4, false, false), 'user_pass' => wp_generate_password(), 'role' => 'bepari_manager']);
    wp_set_current_user((int) $cc_mgr);
    check(!Bepari\Pages\Sanitizer::can_script(), 'a shop manager may not add scripts');
    $cc_edit = $cc['sections'];
    foreach ($cc_edit as $i => $s) {
        if ($s['id'] === 's_cchtml1') {
            $cc_edit[$i]['props']['js'] = 'stealCookies();';
            $cc_edit[$i]['props']['css'] = '.cc-box{color:blue}';
        }
    }
    $cc_edit[] = ['id' => 's_ccnew01', 'type' => 'html', 'props' => ['html' => '<p>new</p>', 'js' => 'stealMore();']];
    Pages::update($cc_page, ['sections' => $cc_edit, 'code' => ['css' => 'body{--cc:2}', 'js' => 'stealPage();']]);
    Pages::forget_cached($cc_page);
    $cc_after = Pages::payload($cc_page);
    $cc_by_id = array_column($cc_after['sections'], null, 'id');
    check($cc_by_id['s_cchtml1']['props']['js'] === $cc_script && $cc_by_id['s_cchtml1']['props']['css'] === '.cc-box{color:blue}', 'their CSS change is saved, the script is kept as it was');
    check($cc_by_id['s_ccnew01']['props']['js'] === '' && $cc_after['code']['js'] === 'window.ccPage = "a\\b";' && $cc_after['code']['css'] === 'body{--cc:2}', 'they cannot add a script to a block or the page');
    wp_set_current_user($cc_admin);
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user((int) $cc_mgr);

    $cc_file = Bepari\Pages\Transfer::export($cc_page);
    $cc_copy = Bepari\Pages\Transfer::import($cc_file);
    $cc_copy_doc = is_array($cc_copy) ? Pages::payload($cc_copy['id']) : [];
    check(($cc_copy_doc['code']['js'] ?? '') === $cc_after['code']['js'], 'export and import carry the page code');
    $cc_dup = Pages::duplicate($cc_page);
    check(!is_wp_error($cc_dup) && Pages::payload($cc_dup)['code']['css'] === 'body{--cc:2}', 'a duplicate carries it too');
    foreach ([$cc_page, is_array($cc_copy) ? $cc_copy['id'] : 0, is_wp_error($cc_dup) ? 0 : $cc_dup] as $cc_id) {
        if ($cc_id) {
            wp_delete_post($cc_id, true);
        }
    }
    wp_set_current_user($cc_user_before);

    // ---- Advance on cash on delivery ----
    // A bKash number to send the advance to, and no OTP in the way of the risky buyer.
    $ad_wallet = static function ($value) {
        $value['gateways']['manual_bkash'] = ['enabled' => true, 'number' => '01700000001', 'instructions' => '', 'auto_verify' => false] + (array) ($value['gateways']['manual_bkash'] ?? []);
        $value['sms']['otp_mode'] = 'off';
        return $value;
    };
    add_filter('option_bepari_settings', $ad_wallet);
    wp_set_current_user($cc_admin);
    $ad_page = Pages::create('single', 'en', 'Smoke advance');
    $ad_doc = Pages::payload($ad_page);
    $ad_checkout = $ad_doc['checkout'];
    $ad_checkout['payments'] = ['cod', 'manual_bkash'];
    $ad_checkout['advance'] = ['mode' => 'delivery', 'who' => 'outside'];
    Pages::update($ad_page, ['status' => 'publish', 'checkout' => $ad_checkout]);
    Pages::forget_cached($ad_page);
    $ad_offer = Pages::document($ad_page)['offer'];
    $ad_out = (float) $ad_offer['shippingOutside'];
    $ad_n = 0;
    $ad_try = static function (array $more) use ($checkout, $ad_page, &$ad_n) {
        $ad_n++;
        return $checkout->place($more + [
            'nonce' => PublicNonce::create(), 'page_id' => $ad_page, 'name' => 'Advance Buyer',
            'phone' => '0171299' . str_pad((string) (wp_rand(1000, 9999)), 4, '0', STR_PAD_LEFT),
            'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi',
            'address' => 'Road 5', 'payment_method' => 'cod', 'session_id' => 'smokeadvance' . $ad_n,
        ]);
    };
    $ad_sylhet = ['division_id' => $sylhet['division_id'], 'district_id' => $sylhet['district_id'], 'upazila_id' => ''];
    $ad_html = Renderer::article_for_post($ad_page);
    check(str_contains($ad_html, 'data-advance hidden') && str_contains($ad_html, '01700000001'), 'the order form has the advance box with the wallet number');
    check((Renderer::script_config(Pages::payload($ad_page), false)['advance']['who'] ?? '') === 'outside', 'the page script knows the advance rule');

    $ad_dhaka = $ad_try([]);
    $ad_dhaka_row = is_array($ad_dhaka) ? Orders::find_by_number($ad_dhaka['orderNumber']) : null;
    check($ad_dhaka_row && (float) $ad_dhaka_row['advance'] === 0.0 && $ad_dhaka_row['status'] === 'pending', 'inside Dhaka: no advance, a normal COD order');
    $ad_ask = $ad_try($ad_sylhet);
    check($code($ad_ask) === 'bepari_advance_required' && (float) $ad_ask->get_error_data()['advance'] === $ad_out, 'outside Dhaka without a transaction id: the advance (the delivery charge) is asked');
    check($code($ad_try($ad_sylhet + ['advance_trx' => 'ADV' . wp_generate_password(8, false, false), 'expected_advance' => 1])) === 'bepari_advance_required', 'a page that showed another amount asks again');
    $ad_trx = 'ADV' . strtoupper(wp_generate_password(8, false, false));
    $ad_paid = $ad_try($ad_sylhet + ['advance_trx' => $ad_trx, 'expected_advance' => $ad_out]);
    $ad_row = is_array($ad_paid) ? Orders::find_by_number($ad_paid['orderNumber']) : null;
    check($ad_row && $ad_row['status'] === 'awaiting_payment' && (float) $ad_row['advance'] === $ad_out && $ad_row['advance_method'] === 'manual_bkash' && $ad_row['trx_id'] === $ad_trx, 'with the advance: the order waits for it, with its wallet and transaction id ' . $code($ad_paid));
    check($ad_row && abs((float) $ad_row['collect_amount'] - ((float) $ad_row['total'] - $ad_out)) < 0.01 && $ad_row['payment_method'] === 'cod', 'the courier collects the total minus the advance');
    check($code($ad_try($ad_sylhet + ['advance_trx' => $ad_trx, 'expected_advance' => $ad_out])) === 'bepari_trx_required', 'a transaction id cannot be used twice');
    check($code($ad_try($ad_sylhet + ['payment_method' => 'manual_bkash', 'trx_id' => 'FULL' . strtoupper(wp_generate_password(8, false, false))])) === '', 'paying everything by bKash needs no advance');
    if ($ad_row) {
        $ad_req = new WP_REST_Request('POST', '/bepari/v1/orders/' . $ad_row['id'] . '/confirm-trx');
        $ad_res = rest_do_request($ad_req);
        $ad_after = Orders::find((int) $ad_row['id']);
        check($ad_res->get_status() === 200 && $ad_after['status'] === 'confirmed' && (int) $ad_after['trx_verified'] === 1 && (float) $ad_after['collect_amount'] === (float) $ad_row['collect_amount'], '"advance received" confirms the order and keeps what the courier collects');
        global $wpdb;
        $ad_pays = $wpdb->get_results($wpdb->prepare("SELECT gateway, amount, status FROM {$wpdb->prefix}bepari_payments WHERE order_id = %d ORDER BY id", $ad_row['id']), ARRAY_A);
        check(count($ad_pays) === 2 && $ad_pays[1]['gateway'] === 'manual_bkash' && $ad_pays[1]['status'] === 'paid' && $ad_pays[0]['status'] !== 'paid', 'the advance has its own payment row; the cash part is still due');
        check(Bepari\Payments\WalletVerifier::method_of($ad_row) === 'manual_bkash', 'the API check looks at the advance wallet');
    }

    $ad_checkout['advance'] = ['mode' => 'fixed', 'amount' => 150, 'who' => 'all'];
    Pages::update($ad_page, ['checkout' => $ad_checkout]);
    Pages::forget_cached($ad_page);
    $ad_fixed = $ad_try([]);
    check($code($ad_fixed) === 'bepari_advance_required' && (float) $ad_fixed->get_error_data()['advance'] === 150.0, 'a set amount, from everyone, also inside Dhaka');

    $ad_checkout['advance'] = ['mode' => 'delivery', 'who' => 'risky'];
    Pages::update($ad_page, ['checkout' => $ad_checkout]);
    Pages::forget_cached($ad_page);
    $ad_phone = '0171298' . wp_rand(1000, 9999);
    $ad_first = $ad_try(['phone' => $ad_phone]);
    $ad_second = $ad_try(['phone' => $ad_phone]);
    $ad_third = $ad_try(['phone' => $ad_phone]);
    check(is_array($ad_first) && is_array($ad_second) && $code($ad_third) === 'bepari_advance_required', 'risky buyers only: a phone ordering a third time in a week is asked for the advance');

    remove_filter('option_bepari_settings', $ad_wallet);
    add_filter('option_bepari_settings', $ad_no_wallet = static function ($value) {
        $value['gateways']['manual_bkash']['number'] = '';
        $value['gateways']['manual_nagad']['number'] = '';
        return $value;
    });
    $ad_checkout['advance'] = ['mode' => 'delivery', 'who' => 'all'];
    Pages::update($ad_page, ['checkout' => $ad_checkout]);
    Pages::forget_cached($ad_page);
    check(is_array($ad_try($ad_sylhet)), 'without a wallet number no advance is asked');
    check(in_array('advance_no_wallet', array_column(Bepari\Pages\Checkup::run(Pages::document($ad_page)), 'code'), true), 'and the look-over before publishing says so');
    remove_filter('option_bepari_settings', $ad_no_wallet);
    wp_delete_post($ad_page, true);
    wp_set_current_user($cc_user_before);

    // ---- The buyer confirms by a link in the SMS ----
    $bc_page = Pages::create('single', 'en', 'Smoke confirm link');
    $bc_checkout = Pages::payload($bc_page)['checkout'];
    $bc_checkout['payments'] = ['cod'];
    Pages::update($bc_page, ['status' => 'publish', 'checkout' => $bc_checkout]);
    $bc_place = static function () use ($checkout, $bc_page) {
        $result = $checkout->place([
            'nonce' => PublicNonce::create(), 'page_id' => $bc_page, 'name' => 'Link Buyer',
            'phone' => '0171297' . wp_rand(1000, 9999), 'division_id' => '6', 'district_id' => '47',
            'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 7', 'payment_method' => 'cod', 'session_id' => 'smokeconfirm' . wp_rand(100, 999),
        ]);
        return is_array($result) ? Orders::find_by_number($result['orderNumber']) : null;
    };
    $bc_row = $bc_place();
    check($bc_row && $bc_row['status'] === 'pending', 'a COD order waits for confirmation');
    $bc_link_off = Bepari\Notify\Sms::message('placed', $bc_row);
    check(is_string($bc_link_off) && !str_contains($bc_link_off, 'bprc='), 'with the setting off, the SMS has no link');
    add_filter('option_bepari_settings', $bc_on = static function ($value) {
        $value['sms']['confirm_link'] = true;
        return $value;
    });
    $bc_link = Bepari\Front\BuyerConfirm::link($bc_row);
    $bc_sms = Bepari\Notify\Sms::message('placed', $bc_row);
    check(str_contains($bc_link, 'bprc=' . $bc_row['order_number'] . '.') && str_ends_with($bc_sms, $bc_link), 'with it on, the "order placed" SMS ends with the link');
    add_filter('option_bepari_settings', $bc_text = static function ($value) {
        $value['sms']['events']['placed']['en'] = 'Order {order}.{confirm} Thanks!';
        return $value;
    });
    check(str_contains(Bepari\Notify\Sms::message('placed', $bc_row), 'Confirm or cancel: ' . $bc_link . ' Thanks!'), '{confirm} puts the link where the seller wrote it');
    remove_filter('option_bepari_settings', $bc_text);
    $bc_code = substr($bc_link, strpos($bc_link, 'bprc=') + strlen('bprc='));
    check(Bepari\Front\BuyerConfirm::order_for(rawurldecode($bc_code))['id'] === $bc_row['id'], 'the link finds its order');
    check(Bepari\Front\BuyerConfirm::order_for($bc_row['order_number'] . '.0000000000') === null && Bepari\Front\BuyerConfirm::order_for($bc_row['order_number']) === null, 'a wrong or missing key finds nothing');
    $bc_html = Bepari\Front\BuyerConfirm::page($bc_row, $bc_code);
    check(str_contains($bc_html, 'value="yes"') && str_contains($bc_html, 'value="no"') && str_contains($bc_html, 'Link Buyer, Road 7') && str_contains($bc_html, 'noindex'), 'the page shows the order, the address and both buttons');
    check(Orders::find((int) $bc_row['id'])['status'] === 'pending', 'opening the page changes nothing');
    check(str_contains(Bepari\Front\BuyerConfirm::page(null, 'x.y'), 'This link is not valid'), 'a bad link says so');
    check(Orders::detail($bc_row)['confirmLink'] === $bc_link, 'the order screen shows the link to send by hand');

    check(Bepari\Front\BuyerConfirm::answer($bc_row, 'yes'), '"Yes" confirms the order');
    $bc_after = Orders::find((int) $bc_row['id']);
    check($bc_after['status'] === 'confirmed' && in_array('The buyer confirmed the order with the SMS link.', array_column(Orders::notes((int) $bc_row['id']), 'note'), true), 'and the order notes say who confirmed it');
    check(!Bepari\Front\BuyerConfirm::answer($bc_after, 'no') && Orders::find((int) $bc_row['id'])['status'] === 'confirmed', 'a confirmed order cannot be cancelled from the link');
    check(str_contains(Bepari\Front\BuyerConfirm::page($bc_after, $bc_code), 'Your order is confirmed') && Bepari\Front\BuyerConfirm::link($bc_after) === '', 'the page then says it is confirmed, and no new link is made');
    $bc_second = $bc_place();
    check($bc_second && Bepari\Front\BuyerConfirm::answer($bc_second, 'no') && Orders::find((int) $bc_second['id'])['status'] === 'cancelled', '"Cancel" cancels a waiting order');
    check(Bepari\Front\BuyerConfirm::link(['status' => 'awaiting_payment', 'order_number' => 'BP-X', 'phone' => '017']) === '', 'an order waiting for its advance gets no link');
    remove_filter('option_bepari_settings', $bc_on);
    wp_delete_post($bc_page, true);

    // ---- The buyer's order tracking page ----
    $tr_page = Pages::create('single', 'en', 'Smoke tracking');
    $tr_checkout = Pages::payload($tr_page)['checkout'];
    $tr_checkout['payments'] = ['cod'];
    Pages::update($tr_page, ['status' => 'publish', 'checkout' => $tr_checkout]);
    $tr_phone = '0171296' . wp_rand(1000, 9999);
    $tr_place = $checkout->place([
        'nonce' => PublicNonce::create(), 'page_id' => $tr_page, 'name' => 'Track Buyer', 'phone' => $tr_phone,
        'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 9',
        'payment_method' => 'cod', 'session_id' => 'smoketrack01',
    ]);
    $tr_row = is_array($tr_place) ? Orders::find_by_number($tr_place['orderNumber']) : null;
    $tr_find = Bepari\Front\TrackOrder::class;
    check($tr_row && $tr_find::find($tr_phone, $tr_row['order_number'])['id'] === $tr_row['id'], 'the page finds an order by phone and order number');
    check($tr_find::find('+88' . $tr_phone, strtolower(substr($tr_row['order_number'], 3)))['id'] === $tr_row['id'], 'a +88 phone and a number without "BP-", in small letters, work too');
    check($tr_find::find('01799999999', $tr_row['order_number']) === null && $tr_find::find($tr_phone, '') === null, 'another phone, or no number, finds nothing');
    $tr_html = $tr_find::body('/x', 'en', ['bpr_track_phone' => $tr_phone, 'bpr_track_number' => $tr_row['order_number']]);
    check(str_contains($tr_html, '<li class="is-now" aria-current="step">Order placed</li>') && str_contains($tr_html, 'Confirm or cancel this order') && str_contains($tr_html, 'Track Buyer') === false, 'a waiting order: first step, a confirm link, and no name or address on show');
    check(str_contains($tr_find::body('/x', 'en', ['bpr_track_phone' => $tr_phone, 'bpr_track_number' => 'BP-000000-ZZZZ']), 'No order matches'), 'a wrong number says so');
    check(str_contains($tr_find::body('/x', 'en', []), 'name="bpr_track_phone"') && !str_contains($tr_find::body('/x', 'en', []), 'bpr-t-result'), 'with nothing asked yet, only the form');
    Orders::update((int) $tr_row['id'], ['status' => 'confirmed']);
    Orders::update((int) $tr_row['id'], ['status' => 'shipped', 'courier' => 'redx', 'tracking_code' => 'RX12345']);
    $tr_ship = $tr_find::order(Orders::find((int) $tr_row['id']), 'en');
    check(str_contains($tr_ship, '<li class="is-done">Confirmed</li>') && str_contains($tr_ship, 'aria-current="step">With the courier') && str_contains($tr_ship, 'RedX') && str_contains($tr_ship, 'redx.com.bd/track-global-parcel/?trackingId=RX12345'), 'a shipped order shows its step, courier, code and the courier\'s tracking link');
    Orders::update((int) $tr_row['id'], ['status' => 'cancelled']);
    check(str_contains($tr_find::order(Orders::find((int) $tr_row['id']), 'bn'), 'এই অর্ডারটি বাতিল হয়েছে'), 'a cancelled order gets a note instead of steps, in Bangla too');
    check(shortcode_exists('bepari_track_order') && str_contains(do_shortcode('[bepari_track_order lang="bn"]'), 'আপনার অর্ডার ট্র্যাক করুন'), 'the shortcode shows the form');
    add_filter('option_bepari_settings', $tr_text = static function ($value) {
        $value['sms']['events']['delivered']['en'] = 'Delivered. Track: {track_page}';
        return $value;
    });
    check(str_contains((string) Bepari\Notify\Sms::message('delivered', $tr_row), '?bprtrack=1&lang=en'), '{track_page} puts the tracking address in an SMS');
    remove_filter('option_bepari_settings', $tr_text);
    wp_delete_post($tr_page, true);

    // ---- A reminder SMS to visitors who left without ordering ----
    $rm = Bepari\Leads\Reminders::class;
    check(!$rm::enabled() && $rm::run() === 0, 'off by default: nothing is sent');
    // No SMS leaves this test: every request to the SMS provider is caught and kept here.
    $rm_sent = [];
    add_filter('pre_http_request', $rm_catch = static function ($pre, $args, $url) use (&$rm_sent) {
        if (str_contains((string) $url, 'bulksmsbd.net')) {
            $rm_sent[] = $args['body'];
            return ['headers' => [], 'body' => '{"response_code":202}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
        }
        return $pre;
    }, 10, 3);
    add_filter('option_bepari_settings', $rm_on = static function ($value) {
        $value['sms']['enabled'] = true;
        $value['sms']['events']['abandoned']['enabled'] = true;
        $value['sms']['reminder_delay'] = 30;
        return $value;
    });
    add_filter('option_bepari_secrets', $rm_key = static function ($value) {
        $value['sms_api_key'] = 'smoke-key';
        return $value;
    });
    $rm_page = Pages::create('single', 'en', 'Smoke reminder');
    $rm_offer = Pages::payload($rm_page)['offer'];
    $rm_offer['productName'] = 'Smoke Honey';
    $rm_checkout = Pages::payload($rm_page)['checkout'];
    $rm_checkout['payments'] = ['cod'];
    Pages::update($rm_page, ['status' => 'publish', 'offer' => $rm_offer, 'checkout' => $rm_checkout]);
    global $wpdb;
    $rm_visit = static function (int $page, string $session) use ($wpdb): void {
        $wpdb->insert(Bepari\Analytics\Tracker::table(), ['page_id' => $page, 'session_id' => $session, 'event_name' => 'page_view', 'created_at' => wp_date('Y-m-d H:i:s', time() - 55 * MINUTE_IN_SECONDS)]);
    };
    $rm_lead = static function (string $phone, int $minutes_ago, bool $visited = true) use ($rm_page, $wpdb, $rm_visit): int {
        if ($visited) {
            $rm_visit($rm_page, 'smokelead' . $phone);
        }
        Bepari\Leads\Repository::capture($rm_page, $phone, 'smokelead' . $phone, 'Lead ' . substr($phone, -2));
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Bepari\Leads\Repository::table() . ' WHERE page_id = %d AND phone = %s', $rm_page, $phone));
        $when = wp_date('Y-m-d H:i:s', time() - $minutes_ago * MINUTE_IN_SECONDS);
        $wpdb->update(Bepari\Leads\Repository::table(), ['created_at' => $when, 'updated_at' => $when], ['id' => $id]);
        return $id;
    };
    $rm_n = wp_rand(100, 999);
    $rm_due = $rm_lead('01712' . $rm_n . '001', 45);
    $rm_new = $rm_lead('01712' . $rm_n . '002', 5);
    $rm_old = $rm_lead('01712' . $rm_n . '003', 60 * 30);
    $rm_ordered = $rm_lead('01712' . $rm_n . '004', 45);
    $rm_blocked = $rm_lead('01712' . $rm_n . '005', 45);
    Bepari\Orders\Repository::insert(['page_id' => 0, 'order_number' => 'BP-SMOKE-' . $rm_n, 'status' => 'pending', 'phone' => '01712' . $rm_n . '004', 'total' => 1], []);
    Bepari\Fraud\Blacklist::add('01712' . $rm_n . '005', 'smoke');
    // The same phone also left its number on another page.
    $rm_visit($id, 'smokeleadother' . $rm_n);
    Bepari\Leads\Repository::capture($id, '01712' . $rm_n . '001', 'smokeleadother' . $rm_n, 'Lead 01');
    $wpdb->query($wpdb->prepare('UPDATE ' . Bepari\Leads\Repository::table() . ' SET created_at = %s WHERE page_id = %d AND phone = %s', wp_date('Y-m-d H:i:s', time() - 50 * MINUTE_IN_SECONDS), $id, '01712' . $rm_n . '001'));
    $rm_row = static fn(int $id) => $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Bepari\Leads\Repository::table() . ' WHERE id = %d', $id), ARRAY_A);

    // Other leads on the site may be due too; only this test's numbers are looked at.
    // (It takes the list as an argument: an arrow function would keep a copy from when it was made.)
    $rm_ours = static fn(array $all): array => array_values(array_filter($all, static fn($body) => str_starts_with((string) $body['number'], '01712' . $rm_n)));
    // Older leads on the test site come first; run until this test's are reached.
    for ($rm_i = 0; $rm_i < 20 && $rm_row($rm_due)['reminded_at'] === null; $rm_i++) {
        $rm::run();
    }
    $rm_mine = $rm_ours($rm_sent);
    check(count($rm_mine) === 1 && $rm_mine[0]['number'] === '01712' . $rm_n . '001', 'one SMS, to the lead that waited long enough, though it left its number on two pages ' . wp_json_encode(array_column($rm_mine, 'number')));
    check(str_contains($rm_mine[0]['message'] ?? '', 'Smoke Honey') && str_contains($rm_mine[0]['message'] ?? '', 'utm_campaign=recovery'), 'the SMS names the product and links back to the page, tagged');
    check($rm_row($rm_due)['reminded_at'] !== null && $rm_row($rm_new)['reminded_at'] === null && $rm_row($rm_old)['reminded_at'] === null, 'too new and too old leads are left alone');
    check((int) $rm_row($rm_ordered)['converted'] === 1 && $rm_row($rm_ordered)['reminded_at'] === null, 'a phone that has ordered since gets no reminder');
    check($rm_row($rm_blocked)['reminded_at'] === null && (int) $rm_row($rm_blocked)['reminder_skipped'] === 1, 'a blocked number is set aside, not shown as reminded');
    $rm::run();
    check(count($rm_ours($rm_sent)) === 1, 'a lead is never reminded twice');

    // The daily cap counts SMS sent, not numbers set aside.
    $rm_today = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Bepari\Leads\Repository::table() . ' WHERE reminded_at >= %s', wp_date('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));
    add_filter('bepari_reminder_daily_cap', $rm_cap = static fn() => $rm_today + 1);
    $rm_fake = [$rm_lead('01712' . $rm_n . '011', 45, false), $rm_lead('01712' . $rm_n . '012', 45, false), $rm_lead('01712' . $rm_n . '013', 45, false)];
    $rm::run();
    check(count($rm_ours($rm_sent)) === 1 && (int) $rm_row($rm_fake[0])['reminder_skipped'] === 1 && $rm_row($rm_fake[0])['reminded_at'] === null, 'numbers with no page visit get no SMS and are not shown as reminded');
    $rm_real = $rm_lead('01712' . $rm_n . '014', 45);
    $rm::run();
    check(count($rm_ours($rm_sent)) === 2 && $rm_row($rm_real)['reminded_at'] !== null, 'they do not use up the daily cap: the real visitor still gets the SMS');
    $rm_over = $rm_lead('01712' . $rm_n . '015', 45);
    $rm::run();
    check(count($rm_ours($rm_sent)) === 2 && $rm_row($rm_over)['reminded_at'] === null && (int) $rm_row($rm_over)['reminder_skipped'] === 0, 'at the cap nothing more goes out, and the lead keeps waiting');
    remove_filter('bepari_reminder_daily_cap', $rm_cap);
    $rm_visit($rm_page, 'smokelead01712' . $rm_n . '011');
    Bepari\Leads\Repository::capture($rm_page, '01712' . $rm_n . '011', 'smokelead01712' . $rm_n . '011', 'Lead 11');
    $rm::run();
    check($rm_row($rm_fake[0])['reminded_at'] !== null && count($rm_ours($rm_sent)) === 4, 'a number typed again on a real visit is considered afresh ' . count($rm_ours($rm_sent)));

    // The reminded visitor comes back and orders.
    $rm_back = $checkout->place([
        'nonce' => PublicNonce::create(), 'page_id' => $rm_page, 'name' => 'Lead 01', 'phone' => '01712' . $rm_n . '001',
        'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 3',
        'payment_method' => 'cod', 'session_id' => 'smokeback' . $rm_n,
    ]);
    $rm_back_row = is_array($rm_back) ? Orders::find_by_number($rm_back['orderNumber']) : null;
    check($rm_back_row && (int) $rm_row($rm_due)['order_id'] === (int) $rm_back_row['id'], 'the order is linked to the reminded lead');
    $rm_stats = $rm::stats();
    check($rm_stats['orders'] >= 1 && $rm_stats['revenue'] >= (float) $rm_back_row['total'] && $rm_stats['reminded'] >= 1, 'the Leads screen counts it as recovered ' . wp_json_encode($rm_stats));

    $rm::ensure_scheduled();
    check((bool) wp_next_scheduled($rm::HOOK), 'switched on, the task is scheduled');
    remove_filter('option_bepari_settings', $rm_on);
    $rm::ensure_scheduled();
    check(!wp_next_scheduled($rm::HOOK), 'switched off, the task is removed');
    check(Bepari\Notify\Sms::message('abandoned', ['language' => 'en']) === null, 'the reminder text is off unless turned on');

    remove_filter('option_bepari_secrets', $rm_key);
    remove_filter('pre_http_request', $rm_catch, 10);
    Bepari\Fraud\Blacklist::remove('01712' . $rm_n . '005');
    $wpdb->delete(Bepari\Orders\Repository::table(), ['order_number' => 'BP-SMOKE-' . $rm_n]);
    $wpdb->query($wpdb->prepare('DELETE FROM ' . Bepari\Leads\Repository::table() . ' WHERE page_id = %d OR phone LIKE %s', $rm_page, '01712' . $rm_n . '%'));
    $wpdb->query($wpdb->prepare('DELETE FROM ' . Bepari\Analytics\Tracker::table() . ' WHERE session_id LIKE %s OR session_id = %s', 'smokelead01712' . $rm_n . '%', 'smokeleadother' . $rm_n));
    wp_delete_post($rm_page, true);

    // ---- Long input, a failed save, and a wallet answer without an amount ----
    $hd_page = Pages::create('single', 'en', 'Smoke hardening');
    $hd_checkout = Pages::payload($hd_page)['checkout'];
    $hd_checkout['payments'] = ['cod'];
    Pages::update($hd_page, ['status' => 'publish', 'checkout' => $hd_checkout]);
    $hd_place = static fn(string $name, string $address, string $phone) => $checkout->place([
        'nonce' => PublicNonce::create(), 'page_id' => $hd_page, 'name' => $name, 'phone' => $phone,
        'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => $address,
        'payment_method' => 'cod', 'session_id' => 'smokehard' . $phone,
    ]);
    $hd_long = $hd_place(str_repeat('অ', 400), str_repeat('road ', 600), '017129' . wp_rand(10000, 99999));
    $hd_row = is_array($hd_long) ? Orders::find_by_number($hd_long['orderNumber']) : null;
    check($hd_row && mb_strlen($hd_row['customer_name']) === 100 && mb_strlen($hd_row['address']) === 1000, 'a very long name and address are cut to length and the order goes through');
    $hd_count = static fn(): int => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Orders::table() . ' WHERE page_id = %d', $hd_page));
    $hd_before = $hd_count();
    $hd_quiet = $wpdb->suppress_errors(true);
    add_filter('query', $hd_break = static fn($q) => str_starts_with(ltrim($q), 'INSERT INTO `' . Orders::items_table() . '`') ? 'INSERT INTO bepari_smoke_no_such_table VALUES (1)' : $q);
    $hd_failed = $hd_place('Broken Save', 'Road 5', '017128' . wp_rand(10000, 99999));
    remove_filter('query', $hd_break);
    $wpdb->suppress_errors($hd_quiet);
    check(is_wp_error($hd_failed) && $hd_count() === $hd_before, 'when a product line cannot be saved, no order is left behind');
    add_filter('pre_transient_bepari_bkash_token', $hd_token = static fn() => 'smoke-token');
    add_filter('option_bepari_secrets', $hd_secret = static fn($v) => ['nagad_verify_url' => 'https://nagad.invalid/verify'] + (array) $v);
    $hd_answer = [];
    add_filter('pre_http_request', $hd_http = static function () use (&$hd_answer) {
        return ['headers' => [], 'body' => wp_json_encode($hd_answer), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
    });
    foreach (['bkash_search' => ['transactionStatus' => 'Completed'], 'nagad_search' => ['status' => 'success']] as $hd_method => $hd_ok) {
        $hd_call = new ReflectionMethod(Bepari\Payments\WalletVerifier::class, $hd_method);
        $hd_call->setAccessible(true);
        $hd_answer = $hd_ok;
        $hd_none = $hd_call->invoke(null, 'SMOKETRX1', 500.0);
        $hd_answer = $hd_ok + ['amount' => '500'];
        $hd_full = $hd_call->invoke(null, 'SMOKETRX1', 500.0);
        check(empty($hd_none['verified']) && !empty($hd_none['terminal']) && !empty($hd_full['verified']), $hd_method . ': paid only when the answer names the amount');
    }
    remove_filter('pre_http_request', $hd_http);
    remove_filter('option_bepari_secrets', $hd_secret);
    remove_filter('pre_transient_bepari_bkash_token', $hd_token);
    wp_delete_post($hd_page, true);

    // ---- The offer after the order ----
    $up = Bepari\Orders\Upsell::class;
    $up_page = Pages::create('single', 'en', 'Smoke upsell');
    $up_doc = Pages::payload($up_page);
    $up_offer = $up_doc['offer'];
    $up_offer['upsell'] = ['enabled' => true, 'name' => 'Smoke Oil Small', 'price' => 200, 'compareAt' => 250, 'minutes' => 30, 'title' => 'One more?'];
    $up_checkout = $up_doc['checkout'];
    $up_checkout['payments'] = ['cod'];
    Pages::update($up_page, ['status' => 'publish', 'offer' => $up_offer, 'checkout' => $up_checkout]);
    $up_place = static function (int $page, string $suffix) use ($checkout) {
        $r = $checkout->place([
            'nonce' => PublicNonce::create(), 'page_id' => $page, 'name' => 'Upsell Buyer', 'phone' => '0171295' . wp_rand(1000, 9999),
            'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 4',
            'payment_method' => 'cod', 'session_id' => 'smokeupsell' . $suffix,
        ]);
        return is_array($r) ? Orders::find_by_number($r['orderNumber']) : null;
    };
    $up_row = $up_place($up_page, '1');
    $up_offer_now = $up_row ? $up::offer_for($up_row) : null;
    check($up_offer_now && $up_offer_now['price'] === 200.0 && $up_offer_now['compareAt'] === 250.0 && $up_offer_now['title'] === 'One more?', 'a fresh order is offered the product');
    $_GET['bpr_order'] = $up_row['order_number'];
    $_GET['bpr_key'] = Renderer::order_key($up_row);
    Pages::forget_cached($up_page);
    $up_thanks = Renderer::article_for_post($up_page);
    unset($_GET['bpr_order'], $_GET['bpr_key']);
    check(str_contains($up_thanks, 'data-upsell ') && str_contains($up_thanks, 'Smoke Oil Small') && str_contains($up_thanks, 'data-upsell-yes'), 'the thank-you message shows the offer card');
    $up_res = $up::accept($up_row);
    $up_after = Orders::find((int) $up_row['id']);
    check(is_array($up_res) && (float) $up_after['total'] === (float) $up_row['total'] + 200 && (float) $up_after['collect_amount'] === (float) $up_row['collect_amount'] + 200, '"Yes" adds the price to the total and to what the courier collects');
    check(count(Orders::items((int) $up_row['id'])) === 2 && $up_after['upsell'] === 'taken' && (int) $up_after['qty'] === (int) $up_row['qty'] + 1, 'the product is a new line on the order');
    check(is_wp_error($up::accept($up_after)) && $up::offer_for($up_after) === null, 'it cannot be added twice');
    $up_no = $up_place($up_page, '2');
    check($up::decline($up_no) && is_wp_error($up::accept(Orders::find((int) $up_no['id']))), '"No, thanks" closes the offer for that order');
    $up_late = $up_place($up_page, '3');
    global $wpdb;
    $wpdb->update(Orders::table(), ['created_at' => wp_date('Y-m-d H:i:s', time() - 40 * MINUTE_IN_SECONDS)], ['id' => (int) $up_late['id']]);
    check($up::offer_for(Orders::find((int) $up_late['id'])) === null, 'after its time the offer is gone');
    $up_ship = $up_place($up_page, '4');
    Orders::update((int) $up_ship['id'], ['status' => 'confirmed']);
    Orders::update((int) $up_ship['id'], ['status' => 'shipped']);
    check($up::offer_for(Orders::find((int) $up_ship['id'])) === null, 'a shipped order gets no offer');
    $up_rest = $up_place($up_page, '5');
    $up_req = static function (array $body): WP_REST_Response {
        $req = new WP_REST_Request('POST', '/bepari/v1/upsell');
        $req->set_header('content-type', 'application/json');
        $req->set_body(wp_json_encode($body + ['nonce' => PublicNonce::create()]));
        return rest_do_request($req);
    };
    check($up_req(['number' => $up_rest['order_number'], 'key' => 'wrong', 'answer' => 'yes'])->get_status() === 403, 'a tap without the order\'s key is refused');
    $up_ok = $up_req(['number' => $up_rest['order_number'], 'key' => Renderer::order_key($up_rest), 'answer' => 'yes']);
    check($up_ok->get_status() === 200 && str_contains((string) ($up_ok->get_data()['message'] ?? ''), 'new total'), 'the tap with the key adds it and says the new total');
    check($up_req(['number' => $up_rest['order_number'], 'key' => Renderer::order_key($up_rest), 'answer' => 'yes'])->get_status() === 409, 'a second tap gets "no longer available"');
    $up_stats = $up::stats($up_page);
    check($up_stats['taken'] === 2 && $up_stats['declined'] === 1, 'the editor counts who took it ' . wp_json_encode($up_stats));

    // A store product: the WooCommerce order gets the line and the stock goes down.
    $up_wc_page = Pages::create('single', 'en', 'Smoke upsell store');
    $up_wc_offer = Pages::payload($up_wc_page)['offer'];
    $up_wc_offer['source'] = 'woocommerce';
    $up_wc_offer['productId'] = $mp_a;
    $up_wc_offer['upsell'] = ['enabled' => true, 'source' => 'woocommerce', 'productId' => $mp_b, 'price' => 200, 'minutes' => 60];
    Pages::update($up_wc_page, ['status' => 'publish', 'offer' => $up_wc_offer, 'checkout' => $up_checkout]);
    $up_wc_row = $up_place($up_wc_page, '6');
    $up_stock = (int) wc_get_product($mp_b)->get_stock_quantity();
    $up_wc_offer_now = $up_wc_row ? $up::offer_for($up_wc_row) : null;
    check($up_wc_offer_now && $up_wc_offer_now['name'] === 'Smoke book B' && $up_wc_offer_now['price'] === 200.0 && $up_wc_offer_now['compareAt'] === 262.0, 'a store product is read live, with the special price below the store price');
    $up_wc_res = $up::accept($up_wc_row);
    $up_wc_order = wc_get_order((int) $up_wc_row['wc_order_id']);
    $up_wc_after = Orders::find((int) $up_wc_row['id']);
    check(is_array($up_wc_res) && count($up_wc_order->get_items()) === 2 && (float) $up_wc_order->get_total() === (float) $up_wc_after['total'] && (float) $up_wc_after['total'] === (float) $up_wc_row['total'] + 200, 'the WooCommerce order gets the line and both totals agree');
    check((int) wc_get_product($mp_b)->get_stock_quantity() === $up_stock - 1, 'the store stock goes down by one');
    $up_custom = Bepari\Pages\Sanitizer::offer(['source' => 'custom', 'upsell' => ['enabled' => true, 'source' => 'woocommerce', 'productId' => $mp_b]]);
    check($up_custom['upsell']['source'] === 'custom' && $up_custom['upsell']['productId'] === 0, 'a page with a written product cannot offer a store product after the order');
    wp_delete_post($up_page, true);
    wp_delete_post($up_wc_page, true);

    // ---- A discount for paying everything now ----
    add_filter('option_bepari_settings', $pp_wallet = static function ($value) {
        $value['gateways']['manual_bkash'] = ['enabled' => true, 'number' => '01700000001', 'instructions' => '', 'auto_verify' => false] + (array) ($value['gateways']['manual_bkash'] ?? []);
        $value['sms']['otp_mode'] = 'off';
        return $value;
    });
    $pp_page = Pages::create('single', 'en', 'Smoke prepaid');
    $pp_checkout = Pages::payload($pp_page)['checkout'];
    $pp_checkout['payments'] = ['cod', 'manual_bkash'];
    $pp_checkout['prepaid'] = ['type' => 'fixed', 'amount' => 50];
    Pages::update($pp_page, ['status' => 'publish', 'checkout' => $pp_checkout]);
    Pages::forget_cached($pp_page);
    $pp_price = (float) Pages::document($pp_page)['offer']['price'];
    $pp_place = static function (int $page, array $more) use ($checkout) {
        $r = $checkout->place($more + [
            'nonce' => PublicNonce::create(), 'page_id' => $page, 'name' => 'Prepaid Buyer', 'phone' => '0171294' . wp_rand(1000, 9999),
            'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 6',
            'payment_method' => 'cod', 'session_id' => 'smokeprepaid' . wp_rand(100, 999),
        ]);
        return is_wp_error($r) ? $r : Orders::find_by_number($r['orderNumber']);
    };
    $pp_trx = static fn(): string => 'PP' . strtoupper(wp_generate_password(8, false, false));
    $pp_cod = $pp_place($pp_page, []);
    $pp_bk = $pp_place($pp_page, ['payment_method' => 'manual_bkash', 'trx_id' => $pp_trx()]);
    check(is_array($pp_cod) && is_array($pp_bk) && (float) $pp_cod['discount'] === 0.0 && (float) $pp_bk['discount'] === 50.0, 'cash on delivery pays the full price; bKash gets the 50 off');
    check(abs((float) $pp_bk['total'] - ((float) $pp_cod['total'] - 50)) < 0.01, 'and its total is 50 lower');
    $pp_stale = $pp_place($pp_page, ['payment_method' => 'manual_bkash', 'trx_id' => $pp_trx(), 'expected_prepaid' => 20]);
    check(is_wp_error($pp_stale) && $pp_stale->get_error_code() === 'bepari_price_changed' && (float) $pp_stale->get_error_data()['prepaid'] === 50.0, 'a page that showed another discount asks to confirm the new total');
    $pp_html = Renderer::article_for_post($pp_page);
    check(str_contains($pp_html, 'value="manual_bkash"') && substr_count($pp_html, 'bpr-pay-save') === 1 && str_contains($pp_html, 'Save ৳50') && str_contains($pp_html, 'data-prepaid-row hidden'), 'the page shows "Save ৳50" beside bKash only, and a hidden summary line');
    $pp_checkout['prepaid'] = ['type' => 'percent', 'amount' => 10];
    Pages::update($pp_page, ['checkout' => $pp_checkout]);
    Pages::forget_cached($pp_page);
    $pp_pct = $pp_place($pp_page, ['payment_method' => 'manual_bkash', 'trx_id' => $pp_trx()]);
    check(is_array($pp_pct) && (float) $pp_pct['discount'] === round($pp_price * 0.1, 2), 'a percentage is taken off the products, not the delivery');
    check(Bepari\Orders\Prepaid::label(['prepaid' => ['type' => 'percent', 'amount' => 10]], 'bn') === '10% ছাড়', 'the label reads "10% ছাড়" in Bangla');
    check(Bepari\Orders\Prepaid::amount(['prepaid' => ['type' => 'fixed', 'amount' => 900]], 'sslcommerz', 480.0) === 480.0, 'a discount never goes below zero');
    check(Bepari\Orders\Prepaid::clean(['type' => 'percent', 'amount' => 90])['amount'] === 50.0, 'a percentage is capped at 50');

    // A store product: the WooCommerce order gets a "Prepaid discount" line and the totals agree.
    $pp_wc = Pages::create('single', 'en', 'Smoke prepaid store');
    $pp_wc_offer = Pages::payload($pp_wc)['offer'];
    $pp_wc_offer['source'] = 'woocommerce';
    $pp_wc_offer['productId'] = $mp_a;
    $pp_checkout['prepaid'] = ['type' => 'fixed', 'amount' => 40];
    Pages::update($pp_wc, ['status' => 'publish', 'offer' => $pp_wc_offer, 'checkout' => $pp_checkout]);
    $pp_wc_row = $pp_place($pp_wc, ['payment_method' => 'manual_bkash', 'trx_id' => $pp_trx()]);
    $pp_wc_order = is_array($pp_wc_row) ? wc_get_order((int) $pp_wc_row['wc_order_id']) : null;
    $pp_fees = $pp_wc_order ? array_map(static fn($fee) => $fee->get_name() . '=' . $fee->get_total(), array_values($pp_wc_order->get_fees())) : [];
    check($pp_wc_order && in_array('Prepaid discount=-40', $pp_fees, true) && (float) $pp_wc_order->get_total() === (float) $pp_wc_row['total'], 'the WooCommerce order has the discount line and the same total ' . wp_json_encode($pp_fees));
    remove_filter('option_bepari_settings', $pp_wallet);
    wp_delete_post($pp_page, true);
    wp_delete_post($pp_wc, true);

    // ---- Columns and shortcodes ----
    $col_clean = Bepari\Pages\Sanitizer::section(['id' => 's_cols0001', 'type' => 'columns', 'props' => [
        'layout' => '1-1-1',
        'columns' => [
            ['blocks' => [
                ['type' => 'text', 'body' => '<p>Hi <script>x()</script><strong>there</strong></p>'],
                ['type' => 'button', 'label' => 'Bad', 'link' => 'javascript:alert(1)'],
                ['type' => 'button', 'label' => 'Reviews', 'link' => '#reviews'],
                ['type' => 'nonsense'],
            ]],
            ['blocks' => array_fill(0, 9, ['type' => 'shortcode', 'code' => '<b>[bpr_smoke_col]</b>'])],
            ['blocks' => [['type' => 'html', 'html' => '<div onclick="x()">ok</div><script>y()</script>'], ['type' => 'shortcode', 'code' => 'hello']]],
            ['blocks' => [['type' => 'text', 'body' => 'fourth']]],
        ],
    ]]);
    $col_c = $col_clean['props']['columns'];
    check(count($col_c) === 3 && Bepari\Pages\Sanitizer::section(['type' => 'columns', 'props' => ['layout' => '9-9']])['props']['layout'] === '1-1', 'three columns for a three-column layout; an unknown layout becomes two');
    check(count($col_c[0]['blocks']) === 3 && !str_contains($col_c[0]['blocks'][0]['body'], 'script') && $col_c[0]['blocks'][1]['link'] === '#bpr-order' && $col_c[0]['blocks'][2]['link'] === '#reviews', 'unknown blocks and scripts are dropped; a javascript: link goes to the order form instead');
    check(count($col_c[1]['blocks']) === 8 && $col_c[1]['blocks'][0]['code'] === '[bpr_smoke_col]', 'at most eight blocks a column; a shortcode keeps only its text');
    check(!str_contains($col_c[2]['blocks'][0]['html'], 'onclick') && !str_contains($col_c[2]['blocks'][0]['html'], 'script') && $col_c[2]['blocks'][1]['code'] === '', 'HTML is cleaned as in an HTML section; text that is not a shortcode is dropped');

    add_shortcode('bpr_smoke_col', static fn() => '<em class="bpr-smoke-short">shortcode ran</em>');
    $col_page = Pages::create('blank', 'en', 'Smoke columns');
    $col_sections = Pages::payload($col_page)['sections'];
    $col_sections[] = ['id' => 's_cols0002', 'type' => 'columns', 'props' => [
        'title' => 'Side by side', 'layout' => '2-1', 'mobileReverse' => true, 'align' => 'center',
        'columns' => [
            ['blocks' => [['type' => 'text', 'body' => '<p>Left text</p>'], ['type' => 'button', 'label' => 'Order', 'link' => '#bpr-order']]],
            ['blocks' => [['type' => 'shortcode', 'code' => '[bpr_smoke_col]'], ['type' => 'image', 'url' => 'https://example.com/a.jpg', 'alt' => 'A jar']]],
        ],
    ]];
    $col_sections[] = ['id' => 's_short001', 'type' => 'shortcode', 'props' => ['code' => '[bepari_track_order lang="en"]']];
    Pages::update($col_page, ['status' => 'publish', 'sections' => $col_sections]);
    Pages::forget_cached($col_page);
    $col_html = Renderer::article_for_post($col_page);
    check(str_contains($col_html, 'bpr-columns bpr-cols-reverse bpr-cols-center') && str_contains($col_html, 'bpr-cols bpr-cols-2_1') && substr_count($col_html, 'class="bpr-col"') === 2, 'the row draws its columns with the chosen widths, order and alignment');
    check(str_contains($col_html, '<em class="bpr-smoke-short">shortcode ran</em>') && str_contains($col_html, 'href="#bpr-order">Order</a>') && str_contains($col_html, 'alt="A jar"'), 'a shortcode in a column runs; the button and the picture are there');
    check(str_contains($col_html, 'bpr-shortcode-section') && str_contains($col_html, 'Track your order'), 'a Shortcode section runs a real shortcode (the tracking form)');
    remove_shortcode('bpr_smoke_col');
    wp_delete_post($col_page, true);

    // ---- Section looks, tabs and the order button ----
    check(Bepari\Region\Phone::normalize('০১৭১২-৩৪৫৬৭৮') === '01712345678' && Bepari\Region\Phone::normalize('+৮৮০১৭১২৩৪৫৬৭৮') === '01712345678', 'a phone typed in Bangla digits is the same number');
    $lk_style = Bepari\Pages\Sanitizer::section(['type' => 'text', 'name' => ' <b>My part</b> ', 'props' => ['body' => 'x'], 'style' => ['width' => 'full', 'align' => 'right', 'space' => 'none', 'pt' => '999', 'pl' => '-5', 'mt' => '-999', 'mb' => '12.6', 'mr' => '1px;color:red']]);
    $lk_s = $lk_style['style'];
    check($lk_s['width'] === 'full' && $lk_s['align'] === 'right' && $lk_s['space'] === 'none', 'width, alignment and no space are kept');
    check($lk_s['pt'] === '400' && $lk_s['pl'] === '0' && $lk_s['mt'] === '-200' && $lk_s['mb'] === '13' && $lk_s['mr'] === '', 'custom padding and margin stay inside their limits, as whole numbers');
    check($lk_style['name'] === 'My part', 'a section keeps its name as plain text');
    $lk_bad = Bepari\Pages\Sanitizer::section(['type' => 'text', 'props' => ['body' => 'x'], 'style' => ['width' => 'huge', 'align' => 'justify']]);
    check($lk_bad['style']['width'] === 'normal' && $lk_bad['style']['align'] === '' && !isset($lk_bad['name']), 'unknown choices fall back; no name, no key');
    $lk_tabs = Bepari\Pages\Sanitizer::section(['type' => 'tabs', 'props' => ['items' => array_merge([['title' => '', 'text' => '']], array_fill(0, 9, ['title' => 'Spec', 'text' => '<i>x</i>']))]]);
    check(count($lk_tabs['props']['items']) === 6, 'tabs: empty ones are dropped, at most six');
    $lk_cols = Bepari\Pages\Sanitizer::section(['type' => 'columns', 'props' => ['layout' => '1', 'gap' => 'wild', 'card' => 'soft', 'columns' => [['blocks' => [
        ['type' => 'badge', 'text' => 'New', 'tone' => 'pink'],
        ['type' => 'spacer', 'size' => 'xxl'],
        ['type' => 'icon', 'icon' => '../x', 'title' => 'Fast'],
        ['type' => 'image', 'url' => 'https://example.com/a.jpg', 'link' => 'javascript:alert(1)'],
        ['type' => 'video', 'url' => 'https://example.com/not-a-video'],
        ['type' => 'heading', 'text' => '<script>x()</script>Hello'],
        ['type' => 'divider'],
    ]]]]])['props'];
    $lk_b = $lk_cols['columns'][0]['blocks'];
    check(Bepari\Pages\Sanitizer::section(['type' => 'columns', 'props' => []])['props']['card'] === '', 'columns without a card choice have none');
    check($lk_cols['gap'] === 'normal' && $lk_cols['card'] === 'soft' && $lk_b[0]['tone'] === 'brand' && $lk_b[1]['size'] === 'm' && $lk_b[2]['icon'] === 'check', 'new column choices fall back when unknown');
    check(!str_contains($lk_b[3]['link'], 'javascript') && $lk_b[4]['url'] === '' && !str_contains($lk_b[5]['text'], '<'), 'new column blocks drop script links, non-video addresses and tags');

    $lk_page = Pages::create('single', 'en', 'Smoke looks');
    $lk_doc = Pages::payload($lk_page);
    $lk_form = array_values(array_filter($lk_doc['sections'], static fn($s) => $s['type'] === 'order_form'))[0];
    $lk_form['props']['stickyLabel'] = 'Buy it now';
    $lk_twin = ['type' => 'tabs', 'props' => ['title' => 'Twin', 'items' => [['title' => 'A', 'text' => 'first'], ['title' => 'B', 'text' => 'second']]]];
    $lk_checkout = $lk_doc['checkout'];
    $lk_checkout['assurance'] = 'Pay <b>when</b> it arrives.';
    Pages::update($lk_page, ['status' => 'publish', 'checkout' => $lk_checkout, 'sections' => [
        $lk_twin + ['id' => 's_tabs0001'],
        $lk_twin + ['id' => 's_tabs0002'],
        ['id' => 's_look0001', 'type' => 'text', 'props' => ['body' => 'look'], 'style' => ['width' => 'wide', 'align' => 'center', 'pt' => '40', 'mb' => '-10']],
        $lk_form,
    ]]);
    Pages::forget_cached($lk_page);
    $lk_html = Renderer::article_for_post($lk_page);
    preg_match_all('~\sid="(bpr-tabs-[^"]+)"~', $lk_html, $lk_ids);
    preg_match_all('~aria-controls="(bpr-tabs-[^"]+)"~', $lk_html, $lk_controls);
    check(count($lk_ids[1]) === 8 && count(array_unique($lk_ids[1])) === 8, 'two copies of a tabs section get their own ids');
    check(count(array_unique($lk_controls[1])) === 4 && array_diff($lk_controls[1], $lk_ids[1]) === [], 'and every tab button points at a panel of its own');
    preg_match('~<section[^>]*data-bpr-sec="s_look0001"[^>]*>~', $lk_html, $lk_tag);
    $lk_tag = $lk_tag[0] ?? '';
    check(str_contains($lk_tag, 'bpr-width-wide') && str_contains($lk_tag, 'bpr-align-center') && str_contains($lk_tag, 'padding-top:40px;') && str_contains($lk_tag, 'margin-bottom:-10px;'), 'the page draws the width, alignment and custom space');
    check(str_contains($lk_html, 'data-ship-hint') && str_contains($lk_html, '<p class="bpr-assurance">Pay when it arrives.</p>'), 'the order button has the delivery line and the promise under it');
    check(str_contains($lk_html, 'href="#bpr-order">Buy it now</a>'), 'the stuck button takes its own text');
    $lk_form['props']['sticky'] = 'off';
    Pages::update($lk_page, ['sections' => [$lk_form]]);
    Pages::forget_cached($lk_page);
    check(!str_contains(Renderer::article_for_post($lk_page), 'bpr-sticky-cta'), 'and can be turned off');
    wp_delete_post($lk_page, true);

    // ---- Written products, required items, section ids and the confirmation ----
    $mx_page = Pages::create('single', 'en', 'Smoke written products');
    $mx_doc = Pages::payload($mx_page);
    $mx_offer = $mx_doc['offer'];
    $mx_offer['source'] = 'custom';
    $mx_offer['multi'] = true;
    $mx_offer['customItems'] = [
        ['id' => 111111, 'name' => 'Honey jar', 'price' => 500, 'regularPrice' => 600, 'required' => true],
        ['id' => 222222, 'name' => 'Spoon', 'price' => 50, 'selected' => true],
        ['id' => 333333, 'name' => 'Gift box', 'price' => 80],
        ['id' => 444444, 'name' => '', 'price' => 10],
    ];
    $mx_offer['bumps'] = [];
    $mx_offer['bump'] = ['enabled' => false];
    $mx_checkout = $mx_doc['checkout'];
    foreach (['division', 'district', 'upazila', 'address'] as $mx_field) {
        $mx_checkout['fields'][$mx_field] = ['enabled' => false, 'required' => false];
    }
    $mx_checkout['payments'] = ['cod'];
    $mx_sections = $mx_doc['sections'];
    $mx_sections[0]['anchor'] = '#my offer!';
    $mx_sections[0]['className'] = '.big-top  "x" big-top';
    $mx_sections[1]['anchor'] = 'myoffer';
    $mx_sections[2]['anchor'] = 'bpr-order';
    Pages::update($mx_page, ['status' => 'publish', 'offer' => $mx_offer, 'checkout' => $mx_checkout, 'sections' => $mx_sections]);
    Pages::forget_cached($mx_page);
    $mx_saved = Pages::payload($mx_page);
    check($mx_saved['offer']['multi'] === true && count($mx_saved['offer']['customItems']) === 4 && count($mx_saved['offer']['items']) === 3, 'written products are kept; the one without a name stays off the page');
    check($mx_saved['offer']['customItems'][0]['selected'] === true, 'a required product is also ticked');
    check($mx_saved['sections'][0]['anchor'] === 'myoffer' && $mx_saved['sections'][1]['anchor'] === 'myoffer-2' && !isset($mx_saved['sections'][2]['anchor']), 'section ids are cleaned, never repeat, and never take Bepari\'s own');
    check($mx_saved['sections'][0]['className'] === 'big-top x', 'classes are cleaned and listed once');
    $mx_html = Renderer::article_for_post($mx_page);
    check(preg_match('~<header[^>]*\sid="myoffer"[^>]*>~', $mx_html, $mx_tag) === 1 && str_contains($mx_tag[0], 'big-top x'), 'the page carries the id and classes');
    check(substr_count($mx_html, 'data-pick="') === 3 && str_contains($mx_html, 'bpr-pick-included') && preg_match('~data-pick="111111">.{0,80}checked disabled~s', $mx_html) === 1, 'cards: the required one is ticked, locked and marked');
    $mx_buy = static fn(array $items, string $phone, array $more = []) => (new Checkout())->place($more + [
        'nonce' => PublicNonce::create(), 'page_id' => $mx_page, 'name' => 'Mira', 'phone' => $phone,
        'payment_method' => 'cod', 'items' => $items, 'session_id' => 'smokemx' . $phone,
    ]);
    $mx_without = $mx_buy([['id' => 222222, 'qty' => 1]], '01712350001');
    check(is_wp_error($mx_without) && $mx_without->get_error_code() === 'bepari_required_item', 'an order without the required product is refused');
    $mx_ok = $mx_buy([['id' => 111111, 'qty' => 2], ['id' => 333333, 'qty' => 1]], '01712350002', ['expected_items_total' => 1080]);
    $mx_order = is_array($mx_ok) ? Orders::find_by_number($mx_ok['orderNumber']) : null;
    $mx_lines = $mx_order ? Orders::items((int) $mx_order['id']) : [];
    check($mx_order && count($mx_lines) === 2 && (float) $mx_order['subtotal'] === 1080.0, 'the order has the written products at their prices');
    $mx_stale = $mx_buy([['id' => 111111, 'qty' => 1]], '01712350003', ['expected_items_total' => 1]);
    check(is_wp_error($mx_stale) && $mx_stale->get_error_code() === 'bepari_price_changed', 'an old price on screen is not charged');
    $mx_template = Bepari\Pages\Library::without_product($mx_saved['offer']);
    check($mx_template['multi'] === true && count($mx_template['customItems']) === 4, 'a saved template keeps written products');

    // Where the buyer lands.
    check(Bepari\Pages\Sanitizer::checkout(['thanks' => ['mode' => 'elsewhere']])['thanks']['mode'] === 'same', 'an unknown confirmation choice means this page');
    $mx_url = $mx_order ? Bepari\Front\Confirmation::url($mx_order) : '';
    check($mx_url !== '' && str_starts_with($mx_url, get_permalink($mx_page)) && str_contains($mx_url, 'bpr_key='), 'the confirmation is on the page itself by default');
    parse_str((string) wp_parse_url($mx_url, PHP_URL_QUERY), $mx_query);
    $mx_get = $_GET;
    $_GET['bpr_order'] = (string) ($mx_query['bpr_order'] ?? '');
    $_GET['bpr_key'] = (string) ($mx_query['bpr_key'] ?? '');
    $mx_same = Renderer::article_for_post($mx_page);
    check(str_contains($mx_same, 'bpr-thanks') && str_contains($mx_same, 'bpr-hero'), 'same page: the confirmation sits among the sections');
    $mx_checkout['thanks'] = ['mode' => 'separate'];
    Pages::update($mx_page, ['checkout' => $mx_checkout]);
    Pages::forget_cached($mx_page);
    $mx_alone = Renderer::article_for_post($mx_page);
    check(str_contains($mx_alone, 'bpr-thanks-only') && !str_contains($mx_alone, 'bpr-hero') && !str_contains($mx_alone, 'bpr-sticky-cta'), 'a screen of its own: only the confirmation');
    $_GET['bpr_key'] = 'wrong';
    check(str_contains(Renderer::article_for_post($mx_page), 'bpr-hero'), 'without the right key the landing page shows as usual');
    $_GET = $mx_get;
    $mx_wp = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Smoke thank you', 'post_content' => 'Thanks!']);
    $mx_checkout['thanks'] = ['mode' => 'page', 'pageId' => $mx_wp];
    Pages::update($mx_page, ['checkout' => $mx_checkout]);
    Pages::forget_cached($mx_page);
    check(str_starts_with(Bepari\Front\Confirmation::url($mx_order), get_permalink($mx_wp)), 'a chosen WordPress page gets the buyer');
    wp_update_post(['ID' => $mx_wp, 'post_status' => 'draft']);
    check(str_starts_with(Bepari\Front\Confirmation::url($mx_order), get_permalink($mx_page)), 'an unpublished page is not used');
    wp_delete_post($mx_wp, true);
    wp_delete_post($mx_page, true);

    // ---- Updates and deleting the plugin ----
    check(Bepari\Activator::code_is_current(), 'all of this version\'s code is loaded, so the upgrade can run');
    check(Options::settings()['remove_data'] === false, 'deleting the plugin keeps the data unless the store turns that on');
    global $wpdb;
    $un_orders = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Orders::table());
    $un_pages = (int) wp_count_posts('bepari_page')->publish;
    if (!defined('WP_UNINSTALL_PLUGIN')) {
        define('WP_UNINSTALL_PLUGIN', 'bepari/bepari.php');
    }
    include BEPARI_DIR . 'uninstall.php';
    wp_cache_flush();
    check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Orders::table()) === $un_orders && (int) wp_count_posts('bepari_page')->publish === $un_pages
        && get_option('bepari_settings') !== false && get_option('bepari_db_version') === Bepari\Activator::DB_VERSION, 'with it off, uninstall keeps orders, pages and settings');

    // ---- Go live ----
    $gl = Bepari\Admin\GoLive::class;
    $gl_state = static function (array $report): array {
        return array_column($report['checks'], 'state', 'id');
    };
    $gl_settings = [];
    $gl_secrets = [];
    add_filter('option_bepari_settings', $gl_s = static function ($value) use (&$gl_settings) {
        $value = array_replace_recursive($value, $gl_settings);
        // This site's own couriers stay out of it.
        $value['couriers']['custom'] = $gl_settings['couriers']['custom'] ?? ['enabled' => false, 'list' => []];
        return $value;
    });
    add_filter('option_bepari_secrets', $gl_k = static function ($value) use (&$gl_secrets) {
        return array_replace((array) $value, $gl_secrets);
    });
    $gl_settings = [
        'sandbox' => true,
        'gateways' => ['cod' => ['enabled' => true], 'manual_bkash' => ['enabled' => true, 'number' => '', 'auto_verify' => true], 'manual_nagad' => ['enabled' => false], 'sslcommerz' => ['enabled' => true]],
        'sms' => ['enabled' => true],
        'couriers' => ['steadfast' => ['enabled' => true], 'pathao' => ['enabled' => true, 'store_id' => ''], 'redx' => ['enabled' => false]],
        'pixels' => ['meta' => '123', 'meta_test' => 'TEST1', 'purchase_when' => 'confirmed'],
    ];
    $gl_secrets = ['sms_api_key' => '', 'sslcommerz_store_id' => '', 'sslcommerz_store_passwd' => '', 'steadfast_api_key' => '', 'steadfast_secret_key' => '', 'courier_webhook_secret' => '', 'meta_capi_token' => '', 'bkash_app_key' => '', 'pathao_client_id' => 'x', 'pathao_client_secret' => 'x', 'pathao_username' => 'x', 'pathao_password' => 'x'];
    $gl_bad = $gl::report();
    $gl_s1 = $gl_state($gl_bad);
    check(!$gl_bad['ready'] && $gl_bad['sandbox'] && $gl_bad['checks'][0]['state'] === 'fail', 'go live: not ready while things are missing, the red ones first');
    check($gl_s1['sandbox'] === 'fail' && $gl_s1['payments_on'] === 'ok' && !isset($gl_s1['wallet_number_bkash']) && !isset($gl_s1['wallet_api_bkash']) && !isset($gl_s1['sslcommerz']), 'test mode is red; with cash on delivery ready, a bKash and an SSLCommerz never set up are no fault');
    check($gl_s1['sms_key'] === 'fail' && $gl_s1['courier_steadfast'] === 'fail' && $gl_s1['courier_pathao'] === 'fail' && !isset($gl_s1['courier_redx']) && !isset($gl_s1['courier_webhook']), 'SMS with no key, couriers with no keys or store');
    check($gl_s1['meta_test'] === 'fail' && $gl_s1['purchase_later'] === 'fail' && $gl_s1['pixels'] === 'ok', 'a Meta test code left in, and later counting without the Conversions API');
    $gl_settings = [
        'sandbox' => false,
        'gateways' => ['cod' => ['enabled' => true], 'manual_bkash' => ['enabled' => true, 'number' => '01711000000', 'auto_verify' => false], 'manual_nagad' => ['enabled' => false], 'sslcommerz' => ['enabled' => false]],
        'sms' => ['enabled' => true],
        'couriers' => ['steadfast' => ['enabled' => true], 'pathao' => ['enabled' => false], 'redx' => ['enabled' => false]],
        'pixels' => ['meta' => '123', 'meta_test' => '', 'purchase_when' => 'confirmed'],
    ];
    $gl_secrets = ['sms_api_key' => 'k', 'steadfast_api_key' => 'k', 'steadfast_secret_key' => 'k', 'courier_webhook_secret' => 'k', 'meta_capi_token' => 'k'];
    $gl_heard = [];
    add_filter('pre_option_bepari_courier_hooks', $gl_h = static function () use (&$gl_heard) {
        return $gl_heard;
    });
    $gl_silent = $gl_state($gl::report());
    $gl_heard = ['steadfast' => ['ok' => time()]];
    $gl_s2 = $gl_state($gl::report());
    remove_filter('pre_option_bepari_courier_hooks', $gl_h);
    check($gl_silent['courier_webhook'] === 'warn', 'a courier never heard from is a warning, until its first update');
    check($gl_s2['sandbox'] === 'ok' && $gl_s2['wallet_number_bkash'] === 'ok' && !isset($gl_s2['wallet_api_bkash']) && $gl_s2['sms_key'] === 'ok' && $gl_s2['courier_steadfast'] === 'ok' && $gl_s2['courier_webhook'] === 'ok' && !isset($gl_s2['meta_test']) && !isset($gl_s2['purchase_later']), 'with the keys in, those checks pass');
    $gl_settings = ['sms' => ['enabled' => false], 'gateways' => ['cod' => ['enabled' => false], 'manual_bkash' => ['enabled' => false], 'manual_nagad' => ['enabled' => false], 'sslcommerz' => ['enabled' => false]]];
    $gl_s3 = $gl_state($gl::report());
    check($gl_s3['sms_off'] === 'warn' && $gl_s3['payments_on'] === 'fail', 'SMS off is a warning; no way to pay stops orders');
    // One courier that works is enough; the shop's own needs only a name.
    $gl_ship = new Bepari\Shipping\Manager();
    $gl_secrets = ['redx_api_key' => 'k', 'steadfast_api_key' => '', 'steadfast_secret_key' => ''];
    $gl_settings = ['couriers' => ['steadfast' => ['enabled' => true], 'pathao' => ['enabled' => false], 'redx' => ['enabled' => true, 'store_id' => ''], 'custom' => ['enabled' => true, 'list' => []]]];
    $gl_c1 = $gl_state($gl::report());
    check($gl_c1['courier_redx'] === 'fail' && $gl_c1['courier_steadfast'] === 'fail' && $gl_c1['courier_custom'] === 'fail' && $gl_ship->available() === [], 'no courier ready: each one that is on is red, and none is offered');
    $gl_own = [Bepari\Shipping\CustomCourier::class, 'clean_setting'];
    $gl_settings['couriers']['custom'] = $gl_own(['enabled' => true, 'list' => [['name' => 'Sundarban', 'track_url' => 'https://track.example.com/?c={code}'], ['name' => 'AJR'], ['name' => 'ajr'], ['name' => ' ']]], []);
    [$own_a, $own_b] = array_column($gl_settings['couriers']['custom']['list'], 'id');
    $gl_c2 = $gl_state($gl::report());
    check($gl_c2['courier_custom'] === 'ok' && !isset($gl_c2['courier_redx']) && !isset($gl_c2['courier_steadfast']) && !isset($gl_c2['courier_webhook']) && $gl_ship->available() === [$own_a, $own_b], 'with own couriers added, the others are no fault and only these are offered, each once');
    global $wpdb;
    $own_now = current_time('mysql');
    $wpdb->insert(Orders::table(), ['order_number' => 'BP-OWN-' . wp_rand(1000, 9999), 'status' => 'confirmed', 'customer_name' => 'Own', 'phone' => '01711000009', 'address' => 'Road 1', 'total' => 500, 'collect_amount' => 500, 'payment_method' => 'cod', 'created_at' => $own_now, 'updated_at' => $own_now]);
    $own_id = (int) $wpdb->insert_id;
    $own_booked = $gl_ship->book($own_id, $own_a, false, ' SB 123 ');
    $own_row = Orders::find($own_id);
    check(is_array($own_booked) && $own_booked['courierName'] === 'Sundarban' && $own_row['status'] === 'shipped' && $own_row['courier'] === $own_a && $own_row['tracking_code'] === 'SB 123', 'an order goes out with the own courier and its tracking code');
    check(Bepari\Notify\Sms::track_link($own_a, 'SB 123', '') === 'https://track.example.com/?c=SB%20123', 'the buyer gets the shop\'s tracking link');
    check(str_contains(Bepari\Front\TrackOrder::order($own_row, 'en'), 'Sundarban'), 'the tracking page names the own courier');
    check(is_wp_error($gl_ship->book($own_id, $own_b)), 'it cannot be sent twice');
    check(Orders::update($own_id, ['status' => 'delivered']) && Orders::find($own_id)['status'] === 'delivered', 'the shop marks it delivered itself');
    $own_less = $gl_own(['enabled' => true, 'list' => [['id' => $own_b, 'name' => 'AJR Express']]], $gl_settings['couriers']['custom']);
    $gl_settings['couriers']['custom'] = $own_less;
    check($gl_ship->available() === [$own_b] && Orders::detail(Orders::find($own_id))['courierName'] === 'Sundarban', 'a removed courier is not offered, but its old orders keep the name');
    check(array_column($gl_own(['enabled' => true, 'list' => [['name' => 'sundarban']]], $own_less)['list'], 'id')[0] === $own_a, 'added again, it is the same courier');
    $own_old = $gl_own(null, ['enabled' => true, 'name' => 'Janani', 'track_url' => '']);
    remove_filter('option_bepari_settings', $gl_s);
    $own_before = get_option('bepari_settings');
    update_option('bepari_settings', array_replace((array) $own_before, ['couriers' => ['custom' => ['enabled' => true, 'name' => 'Janani', 'track_url' => '']]]));
    Bepari\Options::update_settings(['store_name' => 'Own courier check']);
    check(array_column(Bepari\Shipping\CustomCourier::listed(), 'name') === ['Janani'], 'saving another setting leaves it alone');
    update_option('bepari_settings', $own_before);
    add_filter('option_bepari_settings', $gl_s);
    check($own_old['enabled'] && $own_old['list'][0]['id'] === 'custom' && $own_old['list'][0]['name'] === 'Janani', 'the single courier of 0.6.9 is kept');
    $wpdb->delete(Orders::table(), ['id' => $own_id]);
    $gl_clean = [Bepari\Shipping\CustomCourier::class, 'clean_url'];
    check($gl_clean('javascript:alert(1)') === '' && $gl_clean('shop.example.com/t/{code}') === 'https://shop.example.com/t/{code}' && $gl_clean('') === '', 'a tracking link must be a web address');
    $gl_pay = new Bepari\Payments\Manager();
    $gl_all = Bepari\Payments\Manager::METHODS;
    $gl_secrets = ['sslcommerz_store_id' => '', 'sslcommerz_store_passwd' => ''];
    $gl_settings = ['gateways' => ['cod' => ['enabled' => false], 'manual_bkash' => ['enabled' => true, 'number' => ''], 'manual_nagad' => ['enabled' => true, 'number' => ''], 'sslcommerz' => ['enabled' => true]]];
    $gl_s4 = $gl_state($gl::report());
    check($gl_s4['payments_on'] === 'fail' && !isset($gl_s4['wallet_number_nagad']) && $gl_pay->available($gl_all) === [], 'methods that are on but not one set up: one red error, and none is offered');
    $gl_settings['gateways']['manual_bkash']['number'] = '01711000000';
    $gl_s5 = $gl_state($gl::report());
    check($gl_s5['payments_on'] === 'ok' && $gl_s5['wallet_number_bkash'] === 'ok' && !isset($gl_s5['wallet_number_nagad']) && !isset($gl_s5['sslcommerz']) && $gl_pay->available($gl_all) === ['manual_bkash'], 'bKash set up: no error about Nagad or SSLCommerz, and buyers are offered bKash only');
    $gl_settings['gateways']['manual_nagad']['number'] = '0171100';
    $gl_secrets['sslcommerz_store_id'] = 'shop';
    $gl_s6 = $gl_state($gl::report());
    check($gl_s6['wallet_number_nagad'] === 'fail' && $gl_s6['sslcommerz'] === 'fail' && $gl_pay->available($gl_all) === ['manual_bkash'], 'a mistyped number and half the SSLCommerz keys stay red, and are not offered');
    remove_filter('option_bepari_settings', $gl_s);
    remove_filter('option_bepari_secrets', $gl_k);
    $gl_user = get_current_user_id();
    wp_set_current_user(0);
    check(in_array(rest_do_request(new WP_REST_Request('GET', '/bepari/v1/go-live'))->get_status(), [401, 403], true), 'only the shop can read the checklist');
    wp_set_current_user($gl_user);

    // ---- Scheduled tasks running late ----
    $cw = Bepari\Support\CronWatch::class;
    $cw_before = get_option($cw::OPTION);
    $cw::ensure_scheduled(); // the uninstall check above cleared it
    check((bool) wp_next_scheduled($cw::HOOK), 'the heartbeat task is scheduled');
    $cw_now = time();
    $cw_set = static function (array $value) use ($cw): void {
        update_option($cw::OPTION, $value, false);
    };
    $cw_set(['started' => $cw_now - 600, 'last' => $cw_now - 300, 'gaps' => []]);
    check($cw::status($cw_now)['state'] === 'new', 'watched for ten minutes: too early to say');
    $cw_set(['started' => $cw_now - DAY_IN_SECONDS, 'last' => $cw_now - 300, 'gaps' => []]);
    check($cw::status($cw_now)['state'] === 'ok', 'regular beats: on time');
    $cw_set(['started' => $cw_now - DAY_IN_SECONDS, 'last' => $cw_now - 2 * HOUR_IN_SECONDS, 'gaps' => []]);
    $cw_s = $cw::status($cw_now);
    check($cw_s['state'] === 'late' && $cw_s['silent'] === 120, 'two hours without a beat: late');
    $cw_set(['started' => $cw_now - DAY_IN_SECONDS, 'last' => $cw_now - 3 * HOUR_IN_SECONDS, 'gaps' => []]);
    $cw::beat($cw_now);
    $cw_s = $cw::status($cw_now);
    check($cw_s['state'] === 'late' && $cw_s['worst'] === 180 && $cw_s['silent'] === 0, 'running again, but a long wait in the last day is remembered');
    check($cw::status($cw_now + 25 * HOUR_IN_SECONDS)['silent'] > 30, 'and the memory of the gap is only a day long');
    $cw_set(['started' => $cw_now - 3 * DAY_IN_SECONDS, 'last' => $cw_now - 600, 'gaps' => [[$cw_now - 2 * DAY_IN_SECONDS, 7200]]]);
    check($cw::status($cw_now)['state'] === 'ok', 'a gap older than a day no longer counts');
    $cw_set(['started' => $cw_now, 'last' => 0, 'gaps' => []]);
    $cw::beat($cw_now + 600);
    check($cw::status($cw_now + 600)['silent'] === 0, 'the first beat is recorded');
    check(str_contains($cw::status()['command'], 'wp-cron.php') && str_contains($cw::status()['define'], 'DISABLE_WP_CRON'), 'with the cron command and the config line to copy');
    $cw_settings = ['sms' => ['enabled' => true, 'events' => ['abandoned' => ['enabled' => true]]]];
    add_filter('option_bepari_settings', $cw_f = static function ($value) use (&$cw_settings) {
        return array_replace_recursive($value, $cw_settings);
    });
    $cw_set(['started' => $cw_now - DAY_IN_SECONDS, 'last' => $cw_now - 2 * HOUR_IN_SECONDS, 'gaps' => []]);
    $cw_report = array_column(Bepari\Admin\GoLive::report()['checks'], 'state', 'id');
    check(($cw_report['cron'] ?? '') === 'warn', 'go live warns when a reminder SMS is on and tasks are late');
    $cw_settings = ['sms' => ['enabled' => false], 'gateways' => ['manual_bkash' => ['auto_verify' => false], 'manual_nagad' => ['auto_verify' => false]]];
    check(!isset(array_column(Bepari\Admin\GoLive::report()['checks'], 'state', 'id')['cron']), 'and says nothing when no task needs to be on time');
    remove_filter('option_bepari_settings', $cw_f);
    if ($cw_before !== false) {
        update_option($cw::OPTION, $cw_before, false);
    }

    // ---- An old start-up error does not stay ----
    $se_user = get_current_user_id();
    $se_show = static function (): string {
        ob_start();
        bepari_activation_notice();
        return (string) ob_get_clean();
    };
    update_option('bepari_activation_error', 'Something broke', false);
    wp_set_current_user(0);
    check($se_show() === '' && get_option('bepari_activation_error') === 'Something broke', 'a visitor neither sees nor uses up a start-up error');
    wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
    check(str_contains($se_show(), 'Bepari: Something broke') && $se_show() === '', 'an administrator sees it once, and it does not stay');
    wp_set_current_user($se_user);

    // ---- The page link follows the title until it is chosen or published ----
    $sl_id = Pages::create('single', 'en', 'Alpha offer');
    $sl_name = static fn () => get_post_field('post_name', $sl_id);
    $sl_save = static function (array $input) use ($sl_id, $sl_name) {
        // The editor sends the link it holds with every save.
        return Pages::update($sl_id, $input + ['slug' => $sl_name()]);
    };
    check($sl_name() === 'alpha-offer', 'a new page takes its link from its title');
    $sl_save(['title' => 'Beta offer']);
    check($sl_name() === 'beta-offer', 'a draft\'s link follows a new title');
    $sl_save(['title' => 'Beta offer', 'sections' => Pages::document($sl_id)['sections']]);
    check($sl_name() === 'beta-offer', 'saving without a new title changes nothing');
    $sl_save(['title' => 'সরিষার তেল']);
    check(rawurldecode($sl_name()) === 'সরিষার-তেল' || str_starts_with(rawurldecode($sl_name()), 'সরিষার-তেল'), 'a Bangla title makes a Bangla link');
    Pages::update($sl_id, ['title' => 'সরিষার তেল', 'slug' => 'my-own-link']);
    check($sl_name() === 'my-own-link', 'a link typed by hand is used');
    $sl_save(['title' => 'Gamma offer']);
    check($sl_name() === 'my-own-link', 'and then no longer follows the title');
    $sl_other = Pages::create('single', 'en', 'Delta offer');
    Pages::update($sl_other, ['title' => 'Delta offer', 'slug' => get_post_field('post_name', $sl_other)]);
    Pages::update($sl_other, ['title' => 'Epsilon offer', 'slug' => get_post_field('post_name', $sl_other), 'status' => 'publish']);
    $sl_live = get_post_field('post_name', $sl_other);
    Pages::update($sl_other, ['title' => 'Zeta offer', 'slug' => $sl_live, 'status' => 'publish']);
    Pages::update($sl_other, ['title' => 'Eta offer', 'slug' => $sl_live, 'status' => 'draft']);
    check($sl_live === 'delta-offer' && get_post_field('post_name', $sl_other) === $sl_live, 'once published, the link stays, even when the page goes back to draft');
    $sl_dup = Pages::create('single', 'en', 'Theta offer');
    Pages::update($sl_dup, ['title' => 'Iota offer', 'slug' => get_post_field('post_name', $sl_dup)]);
    $sl_same = Pages::create('single', 'en', 'Iota offer');
    check(get_post_field('post_name', $sl_dup) === 'iota-offer' && get_post_field('post_name', $sl_same) === 'iota-offer-2', 'two drafts never share a link');
    foreach ([$sl_id, $sl_other, $sl_dup, $sl_same] as $sl_page) {
        wp_delete_post($sl_page, true);
    }

    // ---- Old data cleanup ----
    $cl = Bepari\Support\Cleanup::class;
    global $wpdb;
    $cl_events = Bepari\Analytics\Tracker::table();
    $cl_leads = Bepari\Leads\Repository::table();
    $cl_ago = static fn (int $days): string => wp_date('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    $wpdb->query("DELETE FROM {$cl_events} WHERE session_id LIKE 'bprcl-%'"); // phpcs:ignore
    $wpdb->query("DELETE FROM {$cl_leads} WHERE name LIKE 'BPRCL %'"); // phpcs:ignore
    foreach ([['old', 200], ['mid', 100], ['new', 5]] as [$cl_tag, $cl_days]) {
        $wpdb->insert($cl_events, ['page_id' => 0, 'event_name' => 'page_view', 'session_id' => 'bprcl-' . $cl_tag, 'created_at' => $cl_ago($cl_days)]);
        $wpdb->insert($cl_leads, ['page_id' => 0, 'phone' => '01711880000', 'name' => 'BPRCL ' . $cl_tag, 'created_at' => $cl_ago($cl_days), 'updated_at' => $cl_ago($cl_days)]);
    }
    $cl_orders = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Orders::table());
    $cl_has = static fn (string $table, string $column, string $like): int => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE %i LIKE %s', $table, $column, $like));
    check($cl::days() === ['events' => 180, 'leads' => 180], 'by default page views and unfinished orders are kept 180 days');
    $cl_before = $cl::status();
    check($cl_before['pending']['events'] >= 1 && $cl_before['pending']['leads'] >= 1, 'the screen can say how much is due');
    $cl_ran = $cl::run();
    check($cl_ran['events'] >= 1 && $cl_ran['leads'] >= 1 && $cl_has($cl_events, 'session_id', 'bprcl-old') === 0 && $cl_has($cl_leads, 'name', 'BPRCL old') === 0, 'a run removes what is older than the limit');
    check($cl_has($cl_events, 'session_id', 'bprcl-mid') === 1 && $cl_has($cl_events, 'session_id', 'bprcl-new') === 1 && $cl_has($cl_leads, 'name', 'BPRCL mid') === 1 && $cl_has($cl_leads, 'name', 'BPRCL new') === 1, 'and keeps what is newer');
    check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Orders::table()) === $cl_orders, 'orders are never touched');
    check($cl::status()['last']['events'] === $cl_ran['events'] && $cl::status()['pending'] === ['events' => 0, 'leads' => 0], 'the last run is remembered and nothing is left due');
    add_filter('option_bepari_settings', $cl_s = static function ($value) {
        $value['cleanup'] = ['events_days' => 90, 'leads_days' => 0];
        return $value;
    });
    $cl_90 = $cl::run();
    check($cl_90['events'] >= 1 && $cl_has($cl_events, 'session_id', 'bprcl-mid') === 0 && $cl_has($cl_events, 'session_id', 'bprcl-new') === 1 && $cl_has($cl_leads, 'name', 'BPRCL mid') === 1 && $cl_90['leads'] === 0, '90 days takes the 100-day-old page view; "for ever" leaves the unfinished orders alone');
    remove_filter('option_bepari_settings', $cl_s);
    $cl_saved = Options::update_settings(['cleanup' => ['events_days' => 7, 'leads_days' => 365]]);
    check($cl_saved['cleanup'] === ['events_days' => 180, 'leads_days' => 365], 'a limit that is not on the list becomes the default');
    Options::update_settings(['cleanup' => ['events_days' => 180, 'leads_days' => 180]]);
    $cl::ensure_scheduled();
    check((bool) wp_next_scheduled($cl::HOOK) && wp_get_schedule($cl::HOOK) === 'daily', 'the cleanup is a daily task');
    check((bool) $wpdb->get_row("SHOW INDEX FROM {$cl_events} WHERE Key_name = 'created_at'"), 'page views have an index on their date');
    $cl_user = get_current_user_id();
    wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
    $wpdb->insert($cl_events, ['page_id' => 0, 'event_name' => 'page_view', 'session_id' => 'bprcl-old', 'created_at' => $cl_ago(400)]);
    check(rest_do_request(new WP_REST_Request('GET', '/bepari/v1/cleanup'))->get_data()['pending']['events'] >= 1, 'REST: the due figures');
    check(rest_do_request(new WP_REST_Request('POST', '/bepari/v1/cleanup/run'))->get_data()['last']['events'] >= 1 && $cl_has($cl_events, 'session_id', 'bprcl-old') === 0, 'REST: clean now');
    wp_set_current_user(0);
    check(in_array(rest_do_request(new WP_REST_Request('POST', '/bepari/v1/cleanup/run'))->get_status(), [401, 403], true), 'only the shop owner can clean');
    wp_set_current_user($cl_user);
    $wpdb->query("DELETE FROM {$cl_events} WHERE session_id LIKE 'bprcl-%'"); // phpcs:ignore
    $wpdb->query("DELETE FROM {$cl_leads} WHERE name LIKE 'BPRCL %'"); // phpcs:ignore

    // ---- A buyer's data: find, copy, erase ----
    $pd = Bepari\Privacy\PersonalData::class;
    global $wpdb;
    $pd_orders = Orders::table();
    $pd_phone = '01711990011';
    $pd_other = '01711990022';
    $wpdb->query("DELETE FROM {$pd_orders} WHERE order_number LIKE 'BPRPRIV-%'"); // phpcs:ignore
    $pd_now = current_time('mysql');
    $pd_row = static fn (string $number, string $status, string $phone, string $email) => [
        'order_number' => $number, 'status' => $status, 'customer_name' => 'Rahim Uddin', 'phone' => $phone, 'email' => $email,
        'district_name' => 'Dhaka', 'address' => 'House 5, Road 7', 'total' => 1250, 'customer_note' => 'Call after 5pm',
        'attribution' => '{"utm_source":"facebook","cip":"203.0.113.9","cua":"TestBrowser/1.0"}', 'session_id' => 'sess-priv',
        'extra' => '[{"label":"Size","value":"XL"}]', 'created_at' => $pd_now, 'updated_at' => $pd_now,
    ];
    $wpdb->insert($pd_orders, $pd_row('BPRPRIV-1', 'delivered', $pd_phone, 'rahim@example.com'));
    $pd_id1 = (int) $wpdb->insert_id;
    $wpdb->insert($pd_orders, $pd_row('BPRPRIV-2', 'pending', $pd_phone, 'rahim@example.com'));
    $pd_id2 = (int) $wpdb->insert_id;
    $wpdb->insert($pd_orders, $pd_row('BPRPRIV-3', 'delivered', $pd_phone, ''));
    $pd_id3 = (int) $wpdb->insert_id;
    $wpdb->insert($pd_orders, $pd_row('BPRPRIV-4', 'delivered', $pd_other, 'other@example.com'));
    $pd_id4 = (int) $wpdb->insert_id;
    $wpdb->insert(Orders::payments_table(), ['order_id' => $pd_id1, 'gateway' => 'sslcommerz', 'raw_response' => '{"cus_name":"Rahim Uddin"}', 'created_at' => $pd_now, 'updated_at' => $pd_now]);
    Orders::add_note($pd_id1, 'Rahim asked to deliver to the office');
    $wpdb->insert(Bepari\Leads\Repository::table(), ['page_id' => 0, 'phone' => $pd_phone, 'name' => 'Rahim', 'created_at' => $pd_now, 'updated_at' => $pd_now]);
    $wpdb->insert(Bepari\Leads\Repository::table(), ['page_id' => 0, 'phone' => $pd_other, 'name' => 'Someone else', 'created_at' => $pd_now, 'updated_at' => $pd_now]);
    $pd_review = wp_insert_comment(['comment_post_ID' => 1, 'comment_author' => 'Rahim', 'comment_content' => 'Good cloth', 'comment_type' => 'review', 'comment_approved' => 1]);
    update_comment_meta($pd_review, '_bepari_order', $pd_id1);
    Bepari\Support\Failures::add('sms', '1007', ['phone' => $pd_phone, 'order_id' => $pd_id1]);
    Bepari\Support\Failures::add('sms', '1007', ['phone' => $pd_other]);

    $pd_by_email = $pd::find('Rahim@Example.com', '');
    check(array_column($pd_by_email['orders'], 'order_number') === ['BPRPRIV-1', 'BPRPRIV-2'] && count($pd_by_email['leads']) === 1 && $pd_by_email['leads'][0]['phone'] === $pd_phone, 'by email: that email\'s orders, and the unfinished orders on their phone; not another buyer');
    $pd_by_phone = $pd::find('', '+880 1711-990011');
    check(array_column($pd_by_phone['orders'], 'order_number') === ['BPRPRIV-1', 'BPRPRIV-2', 'BPRPRIV-3'], 'by phone, written any way: also the order that has no email');
    check($pd::find('', '')['orders'] === [] && $pd::find('not an email', '')['orders'] === [], 'nothing typed finds nothing');
    check($pd::resolve('BPRPRIV-3') === ['email' => '', 'phone' => $pd_phone] && $pd::resolve('a@b.com')['email'] === 'a@b.com', 'an order number leads to its phone; an @ is an email');

    $pd_groups = $pd::export($pd_by_phone);
    $pd_text = wp_json_encode($pd_groups);
    check(count($pd_groups) === 5 && str_contains($pd_text, '203.0.113.9') && str_contains($pd_text, 'House 5') && str_contains($pd_text, 'facebook') && str_contains($pd_text, 'Good cloth') && str_contains($pd_text, 'Size'), 'the copy has the orders, the unfinished order, the review, the address, IP and campaign');
    $pd_wp = $pd::wp_export('rahim@example.com');
    check($pd_wp['done'] && count($pd_wp['data']) === 4 && isset(apply_filters('wp_privacy_personal_data_exporters', [])['bepari']) && isset(apply_filters('wp_privacy_personal_data_erasers', [])['bepari']), 'WordPress\'s own export tool includes Bepari');

    $pd_done = $pd::wp_erase('rahim@example.com');
    check($pd_done['items_removed'] && $pd_done['items_retained'] && count($pd_done['messages']) === 1 && str_contains($pd_done['messages'][0], 'BPRPRIV-2'), 'erasing keeps the open order and says so');
    $pd_one = Orders::find($pd_id1);
    check($pd_one['customer_name'] === '[erased]' && $pd_one['phone'] === '' && $pd_one['email'] === '' && $pd_one['address'] === '' && $pd_one['customer_note'] === '' && $pd_one['attribution'] === '' && $pd_one['session_id'] === '' && $pd_one['extra'] === '', 'a finished order loses every personal detail');
    check((float) $pd_one['total'] === 1250.0 && $pd_one['status'] === 'delivered' && $pd_one['district_name'] === 'Dhaka' && $pd_one['order_number'] === 'BPRPRIV-1', 'and keeps what the books and reports need');
    check(Orders::notes($pd_id1) !== [] && count(Orders::notes($pd_id1)) === 1 && Orders::notes($pd_id1)[0]['note'] === 'Personal data erased.', 'its notes are replaced by one line saying so');
    // get_var() answers null for an empty text, so the row itself is read.
    $pd_pay = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE order_id = %d', Orders::payments_table(), $pd_id1), ARRAY_A);
    check(is_array($pd_pay) && $pd_pay['raw_response'] === '' && $pd_pay['gateway'] === 'sslcommerz', 'the payment replies are cleared');
    check(Orders::find($pd_id2)['customer_name'] === 'Rahim Uddin' && Orders::find($pd_id2)['phone'] === $pd_phone, 'the open order is untouched');
    check((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE phone = %s', Bepari\Leads\Repository::table(), $pd_phone)) === 0 && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE phone = %s', Bepari\Leads\Repository::table(), $pd_other)) === 1, 'the unfinished orders go, another buyer\'s stay');
    $pd_comment = get_comment($pd_review);
    check($pd_comment->comment_author === 'Anonymous' && $pd_comment->comment_content === 'Good cloth', 'the review keeps its words and loses the name');
    check(array_column(Bepari\Support\Failures::all(), 'phone') === [$pd_other], 'the failure log forgets this buyer, not others');
    check(Orders::find($pd_id4)['customer_name'] === 'Rahim Uddin' && Orders::find($pd_id3)['customer_name'] === 'Rahim Uddin', 'an order not asked for stays; a phone-only order is not reached by an email request');

    $pd_again = $pd::erase($pd::find('', $pd_phone));
    check($pd_again['removed'] === 1 && $pd_again['retained'] === 1, 'erasing by phone takes the phone-only order and again keeps the open one');
    $wpdb->update($pd_orders, ['status' => 'cancelled'], ['id' => $pd_id2]);
    check($pd::erase($pd::find('rahim@example.com', ''))['removed'] === 1 && Orders::find($pd_id2)['phone'] === '', 'once the order is closed it can be erased too');

    $pd_user = get_current_user_id();
    $pd_admin = (int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0];
    wp_set_current_user($pd_admin);
    $pd_req = new WP_REST_Request('POST', '/bepari/v1/privacy/find');
    $pd_req->set_param('query', 'BPRPRIV-4');
    $pd_sum = rest_do_request($pd_req)->get_data();
    check(count($pd_sum['orders']) === 1 && $pd_sum['orders'][0]['erasable'] && $pd_sum['leads'] === 1, 'the screen finds a buyer by order number');
    $pd_req = new WP_REST_Request('POST', '/bepari/v1/privacy/export');
    $pd_req->set_param('query', $pd_other);
    check(count(rest_do_request($pd_req)->get_data()['groups']) === 2, 'and downloads a copy');
    $pd_req = new WP_REST_Request('POST', '/bepari/v1/privacy/erase');
    $pd_req->set_param('query', $pd_other);
    $pd_out = rest_do_request($pd_req)->get_data();
    check($pd_out['removed'] === 2 && $pd_out['summary']['orders'] === [] && Orders::find($pd_id4)['email'] === '', 'and erases');
    wp_set_current_user(0);
    check(in_array(rest_do_request(new WP_REST_Request('POST', '/bepari/v1/privacy/erase'))->get_status(), [401, 403], true), 'only the shop owner can erase');
    wp_set_current_user($pd_user);
    $pd_policy = wp_json_encode(array_map(static fn () => 1, [])) . (new ReflectionMethod(Bepari\Admin\Privacy::class, 'content'))->invoke(new Bepari\Admin\Privacy());
    check(str_contains($pd_policy, 'Delivery problems'), 'the suggested policy text mentions the failure log');

    $wpdb->query("DELETE FROM {$pd_orders} WHERE order_number LIKE 'BPRPRIV-%'"); // phpcs:ignore
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE order_id IN (%d, %d, %d, %d)', Orders::notes_table(), $pd_id1, $pd_id2, $pd_id3, $pd_id4));
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE order_id IN (%d, %d, %d, %d)', Orders::payments_table(), $pd_id1, $pd_id2, $pd_id3, $pd_id4));
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE name IN (%s, %s)', Bepari\Leads\Repository::table(), 'Rahim', 'Someone else'));
    wp_delete_comment($pd_review, true);
    Bepari\Support\Failures::clear();

    // ---- Failure log ----
    $fl = Bepari\Support\Failures::class;
    $sb = Bepari\Notify\SmsBalance::class;
    $sms_class = Bepari\Notify\Sms::class;
    $fl_before = get_option($fl::OPTION);
    $sb_before = get_option($sb::OPTION);
    $fl::clear();
    $sb::forget();
    $fl_answer = '{"response_code":1007,"error_message":"Balance Insufficient"}';
    $fl_calls = [];
    add_filter('pre_http_request', $fl_catch = static function ($pre, $args, $url) use (&$fl_answer, &$fl_calls) {
        if (str_contains((string) $url, 'bulksmsbd.net')) {
            $fl_calls[] = ['url' => (string) $url, 'blocking' => $args['blocking']];
            // A send that does not wait never sees the answer.
            if ($fl_answer === null && $args['blocking']) {
                return new WP_Error('http_request_failed', 'timed out with key SECRETKEY123');
            }
            return ['headers' => [], 'body' => (string) $fl_answer, 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
        }
        return $pre;
    }, 10, 3);
    add_filter('option_bepari_settings', $fl_s = static function ($value) {
        $value['sms']['enabled'] = true;
        $value['sms']['low_balance'] = 100;
        return $value;
    });
    add_filter('option_bepari_secrets', $fl_k = static function ($value) {
        return array_replace((array) $value, ['sms_api_key' => 'SECRETKEY123']);
    });
    check($sms_class::mode() === 'wait', 'a command line or scheduled task waits for the SMS provider');
    $fl_sent = $sms_class::send('01711000000', 'hello', ['context' => 'placed', 'order_id' => 999001, 'order' => 'BP-1']);
    $fl_rows = $fl::all();
    check(!$fl_sent && count($fl_rows) === 1 && $fl_rows[0]['code'] === '1007' && $fl_rows[0]['phone'] === '01711000000' && $fl_rows[0]['order'] === 'BP-1', 'a refusal inside an HTTP 200 answer is a failed SMS, with its order');
    check($sb::status()['state'] === 'empty', 'a refusal for lack of money marks the balance as used up');
    $sms_class::send('01711000000', 'hello', ['context' => 'placed', 'order_id' => 999001, 'order' => 'BP-1']);
    check(count($fl::all()) === 1 && $fl::all()[0]['count'] === 2, 'the same failure again only counts up');
    $fl_answer = '{"response_code":202}';
    check($sms_class::send('01711000000', 'hello') && count($fl::all()) === 1, 'an accepted SMS adds nothing');
    $fl_answer = null;
    $fl_calls = [];
    foreach (range(1, 5) as $n) {
        $sms_class::send('0171100000' . $n, 'hello', ['context' => 'abandoned']);
    }
    $fl_codes = array_count_values(array_column($fl::all(), 'code'));
    check(($fl_codes['request_failed'] ?? 0) === 3 && ($fl_codes['not_checked'] ?? 0) === 2 && !$fl_calls[4]['blocking'], 'a provider that does not answer is waited for three times, then not');
    check(!str_contains(wp_json_encode($fl::all()), 'SECRETKEY123'), 'saved keys never reach the log');
    add_filter('bepari_sms_mode', $fl_after = static fn () => 'after');
    (new ReflectionProperty($sms_class, 'unanswered'))->setValue(null, 0);
    $fl_answer = '{"response_code":1032}';
    $fl_calls = [];
    $fl_queued = $sms_class::send('01711000009', 'hello', ['context' => 'otp']);
    $fl_early = count($fl_calls);
    $sms_class::flush();
    check($fl_queued && $fl_early === 0 && count($fl_calls) === 1 && $fl_calls[0]['blocking'] && $fl::all()[0]['code'] === '1032', 'on a web request the SMS goes after the page, and its answer is still read');
    remove_filter('bepari_sms_mode', $fl_after);
    $fl_answer = '{"response_code":1011}';
    check(!$sms_class::send_test('01711000000')['ok'], 'the test SMS button reports a refusal');
    $fl_answer = '{"response_code":202,"balance":"45.50"}';
    check($sb::refresh()['state'] === 'low' && $sb::status()['balance'] === 45.5 && str_ends_with(end($fl_calls)['url'], '/api/getBalanceApi'), 'a balance under the limit is low; the key is not in the address');
    $fl_answer = '5000';
    check($sb::refresh()['state'] === 'ok', 'a bare number is read as the balance');
    $fl_answer = '{"response_code":1011}';
    $fl_unread = $sb::refresh();
    check($fl_unread['state'] === 'unknown' && $fl_unread['error'] === '1011', 'a refused balance question leaves it unknown');
    $fl_gl = array_column(Bepari\Admin\GoLive::report()['checks'], 'state', 'id');
    check(!isset($fl_gl['sms_balance']), 'go live says nothing about an unknown balance');
    $fl_answer = '{"balance":0}';
    $sb::refresh();
    $fl_report = Bepari\Admin\GoLive::report();
    check(array_column($fl_report['checks'], 'state', 'id')['sms_balance'] === 'fail' && $fl_report['failures'] > 0, 'go live fails on a used up balance and counts the failures');
    $fl::clear();
    $fl::add('courier', 'courier_failed', ['order_id' => 999002, 'context' => 'steadfast', 'detail' => '<b>no</b>']);
    $fl::add('wallet', 'mismatch', ['order_id' => 999002, 'context' => 'manual_bkash']);
    $fl::add('nonsense', 'x');
    check(count($fl::all()) === 2 && $fl::all()[1]['detail'] === 'no', 'courier and wallet failures are kept as plain text');
    do_action('bepari_order_status_changed', 999002, 'pending', 'confirmed');
    check(array_column($fl::all(), 'type') === ['courier'], 'confirming the order by hand settles the wallet failure');
    do_action('bepari_order_status_changed', 999002, 'confirmed', 'shipped');
    check($fl::all() === [], 'shipping it settles the courier failure');
    foreach (range(1, 105) as $n) {
        $fl::add('sms', '1007', ['phone' => '0171' . $n]);
    }
    $fl::add('courier', 'courier_failed', ['order_id' => 999003]);
    check(count($fl::all()) === 101, 'each kind keeps its own last hundred');
    $fl_user = get_current_user_id();
    wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
    $fl_req = new WP_REST_Request('DELETE', '/bepari/v1/failures/' . $fl::all()[0]['id']);
    check(count(rest_do_request($fl_req)->get_data()['rows']) === 100, 'one entry can be dismissed');
    check(rest_do_request(new WP_REST_Request('DELETE', '/bepari/v1/failures'))->get_data()['rows'] === [], 'the log can be cleared');
    wp_set_current_user(0);
    check(in_array(rest_do_request(new WP_REST_Request('GET', '/bepari/v1/failures'))->get_status(), [401, 403], true), 'only the shop can read the log');
    wp_set_current_user($fl_user);
    remove_filter('pre_http_request', $fl_catch, 10);
    remove_filter('option_bepari_settings', $fl_s);
    remove_filter('option_bepari_secrets', $fl_k);
    $fl_before === false ? delete_option($fl::OPTION) : update_option($fl::OPTION, $fl_before, false);
    $sb_before === false ? delete_option($sb::OPTION) : update_option($sb::OPTION, $sb_before, false);

    // ---- Ad results ----
    $ar = Bepari\Analytics\AdResults::class;
    check($ar::source(['utm_source' => 'FB']) === 'facebook' && $ar::source(['utm_source' => 'instagram']) === 'facebook' && $ar::source(['fbclid' => 'x']) === 'facebook'
        && $ar::source(['ttclid' => 'x']) === 'tiktok' && $ar::source(['utm_source' => 'google']) === 'google' && $ar::source(['utm_source' => 'Newsletter May']) === 'newslettermay'
        && $ar::source([]) === 'none', 'ad sources: Meta, TikTok and Google spellings and click ids, any other tag, or none');
    $ar_page = Pages::create('blank', 'en', 'Smoke ads');
    Pages::update($ar_page, ['status' => 'publish', 'checkout' => ['payments' => ['cod']] + Pages::payload($ar_page)['checkout']]);
    $ar_campaign = 'Smoke campaign ' . wp_rand(1000, 9999);
    $ar_ids = [];
    $ar_place = static function (string $ad, string $end) use ($checkout, $ar_page, $ar_campaign, &$ar_ids): void {
        $r = $checkout->place([
            'nonce' => PublicNonce::create(), 'page_id' => $ar_page, 'name' => 'Ad Buyer', 'phone' => '0191295' . wp_rand(1000, 9999),
            'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 5',
            'payment_method' => 'cod', 'session_id' => 'smokeads' . wp_rand(100, 999),
            'attribution' => ['utm_source' => 'facebook', 'utm_campaign' => $ar_campaign, 'utm_content' => $ad],
        ]);
        $order = is_array($r) ? Orders::find_by_number($r['orderNumber']) : null;
        if (!$order) {
            return;
        }
        $ar_ids[(int) $order['id']] = $end;
        $steps = ['open' => [], 'fake' => ['fake'], 'delivered' => ['confirmed', 'shipped', 'delivered'], 'returned' => ['confirmed', 'shipped', 'returned']][$end];
        foreach ($steps as $step) {
            Orders::update((int) $order['id'], ['status' => $step]);
        }
    };
    foreach ([['Ad A', 'delivered'], ['Ad A', 'delivered'], ['Ad A', 'returned'], ['Ad A', 'open'], ['Ad B', 'fake'], ['Ad B', 'returned']] as [$ar_ad, $ar_end]) {
        $ar_place($ar_ad, $ar_end);
    }
    $ar_report = $ar::report(7);
    $ar_fb = array_column($ar_report['sources'], null, 'key')['facebook'] ?? null;
    $ar_row = $ar_fb ? (array_column($ar_fb['campaigns'], null, 'name')[$ar_campaign] ?? null) : null;
    check($ar_row && $ar_row['orders'] === 6 && $ar_row['delivered'] === 2 && $ar_row['returned'] === 2 && $ar_row['dropped'] === 1 && $ar_row['open'] === 1, 'a campaign counts its orders: delivered, returned, fake, in progress ' . wp_json_encode($ar_row ? array_diff_key($ar_row, ['ads' => 1]) : null));
    check($ar_row && (float) $ar_row['deliveryRate'] === 50.0 && $ar_row['deliveredValue'] > 0 && $ar_row['returnedShipping'] >= 0, 'with its delivery rate (2 of 4 parcels) and the money from delivered');
    $ar_ads = $ar_row ? array_column($ar_row['ads'], null, 'name') : [];
    check(isset($ar_ads['Ad A'], $ar_ads['Ad B']) && (float) $ar_ads['Ad A']['deliveryRate'] === round(2 / 3 * 100, 1) && (float) $ar_ads['Ad B']['deliveryRate'] === 0.0 && (float) $ar_ads['Ad B']['dropRate'] === 50.0 && $ar_row['ads'][0]['name'] === 'Ad A', 'and each ad, the best first');
    check($ar_report['tagged'] >= 6 && $ar_report['totals']['orders'] >= 6 && $ar::report(5)['range'] === 30, 'the totals, and an unknown range falls back to 30 days');

    // What the ads cost.
    $ar_spend_before = get_option($ar::SPEND_OPTION, null);
    delete_option($ar::SPEND_OPTION);
    $ar_find = static function (array $report) use ($ar_campaign): ?array {
        $fb = array_column($report['sources'], null, 'key')['facebook'] ?? null;
        return $fb ? (array_column($fb['campaigns'], null, 'name')[$ar_campaign] ?? null) : null;
    };
    check($ar::save_spend('facebook', $ar_campaign, 1400, 7) === true, 'a campaign\'s spend for the last 7 days saves');
    $ar_row = $ar_find($ar::report(7));
    check($ar_row && (float) $ar_row['spend'] === 1400.0 && (float) $ar_row['costPerOrder'] === round(1400 / 6, 2) && (float) $ar_row['costPerDelivered'] === 700.0
        && (float) $ar_row['returnOnAds'] === round($ar_row['deliveredValue'] / 1400, 2), 'the campaign shows spend, cost per order, per delivered order and back per taka');
    $ar_row30 = $ar_find($ar::report(30));
    $ar_row14 = $ar_find($ar::report(14));
    check($ar_row30 && (float) $ar_row30['spend'] === 1400.0 && $ar_row14 && (float) $ar_row14['spend'] === 1400.0, 'a longer range holds all of it');
    $ar::save_spend('facebook', $ar_campaign, 3000, 30);
    $ar_row7 = $ar_find($ar::report(7));
    check($ar_row7 && (float) $ar_row7['spend'] === round(1400 + 3000 * 7 / 30, 2), 'a 30-day amount counts 7 of its 30 days in the last 7 days ' . ($ar_row7['spend'] ?? 'none'));
    $ar::save_spend('facebook', $ar_campaign, 1500, 7);
    check((float) $ar_find($ar::report(7))['spend'] === round(1500 + 3000 * 7 / 30, 2), 'saving the same days again replaces the amount');
    $ar::save_spend('tiktok', 'Smoke silent campaign', 500, 7);
    $ar_tt = array_column($ar::report(7)['sources'], null, 'key')['tiktok'] ?? null;
    check($ar_tt && (float) $ar_tt['spend'] === 500.0 && $ar_tt['orders'] === 0 && $ar_tt['returnOnAds'] === 0.0, 'a campaign that spent but brought no order still shows, with nothing back');
    check(is_wp_error($ar::save_spend('facebook', $ar_campaign, -5, 7)), 'a negative amount is refused');
    $ar::save_spend('facebook', $ar_campaign, 0, 7);
    $ar::save_spend('facebook', $ar_campaign, 0, 30);
    $ar::save_spend('tiktok', 'Smoke silent campaign', 0, 7);
    check(get_option($ar::SPEND_OPTION) === [] && (float) $ar_find($ar::report(7))['spend'] === 0.0 && $ar_find($ar::report(7))['returnOnAds'] === null, 'zero removes it');

    // Profit: the products' cost, the courier and COD charges, the returns and the ads.
    $ar_costs_before = get_option($ar::COSTS_OPTION, null);
    delete_option($ar::COSTS_OPTION);
    $ar_report = $ar::report(7);
    $ar_row = $ar_find($ar_report);
    $ar_first = Orders::find((int) array_key_first($ar_ids));
    $ar_line = Orders::items((int) $ar_first['id'])[0] ?? [];
    $ar_key = $ar::cost_key(['name' => $ar_line['name'] ?? '', 'product_id' => 0, 'variation_id' => 0], $ar_page);
    $ar_listed = array_column($ar_report['products'], null, 'key')[$ar_key] ?? null;
    check($ar_listed && $ar_listed['cost'] === null && $ar_listed['qty'] >= 5, 'the products sold are listed, without a cost yet ' . $ar_key . ' ' . wp_json_encode($ar_listed) . ' ' . count($ar_report['products']));
    check($ar_row && $ar_row['missingCost'] === 2 && $ar_row['verdict'] === null, 'without a cost the delivered orders are flagged, and there is no verdict');
    $ar::save_costs(['items' => [$ar_key => '100'], 'deliveredFee' => 60, 'returnFee' => 50, 'codPercent' => 1]);
    $ar::save_spend('facebook', $ar_campaign, 200, 7);
    $ar_expect = -200.0;
    foreach ($ar_ids as $ar_id => $ar_end) {
        $ar_o = Orders::find($ar_id);
        if ($ar_end === 'delivered') {
            $ar_qty = array_sum(array_map(static fn ($line) => (int) $line['qty'], Orders::items($ar_id)));
            $ar_expect += (float) $ar_o['total'] - 100 * $ar_qty - 60 - (float) $ar_o['collect_amount'] * 0.01;
        } elseif ($ar_end === 'returned') {
            $ar_expect -= 50;
        }
    }
    $ar_row = $ar_find($ar::report(7));
    check($ar_row && $ar_row['missingCost'] === 0 && abs($ar_row['profit'] - $ar_expect) < 0.02, 'profit: delivered less product, courier and COD, less returns, less ads (' . ($ar_row['profit'] ?? 'none') . ' vs ' . round($ar_expect, 2) . ')');
    check($ar_row && $ar_row['verdict'] === ($ar_expect < 0 ? 'loss' : 'profit'), 'and the campaign gets its verdict');
    $ar::save_spend('facebook', $ar_campaign, 100000, 7);
    check($ar_find($ar::report(7))['verdict'] === 'loss', 'a big ad spend turns it into a loss');
    $ar::save_spend('facebook', $ar_campaign, 0, 7);
    $ar_saved = $ar::save_costs(['items' => [$ar_key => '', 'bad key' => 5, 'p1' => -3], 'codPercent' => 99]);
    check(!isset($ar_saved['items'][$ar_key]) && !isset($ar_saved['items']['bad key']) && !isset($ar_saved['items']['p1']) && $ar_saved['cod_percent'] === 20.0 && $ar_saved['delivered_fee'] === 60.0, 'an empty cost forgets it; bad keys and negative costs are ignored; COD charge stays sane');
    delete_option($ar::COSTS_OPTION);
    if ($ar_costs_before !== null) {
        update_option($ar::COSTS_OPTION, $ar_costs_before, false);
    }
    if ($ar_spend_before !== null) {
        update_option($ar::SPEND_OPTION, $ar_spend_before, false);
    }

    $ar_user = get_current_user_id();
    wp_set_current_user(0);
    $ar_rest = rest_do_request(new WP_REST_Request('GET', '/bepari/v1/ad-results'));
    $ar_post = new WP_REST_Request('POST', '/bepari/v1/ad-spend');
    $ar_post->set_body_params(['source' => 'facebook', 'campaign' => 'x', 'amount' => 10, 'range' => 7]);
    check(in_array($ar_rest->get_status(), [401, 403], true) && in_array(rest_do_request($ar_post)->get_status(), [401, 403], true), 'only the shop can read it or add spend');
    wp_set_current_user($ar_user);
    wp_delete_post($ar_page, true);

    // ---- Fast landing pages ----
    $fp = Bepari\Front\Assets::class;
    $fp_plain = Pages::create('blank', 'en', 'Smoke fast');
    $fp_short = Pages::create('blank', 'en', 'Smoke fast shortcode');
    $fp_sections = Pages::document($fp_short)['sections'];
    $fp_sections[] = ['id' => 's_fastsc', 'type' => 'shortcode', 'hidden' => false, 'style' => [], 'props' => ['code' => '[gallery]']];
    Pages::update($fp_short, ['sections' => $fp_sections]);
    Pages::forget_cached($fp_short);
    $fp_cols = Pages::create('blank', 'en', 'Smoke fast columns');
    $fp_cols_sections = Pages::document($fp_cols)['sections'];
    $fp_cols_sections[] = ['id' => 's_fastcol', 'type' => 'columns', 'hidden' => false, 'style' => [], 'props' => ['layout' => '1-1', 'columns' => [['blocks' => [['type' => 'shortcode', 'code' => '[gallery]']]], ['blocks' => [['type' => 'text', 'body' => 'Hi']]]]]];
    Pages::update($fp_cols, ['sections' => $fp_cols_sections]);
    Pages::forget_cached($fp_cols);
    $fp_off = Pages::create('blank', 'en', 'Smoke fast off');
    check(Options::settings()['lean_pages'] === true && $fp::lean($fp_plain), 'landing pages are fast by default');
    check(!$fp::lean($fp_short) && !$fp::lean($fp_cols), 'a page with a shortcode (also inside columns) keeps every script ' . wp_json_encode(array_column(Pages::document($fp_cols)['sections'], 'type')));
    add_filter('option_bepari_settings', $fp_setting = static function ($value) {
        $value['lean_pages'] = false;
        return $value;
    });
    check(!$fp::lean($fp_off), 'and every page does with the setting off');
    remove_filter('option_bepari_settings', $fp_setting);
    $fp_head = '<link rel="preload" href="http://x.test/wp-content/themes/t/fonts/a.woff2" as="font" type="font/woff2" crossorigin>' . "\n"
        . "<link rel='preload' as='font' href='" . BEPARI_URL . "assets/fonts/b.woff2'>\n"
        . '<link rel="preload" as="image" href="http://x.test/hero.jpg">' . "\n"
        . '<link rel="stylesheet" href="http://x.test/a.css">';
    $fp_clean = $fp::strip_font_preloads($fp_head);
    check(!str_contains($fp_clean, 'themes/t/fonts') && str_contains($fp_clean, 'fonts/b.woff2') && str_contains($fp_clean, 'hero.jpg') && str_contains($fp_clean, 'a.css'), 'the theme\'s font preload goes; Bepari\'s fonts, the hero image and styles stay');
    $fp_before = Options::settings()['lean_pages'];
    $fp_saved = Options::update_settings(['lean_pages' => false]);
    $fp_kept = Options::update_settings(['store_name' => Options::settings()['store_name']]);
    Options::update_settings(['lean_pages' => $fp_before]);
    check($fp_saved['lean_pages'] === false && $fp_kept['lean_pages'] === false, 'the setting saves, and other saves keep it');
    foreach ([$fp_plain, $fp_short, $fp_cols, $fp_off] as $fp_page) {
        wp_delete_post($fp_page, true);
    }

    // ---- Purchase only for real buyers ----
    $pe = Bepari\Analytics\Capi::class;
    $pe_mode = 'order';
    $pe_sent = [];
    $pe_refuse = false;
    add_filter('pre_http_request', $pe_catch = static function ($pre, $args, $url) use (&$pe_sent, &$pe_refuse) {
        if (str_contains((string) $url, 'graph.facebook.com')) {
            if ($pe_refuse) {
                return ['headers' => [], 'body' => '{"error":{"message":"Invalid OAuth access token.","code":190}}', 'response' => ['code' => 400, 'message' => 'Bad Request'], 'cookies' => []];
            }
            $pe_sent[] = json_decode((string) $args['body'], true)['data'][0] ?? [];
            return ['headers' => [], 'body' => '{"events_received":1}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
        }
        return $pre;
    }, 10, 3);
    add_filter('option_bepari_settings', $pe_on = static function ($value) use (&$pe_mode) {
        $value['pixels']['meta'] = '123456789';
        $value['pixels']['meta_test'] = '';
        $value['pixels']['purchase_when'] = $pe_mode;
        return $value;
    });
    add_filter('option_bepari_secrets', $pe_key = static function ($value) {
        $value['meta_capi_token'] = 'smoke-token';
        return $value;
    });
    $pe_page = Pages::create('blank', 'en', 'Smoke purchase');
    Pages::update($pe_page, ['status' => 'publish', 'checkout' => ['payments' => ['cod']] + Pages::payload($pe_page)['checkout']]);
    $pe_place = static function () use ($checkout, $pe_page) {
        $r = $checkout->place([
            'nonce' => PublicNonce::create(), 'page_id' => $pe_page, 'name' => 'Karim Uddin', 'phone' => '0181294' . wp_rand(1000, 9999),
            'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 2',
            'payment_method' => 'cod', 'session_id' => 'smokepurchase' . wp_rand(100, 999),
        ]);
        return [is_array($r) ? $r : [], is_array($r) ? Orders::find_by_number($r['orderNumber']) : null];
    };
    $pe_mine = static function (array $order) use (&$pe_sent): array {
        return array_values(array_filter($pe_sent, static fn($event) => ($event['custom_data']['order_id'] ?? '') === $order['order_number']));
    };
    $pe_step = static function (array $order, string $status): array {
        Orders::update((int) $order['id'], ['status' => $status]);
        return Orders::find((int) $order['id']);
    };

    // As before: at the order, in the browser and from the server.
    [$pe_result, $pe_order] = $pe_place();
    check(isset($pe_result['purchase']) && count($pe_mine($pe_order)) === 1 && $pe_order['purchase_sent_at'] !== null, '"when the order is placed": the browser and Meta both get Purchase');
    $pe_order = $pe_step($pe_step($pe_order, 'confirmed'), 'shipped');
    check(count($pe_mine($pe_order)) === 1, 'and confirming it later sends nothing more');

    // Confirmed: nothing at the order, nothing for a fake one, one Purchase when confirmed.
    $pe_mode = 'confirmed';
    [$pe_result, $pe_fake] = $pe_place();
    check(!isset($pe_result['purchase']) && $pe_mine($pe_fake) === [] && $pe_fake['purchase_sent_at'] === null, '"when confirmed": no Purchase at the order, in the browser or from the server');
    $pe_fake = $pe_step($pe_fake, 'fake');
    check($pe_mine($pe_fake) === [], 'a fake order never sends one');
    [, $pe_real] = $pe_place();
    global $wpdb;
    $pe_ordered = wp_date('Y-m-d H:i:s', time() - 5 * HOUR_IN_SECONDS);
    $wpdb->update(Orders::table(), ['created_at' => $pe_ordered], ['id' => (int) $pe_real['id']]);
    $pe_real = $pe_step(Orders::find((int) $pe_real['id']), 'confirmed');
    $pe_events = $pe_mine($pe_real);
    check(count($pe_events) === 1 && $pe_events[0]['event_name'] === 'Purchase' && $pe_events[0]['event_id'] === $pe_real['event_id'] && (float) $pe_events[0]['custom_data']['value'] === (float) $pe_real['total'], 'confirming sends one Purchase to Meta, with the order\'s event id and total');
    check(abs($pe_events[0]['event_time'] - (time() - 5 * HOUR_IN_SECONDS)) < 120, 'timed at the order, not at the call');
    check(str_contains(implode(' ', array_column(Orders::notes((int) $pe_real['id']), 'note')), 'Purchase sent to Meta'), 'the order notes say so');
    $pe_real = $pe_step($pe_step($pe_real, 'shipped'), 'delivered');
    check(count($pe_mine($pe_real)) === 1, 'shipping and delivery send nothing more');

    // Meta refuses: the failure log says why, and the next step tries again.
    $pe_refuse = true;
    add_filter('bepari_sms_mode', $pe_wait = static fn() => 'wait');
    [, $pe_refused] = $pe_place();
    $pe_refused = $pe_step($pe_refused, 'confirmed');
    $pe_logged = static fn() => array_values(array_filter(Bepari\Support\Failures::all(), static fn($row) => $row['type'] === 'meta' && $row['order_id'] === (int) $pe_refused['id']));
    check(array_column($pe_logged(), 'code') === ['bad_token'] && $pe_refused['purchase_sent_at'] === null, 'a refused Purchase is in the failure log and does not count as sent');
    $pe_refuse = false;
    $pe_refused = $pe_step($pe_refused, 'shipped');
    check(count($pe_mine($pe_refused)) === 1 && $pe_logged() === [] && $pe_refused['purchase_sent_at'] !== null, 'the next status sends it and clears the entry');
    remove_filter('bepari_sms_mode', $pe_wait);

    // Delivered: confirming is not enough.
    $pe_mode = 'delivered';
    [, $pe_late] = $pe_place();
    $pe_late = $pe_step($pe_step($pe_late, 'confirmed'), 'shipped');
    check($pe_mine($pe_late) === [], '"when delivered": confirmed and shipped send nothing');
    $pe_late = $pe_step($pe_late, 'delivered');
    check(count($pe_mine($pe_late)) === 1, 'delivery sends the one Purchase');

    // The thank-you page link fires no browser Purchase either.
    $pe_render = new ReflectionMethod(Bepari\Pages\Renderer::class, 'purchase_payload');
    $pe_render->setAccessible(true);
    $_GET['bpr_order'] = $pe_late['order_number'];
    $pe_order_key = Bepari\Pages\Renderer::order_key($pe_late);
    $_GET['bpr_key'] = $pe_order_key;
    $pe_later_payload = $pe_render->invoke(null, ['id' => $pe_page, 'offer' => []]);
    $pe_mode = 'order';
    $pe_now_payload = $pe_render->invoke(null, ['id' => $pe_page, 'offer' => []]);
    unset($_GET['bpr_order'], $_GET['bpr_key']);
    check($pe_later_payload === null && is_array($pe_now_payload), 'the thank-you link fires Purchase in the browser only "when the order is placed"');
    remove_filter('option_bepari_settings', $pe_on);
    $pe_before = Options::settings()['pixels'];
    $pe_saved = Options::update_settings(['pixels' => ['purchase_when' => 'confirmed'] + $pe_before]);
    $pe_bad = Options::update_settings(['pixels' => ['purchase_when' => 'whenever'] + $pe_before]);
    Options::update_settings(['pixels' => $pe_before]);
    check($pe_saved['pixels']['purchase_when'] === 'confirmed' && $pe_bad['pixels']['purchase_when'] === 'order', 'the setting keeps only the three choices');
    remove_filter('option_bepari_secrets', $pe_key);
    remove_filter('pre_http_request', $pe_catch, 10);
    wp_delete_post($pe_page, true);

    // ---- Reviews after delivery ----
    $rv = Bepari\Reviews\Reviews::class;
    $rv_store_page = Pages::create('single', 'en', 'Smoke review store');
    $rv_offer = Pages::payload($rv_store_page)['offer'];
    $rv_offer['source'] = 'woocommerce';
    $rv_offer['productId'] = $mp_a;
    $rv_checkout = Pages::payload($rv_store_page)['checkout'];
    $rv_checkout['payments'] = ['cod'];
    Pages::update($rv_store_page, ['status' => 'publish', 'offer' => $rv_offer, 'checkout' => $rv_checkout]);
    $rv_own_page = Pages::create('blank', 'en', 'Smoke review own');
    Pages::update($rv_own_page, ['status' => 'publish', 'checkout' => $rv_checkout]);
    $rv_place = static function (int $page) use ($checkout) {
        $r = $checkout->place([
            'nonce' => PublicNonce::create(), 'page_id' => $page, 'name' => 'Rina Akter', 'phone' => '0171293' . wp_rand(1000, 9999),
            'division_id' => '6', 'district_id' => '47', 'upazila_id' => 'thana-dhanmondi', 'address' => 'Road 8',
            'payment_method' => 'cod', 'session_id' => 'smokereview' . wp_rand(100, 999),
        ]);
        return is_array($r) ? Orders::find_by_number($r['orderNumber']) : null;
    };
    $rv_deliver = static function (array $order): array {
        foreach (['confirmed', 'shipped', 'delivered'] as $step) {
            Orders::update((int) $order['id'], ['status' => $step]);
        }
        return Orders::find((int) $order['id']);
    };
    $rv_order = $rv_place($rv_store_page);
    check($rv::link($rv_order) === '' && str_contains($rv::page($rv_order, 'x'), 'once the parcel reaches you'), 'before delivery there is no link, and the page says to wait');
    $rv_order = $rv_deliver($rv_order);
    check($rv_order['delivered_at'] !== null && str_contains($rv::link($rv_order), 'bprrv=' . $rv_order['order_number'] . '.'), 'delivery is timed, and the order gets its review link');
    check($rv::order_for($rv_order['order_number'] . '.0000000000') === null, 'a wrong key finds nothing');
    $rv_page_html = $rv::page($rv_order, 'x');
    check(str_contains($rv_page_html, 'name="bpr_rating"') && str_contains($rv_page_html, 'value="Rina"') && str_contains($rv_page_html, 'enctype="multipart/form-data"'), 'the page asks for stars, words, a name (first name filled in) and a photo');
    $rv_post = ['bpr_token' => PublicNonce::create(), 'bpr_rating' => 4, 'bpr_text' => 'Arrived in two days. <b>Good</b>', 'bpr_name' => 'Rina'];
    check(is_wp_error($rv::submit($rv_order, ['bpr_token' => 'bad'] + $rv_post)) && is_wp_error($rv::submit($rv_order, ['bpr_rating' => 0] + $rv_post)), 'a bad token or no stars is refused');
    $rv_id = $rv::submit($rv_order, $rv_post);
    $rv_comment = is_int($rv_id) ? get_comment($rv_id) : null;
    check($rv_comment && (int) $rv_comment->comment_post_ID === $mp_a && $rv_comment->comment_type === 'review' && (string) $rv_comment->comment_approved === '0', 'a store product\'s review is a WooCommerce product review, waiting for approval');
    check($rv_comment && (int) get_comment_meta($rv_id, 'rating', true) === 4 && wc_review_is_from_verified_owner($rv_id) && !str_contains($rv_comment->comment_content, '<b>'), 'with its stars, from a verified buyer, without tags');
    check(is_wp_error($rv::submit($rv_order, ['bpr_token' => PublicNonce::create()] + $rv_post)) && str_contains($rv::page($rv_order, 'x'), 'We have your review'), 'one review per order; the link then says thanks');

    $rv_own = $rv_deliver($rv_place($rv_own_page));
    $rv_own_id = $rv::submit($rv_own, ['bpr_token' => PublicNonce::create(), 'bpr_rating' => 5, 'bpr_text' => 'Lovely', 'bpr_name' => '']);
    check(is_int($rv_own_id) && (int) get_comment($rv_own_id)->comment_post_ID === $rv_own_page && get_comment($rv_own_id)->comment_author === 'Rina', 'a written product\'s review stays with the page, under the buyer\'s first name');
    $rv_waiting = array_column($rv::all('waiting'), null, 'id');
    check(isset($rv_waiting[$rv_id], $rv_waiting[$rv_own_id]) && $rv_waiting[$rv_id]['store'] === true && $rv_waiting[$rv_id]['orderNumber'] === $rv_order['order_number'], 'the Reviews screen lists both, with the order');
    $rv_shown = $rv::act($rv_own_id, 'show');
    Pages::forget_cached($rv_own_page);
    $rv_sections = Pages::document($rv_own_page)['sections'];
    $rv_types = array_column($rv_sections, 'type');
    $rv_section = $rv_sections[array_search('reviews', $rv_types, true)] ?? null;
    check(is_array($rv_shown) && $rv_shown['approved'] && $rv_shown['onPage'], '"Show on the page" approves it');
    check($rv_section && $rv_section['props']['items'][0]['text'] === 'Lovely' && $rv_section['props']['items'][0]['verified'] === true && (array_search('order_form', $rv_types, true) === false || array_search('reviews', $rv_types, true) < array_search('order_form', $rv_types, true)), 'and adds it, marked verified, to a new Reviews section (above any order form)');
    check(is_array($rv::act($rv_id, 'approve')) && (string) get_comment($rv_id)->comment_approved === '1' && is_array($rv::act($rv_id, 'hold')), 'approve and hide again');
    check($rv::act($rv_id, 'delete') === [] && get_comment($rv_id) === null, 'delete removes it');

    // The SMS a while after delivery. No SMS leaves this test.
    $rv_sent = [];
    add_filter('pre_http_request', $rv_catch = static function ($pre, $args, $url) use (&$rv_sent) {
        if (str_contains((string) $url, 'bulksmsbd.net')) {
            $rv_sent[] = $args['body'];
            return ['headers' => [], 'body' => '{}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
        }
        return $pre;
    }, 10, 3);
    add_filter('option_bepari_settings', $rv_on = static function ($value) {
        $value['sms']['enabled'] = true;
        $value['sms']['events']['review']['enabled'] = true;
        $value['sms']['review_delay'] = 2;
        return $value;
    });
    add_filter('option_bepari_secrets', $rv_key = static function ($value) {
        $value['sms_api_key'] = 'smoke-key';
        return $value;
    });
    $rv_due = $rv_deliver($rv_place($rv_own_page));
    $rv_fresh = $rv_deliver($rv_place($rv_own_page));
    global $wpdb;
    $wpdb->update(Orders::table(), ['delivered_at' => wp_date('Y-m-d H:i:s', time() - 3 * HOUR_IN_SECONDS)], ['id' => (int) $rv_due['id']]);
    // Orders delivered by other tests on this site may be due too; only these two are looked at.
    for ($rv_i = 0; $rv_i < 20 && Orders::find((int) $rv_due['id'])['review_asked_at'] === null; $rv_i++) {
        $rv::run();
    }
    $rv_mine = array_values(array_filter($rv_sent, static fn($body) => str_contains($body['message'], 'bprrv=') && in_array($body['number'], [$rv_due['phone'], $rv_fresh['phone']], true)));
    check(count($rv_mine) === 1 && $rv_mine[0]['number'] === $rv_due['phone'] && str_contains($rv_mine[0]['message'], 'bprrv=' . $rv_due['order_number']), 'the review SMS goes once the wait is over, with the link ' . wp_json_encode(array_column($rv_mine, 'number')));
    check(Orders::find((int) $rv_fresh['id'])['review_asked_at'] === null, 'not before');
    $rv::run();
    check(count(array_filter($rv_sent, static fn($body) => $body['number'] === $rv_due['phone'] && str_contains($body['message'], 'bprrv='))) === 1, 'and never twice');
    remove_filter('option_bepari_settings', $rv_on);
    remove_filter('option_bepari_secrets', $rv_key);
    remove_filter('pre_http_request', $rv_catch, 10);
    wp_delete_comment($rv_own_id, true);
    wp_delete_post($rv_store_page, true);
    wp_delete_post($rv_own_page, true);

    // ---- Home checklist and the admin language ----
    $board_before = get_option('bepari_onboarding', []);
    $board = Options::update_onboarding(['shared' => false]);
    check($board['page'] === true && $board['shared'] === false, 'the checklist sees a live page');
    check(Options::update_onboarding(['shared' => true])['shared'] === true && Options::onboarding()['shared'] === true, 'sharing a page is remembered');
    update_option('bepari_onboarding', $board_before, false);
    add_filter('locale', $bangla_site = static fn() => 'bn_BD');
    $bn_default = Options::default_settings()['default_language'];
    remove_filter('locale', $bangla_site);
    check($bn_default === 'bn', 'a Bangla site starts with a Bangla admin');

    foreach ([$mp_page, is_array($mp_in) ? $mp_in['id'] : 0, $mp_coupon_id, $mp_a, $mp_b, $mp_c, $mp_parent_id] as $mp_id) {
        if ($mp_id) {
            wp_delete_post($mp_id, true);
        }
    }
} else {
    echo "skip WooCommerce checks (plugin not active)\n";
}

if ($GLOBALS['bepari_fail'] > 0) {
    echo $GLOBALS['bepari_fail'] . " failed\n";
    exit(1);
}
echo "all checks passed\n";
