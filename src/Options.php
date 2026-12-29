<?php
/**
 * Plugin settings and secrets.
 *
 * Secrets are stored in a separate option with autoload disabled.
 *
 * @package Bepari
 */

namespace Bepari;

use Bepari\Analytics\PixelInput;

final class Options {
    public const SETTINGS = 'bepari_settings';
    public const SECRETS = 'bepari_secrets';

    public static function default_settings(): array {
        return [
            'region' => 'bd',
            // A Bangla site starts with a Bangla admin.
            'default_language' => str_starts_with((string) get_locale(), 'bn') ? 'bn' : 'en',
            'store_name' => '',
            'sandbox' => true,
            // Landing pages load only Bepari's files (faster on slow phones).
            'lean_pages' => true,
            'fraud_history' => true,
            // Days to keep page-view records and unfinished orders (0 = for ever).
            'cleanup' => ['events_days' => 180, 'leads_days' => 180],
            // Deleting the plugin removes orders, pages and settings only when this is on.
            'remove_data' => false,
            'pixels' => [
                'meta' => '',
                'ga4' => '',
                'tiktok' => '',
                'meta_test' => '',
                // When a sale counts for the ads: order, confirmed or delivered.
                'purchase_when' => 'order',
            ],
            'gateways' => [
                'cod' => ['enabled' => true],
                'manual_bkash' => [
                    'enabled' => true,
                    'number' => '',
                    'instructions' => '',
                    'auto_verify' => false,
                ],
                'manual_nagad' => [
                    'enabled' => true,
                    'number' => '',
                    'instructions' => '',
                    'auto_verify' => false,
                ],
                'sslcommerz' => ['enabled' => false],
            ],
            'sms' => [
                'enabled' => false,
                'sender' => 'Bepari',
                'otp_mode' => 'risk',
                'otp_ttl' => 300,
                // The "order placed" SMS carries a link to confirm or cancel the order.
                'confirm_link' => false,
                'events' => [
                    'placed' => ['enabled' => true, 'en' => '', 'bn' => ''],
                    'confirmed' => ['enabled' => true, 'en' => '', 'bn' => ''],
                    'shipped' => ['enabled' => true, 'en' => '', 'bn' => ''],
                    'delivered' => ['enabled' => true, 'en' => '', 'bn' => ''],
                    'cancelled' => ['enabled' => false, 'en' => '', 'bn' => ''],
                    'abandoned' => ['enabled' => false, 'en' => '', 'bn' => ''],
                    'review' => ['enabled' => false, 'en' => '', 'bn' => ''],
                ],
                // Hours after delivery before asking for a review.
                'review_delay' => 24,
                // Minutes after a visitor left before the reminder SMS.
                'reminder_delay' => 60,
                // Warn when the money left at the SMS provider (taka) falls below this.
                'low_balance' => 100,
            ],
            'woocommerce' => [
                // Send WooCommerce's own emails for orders placed on a landing page.
                'emails' => true,
            ],
            'couriers' => [
                'steadfast' => ['enabled' => false],
                'pathao' => ['enabled' => false, 'store_id' => ''],
                'redx' => ['enabled' => false, 'store_id' => ''],
                // The shop's own courier, booked by hand.
                'custom' => ['enabled' => false, 'name' => '', 'track_url' => ''],
            ],
        ];
    }

    public static function default_secrets(): array {
        return [
            'sslcommerz_store_id' => '',
            'sslcommerz_store_passwd' => '',
            'meta_capi_token' => '',
            'sms_api_key' => '',
            'steadfast_api_key' => '',
            'steadfast_secret_key' => '',
            'pathao_client_id' => '',
            'pathao_client_secret' => '',
            'pathao_username' => '',
            'pathao_password' => '',
            'redx_api_key' => '',
            'courier_webhook_secret' => '',
            'bkash_app_key' => '',
            'bkash_app_secret' => '',
            'bkash_username' => '',
            'bkash_password' => '',
            'nagad_merchant_id' => '',
            'nagad_merchant_private_key' => '',
            'nagad_pg_public_key' => '',
            'nagad_verify_url' => '',
        ];
    }

