<?php
/**
 * Public landing markup. The editor preview uses the same HTML.
 *
 * @package Bepari
 */

namespace Bepari\Pages;

use Bepari\Brand\Tokens;
use Bepari\Catalog\WcProduct;
use Bepari\I18n\Catalog;
use Bepari\Orders\Cart;
use Bepari\Options;

final class Renderer {
    /** @var array<int, string> */
    private static array $variant_cache = [];

    public static function article_for_post(int $id): string {
        $post = get_post($id);
        if (!$post) {
            return '';
        }
        $payload = Repository::payload($id);
        if (is_wp_error($payload)) {
            return '';
        }
        return self::article(self::apply_variant($payload), false);
    }

    public static function variant_for(int $page_id, array $ab): string {
        if (isset(self::$variant_cache[$page_id])) {
            return self::$variant_cache[$page_id];
        }
        if (empty($ab['enabled']) || empty($ab['sections'])) {
            self::$variant_cache[$page_id] = 'a';
            return 'a';
        }
        $cookie = 'bepari_ab_' . $page_id;
        $variant = isset($_COOKIE[$cookie]) ? strtolower((string) wp_unslash($_COOKIE[$cookie])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if (!in_array($variant, ['a', 'b'], true)) {
            $split = max(10, min(90, (int) ($ab['split'] ?? 50)));
            $variant = (wp_rand(1, 100) <= $split) ? 'b' : 'a';
            $_COOKIE[$cookie] = $variant; // Same-request readers see the choice.
            if (!headers_sent()) {
                setcookie($cookie, $variant, time() + MONTH_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true);
            }
        }
        self::$variant_cache[$page_id] = $variant;
        return $variant;
    }

    public static function apply_variant(array $payload): array {
        $ab = is_array($payload['ab'] ?? null) ? $payload['ab'] : [];
        $page_id = (int) ($payload['id'] ?? 0);
        $variant = self::variant_for($page_id, $ab);
        $payload['variant'] = $variant;
        if ($variant === 'b' && !empty($ab['sections'])) {
            $order = null;
            foreach ($payload['sections'] as $section) {
                if (($section['type'] ?? '') === 'order_form') {
                    $order = $section;
                    break;
                }
            }
            $payload['sections'] = $ab['sections'];
            if ($order) {
                $payload['sections'][] = $order;
            }
        }
        return $payload;
    }

    /**
     * Bepari's own style and script files, registered with WordPress, and the tags
     * WordPress prints for them: for the pages Bepari writes whole (the editor's
     * preview, the buyer's confirm page, the packing slip), which have no wp_head().
     *
     * @param string[] $styles  Handles: bepari-fonts, bepari-landing.
     * @param string[] $scripts Handles: bepari-landing.
     */
    public static function asset_tags(array $styles, array $scripts): string {
        if (!wp_style_is('bepari-fonts', 'registered')) {
            wp_register_style('bepari-fonts', BEPARI_URL . 'assets/fonts.css', [], BEPARI_VERSION);
        }
        if (!wp_style_is('bepari-landing', 'registered')) {
            wp_register_style('bepari-landing', BEPARI_URL . 'assets/landing.css', ['bepari-fonts'], BEPARI_VERSION);
        }
        if (!wp_script_is('bepari-landing', 'registered')) {
            wp_register_script('bepari-landing', BEPARI_URL . 'assets/landing.js', [], BEPARI_VERSION, ['strategy' => 'defer']);
        }
        ob_start();
        if ($styles !== []) {
            wp_print_styles($styles);
        }
        if ($scripts !== []) {
            wp_print_scripts($scripts);
        }
        return (string) ob_get_clean();
    }

    public static function document(array $payload, bool $preview): string {
        $tokens = Tokens::merge(is_array($payload['tokens'] ?? null) ? $payload['tokens'] : null);
        $style = Tokens::css($tokens);
        $config = wp_json_encode(self::script_config($payload, $preview));
        $seo = self::seo_tags($payload);
        $title = esc_html((string) ($seo['title'] !== '' ? $seo['title'] : ($payload['title'] ?? '')));
        $article = self::article($payload, $preview);
        $code = self::custom_code($payload);

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title>'
            . $seo['html']
            . self::asset_tags(['bepari-landing'], [])
            . '<style>' . $style . '</style>'
            . ($code['css'] !== '' ? '<style id="bepari-custom-css">' . $code['css'] . '</style>' : '')
            . '</head><body class="bepari-landing-body">'
            . $article
            . '<script>window.bepariFront = ' . $config . ';</script>'
            . self::asset_tags([], ['bepari-landing'])
            // The seller's scripts run on the real page, not inside the editor.
            . ($preview ? '' : self::script_tags($code['js']))
            . '</body></html>';
    }

    /**
     * The seller's own CSS and JavaScript: the page's, then each HTML block's in
     * page order (shared blocks included). Hidden sections add nothing.
     *
     * @return array{css:string,js:list<string>}
     */
    public static function custom_code(array $payload): array {
        $css = [];
        $js = [];
        $add = static function (array $code) use (&$css, &$js): void {
            if (($code['css'] ?? '') !== '') {
                $css[] = (string) $code['css'];
            }
            if (($code['js'] ?? '') !== '') {
                $js[] = (string) $code['js'];
            }
        };
        $add(is_array($payload['code'] ?? null) ? $payload['code'] : []);
        foreach ((array) ($payload['sections'] ?? []) as $section) {
            if (!is_array($section) || !empty($section['hidden'])) {
                continue;
            }
            if (($section['type'] ?? '') === 'shared') {
                $section = Library::shared_section((string) ($section['props']['ref'] ?? '')) ?? [];
            }
            if (($section['type'] ?? '') === 'html') {
                $add((array) ($section['props'] ?? []));
            }
        }
        // Pieces are joined into one style tag, so escape "<" in the joined text: no box can
        // close the tag or start markup together with another box. "\3C " is "<" in CSS.
        return ['css' => str_replace('<', '\\3C ', implode("\n", $css)), 'js' => $js];
    }

    /**
     * One script tag per block, so an error in one does not stop the others.
     *
     * @param list<string> $scripts
     */
    public static function script_tags(array $scripts): string {
        $html = '';
        foreach ($scripts as $script) {
            // A closing tag inside the code would end the script early.
            $html .= '<script>' . str_ireplace('</script', '<\/script', $script) . '</script>';
        }
        return $html;
    }

    public static function seo_tags(array $payload): array {
        $seo = is_array($payload['seo'] ?? null) ? $payload['seo'] : [];
        $title = (string) ($seo['title'] ?? '');
        if ($title === '') {
            $title = (string) ($payload['title'] ?? '');
        }
        $description = (string) ($seo['description'] ?? '');
        if ($description === '') {
            foreach (($payload['sections'] ?? []) as $section) {
                if (($section['type'] ?? '') === 'hero' && !empty($section['props']['subtitle'])) {
                    $description = (string) $section['props']['subtitle'];
                    break;
                }
            }
        }
        if ($description === '') {
            $description = (string) ($payload['offer']['productName'] ?? '');
        }
        $image = (string) ($seo['imageUrl'] ?? '');
        if ($image === '') {
            $image = (string) ($payload['offer']['imageUrl'] ?? '');
        }
        $values = self::token_values($payload, ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en');
        $title = self::plain_text($title, $values);
        $description = self::plain_text($description, $values);
        $url = !empty($payload['link']) ? (string) $payload['link'] : '';
        $html = '';
        if ($description !== '') {
            $html .= '<meta name="description" content="' . esc_attr($description) . '">';
            $html .= '<meta property="og:description" content="' . esc_attr($description) . '">';
        }
        if ($title !== '') {
            $html .= '<meta property="og:title" content="' . esc_attr($title) . '">';
        }
        if ($image !== '') {
            $html .= '<meta property="og:image" content="' . esc_url($image) . '">';
        }
        if ($url !== '') {
            $html .= '<meta property="og:url" content="' . esc_url($url) . '">';
        }
        $html .= '<meta property="og:type" content="product">';
        $offer_price = (float) ($payload['offer']['price'] ?? 0);
        if ($offer_price > 0) {
            // Product price for Facebook and other link previews.
            $html .= '<meta property="product:price:amount" content="' . esc_attr(number_format($offer_price, 2, '.', '')) . '">';
            $html .= '<meta property="product:price:currency" content="BDT">';
        }
        $html .= Schema::tag(Schema::product($payload, $description, $url));
        $html .= Translation::head_links($payload);
        return [
            'title' => $title,
            'description' => $description,
            'imageUrl' => $image,
            'html' => $html,
        ];
    }

    public static function article(array $payload, bool $preview): string {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        self::$token_values = self::token_values($payload, $lang);
        $tokens = Tokens::merge(is_array($payload['tokens'] ?? null) ? $payload['tokens'] : null);
        $style = esc_attr(Tokens::declarations($tokens));
        $motion = ($payload['motion'] ?? 'simple') === 'lively' ? ' bpr-motion-lively' : '';
        $html = '<article class="bpr-landing' . $motion . '" lang="' . esc_attr($lang === 'bn' ? 'bn' : 'en') . '" style="' . $style . '">';
        $html .= Translation::switcher($payload, $preview);
        // After the order, a page may show only the confirmation, as a screen of its own.
        if (!$preview && ($payload['checkout']['thanks']['mode'] ?? 'same') !== 'same') {
            $done = self::thanks($payload);
            if ($done !== '') {
                return $html . '<section class="bpr-section bpr-order bpr-thanks-only" id="bpr-order">' . $done . '</section></article>';
            }
        }
        $has_form = false;
        $form_props = [];
        foreach ($payload['sections'] as $section) {
            if (!empty($section['hidden'])) {
                continue;
            }
            if (($section['type'] ?? '') === 'order_form') {
                $has_form = true;
                $form_props = is_array($section['props'] ?? null) ? $section['props'] : [];
            }
            $html .= self::section($section, $payload, $preview);
        }
        $offer_for_cta = is_array($payload['offer'] ?? null) ? $payload['offer'] : [];
        $cannot_order = isset($offer_for_cta['wc']) && empty($offer_for_cta['wc']['available']);
        if ($has_form && ($form_props['sticky'] ?? 'on') !== 'off' && !$cannot_order && self::thanks($payload) === '') {
            $offer = is_array($payload['offer'] ?? null) ? $payload['offer'] : [];
            // With several products there is no one price; the script shows what the buyer ticked.
            $sticky = Cart::is_multi($offer)
                ? Cart::total(self::default_picks($offer))
                : (float) ($offer['price'] ?? 0);
            $html .= '<div class="bpr-sticky-cta" role="complementary">'
                . '<div class="bpr-sticky-cta-price">' . esc_html($sticky > 0 || !Cart::is_multi($offer) ? self::money($sticky, $lang) : '') . '</div>'
                . '<a class="bpr-btn" href="#bpr-order">' . esc_html(($form_props['stickyLabel'] ?? '') !== '' ? (string) $form_props['stickyLabel'] : Catalog::line($lang, 'place_order')) . '</a>'
                . '</div>';
        }
        $html .= '</article>';
        return $html;
    }

    public static function script_config(array $payload, bool $preview): array {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $offer = $payload['offer'];
        return [
            'root' => esc_url_raw(rest_url('bepari/v1/')),
            'nonce' => \Bepari\Support\PublicNonce::create(),
            'nonceCreatedAt' => time(),
            'pageId' => (int) ($payload['id'] ?? 0),
            'geoUrl' => esc_url_raw(BEPARI_URL . 'data/bd-geo.json'),
            'lang' => $lang,
            'preview' => $preview,
            'price' => (float) $offer['price'],
            'shipping' => (float) ($offer['shippingDefault'] ?? $offer['shippingOutside'] ?? $offer['shipping'] ?? 0),
            'shippingDefault' => (float) ($offer['shippingDefault'] ?? $offer['shippingOutside'] ?? $offer['shipping'] ?? 0),
            'freeShippingOver' => (float) ($offer['freeShippingOver'] ?? 0),
            'proof' => self::proof_config($payload, $preview),
            'shippingInside' => (float) ($offer['shippingInside'] ?? $offer['shipping'] ?? 0),
            'shippingOutside' => (float) ($offer['shippingOutside'] ?? $offer['shipping'] ?? 0),
            'shippingZones' => is_array($offer['shippingZones'] ?? null) ? $offer['shippingZones'] : [],
            'shippingSource' => \Bepari\Shipping\WcRates::source($offer),
            'dhakaDistrictId' => '47',
            'productName' => (string) ($offer['productName'] ?? ''),
            // Ad-platform ids: this page's product, and each option's own.
            'contentId' => \Bepari\Analytics\ContentId::for_offer($offer, (int) ($payload['id'] ?? 0)),
            'contentIds' => (object) \Bepari\Analytics\ContentId::for_variations($offer, (int) ($payload['id'] ?? 0)),
            'variationId' => (int) ($offer['variationId'] ?? 0),
            'variations' => is_array($offer['wc']['variations'] ?? null) ? $offer['wc']['variations'] : [],
            'stockHint' => [
                'enabled' => !empty($offer['stockHint']) && WcProduct::is_wc_offer($offer),
                'max' => (int) ($offer['stockHintMax'] ?? 10),
            ],
            'tiers' => is_array($offer['tiers'] ?? null) ? $offer['tiers'] : [],
            'maxQty' => WcProduct::max_qty($offer) !== null ? max(1, min(10, (int) WcProduct::max_qty($offer))) : 10,
            'bumps' => is_array($offer['bumps'] ?? null) ? $offer['bumps'] : [],
            'multi' => Cart::is_multi($offer),
            // An advance by bKash or Nagad on cash on delivery, when the page takes one.
            'advance' => \Bepari\Orders\Advance::config(is_array($payload['checkout'] ?? null) ? $payload['checkout'] : [], $lang),
            'prepaid' => \Bepari\Orders\Prepaid::clean(is_array($payload['checkout'] ?? null) ? ($payload['checkout']['prepaid'] ?? []) : []),
            'items' => self::script_items($offer, (int) ($payload['id'] ?? 0)),
            'areas' => Cart::areas($offer, $lang),
            'variant' => (string) ($payload['variant'] ?? 'a'),
            'otpMode' => (string) (Options::settings()['sms']['otp_mode'] ?? 'risk'),
            'otpReady' => \Bepari\Notify\Otp::ready(),
            'pixels' => [
                'meta' => (string) (Options::settings()['pixels']['meta'] ?? ''),
                'ga4' => (string) (Options::settings()['pixels']['ga4'] ?? ''),
                'tiktok' => (string) (Options::settings()['pixels']['tiktok'] ?? ''),
            ],
            'purchase' => self::purchase_payload($payload),
            'whatsapp' => (string) (Options::settings()['whatsapp'] ?? ''),
            'strings' => [
                'placing' => Catalog::line($lang, 'placing'),
                'thankYou' => Catalog::line($lang, 'thank_you'),
                'thankYouText' => Catalog::line($lang, 'thank_you_text'),
                'thankYouCall' => Catalog::line($lang, 'thank_you_call'),
                'orderNumber' => Catalog::line($lang, 'order_number'),
                'previewOnly' => Catalog::line($lang, 'preview_only'),
                'free' => Catalog::line($lang, 'free'),
                'days' => Catalog::line($lang, 'days'),
                'hours' => Catalog::line($lang, 'hours'),
                'minutes' => Catalog::line($lang, 'minutes'),
                'seconds' => Catalog::line($lang, 'seconds'),
                'otpRequired' => Catalog::line($lang, 'otp_required'),
                'otpLabel' => Catalog::line($lang, 'otp_label'),
                'otpSend' => Catalog::line($lang, 'otp_send'),
                'otpSent' => Catalog::line($lang, 'otp_sent'),
                'otpResend' => Catalog::line($lang, 'otp_resend'),
                'bumpAdd' => Catalog::line($lang, 'bump_add'),
                'chooseProduct' => Catalog::line($lang, 'choose_product'),
                'advanceTitle' => Catalog::line($lang, 'advance_title'),
                'soldOut' => Catalog::line($lang, 'sold_out'),
                'couponApplied' => Catalog::line($lang, 'coupon_applied'),
                'stockLeft' => Catalog::line($lang, 'stock_left'),
                'noDelivery' => Catalog::line($lang, 'no_delivery'),
                'tierLabel' => Catalog::line($lang, 'tier_label'),
                'bundleSave' => Catalog::line($lang, 'bundle_save'),
                'outOfStock' => Catalog::line($lang, 'out_of_stock'),
                'couponInvalid' => Catalog::line($lang, 'coupon_invalid'),
                'invalidPhone' => Catalog::line($lang, 'invalid_phone'),
                'copy' => Catalog::line($lang, 'copy'),
                'copied' => Catalog::line($lang, 'copied'),
                'orderCta' => Catalog::line($lang, 'place_order'),
                'howToPay' => Catalog::line($lang, 'how_to_pay'),
                'whatsapp' => Catalog::line($lang, 'whatsapp_us'),
                'freeShipMore' => Catalog::line($lang, 'free_ship_more'),
                'proofOrdered' => Catalog::line($lang, 'proof_ordered'),
                'proofOrderedNoPlace' => Catalog::line($lang, 'proof_ordered_noplace'),
                'proofNow' => Catalog::line($lang, 'proof_now'),
                'proofMin' => Catalog::line($lang, 'proof_min'),
                'proofHour' => Catalog::line($lang, 'proof_hour'),
                'proofDay' => Catalog::line($lang, 'proof_day'),
                'proofClose' => Catalog::line($lang, 'proof_close'),
                'freeShipDone' => Catalog::line($lang, 'free_ship_done'),
            ],
        ];
    }

    private static function proof_note(string $lang): string {
        $text = $lang === 'bn'
            ? 'সোশ্যাল প্রুফ পপআপ চালু আছে (শুধু লাইভ পেইজে দেখাবে)'
            : 'Social proof popup is on (shows on the live page only)';
        return '<div class="bpr-proof-note">' . esc_html($text) . '</div>';
    }

    /** Settings for the "someone just ordered" popup, or null when the page has no (visible) proof section. */
    private static function proof_config(array $payload, bool $preview): ?array {
        if ($preview) {
            return null;
        }
        foreach ($payload['sections'] ?? [] as $section) {
            if ($section['type'] === 'proof' && empty($section['hidden'])) {
                return ['delay' => (int) $section['props']['delay'], 'gap' => (int) $section['props']['gap'], 'min' => (int) $section['props']['min']];
            }
        }
        return null;
    }

    private static function section(array $section, array $payload, bool $preview): string {
        $type = $section['type'];
        $props = $section['props'];
        $html = match ($type) {
            'hero' => self::hero($props, $payload, $preview),
            'benefits' => self::benefits($props, $preview),
            'product' => self::product($props, $payload, $preview),
            'countdown' => self::countdown($props, $payload, $preview),
            'reviews' => self::reviews($props, $preview, (string) ($payload['language'] ?? 'en')),
            'faq' => self::faq($props, $preview),
            'tabs' => self::tabs($props, $preview),
            'guarantee' => self::guarantee($props, $preview),
            'order_form' => self::order_form($props, $payload, $preview),
            'gallery' => self::gallery($props, $preview),
            'video' => self::video($props, $preview),
            'steps' => self::steps($props, $preview),
            'timeline' => self::timeline($props, $preview),
            'before_after' => self::before_after($props, $payload, $preview),
            'video_review' => self::video_review($props, $preview),
            'call_button' => self::call_button($props, $payload, $preview),
            'compare' => self::compare($props, $preview),
            'whatsapp' => self::whatsapp($props, $payload),
            'trust' => self::trust($props, $payload, $preview),
            // Live pages show the popup from script; the editor shows where it is switched on.
            'proof' => $preview ? self::proof_note((string) ($payload['language'] ?? 'en')) : '',
            'bundles' => self::bundles($props, $payload, $preview),
            'shared' => self::shared($props, $payload, $preview),
            'table' => self::table($props, $preview),
            'text' => self::rich_text($props, $preview),
            'columns' => self::columns($props, $preview),
            'shortcode' => ($props['code'] ?? '') !== ''
                ? '<section class="bpr-section bpr-shortcode-section">' . self::run_shortcode((string) $props['code']) . '</section>'
                : '',
            'html' => ($props['html'] ?? '') !== ''
                ? '<section class="bpr-section bpr-html"><div class="bpr-html-inner">' . Sanitizer::clean_html((string) $props['html']) . '</div></section>'
                : '',
            default => '',
        };
        $html = self::apply_style($html, is_array($section['style'] ?? null) ? $section['style'] : []);
        $html = self::apply_when($html, is_array($section['style'] ?? null) ? $section['style'] : [], $payload, $preview);
        $html = self::apply_anchor($html, $section);
        if ($preview && $html !== '') {
            $html = preg_replace('/^<([a-z0-9]+)/i', '<$1 data-bpr-section="' . esc_attr((string) ($section['id'] ?? '')) . '"', $html, 1) ?? $html;
        } elseif ($html !== '' && $type !== 'order_form' && ($section['id'] ?? '') !== '') {
            // Live pages mark each section so the script can report how far visitors scroll.
            $html = preg_replace('/^<([a-z0-9]+)/i', '<$1 data-bpr-sec="' . esc_attr((string) $section['id']) . '"', $html, 1) ?? $html;
        }
        return $html;
    }

    /** The owner's own id and classes on the section, for links (#offer) and their CSS. */
    private static function apply_anchor(string $html, array $section): string {
        if ($html === '' || !preg_match('/^<[a-z0-9]+\b[^>]*>/i', $html, $match)) {
            return $html;
        }
        $tag = $match[0];
        $rest = substr($html, strlen($tag));
        $class = Sanitizer::classes($section['className'] ?? '');
        if ($class !== '') {
            $tag = preg_match('/\sclass="/', $tag)
                ? (string) preg_replace('/(\sclass="[^"]*)"/', '$1 ' . esc_attr($class) . '"', $tag, 1)
                : (string) preg_replace('/^<([a-z0-9]+)/i', '<$1 class="' . esc_attr($class) . '"', $tag, 1);
        }
        $anchor = Sanitizer::anchor($section['anchor'] ?? '');
        if ($anchor !== '' && !preg_match('/\sid="/', $tag)) {
            $tag = (string) preg_replace('/^<([a-z0-9]+)/i', '<$1 id="' . esc_attr($anchor) . '"', $tag, 1);
        }
        return $tag . $rest;
    }

    /**
     * "Show when": the section starts hidden when its condition is false now, and
     * carries the condition so the page script checks it again with the live price,
     * stock and the visitor's clock (the HTML may come from a page cache).
     * The editor preview always shows it, marked.
     */
    private static function apply_when(string $html, array $style, array $payload, bool $preview): string {
        $when = sanitize_key((string) ($style['when'] ?? 'always'));
        if ($html === '' || !in_array($when, Sanitizer::WHENS, true) || $when === 'always') {
            return $html;
        }
        $attrs = ' data-bpr-when="' . esc_attr($when) . '"';
        $from = $when === 'dates' ? self::stamp((string) ($style['from'] ?? '')) : 0;
        $to = $when === 'dates' ? self::stamp((string) ($style['to'] ?? '')) : 0;
        if ($from > 0) {
            $attrs .= ' data-bpr-from="' . $from . '"';
        }
        if ($to > 0) {
            $attrs .= ' data-bpr-to="' . $to . '"';
        }
        if ($preview) {
            $attrs .= ' data-bpr-when-preview=""';
        } elseif (!self::when_now($when, $from, $to, $payload)) {
            $attrs .= ' hidden';
        }
        return preg_replace('/^<([a-z0-9]+)/i', '<$1' . $attrs, $html, 1) ?? $html;
    }

    private static function stamp(string $local): int {
        if ($local === '') {
            return 0;
        }
        $date = date_create_immutable(str_replace('T', ' ', $local), wp_timezone());
        return $date ? $date->getTimestamp() : 0;
    }

    public static function when_now(string $when, int $from, int $to, array $payload): bool {
        $offer = is_array($payload['offer'] ?? null) ? $payload['offer'] : [];
        $price = (float) ($offer['price'] ?? 0);
        $on_sale = (float) ($offer['compareAt'] ?? 0) > $price && $price > 0;
        $wc = $offer['wc'] ?? null;
        $available = !is_array($wc) || !empty($wc['available']);
        $now = time();
        return match ($when) {
            'sale' => $on_sale,
            'not_sale' => !$on_sale,
            'in_stock' => $available,
            'sold_out' => !$available,
            'dates' => ($from === 0 || $now >= $from) && ($to === 0 || $now < $to),
            default => true,
        };
    }

    /** Adds layout/background/spacing classes to the section's root element. */
    private static function apply_style(string $html, array $style): string {
        if ($html === '') {
            return $html;
        }
        $classes = [];
        $layout = sanitize_key((string) ($style['layout'] ?? ''));
        if ($layout !== '') {
            $classes[] = 'bpr-layout-' . $layout;
        }
        $bg = sanitize_key((string) ($style['bg'] ?? 'none'));
        if ($bg !== '' && $bg !== 'none') {
            $classes[] = 'bpr-has-band';
            $classes[] = 'bpr-bg-' . $bg;
        }
        $space = sanitize_key((string) ($style['space'] ?? 'normal'));
        if ($space !== '' && $space !== 'normal') {
            $classes[] = 'bpr-space-' . $space;
        }
        $show = sanitize_key((string) ($style['show'] ?? 'all'));
        if ($show === 'mobile' || $show === 'desktop') {
            $classes[] = 'bpr-only-' . $show;
        }
        foreach (['size' => 'md', 'width' => 'normal', 'ratio' => 'auto', 'fit' => 'cover', 'round' => 'md'] as $key => $default) {
            $value = sanitize_key((string) ($style[$key] ?? $default));
            if ($value !== '' && $value !== $default) {
                $classes[] = 'bpr-' . $key . '-' . $value;
            }
        }
        $align = sanitize_key((string) ($style['align'] ?? ''));
        if (in_array($align, Sanitizer::ALIGNS, true)) {
            $classes[] = 'bpr-align-' . $align;
        }
        // Custom padding and margin (whole px) go on the section itself, so they beat the presets.
        $css = '';
        foreach (['pt' => 'padding-top', 'pr' => 'padding-right', 'pb' => 'padding-bottom', 'pl' => 'padding-left', 'mt' => 'margin-top', 'mr' => 'margin-right', 'mb' => 'margin-bottom', 'ml' => 'margin-left'] as $key => $property) {
            $value = $style[$key] ?? '';
            if ($value !== '' && is_numeric($value)) {
                $css .= $property . ':' . (int) $value . 'px;';
            }
        }
        if ($classes === [] && $css === '') {
            return $html;
        }
        if ($css !== '') {
            $styled = preg_replace('/^(<[a-z0-9]+\b[^>]*?\bstyle=")/i', '${1}' . $css, $html, 1, $had);
            $html = $had > 0 ? (string) $styled : (string) preg_replace('/^<([a-z0-9]+)/i', '<$1 style="' . $css . '"', $html, 1);
        }
        if ($classes === []) {
            return $html;
        }
        $add = esc_attr(implode(' ', $classes));
        $out = preg_replace('/^(<[a-z0-9]+\b[^>]*?\bclass=")([^"]*)(")/i', '${1}${2} ' . $add . '${3}', $html, 1, $count);
        if ($count === 0) {
            $out = preg_replace('/^<([a-z0-9]+)/i', '<$1 class="' . $add . '"', $html, 1);
        }
        return $out ?? $html;
    }

    private static function hero(array $props, array $payload = [], bool $preview = false): string {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $offer = is_array($payload['offer'] ?? null) ? $payload['offer'] : [];
        $media = self::image((string) ($props['imageUrl'] ?: ($offer['imageUrl'] ?? '')), $props['title'] ?? '', true);
        $price = (float) ($offer['price'] ?? 0);
        $compare = (float) ($offer['compareAt'] ?? 0);
        $price_block = '';
        if ($price > 0 && !Cart::is_multi($offer)) {
            $save = $compare > $price ? ($compare - $price) : 0;
            $price_block = '<div class="bpr-price-block">'
                . '<strong class="bpr-price-now">' . esc_html(self::money($price, $lang)) . '</strong>'
                . ($compare > $price ? '<s class="bpr-price-was">' . esc_html(self::money($compare, $lang)) . '</s>' : '')
                . ($save > 0 ? '<span class="bpr-save-badge">' . esc_html(Catalog::line($lang, 'you_save') . ' ' . self::money($save, $lang)) . '</span>' : '')
                . '</div>';
        }
        $trust = '<ul class="bpr-trust-row" aria-label="trust">'
            . '<li>' . esc_html(Catalog::line($lang, 'trust_cod')) . '</li>'
            . '<li>' . esc_html(Catalog::line($lang, 'trust_delivery')) . '</li>'
            . '<li>' . esc_html(Catalog::line($lang, 'trust_secure')) . '</li>'
            . '</ul>';
        $cta = $props['buttonLabel'] !== ''
            ? self::editable('a', 'buttonLabel', $props['buttonLabel'], 'bpr-btn', $preview, ['href' => '#bpr-order'])
            : '<a class="bpr-btn" href="#bpr-order">' . esc_html(Catalog::line($lang, 'place_order')) . '</a>';
        $thumbs = self::thumbs($offer, $lang);
        $rating = self::rating_line($offer, $lang);
        return '<header class="bpr-hero">'
            . '<div class="bpr-hero-media">' . $media . $thumbs . '</div>'
            . '<div class="bpr-hero-copy">'
            . ($props['eyebrow'] !== '' ? self::editable('p', 'eyebrow', $props['eyebrow'], 'bpr-eyebrow', $preview) : '')
            . self::editable('h1', 'title', $props['title'], '', $preview)
            . ($props['subtitle'] !== '' ? self::editable('p', 'subtitle', $props['subtitle'], 'bpr-lead', $preview) : '')
            . $price_block
            . $rating
            . $cta
            . $trust
            . '</div></header>';
    }

    private static function benefits(array $props, bool $preview = false): string {
        $items = '';
        foreach ($props['items'] as $index => $item) {
            $items .= '<li class="bpr-benefit-card">'
                . '<span class="bpr-benefit-icon" aria-hidden="true">✓</span>'
                . '<div>'
                . self::editable('h3', 'items.' . $index . '.title', $item['title'], '', $preview)
                . self::editable('p', 'items.' . $index . '.text', $item['text'], '', $preview)
                . '</div></li>';
        }
        return '<section class="bpr-section">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<ul class="bpr-benefits">' . $items . '</ul></section>';
    }

    private static function product(array $props, array $payload, bool $preview = false): string {
        $lang = $payload['language'];
        $offer = $payload['offer'];
        $bullets = '';
        foreach ($props['bullets'] as $index => $bullet) {
            $bullets .= self::editable('li', 'bullets.' . $index, $bullet, '', $preview);
        }
        $price = (float) $offer['price'];
        $compare = (float) $offer['compareAt'];
        $img = $props['imageUrl'] ?: ($offer['imageUrl'] ?? '');
        $gallery = '<div class="bpr-gallery">' . self::image($img, $props['title'], false) . '</div>';
        $price_html = Cart::is_multi($offer) ? '' : '<div class="bpr-price-block">'
            . '<strong class="bpr-price-now">' . esc_html(self::money($price, $lang)) . '</strong>'
            . ($compare > $price ? '<s class="bpr-price-was">' . esc_html(Catalog::line($lang, 'was') . ' ' . self::money($compare, $lang)) . '</s>' : '')
            . '</div>';
        return '<section class="bpr-section bpr-product">'
            . $gallery
            . '<div>' . self::editable('h2', 'title', $props['title'], '', $preview)
            . $price_html
            . self::editable('p', 'text', $props['text'], '', $preview)
            . ($bullets !== '' ? '<ul class="bpr-bullets">' . $bullets . '</ul>' : '')
            . '</div></section>';
    }

    private static function countdown(array $props, array $payload, bool $preview = false): string {
        $lang = $payload['language'];
        // A store product on sale follows its sale end date unless a time is set by hand.
        $ends_at = (string) $props['endsAt'];
        if ($ends_at === '') {
            $sale_end = (string) ($payload['offer']['wc']['saleEndsAt'] ?? '');
            if ($sale_end !== '' && strtotime($sale_end) > time()) {
                $ends_at = $sale_end;
            }
        }
        if ($ends_at === '') {
            return '';
        }
        $props['endsAt'] = $ends_at;
        $units = '';
        foreach (['days', 'hours', 'minutes', 'seconds'] as $unit) {
            $units .= '<div><strong data-unit="' . esc_attr($unit) . '">00</strong><span>' . esc_html(Catalog::line($lang, $unit)) . '</span></div>';
        }
        $count = '<div class="bpr-count" data-ends="' . esc_attr($props['endsAt']) . '">' . $units . '</div>';
        return '<section class="bpr-section bpr-countdown" data-countdown-block>'
            . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<p>' . esc_html(Catalog::line($lang, 'offer_ends')) . '</p>'
            . $count
            . '</section>'
            . '<div class="bpr-countdown-bar" data-countdown-bar hidden>'
            . '<span>' . esc_html($props['title'] !== '' ? $props['title'] : Catalog::line($lang, 'offer_ends')) . '</span>'
            . '<div class="bpr-count" data-ends="' . esc_attr($props['endsAt']) . '">' . $units . '</div>'
            . '</div>';
    }

    private static function reviews(array $props, bool $preview = false, string $lang = 'en'): string {
        $items = '';
        foreach ($props['items'] as $index => $item) {
            $stars = str_repeat('★', max(0, min(5, (int) $item['rating'])));
            $photo = !empty($item['imageUrl']) ? self::image((string) $item['imageUrl'], (string) $item['name'], false) : '';
            $items .= '<blockquote class="bpr-review-card">'
                . $photo
                . '<div class="bpr-stars" aria-hidden="true">' . esc_html($stars) . '</div>'
                . self::editable('p', 'items.' . $index . '.text', $item['text'], '', $preview)
                . '<footer>'
                . self::editable('span', 'items.' . $index . '.name', $item['name'], '', $preview)
                . (!empty($item['verified']) ? ' <span class="bpr-verified">' . esc_html(Catalog::line($lang, 'verified_buyer')) . '</span>' : '')
                . '</footer></blockquote>';
        }
        return '<section class="bpr-section">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<div class="bpr-reviews">' . $items . '</div></section>';
    }

    private static function faq(array $props, bool $preview = false): string {
        $items = '';
        foreach ($props['items'] as $index => $item) {
            $id = 'bpr-faq-' . $index;
            $items .= '<div class="bpr-faq-item">'
                . '<button type="button" id="' . esc_attr($id) . '-btn" aria-expanded="false" aria-controls="' . esc_attr($id) . '" data-bpr-prop="items.' . esc_attr((string) $index) . '.q">'
                . self::text($item['q'])
                . '</button><div id="' . esc_attr($id) . '" role="region" aria-labelledby="' . esc_attr($id) . '-btn" hidden>'
                . self::editable('p', 'items.' . $index . '.a', $item['a'], '', $preview)
                . '</div></div>';
        }
        return '<section class="bpr-section">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<div class="bpr-faq bpr-faq-one">' . $items . '</div></section>';
    }

    /** Tabs: a row of buttons, one panel shown at a time (the page script switches them). */
    private static function tabs(array $props, bool $preview): string {
        $buttons = '';
        $panels = '';
        // Unique per drawn section, so a copied section's buttons switch its own panels.
        $base = wp_unique_id('bpr-tabs-');
        foreach ($props['items'] as $index => $item) {
            $id = $base . '-' . $index;
            $on = $index === 0;
            $buttons .= '<button type="button" role="tab" id="' . esc_attr($id) . '-btn" aria-controls="' . esc_attr($id) . '" aria-selected="' . ($on ? 'true' : 'false') . '"' . ($on ? '' : ' tabindex="-1"') . '>' . esc_html($item['title'] !== '' ? $item['title'] : (string) ($index + 1)) . '</button>';
            $panels .= '<div role="tabpanel" id="' . esc_attr($id) . '" aria-labelledby="' . esc_attr($id) . '-btn"' . ($on ? '' : ' hidden') . '>'
                . wpautop(esc_html($item['text'])) . '</div>';
        }
        if ($buttons === '') {
            return '';
        }
        return '<section class="bpr-section">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<div class="bpr-tabs"><div class="bpr-tab-list" role="tablist">' . $buttons . '</div>' . $panels . '</div></section>';
    }

    private static function gallery(array $props, bool $preview): string {
        $figures = '';
        foreach ($props['images'] as $image) {
            $alt = $image['alt'] !== '' ? $image['alt'] : $props['title'];
            $figures .= '<figure class="bpr-photo">' . self::image($image['url'], $alt, false) . '</figure>';
        }
        if ($figures === '' && !$preview) {
            return '';
        }
        return '<section class="bpr-section bpr-photos">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<div class="bpr-photo-track">' . $figures . '</div></section>';
    }

    /** @return array{0:string,1:string,2:string}|null Provider, video id and optional Vimeo privacy hash. */
    private static function video_embed(string $url): ?array {
        $parts = wp_parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = preg_replace('/^(www|m)\./', '', $host) ?? '';
        $path = (string) ($parts['path'] ?? '');
        if ($host === 'youtu.be') {
            $id = trim($path, '/');
        } elseif ($host === 'youtube.com' || $host === 'youtube-nocookie.com') {
            $id = '';
            if ($path === '/watch') {
                parse_str((string) ($parts['query'] ?? ''), $query);
                $id = (string) ($query['v'] ?? '');
            } elseif (preg_match('#^/(?:embed|shorts|live)/([\w-]{6,20})#', $path, $m)) {
                $id = $m[1];
            }
        } elseif ($host === 'vimeo.com' || $host === 'player.vimeo.com') {
            if (!preg_match('#/(\d{6,12})(?:/([0-9a-f]{6,20}))?(?:/|$)#', $path, $m)) {
                return null;
            }
            $hash = $m[2] ?? '';
            if ($hash === '') {
                parse_str((string) ($parts['query'] ?? ''), $query);
                $hash = (string) ($query['h'] ?? '');
            }
            return ['vimeo', $m[1], preg_match('/^[0-9a-f]{6,20}$/', $hash) ? $hash : ''];
        } else {
            return null;
        }
        return preg_match('/^[\w-]{6,20}$/', $id) ? ['youtube', $id, ''] : null;
    }

    private static function video(array $props, bool $preview): string {
        $embed = $props['url'] !== '' ? self::video_embed($props['url']) : null;
        if ($embed === null && !$preview) {
            return '';
        }
        $title = self::editable('h2', 'title', $props['title'], '', $preview);
        if ($embed === null) {
            return '<section class="bpr-section bpr-video">' . $title . '<div class="bpr-video-frame bpr-video-empty">▶</div></section>';
        }
        $caption = $props['caption'] !== '' ? self::editable('p', 'caption', $props['caption'], 'bpr-video-caption', $preview) : '';
        return '<section class="bpr-section bpr-video">' . $title
            . self::video_frame($embed, $props['title'] !== '' ? $props['title'] : 'Play video')
            . $caption . '</section>';
    }

    /** The click-to-play frame (the page script swaps in the player). @param array{0:string,1:string,2:string} $embed */
    private static function video_frame(array $embed, string $label): string {
        [$kind, $id, $hash] = $embed;
        $thumb = $kind === 'youtube'
            ? '<img src="' . esc_url('https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg') . '" alt="" loading="lazy" decoding="async" width="480" height="360">'
            : '';
        return '<div class="bpr-video-frame" data-bpr-video="' . esc_attr($kind) . '" data-id="' . esc_attr($id) . '"' . ($hash !== '' ? ' data-hash="' . esc_attr($hash) . '"' : '') . '>'
            . '<button type="button" class="bpr-video-play" aria-label="' . esc_attr($label) . '">'
            . $thumb . '<span class="bpr-video-icon" aria-hidden="true">▶</span></button></div>';
    }

    private static function steps(array $props, bool $preview): string {
        $items = '';
        foreach ($props['items'] as $index => $item) {
            $items .= '<li class="bpr-step"><span class="bpr-step-num" aria-hidden="true"></span><div>'
                . self::editable('h3', 'items.' . $index . '.title', $item['title'], '', $preview)
                . self::editable('p', 'items.' . $index . '.text', $item['text'], '', $preview)
                . '</div></li>';
        }
        return '<section class="bpr-section bpr-steps-section">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<ol class="bpr-steps">' . $items . '</ol></section>';
    }

    /** Delivery timeline: milestones in a row on wide screens, a column on phones. */
    private static function timeline(array $props, bool $preview): string {
        $items = '';
        foreach ($props['items'] as $index => $item) {
            $items .= '<li><span class="bpr-tl-dot" aria-hidden="true"></span><div>'
                . self::editable('h3', 'items.' . $index . '.title', $item['title'], '', $preview)
                . self::editable('p', 'items.' . $index . '.text', $item['text'], '', $preview)
                . '</div></li>';
        }
        if ($items === '' && !$preview) {
            return '';
        }
        return '<section class="bpr-section bpr-timeline-section">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<ol class="bpr-timeline">' . $items . '</ol></section>';
    }

    /** Before and after photos with a slider; the script moves the divider, without it both halves show. */
    private static function before_after(array $props, array $payload, bool $preview): string {
        if (($props['beforeUrl'] === '' || $props['afterUrl'] === '') && !$preview) {
            return '';
        }
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $before = $props['beforeLabel'] !== '' ? $props['beforeLabel'] : Catalog::line($lang, 'ba_before');
        $after = $props['afterLabel'] !== '' ? $props['afterLabel'] : Catalog::line($lang, 'ba_after');
        $title = self::editable('h2', 'title', $props['title'], '', $preview);
        if ($props['beforeUrl'] === '' || $props['afterUrl'] === '') {
            return '<section class="bpr-section bpr-ba">' . $title . '<div class="bpr-ba-frame bpr-ba-empty">⇆</div></section>';
        }
        $caption = $props['caption'] !== '' ? self::editable('p', 'caption', $props['caption'], 'bpr-ba-caption', $preview) : '';
        return '<section class="bpr-section bpr-ba">' . $title
            . '<div class="bpr-ba-frame" data-bpr-ba style="--bpr-ba:50%">'
            . self::image($props['afterUrl'], $after)
            . '<div class="bpr-ba-top">' . self::image($props['beforeUrl'], $before) . '</div>'
            . '<span class="bpr-ba-tag bpr-ba-tag-before">' . esc_html($before) . '</span>'
            . '<span class="bpr-ba-tag bpr-ba-tag-after">' . esc_html($after) . '</span>'
            . '<span class="bpr-ba-handle" aria-hidden="true"></span>'
            . '<input type="range" min="0" max="100" value="50" aria-label="' . esc_attr($before . ' / ' . $after) . '">'
            . '</div>' . $caption . '</section>';
    }

    /** Customer video reviews: each card plays like the single video section. */
    private static function video_review(array $props, bool $preview): string {
        $cards = '';
        foreach ($props['items'] as $index => $item) {
            $embed = $item['url'] !== '' ? self::video_embed($item['url']) : null;
            if ($embed === null) {
                if (!$preview) {
                    continue;
                }
                $frame = '<div class="bpr-video-frame bpr-video-empty">▶</div>';
            } else {
                [$kind, $id, $hash] = $embed;
                $thumb = $kind === 'youtube'
                    ? '<img src="' . esc_url('https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg') . '" alt="" loading="lazy" decoding="async" width="480" height="360">'
                    : '';
                $frame = '<div class="bpr-video-frame" data-bpr-video="' . esc_attr($kind) . '" data-id="' . esc_attr($id) . '"' . ($hash !== '' ? ' data-hash="' . esc_attr($hash) . '"' : '') . '>'
                    . '<button type="button" class="bpr-video-play" aria-label="' . esc_attr($item['name'] !== '' ? $item['name'] : 'Play video') . '">'
                    . $thumb . '<span class="bpr-video-icon" aria-hidden="true">▶</span></button></div>';
            }
            $cards .= '<figure class="bpr-vr-card">' . $frame . '<figcaption>'
                . ($item['name'] !== '' ? self::editable('strong', 'items.' . $index . '.name', $item['name'], '', $preview) : '')
                . ($item['text'] !== '' ? self::editable('span', 'items.' . $index . '.text', $item['text'], '', $preview) : '')
                . '</figcaption></figure>';
        }
        if ($cards === '') {
            if (!$preview) {
                return '';
            }
            $cards = '<figure class="bpr-vr-card"><div class="bpr-video-frame bpr-video-empty">▶</div></figure>';
        }
        return '<section class="bpr-section bpr-vr">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<div class="bpr-vr-grid">' . $cards . '</div></section>';
    }

    /** Call and Messenger buttons. */
    private static function call_button(array $props, array $payload, bool $preview): string {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $phone = (string) $props['phone'];
        if (preg_match('/^01[0-9]{9}$/', $phone)) {
            $phone = '+88' . $phone;
        }
        $buttons = '';
        if ($phone !== '') {
            $label = $props['callLabel'] !== '' ? $props['callLabel'] : Catalog::line($lang, 'call_us');
            $buttons .= '<a class="bpr-btn bpr-call-btn" href="' . esc_url('tel:' . $phone) . '" data-bpr-contact="call">'
                . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/></svg>'
                . '<span>' . esc_html($label) . '</span><small>' . esc_html($phone) . '</small></a>';
        }
        if ($props['messenger'] !== '') {
            $label = $props['messengerLabel'] !== '' ? $props['messengerLabel'] : Catalog::line($lang, 'chat_messenger');
            $buttons .= '<a class="bpr-btn bpr-msgr-btn" href="' . esc_url('https://m.me/' . $props['messenger']) . '" target="_blank" rel="noopener" data-bpr-contact="messenger">'
                . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="currentColor"><path d="M12 2C6.5 2 2 6.2 2 11.4c0 2.9 1.4 5.5 3.6 7.2V22l3.3-1.8c.9.2 2 .4 3.1.4 5.5 0 10-4.2 10-9.4S17.5 2 12 2zm1 12.6-2.5-2.7-4.9 2.7 5.4-5.7 2.6 2.7 4.8-2.7z"/></svg>'
                . '<span>' . esc_html($label) . '</span></a>';
        }
        if ($buttons === '') {
            if (!$preview) {
                return '';
            }
            $buttons = '<p class="bpr-muted">' . esc_html(Catalog::line($lang, 'call_empty')) . '</p>';
        }
        return '<section class="bpr-section bpr-callbar">'
            . ($props['title'] !== '' ? self::editable('h2', 'title', $props['title'], '', $preview) : '')
            . '<div class="bpr-callbar-row">' . $buttons . '</div></section>';
    }

    private static function compare(array $props, bool $preview): string {
        $rows = '';
        foreach ($props['rows'] as $index => $row) {
            $cells = '';
            foreach (['us' => 'bpr-us', 'them' => 'bpr-them'] as $key => $class) {
                $value = $row[$key];
                $mark = $value === '✓' ? ' bpr-yes' : ($value === '✗' ? ' bpr-no' : '');
                $cells .= self::editable('td', 'rows.' . $index . '.' . $key, $value, $class . $mark, $preview);
            }
            $rows .= '<tr>' . self::editable('th', 'rows.' . $index . '.label', $row['label'], '', $preview, ['scope' => 'row']) . $cells . '</tr>';
        }
        $head = '<thead><tr><td></td>'
            . self::editable('th', 'usLabel', $props['usLabel'], 'bpr-us', $preview, ['scope' => 'col'])
            . self::editable('th', 'themLabel', $props['themLabel'], 'bpr-them', $preview, ['scope' => 'col'])
            . '</tr></thead>';
        return '<section class="bpr-section bpr-compare">' . self::editable('h2', 'title', $props['title'], '', $preview)
            . '<div class="bpr-compare-scroll"><table class="bpr-compare-table">' . $head . '<tbody>' . $rows . '</tbody></table></div></section>';
    }

    private static function whatsapp(array $props, array $payload): string {
        $number = (string) ($props['number'] ?? '');
        if ($number === '') {
            $number = preg_replace('/\D+/', '', (string) (Options::settings()['whatsapp'] ?? '')) ?? '';
        }
        if (preg_match('/^01\d{9}$/', $number)) {
            $number = '88' . $number;
        }
        if ($number === '') {
            return '';
        }
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $label = $props['label'] !== '' ? $props['label'] : Catalog::line($lang, 'whatsapp_us');
        $href = 'https://wa.me/' . $number . ($props['message'] !== '' ? '?text=' . rawurlencode($props['message']) : '');
        return '<a class="bpr-wa-float" href="' . esc_url($href) . '" target="_blank" rel="noopener" aria-label="' . esc_attr($label) . '">'
            . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12.04 2a9.9 9.9 0 0 0-8.43 15.1L2 22l5.05-1.32A9.9 9.9 0 1 0 12.04 2zm5.8 14.1c-.25.7-1.45 1.33-2 1.4-.52.07-1.17.1-1.89-.12-.43-.14-.98-.32-1.69-.63-2.97-1.28-4.9-4.27-5.05-4.47-.15-.2-1.2-1.6-1.2-3.05s.76-2.16 1.03-2.46c.27-.3.58-.37.78-.37h.56c.18 0 .43-.07.67.51.25.6.85 2.07.92 2.22.08.15.13.32.03.52-.1.2-.15.32-.3.5-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.05 1.13 1 2.09 1.31 2.39 1.46.3.15.47.13.65-.08.17-.2.74-.86.94-1.16.2-.3.4-.25.67-.15.27.1 1.72.81 2.02.96.3.15.5.22.57.35.08.12.08.72-.17 1.42z"/></svg>'
            . '<span>' . esc_html($label) . '</span></a>';
    }

    /** Inline icons for the trust badges (24px, drawn with the page's brand colour). */
    private const TRUST_ICONS = [
        'cod' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>',
        'ret' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
        'delivery' => '<path d="M1 6h13v10H1z"/><path d="M14 9h4l4 4v3h-8"/><circle cx="6" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
        'genuine' => '<path d="M12 2l2.9 6.3 6.9.8-5.1 4.7 1.4 6.8L12 17.3 5.9 20.6l1.4-6.8L2.2 9.1l6.9-.8z"/>',
        'secure' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'support' => '<path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="2" y="14" width="5" height="6" rx="2"/><rect x="17" y="14" width="5" height="6" rx="2"/>',
    ];

    private static function trust(array $props, array $payload, bool $preview = false): string {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $items = '';
        foreach ($props['badges'] as $badge) {
            $key = $badge['key'];
            $label = $badge['text'] !== '' ? $badge['text'] : Catalog::line($lang, 'trust_' . $key);
            $sub = $badge['text'] !== '' ? '' : '<small>' . esc_html(Catalog::line($lang, 'trust_' . $key . '_sub')) . '</small>';
            $items .= '<li><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
                . self::TRUST_ICONS[$key] . '</svg><span><strong>' . esc_html($label) . '</strong>' . $sub . '</span></li>';
        }
        if ($items === '') {
            return '';
        }
        return '<section class="bpr-assure">'
            . ($props['title'] !== '' ? self::editable('h2', 'title', $props['title'], '', $preview) : '')
            . '<ul>' . $items . '</ul></section>';
    }

    private static function guarantee(array $props, bool $preview = false): string {
        return '<section class="bpr-guarantee">'
            . '<div class="bpr-guarantee-badge" aria-hidden="true">✓</div>'
            . self::editable('h2', 'title', $props['title'], '', $preview)
            . self::editable('p', 'text', $props['text'], '', $preview)
            . '</section>';
    }

    private static function editable(string $tag, string $prop, string $value, string $class, bool $preview, array $attrs = []): string {
        $attr = '';
        foreach ($attrs as $key => $val) {
            $attr .= ' ' . $key . '="' . esc_attr((string) $val) . '"';
        }
        if ($class !== '') {
            $attr .= ' class="' . esc_attr($class) . '"';
        }
        $has_token = self::has_token($value);
        if ($preview && !$has_token) {
            $attr .= ' data-bpr-prop="' . esc_attr($prop) . '"';
        }
        return '<' . $tag . $attr . '>' . self::text($value) . '</' . $tag . '>';
    }

    /** @var array<string, string> Live values for {price}, {product} and the rest, for the page being drawn. */
    private static array $token_values = [];

    public const TOKENS = ['product', 'price', 'old_price', 'save', 'save_percent', 'stock', 'sale_ends'];

    /**
     * @return array<string, string>
     */
    public static function token_values(array $payload, string $lang): array {
        $offer = is_array($payload['offer'] ?? null) ? $payload['offer'] : [];
        $price = (float) ($offer['price'] ?? 0);
        $compare = (float) ($offer['compareAt'] ?? 0);
        $on_sale = $compare > $price && $price > 0;
        $wc = is_array($offer['wc'] ?? null) ? $offer['wc'] : [];
        $stock = $wc['stock'] ?? null;
        $sale_end = (string) ($wc['saleEndsAt'] ?? '');
        return [
            'product' => (string) ($offer['productName'] ?? ''),
            'price' => $price > 0 ? self::money($price, $lang) : '',
            'old_price' => $on_sale ? self::money($compare, $lang) : '',
            'save' => $on_sale ? self::money($compare - $price, $lang) : '',
            'save_percent' => $on_sale ? (string) round((1 - $price / $compare) * 100) . '%' : '',
            'stock' => $stock === null ? '' : (string) (int) $stock,
            'sale_ends' => $sale_end !== '' && strtotime($sale_end) ? (string) date_i18n('j F', (int) strtotime($sale_end)) : '',
        ];
    }

    private static function has_token(string $value): bool {
        return (bool) preg_match('/\{(' . implode('|', self::TOKENS) . ')\}/', $value);
    }

    /**
     * Escaped text with {price} and the others as live spans the browser can update.
     * Unknown {words} stay as written.
     */
    public static function text(string $value): string {
        if (!self::has_token($value)) {
            return esc_html($value);
        }
        $parts = preg_split('/(\{(?:' . implode('|', self::TOKENS) . ')\})/', $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];
        $out = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{(' . implode('|', self::TOKENS) . ')\}$/', $part, $m)) {
                $out .= '<span data-bpr-token="' . esc_attr($m[1]) . '">' . esc_html(self::$token_values[$m[1]] ?? '') . '</span>';
            } else {
                $out .= esc_html($part);
            }
        }
        return $out;
    }

