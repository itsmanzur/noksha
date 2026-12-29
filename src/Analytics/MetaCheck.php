<?php
/**
 * Asks Meta whether the Pixel ID and the Conversions API token work together.
 *
 * @package Bepari
 */

namespace Bepari\Analytics;

use Bepari\Options;

final class MetaCheck {
    public const OPTION = 'bepari_meta_check';
    /** A name of its own, so it never counts as a visit or a sale. */
    public const EVENT = 'BepariConnectionTest';

    /**
     * Sends one test event: Meta has no other call that every Conversions API token may make.
     *
     * @return array{ok:bool,code:string,detail:string,time:int}
     */
    public static function run(string $pixel, string $token, string $test_code = ''): array {
        if ($pixel === '' || $token === '') {
            return ['ok' => false, 'code' => 'not_configured', 'detail' => '', 'time' => time()];
        }
        $payload = [
            'data' => [[
                'event_name' => self::EVENT,
                'event_time' => time(),
                'event_id' => 'bpr_check_' . wp_generate_uuid4(),
                'event_source_url' => home_url('/'),
                'action_source' => 'website',
                'user_data' => [
                    'external_id' => [hash('sha256', 'bepari-connection-test')],
                    'client_user_agent' => 'Bepari/' . BEPARI_VERSION,
                ],
            ]],
        ];
        if ($test_code !== '') {
            $payload['test_event_code'] = $test_code;
        }
        $response = wp_remote_post(Capi::url($pixel, $token), [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($payload),
        ]);
        $code = '';
        $detail = '';
        if (is_wp_error($response)) {
            $code = 'request_failed';
            $detail = $response->get_error_message();
        } else {
            $status = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $body = is_array($body) ? $body : [];
            if ($status !== 200 || (int) ($body['events_received'] ?? 0) < 1) {
                $error = is_array($body['error'] ?? null) ? $body['error'] : [];
                $code = Capi::failure_code($status, $error);
                $detail = (string) ($error['error_user_msg'] ?? $error['message'] ?? '');
            }
        }
        // Meta repeats a malformed token in its message.
        $detail = str_replace([$token, rawurlencode($token)], '***', $detail);
        $result = [
            'ok' => $code === '',
            'code' => $code,
            'detail' => bepari_clip(trim(wp_strip_all_tags($detail)), 300),
            'time' => time(),
        ];
        update_option(self::OPTION, $result + ['pair' => self::pair($pixel, $token)], false);
        return $result;
    }

    /**
     * What is known about the saved pair: the last check, or a sale Meta refused since.
     *
     * @return array{ok:bool,code:string,detail:string,time:int}|null
     */
    public static function last(): ?array {
        $pixel = (string) (Options::settings()['pixels']['meta'] ?? '');
        $token = (string) (Options::secrets()['meta_capi_token'] ?? '');
        if ($pixel === '' || $token === '') {
            return null;
        }
        $stored = get_option(self::OPTION, []);
        $last = null;
        if (is_array($stored) && hash_equals(self::pair($pixel, $token), (string) ($stored['pair'] ?? ''))) {
            $last = [
                'ok' => !empty($stored['ok']),
                'code' => (string) ($stored['code'] ?? ''),
                'detail' => (string) ($stored['detail'] ?? ''),
                'time' => (int) ($stored['time'] ?? 0),
            ];
        }
        foreach (\Bepari\Support\Failures::all() as $row) {
            if ($row['type'] === 'meta' && in_array($row['code'], ['bad_token', 'bad_pixel'], true)) {
                if ((int) $row['time'] > ($last['time'] ?? 0)) {
                    $last = ['ok' => false, 'code' => (string) $row['code'], 'detail' => (string) ($row['detail'] ?? ''), 'time' => (int) $row['time']];
                }
                break;
            }
        }
        return $last;
    }

    private static function pair(string $pixel, string $token): string {
        return hash('sha256', $pixel . '|' . $token);
    }
}
