<?php
/**
 * One buyer's data: what Bepari holds, a copy of it, and erasing it.
 * Used by WordPress's Export and Erase Personal Data tools (which ask by email)
 * and by Settings > Privacy (which also asks by phone number or order number,
 * because most buyers give no email).
 *
 * @package Bepari
 */

namespace Bepari\Privacy;

use Bepari\Fraud\Blacklist;
use Bepari\Leads\Repository as Leads;
use Bepari\Orders\Repository as Orders;
use Bepari\Region\Phone;

final class PersonalData {
    /** Orders still being handled are kept: delivery and accounting need them. */
    public const ERASABLE = ['delivered', 'cancelled', 'returned', 'fake'];

    private const LIMIT = 1000;

    public static function register(): void {
        add_filter('wp_privacy_personal_data_exporters', static function (array $exporters): array {
            $exporters['bepari'] = [
                'exporter_friendly_name' => 'Bepari orders',
                'callback' => [self::class, 'wp_export'],
            ];
            return $exporters;
        });
        add_filter('wp_privacy_personal_data_erasers', static function (array $erasers): array {
            $erasers['bepari'] = [
                'eraser_friendly_name' => 'Bepari orders',
                'callback' => [self::class, 'wp_erase'],
            ];
            return $erasers;
        });
    }

    /** @return array{data:list<array<string,mixed>>,done:bool} */
    public static function wp_export(string $email, int $page = 1): array {
        return ['data' => self::export(self::find($email, '')), 'done' => true];
    }

    /** @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool} */
    public static function wp_erase(string $email, int $page = 1): array {
        $result = self::erase(self::find($email, ''));
        return [
            'items_removed' => $result['removed'] > 0,
            'items_retained' => $result['retained'] > 0,
            'messages' => $result['messages'],
            'done' => true,
        ];
    }