    /**
     * The same, as plain text (titles, descriptions).
     */
    public static function plain_text(string $value, array $values): string {
        return (string) preg_replace_callback('/\{(' . implode('|', self::TOKENS) . ')\}/', static fn($m) => $values[$m[1]] ?? '', $value);
    }

    private static function order_form(array $props, array $payload, bool $preview): string {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $checkout = $payload['checkout'];
        $offer = $payload['offer'];
        $position = $checkout['summaryPosition'];
        $thanks = self::thanks($payload);
        if ($thanks !== '') {
            return '<section class="bpr-section bpr-order" id="bpr-order">' . $thanks . '</section>';
        }
        $notice = self::payment_notice($lang);

        $fields = '';
        $custom_by_id = array_column(is_array($checkout['customFields'] ?? null) ? $checkout['customFields'] : [], null, 'id');
        $order_keys = is_array($checkout['fieldOrder'] ?? null) ? $checkout['fieldOrder'] : Sanitizer::STANDARD_ORDER;
        foreach ($order_keys as $key) {
            if (isset($custom_by_id[$key])) {
                $fields .= self::custom_field($custom_by_id[$key]);
                continue;
            }
            // "area" is division, district and upazila, in that order.
            foreach ($key === 'area' ? ['division', 'district', 'upazila'] : [$key] as $part) {
                $field = $checkout['fields'][$part] ?? null;
                if (is_array($field) && !empty($field['enabled'])) {
                    $fields .= self::field($part, $field, $lang);
                }
            }
        }

        $methods = self::payment_methods($checkout, $lang);
        $badges = '';
        foreach ($checkout['trustBadges'] as $badge) {
            $badges .= '<li>' . esc_html(Catalog::line($lang, 'trust_' . $badge)) . '</li>';
        }

        $multi = Cart::is_multi($offer);
        $picks = $multi ? self::default_picks($offer) : [];
        $price = (float) $offer['price'];
        $shipping = (float) $offer['shipping'];
        $areas = Cart::areas($offer, $lang);
        $area_html = '';
        if ($areas !== []) {
            $shipping = $areas[0]['price'];
            foreach ($areas as $i => $area) {
                $area_html .= '<label class="bpr-area"><input type="radio" name="shipping_zone" value="' . esc_attr($area['id']) . '" data-price="' . esc_attr((string) $area['price']) . '"' . ($i === 0 ? ' checked' : '') . '>'
                    . '<span>' . esc_html($area['label']) . '</span>'
                    . '<em>' . esc_html(self::money($area['price'], $lang)) . '</em></label>';
            }
            $area_html = '<fieldset class="bpr-areas"><legend>' . esc_html(Catalog::line($lang, 'delivery_area')) . '</legend>' . $area_html . '</fieldset>';
            $fields .= $area_html;
        }
        $wc = is_array($offer['wc'] ?? null) ? $offer['wc'] : null;
        $sold_out = $wc !== null && empty($wc['available']);
        $button = $props['buttonLabel'] !== '' ? $props['buttonLabel'] : Catalog::line($lang, 'place_order');

        $bump_html = '';
        $bumps = is_array($offer['bumps'] ?? null) ? $offer['bumps'] : [];
        foreach ($bumps as $bump_index => $bump) {
            if (empty($bump['enabled']) || (float) ($bump['price'] ?? 0) <= 0) {
                continue;
            }
            $checked = !empty($bump['checkedDefault']) ? ' checked' : '';
            $bump_html .= '<label class="bpr-bump"><input type="checkbox" name="bump" form="bpr-order-form" value="1" data-bump-index="' . esc_attr((string) $bump_index) . '"' . $checked . '>'
                . '<span><strong>' . esc_html((string) ($bump['name'] ?: Catalog::line($lang, 'bump_add'))) . '</strong>'
                . '<em>+' . esc_html(self::money((float) $bump['price'], $lang)) . '</em></span></label>';
        }

        $otp_digits = '';
        for ($i = 0; $i < 6; $i++) {
            $otp_digits .= '<input class="bpr-otp-box" type="text" inputmode="numeric" maxlength="1" autocomplete="' . ($i === 0 ? 'one-time-code' : 'off') . '" aria-label="' . esc_attr(Catalog::line($lang, 'otp_label') . ' ' . ($i + 1)) . '">';
        }
        $otp = '<div class="bpr-otp" hidden>'
            . '<p class="bpr-otp-label">' . esc_html(Catalog::line($lang, 'otp_label')) . '</p>'
            . '<div class="bpr-otp-digits">' . $otp_digits . '</div>'
            . '<input type="hidden" name="otp_code" value="">'
            . '<button type="button" class="bpr-btn-ghost" data-otp-send>' . esc_html(Catalog::line($lang, 'otp_send')) . '</button>'
            . '</div>';

        $pay_part = $otp
            . '<fieldset class="bpr-payments"><legend>' . esc_html(Catalog::line($lang, 'payment')) . '</legend>' . $methods . '</fieldset>'
            . '<div class="bpr-trx" hidden>'
            . '<label>' . esc_html(Catalog::line($lang, 'trx'))
            . '<input name="trx_id" inputmode="text" autocomplete="off" maxlength="40"></label>'
            . '</div>'
            . self::advance_box($checkout, $lang)
            . '<div class="bpr-hp" aria-hidden="true"><label>Website<input name="company_website" tabindex="-1" autocomplete="off"></label></div>';
        $submit = '<p class="bpr-ship-hint" data-ship-hint data-text="' . esc_attr(Catalog::line($lang, 'ship_hint')) . '" data-free="' . esc_attr(Catalog::line($lang, 'ship_hint_free')) . '" hidden></p>'
            . '<button class="bpr-btn bpr-submit" type="submit"' . ($sold_out && !$preview ? ' disabled' : '') . '><span class="bpr-btn-label">' . esc_html($button) . '</span><span class="bpr-btn-spinner" aria-hidden="true"></span></button>'
            . ((string) ($checkout['assurance'] ?? '') !== '' ? '<p class="bpr-assurance">' . esc_html((string) $checkout['assurance']) . '</p>' : '');
        if (!empty($checkout['multiStep'])) {
            // Step 1: the buyer's details. Step 2: payment and the order button.
            $label = static fn(int $n, string $key): string => esc_html(sprintf(Catalog::line($lang, 'step_of'), $n, 2) . ' · ' . Catalog::line($lang, $key));
            $body = '<p class="bpr-step-count" aria-live="polite">'
                . '<span data-step-label="1">' . $label(1, 'step_details') . '</span>'
                . '<span data-step-label="2" hidden>' . $label(2, 'step_payment') . '</span>'
                . '</p>'
                . '<div class="bpr-step" data-step="1">' . $fields
                . '<button type="button" class="bpr-btn bpr-step-next" data-step-next' . ($sold_out && !$preview ? ' disabled' : '') . '>' . esc_html(Catalog::line($lang, 'step_next')) . '</button>'
                . '</div>'
                . '<div class="bpr-step" data-step="2" hidden>' . $pay_part . $submit
                . '<button type="button" class="bpr-btn-ghost bpr-step-back" data-step-back>' . esc_html(Catalog::line($lang, 'step_back')) . '</button>'
                . '</div>';
        } else {
            $body = $fields . $pay_part . $submit;
        }
        $form = '<form class="bpr-form' . (!empty($checkout['multiStep']) ? ' bpr-form-steps' : '') . '" id="bpr-order-form" data-preview="' . ($preview ? '1' : '0') . '" novalidate>'
            . '<h2>' . self::text($props['title']) . '</h2>'
            . $notice
            . $thanks
            . '<div class="bpr-form-error" hidden tabindex="-1"></div>'
            . $body
            . '</form>';

        $max_qty = WcProduct::max_qty($offer);
        $qty_max = $max_qty !== null ? max(1, min(10, $max_qty)) : 10;
        $variation_html = '';
        if ($wc !== null && !empty($wc['variations'])) {
            $options = '';
            foreach ($wc['variations'] as $variation) {
                $label = (string) $variation['label'] . ' · ' . self::money((float) $variation['price'], $lang);
                if (empty($variation['inStock'])) {
                    $label .= ' (' . Catalog::line($lang, 'sold_out') . ')';
                }
                $options .= '<option value="' . esc_attr((string) $variation['id']) . '"'
                    . selected((int) $variation['id'], (int) $offer['variationId'], false)
                    . (empty($variation['inStock']) ? ' disabled' : '') . '>'
                    . esc_html($label) . '</option>';
            }
            $variation_html = '<label class="bpr-variation">'
                . '<span>' . esc_html(Catalog::line($lang, 'choose_option')) . '</span>'
                . '<select name="variation_id" form="bpr-order-form" data-variation>' . $options . '</select></label>';
        }
        $unavailable_key = ($wc['reason'] ?? '') === 'out_of_stock' ? 'out_of_stock' : 'product_unavailable';
        $sold_out_html = $sold_out
            ? '<p class="bpr-form-error bpr-sold-out" role="alert">' . esc_html(Catalog::line($lang, $unavailable_key)) . '</p>'
            : '';

        if ($multi) {
            $variation_html = '';
        }

        $coupon_html = '';
        if (!empty($checkout['coupon']) && WcProduct::is_wc_offer($offer) && !$sold_out) {
            $coupon_html = '<div class="bpr-coupon">'
                . '<label for="bpr-coupon-code">' . esc_html(Catalog::line($lang, 'coupon_label')) . '</label>'
                . '<div class="bpr-coupon-row">'
                . '<input id="bpr-coupon-code" name="coupon_code" form="bpr-order-form" autocomplete="off" maxlength="64">'
                . '<button type="button" class="bpr-btn-ghost" data-coupon-apply>' . esc_html(Catalog::line($lang, 'coupon_apply')) . '</button>'
                . '</div>'
                . '<p class="bpr-coupon-msg" data-coupon-msg role="status" hidden></p>'
                . '</div>';
        }

        if ($multi) {
            // The ticked products, one line each; the script keeps the list in step.
            $subtotal = Cart::total($picks);
            $chosen = '<ul class="bpr-lines" data-lines>' . self::summary_lines($picks, $offer, $lang) . '</ul>' . $sold_out_html;
        } else {
            $subtotal = $price;
            $chosen = '<p class="bpr-summary-name">' . esc_html($offer['productName']) . '</p>'
                . self::stock_hint($offer, $lang)
                . $variation_html
                . $sold_out_html
                . '<div class="bpr-qty">'
                . '<span>' . esc_html(Catalog::line($lang, 'qty')) . '</span>'
                . '<div class="bpr-qty-stepper">'
                . '<button type="button" class="bpr-qty-btn" data-qty-dec aria-label="-">−</button>'
                . '<input name="qty" form="bpr-order-form" type="number" min="1" max="' . esc_attr((string) $qty_max) . '" value="1" inputmode="numeric">'
                . '<button type="button" class="bpr-qty-btn" data-qty-inc aria-label="+">+</button>'
                . '</div></div>';
        }
        $summary = '<aside class="bpr-summary"><h3>' . esc_html(Catalog::line($lang, 'summary')) . '</h3>'
            . $chosen
            . self::tiers_html($offer, $lang, $qty_max)
            . $bump_html
            . $coupon_html
            . ((float) ($offer['freeShippingOver'] ?? 0) > 0 ? '<div class="bpr-freeship" data-freeship><p></p><span class="bpr-freeship-bar"><i></i></span></div>' : '')
            . '<dl>'
            . '<div><dt>' . esc_html(Catalog::line($lang, 'subtotal')) . '</dt><dd data-subtotal>' . esc_html($subtotal > 0 ? self::money($subtotal, $lang) : '৳0') . '</dd></div>'
            . '<div><dt>' . esc_html(Catalog::line($lang, 'shipping')) . '</dt><dd data-shipping>' . esc_html(self::money($shipping, $lang)) . '</dd></div>'
            . '<div class="bpr-tier-row" data-tier-row hidden><dt>' . esc_html(Catalog::line($lang, 'tier_discount')) . '</dt><dd data-tier></dd></div>'
            . '<div class="bpr-discount-row" data-discount-row hidden><dt>' . esc_html(Catalog::line($lang, 'discount')) . '</dt><dd data-discount></dd></div>'
            . '<div class="bpr-prepaid-row" data-prepaid-row hidden><dt>' . esc_html(Catalog::line($lang, 'prepaid_row')) . '</dt><dd data-prepaid></dd></div>'
            . '<div class="bpr-total-row"><dt>' . esc_html(Catalog::line($lang, 'total')) . '</dt><dd data-total>' . esc_html(self::money($subtotal + $shipping, $lang)) . '</dd></div>'
            . '<div class="bpr-advance-row" data-advance-row hidden><dt>' . esc_html(Catalog::line($lang, 'advance_now')) . '</dt><dd data-advance-now></dd></div>'
            . '<div class="bpr-advance-row" data-advance-row hidden><dt>' . esc_html(Catalog::line($lang, 'advance_later')) . '</dt><dd data-advance-later></dd></div>'
            . '</dl>'
            . ($checkout['deliveryNote'] !== '' ? '<p class="bpr-note">' . esc_html($checkout['deliveryNote']) . '</p>' : '')
            . ($badges !== '' ? '<ul class="bpr-trust">' . $badges . '</ul>' : '')
            . '</aside>';

        return '<section class="bpr-section bpr-order bpr-order-' . esc_attr($position) . '" id="bpr-order">'
            . ($multi ? self::picker($offer, $lang) : '')
            . '<div class="bpr-order-layout">' . $form . $summary . '</div></section>';
    }

