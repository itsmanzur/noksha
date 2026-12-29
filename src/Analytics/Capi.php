<?php
/**
 * Meta Conversions API Purchase events.
 *
 * @package Bepari
 */

namespace Bepari\Analytics;

use Bepari\Options;

final class Capi {
    /** When a sale counts for the ads: at the order, once it is confirmed, or once it is delivered. */
    public const MOMENTS = ['order', 'confirmed', 'delivered'];

    /** Statuses that mean a real buyer, per moment. */
    private const REAL = [
        'confirmed' => ['confirmed', 'paid', 'shipped', 'delivered'],
        'delivered' => ['delivered'],
    ];

    /** @var list<array{0:string,1:array,2:array,3:bool}> Events to send once the visitor has the page. */
    private static array $waiting = [];

    /** Whether Meta answered the last request at all. */
    private static bool $answered = true;

    public static function moment(): string {
        $moment = (string) (Options::settings()['pixels']['purchase_when'] ?? 'order');
        return in_array($moment, self::MOMENTS, true) ? $moment : 'order';
    }

    /** True while the browser fires Purchase on the thank-you screen. */
    public static function browser_purchase(): bool {
        return self::moment() === 'order';
    }

    /**
     * The order was placed or paid, or its status changed: send Purchase if this
     * is the moment the store counts a sale, and it was not sent yet.
     */
    public static function maybe_purchase(array $order, array $offer = []): void {
        if (empty($order['id']) || !empty($order['purchase_sent_at'])) {
            return;
        }
        $status = (string) ($order['status'] ?? '');
        $moment = self::moment();
        if ($moment === 'order') {
            if (in_array($status, ['cancelled', 'fake'], true)) {
                return;
            }
        } elseif (!in_array($status, self::REAL[$moment], true)) {
            return;
        }
        if ($moment !== 'order' && !self::ready()) {
            // The browser sends nothing for these moments, so the sale would be lost without a word.
            \Bepari\Support\Failures::add('meta', 'not_configured', self::about($order));
            return;
        }
        // Marked first: one Purchase per order, whatever happens next.
        global $wpdb;
        $marked = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET purchase_sent_at = %s WHERE id = %d AND purchase_sent_at IS NULL',
            \Bepari\Orders\Repository::table(),
            current_time('mysql'),
            (int) $order['id']
        ));
        if (!$marked) {
            return;
        }
        if ($offer === []) {
            $offer = (array) (\Bepari\Pages\Repository::document((int) ($order['page_id'] ?? 0))['offer'] ?? []);
        }
        self::purchase($order, $offer);
    }

    /** Whether the server can send to Meta: a Pixel ID and a Conversions API token are saved. */
    private static function ready(): bool {
        return preg_replace('/\D+/', '', (string) (Options::settings()['pixels']['meta'] ?? '')) !== ''
            && (string) (Options::secrets()['meta_capi_token'] ?? '') !== '';
    }

    /** Status changes: a later moment sends Purchase from here. */
    public static function on_status_changed(int $id, string $old, string $new): void {
        if (self::moment() === 'order' || $old === $new) {
            return;
        }
        $order = \Bepari\Orders\Repository::find($id);
        if ($order) {
            self::maybe_purchase($order);
        }
    }

    /** @return bool True when the event went out (or was queued) to Meta. */
    public static function purchase(array $order, array $offer = []): bool {
        $settings = Options::settings();
        $pixel = preg_replace('/\D+/', '', (string) ($settings['pixels']['meta'] ?? '')) ?? '';
        $token = (string) (Options::secrets()['meta_capi_token'] ?? '');
        if ($pixel === '' || $token === '') {
            return false;
        }

        $event_id = (string) ($order['event_id'] ?? '');
        if ($event_id === '') {
            $event_id = 'bpr_' . (string) ($order['order_number'] ?? $order['id'] ?? wp_generate_uuid4());
        }

        $phone = preg_replace('/\D+/', '', (string) ($order['phone'] ?? '')) ?? '';
        if (str_starts_with($phone, '0') && strlen($phone) === 11) {
            $phone = '880' . substr($phone, 1);
        }
        $user = [];
        if ($phone !== '') {
            $user['ph'] = [hash('sha256', $phone)];
        }
        $email = strtolower(trim((string) ($order['email'] ?? '')));
        if ($email !== '' && is_email($email)) {
            $user['em'] = [hash('sha256', $email)];
        }
        $attr = self::attribution($order);
        $user['country'] = [hash('sha256', 'bd')];
        if ($phone !== '') {
            $user['external_id'] = [hash('sha256', $phone)];
        }
        $parts = preg_split('/\s+/u', mb_strtolower(trim((string) ($order['customer_name'] ?? '')))) ?: [];
        $parts = array_values(array_filter($parts, static fn ($part) => $part !== ''));
        if ($parts !== []) {
            $user['fn'] = [hash('sha256', $parts[0])];
            if (count($parts) > 1) {
                $user['ln'] = [hash('sha256', $parts[count($parts) - 1])];
            }
        }
        foreach (['ct' => 'district_name', 'st' => 'division_name'] as $key => $column) {
            $value = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) ($order[$column] ?? ''))) ?? '';
            if ($value !== '') {
                $user[$key] = [hash('sha256', $value)];
            }
        }
        if (filter_var((string) ($attr['cip'] ?? ''), FILTER_VALIDATE_IP)) {
            $user['client_ip_address'] = (string) $attr['cip'];
        }
        if (($attr['cua'] ?? '') !== '') {
            $user['client_user_agent'] = (string) $attr['cua'];
        }
        if (($attr['fbp'] ?? '') !== '') {
            $user['fbp'] = $attr['fbp'];
        }
        if (($attr['fbc'] ?? '') !== '') {
            $user['fbc'] = $attr['fbc'];
        }

        $custom = [
            'currency' => 'BDT',
            'value' => (float) ($order['total'] ?? 0),
            'content_type' => 'product',
            'order_id' => (string) ($order['order_number'] ?? ''),
        ];
        $name = (string) ($offer['productName'] ?? '');
        if ($name !== '') {
            $custom['content_name'] = $name;
        }
        $items = \Bepari\Orders\Repository::items((int) ($order['id'] ?? 0));
        if ($items !== []) {
            $custom['contents'] = ContentId::contents($items, (int) ($order['page_id'] ?? 0));
            // Every product in the order, like the browser Purchase event.
            $custom['content_ids'] = array_values(array_unique(array_column($custom['contents'], 'id')));
            $custom['num_items'] = (int) ($order['qty'] ?? array_sum(array_map(static fn ($item) => (int) ($item['qty'] ?? 1), $items)));
        } elseif ($name !== '') {
            $custom['contents'] = [[
                'id' => ContentId::for_ids((int) ($order['page_id'] ?? 0)),
                'quantity' => (int) ($order['qty'] ?? 1),
                'item_price' => (float) ($order['subtotal'] ?? 0) / max(1, (int) ($order['qty'] ?? 1)),
            ]];
            $custom['num_items'] = (int) ($order['qty'] ?? 1);
        }

        $payload = [
            'data' => [[
                'event_name' => 'Purchase',
                'event_time' => self::event_time($order),
                'event_id' => $event_id,
                'event_source_url' => get_permalink((int) ($order['page_id'] ?? 0)) ?: home_url('/'),
                'action_source' => 'website',
                'user_data' => $user,
                'custom_data' => $custom,
            ]],
        ];

        $test = PixelInput::test_code((string) ($settings['pixels']['meta_test'] ?? ''));
        if ($test !== '') {
            $payload['test_event_code'] = $test;
        }
        $job = [self::url($pixel, $token), $payload, $order, $test !== ''];

        // With a test event code the buyer waits, so the result is in the order notes at once.
        $mode = $test !== '' ? 'wait' : \Bepari\Notify\Sms::mode();
        if ($mode === 'after') {
            if (self::$waiting === []) {
                add_action('shutdown', [self::class, 'flush'], 1001);
            }
            self::$waiting[] = $job;
            return true;
        }
        return self::deliver($job, $mode === 'wait');
    }

    /** Close the connection to the visitor, then send what is waiting and read Meta's answers. */
    public static function flush(): void {
        if (self::$waiting === []) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        $waiting = self::$waiting;
        self::$waiting = [];
        $answers = true;
        foreach ($waiting as $job) {
            // Meta is not answering: do not hold a whole batch of orders for it.
            self::deliver($job, $answers);
            $answers = $answers && self::$answered;
        }
    }

    /**
     * Sends one event. A refusal goes to the failure log. Without waiting, only a
     * fault before sending is seen.
     *
     * @param array{0:string,1:array,2:array,3:bool} $job
     */
    private static function deliver(array $job, bool $wait): bool {
        [$url, $payload, $order, $test] = $job;
        $id = (int) ($order['id'] ?? 0);
        $response = wp_remote_post($url, [
            'timeout' => $test ? 10 : 8,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($payload),
            'blocking' => $wait,
        ]);
        $code = '';
        $detail = '';
        $received = 0;
        $status = 0;
        self::$answered = !is_wp_error($response);
        if (is_wp_error($response)) {
            $code = 'request_failed';
            $detail = $response->get_error_message();
        } elseif ($wait) {
            $status = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $body = is_array($body) ? $body : [];
            $received = (int) ($body['events_received'] ?? 0);
            if ($status !== 200) {
                $error = is_array($body['error'] ?? null) ? $body['error'] : [];
                $code = self::failure_code($status, $error);
                $detail = (string) ($error['message'] ?? 'unknown error');
            }
        }
        if ($code !== '') {
            \Bepari\Support\Failures::add('meta', $code, self::about($order) + ['detail' => $detail]);
            if ($id > 0 && self::moment() !== 'order') {
                // Not counted: the order's next status change tries again. The event id is the same, so Meta counts it once.
                global $wpdb;
                $wpdb->query($wpdb->prepare('UPDATE %i SET purchase_sent_at = NULL WHERE id = %d', \Bepari\Orders\Repository::table(), $id));
            }
        } elseif ($wait) {
            \Bepari\Support\Failures::resolve('meta', $id);
        }
        if ($id > 0 && $test) {
            \Bepari\Orders\Repository::add_note($id, $code === ''
                ? 'Meta CAPI test: Purchase accepted (events received: ' . $received . ').'
                : 'Meta CAPI test failed' . ($status > 0 ? ' (' . $status . ')' : '') . ': ' . bepari_clip($detail, 200));
        }
        if ($id > 0 && $code === '' && self::moment() !== 'order') {
            \Bepari\Orders\Repository::add_note($id, sprintf('Purchase sent to Meta (order %s).', (string) ($order['status'] ?? '')));
        }
        return $code === '';
    }

    public static function url(string $pixel, string $token): string {
        return 'https://graph.facebook.com/v23.0/' . rawurlencode($pixel) . '/events?access_token=' . rawurlencode($token);
    }

    /** Meta's own error, as a reason the failure log can explain. */
    public static function failure_code(int $status, array $error): string {
        $number = (int) ($error['code'] ?? 0);
        if ($number === 190) {
            return 'bad_token';
        }
        if (($number === 100 && (int) ($error['error_subcode'] ?? 0) === 33) || $number === 10 || $number === 200) {
            return 'bad_pixel';
        }
        return $number > 0 ? (string) $number : 'http_' . $status;
    }

    /** @return array{order_id:int,order:string} */
    private static function about(array $order): array {
        return ['order_id' => (int) ($order['id'] ?? 0), 'order' => (string) ($order['order_number'] ?? '')];
    }

    /**
     * When the buyer ordered, so the sale lines up with the ad click. Meta takes
     * events up to seven days old; an order older than that counts as now.
     */
    private static function event_time(array $order): int {
        $created = (string) ($order['created_at'] ?? '');
        if ($created === '') {
            return time();
        }
        try {
            $time = (new \DateTimeImmutable($created, wp_timezone()))->getTimestamp();
        } catch (\Exception $e) {
            return time();
        }
        return ($time > time() || time() - $time > 6 * DAY_IN_SECONDS) ? time() : $time;
    }

    private static function attribution(array $order): array {
        $raw = $order['attribution'] ?? '';
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
