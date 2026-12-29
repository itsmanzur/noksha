<?php
/**
 * Outbound Bangla/English SMS via a configured HTTP provider.
 *
 * @package Bepari
 */

namespace Bepari\Notify;

use Bepari\Options;

final class Sms {
    /** Order events that can send a customer message. */
    public const EVENTS = ['placed', 'confirmed', 'shipped', 'delivered', 'cancelled', 'abandoned', 'review'];

    /** Off until the store turns them on. */
    public const OFF_BY_DEFAULT = ['cancelled', 'abandoned', 'review'];


    /** BulkSMSBD's answers: 202 is accepted, the rest are refusals. */
    public const CODES = [202, 1001, 1002, 1003, 1005, 1006, 1007, 1011, 1012, 1013, 1014, 1015, 1016, 1017, 1018, 1019, 1020, 1021, 1031, 1032];

    /** After this many unanswered sends in one request, stop waiting for answers. */
    private const GIVE_UP = 3;

    /** @var list<array{0:string,1:string,2:array<string,mixed>}> Waiting for the page to be sent. */
    private static array $waiting = [];

    private static int $unanswered = 0;

    public static function store_name(): string {
        $settings = Options::settings();
        $name = trim((string) ($settings['store_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) get_bloginfo('name'));
        }
        return $name !== '' ? $name : 'Bepari';
    }

    /**
     * Built-in message per event and language. {order} {name} {total} {store} {track} {courier} {link} are filled in;
     * {tracking} expands to "Tracking: CODE LINK", or nothing before the parcel is booked.
     *
     * @return array<string,array{en:string,bn:string}>
     */
    public static function defaults(): array {
        return [
            'placed' => [
                'en' => 'We received your order {order}. We will call to confirm soon. — {store}',
                'bn' => 'আপনার অর্ডার {order} গ্রহণ করা হয়েছে। শীঘ্রই ফোন করে কনফার্ম করা হবে। — {store}',
            ],
            'confirmed' => [
                'en' => 'Your order {order} is confirmed. We will ship it soon. — {store}',
                'bn' => 'আপনার অর্ডার {order} কনফার্ম হয়েছে। শীঘ্রই পাঠানো হবে। — {store}',
            ],
            'shipped' => [
                'en' => 'Your order {order} has been shipped.{tracking} — {store}',
                'bn' => 'আপনার অর্ডার {order} পাঠানো হয়েছে।{tracking} — {store}',
            ],
            'delivered' => [
                'en' => 'Your order {order} has been delivered. Thank you! — {store}',
                'bn' => 'আপনার অর্ডার {order} ডেলিভার হয়েছে। ধন্যবাদ! — {store}',
            ],
            'cancelled' => [
                'en' => 'Your order {order} has been cancelled. Please call us if this is a mistake. — {store}',
                'bn' => 'আপনার অর্ডার {order} বাতিল করা হয়েছে। ভুল হলে আমাদের ফোন করুন। — {store}',
            ],
            // To a visitor who typed a phone number and left without ordering.
            'abandoned' => [
                'en' => 'You did not finish your order for {product}. Order here: {page} — {store}',
                'bn' => 'আপনার {product} অর্ডারটি শেষ হয়নি। এখানে অর্ডার করুন: {page} — {store}',
            ],
            // A while after delivery: one request for a review.
            'review' => [
                'en' => 'How was your order {order}? Tell us here: {review} — {store}',
                'bn' => 'আপনার অর্ডার {order} কেমন লাগল? এখানে জানান: {review} — {store}',
            ],
        ];
    }

    /**
     * Whether an SMS really went is only known by waiting for the provider, which
     * a buyer should not have to do. So: a scheduled task waits; a web request
     * answers the visitor first and then waits, where the server can do that;
     * otherwise the SMS is sent without waiting, and only faults seen before
     * sending are logged.
     *
     * @param array{context?:string,order_id?:int,order?:string} $about For the failure log.
     */
    public static function send(string $phone, string $message, array $about = []): bool {
        if (empty(Options::settings()['sms']['enabled'])) {
            return false;
        }
        $mode = self::mode();
        if ($mode === 'after') {
            if (self::$waiting === []) {
                add_action('shutdown', [self::class, 'flush'], 1000);
            }
            self::$waiting[] = [$phone, $message, $about];
            return true;
        }
        return self::deliver($phone, $message, $about, $mode === 'wait');
    }

    /** wait (for the answer now), after (the page is sent) or blind (never). */
    public static function mode(): string {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            $mode = 'wait';
        } else {
            $mode = function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request') ? 'after' : 'blind';
        }
        return (string) apply_filters('bepari_sms_mode', $mode);
    }

    /** Close the connection to the visitor, then send what is waiting. */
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
        foreach ($waiting as [$phone, $message, $about]) {
            self::deliver($phone, $message, $about, true);
        }
    }

