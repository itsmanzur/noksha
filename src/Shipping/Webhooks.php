<?php
/**
 * Public courier status webhooks (Steadfast / Pathao / RedX).
 *
 * @package Bepari
 */

namespace Bepari\Shipping;

use Bepari\Options;
use Bepari\Orders\Repository as Orders;

final class Webhooks {
    /** When each courier was last heard from: {courier: {ok: time, refused: time}}. */
    public const SEEN = 'bepari_courier_hooks';
    /** Pathao accepts an address only when every answer carries this value; it is the same for all shops (from Pathao's own WooCommerce plugin). */
    private const PATHAO_ANSWER = 'f3992ecc-59da-4cbe-a049-a13da2018d51';

    public static function handle(string $courier, \WP_REST_Request $request) {
        $courier = sanitize_key($courier);
        if (!isset(Manager::NAMES[$courier])) {
            return new \WP_Error('bepari_unknown_courier', 'Unknown courier.', ['status' => 404]);
        }
        if (!self::authorized($courier, $request)) {
            self::mark($courier, 'refused');
            return new \WP_Error('bepari_forbidden', 'Invalid webhook secret.', ['status' => 403]);
        }
        self::mark($courier, 'ok');
        $result = self::receive($courier, $request);
        if ($courier !== 'pathao') {
            return $result;
        }
        $response = new \WP_REST_Response($result, 202);
        $response->header('X-Pathao-Merchant-Webhook-Integration-Secret', self::PATHAO_ANSWER);
        return $response;
    }

    /** An update from the courier itself. One that fits no order is accepted and left alone. */
    private static function receive(string $courier, \WP_REST_Request $request): array {
        $payload = $request->get_json_params();
        if (!is_array($payload) || $payload === []) {
            $payload = $request->get_body_params();
        }
        if (!is_array($payload)) {
            $payload = [];
        }

        $parsed = match ($courier) {
            'steadfast' => self::parse_steadfast($payload),
            'pathao' => self::parse_pathao($payload),
            'redx' => self::parse_redx($payload),
            default => null,
        };
        if ($parsed === null) {
            // A test call, or news that is not about one parcel.
            return ['ok' => true, 'matched' => false];
        }

        $order = self::find_order($courier, $parsed);
        if (!$order) {
            return ['ok' => true, 'matched' => false];
        }

        $fields = [];
        if ($parsed['courier_status'] !== '') {
            $fields['courier_status'] = $parsed['courier_status'];
        }
        if ($parsed['tracking_code'] !== '') {
            $fields['tracking_code'] = $parsed['tracking_code'];
        }
        if ($parsed['consignment_id'] !== '' && ($order['consignment_id'] ?? '') === '') {
            $fields['consignment_id'] = $parsed['consignment_id'];
        }
        if (($order['courier'] ?? '') === '') {
            $fields['courier'] = $courier;
        }
        if ($parsed['order_status'] !== null) {
            $current = (string) ($order['status'] ?? '');
            if (!in_array($current, ['cancelled'], true)) {
                if ($parsed['order_status'] === 'returned' || !in_array($current, ['delivered', 'returned'], true)) {
                    $fields['status'] = $parsed['order_status'];
                }
            }
        }

        if ($fields !== []) {
            Orders::update((int) $order['id'], $fields, true, 'webhook');
        }
        return [
            'ok' => true,
            'matched' => true,
            'orderId' => (int) $order['id'],
            'status' => $fields['status'] ?? $order['status'],
            'courierStatus' => $parsed['courier_status'],
        ];
    }

