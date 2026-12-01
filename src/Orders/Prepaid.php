<?php
/**
 * A discount for paying the whole amount now (bKash, Nagad or online), so
 * more buyers pay before the parcel leaves instead of on delivery.
 *
 * Taken off the products, not the delivery charge. The page script shows the
 * same amount; checkout works it out again and never trusts the browser's.
 *
 * @package Noksha
 */

namespace Noksha\Orders;

final class Prepaid {
    public const TYPES = ['off', 'fixed', 'percent'];
    /** Paying in full before delivery. */
    public const METHODS = ['manual_bkash', 'manual_nagad', 'sslcommerz'];
    public const MAX_PERCENT = 50;

    /**
     * @return array{type:string,amount:float}
     */
    public static function clean($prepaid): array {
        $prepaid = is_array($prepaid) ? $prepaid : [];
        $type = (string) ($prepaid['type'] ?? 'off');
        $type = in_array($type, self::TYPES, true) ? $type : 'off';
        $amount = (float) ($prepaid['amount'] ?? 0);
        $amount = $type === 'percent'
            ? max(0.0, min((float) self::MAX_PERCENT, round($amount, 2)))
            : max(0.0, min(100000.0, round($amount, 2)));
        return ['type' => $amount > 0 ? $type : 'off', 'amount' => $amount];
    }

    /**
     * The discount for this payment method on these products (after quantity discounts).
     */
    public static function amount(array $checkout, string $method, float $products): float {
        $rule = self::clean($checkout['prepaid'] ?? []);
        if ($rule['type'] === 'off' || !in_array($method, self::METHODS, true) || $products <= 0) {
            return 0.0;
        }
        $off = $rule['type'] === 'percent' ? round($products * $rule['amount'] / 100, 2) : $rule['amount'];
        return round(min($off, $products), 2);
    }

    /** "Save ৳50" or "Save 5%" beside the payment methods; '' when off. */
    public static function label(array $checkout, string $lang): string {
        $rule = self::clean($checkout['prepaid'] ?? []);
        if ($rule['type'] === 'off') {
            return '';
        }
        $value = $rule['type'] === 'percent'
            ? rtrim(rtrim(number_format($rule['amount'], 2, '.', ''), '0'), '.') . '%'
            : \Noksha\Pages\Renderer::money($rule['amount'], $lang);
        return sprintf(\Noksha\I18n\Catalog::line($lang, 'prepaid_save'), $value);
    }
}
