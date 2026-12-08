<?php
/**
 * Auto-verify bKash / Nagad TrxID via merchant payment search APIs.
 *
 * @package Noksha
 */

namespace Noksha\Payments;

use Noksha\Options;
use Noksha\Orders\Repository as Orders;

final class WalletVerifier {
    public static function ready(string $method): bool {
        $secrets = Options::secrets();
        $settings = Options::settings();
        if (empty($settings['gateways'][$method]['auto_verify'])) {
            return false;
        }
        if ($method === 'manual_bkash') {
            return ($secrets['bkash_app_key'] ?? '') !== ''
                && ($secrets['bkash_app_secret'] ?? '') !== ''
                && ($secrets['bkash_username'] ?? '') !== ''
                && ($secrets['bkash_password'] ?? '') !== '';
        }
        if ($method === 'manual_nagad') {
            return ($secrets['nagad_merchant_id'] ?? '') !== ''
                && ($secrets['nagad_merchant_private_key'] ?? '') !== ''
                && ($secrets['nagad_pg_public_key'] ?? '') !== '';
        }
        return false;
    }

    /**
     * @return array{ok:bool,verified?:bool,source?:string,message?:string,raw?:string}
     */
    public static function verify_order(int $order_id): array {
        $order = Orders::find($order_id);
        if (!$order) {
            return ['ok' => false, 'message' => 'Order not found.'];
        }
        $advance = (float) ($order['advance'] ?? 0);
        $method = self::method_of($order);
        if (!in_array($method, ['manual_bkash', 'manual_nagad'], true)) {
            return ['ok' => false, 'message' => 'Not a wallet order.'];
        }
        $trx = strtoupper((string) preg_replace('/\s+/', '', (string) ($order['trx_id'] ?? '')));
        if ($trx === '') {
            return ['ok' => false, 'message' => 'Missing TrxID.'];
        }
        if ((int) ($order['trx_verified'] ?? 0) === 1) {
            return ['ok' => true, 'verified' => true, 'source' => 'already'];
        }
        if (!self::ready($method)) {
            return ['ok' => false, 'message' => 'Wallet API is not configured.'];
        }

        $amount = $advance > 0 ? $advance : (float) ($order['total'] ?? 0);
        $result = $method === 'manual_bkash'
            ? self::bkash_search($trx, $amount)
            : self::nagad_search($trx, $amount);

        if (empty($result['verified'])) {
            Orders::update_payment($order_id, [
                'raw_response' => isset($result['raw']) ? noksha_clip((string) $result['raw'], 20000) : '',
                'status' => 'pending',
            ]);
            return [
                'ok' => true,
                'verified' => false,
                'terminal' => !empty($result['terminal']),
                'source' => 'api',
                'message' => $result['message'] ?? 'Transaction not confirmed yet.',
                'raw' => $result['raw'] ?? '',
            ];
        }

        \Noksha\Support\Failures::resolve('wallet', $order_id);
        // An advance confirms the order; the courier still collects the rest.
        Orders::update($order_id, $advance > 0
            ? ['status' => 'confirmed', 'trx_verified' => 1]
            : ['status' => 'paid', 'trx_verified' => 1, 'collect_amount' => 0], true, 'wallet');
        Orders::update_payment($order_id, [
            'status' => 'paid',
            'transaction_id' => $trx,
            'raw_response' => isset($result['raw']) ? noksha_clip((string) $result['raw'], 20000) : '',
        ], $advance > 0 ? $method : '');
        return ['ok' => true, 'verified' => true, 'source' => 'api', 'raw' => $result['raw'] ?? ''];
    }

    /** Delays (seconds) before attempt 1..4. */
    private const RETRY_DELAYS = [5, 120, 600, 1800];

    /**
     * Schedule async verify so checkout is not blocked by wallet APIs.
     * One event at a time — WordPress drops identical hook+args inside 10 minutes.
     */
    public static function maybe_auto_verify(int $order_id): void {
        $order = Orders::find($order_id);
        if (!$order) {
            return;
        }
        if (!self::ready(self::method_of($order))) {
            return;
        }
        self::schedule_attempt($order_id, 1);
    }

