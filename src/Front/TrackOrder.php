<?php
/**
 * A page where buyers follow their order: phone number and order number in,
 * the order's steps, items and courier tracking out.
 *
 * It works at /?bprtrack=1 without making a page, and as the shortcode
 * [bepari_track_order] inside any page. Both numbers are needed, so nobody can
 * list someone's orders by phone alone, and tries are limited per address.
 * Looking up changes nothing.
 *
 * @package Bepari
 */

namespace Bepari\Front;

use Bepari\I18n\Catalog;
use Bepari\Notify\Sms;
use Bepari\Orders\Repository as Orders;
use Bepari\Pages\Renderer;
use Bepari\Region\Phone;
use Bepari\Support\RateLimit;

final class TrackOrder {
    public const PARAM = 'bprtrack';
    public const SHORTCODE = 'bepari_track_order';

    /** Where each status sits on the step line; others get a note instead. */
    private const STEP = [
        'pending' => 0,
        'no_answer' => 0,
        'awaiting_payment' => 0,
        'confirmed' => 1,
        'paid' => 1,
        'shipped' => 2,
        'delivered' => 3,
    ];

    public static function register(): void {
        add_action('template_redirect', [self::class, 'handle'], 0);
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
    }

    public static function url(string $lang = ''): string {
        $args = [self::PARAM => '1'];
        if ($lang === 'bn' || $lang === 'en') {
            $args['lang'] = $lang;
        }
        return add_query_arg($args, home_url('/'));
    }

    /** The order with this number, when the phone is the one it was placed with. */
    public static function find(string $phone, string $number): ?array {
        $phone = Phone::normalize($phone);
        $number = strtoupper((string) preg_replace('/\s+/', '', $number));
        if ($phone === '' || $number === '') {
            return null;
        }
        // The SMS shows "BP-…"; a buyer may leave the prefix out.
        if (!str_starts_with($number, 'BP-')) {
            $number = 'BP-' . $number;
        }
        $order = Orders::find_by_number($number);
        return $order && hash_equals((string) $order['phone'], $phone) ? $order : null;
    }

