<?php
/**
 * The shop's own courier: any delivery service Bepari does not connect to, or the
 * shop's own rider. Nothing is sent anywhere; the shop hands the parcel over
 * itself and Bepari keeps the name, the tracking code and the order's status.
 *
 * @package Bepari
 */

namespace Bepari\Shipping;

use Bepari\Options;

final class CustomCourier implements Courier {
    public const ID = 'custom';

    public function __construct(private string $tracking = '') {
    }

    public function id(): string {
        return self::ID;
    }

    public static function name(): string {
        return trim((string) (Options::settings()['couriers'][self::ID]['name'] ?? ''));
    }

    public function ready(): bool {
        return !empty(Options::settings()['couriers'][self::ID]['enabled']) && self::name() !== '';
    }

    public function book(array $order): array {
        if (!$this->ready()) {
            return ['error' => 'courier_not_ready'];
        }
        return ['ok' => true, 'consignment_id' => '', 'tracking_code' => self::clean_code($this->tracking)];
    }

    public static function clean_code(string $code): string {
        return bepari_clip(sanitize_text_field($code), 64);
    }

    /** The shop's tracking address, kept with its {code} mark; '' when it is no web address. */
    public static function clean_url(string $url): string {
        $url = trim($url);
        if ($url !== '' && !preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
            $url = 'https://' . $url;
        }
        if (!preg_match('~^https?://[^\s/]+\.~i', $url)) {
            return '';
        }
        // esc_url_raw() drops curly brackets.
        return str_replace('bpr-code-mark', '{code}', esc_url_raw(str_replace('{code}', 'bpr-code-mark', $url)));
    }

    /** Where the buyer follows the parcel; without {code} the address is the courier's own search page. */
    public static function track_link(string $code): string {
        $url = (string) (Options::settings()['couriers'][self::ID]['track_url'] ?? '');
        return str_replace('{code}', rawurlencode($code), $url);
    }
}