    /** The wallet the order's transaction id belongs to: the advance's, else the order's own. */
    public static function method_of(array $order): string {
        return (float) ($order['advance'] ?? 0) > 0
            ? (string) ($order['advance_method'] ?? '')
            : (string) ($order['payment_method'] ?? '');
    }

    public static function register_hooks(): void {
        add_action('noksha_verify_trx', [self::class, 'cron_verify'], 10, 2);
    }

    public static function cron_verify(int $order_id, int $attempt = 1): void {
        $attempt = max(1, $attempt);
        $order = Orders::find($order_id);
        if (!$order || (int) ($order['trx_verified'] ?? 0) === 1) {
            return;
        }
        $result = self::verify_order($order_id);
        if (!empty($result['verified'])) {
            return;
        }
        // Not configured / wrong order type / amount mismatch will not fix themselves — stop retrying.
        if (empty($result['ok']) || !empty($result['terminal'])) {
            if (!empty($result['terminal'])) {
                Orders::add_note($order_id, 'Wallet auto-verify stopped: ' . (string) ($result['message'] ?? 'mismatch'));
                self::log_failure($order, 'mismatch', $result);
            }
            return;
        }
        $next = $attempt + 1;
        if ($next > count(self::RETRY_DELAYS)) {
            self::log_failure($order, 'not_confirmed', $result);
            return;
        }
        self::schedule_attempt($order_id, $next);
    }

    /** Automatic checking gave up: someone has to look at this payment. */
    private static function log_failure(array $order, string $code, array $result): void {
        \Noksha\Support\Failures::add('wallet', $code, [
            'order_id' => (int) $order['id'],
            'order' => (string) ($order['order_number'] ?? ''),
            'context' => self::method_of($order),
            'detail' => (string) ($result['message'] ?? ''),
        ]);
    }

    private static function schedule_attempt(int $order_id, int $attempt): void {
        $attempt = max(1, min(count(self::RETRY_DELAYS), $attempt));
        $args = [$order_id, $attempt];
        if (wp_next_scheduled('noksha_verify_trx', $args)) {
            return;
        }
        $delay = self::RETRY_DELAYS[$attempt - 1];
        wp_schedule_single_event(time() + $delay, 'noksha_verify_trx', $args);
    }