    public static function onboarding(): array {
        $stored = get_option('bepari_onboarding', []);
        if (!is_array($stored)) {
            $stored = [];
        }
        $board = array_merge([
            'dismissed' => false,
            'payments' => false,
            'test_order' => false,
            'pixels' => false,
            'shared' => false,
        ], $stored);
        // Read from the pages themselves: is one live?
        $board['page'] = get_posts([
            'post_type' => \Bepari\Pages\PostType::TYPE,
            'post_status' => 'publish',
            'numberposts' => 1,
            'fields' => 'ids',
        ]) !== [];
        if (!$board['payments']) {
            $board['payments'] = (new \Bepari\Payments\Manager())->available(\Bepari\Payments\Manager::METHODS) !== [];
        }
        if (!$board['pixels']) {
            $pixels = self::settings()['pixels'];
            if (($pixels['meta'] ?? '') !== '' || ($pixels['ga4'] ?? '') !== '' || ($pixels['tiktok'] ?? '') !== '') {
                $board['pixels'] = true;
            }
        }
        if (!$board['test_order']) {
            global $wpdb;
            $table = $wpdb->prefix . 'bepari_orders';
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found === $table) {
                $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
                if ($count > 0) {
                    $board['test_order'] = true;
                }
            }
        }
        return $board;
    }

    public static function update_onboarding(array $input): array {
        $current = self::onboarding();
        $next = [
            'dismissed' => array_key_exists('dismissed', $input) ? !empty($input['dismissed']) : !empty($current['dismissed']),
            'payments' => array_key_exists('payments', $input) ? !empty($input['payments']) : !empty($current['payments']),
            'test_order' => array_key_exists('test_order', $input) ? !empty($input['test_order']) : !empty($current['test_order']),
            'pixels' => array_key_exists('pixels', $input) ? !empty($input['pixels']) : !empty($current['pixels']),
            'shared' => array_key_exists('shared', $input) ? !empty($input['shared']) : !empty($current['shared']),
        ];
        update_option('bepari_onboarding', $next, false);
        return $next + ['page' => $current['page']];
    }

    public static function settings(): array {
        $stored = get_option(self::SETTINGS, []);
        if (!is_array($stored)) {
            $stored = [];
        }
        return self::merge_settings(self::default_settings(), $stored);
    }

    public static function secrets(): array {
        $stored = get_option(self::SECRETS, []);
        if (!is_array($stored)) {
            $stored = [];
        }
        $secrets = array_merge(self::default_secrets(), $stored);
        foreach (self::secret_constants() as $key => $constant) {
            if (defined($constant)) {
                $secrets[$key] = (string) constant($constant);
            }
        }
        return $secrets;
    }

    /**
     * @return array<string, string>
     */
    public static function secret_constants(): array {
        return [
            'sslcommerz_store_id' => 'BEPARI_SSLCOMMERZ_STORE_ID',
            'sslcommerz_store_passwd' => 'BEPARI_SSLCOMMERZ_PASS',
            'meta_capi_token' => 'BEPARI_META_CAPI_TOKEN',
            'sms_api_key' => 'BEPARI_SMS_API_KEY',
            'steadfast_api_key' => 'BEPARI_STEADFAST_API_KEY',
            'steadfast_secret_key' => 'BEPARI_STEADFAST_SECRET_KEY',
            'pathao_client_id' => 'BEPARI_PATHAO_CLIENT_ID',
            'pathao_client_secret' => 'BEPARI_PATHAO_CLIENT_SECRET',
            'pathao_username' => 'BEPARI_PATHAO_USERNAME',
            'pathao_password' => 'BEPARI_PATHAO_PASSWORD',
            'redx_api_key' => 'BEPARI_REDX_API_KEY',
            'courier_webhook_secret' => 'BEPARI_COURIER_WEBHOOK_SECRET',
            'bkash_app_key' => 'BEPARI_BKASH_APP_KEY',
            'bkash_app_secret' => 'BEPARI_BKASH_APP_SECRET',
            'bkash_username' => 'BEPARI_BKASH_USERNAME',
            'bkash_password' => 'BEPARI_BKASH_PASSWORD',
            'nagad_merchant_id' => 'BEPARI_NAGAD_MERCHANT_ID',
            'nagad_merchant_private_key' => 'BEPARI_NAGAD_MERCHANT_PRIVATE_KEY',
            'nagad_pg_public_key' => 'BEPARI_NAGAD_PG_PUBLIC_KEY',
            'nagad_verify_url' => 'BEPARI_NAGAD_VERIFY_URL',
        ];
    }

    public static function locked_secrets(): array {
        $locked = [];
        foreach (self::secret_constants() as $key => $constant) {
            if (defined($constant)) {
                $locked[$key] = true;
            }
        }
        return $locked;
    }

    public static function update_settings(array $input): array {
        $current = self::settings();
        $language = array_key_exists('default_language', $input)
            ? (($input['default_language'] ?? '') === 'bn' ? 'bn' : 'en')
            : (($current['default_language'] ?? 'en') === 'bn' ? 'bn' : 'en');
        $pixels = is_array($input['pixels'] ?? null) ? $input['pixels'] : $current['pixels'];
        $gateways = is_array($input['gateways'] ?? null) ? $input['gateways'] : $current['gateways'];
        $sms = is_array($input['sms'] ?? null) ? $input['sms'] : $current['sms'];
        $couriers = is_array($input['couriers'] ?? null) ? $input['couriers'] : $current['couriers'];
        $woocommerce = is_array($input['woocommerce'] ?? null) ? $input['woocommerce'] : [];

        $store_name = array_key_exists('store_name', $input)
            ? sanitize_text_field((string) $input['store_name'])
            : sanitize_text_field((string) ($current['store_name'] ?? ''));

        $next = [
            'region' => 'bd',
            'default_language' => $language,
            'store_name' => $store_name,
            'sandbox' => array_key_exists('sandbox', $input) ? !empty($input['sandbox']) : !empty($current['sandbox']),
            'lean_pages' => array_key_exists('lean_pages', $input) ? !empty($input['lean_pages']) : ($current['lean_pages'] ?? true) !== false,
            'cleanup' => self::cleanup($input['cleanup'] ?? null, $current['cleanup'] ?? []),
            'fraud_history' => array_key_exists('fraud_history', $input) ? !empty($input['fraud_history']) : ($current['fraud_history'] ?? true) !== false,
            'remove_data' => array_key_exists('remove_data', $input) ? !empty($input['remove_data']) : !empty($current['remove_data']),
            'pixels' => [
                'meta' => PixelInput::meta((string) ($pixels['meta'] ?? '')),
                'ga4' => PixelInput::ga4((string) ($pixels['ga4'] ?? '')),
                'tiktok' => PixelInput::tiktok((string) ($pixels['tiktok'] ?? '')),
                'meta_test' => PixelInput::test_code((string) ($pixels['meta_test'] ?? '')),
                'purchase_when' => in_array((string) ($pixels['purchase_when'] ?? $current['pixels']['purchase_when'] ?? 'order'), \Bepari\Analytics\Capi::MOMENTS, true)
                    ? (string) ($pixels['purchase_when'] ?? $current['pixels']['purchase_when'] ?? 'order')
                    : 'order',
            ],
            'gateways' => [
                'cod' => [
                    'enabled' => !empty($gateways['cod']['enabled']),
                ],
                'manual_bkash' => self::wallet($gateways['manual_bkash'] ?? [], $current['gateways']['manual_bkash']),
                'manual_nagad' => self::wallet($gateways['manual_nagad'] ?? [], $current['gateways']['manual_nagad']),
                'sslcommerz' => [
                    'enabled' => !empty($gateways['sslcommerz']['enabled']),
                ],
            ],
            'sms' => [
                'enabled' => array_key_exists('enabled', $sms) ? !empty($sms['enabled']) : !empty($current['sms']['enabled']),
                'sender' => sanitize_text_field((string) ($sms['sender'] ?? $current['sms']['sender'] ?? 'Bepari')),
                'otp_mode' => in_array(($sms['otp_mode'] ?? $current['sms']['otp_mode'] ?? 'risk'), ['off', 'risk', 'always'], true)
                    ? (string) ($sms['otp_mode'] ?? $current['sms']['otp_mode'] ?? 'risk')
                    : 'risk',
                'otp_ttl' => max(120, min(900, (int) ($sms['otp_ttl'] ?? $current['sms']['otp_ttl'] ?? 300))),
                'confirm_link' => array_key_exists('confirm_link', $sms) ? !empty($sms['confirm_link']) : !empty($current['sms']['confirm_link']),
                'review_delay' => in_array((int) ($sms['review_delay'] ?? $current['sms']['review_delay'] ?? 24), \Bepari\Reviews\Reviews::DELAYS, true)
                    ? (int) ($sms['review_delay'] ?? $current['sms']['review_delay'] ?? 24)
                    : 24,
                'reminder_delay' => in_array((int) ($sms['reminder_delay'] ?? $current['sms']['reminder_delay'] ?? 60), \Bepari\Leads\Reminders::DELAYS, true)
                    ? (int) ($sms['reminder_delay'] ?? $current['sms']['reminder_delay'] ?? 60)
                    : 60,
                'low_balance' => max(0, min(100000, (int) ($sms['low_balance'] ?? $current['sms']['low_balance'] ?? 100))),
                'events' => self::sms_events($sms['events'] ?? null, $current['sms']['events'] ?? []),
            ],
            'woocommerce' => [
                'emails' => array_key_exists('emails', $woocommerce)
                    ? !empty($woocommerce['emails'])
                    : !empty($current['woocommerce']['emails']),
            ],
            'couriers' => [
                'steadfast' => [
                    'enabled' => !empty($couriers['steadfast']['enabled']),
                ],
                'pathao' => [
                    'enabled' => !empty($couriers['pathao']['enabled']),
                    'store_id' => preg_replace('/\D+/', '', (string) ($couriers['pathao']['store_id'] ?? '')) ?? '',
                ],
                'redx' => [
                    'enabled' => !empty($couriers['redx']['enabled']),
                    'store_id' => preg_replace('/\D+/', '', (string) ($couriers['redx']['store_id'] ?? '')) ?? '',
                ],
                'custom' => self::custom_courier($couriers['custom'] ?? null, $current['couriers']['custom'] ?? []),
            ],
        ];

        update_option(self::SETTINGS, $next, false);

        $secrets = get_option(self::SECRETS, []);
        if (!is_array($secrets)) {
            $secrets = [];
        }
        $secrets = array_merge(self::default_secrets(), $secrets);
        $old_sms_key = (string) ($secrets['sms_api_key'] ?? '');
        $locked = self::locked_secrets();
        $clear = [];
        if (isset($input['clear_secrets']) && is_array($input['clear_secrets'])) {
            foreach ($input['clear_secrets'] as $key) {
                $clear[(string) $key] = true;
            }
        }
        $secret_keys = array_keys(self::default_secrets());
        foreach ($secret_keys as $secret_key) {
            if (!empty($locked[$secret_key])) {
                continue;
            }
            if (!empty($clear[$secret_key]) || (array_key_exists($secret_key, $input) && $input[$secret_key] === null)) {
                $secrets[$secret_key] = '';
                continue;
            }
            if (!array_key_exists($secret_key, $input)) {
                continue;
            }
            $value = trim((string) $input[$secret_key]);
            if ($value === '') {
                continue;
            }
            $secrets[$secret_key] = $secret_key === 'nagad_verify_url'
                ? esc_url_raw($value)
                : sanitize_text_field($value);
        }
        update_option(self::SECRETS, $secrets, false);
        if ((string) ($secrets['sms_api_key'] ?? '') !== $old_sms_key) {
            \Bepari\Notify\SmsBalance::forget();
        }

        $onboarding = self::onboarding();
        if ((new \Bepari\Payments\Manager())->available(\Bepari\Payments\Manager::METHODS) !== []) {
            $onboarding['payments'] = true;
        }
        if (($next['pixels']['meta'] ?? '') !== '' || ($next['pixels']['ga4'] ?? '') !== '' || ($next['pixels']['tiktok'] ?? '') !== '') {
            $onboarding['pixels'] = true;
        }
        update_option('bepari_onboarding', $onboarding, false);

        return self::public_settings();
    }

    /** @param mixed $input @param mixed $current */
    private static function custom_courier($input, $current): array {
        $row = (is_array($input) ? $input : []) + (is_array($current) ? $current : []);
        return [
            'enabled' => !empty($row['enabled']),
            'name' => bepari_clip(sanitize_text_field((string) ($row['name'] ?? '')), 40),
            'track_url' => \Bepari\Shipping\CustomCourier::clean_url((string) ($row['track_url'] ?? '')),
        ];
    }

    /** @param mixed $input @param mixed $current */
    private static function cleanup($input, $current): array {
        $input = is_array($input) ? $input : [];
        $current = is_array($current) ? $current : [];
        $pick = static function (string $key) use ($input, $current): int {
            $value = (int) ($input[$key] ?? $current[$key] ?? \Bepari\Support\Cleanup::DEFAULT_DAYS);
            return in_array($value, \Bepari\Support\Cleanup::CHOICES, true) ? $value : \Bepari\Support\Cleanup::DEFAULT_DAYS;
        };
        return ['events_days' => $pick('events_days'), 'leads_days' => $pick('leads_days')];
    }

    /** @param mixed $input @param mixed $current */
    private static function sms_events($input, $current): array {
        $out = [];
        foreach (\Bepari\Notify\Sms::EVENTS as $event) {
            $row = is_array($input) && is_array($input[$event] ?? null)
                ? $input[$event]
                : (is_array($current) && is_array($current[$event] ?? null) ? $current[$event] : []);
            $out[$event] = [
                'enabled' => array_key_exists('enabled', $row) ? !empty($row['enabled']) : !in_array($event, \Bepari\Notify\Sms::OFF_BY_DEFAULT, true),
                'en' => bepari_clip(sanitize_textarea_field((string) ($row['en'] ?? '')), 320),
                'bn' => bepari_clip(sanitize_textarea_field((string) ($row['bn'] ?? '')), 320),
            ];
        }
        return $out;
    }

    public static function public_settings(): array {
        $settings = self::settings();
        $secrets = self::secrets();
        $settings['sslcommerz_store_id'] = $secrets['sslcommerz_store_id'];
        $settings['has_ssl_password'] = $secrets['sslcommerz_store_passwd'] !== '';
        $settings['ssl_ready'] = $settings['has_ssl_password'] && $settings['sslcommerz_store_id'] !== '';
        $settings['has_meta_capi_token'] = ($secrets['meta_capi_token'] ?? '') !== '';
        $settings['meta_check'] = \Bepari\Analytics\MetaCheck::last();
        $settings['has_sms_key'] = ($secrets['sms_api_key'] ?? '') !== '';
        $settings['sms_defaults'] = \Bepari\Notify\Sms::defaults();
        $settings['has_bkash_api'] = ($secrets['bkash_app_key'] ?? '') !== '' && ($secrets['bkash_app_secret'] ?? '') !== '';
        $settings['has_nagad_api'] = ($secrets['nagad_merchant_id'] ?? '') !== '';
        $settings['has_courier_webhook_secret'] = ($secrets['courier_webhook_secret'] ?? '') !== '';
        $settings['walletVerify'] = [
            'bkash' => \Bepari\Payments\WalletVerifier::ready('manual_bkash'),
            'nagad' => \Bepari\Payments\WalletVerifier::ready('manual_nagad'),
        ];
        $settings['webhookUrls'] = [
            'steadfast' => rest_url('bepari/v1/webhooks/steadfast'),
            'pathao' => rest_url('bepari/v1/webhooks/pathao'),
            'redx' => rest_url('bepari/v1/webhooks/redx'),
        ];
        $settings['shipping'] = \Bepari\Shipping\Manager::public_status();
        $settings['onboarding'] = self::onboarding();
        // Where buyers follow their orders.
        $settings['trackUrl'] = \Bepari\Front\TrackOrder::url();
        $settings['can_settings'] = Caps::can_settings();
        $settings['locked_by_constant'] = self::locked_secrets();
        $settings['has_secrets'] = [];
        foreach (array_keys(self::default_secrets()) as $key) {
            if (str_contains($key, 'passwd') || str_contains($key, 'password') || str_contains($key, 'secret') || str_contains($key, 'token') || str_contains($key, 'private') || str_contains($key, 'key')) {
                $settings['has_secrets'][$key] = (self::secrets()[$key] ?? '') !== '';
            }
        }
        return $settings;
    }

    private static function wallet(array $input, array $current): array {
        $number = preg_replace('/\D+/', '', (string) ($input['number'] ?? $current['number'] ?? '')) ?? '';
        if (str_starts_with($number, '880') && strlen($number) === 13) {
            $number = '0' . substr($number, 3);
        }
        return [
            'enabled' => array_key_exists('enabled', $input)
                ? !empty($input['enabled'])
                : !empty($current['enabled']),
            'number' => $number,
            'instructions' => sanitize_textarea_field((string) ($input['instructions'] ?? ($current['instructions'] ?? ''))),
            'auto_verify' => array_key_exists('auto_verify', $input)
                ? !empty($input['auto_verify'])
                : !empty($current['auto_verify']),
        ];
    }

    private static function merge_settings(array $defaults, array $stored): array {
        foreach ($defaults as $key => $value) {
            if (!array_key_exists($key, $stored)) {
                continue;
            }
            if (is_array($value) && is_array($stored[$key])) {
                $defaults[$key] = self::merge_settings($value, $stored[$key]);
            } else {
                $defaults[$key] = $stored[$key];
            }
        }
        return $defaults;
    }
}