    public static function handle(): void {
        if (!isset($_GET[self::PARAM])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        $lang = self::lang();
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- body() escapes everything it prints.
        echo BuyerConfirm::document($lang, '<style>' . self::STYLE . '</style>' . self::body(self::url($lang), $lang));
        exit;
    }

    /** The same form and result inside a page of the site's theme. */
    public static function shortcode($atts = []): string {
        $atts = shortcode_atts(['lang' => ''], is_array($atts) ? $atts : [], self::SHORTCODE);
        $lang = in_array($atts['lang'], ['bn', 'en'], true) ? $atts['lang'] : self::lang();
        return '<style>' . self::STYLE . '</style>' . self::body((string) get_permalink(), $lang);
    }

    private static function lang(): string {
        $asked = isset($_GET['lang']) ? sanitize_key(wp_unslash($_GET['lang'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($asked === 'bn' || $asked === 'en') {
            return $asked;
        }
        return (\Bepari\Options::settings()['default_language'] ?? 'en') === 'bn' ? 'bn' : 'en';
    }

    /**
     * The form, and below it the order or why none was found.
     * Read-only, so a plain form post needs no token; tries are rate limited.
     */
    public static function body(string $action, string $lang, ?array $post = null): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a lookup that changes nothing.
        $post ??= isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' ? wp_unslash($_POST) : [];
        $phone = sanitize_text_field((string) ($post['bpr_track_phone'] ?? ''));
        $number = sanitize_text_field((string) ($post['bpr_track_number'] ?? ''));
        $say = static fn(string $key): string => esc_html(Catalog::line($lang, $key));

        $result = '';
        if ($phone !== '' || $number !== '') {
            if (RateLimit::hit('track', 20)) {
                $result = '<p class="bpr-t-note" role="alert">' . $say('track_busy') . '</p>';
            } else {
                $order = self::find($phone, $number);
                $result = $order === null
                    ? '<p class="bpr-t-note" role="alert">' . $say('track_not_found') . '</p>'
                    : self::order($order, $lang);
            }
        }

        return '<div class="bpr-track">'
            . '<h1>' . $say('track_title') . '</h1>'
            . '<p class="bpr-t-muted">' . $say('track_help') . '</p>'
            . '<form method="post" action="' . esc_url($action) . '" class="bpr-t-form">'
            . '<label for="bpr-t-phone">' . $say('track_phone') . '</label>'
            . '<input id="bpr-t-phone" name="bpr_track_phone" type="tel" inputmode="tel" autocomplete="tel" required value="' . esc_attr($phone) . '">'
            . '<label for="bpr-t-number">' . $say('track_number') . '</label>'
            . '<input id="bpr-t-number" name="bpr_track_number" autocomplete="off" placeholder="BP-" required value="' . esc_attr($number) . '">'
            . '<button type="submit">' . $say('track_button') . '</button>'
            . '</form>'
            . $result
            . '</div>';
    }

    /** One order: where it is, what is in it, and the courier's tracking. */
    public static function order(array $order, string $lang): string {
        $say = static fn(string $key): string => esc_html(Catalog::line($lang, $key));
        $money = static fn(float $amount): string => esc_html(Renderer::money($amount, $lang));
        $status = (string) $order['status'];

        if (isset(self::STEP[$status])) {
            $at = self::STEP[$status];
            $steps = '';
            foreach (['track_step_placed', 'track_step_confirmed', 'track_step_shipped', 'track_step_delivered'] as $i => $key) {
                $class = $i < $at ? 'is-done' : ($i === $at ? 'is-now' : '');
                $steps .= '<li class="' . $class . '"' . ($i === $at ? ' aria-current="step"' : '') . '>' . $say($key) . '</li>';
            }
            $where = '<ol class="bpr-t-steps">' . $steps . '</ol>';
            if ($status === 'awaiting_payment') {
                $where .= '<p class="bpr-t-note">' . $say('confirm_waiting') . '</p>';
            }
        } else {
            $where = '<p class="bpr-t-note">' . $say($status === 'returned' ? 'track_returned' : 'confirm_cancelled') . '</p>';
        }

        $lines = '';
        foreach (Orders::items((int) $order['id']) as $item) {
            $lines .= '<li><span>' . esc_html((string) $item['name']) . ' × ' . esc_html((string) $item['qty']) . '</span>'
                . '<strong>' . $money((float) $item['price'] * (int) $item['qty']) . '</strong></li>';
        }
        $collect = (float) ($order['collect_amount'] ?? $order['total']);
        $code = (string) ($order['tracking_code'] ?? '');
        $courier = (string) ($order['courier'] ?? '');
        $courier_html = '';
        $courier_name = \Bepari\Shipping\Manager::label($courier);
        // The shop's own courier may give no code.
        if ($code !== '' || \Bepari\Shipping\CustomCourier::is_own($courier)) {
            $link = Sms::track_link($courier, $code, (string) $order['phone']);
            $courier_html = '<dl class="bpr-t-dl">'
                . '<div><dt>' . $say('track_courier') . '</dt><dd>' . esc_html($courier_name) . '</dd></div>'
                . ($code !== '' ? '<div><dt>' . $say('track_code') . '</dt><dd>' . esc_html($code) . '</dd></div>' : '')
                . '</dl>'
                . ($link !== '' ? '<p><a href="' . esc_url($link) . '" target="_blank" rel="noopener">' . $say('track_courier_link') . '</a></p>' : '');
        }
        $confirm = BuyerConfirm::link($order);

        return '<section class="bpr-t-result" aria-live="polite">'
            . '<h2>' . esc_html((string) $order['order_number']) . '</h2>'
            . '<p class="bpr-t-muted">' . esc_html(sprintf(Catalog::line($lang, 'track_placed_on'), mysql2date((string) get_option('date_format'), (string) $order['created_at']))) . '</p>'
            . $where
            . ($confirm !== '' ? '<p><a class="bpr-t-button" href="' . esc_url($confirm) . '">' . $say('track_confirm') . '</a></p>' : '')
            . $courier_html
            . '<ul class="bpr-t-lines">' . $lines . '</ul>'
            . '<dl class="bpr-t-dl">'
            . '<div><dt>' . $say('total') . '</dt><dd>' . $money((float) $order['total']) . '</dd></div>'
            . ($collect > 0 && !in_array($status, ['delivered', 'cancelled', 'fake', 'returned'], true)
                ? '<div><dt>' . $say('advance_later') . '</dt><dd>' . $money($collect) . '</dd></div>' : '')
            . '</dl>'
            . '</section>';
    }

    /** Scoped to .bpr-track, so the shortcode does not restyle the theme around it. */
    private const STYLE = '.bpr-track{display:flex;flex-direction:column;gap:14px;max-width:480px}'
        . '.bpr-track h1{margin:0;font-size:1.35rem;line-height:1.3}.bpr-track h2{margin:0;font-size:1.15rem}'
        . '.bpr-track p{margin:0}.bpr-t-muted{opacity:.75}'
        . '.bpr-t-form{display:flex;flex-direction:column;gap:6px}'
        . '.bpr-t-form label{font-weight:600;margin-top:6px}'
        . '.bpr-t-form input{min-height:48px;padding:8px 12px;border:1px solid var(--bepari-color-border,#cfd6d0);border-radius:var(--bepari-radius,10px);font:inherit;background:#fff;color:#1c2420}'
        . '.bpr-t-form button,.bpr-t-button{display:inline-flex;align-items:center;justify-content:center;min-height:50px;margin-top:10px;padding:0 18px;border:0;border-radius:var(--bepari-radius,10px);'
        . 'background:var(--bepari-color-brand,#0f6b52);color:var(--bepari-color-brand-foreground,#fff);font:inherit;font-weight:700;text-decoration:none;cursor:pointer}'
        . '.bpr-t-note{padding:12px 14px;border-radius:var(--bepari-radius,10px);background:rgba(180,120,0,.1)}'
        . '.bpr-t-result{display:flex;flex-direction:column;gap:12px;padding-top:8px;border-top:1px solid var(--bepari-color-border,#dde3dd)}'
        . '.bpr-t-steps{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:0}'
        . '.bpr-t-steps li{position:relative;padding:6px 0 14px 30px;opacity:.55}'
        . '.bpr-t-steps li::before{content:"";position:absolute;left:4px;top:10px;width:14px;height:14px;border-radius:50%;border:2px solid currentColor;box-sizing:border-box}'
        . '.bpr-t-steps li::after{content:"";position:absolute;left:10px;top:26px;bottom:-2px;width:2px;background:currentColor;opacity:.4}'
        . '.bpr-t-steps li:last-child::after{display:none}'
        . '.bpr-t-steps li.is-done,.bpr-t-steps li.is-now{opacity:1}'
        . '.bpr-t-steps li.is-done::before{background:var(--bepari-color-brand,#0f6b52);border-color:var(--bepari-color-brand,#0f6b52)}'
        . '.bpr-t-steps li.is-now{font-weight:700}'
        . '.bpr-t-steps li.is-now::before{border-color:var(--bepari-color-brand,#0f6b52);box-shadow:0 0 0 4px rgba(15,107,82,.18)}'
        . '.bpr-t-lines{margin:0;padding:0;list-style:none}'
        . '.bpr-t-lines li{display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid var(--bepari-color-border,#dde3dd)}'
        . '.bpr-t-dl{margin:0;display:flex;flex-direction:column;gap:6px}.bpr-t-dl div{display:flex;justify-content:space-between;gap:12px}'
        . '.bpr-t-dl dt{opacity:.75}.bpr-t-dl dd{margin:0;font-weight:600;text-align:right;overflow-wrap:anywhere}';
}
