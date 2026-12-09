<?php
/**
 * Before taking real orders: what is still set for testing, or missing.
 *
 * @package Bepari
 */

namespace Bepari\Admin;

use Bepari\Options;
use Bepari\Pages\PostType;

final class GoLive {
    /**
     * Each check: id, its state (ok, warn, fail), where to fix it (a screen of the
     * admin app), and the facts the message shows. Fails stop real orders or
     * payments; warnings cost sales or tracking.
     *
     * @return array{ready:bool, sandbox:bool, checks:list<array{id:string,state:string,fix:string,facts:array<string,mixed>}>, cron:array<string,mixed>, balance:array<string,mixed>, failures:int}
     */
    public static function report(): array {
        $settings = Options::settings();
        $secrets = Options::secrets();
        $has = static fn (string $key): bool => trim((string) ($secrets[$key] ?? '')) !== '';
        $checks = [];
        $add = static function (string $id, string $state, string $fix, array $facts = []) use (&$checks): void {
            $checks[] = ['id' => $id, 'state' => $state, 'fix' => $fix, 'facts' => $facts];
        };

        // Test servers for SSLCommerz, bKash, Pathao and RedX.
        $add('sandbox', !empty($settings['sandbox']) ? 'fail' : 'ok', 'payments');

        // Payments and buyers' data need HTTPS.
        $add('https', str_starts_with((string) home_url('/'), 'https://') ? 'ok' : 'fail', 'wp:options-general.php');

        // Order times, delivery dates and reports follow the site's time zone.
        $zone = wp_timezone_string();
        $add('timezone', in_array($zone, ['Asia/Dhaka', '+06:00'], true) ? 'ok' : 'warn', 'wp:options-general.php', ['zone' => $zone]);

        // Landing pages live at /offer/...; plain links break them and the REST routes.
        $add('permalinks', (string) get_option('permalink_structure') !== '' ? 'ok' : 'fail', 'wp:options-permalink.php');

        // Error messages printed on the page would show to buyers.
        $add('debug_display', defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY) ? 'warn' : 'ok', '');

        $name = trim((string) ($settings['store_name'] ?? '')) ?: trim((string) get_bloginfo('name'));
        $add('store_name', $name !== '' ? 'ok' : 'warn', 'settings');

        // Payments: each one that is on must be able to take money.
        $gateways = (array) ($settings['gateways'] ?? []);
        $on = array_keys(array_filter($gateways, static fn ($g) => !empty($g['enabled'])));
        $add('payments_on', $on !== [] ? 'ok' : 'fail', 'payments', ['count' => count($on)]);
        foreach (['manual_bkash' => 'bkash', 'manual_nagad' => 'nagad'] as $key => $label) {
            if (empty($gateways[$key]['enabled'])) {
                continue;
            }
            $number = (string) ($gateways[$key]['number'] ?? '');
            $add('wallet_number_' . $label, preg_match('/^01\d{9}$/', $number) ? 'ok' : 'fail', 'payments');
            if (!empty($gateways[$key]['auto_verify'])) {
                $keys = $label === 'bkash'
                    ? ['bkash_app_key', 'bkash_app_secret', 'bkash_username', 'bkash_password']
                    : ['nagad_merchant_id', 'nagad_verify_url'];
                $add('wallet_api_' . $label, count(array_filter($keys, $has)) === count($keys) ? 'ok' : 'fail', 'payments');
            }
        }
        if (!empty($gateways['sslcommerz']['enabled'])) {
            $add('sslcommerz', $has('sslcommerz_store_id') && $has('sslcommerz_store_passwd') ? 'ok' : 'fail', 'payments');
        }

        // SMS: off is allowed, but buyers then hear nothing about their order.
        $sms = (array) ($settings['sms'] ?? []);
        if (!empty($sms['enabled'])) {
            $add('sms_key', $has('sms_api_key') ? 'ok' : 'fail', 'settings/sms');
        } else {
            $add('sms_off', 'warn', 'settings/sms');
        }

        $balance = \Bepari\Notify\SmsBalance::status();
        if (in_array($balance['state'], ['ok', 'low', 'empty'], true)) {
            $add('sms_balance', ['ok' => 'ok', 'low' => 'warn', 'empty' => 'fail'][$balance['state']], 'log', ['balance' => (int) floor((float) $balance['balance'])]);
        }

        // Couriers: each one that is on needs its login, and status updates need the webhook secret.
        $couriers = (array) ($settings['couriers'] ?? []);
        $courier_keys = [
            'steadfast' => ['steadfast_api_key', 'steadfast_secret_key'],
            'pathao' => ['pathao_client_id', 'pathao_client_secret', 'pathao_username', 'pathao_password'],
            'redx' => ['redx_api_key'],
        ];
        $any_courier = false;
        foreach ($courier_keys as $courier => $keys) {
            if (empty($couriers[$courier]['enabled'])) {
                continue;
            }
            $any_courier = true;
            $ready = count(array_filter($keys, $has)) === count($keys);
            if ($courier !== 'steadfast' && trim((string) ($couriers[$courier]['store_id'] ?? '')) === '') {
                $ready = false;
            }
            $add('courier_' . $courier, $ready ? 'ok' : 'fail', 'payments');
        }
        if ($any_courier) {
            $add('courier_webhook', $has('courier_webhook_secret') ? 'ok' : 'warn', 'payments');
        }

        // Ads: a test event code sends every purchase as a test; later counting needs the server token.
        $pixels = (array) ($settings['pixels'] ?? []);
        $any_pixel = trim((string) ($pixels['meta'] ?? '')) !== '' || trim((string) ($pixels['tiktok'] ?? '')) !== '' || trim((string) ($pixels['ga4'] ?? '')) !== '';
        $add('pixels', $any_pixel ? 'ok' : 'warn', 'settings/tracking');
        if (trim((string) ($pixels['meta_test'] ?? '')) !== '') {
            $add('meta_test', 'fail', 'settings/tracking');
        }
        if (($pixels['purchase_when'] ?? 'order') !== 'order' && (trim((string) ($pixels['meta'] ?? '')) === '' || !$has('meta_capi_token'))) {
            $add('purchase_later', 'fail', 'settings/tracking');
        }

        // Reminder SMS, review SMS and wallet checks need WordPress's tasks to run on time.
        $cron = \Bepari\Support\CronWatch::status();
        if ($cron['jobs'] !== []) {
            $add('cron', $cron['state'] === 'late' ? 'warn' : 'ok', '', ['minutes' => $cron['worst']]);
        }

        // A page to sell from.
        $published = (int) (wp_count_posts(PostType::TYPE)->publish ?? 0);
        $add('pages', $published > 0 ? 'ok' : 'fail', 'pages', ['count' => $published]);

        $states = array_column($checks, 'state');
        // The ones to act on first.
        usort($checks, static fn ($a, $b) => array_search($a['state'], ['fail', 'warn', 'ok'], true) <=> array_search($b['state'], ['fail', 'warn', 'ok'], true));
        return [
            'ready' => !in_array('fail', $states, true),
            'sandbox' => !empty($settings['sandbox']),
            'checks' => $checks,
            'cron' => $cron,
            'balance' => $balance,
            'failures' => \Bepari\Support\Failures::recent(),
        ];
    }
}