    /**
     * Where the buyer sends the advance: the wallet number to copy and a box for the
     * transaction id. Hidden until the page script finds that an advance applies.
     */
    private static function advance_box(array $checkout, string $lang): string {
        $config = \Bepari\Orders\Advance::config($checkout, $lang);
        if ($config === null) {
            return '';
        }
        $several = count($config['wallets']) > 1;
        $rows = '';
        foreach ($config['wallets'] as $i => $wallet) {
            $name = esc_html($wallet['label']);
            $rows .= '<div class="bpr-advance-wallet">'
                . ($several
                    ? '<label class="bpr-advance-pick"><input type="radio" name="advance_method" value="' . esc_attr($wallet['id']) . '"' . ($i === 0 ? ' checked' : '') . '><span>' . $name . '</span></label>'
                    : '<input type="hidden" name="advance_method" value="' . esc_attr($wallet['id']) . '"><strong>' . $name . '</strong>')
                . '<span class="bpr-wallet-number">' . esc_html($wallet['number']) . '</span>'
                . '<button type="button" class="bpr-btn-ghost" data-copy="' . esc_attr($wallet['number']) . '">' . esc_html(Catalog::line($lang, 'copy')) . '</button>'
                . '</div>';
        }
        return '<div class="bpr-advance" data-advance hidden>'
            . '<p class="bpr-advance-title" data-advance-title></p>'
            . '<p class="bpr-muted">' . esc_html(Catalog::line($lang, 'advance_help')) . '</p>'
            . $rows
            . '<label class="bpr-field" data-field="advance_trx"><span class="bpr-field-label">' . esc_html(Catalog::line($lang, 'advance_trx')) . '</span>'
            . '<input name="advance_trx" autocomplete="off" maxlength="40" inputmode="text"></label>'
            . '</div>';
    }

