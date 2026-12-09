<?php
/**
 * Bangladesh mobile numbers.
 *
 * @package Bepari
 */

namespace Bepari\Region;

final class Phone {
    public static function normalize(string $raw): string {
        // Bangla digits (০১৭…) count as the same number as 017….
        $raw = strtr($raw, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = '0' . substr($digits, 3);
        }
        return $digits;
    }

    public static function error(string $phone): ?string {
        if (!preg_match('/^01[3-9]\d{8}$/', $phone)) {
            return 'invalid_phone';
        }
        $rest = substr($phone, 3);
        if (preg_match('/^(\d)\1+$/', $rest)) {
            return 'invalid_phone';
        }
        if (str_contains($rest, '00000000')) {
            return 'invalid_phone';
        }
        return null;
    }
}
