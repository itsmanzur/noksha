<?php
/**
 * Reads pixel IDs from what sellers paste: the ID, the whole pixel code, or a link.
 * Anything else gives '', never a made-up ID. admin-src/pixelInput.js does the same.
 *
 * @package Bepari
 */

namespace Bepari\Analytics;

final class PixelInput {
    public static function meta(string $value): string {
        $value = self::plain($value);
        foreach ([
            '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"]?(\d+)/',
            '/facebook\.com\/tr\/?\?(?:[^\s"\']*?[&;])?id=(\d+)/',
            '/events_manager2?\/list\/[a-z_]+\/(\d+)/',
        ] as $pattern) {
            if (preg_match($pattern, $value, $found)) {
                return $found[1];
            }
        }
        $digits = preg_replace('/[\s-]+/', '', $value) ?? '';
        return preg_match('/^\d+$/', $digits) ? $digits : '';
    }

    public static function ga4(string $value): string {
        return preg_match('/\bG-[A-Z0-9]+\b/', strtoupper(self::plain($value)), $found) ? $found[0] : '';
    }

    public static function tiktok(string $value): string {
        $value = self::plain($value);
        if (preg_match('/ttq\.load\(\s*[\'"]([A-Za-z0-9]+)/', $value, $found) || preg_match('/[?&;]sdkid=([A-Za-z0-9]+)/', $value, $found)) {
            return $found[1];
        }
        return preg_match('/^[A-Za-z0-9]+$/', $value) ? $value : '';
    }

    /** Meta's codes look like TEST12345. A browser may fill in a user name here. */
    public static function test_code(string $value): string {
        return preg_match('/^TEST[A-Z0-9]{1,16}$/', strtoupper(self::plain($value)), $found) ? $found[0] : '';
    }

    private static function plain(string $value): string {
        return trim(str_replace(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range('0', '9'), $value));
    }
}
