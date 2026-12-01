<?php
/**
 * The buyer confirms or cancels an order from a link in the SMS.
 *
 * The link opens a short page with the order and two buttons. Opening it
 * changes nothing (SMS apps and link previews open links on their own); only
 * pressing a button does. Each link carries a key made from the order and the
 * site's secret, so order numbers cannot be guessed into links.
 *
 * @package Noksha
 */

namespace Noksha\Front;

use Noksha\Brand\Tokens;
use Noksha\I18n\Catalog;
use Noksha\Orders\Repository as Orders;
use Noksha\Pages\Renderer;
use Noksha\Support\PublicNonce;
use Noksha\Support\RateLimit;

final class BuyerConfirm {
    public const PARAM = 'nkc';

    /** Orders still waiting for the buyer's word. */
    private const OPEN = ['pending', 'no_answer'];

    public static function register(): void {
        add_action('template_redirect', [self::class, 'handle'], 0);
    }

    /** Whether the "order placed" SMS carries the link. */
    public static function enabled(): bool {
        return !empty(\Noksha\Options::settings()['sms']['confirm_link']);
    }

    public static function key(array $order): string {
        return substr(hash_hmac('sha256', 'confirm|' . $order['order_number'] . '|' . $order['phone'], wp_salt('auth')), 0, 10);
    }

    /** The buyer's link, or '' for an order that has nothing to confirm. */
    public static function link(array $order): string {
        if (!in_array((string) ($order['status'] ?? ''), self::OPEN, true)) {
            return '';
        }
        return add_query_arg(self::PARAM, $order['order_number'] . '.' . self::key($order), home_url('/'));
    }

    /** The order a link points to, when its key is right. */
    public static function order_for(string $code): ?array {
        $dot = strrpos($code, '.');
        if ($dot === false) {
            return null;
        }
        $order = Orders::find_by_number(substr($code, 0, $dot));
        if (!$order || !hash_equals(self::key($order), substr($code, $dot + 1))) {
            return null;
        }
        return $order;
    }

    /**
     * The buyer's answer. 'yes' confirms an order that waits for it; 'no' cancels
     * one that is not on its way yet. Anything else leaves it as it is.
     */
    public static function answer(array $order, string $answer): bool {
        $id = (int) $order['id'];
        $status = (string) $order['status'];
        if ($answer === 'yes' && in_array($status, self::OPEN, true)) {
            $done = Orders::update($id, ['status' => 'confirmed'], true, 'buyer');
            Orders::add_note($id, 'The buyer confirmed the order with the SMS link.');
            return $done;
        }
        if ($answer === 'no' && in_array($status, array_merge(self::OPEN, ['awaiting_payment']), true)) {
            $done = Orders::update($id, ['status' => 'cancelled'], true, 'buyer');
            Orders::add_note($id, 'The buyer cancelled the order with the SMS link.');
            return $done;
        }
        return false;
    }