    /**
     * The products ticked when the page opens, as order lines.
     *
     * @return list<array<string, mixed>>
     */
    private static function default_picks(array $offer): array {
        $out = [];
        foreach ((array) ($offer['items'] ?? []) as $item) {
            if ((!empty($item['selected']) || !empty($item['required'])) && !empty($item['available'])) {
                $out[] = $item + ['qty' => 1];
            }
        }
        return $out;
    }

    /**
     * Product cards above the order form: tick any, set each quantity.
     */
    private static function picker(array $offer, string $lang): string {
        $cards = '';
        foreach ($offer['items'] as $item) {
            // A product deleted or unpublished in the store is left out.
            if ((string) ($item['name'] ?? '') === '') {
                continue;
            }
            $id = (string) $item['buyId'];
            $open = !empty($item['available']);
            $required = $open && !empty($item['required']);
            $checked = $open && (!empty($item['selected']) || $required);
            $image = (string) $item['imageUrl'] !== ''
                ? '<img src="' . esc_url($item['imageUrl']) . '" alt="" width="72" height="72" loading="lazy">'
                : '<span class="bpr-pick-noimg" aria-hidden="true"></span>';
            $was = (float) $item['regularPrice'] > (float) $item['price'];
            $cards .= '<div class="bpr-pick' . ($checked ? ' is-picked' : '') . ($open ? '' : ' is-sold-out') . ($required ? ' is-required' : '') . '" data-pick="' . esc_attr($id) . '">'
                . '<label class="bpr-pick-main"><input type="checkbox" data-pick-check' . ($checked ? ' checked' : '') . ($open && !$required ? '' : ' disabled') . '>'
                . $image
                . '<span class="bpr-pick-name">' . esc_html($item['name'])
                . ($required ? ' <em class="bpr-pick-included">' . esc_html(Catalog::line($lang, 'item_included')) . '</em>' : '')
                . '</span></label>'
                . '<div class="bpr-pick-foot">'
                . ($open
                    ? '<div class="bpr-qty-stepper">'
                        . '<button type="button" class="bpr-qty-btn" data-pick-dec aria-label="' . esc_attr(Catalog::line($lang, 'qty_less') . ': ' . $item['name']) . '">−</button>'
                        . '<input type="number" data-pick-qty min="1" max="' . esc_attr((string) $item['maxQty']) . '" value="1" inputmode="numeric" aria-label="' . esc_attr(Catalog::line($lang, 'qty') . ': ' . $item['name']) . '">'
                        . '<button type="button" class="bpr-qty-btn" data-pick-inc aria-label="' . esc_attr(Catalog::line($lang, 'qty_more') . ': ' . $item['name']) . '">+</button>'
                        . '</div>'
                    : '<span class="bpr-pick-out">' . esc_html(Catalog::line($lang, 'sold_out')) . '</span>')
                . '<span class="bpr-pick-price"><strong data-pick-price>' . esc_html(self::money((float) $item['price'], $lang)) . '</strong>'
                . '<s data-pick-was' . ($was ? '' : ' hidden') . '>' . esc_html($was ? self::money((float) $item['regularPrice'], $lang) : '') . '</s></span>'
                . '</div></div>';
        }
        return '<fieldset class="bpr-picker"><legend>' . esc_html(Catalog::line($lang, 'choose_products')) . '</legend>'
            . '<div class="bpr-picker-grid">' . $cards . '</div></fieldset>';
    }

