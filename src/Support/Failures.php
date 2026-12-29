<?php
/**
 * What did not go through: SMS, courier bookings, wallet and card payment checks, sales sent to Meta.
 * Kept in one short list so the shop sees it, instead of in order notes nobody reads.
 *
 * @package Bepari
 */

namespace Bepari\Support;

use Bepari\Options;

final class Failures {
    public const OPTION = 'bepari_failures';
    public const TYPES = ['sms', 'courier', 'wallet', 'sslcommerz', 'meta'];
    private const KEEP = 30 * DAY_IN_SECONDS;
    /** Per type, so a run of unsent SMS does not push the others out. */
    private const MAX = 100;

    public static function register(): void {
        add_action('bepari_order_status_changed', [self::class, 'on_status_changed'], 40, 3);
    }

    /**
     * The same failure again only raises its count and moves it to the top.
     *
     * @param array{order_id?:int,order?:string,phone?:string,context?:string,detail?:string} $info
     */
    public static function add(string $type, string $code, array $info = []): void {
        if (!in_array($type, self::TYPES, true)) {
            return;
        }
        $entry = [
            'type' => $type,
            'code' => sanitize_key($code),
            'context' => sanitize_key((string) ($info['context'] ?? '')),
            'order_id' => max(0, (int) ($info['order_id'] ?? 0)),
            'order' => sanitize_text_field((string) ($info['order'] ?? '')),
            'phone' => preg_replace('/[^\d+]/', '', (string) ($info['phone'] ?? '')) ?? '',
        ];
        $id = substr(md5(implode('|', $entry)), 0, 16);
        $rows = self::stored();
        $count = 1;
        foreach ($rows as $key => $row) {
            if ($row['id'] === $id) {
                $count = (int) $row['count'] + 1;
                unset($rows[$key]);
            }
        }
        array_unshift($rows, ['id' => $id, 'time' => time(), 'count' => $count, 'detail' => self::clean((string) ($info['detail'] ?? ''))] + $entry);
        self::save($rows);
    }

    /** @return list<array<string, mixed>> Newest first. */
    public static function all(): array {
        return self::stored();
    }

    /** How many in the last day. */
    public static function recent(): int {
        $since = time() - DAY_IN_SECONDS;
        return count(array_filter(self::stored(), static fn ($row) => $row['time'] >= $since));
    }

    public static function dismiss(string $id): void {
        self::save(array_filter(self::stored(), static fn ($row) => $row['id'] !== $id));
    }

    public static function clear(): void {
        delete_option(self::OPTION);
    }

    /** Taken out when a buyer's data is erased. */
    public static function forget(array $phones, array $order_ids): void {
        $phones = array_filter(array_map(static fn ($phone) => preg_replace('/[^\d+]/', '', (string) $phone), $phones));
        $rows = self::stored();
        $left = array_filter($rows, static fn ($row) => !($row['phone'] !== '' && in_array($row['phone'], $phones, true)) && !($row['order_id'] > 0 && in_array($row['order_id'], $order_ids, true)));
        if (count($left) !== count($rows)) {
            self::save($left);
        }
    }

    /** An order's failures of this kind are over. */
    public static function resolve(string $type, int $order_id): void {
        $rows = self::stored();
        $left = array_filter($rows, static fn ($row) => $row['type'] !== $type || $row['order_id'] !== $order_id);
        if (count($left) !== count($rows)) {
            self::save($left);
        }
    }

    /** Sorted out by hand: the shop moved the order on. */
    public static function on_status_changed(int $id, string $old, string $new): void {
        if (in_array($new, ['confirmed', 'paid', 'shipped', 'delivered', 'cancelled', 'fake', 'returned'], true)) {
            self::resolve('wallet', $id);
        }
        if (in_array($new, ['shipped', 'delivered', 'cancelled', 'fake', 'returned'], true)) {
            self::resolve('courier', $id);
        }
    }

    /** Plain, short, and without any saved key or password. */
    private static function clean(string $detail): string {
        foreach (Options::secrets() as $secret) {
            if (is_string($secret) && strlen($secret) >= 6) {
                $detail = str_replace([$secret, rawurlencode($secret)], '***', $detail);
            }
        }
        return bepari_clip(trim(wp_strip_all_tags($detail)), 300);
    }

    /** @return list<array<string, mixed>> */
    private static function stored(): array {
        $rows = get_option(self::OPTION, []);
        $since = time() - self::KEEP;
        return array_values(array_filter(
            is_array($rows) ? $rows : [],
            static fn ($row) => is_array($row) && isset($row['id'], $row['type'], $row['time']) && $row['time'] >= $since
        ));
    }

    private static function save(array $rows): void {
        $seen = [];
        $kept = [];
        foreach ($rows as $row) {
            $seen[$row['type']] = ($seen[$row['type']] ?? 0) + 1;
            if ($seen[$row['type']] <= self::MAX) {
                $kept[] = $row;
            }
        }
        update_option(self::OPTION, $kept, false);
    }
}