    private static function deliver(string $phone, string $message, array $about, bool $wait): bool {
        // A provider that is down would hold a whole batch for many minutes.
        $gave_up = $wait && self::$unanswered >= self::GIVE_UP;
        $result = self::post($phone, $message, $wait && !$gave_up);
        if (empty($result['ok'])) {
            $code = (string) ($result['error'] ?? 'refused');
            if ($code === 'request_failed') {
                self::$unanswered++;
            }
            if ((int) ($result['code'] ?? 0) === 1007) {
                SmsBalance::empty_now();
            }
            \Bepari\Support\Failures::add('sms', $code, $about + [
                'phone' => $phone,
                'detail' => (string) ($result['body'] ?? ''),
            ]);
            return false;
        }
        if ($gave_up) {
            \Bepari\Support\Failures::add('sms', 'not_checked', $about + ['phone' => $phone]);
        } elseif ($wait) {
            self::$unanswered = 0;
        }
        return true;
    }

    /** The response code in the provider's answer, or 0 when there is none. */
    public static function provider_code(string $body): int {
        $data = json_decode(trim($body), true);
        if (is_array($data)) {
            return (int) ($data['response_code'] ?? 0);
        }
        return is_numeric($data) ? (int) $data : 0;
    }

    /** Synchronous send for the settings "test SMS" button; works even while sending is switched off. */
    public static function send_test(string $phone): array {
        $message = self::store_name() . ': test SMS from Bepari.';
        return self::post($phone, $message, true);
    }

