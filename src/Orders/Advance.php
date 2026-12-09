<?php
/**
 * An advance on a cash-on-delivery order: the buyer sends the delivery charge
 * (or a set amount) by bKash or Nagad before the order is accepted, and the
 * courier collects the rest. A buyer who has paid something rarely refuses
 * the parcel.
 *
 * The page decides how much and from whom; this class keeps that rule in one
 * place for checkout, the page script and the order screens.
 *
 * @package Bepari
 */

namespace Bepari\Orders;

use Bepari\Options;
use Bepari\Payments\Manager;

final class Advance {
    public const MODES = ['off', 'delivery', 'fixed'];
    public const WHO = ['all', 'outside', 'risky'];
    public const WALLETS = ['manual_bkash', 'manual_nagad'];
    public const DHAKA = '47';

    /**
     * The page's advance setting, cleaned.
     *
     * @return array{mode:string,amount:float,who:string}
     */
    public static function clean($advance): array {
        $advance = is_array($advance) ? $advance : [];
        $mode = (string) ($advance['mode'] ?? 'off');
        $who = (string) ($advance['who'] ?? 'all');
        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'off',
            'amount' => round(max(0.0, min(100000.0, (float) ($advance['amount'] ?? 0))), 2),
            'who' => in_array($who, self::WHO, true) ? $who : 'all',
        ];
    }

    /**
     * The wallets a buyer can send the advance to: turned on, with a number.
     *
     * @return list<string>
     */
    public static function wallets(): array {
        return (new Manager())->available(self::WALLETS);
    }

    /**
     * How much the buyer sends now; 0 when no advance applies.
     *
     * @param array<string, mixed> $checkout The page's order form settings.
     * @param string $district_id The buyer's district ('' when the form does not ask).
     * @param string $area_id     The delivery area the buyer picked ('' when none).
     * @param string $risk        'ok', or 'review' for a phone that ordered again and again.
     */
    public static function amount(array $checkout, float $shipping, float $total, string $district_id, string $area_id, string $risk): float {
        $rule = self::clean($checkout['advance'] ?? []);
        if ($rule['mode'] === 'off' || self::wallets() === []) {
            return 0.0;
        }
        $applies = match ($rule['who']) {
            'risky' => $risk !== 'ok',
            'outside' => !self::inside_dhaka($district_id, $area_id),
            default => true,
        };
        if (!$applies) {
            return 0.0;
        }
        $amount = $rule['mode'] === 'delivery' ? $shipping : $rule['amount'];
        return round(max(0.0, min($amount, $total)), 2);
    }

    /** Known to be inside Dhaka: the Dhaka district, or the "inside Dhaka" area. */
    public static function inside_dhaka(string $district_id, string $area_id): bool {
        if ($area_id !== '') {
            return $area_id === 'inside_dhaka';
        }
        return $district_id === self::DHAKA;
    }

    /**
     * What the page script needs; null when the page takes no advance.
     *
     * @return array<string, mixed>|null
     */
    public static function config(array $checkout, string $lang): ?array {
        $rule = self::clean($checkout['advance'] ?? []);
        $wallets = self::wallets();
        if ($rule['mode'] === 'off' || $wallets === []) {
            return null;
        }
        $gateways = Options::settings()['gateways'];
        return $rule + [
            'dhaka' => self::DHAKA,
            'wallets' => array_map(static fn(string $id): array => [
                'id' => $id,
                'number' => (string) ($gateways[$id]['number'] ?? ''),
                'label' => \Bepari\I18n\Catalog::line($lang, 'pay_' . $id),
            ], $wallets),
        ];
    }
}
