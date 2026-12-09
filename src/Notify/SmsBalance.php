<?php
/**
 * The money left at the SMS provider. When it runs out, every SMS stops without a word.
 *
 * @package Bepari
 */

namespace Bepari\Notify;

use Bepari\Options;

final class SmsBalance {
    public const OPTION = 'bepari_sms_balance';
    private const EVERY = 6 * HOUR_IN_SECONDS;

    public static function register(): void {
        add_action(\Bepari\Support\CronWatch::HOOK, [self::class, 'refresh_if_due']);
    }

    public static function refresh_if_due(): void {
        if (self::wanted() && time() - self::stored()['time'] >= self::EVERY) {
            self::refresh();
        }
    }

    /** Ask the provider now. */
    public static function refresh(): array {
        if (!self::wanted()) {
            return self::status();
        }
        // The key goes in the body, so it stays out of server logs.
        $response = wp_remote_post('https://bulksmsbd.net/api/getBalanceApi', [
            'timeout' => 10,
            'body' => ['api_key' => (string) Options::secrets()['sms_api_key']],
        ]);
        $balance = null;
        $error = '';
        if (is_wp_error($response)) {
            $error = 'request_failed';
        } else {
            $body = trim((string) wp_remote_retrieve_body($response));
            $data = json_decode($body, true);
            if (is_array($data) && isset($data['balance']) && is_numeric($data['balance'])) {
                $balance = (float) $data['balance'];
            } elseif (is_numeric($data) && !in_array(Sms::provider_code($body), Sms::CODES, true)) {
                $balance = (float) $data;
            } else {
                $code = Sms::provider_code($body);
                $error = $code > 0 && $code !== 202 ? (string) $code : 'unreadable';
            }
        }
        self::store($balance, $error);
        return self::status();
    }

    /** A send was refused for lack of money. */
    public static function empty_now(): void {
        self::store(0.0, '');
    }

    /**
     * state: off (no SMS or no key), unknown, ok, low or empty.
     *
     * @return array{state:string,balance:?float,low:int,checked:int,error:string}
     */
    public static function status(): array {
        $seen = self::stored();
        $low = (int) (Options::settings()['sms']['low_balance'] ?? 100);
        if (!self::wanted()) {
            $state = 'off';
        } elseif ($seen['balance'] === null) {
            $state = 'unknown';
        } elseif ($seen['balance'] < 1) {
            $state = 'empty';
        } else {
            $state = $seen['balance'] < $low ? 'low' : 'ok';
        }
        return ['state' => $state, 'balance' => $seen['balance'], 'low' => $low, 'checked' => $seen['time'], 'error' => $seen['error']];
    }

    /** A new key or provider account makes the old figure meaningless. */
    public static function forget(): void {
        delete_option(self::OPTION);
    }

    private static function wanted(): bool {
        return !empty(Options::settings()['sms']['enabled']) && (string) (Options::secrets()['sms_api_key'] ?? '') !== '';
    }

    private static function store(?float $balance, string $error): void {
        update_option(self::OPTION, ['time' => time(), 'balance' => $balance, 'error' => $error], false);
    }

    /** @return array{time:int,balance:?float,error:string} */
    private static function stored(): array {
        $value = get_option(self::OPTION, []);
        $value = is_array($value) ? $value : [];
        return [
            'time' => (int) ($value['time'] ?? 0),
            'balance' => isset($value['balance']) ? (float) $value['balance'] : null,
            'error' => (string) ($value['error'] ?? ''),
        ];
    }
}
