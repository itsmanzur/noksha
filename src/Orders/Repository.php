<?php
/**
 * Order storage.
 *
 * @package Bepari
 */

namespace Bepari\Orders;

use Bepari\Notify\Sms;
use Bepari\Region\Phone;

final class Repository {
    public const STATUSES = [
        'pending',
        'awaiting_payment',
        'confirmed',
        'no_answer',
        'fake',
        'paid',
        'shipped',
        'delivered',
        'returned',
        'cancelled',
    ];

    public const COUNTABLE = ['pending', 'no_answer', 'awaiting_payment', 'confirmed', 'paid', 'shipped', 'delivered'];

    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'pending' => ['confirmed', 'no_answer', 'fake', 'cancelled', 'awaiting_payment', 'paid'],
        'awaiting_payment' => ['paid', 'confirmed', 'cancelled', 'pending'],
        'confirmed' => ['shipped', 'paid', 'cancelled', 'pending', 'no_answer', 'fake'],
        'no_answer' => ['pending', 'confirmed', 'fake', 'cancelled', 'no_answer'],
        'fake' => ['cancelled', 'pending'],
        'paid' => ['shipped', 'cancelled', 'confirmed'],
        'shipped' => ['delivered', 'returned', 'cancelled'],
        'delivered' => ['returned'],
        'returned' => [],
        'cancelled' => [],
    ];

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'bepari_orders';
    }

    public static function items_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'bepari_order_items';
    }

    public static function payments_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'bepari_payments';
    }

    public static function notes_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'bepari_order_notes';
    }

    public static function can_transition(string $from, string $to): bool {
        if ($from === $to) {
            return true;
        }
        if (!in_array($to, self::STATUSES, true)) {
            return false;
        }
        $allowed = self::TRANSITIONS[$from] ?? [];
        return in_array($to, $allowed, true);
    }

    public static function insert(array $order, array $item): int {
        $items = isset($item[0]) && is_array($item[0]) ? $item : [$item];
        global $wpdb;
        $now = current_time('mysql');
        $order['created_at'] = $now;
        $order['updated_at'] = $now;
        // A failed insert leaves insert_id from an earlier query, so check the result itself.
        if ($wpdb->insert(self::table(), $order) === false) {
            return 0;
        }
        $id = (int) $wpdb->insert_id;
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row['order_id'] = $id;
            if ($wpdb->insert(self::items_table(), $row) === false) {
                // The caller rolls the transaction back on 0, so no order is left without its items.
                return 0;
            }
        }
        return $id;
    }

    public static function add_payment(array $payment): int {
        global $wpdb;
        $now = current_time('mysql');
        $payment['created_at'] = $now;
        $payment['updated_at'] = $now;
        $wpdb->insert(self::payments_table(), $payment);
        return (int) $wpdb->insert_id;
    }

    /** Courier-reported states that may skip the manual workflow (never from a terminal state). */
    private const WEBHOOK_STATES = ['shipped', 'delivered', 'returned'];

    /**
     * @return bool False when the requested status change was blocked (other fields are still saved).
     */
    public static function update(int $id, array $fields, bool $note_status = true, string $source = 'admin'): bool {
        global $wpdb;
        $old = self::find($id);
        $fields['updated_at'] = current_time('mysql');
        if (!isset($fields['status']) || !$old) {
            $wpdb->update(self::table(), $fields, ['id' => $id]);
            return true;
        }
        $new_status = (string) $fields['status'];
        $old_status = (string) ($old['status'] ?? '');
        $allowed = $new_status === $old_status
            || self::can_transition($old_status, $new_status)
            || (
                $source === 'webhook'
                && !in_array($old_status, ['fake', 'cancelled', 'returned'], true)
                && in_array($new_status, self::WEBHOOK_STATES, true)
            );
        if (!$allowed) {
            unset($fields['status']);
            if ($note_status) {
                self::add_note($id, sprintf('Blocked status change %s → %s (%s)', $old_status, $new_status, $source ?: 'unknown'));
            }
            if (count($fields) > 1) {
                $wpdb->update(self::table(), $fields, ['id' => $id]);
            }
            return false;
        }
        // When the parcel arrived: the review request waits from here.
        if ($new_status === 'delivered' && $old_status !== 'delivered') {
            $fields['delivered_at'] = current_time('mysql');
        }
        // Paid before delivery: the courier must not ask for the same money again.
        if ($new_status === 'paid' && $old_status !== 'paid' && !array_key_exists('collect_amount', $fields)) {
            $fields['collect_amount'] = self::collect_once_paid($old);
        }
        if ($new_status === 'no_answer') {
            $fields['call_attempts'] = (int) ($old['call_attempts'] ?? 0) + 1;
            $fields['last_call_at'] = current_time('mysql');
        }
        $wpdb->update(self::table(), $fields, ['id' => $id]);
        if ($note_status && $new_status !== $old_status) {
            self::add_note($id, sprintf('Status: %s → %s', $old_status, $new_status));
            do_action('bepari_order_status_changed', $id, $old_status, $new_status);
        }
        return true;
    }

    /**
     * What the buyer is asked to pay (or paid) through the order's own gateway. An offer
     * taken after the order raises the total, but not this.
     */
    public static function prepaid_amount(array $order): float {
        global $wpdb;
        $amount = $wpdb->get_var($wpdb->prepare(
            'SELECT amount FROM %i WHERE order_id = %d AND gateway = %s ORDER BY id LIMIT 1',
            self::payments_table(),
            (int) $order['id'],
            (string) $order['payment_method']
        ));
        return $amount === null || (float) $amount <= 0 ? (float) $order['total'] : (float) $amount;
    }

    /**
     * What the courier still collects once a bKash, Nagad or online payment has arrived.
     * An amount the shop has already lowered by hand stays; cash on delivery is not touched.
     */
    public static function collect_once_paid(array $order): float {
        $collect = round((float) $order['collect_amount'], 2);
        $total = round((float) $order['total'], 2);
        if (!in_array((string) $order['payment_method'], Prepaid::METHODS, true) || $collect < $total) {
            return $collect;
        }
        return max(0.0, round($total - self::prepaid_amount($order), 2));
    }

    public static function on_status_changed(int $id, string $old, string $new): void {
        $order = self::find($id);
        if (!$order) {
            return;
        }
        if ($new === 'confirmed') {
            Sms::order_confirmed($order);
        } elseif ($new === 'shipped') {
            Sms::order_shipped($order);
        } elseif ($new === 'delivered') {
            Sms::order_delivered($order);
        } elseif ($new === 'cancelled' && !in_array($old, ['pending', 'fake'], true)) {
            // Only a cancelled order the customer was already told about; a failed checkout stays silent.
            Sms::order_cancelled($order);
        }
    }

    public static function add_note(int $order_id, string $note, int $user_id = 0): void {
        $note = trim($note);
        if ($note === '' || $order_id <= 0) {
            return;
        }
        if (!\Bepari\Activator::has_table('order_notes')) {
            return;
        }
        global $wpdb;
        $wpdb->insert(self::notes_table(), [
            'order_id' => $order_id,
            'user_id' => $user_id > 0 ? $user_id : get_current_user_id(),
            'note' => bepari_clip($note, 2000),
            'created_at' => current_time('mysql'),
        ]);
    }

    public static function notes(int $order_id): array {
        if (!\Bepari\Activator::has_table('order_notes')) {
            return [];
        }
        global $wpdb;
        $table = self::notes_table();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, user_id, note, created_at FROM {$table} WHERE order_id = %d ORDER BY id DESC LIMIT 100",
                $order_id
            ),
            ARRAY_A
        );
        return is_array($rows) ? array_map(static function ($row) {
            return [
                'id' => (int) $row['id'],
                'userId' => (int) $row['user_id'],
                'note' => (string) $row['note'],
                'createdAt' => (string) $row['created_at'],
            ];
        }, $rows) : [];
    }

    /**
     * @param string $gateway Only that gateway's row (an advance has its own); '' for all.
     */
    public static function update_payment(int $order_id, array $fields, string $gateway = ''): void {
        global $wpdb;
        $fields['updated_at'] = current_time('mysql');
        $where = ['order_id' => $order_id];
        if ($gateway !== '') {
            $where['gateway'] = $gateway;
        }
        $wpdb->update(self::payments_table(), $fields, $where);
    }

    public static function find(int $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table(), $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function find_by_number(string $number): ?array {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE order_number = %s', self::table(), $number),
            ARRAY_A
        );
        return is_array($row) ? $row : null;
    }

    public static function items(int $order_id): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT name, qty, price, product_id, variation_id FROM %i WHERE order_id = %d', self::items_table(), $order_id),
            ARRAY_A
        );
        return is_array($rows) ? $rows : [];
    }

    public static function payment(int $order_id): ?array {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1', self::payments_table(), $order_id),
            ARRAY_A
        );
        return is_array($row) ? $row : null;
    }

    public static function phone_count(string $phone, string $since): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE phone = %s AND created_at >= %s AND status <> %s',
            self::table(),
            $phone,
            $since,
            'cancelled'
        ));
    }

    /**
     * First name and district of this page's latest real orders, for the "someone just ordered"
     * popup. Nothing else leaves the database: no phone, address or full name.
     *
     * @return list<array{name: string, place: string, ago: int}>
     */
    public static function recent_for_page(int $page_id, int $days, int $limit): array {
        global $wpdb;
        $since = wp_date('Y-m-d H:i:s', time() - max(1, $days) * DAY_IN_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT customer_name, district_name, created_at FROM %i WHERE page_id = %d AND created_at >= %s AND status NOT IN ('cancelled', 'fake', 'returned') ORDER BY created_at DESC LIMIT %d",
            self::table(),
            $page_id,
            $since,
            $limit
        ), ARRAY_A) ?: [];
        $now = current_time('timestamp');
        $out = [];
        foreach ($rows as $row) {
            $first = trim((string) strtok(trim((string) $row['customer_name']), " 	"));
            if ($first === '') {
                continue;
            }
            $out[] = [
                'name' => mb_substr($first, 0, 16),
                'place' => (string) $row['district_name'],
                'ago' => max(0, $now - (int) strtotime((string) $row['created_at'])),
            ];
        }
        return $out;
    }

    public static function next_number(): string {
        do {
            $number = 'BP-' . wp_date('ymd') . '-' . strtoupper(wp_generate_password(4, false, false));
        } while (self::find_by_number($number));
        return $number;
    }

    /**
     * The values for the list, export and tab-count filter, in the order of this WHERE clause
     * (each query writes it out in full, so the SQL stays one fixed string):
     *
     *   (%s = '' OR status = %s) AND (%s = '' OR payment_method = %s)
     *   AND created_at >= %s AND created_at <= %s
     *   AND (%s = '' OR customer_name LIKE %s OR phone LIKE %s OR order_number LIKE %s OR trx_id LIKE %s)
     *
     * An empty filter value turns its part off.
     *
     * @param array{search?:string,status?:string,from?:string,to?:string,payment_method?:string} $args
     * @return list<string>
     */
    private static function filter_values(array $args, bool $with_status = true): array {
        global $wpdb;
        $search = sanitize_text_field((string) ($args['search'] ?? ''));
        $status = sanitize_key((string) ($args['status'] ?? ''));
        $method = sanitize_key((string) ($args['payment_method'] ?? ''));
        $from = sanitize_text_field((string) ($args['from'] ?? ''));
        $to = sanitize_text_field((string) ($args['to'] ?? ''));

        $status = $with_status && in_array($status, self::STATUSES, true) ? $status : '';
        $from = preg_match('/^\d{4}-\d{2}-\d{2}/', $from) ? substr($from, 0, 10) . ' 00:00:00' : '1000-01-01 00:00:00';
        $to = preg_match('/^\d{4}-\d{2}-\d{2}/', $to) ? substr($to, 0, 10) . ' 23:59:59' : '9999-12-31 23:59:59';
        $like = '%' . $wpdb->esc_like($search) . '%';
        return [$status, $status, $method, $method, $from, $to, $search, $like, $like, $like, $like];
    }

    /**
     * @param array{search?:string,status?:string,page?:int,per_page?:int,from?:string,to?:string,payment_method?:string} $args
     */
    public static function query(array $args = []): array {
        global $wpdb;
        $page = max(1, (int) ($args['page'] ?? 1));
        $per_page = max(1, min(100, (int) ($args['per_page'] ?? 50)));
        $offset = ($page - 1) * $per_page;
        $filter = self::filter_values($args);
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR payment_method = %s)
                AND created_at >= %s AND created_at <= %s
                AND (%s = '' OR customer_name LIKE %s OR phone LIKE %s OR order_number LIKE %s OR trx_id LIKE %s)",
            self::table(),
            ...$filter
        ));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR payment_method = %s)
                AND created_at >= %s AND created_at <= %s
                AND (%s = '' OR customer_name LIKE %s OR phone LIKE %s OR order_number LIKE %s OR trx_id LIKE %s)
             ORDER BY id DESC LIMIT %d OFFSET %d",
            self::table(),
            ...[...$filter, $per_page, $offset]
        ), ARRAY_A);
        return [
            'orders' => array_map([self::class, 'summary'], is_array($rows) ? $rows : []),
            'total' => $total,
            'page' => $page,
            'perPage' => $per_page,
            'totalPages' => max(1, (int) ceil($total / $per_page)),
        ];
    }

    public static function summary(array $row): array {
        return [
            'id' => (int) $row['id'],
            'number' => $row['order_number'],
            'pageId' => (int) $row['page_id'],
            'status' => $row['status'],
            'name' => $row['customer_name'],
            'phone' => $row['phone'],
            'total' => (float) $row['total'],
            'method' => $row['payment_method'],
            'risk' => $row['risk'],
            'trxId' => $row['trx_id'],
            'trxVerified' => (int) ($row['trx_verified'] ?? 0) === 1,
            'collectAmount' => (float) ($row['collect_amount'] ?? $row['total']),
            'advance' => (float) ($row['advance'] ?? 0),
            'advanceMethod' => (string) ($row['advance_method'] ?? ''),
            'courier' => (string) ($row['courier'] ?? ''),
            'courierName' => \Bepari\Shipping\Manager::label((string) ($row['courier'] ?? '')),
            'trackingCode' => (string) ($row['tracking_code'] ?? ''),
            'callAttempts' => (int) ($row['call_attempts'] ?? 0),
            'lastCallAt' => (string) ($row['last_call_at'] ?? ''),
            'createdAt' => $row['created_at'],
        ];
    }

    public static function detail(array $row): array {
        $summary = self::summary($row);
        $summary['email'] = $row['email'];
        $summary['division'] = $row['division_name'];
        $summary['district'] = $row['district_name'];
        $summary['upazila'] = $row['upazila_name'];
        $summary['divisionId'] = (string) ($row['division_id'] ?? '');
        $summary['districtId'] = (string) ($row['district_id'] ?? '');
        $summary['upazilaId'] = (string) ($row['upazila_id'] ?? '');
        $summary['address'] = (string) $row['address'];
        $summary['note'] = (string) $row['customer_note'];
        $summary['qty'] = (int) $row['qty'];
        $summary['subtotal'] = (float) $row['subtotal'];
        $summary['shipping'] = (float) $row['shipping'];
        $summary['currency'] = $row['currency'];
        $summary['eventId'] = (string) ($row['event_id'] ?? '');
        $summary['attribution'] = self::decode_attribution($row['attribution'] ?? '');
        $summary['consignmentId'] = (string) ($row['consignment_id'] ?? '');
        $summary['courierStatus'] = (string) ($row['courier_status'] ?? '');
        $summary['language'] = (string) ($row['language'] ?? 'en');
        $summary['fraud'] = \Bepari\Fraud\Blacklist::score((string) $row['phone'], (string) $row['risk']);
        $summary['buyerHistory'] = \Bepari\Fraud\History::of((string) $row['phone'], (int) $row['id']);
        $summary['variant'] = (string) ($row['variant'] ?? '');
        $summary['otpVerified'] = (int) ($row['otp_verified'] ?? 0) === 1;
        $summary['codReceived'] = array_key_exists('cod_received', $row) && $row['cod_received'] !== null
            ? (float) $row['cod_received']
            : null;
        $summary['codSettled'] = (int) ($row['cod_settled'] ?? 0) === 1;
        $summary['codSettledAt'] = (string) ($row['cod_settled_at'] ?? '');
        $summary['codShort'] = (float) ($row['cod_short'] ?? 0);
        $summary['extra'] = self::decode_attribution($row['extra'] ?? '');
        $summary['discount'] = (float) ($row['discount'] ?? 0);
        $summary['coupon'] = (string) ($row['coupon'] ?? '');
        $summary['wcOrderId'] = (int) ($row['wc_order_id'] ?? 0);
        $summary['wcEditUrl'] = WcBridge::edit_url((int) ($row['wc_order_id'] ?? 0));
        $summary['items'] = self::items((int) $row['id']);
        $summary['notes'] = self::notes((int) $row['id']);
        $summary['allowedStatuses'] = self::TRANSITIONS[(string) $row['status']] ?? [];
        // The buyer's confirm link, to send by hand (WhatsApp) as well.
        $summary['confirmLink'] = \Bepari\Front\BuyerConfirm::link($row);
        $payment = self::payment((int) $row['id']);
        $summary['paymentStatus'] = $payment['status'] ?? '';
        return $summary;
    }

    public static function decode_attribution($raw): array {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function trx_exists(string $trx_id, int $except_id = 0): bool {
        if ($trx_id === '') {
            return false;
        }
        global $wpdb;
        // An $except_id of 0 leaves no order out.
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE trx_id = %s AND status <> %s AND (%d = 0 OR id <> %d) LIMIT 1',
            self::table(),
            $trx_id,
            'cancelled',
            $except_id,
            $except_id
        )) > 0;
    }

    public static function bulk_status(array $ids, string $status): int {
        if (!in_array($status, self::STATUSES, true) || $ids === []) {
            return 0;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $updated = 0;
        foreach ($ids as $id) {
            $order = self::find($id);
            if (!$order) {
                continue;
            }
            $from = (string) ($order['status'] ?? '');
            if (!self::can_transition($from, $status)) {
                continue;
            }
            self::update($id, ['status' => $status]);
            $updated++;
        }
        return $updated;
    }

    /**
     * Unpaginated export (chunks of 500, max 5000). Ignores page/per_page.
     *
     * @param array{search?:string,status?:string,from?:string,to?:string,payment_method?:string,limit?:int} $args
     */
    public static function export_rows(array $args = []): array {
        global $wpdb;
        $limit = max(1, min(5000, (int) ($args['limit'] ?? 5000)));
        $chunk = 500;
        $filter = self::filter_values($args);
        $out = [];
        $offset = 0;
        while ($offset < $limit) {
            $take = min($chunk, $limit - $offset);
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR payment_method = %s)
                    AND created_at >= %s AND created_at <= %s
                    AND (%s = '' OR customer_name LIKE %s OR phone LIKE %s OR order_number LIKE %s OR trx_id LIKE %s)
                 ORDER BY id DESC LIMIT %d OFFSET %d",
                self::table(),
                ...[...$filter, $take, $offset]
            ), ARRAY_A);
            if (!is_array($rows) || $rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $out[] = $row;
            }
            $offset += count($rows);
            if (count($rows) < $take) {
                break;
            }
        }
        return $out;
    }

    /**
     * Single GROUP BY status query for tab badges.
     *
     * @param array{search?:string,from?:string,to?:string,payment_method?:string} $args
     * @return array<string, int>
     */
    public static function counts(array $args = []): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) AS total FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR payment_method = %s)
                AND created_at >= %s AND created_at <= %s
                AND (%s = '' OR customer_name LIKE %s OR phone LIKE %s OR order_number LIKE %s OR trx_id LIKE %s)
             GROUP BY status",
            self::table(),
            ...self::filter_values($args, false)
        ), ARRAY_A);

        $out = [
            'all' => 0,
            'pending' => 0,
            'no_answer' => 0,
            'confirmed' => 0,
            'awaiting_payment' => 0,
            'paid' => 0,
            'shipped' => 0,
            'delivered' => 0,
            'returned' => 0,
            'cancelled' => 0,
            'fake' => 0,
        ];
        foreach ((array) $rows as $row) {
            $key = sanitize_key((string) ($row['status'] ?? ''));
            $n = (int) ($row['total'] ?? 0);
            if (array_key_exists($key, $out)) {
                $out[$key] = $n;
            }
            $out['all'] += $n;
        }
        return $out;
    }

    public static function validate_customer_fields(array $fields): array|\WP_Error {
        $out = [];
        if (array_key_exists('customer_name', $fields)) {
            $name = sanitize_text_field((string) $fields['customer_name']);
            if ($name === '') {
                return new \WP_Error('bepari_invalid_name', 'Name is required.', ['status' => 400]);
            }
            $out['customer_name'] = $name;
        }
        if (array_key_exists('phone', $fields)) {
            $phone = Phone::normalize((string) $fields['phone']);
            if (Phone::error($phone)) {
                return new \WP_Error('bepari_invalid_phone', 'Invalid phone.', ['status' => 400]);
            }
            $out['phone'] = $phone;
        }
        if (array_key_exists('email', $fields)) {
            $email = sanitize_email((string) $fields['email']);
            $out['email'] = $email;
        }
        foreach (['division_id', 'district_id', 'upazila_id'] as $key) {
            if (array_key_exists($key, $fields)) {
                $out[$key] = sanitize_text_field((string) $fields[$key]);
            }
        }
        foreach (['division_name', 'district_name', 'upazila_name'] as $key) {
            if (array_key_exists($key, $fields)) {
                $out[$key] = sanitize_text_field((string) $fields[$key]);
            }
        }
        if (array_key_exists('address', $fields)) {
            $out['address'] = sanitize_textarea_field((string) $fields['address']);
        }
        return $out;
    }
}