    private static function summary_lines(array $picks, array $offer, string $lang): string {
        $html = '';
        foreach ($picks as $line) {
            $html .= '<li>'
                . ((string) $line['imageUrl'] !== '' ? '<img src="' . esc_url($line['imageUrl']) . '" alt="" width="44" height="44">' : '')
                . '<span class="bpr-line-name">' . esc_html($line['name']) . ' <em>× ' . esc_html((string) $line['qty']) . '</em></span>'
                . '<strong>' . esc_html(self::money((float) $line['price'] * (int) $line['qty'], $lang)) . '</strong></li>';
        }
        return $html !== '' ? $html : '<li class="bpr-lines-empty">' . esc_html(Catalog::line($lang, 'choose_product')) . '</li>';
    }

    /**
     * What the script needs to know about each listed product.
     *
     * @return list<array<string, mixed>>
     */
    private static function script_items(array $offer, int $page_id): array {
        if (!Cart::is_multi($offer)) {
            return [];
        }
        return array_values(array_map(static function (array $item) use ($page_id): array {
            return [
                'id' => (int) $item['buyId'],
                'name' => (string) $item['name'],
                'price' => (float) $item['price'],
                'imageUrl' => (string) $item['imageUrl'],
                'maxQty' => (int) $item['maxQty'],
                'available' => !empty($item['available']),
                'required' => !empty($item['required']),
                'contentId' => \Bepari\Analytics\ContentId::for_ids($page_id, (int) $item['productId'], (int) $item['variationId']),
            ];
        }, $offer['items']));
    }