    /**
     * What the shop holds for an email address or a phone number. By email, the
     * unfinished orders (which carry no email) of the phones on those orders come too.
     *
     * @return array{orders:list<array<string,mixed>>,leads:list<array<string,mixed>>,phones:list<string>}
     */
    public static function find(string $email, string $phone): array {
        global $wpdb;
        $email = is_email(strtolower(trim($email))) ? strtolower(trim($email)) : '';
        $phone = Phone::normalize($phone);
        $none = ['orders' => [], 'leads' => [], 'phones' => []];
        if ($email === '' && $phone === '') {
            return $none;
        }
        // An empty value matches nothing.
        $orders = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE (email <> '' AND email = %s) OR (phone <> '' AND phone = %s) ORDER BY id LIMIT %d",
            Orders::table(),
            $email,
            $phone,
            self::LIMIT
        ), ARRAY_A);
        $orders = is_array($orders) ? $orders : [];
        $phones = array_values(array_unique(array_filter(array_merge([$phone], array_column($orders, 'phone')))));
        $leads = [];
        foreach ($phones as $number) {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE phone <> '' AND phone = %s ORDER BY id LIMIT %d", Leads::table(), $number, self::LIMIT), ARRAY_A);
            $leads = array_merge($leads, is_array($rows) ? $rows : []);
        }
        return ['orders' => $orders, 'leads' => $leads, 'phones' => $phones];
    }

    /**
     * Email, phone number or order number, as typed in the admin.
     *
     * @return array{email:string,phone:string}
     */
    public static function resolve(string $query): array {
        $query = trim($query);
        if (str_contains($query, '@')) {
            return ['email' => $query, 'phone' => ''];
        }
        $order = $query !== '' ? Orders::find_by_number($query) : null;
        if ($order) {
            return ['email' => '', 'phone' => (string) $order['phone']];
        }
        return ['email' => '', 'phone' => $query];
    }

    /** @return list<array<string,mixed>> Groups in WordPress's export format. */
    public static function export(array $found): array {
        $groups = [];
        $reviews = self::reviews($found['orders']);
        foreach ($found['orders'] as $order) {
            $items = array_map(static fn ($item) => $item['name'] . ' × ' . $item['qty'], Orders::items((int) $order['id']));
            $attribution = json_decode((string) ($order['attribution'] ?? ''), true);
            $attribution = is_array($attribution) ? $attribution : [];
            $campaign = array_filter(array_intersect_key($attribution, array_flip(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'])));
            $extra = json_decode((string) ($order['extra'] ?? ''), true);
            $fields = [
                'Order number' => $order['order_number'],
                'Date' => $order['created_at'],
                'Status' => $order['status'],
                'Name' => $order['customer_name'],
                'Phone' => $order['phone'],
                'Email' => $order['email'],
                'Address' => implode(', ', array_filter([$order['address'], $order['upazila_name'], $order['district_name'], $order['division_name']])),
                'Products' => implode('; ', $items),
                'Total' => $order['total'] . ' ' . $order['currency'],
                'Payment method' => $order['payment_method'],
                'Payment transaction ID' => $order['trx_id'],
                'Courier' => trim(\Bepari\Shipping\Manager::label((string) $order['courier']) . ' ' . $order['tracking_code']),
                'Note from the buyer' => $order['customer_note'],
                'IP address' => $attribution['cip'] ?? '',
                'Browser' => $attribution['cua'] ?? '',
                'Campaign' => implode(', ', array_map(static fn ($key, $value) => $key . '=' . $value, array_keys($campaign), $campaign)),
            ];
            foreach (is_array($extra) ? $extra : [] as $field) {
                $fields[(string) ($field['label'] ?? 'Field')] = (string) ($field['value'] ?? '');
            }
            $groups[] = [
                'group_id' => 'bepari-orders',
                'group_label' => 'Bepari orders',
                'item_id' => 'bepari-order-' . $order['id'],
                'data' => self::rows($fields),
            ];
        }
        foreach ($found['leads'] as $lead) {
            $groups[] = [
                'group_id' => 'bepari-leads',
                'group_label' => 'Bepari unfinished orders',
                'item_id' => 'bepari-lead-' . $lead['id'],
                'data' => self::rows([
                    'Name' => $lead['name'],
                    'Phone' => $lead['phone'],
                    'Page' => get_the_title((int) $lead['page_id']),
                    'Date' => $lead['created_at'],
                    'Reminder SMS sent' => (string) ($lead['reminded_at'] ?? ''),
                ]),
            ];
        }
        foreach ($reviews as $comment) {
            $groups[] = [
                'group_id' => 'bepari-reviews',
                'group_label' => 'Bepari reviews',
                'item_id' => 'bepari-review-' . $comment->comment_ID,
                'data' => self::rows([
                    'Name' => $comment->comment_author,
                    'Review' => $comment->comment_content,
                    'Date' => $comment->comment_date,
                ]),
            ];
        }
        return $groups;
    }

    /**
     * Takes the personal details off finished orders, deletes unfinished orders
     * (leads) and reviewer names, and leaves the figures reports need.
     *
     * @return array{removed:int,retained:int,messages:list<string>}
     */
    public static function erase(array $found): array {
        global $wpdb;
        $removed = 0;
        $retained = 0;
        $messages = [];
        $erasable = (array) apply_filters('bepari_privacy_erasable_statuses', self::ERASABLE);
        $done_orders = [];
        foreach ($found['orders'] as $order) {
            $id = (int) $order['id'];
            if (!in_array($order['status'], $erasable, true)) {
                $retained++;
                /* translators: 1: order number, 2: its status */
                $messages[] = sprintf('Order %1$s is still open (%2$s) and was kept. Erase again after it is delivered or cancelled.', $order['order_number'], $order['status']);
                continue;
            }
            $wpdb->update(Orders::table(), [
                'customer_name' => '[erased]',
                'phone' => '',
                'email' => '',
                'address' => '',
                'customer_note' => '',
                'attribution' => '',
                'session_id' => '',
                'extra' => '',
                'updated_at' => current_time('mysql'),
            ], ['id' => $id]);
            $wpdb->update(Orders::payments_table(), ['raw_response' => ''], ['order_id' => $id]);
            $wpdb->delete(Orders::notes_table(), ['order_id' => $id]);
            Orders::add_note($id, 'Personal data erased.');
            self::erase_store_copy((int) $order['wc_order_id']);
            $done_orders[] = $order;
            $removed++;
        }
        foreach ($found['leads'] as $lead) {
            $wpdb->delete(Leads::table(), ['id' => (int) $lead['id']]);
            $removed++;
        }
        $removed += self::erase_reviews($done_orders);
        // Only the orders that were erased; an open order's details are still needed.
        $erased_phones = array_values(array_unique(array_column($done_orders, 'phone')));
        $open_phones = array_column(array_filter($found['orders'], static fn ($order) => !in_array($order['status'], $erasable, true)), 'phone');
        \Bepari\Support\Failures::forget(array_values(array_diff(array_merge($erased_phones, array_column($found['leads'], 'phone')), $open_phones)), array_map('intval', array_column($done_orders, 'id')));
        foreach ($found['phones'] as $phone) {
            if (Blacklist::has($phone)) {
                $retained++;
                $messages[] = 'A phone number on the block list was kept, to refuse further fake orders.';
                break;
            }
        }
        return ['removed' => $removed, 'retained' => $retained, 'messages' => array_values(array_unique($messages))];
    }

    /** What the admin screen shows before anything is erased. */
    public static function summary(array $found): array {
        $erasable = (array) apply_filters('bepari_privacy_erasable_statuses', self::ERASABLE);
        return [
            'orders' => array_map(static fn ($order) => [
                'id' => (int) $order['id'],
                'number' => (string) $order['order_number'],
                'status' => (string) $order['status'],
                'date' => (string) $order['created_at'],
                'total' => (float) $order['total'],
                'erasable' => in_array($order['status'], $erasable, true),
            ], $found['orders']),
            'leads' => count($found['leads']),
            'reviews' => count(self::reviews($found['orders'])),
            'blocked' => array_reduce($found['phones'], static fn ($any, $phone) => $any || Blacklist::has($phone), false),
        ];
    }

    /** The store's own copy of the order (WooCommerce), when Bepari made one. */
    private static function erase_store_copy(int $wc_order_id): void {
        if ($wc_order_id <= 0 || !function_exists('wc_get_order') || !class_exists('WC_Privacy_Erasers') || !method_exists('WC_Privacy_Erasers', 'remove_order_personal_data')) {
            return;
        }
        $copy = wc_get_order($wc_order_id);
        if ($copy) {
            \WC_Privacy_Erasers::remove_order_personal_data($copy);
        }
    }

    /** @return int Reviews made anonymous. */
    private static function erase_reviews(array $orders): int {
        $count = 0;
        foreach (self::reviews($orders) as $comment) {
            wp_update_comment([
                'comment_ID' => (int) $comment->comment_ID,
                'comment_author' => 'Anonymous',
                'comment_author_email' => '',
                'comment_author_url' => '',
                'comment_author_IP' => '',
                'comment_agent' => '',
            ]);
            $photo = (int) get_comment_meta((int) $comment->comment_ID, '_bepari_photo', true);
            if ($photo > 0) {
                wp_delete_attachment($photo, true);
                delete_comment_meta((int) $comment->comment_ID, '_bepari_photo');
            }
            $count++;
        }
        return $count;
    }

    /** @return list<\WP_Comment> */
    private static function reviews(array $orders): array {
        $ids = array_map('intval', array_column($orders, 'id'));
        if ($ids === []) {
            return [];
        }
        $found = get_comments([
            'type' => 'review',
            'status' => 'all',
            'meta_query' => [['key' => '_bepari_order', 'value' => $ids, 'compare' => 'IN']], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
        ]);
        return is_array($found) ? array_values($found) : [];
    }

    /** @return list<array{name:string,value:string}> Only the fields that have a value. */
    private static function rows(array $fields): array {
        $rows = [];
        foreach ($fields as $name => $value) {
            if (trim((string) $value) !== '') {
                $rows[] = ['name' => (string) $name, 'value' => (string) $value];
            }
        }
        return $rows;
    }
}