    /**
     * Each courier proves itself in its own way, always with the same key from the
     * settings screen: Steadfast as "Authorization: Bearer KEY", Pathao in
     * X-PATHAO-Signature, RedX (which sends no header) in the address, ?token=KEY.
     */
    private static function authorized(string $courier, \WP_REST_Request $request): bool {
        $secret = (string) (Options::secrets()['courier_webhook_secret'] ?? '');
        if ($secret === '') {
            return false;
        }
        $given = [
            (string) $request->get_header('x_bepari_webhook_secret'),
            (string) ($request->get_query_params()['token'] ?? ''),
        ];
        if ($courier === 'pathao') {
            $given[] = (string) $request->get_header('x_pathao_signature');
        }
        if ($courier === 'steadfast') {
            $given[] = trim((string) preg_replace('/^\s*bearer\s+/i', '', (string) $request->get_header('authorization')));
        }
        // The secret itself also opens, as it did before each courier had its own key.
        foreach ($given as $value) {
            if ($value !== '' && (hash_equals(self::key($courier, $secret), $value) || hash_equals($secret, $value))) {
                return true;
            }
        }
        return false;
    }

    /** A key of its own for each courier, so one courier cannot speak for another. */
    private static function key(string $courier, string $secret): string {
        return substr(hash_hmac('sha256', 'bepari-courier-' . $courier, $secret), 0, 40);
    }

    /**
     * What the shop pastes into each courier's panel, and when that courier was last
     * heard from. For the settings screen only: it holds the keys.
     *
     * @return array<string,array{url:string,key:string,ok:int,refused:int}>
     */
    public static function setup(): array {
        $secret = (string) (Options::secrets()['courier_webhook_secret'] ?? '');
        if ($secret === '') {
            $secret = wp_generate_password(40, false);
            $stored = get_option(Options::SECRETS, []);
            update_option(Options::SECRETS, ['courier_webhook_secret' => $secret] + (is_array($stored) ? $stored : []), false);
        }
        $out = [];
        foreach (array_keys(Manager::NAMES) as $courier) {
            $key = self::key($courier, $secret);
            $url = rest_url('bepari/v1/webhooks/' . $courier);
            $out[$courier] = [
                'url' => $courier === 'redx' ? add_query_arg('token', $key, $url) : $url,
                'key' => $courier === 'redx' ? '' : $key,
            ] + self::seen($courier);
        }
        return $out;
    }

    /** @return array{ok:int,refused:int} */
    public static function seen(string $courier): array {
        $all = get_option(self::SEEN, []);
        $row = is_array($all) && is_array($all[$courier] ?? null) ? $all[$courier] : [];
        return ['ok' => (int) ($row['ok'] ?? 0), 'refused' => (int) ($row['refused'] ?? 0)];
    }

    /** At most one write in five minutes: anyone can knock on this address. */
    private static function mark(string $courier, string $what): void {
        $row = self::seen($courier);
        if (time() - $row[$what] < 5 * MINUTE_IN_SECONDS) {
            return;
        }
        $row[$what] = time();
        $all = get_option(self::SEEN, []);
        update_option(self::SEEN, [$courier => $row] + (is_array($all) ? $all : []), false);
    }

    /**
     * @return array{consignment_id:string,tracking_code:string,invoice:string,courier_status:string,order_status:?string}|null
     */
    private static function parse_steadfast(array $payload): ?array {
        $consignment = (string) ($payload['consignment_id']
            ?? $payload['consignment']['consignment_id']
            ?? $payload['data']['consignment_id']
            ?? '');
        $tracking = (string) ($payload['tracking_code']
            ?? $payload['consignment']['tracking_code']
            ?? $payload['data']['tracking_code']
            ?? '');
        $invoice = (string) ($payload['invoice']
            ?? $payload['consignment']['invoice']
            ?? $payload['data']['invoice']
            ?? '');
        $raw = strtolower((string) ($payload['status']
            ?? $payload['delivery_status']
            ?? $payload['consignment']['status']
            ?? ''));
        if ($consignment === '' && $tracking === '' && $invoice === '') {
            return null;
        }
        return [
            'consignment_id' => $consignment,
            'tracking_code' => $tracking,
            'invoice' => $invoice,
            'courier_status' => bepari_clip($raw, 32),
            'order_status' => self::map_status($raw),
        ];
    }