    /**
     * A field the page owner added. Its value is sent as custom[id].
     */
    private static function custom_field(array $field): string {
        $required = !empty($field['required']);
        $mark = $required ? ' <span aria-hidden="true">*</span>' : '';
        $req = $required ? ' required' : '';
        $name = 'custom[' . esc_attr((string) $field['id']) . ']';
        $input = match ($field['type']) {
            'textarea' => '<textarea name="' . $name . '" rows="3" maxlength="500"' . $req . '></textarea>',
            'date' => '<input type="date" name="' . $name . '"' . $req . '>',
            'select' => '<select name="' . $name . '"' . $req . '><option value=""></option>'
                . implode('', array_map(static fn($option) => '<option value="' . esc_attr($option) . '">' . esc_html($option) . '</option>', (array) $field['options']))
                . '</select>',
            default => '<input type="text" name="' . $name . '" maxlength="200"' . $req . '>',
        };
        return '<label class="bpr-field" data-field="' . esc_attr((string) $field['id']) . '"><span class="bpr-field-label">' . esc_html((string) $field['label']) . $mark . '</span>' . $input . '</label>';
    }

    private static function field(string $key, array $field, string $lang): string {
        $label = ($field['label'] ?? '') !== '' ? (string) $field['label'] : Catalog::line($lang, $key);
        $required = !empty($field['required']);
        $mark = $required ? ' <span aria-hidden="true">*</span>' : '';
        $req = $required ? ' required' : '';
        $name = esc_attr($key);
        if (in_array($key, ['division', 'district', 'upazila'], true)) {
            $input = '<select name="' . $name . '_id"' . $req . ' data-geo="' . esc_attr($key) . '"><option value="">'
                . esc_html(Catalog::line($lang, 'select')) . '</option></select>';
        } elseif ($key === 'address' || $key === 'note') {
            $input = '<textarea name="' . $name . '" rows="3"' . $req . '></textarea>';
        } else {
            $type = $key === 'email' ? 'email' : ($key === 'phone' ? 'tel' : 'text');
            $auto = $key === 'phone' ? 'tel' : ($key === 'email' ? 'email' : 'name');
            $mode = $key === 'phone' ? ' inputmode="tel"' : '';
            $input = '<input type="' . $type . '" name="' . $name . '" autocomplete="' . $auto . '"' . $mode . $req . '>';
        }
        return '<label class="bpr-field" data-field="' . esc_attr($key) . '"><span class="bpr-field-label">' . esc_html($label) . $mark . '</span>' . $input . '</label>';
    }

    private static function payment_methods(array $checkout, string $lang): string {
        $save = \Bepari\Orders\Prepaid::label($checkout, $lang);
        $settings = Options::settings();
        $html = '';
        $first = true;
        foreach ($checkout['payments'] as $method) {
            $gateway = $settings['gateways'][$method] ?? null;
            if (!is_array($gateway) || empty($gateway['enabled'])) {
                continue;
            }
            if (in_array($method, ['manual_bkash', 'manual_nagad'], true) && ($gateway['number'] ?? '') === '') {
                continue;
            }
            if ($method === 'sslcommerz') {
                $secrets = Options::secrets();
                if (($secrets['sslcommerz_store_id'] ?? '') === '' || ($secrets['sslcommerz_store_passwd'] ?? '') === '') {
                    continue;
                }
            }
            $help = match ($method) {
                'manual_bkash', 'manual_nagad' => ($gateway['instructions'] ?? '') !== '' ? $gateway['instructions'] : Catalog::line($lang, 'wallet_help'),
                'sslcommerz' => Catalog::line($lang, 'ssl_help'),
                default => Catalog::line($lang, 'cod_help'),
            };
            $number = $gateway['number'] ?? '';
            $checked = $first ? ' checked' : '';
            $first = false;
            $wallet = '';
            $brand = $method === 'manual_bkash' ? 'bkash' : ($method === 'manual_nagad' ? 'nagad' : '');
            if ($number !== '' && $brand !== '') {
                $app = Catalog::line($lang, 'pay_' . $method);
                $custom = ($gateway['instructions'] ?? '') !== '' ? '<p class="bpr-wallet-note">' . esc_html((string) $gateway['instructions']) . '</p>' : '';
                $wallet = '<div class="bpr-wallet bpr-wallet-' . $brand . '" data-wallet="' . esc_attr($method) . '" hidden>'
                    . '<p class="bpr-wallet-head"><span class="bpr-pay-mark bpr-mark-' . $brand . '" aria-hidden="true">' . esc_html($app) . '</span>' . esc_html(Catalog::line($lang, 'how_to_pay')) . '</p>'
                    . '<ol class="bpr-wallet-steps">'
                    . '<li>' . esc_html(str_replace('{app}', $app, Catalog::line($lang, 'wallet_step1'))) . '</li>'
                    . '<li>' . esc_html(Catalog::line($lang, 'wallet_step2'))
                    . '<span class="bpr-wallet-numrow"><strong class="bpr-wallet-number">' . esc_html($number) . '</strong>'
                    . '<button type="button" class="bpr-copy-btn" data-copy="' . esc_attr($number) . '">' . esc_html(Catalog::line($lang, 'copy')) . '</button></span></li>'
                    . '<li>' . esc_html(Catalog::line($lang, 'wallet_step3')) . ' <strong class="bpr-wallet-amount" data-wallet-amount></strong></li>'
                    . '<li>' . esc_html(Catalog::line($lang, 'wallet_step4')) . '</li>'
                    . '</ol>' . $custom . '</div>';
            }
            $mark = $brand !== ''
                ? '<span class="bpr-pay-mark bpr-mark-' . $brand . '" aria-hidden="true">' . esc_html(Catalog::line($lang, 'pay_' . $method)) . '</span>'
                : '<span class="bpr-pay-mark bpr-mark-' . ($method === 'sslcommerz' ? 'card' : 'cash') . '" aria-hidden="true">' . ($method === 'sslcommerz' ? '▭' : '৳') . '</span>';
            $html .= '<label class="bpr-pay"><input type="radio" name="payment_method" value="' . esc_attr($method) . '"' . $checked . '>'
                . $mark
                . '<span class="bpr-pay-card"><strong>' . esc_html(Catalog::line($lang, 'pay_' . $method)) . '</strong>'
                . ($save !== '' && in_array($method, \Bepari\Orders\Prepaid::METHODS, true) ? '<b class="bpr-pay-save">' . esc_html($save) . '</b>' : '')
                . '<em>' . esc_html($brand !== '' ? Catalog::line($lang, 'wallet_card_help') : $help) . '</em></span></label>'
                . $wallet;
        }
        return $html;
    }