    /** @return array{ok:bool,error?:string,status?:int,code?:int,body?:string} */
    private static function post(string $phone, string $message, bool $blocking): array {
        $settings = Options::settings();
        $message = trim($message);
        $phone = preg_replace('/\D+/', '', $phone) ?? '';
        if ($message === '' || strlen($phone) < 11) {
            return ['ok' => false, 'error' => 'bad_phone'];
        }
        $api_key = (string) (Options::secrets()['sms_api_key'] ?? '');
        if ($api_key === '') {
            return ['ok' => false, 'error' => 'no_key'];
        }

        // BulkSMSBD-compatible shape; other providers can be added later.
        $response = wp_remote_post('https://bulksmsbd.net/api/smsapi', [
            'timeout' => $blocking ? 15 : 12,
            'body' => [
                'api_key' => $api_key,
                'senderid' => (string) ($settings['sms']['sender'] ?? 'Bepari'),
                'number' => $phone,
                'message' => $message,
            ],
            'blocking' => $blocking,
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'error' => 'request_failed', 'body' => $response->get_error_message()];
        }
        if (!$blocking) {
            return ['ok' => true];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        // A refusal still comes back as HTTP 200, with its own code inside.
        $code = self::provider_code($body);
        $accepted = $status >= 200 && $status < 300 && ($code === 0 || $code === 202);
        return [
            'ok' => $accepted,
            'status' => $status,
            'code' => $code,
            'body' => bepari_clip($body, 300),
        ] + ($accepted ? [] : ['error' => $code > 0 && $code !== 202 ? (string) $code : 'http_' . $status]);
    }

    public static function order_placed(array $order): void {
        self::notify('placed', $order);
    }

    public static function order_confirmed(array $order): void {
        self::notify('confirmed', $order);
    }

    public static function order_shipped(array $order): void {
        self::notify('shipped', $order);
    }

    public static function order_delivered(array $order): void {
        self::notify('delivered', $order);
    }

    public static function order_cancelled(array $order): void {
        self::notify('cancelled', $order);
    }

    private static function notify(string $event, array $order): void {
        $message = self::message($event, $order);
        if ($message !== null) {
            self::send((string) ($order['phone'] ?? ''), $message, self::about($event, $order));
        }
    }

    /** @return array{context:string,order_id:int,order:string} */
    public static function about(string $event, array $order): array {
        return ['context' => $event, 'order_id' => (int) ($order['id'] ?? 0), 'order' => (string) ($order['order_number'] ?? '')];
    }

    /**
     * The text for this order and event, or null when that SMS is switched off.
     * With "confirm by link" on, the "order placed" text carries the buyer's link:
     * where the text has {confirm}, else at its end.
     */
    public static function message(string $event, array $order): ?string {
        $saved = Options::settings()['sms']['events'][$event] ?? [];
        $enabled = array_key_exists('enabled', $saved) ? !empty($saved['enabled']) : !in_array($event, self::OFF_BY_DEFAULT, true);
        if (!$enabled) {
            return null;
        }
        $lang = ($order['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $template = trim((string) ($saved[$lang] ?? ''));
        if ($template === '') {
            $template = self::defaults()[$event][$lang];
        }
        if ($event === 'placed' && !str_contains($template, '{confirm}')) {
            $template .= '{confirm}';
        }
        return trim(strtr($template, self::variables($order, $lang)));
    }

    /** @return array<string,string> */
    private static function variables(array $order, string $lang): array {
        $track = (string) ($order['tracking_code'] ?? '');
        $courier = (string) ($order['courier'] ?? '');
        $link = self::track_link($courier, $track, (string) ($order['phone'] ?? ''));
        $tracking = '';
        if ($track !== '') {
            $tracking = ($lang === 'bn' ? ' ট্র্যাকিং: ' : ' Tracking: ') . $track . ($link !== '' ? ' ' . $link : '');
        }
        $total = number_format((float) ($order['total'] ?? 0), 0);
        return [
            '{order}' => (string) ($order['order_number'] ?? ''),
            '{name}' => (string) ($order['customer_name'] ?? ''),
            '{total}' => ($lang === 'bn' ? '৳' : 'Tk ') . $total,
            '{store}' => self::store_name(),
            '{track}' => $track,
            '{courier}' => \Bepari\Shipping\Manager::label($courier),
            '{link}' => $link,
            '{tracking}' => $tracking,
            '{confirm}' => self::confirm_text($order, $lang),
            '{track_page}' => \Bepari\Front\TrackOrder::url($lang),
            '{product}' => (string) ($order['product_name'] ?? ''),
            '{page}' => (string) ($order['page_link'] ?? ''),
            '{review}' => isset($order['order_number'], $order['status']) ? \Bepari\Reviews\Reviews::link($order) : '',
        ];
    }

    /** " Confirm or cancel: LINK" for an order waiting for the buyer, when the store asks for it. */
    private static function confirm_text(array $order, string $lang): string {
        $link = \Bepari\Front\BuyerConfirm::enabled() ? \Bepari\Front\BuyerConfirm::link($order) : '';
        if ($link === '') {
            return '';
        }
        return ($lang === 'bn' ? ' নিশ্চিত বা বাতিল করুন: ' : ' Confirm or cancel: ') . $link;
    }

    /** The courier's own public tracking page for a parcel, or '' when it has none. */
    public static function track_link(string $courier, string $track, string $phone): string {
        if ($track === '') {
            return '';
        }
        return match ($courier) {
            // Steadfast's public /t/ links only accept their 20-64 character link codes, not the short API tracking code.
            'steadfast' => preg_match('/^[A-Za-z0-9_-]{20,64}$/', $track) ? 'https://steadfast.com.bd/t/' . rawurlencode($track) : '',
            'pathao' => 'https://merchant.pathao.com/tracking?consignment_id=' . rawurlencode($track) . '&phone=' . rawurlencode(preg_replace('/\D+/', '', $phone) ?? ''),
            'redx' => 'https://redx.com.bd/track-global-parcel/?trackingId=' . rawurlencode($track),
            \Bepari\Shipping\CustomCourier::ID => \Bepari\Shipping\CustomCourier::track_link($track),
            default => '',
        };
    }
}