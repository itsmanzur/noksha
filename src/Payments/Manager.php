<?php
/**
 * Which gateways a page may offer.
 *
 * @package Bepari
 */

namespace Bepari\Payments;

use Bepari\Options;

final class Manager {
    public const METHODS = ['cod', 'manual_bkash', 'manual_nagad', 'sslcommerz'];

    public function get(string $id): ?Gateway {
        return match ($id) {
            'cod' => new CodGateway(),
            'manual_bkash' => new ManualWalletGateway('manual_bkash'),
            'manual_nagad' => new ManualWalletGateway('manual_nagad'),
            'sslcommerz' => new SslCommerzGateway(),
            default => null,
        };
    }

    /**
     * How far a payment method is set up:
     * off, ready, missing (on, but nothing filled in yet) or wrong (on, and filled
     * in wrongly or only in part). Buyers are offered the ready ones only.
     */
    public static function state(string $method): string {
        $gateway = Options::settings()['gateways'][$method] ?? null;
        if (!is_array($gateway) || empty($gateway['enabled'])) {
            return 'off';
        }
        if (in_array($method, ['manual_bkash', 'manual_nagad'], true)) {
            $number = trim((string) ($gateway['number'] ?? ''));
            if ($number === '') {
                return 'missing';
            }
            return preg_match('/^01\d{9}$/', $number) ? 'ready' : 'wrong';
        }
        if ($method === 'sslcommerz') {
            $secrets = Options::secrets();
            $filled = count(array_filter(
                ['sslcommerz_store_id', 'sslcommerz_store_passwd'],
                static fn (string $key): bool => trim((string) ($secrets[$key] ?? '')) !== ''
            ));
            return ['missing', 'wrong', 'ready'][$filled];
        }
        return 'ready';
    }

    public function available(array $page_methods): array {
        return array_values(array_filter(
            $page_methods,
            static fn ($method): bool => self::state((string) $method) === 'ready'
        ));
    }
}
