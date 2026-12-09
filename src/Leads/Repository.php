<?php
/**
 * Incomplete checkout phone captures.
 *
 * @package Bepari
 */

namespace Bepari\Leads;

final class Repository {
    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'bepari_leads';
    }

    public static function capture(int $page_id, string $phone, string $session, string $name = ''): void {
        global $wpdb;
        $now = current_time('mysql');
        $existing = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE page_id = %d AND phone = %s AND converted = 0 ORDER BY id DESC LIMIT 1',
            self::table(),
            $page_id,
            $phone
        ));
        if ($existing) {
            $wpdb->update(self::table(), [
                'session_id' => $session,
                'name' => $name,
                'updated_at' => $now,
                // Typed again: whether to remind is decided afresh.
                'reminder_skipped' => 0,
            ], ['id' => (int) $existing]);
            return;
        }
        $wpdb->insert(self::table(), [
            'page_id' => $page_id,
            'phone' => $phone,
            'name' => $name,
            'session_id' => $session,
            'converted' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** The visitor ordered: the lead is done, and remembers the order (for "recovered by the reminder"). */
    public static function mark_converted(int $page_id, string $phone, int $order_id = 0): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET converted = 1, order_id = %d, updated_at = %s WHERE page_id = %d AND phone = %s AND converted = 0',
            self::table(),
            $order_id,
            current_time('mysql'),
            $page_id,
            $phone
        ));
    }

    /**
     * @param array{page?:int,per_page?:int}|int $args
     */
    public static function query($args = 100): array {
        global $wpdb;
        if (is_int($args)) {
            $args = ['per_page' => $args, 'page' => 1];
        }
        $page = max(1, (int) ($args['page'] ?? 1));
        $per_page = max(1, min(100, (int) ($args['per_page'] ?? 50)));
        $offset = ($page - 1) * $per_page;
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE converted = 0', self::table()));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE converted = 0 ORDER BY updated_at DESC LIMIT %d OFFSET %d',
                self::table(),
                $per_page,
                $offset
            ),
            ARRAY_A
        );
        $leads = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'pageId' => (int) $row['page_id'],
                'phone' => $row['phone'],
                'name' => $row['name'],
                'updatedAt' => $row['updated_at'],
                'createdAt' => $row['created_at'],
                'remindedAt' => (string) ($row['reminded_at'] ?? ''),
            ];
        }, is_array($rows) ? $rows : []);
        return [
            'leads' => $leads,
            'total' => $total,
            'page' => $page,
            'perPage' => $per_page,
            'totalPages' => max(1, (int) ceil($total / $per_page)),
        ];
    }
}