    private static function payment_notice(string $lang): string {
        $flag = isset($_GET['bpr_payment']) ? sanitize_key(wp_unslash($_GET['bpr_payment'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($flag !== 'failed' && $flag !== 'cancelled') {
            return '';
        }
        $key = $flag === 'cancelled' ? 'payment_cancelled' : 'payment_failed';
        return '<p class="bpr-banner">' . esc_html(Catalog::line($lang, $key)) . '</p>';
    }

    /** The confirmation alone, for a WordPress page the store chose for it. */
    public static function confirmation(array $payload): string {
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $done = self::thanks($payload);
        if ($done === '') {
            return '';
        }
        $tokens = Tokens::merge(is_array($payload['tokens'] ?? null) ? $payload['tokens'] : null);
        return '<div class="bpr-landing bpr-confirmation" lang="' . $lang . '" style="' . esc_attr(Tokens::declarations($tokens)) . '">'
            . '<section class="bpr-section bpr-order bpr-thanks-only">' . $done . '</section></div>';
    }

    private static function thanks(array $payload): string {
        $number = isset($_GET['bpr_order']) ? sanitize_text_field(wp_unslash($_GET['bpr_order'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $key = isset($_GET['bpr_key']) ? sanitize_text_field(wp_unslash($_GET['bpr_key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($number === '' || $key === '') {
            return '';
        }
        $order = \Bepari\Orders\Repository::find_by_number($number);
        if (!$order || (int) $order['page_id'] !== (int) ($payload['id'] ?? 0)) {
            return '';
        }
        $expected = self::order_key($order);
        if (!hash_equals($expected, $key)) {
            return '';
        }
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $items = \Bepari\Orders\Repository::items((int) $order['id']);
        $lines = '';
        foreach ($items as $item) {
            $lines .= '<li>' . esc_html((string) ($item['qty'] ?? 1)) . ' × ' . esc_html((string) ($item['name'] ?? ''))
                . ' · ' . esc_html(self::money((float) ($item['price'] ?? 0), $lang)) . '</li>';
        }
        $wa = preg_replace('/\D+/', '', (string) (Options::settings()['whatsapp'] ?? '')) ?? '';
        $wa_btn = $wa !== ''
            ? '<a class="bpr-btn bpr-btn-whatsapp" href="https://wa.me/' . esc_attr($wa) . '" target="_blank" rel="noopener">'
                . esc_html(Catalog::line($lang, 'whatsapp_us')) . '</a>'
            : '';
        $awaiting = in_array((string) ($order['status'] ?? ''), ['awaiting_payment', 'pending'], true)
            && in_array((string) ($order['payment_method'] ?? ''), ['manual_bkash', 'manual_nagad', 'sslcommerz'], true);
        $say = static fn(string $key): string => esc_html(Catalog::line($lang, $key));
        $address = trim(implode(', ', array_filter([
            (string) ($order['address'] ?? ''),
            (string) ($order['upazila_name'] ?? ''),
            (string) ($order['district_name'] ?? ''),
            (string) ($order['division_name'] ?? ''),
        ])));
        $method = (string) ($order['payment_method'] ?? '');
        $facts = '<dl class="bpr-thanks-facts">'
            . '<div><dt>' . $say('thanks_deliver_to') . '</dt><dd><strong>' . esc_html((string) ($order['customer_name'] ?? '')) . '</strong>'
            . '<span>' . esc_html((string) ($order['phone'] ?? '')) . '</span>'
            . ($address !== '' ? '<span>' . esc_html($address) . '</span>' : '') . '</dd></div>'
            . ($method !== '' ? '<div><dt>' . $say('thanks_payment') . '</dt><dd>' . esc_html(Catalog::line($lang, 'pay_' . $method)) . '</dd></div>' : '')
            . '</dl>';
        $total_text = self::money((float) $order['total'], $lang);
        $cod = $method === 'cod';
        $steps = '';
        foreach ([1, 2, 3, 4] as $i) {
            $title = $i === 4 && $cod ? 'thanks_next_4_cod' : 'thanks_next_' . $i;
            $sub = Catalog::line($lang, $title . '_sub');
            $sub = str_replace('{amount}', $total_text, $sub);
            $steps .= '<li' . ($i === 1 ? ' class="is-done"' : '') . '><span class="bpr-tl-dot" aria-hidden="true"></span><div><h4>' . $say($title) . '</h4>'
                . '<p>' . esc_html($sub) . '</p></div></li>';
        }
        return '<div class="bpr-thanks" data-bpr-purchase="1">'
            . '<div class="bpr-thanks-head"><span class="bpr-thanks-check" aria-hidden="true">✓</span>'
            . '<h3>' . $say('thank_you') . '</h3>'
            . '<p>' . $say('thank_you_text') . '</p></div>'
            . '<p class="bpr-thanks-order"><strong>' . $say('order_number') . '</strong> '
            . '<span data-order-number>' . esc_html($number) . '</span> '
            . '<button type="button" class="bpr-btn-ghost" data-copy="' . esc_attr($number) . '">' . $say('copy') . '</button></p>'
            . $facts
            . ($lines !== '' ? '<ul class="bpr-thanks-items">' . $lines . '</ul>' : '')
            . '<p class="bpr-thanks-total"><strong>' . $say('total') . ':</strong> '
            . '<span data-thanks-total>' . esc_html($total_text) . '</span></p>'
            . ($awaiting ? '<p class="bpr-banner">' . $say('wallet_help') . '</p>' : '')
            . '<div class="bpr-thanks-next"><h4 class="bpr-thanks-next-title">' . $say('thanks_next_title') . '</h4><ol class="bpr-timeline">' . $steps . '</ol></div>'
            . self::upsell_card($order, $lang)
            . self::more_pages($payload, $lang)
            . '<p class="bpr-thanks-call">' . $say('thank_you_call') . '</p>'
            . '<p class="bpr-thanks-track"><a href="' . esc_url(\Bepari\Front\TrackOrder::url($lang)) . '">' . $say('track_title') . '</a></p>'
            . $wa_btn
            . '</div>';
    }

    /** A few other live pages of the shop in the same language, shown after the order. */
    private static function more_pages(array $payload, string $lang): string {
        $current = (int) ($payload['id'] ?? 0);
        $query = new \WP_Query([
            'post_type' => \Bepari\Pages\PostType::TYPE,
            'post_status' => 'publish',
            'posts_per_page' => 3,
            'post__not_in' => $current > 0 ? [$current] : [],
            'meta_key' => '_bepari_language', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value' => $lang, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'orderby' => 'date',
            'order' => 'DESC',
            'no_found_rows' => true,
        ]);
        $cards = '';
        foreach ($query->posts as $post) {
            $doc = \Bepari\Pages\Repository::document((int) $post->ID);
            $image = (string) ($doc['offer']['imageUrl'] ?? '');
            $price = (float) ($doc['offer']['price'] ?? 0);
            $cards .= '<a class="bpr-more-card" href="' . esc_url(get_permalink($post)) . '">'
                . ($image !== '' ? '<img src="' . esc_url($image) . '" alt="" width="120" height="120" loading="lazy" decoding="async">' : '<span class="bpr-more-ph" aria-hidden="true"></span>')
                . '<strong>' . esc_html($post->post_title) . '</strong>'
                . ($price > 0 ? '<span>' . esc_html(self::money($price, $lang)) . '</span>' : '')
                . '</a>';
        }
        if ($cards === '') {
            return '';
        }
        return '<div class="bpr-more"><h4 class="bpr-thanks-next-title">' . esc_html(Catalog::line($lang, 'thanks_more_title')) . '</h4><div class="bpr-more-grid">' . $cards . '</div></div>';
    }

    /**
     * The offer after the order: one card with "Yes, add it" and "No, thanks".
     * The script sends the answer with the order's key; nothing changes on view.
     */
    private static function upsell_card(array $order, string $lang): string {
        $offer = \Bepari\Orders\Upsell::offer_for($order);
        if ($offer === null) {
            return '';
        }
        $say = static fn(string $key): string => esc_html(Catalog::line($lang, $key));
        return '<div class="bpr-upsell" data-upsell data-order="' . esc_attr((string) $order['order_number']) . '" data-key="' . esc_attr(self::order_key($order)) . '">'
            . '<p class="bpr-upsell-title">' . esc_html($offer['title'] !== '' ? $offer['title'] : Catalog::line($lang, 'upsell_title')) . '</p>'
            . '<div class="bpr-upsell-item">'
            . ($offer['imageUrl'] !== '' ? '<img src="' . esc_url($offer['imageUrl']) . '" alt="" width="96" height="96" loading="lazy">' : '')
            . '<div><strong class="bpr-upsell-name">' . esc_html($offer['name']) . '</strong>'
            . '<p class="bpr-upsell-price"><strong>' . esc_html(self::money($offer['price'], $lang)) . '</strong>'
            . ($offer['compareAt'] > 0 ? ' <s>' . esc_html(self::money($offer['compareAt'], $lang)) . '</s>' : '') . '</p>'
            . ($offer['text'] !== '' ? '<p class="bpr-upsell-text">' . esc_html($offer['text']) . '</p>' : '')
            . '</div></div>'
            . '<p class="bpr-upsell-note">' . $say('upsell_same_parcel') . '</p>'
            . '<div class="bpr-upsell-actions" data-upsell-actions>'
            . '<button type="button" class="bpr-btn" data-upsell-yes>' . $say('upsell_yes') . '</button>'
            . '<button type="button" class="bpr-btn-ghost" data-upsell-no>' . $say('upsell_no') . '</button>'
            . '</div>'
            . '<p class="bpr-upsell-msg" data-upsell-msg role="status" hidden></p>'
            . '</div>';
    }

    private static function purchase_payload(array $payload): ?array {
        $number = isset($_GET['bpr_order']) ? sanitize_text_field(wp_unslash($_GET['bpr_order'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $key = isset($_GET['bpr_key']) ? sanitize_text_field(wp_unslash($_GET['bpr_key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($number === '' || $key === '' || !\Bepari\Analytics\Capi::browser_purchase()) {
            return null;
        }
        $order = \Bepari\Orders\Repository::find_by_number($number);
        if (!$order || (int) $order['page_id'] !== (int) ($payload['id'] ?? 0)) {
            return null;
        }
        if (!hash_equals(self::order_key($order), $key)) {
            return null;
        }
        $contents = \Bepari\Analytics\ContentId::contents(\Bepari\Orders\Repository::items((int) $order['id']), (int) $order['page_id']);
        return [
            'value' => (float) $order['total'],
            'currency' => 'BDT',
            'event_id' => (string) ($order['event_id'] ?: ('bpr_' . $order['order_number'])),
            'order_number' => $order['order_number'],
            'content_name' => (string) ($payload['offer']['productName'] ?? ''),
            'content_ids' => $contents !== [] ? array_values(array_unique(array_column($contents, 'id'))) : [\Bepari\Analytics\ContentId::for_ids((int) ($payload['id'] ?? 0))],
            'contents' => $contents,
            'num_items' => (int) $order['qty'],
        ];
    }

    public static function order_key(array $order): string {
        return substr(hash_hmac('sha256', $order['order_number'] . '|' . $order['phone'], wp_salt('auth')), 0, 24);
    }

    public static function money(float $amount, string $lang): string {
        if ($amount <= 0) {
            return Catalog::line($lang, 'free');
        }
        $digits = abs($amount - round($amount)) < 0.001 ? 0 : 2;
        return '৳' . number_format($amount, $digits);
    }

    /**
     * A table (size chart, specs). Wide tables scroll sideways on phones.
     */
    private static function table(array $props, bool $preview): string {
        $head = '';
        foreach ((array) $props['headers'] as $header) {
            $head .= '<th scope="col">' . self::text((string) $header) . '</th>';
        }
        $body = '';
        foreach ((array) $props['rows'] as $row) {
            $cells = '';
            foreach ((array) $row as $i => $cell) {
                $cells .= $i === 0 ? '<th scope="row">' . self::text((string) $cell) . '</th>' : '<td>' . self::text((string) $cell) . '</td>';
            }
            $body .= '<tr>' . $cells . '</tr>';
        }
        if ($body === '' && !$preview) {
            return '';
        }
        return '<section class="bpr-section bpr-table">'
            . ($props['title'] !== '' ? self::editable('h2', 'title', $props['title'], '', $preview) : '')
            . '<div class="bpr-table-scroll" tabindex="0"><table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
            . ($props['note'] !== '' ? '<p class="bpr-table-note">' . self::text((string) $props['note']) . '</p>' : '')
            . '</section>';
    }

    /**
     * Formatted text (already reduced to safe tags when saved; checked again here).
     */
    /**
     * One row of columns. On phones they stack (the last first when asked);
     * from 768px they sit side by side in the chosen widths.
     */
    private static function columns(array $props, bool $preview): string {
        $cols = '';
        foreach ((array) ($props['columns'] ?? []) as $column) {
            $inner = '';
            foreach ((array) ($column['blocks'] ?? []) as $block) {
                $inner .= self::column_block((array) $block);
            }
            $cols .= '<div class="bpr-col">' . $inner . '</div>';
        }
        $layout = str_replace('-', '_', (string) ($props['layout'] ?? '1-1'));
        $gap = (string) ($props['gap'] ?? 'normal');
        $card = (string) ($props['card'] ?? '');
        return '<section class="bpr-section bpr-columns' . (!empty($props['mobileReverse']) ? ' bpr-cols-reverse' : '') . (($props['align'] ?? '') === 'center' ? ' bpr-cols-center' : '')
            . ($gap === 'small' || $gap === 'large' ? ' bpr-cols-gap-' . $gap : '')
            . (in_array($card, ['line', 'soft', 'shadow'], true) ? ' bpr-cols-card bpr-cols-card-' . $card : '') . '">'
            . (($props['title'] ?? '') !== '' ? self::editable('h2', 'title', (string) $props['title'], '', $preview) : '')
            . '<div class="bpr-cols bpr-cols-' . esc_attr($layout) . '">' . $cols . '</div>'
            . '</section>';
    }

    private static function column_block(array $block): string {
        return match ((string) ($block['type'] ?? '')) {
            'text' => '<div class="bpr-col-text">' . Sanitizer::rich((string) ($block['body'] ?? '')) . '</div>',
            'image' => self::column_image($block),
            'badge' => ($block['text'] ?? '') !== '' ? '<span class="bpr-col-badge bpr-col-badge-' . esc_attr((string) ($block['tone'] ?? 'brand')) . '">' . esc_html((string) $block['text']) . '</span>' : '',
            'spacer' => '<div class="bpr-col-spacer bpr-col-spacer-' . esc_attr((string) ($block['size'] ?? 'm')) . '" aria-hidden="true"></div>',
            'button' => ($block['label'] ?? '') !== ''
                ? '<a class="bpr-btn bpr-col-btn" href="' . esc_url((string) ($block['link'] ?? '#bpr-order')) . '">' . esc_html((string) $block['label']) . '</a>'
                : '',
            'html' => '<div class="bpr-col-html">' . Sanitizer::clean_html((string) ($block['html'] ?? '')) . '</div>',
            'shortcode' => self::run_shortcode((string) ($block['code'] ?? '')),
            'heading' => ($block['text'] ?? '') !== '' ? '<h3 class="bpr-col-heading">' . esc_html((string) $block['text']) . '</h3>' : '',
            'icon' => self::column_icon($block),
            'video' => (($embed = ($block['url'] ?? '') !== '' ? self::video_embed((string) $block['url']) : null) !== null)
                ? '<div class="bpr-col-video">' . self::video_frame($embed, 'Play video') . '</div>'
                : '',
            'divider' => '<hr class="bpr-col-divider">',
            default => '',
        };
    }

    private static function column_image(array $block): string {
        if (($block['url'] ?? '') === '') {
            return '';
        }
        $img = self::image((string) $block['url'], (string) ($block['alt'] ?? ''), false);
        $link = (string) ($block['link'] ?? '');
        return '<div class="bpr-col-image">' . ($link !== '' ? '<a href="' . esc_url($link) . '">' . $img . '</a>' : $img) . '</div>';
    }

    /** Extra icons for the columns "icon and text" block; the trust-badge icons are reused. */
    private const COLUMN_ICONS = self::TRUST_ICONS + [
        'check' => '<circle cx="12" cy="12" r="10"/><path d="M8 12.5l2.8 2.8L16 9.5"/>',
        'star' => '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>',
        'heart' => '<path d="M12 20s-7-4.4-9-9a5 5 0 0 1 9-3 5 5 0 0 1 9 3c-2 4.6-9 9-9 9z"/>',
        'bolt' => '<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>',
        'gift' => '<rect x="3" y="8" width="18" height="4"/><path d="M12 8v13M5 12v9h14v-9"/><path d="M12 8c-2 0-4-1-4-3s3-2.5 4 3zm0 0c2 0 4-1 4-3s-3-2.5-4 3z"/>',
    ];

    private static function column_icon(array $block): string {
        $key = (string) ($block['icon'] ?? 'check');
        $title = (string) ($block['title'] ?? '');
        $text = (string) ($block['text'] ?? '');
        if ($title === '' && $text === '') {
            return '';
        }
        return '<div class="bpr-col-icon"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
            . (self::COLUMN_ICONS[$key] ?? self::COLUMN_ICONS['check']) . '</svg><div>'
            . ($title !== '' ? '<strong>' . esc_html($title) . '</strong>' : '')
            . ($text !== '' ? '<p>' . esc_html($text) . '</p>' : '')
            . '</div></div>';
    }

    /**
     * Another plugin's shortcode, run as on any WordPress page. Its output is that
     * plugin's own HTML; scripts it needs load on the live page.
     */
    private static function run_shortcode(string $code): string {
        $code = Sanitizer::shortcode($code);
        if ($code === '') {
            return '';
        }
        return '<div class="bpr-shortcode">' . do_shortcode($code) . '</div>';
    }

    private static function rich_text(array $props, bool $preview): string {
        $body = Sanitizer::rich((string) ($props['body'] ?? ''));
        if ($body === '' && ($props['title'] ?? '') === '' && !$preview) {
            return '';
        }
        return '<section class="bpr-section bpr-rich">'
            . (($props['title'] ?? '') !== '' ? self::editable('h2', 'title', (string) $props['title'], '', $preview) : '')
            . '<div class="bpr-rich-body">' . $body . '</div>'
            . '</section>';
    }

    /**
     * A shared block: drawn from the library, never edited inline here (that
     * would change it on every page). Nothing on the live page when it was deleted.
     */
    private static function shared(array $props, array $payload, bool $preview): string {
        $inner = Library::shared_section((string) ($props['ref'] ?? ''));
        if ($inner === null || in_array($inner['type'] ?? '', ['shared', 'order_form'], true)) {
            $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
            return $preview
                ? '<section class="bpr-section bpr-shared-missing"><p class="bpr-note">' . esc_html(Catalog::line($lang, 'shared_missing')) . '</p></section>'
                : '';
        }
        $inner['id'] = '';
        return self::section($inner, $payload, false);
    }

    /**
     * Bundle cards from the page's quantity steps: one card per step (and one for
     * a single piece), each with its total after the step's discount. A card sets
     * the quantity. Without steps the section shows nothing on the live page.
     */
    private static function bundles(array $props, array $payload, bool $preview): string {
        // Bundle cards set the quantity of one product; a several-products page has no such thing.
        if (Cart::is_multi(is_array($payload['offer'] ?? null) ? $payload['offer'] : [])) {
            return $preview ? '<section class="bpr-section bpr-bundles"><p class="bpr-note">' . esc_html(Catalog::line((string) ($payload['language'] ?? 'en'), 'choose_products')) . '</p></section>' : '';
        }
        $lang = ($payload['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        $offer = is_array($payload['offer'] ?? null) ? $payload['offer'] : [];
        $tiers = is_array($offer['tiers'] ?? null) ? $offer['tiers'] : [];
        $price = (float) ($offer['price'] ?? 0);
        if ($tiers === [] || $price <= 0) {
            return $preview
                ? '<section class="bpr-section bpr-bundles"><p class="bpr-note">' . esc_html(Catalog::line($lang, 'bundles_empty')) . '</p></section>'
                : '';
        }
        $max = WcProduct::max_qty($offer);
        $steps = !empty($props['showSingle']) ? [['qty' => 1, 'discount' => 0.0]] : [];
        foreach ($tiers as $tier) {
            $steps[] = ['qty' => (int) $tier['qty'], 'discount' => (float) $tier['discount']];
        }
        $cards = '';
        foreach ($steps as $step) {
            $qty = $step['qty'];
            $full = $price * $qty;
            $pay = max(0.0, $full - $step['discount']);
            $popular = (int) ($props['popular'] ?? 0) === $qty;
            $disabled = $max !== null && $qty > $max;
            $cards .= '<button type="button" class="bpr-bundle' . ($popular ? ' is-popular' : '') . '" data-bundle-qty="' . esc_attr((string) $qty) . '" aria-pressed="' . ($qty === 1 ? 'true' : 'false') . '"' . ($disabled ? ' disabled' : '') . '>'
                . ($popular ? '<span class="bpr-bundle-badge">' . esc_html(Catalog::line($lang, 'bundle_popular')) . '</span>' : '')
                . '<span class="bpr-bundle-qty">' . esc_html($qty === 1 ? Catalog::line($lang, 'bundle_one') : sprintf(Catalog::line($lang, 'bundle_pieces'), $qty)) . '</span>'
                . '<strong class="bpr-bundle-pay" data-bundle-pay>' . esc_html(self::money($pay, $lang)) . '</strong>'
                . ($step['discount'] > 0
                    ? '<s class="bpr-bundle-full" data-bundle-full>' . esc_html(self::money($full, $lang)) . '</s>'
                        . '<span class="bpr-bundle-save" data-bundle-save>' . esc_html(sprintf(Catalog::line($lang, 'bundle_save'), self::money($step['discount'], $lang))) . '</span>'
                    : '')
                . '</button>';
        }
        return '<section class="bpr-section bpr-bundles">'
            . ($props['title'] !== '' ? self::editable('h2', 'title', $props['title'], '', $preview) : '')
            . '<div class="bpr-bundle-row" role="group" aria-label="' . esc_attr($props['title'] !== '' ? $props['title'] : Catalog::line($lang, 'tiers_title')) . '">' . $cards . '</div>'
            . '</section>';
    }

    /**
     * Quantity steps as buttons. landing.js rebuilds them from the live steps.
     */
    private static function tiers_html(array $offer, string $lang, int $qty_max): string {
        $tiers = is_array($offer['tiers'] ?? null) ? $offer['tiers'] : [];
        $buttons = '';
        foreach ($tiers as $tier) {
            $label = sprintf(Catalog::line($lang, 'tier_label'), (int) $tier['qty'], self::money((float) $tier['discount'], $lang));
            if (Cart::is_multi($offer)) {
                // Counted over all the pieces ticked, so there is no one quantity to set.
                $buttons .= '<span class="bpr-tier">' . esc_html($label) . '</span>';
                continue;
            }
            $buttons .= '<button type="button" class="bpr-tier" data-tier-qty="' . esc_attr((string) $tier['qty']) . '" aria-pressed="false"'
                . ((int) $tier['qty'] > $qty_max ? ' disabled' : '') . '>' . esc_html($label) . '</button>';
        }
        return '<div class="bpr-tiers" data-tiers role="group" aria-label="' . esc_attr(Catalog::line($lang, 'tiers_title')) . '"' . ($buttons === '' ? ' hidden' : '') . '>'
            . '<p class="bpr-tiers-title">' . esc_html(Catalog::line($lang, 'tiers_title')) . '</p>'
            . '<div class="bpr-tiers-row" data-tiers-row>' . $buttons . '</div></div>';
    }

    /**
     * "Only 3 left in stock", from the product's real stock, when the page asks for it.
     * The element is always there (hidden) so the browser can show it for another option.
     */
    private static function stock_hint(array $offer, string $lang): string {
        if (empty($offer['stockHint']) || !WcProduct::is_wc_offer($offer)) {
            return '';
        }
        $wc = is_array($offer['wc'] ?? null) ? $offer['wc'] : [];
        $stock = $wc['stock'] ?? null;
        $show = $stock !== null && empty($wc['backorders']) && (int) $stock > 0 && (int) $stock <= (int) ($offer['stockHintMax'] ?? 10);
        $text = $show ? sprintf(Catalog::line($lang, 'stock_left'), (int) $stock) : '';
        return '<p class="bpr-stock-hint" data-stock-hint role="status"' . ($show ? '' : ' hidden') . '>' . esc_html($text) . '</p>';
    }

    /**
     * Thumbnails under the main image, from the store product's gallery.
     */
    private static function thumbs(array $offer, string $lang): string {
        $images = is_array($offer['wc']['gallery'] ?? null) ? $offer['wc']['gallery'] : [];
        if (count($images) < 2 || (array_key_exists('gallery', $offer) && empty($offer['gallery']))) {
            return '';
        }
        $html = '';
        foreach ($images as $index => $image) {
            $label = sprintf(Catalog::line($lang, 'gallery_image'), $index + 1);
            $html .= '<button type="button" class="bpr-thumb' . ($index === 0 ? ' is-active' : '') . '" data-bpr-image="' . esc_url($image['full']) . '"'
                . ' aria-label="' . esc_attr($label) . '"' . ($index === 0 ? ' aria-current="true"' : '') . '>'
                . '<img src="' . esc_url($image['thumb']) . '" alt="' . esc_attr((string) $image['alt']) . '" width="64" height="64" loading="lazy" decoding="async">'
                . '</button>';
        }
        return '<div class="bpr-thumbs">' . $html . '</div>';
    }

    /**
     * The product's average rating and review count, when it has reviews.
     */
    private static function rating_line(array $offer, string $lang): string {
        $rating = is_array($offer['wc']['rating'] ?? null) ? $offer['wc']['rating'] : [];
        $count = (int) ($rating['count'] ?? 0);
        $average = (float) ($rating['average'] ?? 0);
        if ($count < 1 || $average <= 0) {
            return '';
        }
        $filled = (int) round($average);
        $label = sprintf(Catalog::line($lang, 'rating_summary'), (string) $average, $count);
        return '<p class="bpr-rating" aria-label="' . esc_attr($label) . '">'
            . '<span class="bpr-stars" aria-hidden="true">' . esc_html(str_repeat('★', $filled) . str_repeat('☆', 5 - $filled)) . '</span> '
            . '<span aria-hidden="true">' . esc_html(number_format($average, 1)) . ' (' . $count . ')</span></p>';
    }

    private static function image(string $url, string $alt, bool $priority = false): string {
        if ($url === '') {
            return '';
        }
        $attrs = 'src="' . esc_url($url) . '" alt="' . esc_attr($alt) . '" width="800" height="800"';
        if ($priority) {
            $attrs .= ' fetchpriority="high" decoding="async"';
        } else {
            $attrs .= ' loading="lazy" decoding="async"';
        }
        return '<img ' . $attrs . '>';
    }
}