    /**
     * @return array{verified:bool,message?:string,raw?:string}
     */
    private static function bkash_search(string $trx, float $amount): array {
        $token = self::bkash_token();
        if (is_wp_error($token)) {
            return ['verified' => false, 'message' => $token->get_error_message(), 'raw' => $token->get_error_message()];
        }
        $base = self::bkash_base();
        $secrets = Options::secrets();
        $response = wp_remote_post($base . '/tokenized/checkout/general/searchTransaction', [
            'timeout' => 20,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => $token,
                'X-APP-Key' => (string) $secrets['bkash_app_key'],
            ],
            'body' => wp_json_encode(['trxID' => $trx]),
        ]);
        if (is_wp_error($response)) {
            return ['verified' => false, 'message' => $response->get_error_message(), 'raw' => $response->get_error_message()];
        }
        $raw = (string) wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['verified' => false, 'message' => 'Invalid bKash response.', 'raw' => $raw];
        }
        $status = strtolower((string) ($data['transactionStatus'] ?? $data['statusCode'] ?? ''));
        $paid = (float) ($data['amount'] ?? $data['transactionAmount'] ?? 0);
        $ok_status = in_array($status, ['completed', 'success', '0000'], true)
            || str_contains($status, 'complete');
        if (!$ok_status) {
            return ['verified' => false, 'message' => 'bKash status: ' . ($data['transactionStatus'] ?? 'unknown'), 'raw' => $raw];
        }
        // No amount in the answer is not proof of payment: the order stays for a person to check.
        if ($paid <= 0) {
            return ['verified' => false, 'terminal' => true, 'message' => 'The wallet did not report an amount.', 'raw' => $raw];
        }
        if ($amount > 0 && abs($paid - $amount) > 1) {
            return ['verified' => false, 'terminal' => true, 'message' => 'Amount mismatch.', 'raw' => $raw];
        }
        return ['verified' => true, 'raw' => $raw];
    }

    private static function bkash_token(): string|\WP_Error {
        $cached = get_transient('noksha_bkash_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $secrets = Options::secrets();
        $base = self::bkash_base();
        $response = wp_remote_post($base . '/tokenized/checkout/token/grant', [
            'timeout' => 20,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'username' => (string) $secrets['bkash_username'],
                'password' => (string) $secrets['bkash_password'],
            ],
            'body' => wp_json_encode([
                'app_key' => (string) $secrets['bkash_app_key'],
                'app_secret' => (string) $secrets['bkash_app_secret'],
            ]),
        ]);
        if (is_wp_error($response)) {
            return $response;
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        $token = is_array($data) ? (string) ($data['id_token'] ?? '') : '';
        if ($token === '') {
            return new \WP_Error('noksha_bkash_token', 'Could not get bKash token.');
        }
        $expires = max(60, (int) ($data['expires_in'] ?? 3600) - 60);
        set_transient('noksha_bkash_token', $token, $expires);
        return $token;
    }

    private static function bkash_base(): string {
        $sandbox = !empty(Options::settings()['sandbox']);
        return $sandbox
            ? 'https://tokenized.sandbox.bka.sh/v1.2.0-beta'
            : 'https://tokenized.pay.bka.sh/v1.2.0-beta';
    }

    /**
     * Nagad merchant verify is often custom; we call a configurable verify URL if set,
     * otherwise treat missing endpoint as not verified.
     *
     * @return array{verified:bool,message?:string,raw?:string}
     */
    private static function nagad_search(string $trx, float $amount): array {
        $secrets = Options::secrets();
        $url = (string) ($secrets['nagad_verify_url'] ?? '');
        if ($url === '') {
            // Without a merchant verify endpoint we cannot auto-confirm personal Send Money TrxIDs.
            return ['verified' => false, 'message' => 'Nagad verify URL is not set.', 'raw' => ''];
        }
        $sandbox = !empty(Options::settings()['sandbox']);
        $response = wp_remote_post($url, [
            'timeout' => 20,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-KM-IP-V4' => isset($_SERVER['SERVER_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_ADDR'])) : '127.0.0.1',
                'X-KM-Merchant-Id' => (string) $secrets['nagad_merchant_id'],
                'X-Noksha-Sandbox' => $sandbox ? '1' : '0',
            ],
            'body' => wp_json_encode([
                'merchantId' => (string) $secrets['nagad_merchant_id'],
                'trxId' => $trx,
                'amount' => $amount,
            ]),
        ]);
        if (is_wp_error($response)) {
            return ['verified' => false, 'message' => $response->get_error_message(), 'raw' => $response->get_error_message()];
        }
        $raw = (string) wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['verified' => false, 'message' => 'Invalid Nagad response.', 'raw' => $raw];
        }
        $status = strtolower((string) ($data['status'] ?? $data['paymentStatus'] ?? ''));
        $verified = !empty($data['verified']) || in_array($status, ['success', 'paid', 'completed'], true);
        if (!$verified) {
            return ['verified' => false, 'message' => 'Nagad status: ' . ($status ?: 'unknown'), 'raw' => $raw];
        }
        $paid = (float) ($data['amount'] ?? 0);
        // No amount in the answer is not proof of payment: the order stays for a person to check.
        if ($paid <= 0) {
            return ['verified' => false, 'terminal' => true, 'message' => 'The wallet did not report an amount.', 'raw' => $raw];
        }
        if ($amount > 0 && abs($paid - $amount) > 1) {
            return ['verified' => false, 'terminal' => true, 'message' => 'Amount mismatch.', 'raw' => $raw];
        }
        return ['verified' => true, 'raw' => $raw];
    }
}