    public static function handle(): void {
        $code = isset($_GET[self::PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PARAM])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($code === '') {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        $order = self::order_for($code);
        if ($order !== null && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $token = isset($_POST['nk_token']) ? sanitize_text_field(wp_unslash($_POST['nk_token'])) : '';
            $answer = isset($_POST['nk_answer']) ? sanitize_key(wp_unslash($_POST['nk_answer'])) : '';
            if (PublicNonce::verify($token) && !RateLimit::hit('buyer_confirm', 30)) {
                self::answer($order, $answer);
            }
            // Back to the page, so a reload does not send the answer again.
            wp_safe_redirect(add_query_arg(self::PARAM, rawurlencode($code), home_url('/')), 303);
            exit;
        }
        status_header($order === null ? 404 : 200);
        header('Content-Type: text/html; charset=utf-8');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page() escapes everything it prints.
        echo self::page($order, $code);
        exit;
    }

    /** The whole page: the order and the two buttons, or what has happened to it. */
    public static function page(?array $order, string $code): string {
        $lang = ($order['language'] ?? (\Noksha\Options::settings()['default_language'] ?? 'en')) === 'bn' ? 'bn' : 'en';
        $say = static fn(string $key): string => esc_html(Catalog::line($lang, $key));
        $money = static fn(float $amount): string => esc_html(Renderer::money($amount, $lang));

        if ($order === null) {
            $body = '<p>' . $say('confirm_bad') . '</p>';
        } else {
            $lines = '';
            foreach (Orders::items((int) $order['id']) as $item) {
                $lines .= '<li><span>' . esc_html((string) $item['name']) . ' × ' . esc_html((string) $item['qty']) . '</span>'
                    . '<strong>' . $money((float) $item['price'] * (int) $item['qty']) . '</strong></li>';
            }
            $address = implode(', ', array_filter([
                trim((string) $order['customer_name']),
                (string) $order['address'],
                (string) ($order['upazila_name'] ?? ''),
                (string) ($order['district_name'] ?? ''),
            ]));
            $status = (string) $order['status'];
            $collect = (float) ($order['collect_amount'] ?? $order['total']);
            $summary = '<ul class="lines">' . $lines . '</ul>'
                . '<dl>'
                . '<div><dt>' . $say('total') . '</dt><dd>' . $money((float) $order['total']) . '</dd></div>'
                . ($collect > 0 ? '<div><dt>' . $say('advance_later') . '</dt><dd>' . $money($collect) . '</dd></div>' : '')
                . ($address !== '' ? '<div><dt>' . $say('confirm_address') . '</dt><dd>' . esc_html($address) . '</dd></div>' : '')
                . '</dl>';
            $form = static fn(string $buttons): string => '<form method="post" action="' . esc_url(add_query_arg(self::PARAM, rawurlencode($code), home_url('/'))) . '">'
                . '<input type="hidden" name="nk_token" value="' . esc_attr(PublicNonce::create()) . '">'
                . $buttons . '</form>';
            $state = match (true) {
                in_array($status, self::OPEN, true) => '<p class="ask">' . $say('confirm_question') . '</p>'
                    . $form('<button type="submit" name="nk_answer" value="yes" class="yes">' . $say('confirm_yes') . '</button>'
                        . '<button type="submit" name="nk_answer" value="no" class="no">' . $say('confirm_no') . '</button>'),
                $status === 'awaiting_payment' => '<p class="note">' . $say('confirm_waiting') . '</p>'
                    . $form('<button type="submit" name="nk_answer" value="no" class="no">' . $say('confirm_no') . '</button>'),
                in_array($status, ['confirmed', 'paid'], true) => '<p class="done">' . $say('confirm_done') . '</p>',
                in_array($status, ['shipped', 'delivered'], true) => '<p class="done">' . $say('confirm_moving') . '</p>',
                default => '<p class="note">' . $say('confirm_cancelled') . '</p>',
            };
            $body = '<h1>' . esc_html(sprintf(Catalog::line($lang, 'confirm_title'), (string) $order['order_number'])) . '</h1>' . $summary . $state;
        }

        return self::document($lang, $body);
    }

    /** A small page of its own in the store's colours: this page and the tracking page. */
    public static function document(string $lang, string $body): string {
        $store = esc_html(\Noksha\Notify\Sms::store_name());
        return '<!doctype html><html lang="' . ($lang === 'bn' ? 'bn' : 'en') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
            . '<title>' . $store . '</title>'
            . '<link rel="stylesheet" href="' . esc_url(NOKSHA_URL . 'assets/fonts.css') . '">'
            . '<style>' . Tokens::css(Tokens::merge(null)) . self::STYLE . '</style></head>'
            . '<body><main><p class="store">' . $store . '</p>' . $body . '</main></body></html>';
    }

    private const STYLE = 'body{margin:0;background:var(--noksha-color-canvas,#f6f7f4);color:var(--noksha-color-text,#1c2420);'
        . 'font:17px/1.6 var(--noksha-font-sans,system-ui,sans-serif)}'
        . 'main{max-width:480px;margin:0 auto;padding:24px max(16px,env(safe-area-inset-left)) 48px;display:flex;flex-direction:column;gap:16px}'
        . '.store{margin:0;font-weight:700;color:var(--noksha-color-brand,#0f6b52)}'
        . 'h1{margin:0;font-size:1.35rem;line-height:1.3}'
        . '.lines{margin:0;padding:0;list-style:none;border-top:1px solid var(--noksha-color-border,#dde3dd)}'
        . '.lines li{display:flex;justify-content:space-between;gap:12px;padding:10px 0;border-bottom:1px solid var(--noksha-color-border,#dde3dd)}'
        . 'dl{margin:0;display:flex;flex-direction:column;gap:6px}dl div{display:flex;justify-content:space-between;gap:12px}'
        . 'dt{color:var(--noksha-color-muted,#5b6760)}dd{margin:0;font-weight:600;text-align:right}'
        . 'p{margin:0}.ask{font-weight:600}.done{font-weight:600;color:var(--noksha-color-success,#15803d)}'
        . '.note{color:var(--noksha-color-muted,#5b6760)}'
        . 'form{display:flex;flex-direction:column;gap:10px}'
        . 'button{min-height:52px;border-radius:var(--noksha-radius,10px);font:inherit;font-weight:700;cursor:pointer}'
        . '.yes{border:0;background:var(--noksha-color-brand,#0f6b52);color:var(--noksha-color-brand-foreground,#fff)}'
        . '.no{border:1px solid var(--noksha-color-border,#dde3dd);background:transparent;color:inherit}'
        . 'button:focus-visible{outline:3px solid var(--noksha-color-brand,#0f6b52);outline-offset:2px}';
}