    /**
     * @return array{consignment_id:string,tracking_code:string,invoice:string,courier_status:string,order_status:?string}|null
     */
    private static function parse_pathao(array $payload): ?array {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $consignment = (string) ($data['consignment_id'] ?? $data['id'] ?? '');
        $tracking = (string) ($data['tracking_code'] ?? $data['consignment_id'] ?? '');
        $invoice = (string) ($data['merchant_order_id'] ?? $data['store_order_id'] ?? $data['invoice'] ?? '');
        $raw = strtolower((string) ($data['order_status'] ?? $data['status'] ?? $payload['event'] ?? ''));
        if ($consignment === '' && $tracking === '' && $invoice === '') {
            return null;
        }
        return [
            'consignment_id' => $consignment,
            'tracking_code' => $tracking,
            'invoice' => $invoice,
            'courier_status' => bepari_clip($raw, 32),
            'order_status' => self::map_status($raw),
        ];
    }

    /**
     * @return array{consignment_id:string,tracking_code:string,invoice:string,courier_status:string,order_status:?string}|null
     */
    private static function parse_redx(array $payload): ?array {
        $data = is_array($payload['parcel'] ?? null) ? $payload['parcel'] : $payload;
        $consignment = (string) ($data['tracking_number'] ?? $data['tracking_id'] ?? $data['id'] ?? '');
        $tracking = $consignment;
        $invoice = (string) ($data['invoice_number'] ?? $data['merchant_invoice_id'] ?? $data['invoice'] ?? $payload['invoice'] ?? '');
        $raw = strtolower((string) ($data['status'] ?? $payload['status'] ?? $payload['parcel_status'] ?? ''));
        if ($consignment === '' && $tracking === '' && $invoice === '') {
            return null;
        }
        return [
            'consignment_id' => $consignment,
            'tracking_code' => $tracking,
            'invoice' => $invoice,
            'courier_status' => bepari_clip($raw, 32),
            'order_status' => self::map_status($raw),
        ];
    }

    /**
     * The order status a courier's word stands for, or null to leave the order as it is.
     * "Delivered" and "returned" are final (stock, SMS, ad events), so only the couriers'
     * own final words count; "out for delivery", "delivery failed" or "returning" do not.
     */
    public static function map_status(string $raw): ?string {
        $raw = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($raw)), '_');
        // Pathao sends "order.delivered", others "parcel delivered".
        $raw = (string) preg_replace('/^(order|parcel|consignment)_(?=.)/', '', $raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^((partial|partially|successfully)_)?(delivered|delivery_(completed?|success|successful))$|^(partial_delivery|completed|success)$/', $raw)) {
            return 'delivered';
        }
        if (preg_match('/^((paid|partial|partially)_)?(return|returned)(_(completed?|to_(merchant|sender|shop|seller)))?$|^rto(_(delivered|completed?))?$/', $raw)) {
            return 'returned';
        }
        if (preg_match('/return|rto_|cancel|fail|undeliver|not_deliver|un_deliver|reject|refus/', $raw)) {
            return null;
        }
        if (preg_match('/deliver|handed_over|ship|transit|pickup|picked|hold|in_review|pending|booked|dispatched|out_for/', $raw)) {
            return 'shipped';
        }
        return null;
    }

    /** The parcel's order. News from one courier never touches an order sent with another. */
    private static function find_order(string $courier, array $parsed): ?array {
        global $wpdb;
        $table = Orders::table();
        foreach ([['consignment_id', 'consignment_id'], ['tracking_code', 'tracking_code'], ['consignment_id', 'tracking_code']] as [$column, $from]) {
            if ($parsed[$from] === '') {
                continue;
            }
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE courier = %s AND %i = %s ORDER BY id DESC LIMIT 1',
                $table,
                $courier,
                $column,
                $parsed[$from]
            ), ARRAY_A);
            if (is_array($row)) {
                return $row;
            }
        }
        if ($parsed['invoice'] !== '') {
            $row = Orders::find_by_number($parsed['invoice']);
            // Without a courier yet: the shop booked it in the courier's own panel.
            if (is_array($row) && in_array((string) ($row['courier'] ?? ''), ['', $courier], true)) {
                return $row;
            }
        }
        return null;
    }
}
