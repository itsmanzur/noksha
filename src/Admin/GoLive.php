<?php
/**
 * Before taking real orders: what is still set for testing, or missing.
 *
 * @package Bepari
 */

namespace Bepari\Admin;

use Bepari\Options;
use Bepari\Pages\PostType;
use Bepari\Payments\Manager;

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

        // Payments: one that works is enough. A method that is on but was never set up
        // is not offered to buyers, so it is no fault; one filled in wrongly is.
        $gateways = (array) ($settings['gateways'] ?? []);
        $usable = (new Manager())->available(Manager::METHODS);
        $add('payments_on', $usable !== [] ? 'ok' : 'fail', 'payments', ['count' => count($usable)]);
        foreach (['manual_bkash' => 'bkash', 'manual_nagad' => 'nagad'] as $key => $label) {
            $state = Manager::state($key);
            if (!in_array($state, ['ready', 'wrong'], true)) {
                continue;
            }
            $add('wallet_number_' . $label, $state === 'ready' ? 'ok' : 'fail', 'payments');
            if ($state === 'ready' && !empty($gateways[$key]['auto_verify'])) {
                $keys = $label === 'bkash'
                    ? ['bkash_app_key', 'bkash_app_secret', 'bkash_username', 'bkash_password']
                    : ['nagad_merchant_id', 'nagad_verify_url'];
                $add('wallet_api_' . $label, count(array_filter($keys, $has)) === count($keys) ? 'ok' : 'fail', 'payments');
            }
        }
        $ssl = Manager::state('sslcommerz');
        if (in_array($ssl, ['ready', 'wrong'], true)) {
            $add('sslcommerz', $ssl === 'ready' ? 'ok' : 'fail', 'payments');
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

        // Couriers: one that works is enough, the shop's own included. The others that are
        // on without their keys are not offered for booking, so they are a fault only
        // while no courier works.
        $built_in = array_keys(\Bepari\Shipping\Manager::NAMES);
        $couriers_on = array_filter(
            [...$built_in, \Bepari\Shipping\CustomCourier::ID],
            static fn (string $id): bool => !empty($settings['couriers'][$id]['enabled'])
        );
        $couriers_ready = (new \Bepari\Shipping\Manager())->available();
        $own_names = implode(', ', array_column(\Bepari\Shipping\CustomCourier::listed(), 'name'));
        foreach ($couriers_ready !== [] ? array_intersect($couriers_on, array_map(
            static fn (string $id): string => \Bepari\Shipping\CustomCourier::is_own($id) ? \Bepari\Shipping\CustomCourier::ID : $id,
            $couriers_ready
        )) : $couriers_on as $courier) {
            $add('courier_' . $courier, $couriers_ready !== [] ? 'ok' : 'fail', 'payments', ['name' => $own_names]);
        }
        // Delivered and returned come in by themselves only once the shop gave the courier its address.
        $silent = [];
        $connected = array_intersect($built_in, $couriers_ready);
        foreach ($connected as $courier) {
            if (\Bepari\Shipping\Webhooks::seen($courier)['ok'] === 0) {
                $silent[] = \Bepari\Shipping\Manager::label($courier);
            }
        }
        if ($connected !== []) {
            $add('courier_webhook', $silent === [] ? 'ok' : 'warn', 'payments', ['names' => implode(', ', $silent)]);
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
