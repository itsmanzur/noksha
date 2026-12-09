<?php
/**
 * A buyer's track record on this shop, from the shop's own orders.
 *
 * Steadfast has no public "fraud check" service, so this counts what the shop
 * itself knows about a phone number: parcels delivered, parcels sent back.
 * No other shop's data is used and nothing leaves the database.
 *
 * @package Bepari
 */

namespace Bepari\Fraud;

use Bepari\Options;
use Bepari\Region\Phone;

final class History {
    /**
     * @return array{orders:int,delivered:int,returned:int,cancelled:int,open:int,rate:?int,label:string}
     */
    public static function of(string $phone, int $exclude_order_id = 0): array {
        $empty = ['orders' => 0, 'delivered' => 0, 'returned' => 0, 'cancelled' => 0, 'open' => 0, 'rate' => null, 'label' => 'new'];
        $phone = Phone::normalize($phone);
        if ($phone === '' || Phone::error($phone)) {
            return $empty;
        }
        global $wpdb;
        $table = \Bepari\Orders\Repository::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) n FROM {$table} WHERE phone = %s AND id <> %d GROUP BY status",
            $phone,
            $exclude_order_id
        ), ARRAY_A);
        $out = $empty;
        foreach ((array) $rows as $row) {
            $n = (int) $row['n'];
            $out['orders'] += $n;
            switch ((string) $row['status']) {
                case 'delivered':
                    $out['delivered'] += $n;
                    break;
                case 'returned':
                    $out['returned'] += $n;
                    break;
                case 'cancelled':
                    $out['cancelled'] += $n;
                    break;
                default:
                    $out['open'] += $n;
            }
        }
        $closed = $out['delivered'] + $out['returned'];
        $out['rate'] = $closed > 0 ? (int) round($out['delivered'] / $closed * 100) : null;
        $out['label'] = self::label($out);
        return $out;
    }

    /**
     * new: no finished parcels yet. good: most arrived. watch: one sent back with a weak record.
     * bad: two or more sent back and fewer than 6 in 10 arrived.
     *
     * @param array{delivered:int,returned:int,rate:?int} $h
     */
    private static function label(array $h): string {
        if ($h['rate'] === null) {
            return 'new';
        }
        if ($h['returned'] >= 2 && $h['rate'] < 60) {
            return 'bad';
        }
        if ($h['returned'] >= 1 && $h['rate'] < 70) {
            return 'watch';
        }
        return 'good';
    }

    public static function enabled(): bool {
        return (Options::settings()['fraud_history'] ?? true) !== false;
    }

    /** True when the buyer's record says to treat the order as risky (OTP, advance, review). */
    public static function risky(string $phone): bool {
        if (!self::enabled()) {
            return false;
        }
        return in_array(self::of($phone)['label'], ['bad', 'watch'], true);
    }
}
