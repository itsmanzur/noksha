<?php
/**
 * Cleans page documents before they are stored or previewed.
 *
 * @package Bepari
 */

namespace Bepari\Pages;

use Bepari\Brand\Tokens;

final class Sanitizer {
    /** Characters of CSS, or of JavaScript, in one box. */
    public const CODE_LIMIT = 50000;

    /**
     * @param bool $stored True when the input comes from post meta, whose HTML blocks were filtered on save.
     */
    public static function document(array $input, ?array $fallback = null, bool $stored = false): array {
        $language = array_key_exists('language', $input)
            ? (($input['language'] ?? 'en') === 'bn' ? 'bn' : 'en')
            : (($fallback['language'] ?? 'en') === 'bn' ? 'bn' : 'en');
        $sections = [];
        $seen_order = false;
        $seen_whatsapp = false;
        $seen_proof = false;
        $seen_call = false;
        $raw_sections = is_array($input['sections'] ?? null) ? $input['sections'] : [];
        $anchors = [];
        foreach (array_slice($raw_sections, 0, 24) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $clean = self::section($section, $stored);
            if ($clean === null) {
                continue;
            }
            if ($clean['type'] === 'order_form') {
                if ($seen_order) {
                    continue;
                }
                $seen_order = true;
            }
            if ($clean['type'] === 'whatsapp') {
                if ($seen_whatsapp) {
                    continue;
                }
                $seen_whatsapp = true;
            }
            if ($clean['type'] === 'call_button') {
                if ($seen_call) {
                    continue;
                }
                $seen_call = true;
            }
            if ($clean['type'] === 'proof') {
                if ($seen_proof) {
                    continue;
                }
                $seen_proof = true;
            }
            // One id per page: a copy gets a number after it.
            if (isset($clean['anchor'])) {
                $base = $clean['anchor'];
                for ($n = 2; isset($anchors[$clean['anchor']]); $n++) {
                    $clean['anchor'] = $base . '-' . $n;
                }
                $anchors[$clean['anchor']] = true;
            }
            $sections[] = $clean;
        }
        if (!array_key_exists('sections', $input) && is_array($fallback['sections'] ?? null)) {
            $sections = $fallback['sections'];
        }

        $offer = array_key_exists('offer', $input)
            ? self::offer(is_array($input['offer']) ? $input['offer'] : [], is_array($fallback['offer'] ?? null) ? $fallback['offer'] : null)
            : (is_array($fallback['offer'] ?? null) ? $fallback['offer'] : self::offer([]));
        $checkout = array_key_exists('checkout', $input)
            ? self::checkout(is_array($input['checkout']) ? $input['checkout'] : [])
            : (is_array($fallback['checkout'] ?? null) ? $fallback['checkout'] : self::checkout([]));
        $tokens = array_key_exists('tokens', $input)
            ? Tokens::sanitize_override($input['tokens'])
            : ($fallback['tokens'] ?? null);
        $motion = array_key_exists('motion', $input)
            ? ($input['motion'] === 'lively' ? 'lively' : 'simple')
            : (($fallback['motion'] ?? 'simple') === 'lively' ? 'lively' : 'simple');
        $seo = array_key_exists('seo', $input)
            ? self::seo(is_array($input['seo']) ? $input['seo'] : [])
            : (is_array($fallback['seo'] ?? null) ? $fallback['seo'] : self::seo([]));
        $ab = array_key_exists('ab', $input)
            ? self::ab(is_array($input['ab']) ? $input['ab'] : [], $stored)
            : (is_array($fallback['ab'] ?? null) ? $fallback['ab'] : self::ab([], $stored));
        $code = array_key_exists('code', $input)
            ? self::code(is_array($input['code']) ? $input['code'] : [], $stored)
            : (is_array($fallback['code'] ?? null) ? $fallback['code'] : self::code([], true));

        // Someone who may not add scripts keeps the page's scripts as they were.
        if (!$stored && !self::can_script()) {
            $sections = self::keep_scripts($sections, (array) ($fallback['sections'] ?? []));
            $ab['sections'] = self::keep_scripts($ab['sections'], (array) ($fallback['ab']['sections'] ?? []));
            $code['js'] = (string) ($fallback['code']['js'] ?? '');
        }

        return [
            'language' => $language,
            'motion' => $motion,
            'offer' => $offer,
            'checkout' => $checkout,
            'sections' => $sections,
            'tokens' => $tokens,
            'seo' => $seo,
            'ab' => $ab,
            'code' => $code,
        ];
    }

    /**
     * Adding JavaScript to a page follows WordPress: only users who may post
     * unfiltered HTML (administrators on a single site) can.
     */
    public static function can_script(): bool {
        return current_user_can('unfiltered_html');
    }

    /**
     * The page's own CSS and JavaScript.
     *
     * @return array{css:string,js:string}
     */
    public static function code(array $code, bool $stored = false): array {
        return [
            'css' => self::css($code['css'] ?? ''),
            'js' => ($stored || self::can_script()) ? self::js($code['js'] ?? '') : '',
        ];
    }

    /**
     * CSS is kept as typed. It is made safe where it is printed: Renderer::custom_code()
     * joins every piece and escapes "<", so no piece, alone or with another, can close the
     * style tag. Print custom CSS only through custom_code().
     */
    public static function css($value): string {
        return bepari_clip(trim((string) $value), self::CODE_LIMIT);
    }

    private static function js($value): string {
        return bepari_clip(trim((string) $value), self::CODE_LIMIT);
    }

    /**
     * Put back each HTML block's script from the saved page, by section id.
     *
     * @param list<array<string, mixed>> $sections
     * @return list<array<string, mixed>>
     */
    private static function keep_scripts(array $sections, array $saved): array {
        $old = [];
        foreach ($saved as $section) {
            if (is_array($section) && ($section['type'] ?? '') === 'html') {
                $old[(string) ($section['id'] ?? '')] = (string) ($section['props']['js'] ?? '');
            }
        }
        foreach ($sections as $i => $section) {
            if ($section['type'] === 'html') {
                $sections[$i]['props']['js'] = $old[(string) $section['id']] ?? '';
            }
        }
        return $sections;
    }

    public static function seo(array $seo): array {
        return [
            'title' => self::short($seo['title'] ?? '', 70),
            'description' => self::long($seo['description'] ?? '', 200),
            'imageUrl' => self::url($seo['imageUrl'] ?? ''),
        ];
    }

    /** Layout variants per section type; the first entry is the default. */
    public const LAYOUTS = [
        'hero' => ['split', 'center', 'overlay'],
        'benefits' => ['cards', 'list', 'numbers'],
        'reviews' => ['slider', 'grid'],
        'product' => ['side', 'reverse', 'stacked'],
        'gallery' => ['slider', 'grid'],
    ];

    public const BACKGROUNDS = ['none', 'soft', 'warm', 'dark', 'brand', 'gradient'];

    public const SPACINGS = ['none', 'compact', 'normal', 'roomy'];
    public const SHOWS = ['all', 'mobile', 'desktop'];
    public const WHENS = ['always', 'sale', 'not_sale', 'in_stock', 'sold_out', 'dates'];
    public const SIZES = ['sm', 'md', 'lg', 'xl'];
    /** How wide a section is next to the page column: narrow, the column itself, wider than it, or edge to edge. */
    public const WIDTHS = ['narrow', 'normal', 'wide', 'full'];
    public const ALIGNS = ['left', 'center', 'right'];
    public const RATIOS = ['auto', 'square', '4-3', '16-9', '3-4'];
    public const FITS = ['cover', 'contain'];
    public const ROUNDS = ['none', 'md', 'lg', 'full'];
    public const IMAGE_TYPES = ['hero', 'product', 'gallery'];
    public const SINGLE_TYPES = ['order_form', 'whatsapp', 'proof', 'call_button'];

    /**
     * Per-section look: layout variant, background band, vertical spacing.
     *
     * @param mixed $raw
     * @return array{layout:string,bg:string,space:string}
     */
    public static function style(string $type, $raw): array {
        $raw = is_array($raw) ? $raw : [];
        if (in_array($type, self::SINGLE_TYPES, true)) {
            // The order form and WhatsApp button show everywhere.
            return ['layout' => '', 'bg' => 'none', 'space' => 'normal', 'size' => 'md', 'width' => 'normal', 'align' => '', 'pt' => '', 'pr' => '', 'pb' => '', 'pl' => '', 'mt' => '', 'mr' => '', 'mb' => '', 'ml' => '', 'ratio' => 'auto', 'fit' => 'cover', 'round' => 'md', 'show' => 'all', 'when' => 'always', 'from' => '', 'to' => ''];
        }
        $layouts = self::LAYOUTS[$type] ?? [];
        $layout = sanitize_key((string) ($raw['layout'] ?? ''));
        if (!in_array($layout, $layouts, true)) {
            $layout = $layouts[0] ?? '';
        }
        $bg = sanitize_key((string) ($raw['bg'] ?? ''));
        if (!in_array($bg, self::BACKGROUNDS, true)) {
            $bg = 'none';
        }
        $space = sanitize_key((string) ($raw['space'] ?? ''));
        if (!in_array($space, self::SPACINGS, true)) {
            $space = 'normal';
        }
        $pick = static function ($key, array $allowed, string $default) use ($raw): string {
            $value = sanitize_key((string) ($raw[$key] ?? ''));
            return in_array($value, $allowed, true) ? $value : $default;
        };
        $box = static function (string $key, int $min, int $max) use ($raw): string {
            $value = $raw[$key] ?? '';
            if ($value === '' || !is_numeric($value)) {
                return '';
            }
            return (string) max($min, min($max, (int) round((float) $value)));
        };
        $image = in_array($type, self::IMAGE_TYPES, true);
        return [
            'layout' => $layout,
            'bg' => $bg,
            'space' => $space,
            'size' => $pick('size', self::SIZES, 'md'),
            'width' => $pick('width', self::WIDTHS, 'normal'),
            // Which way the section's content lines up: '' keeps the section's own look.
            'align' => $pick('align', self::ALIGNS, ''),
            // Custom space in px around and inside the section; '' leaves the preset in charge.
            'pt' => $box('pt', 0, 400),
            'pr' => $box('pr', 0, 400),
            'pb' => $box('pb', 0, 400),
            'pl' => $box('pl', 0, 400),
            'mt' => $box('mt', -200, 400),
            'mr' => $box('mr', -200, 400),
            'mb' => $box('mb', -200, 400),
            'ml' => $box('ml', -200, 400),
            'ratio' => $image ? $pick('ratio', self::RATIOS, 'auto') : 'auto',
            'fit' => $image ? $pick('fit', self::FITS, 'cover') : 'cover',
            'round' => $image ? $pick('round', self::ROUNDS, 'md') : 'md',
            // Where the section shows: every screen, phones only (under 768px), or larger screens only.
            'show' => $pick('show', self::SHOWS, 'all'),
            // When it shows: always, during a sale or not, in stock or sold out, or between two dates.
            'when' => $pick('when', self::WHENS, 'always'),
            'from' => self::local_time($raw['from'] ?? ''),
            'to' => self::local_time($raw['to'] ?? ''),
        ];
    }

    /**
     * A date and time in the site's time zone, as the editor sends it (2026-12-01T09:00), or ''.
     */
    private static function local_time($value): string {
        $value = substr(trim((string) $value), 0, 16);
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/', $value)) {
            return '';
        }
        return date_create_immutable(str_replace('T', ' ', $value), wp_timezone()) ? $value : '';
    }

    public static function section(array $section, bool $stored = false): ?array {
        $type = sanitize_key((string) ($section['type'] ?? ''));
        $props = is_array($section['props'] ?? null) ? $section['props'] : [];
        $clean = match ($type) {
            'hero' => [
                'eyebrow' => self::short($props['eyebrow'] ?? ''),
                'title' => self::short($props['title'] ?? '', 180),
                'subtitle' => self::long($props['subtitle'] ?? ''),
                'imageUrl' => self::url($props['imageUrl'] ?? ''),
                'buttonLabel' => self::short($props['buttonLabel'] ?? '', 40),
            ],
            'benefits' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::pairs($props['items'] ?? [], 'title', 'text', 6),
            ],
            'product' => [
                'title' => self::short($props['title'] ?? ''),
                'text' => self::long($props['text'] ?? ''),
                'imageUrl' => self::url($props['imageUrl'] ?? ''),
                'bullets' => self::lines($props['bullets'] ?? [], 8),
            ],
            'countdown' => [
                'title' => self::short($props['title'] ?? ''),
                'endsAt' => self::datetime($props['endsAt'] ?? ''),
            ],
            'reviews' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::reviews($props['items'] ?? []),
            ],
            'faq' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::pairs($props['items'] ?? [], 'q', 'a', 12),
            ],
            'tabs' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::pairs($props['items'] ?? [], 'title', 'text', 6),
            ],
            'guarantee' => [
                'title' => self::short($props['title'] ?? ''),
                'text' => self::long($props['text'] ?? ''),
            ],
            'order_form' => [
                'title' => self::short($props['title'] ?? ''),
                'buttonLabel' => self::short($props['buttonLabel'] ?? '', 40),
                // The order bar stuck to the bottom of the screen: on by default.
                'sticky' => ($props['sticky'] ?? '') === 'off' ? 'off' : 'on',
                'stickyLabel' => self::short($props['stickyLabel'] ?? '', 40),
            ],
            'gallery' => [
                'title' => self::short($props['title'] ?? ''),
                'images' => self::gallery_images($props['images'] ?? []),
            ],
            'video' => [
                'title' => self::short($props['title'] ?? ''),
                'url' => self::video_url($props['url'] ?? ''),
                'caption' => self::short($props['caption'] ?? '', 160),
            ],
            'steps' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::pairs($props['items'] ?? [], 'title', 'text', 6),
            ],
            // A delivery timeline: a few dated or numbered milestones, in order.
            'timeline' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::pairs($props['items'] ?? [], 'title', 'text', 6),
            ],
            // Two photos of the same thing with a slider between them.
            'before_after' => [
                'title' => self::short($props['title'] ?? ''),
                'beforeUrl' => self::url($props['beforeUrl'] ?? ''),
                'afterUrl' => self::url($props['afterUrl'] ?? ''),
                'beforeLabel' => self::short($props['beforeLabel'] ?? '', 24),
                'afterLabel' => self::short($props['afterLabel'] ?? '', 24),
                'caption' => self::short($props['caption'] ?? '', 160),
            ],
            // Customer video reviews: YouTube or Vimeo links with a name and a line of text.
            'video_review' => [
                'title' => self::short($props['title'] ?? ''),
                'items' => self::video_reviews($props['items'] ?? []),
            ],
            // Call and Messenger buttons.
            'call_button' => [
                'title' => self::short($props['title'] ?? ''),
                'phone' => substr(preg_replace('/[^0-9+]/', '', (string) ($props['phone'] ?? '')) ?? '', 0, 16),
                'messenger' => self::messenger($props['messenger'] ?? ''),
                'callLabel' => self::short($props['callLabel'] ?? '', 30),
                'messengerLabel' => self::short($props['messengerLabel'] ?? '', 30),
            ],
            'compare' => [
                'title' => self::short($props['title'] ?? ''),
                'usLabel' => self::short($props['usLabel'] ?? '', 40),
                'themLabel' => self::short($props['themLabel'] ?? '', 40),
                'rows' => self::compare_rows($props['rows'] ?? []),
            ],
            // A table (size chart, specs): up to 6 columns and 20 rows of short text.
            'table' => self::table($props),
            // Formatted text: paragraphs, bold, italic, lists, links and small headings only.
            'text' => [
                'title' => self::short($props['title'] ?? ''),
                'body' => self::rich($props['body'] ?? ''),
            ],
            // A shared block: the page shows the library section it points to.
            'shared' => [
                'ref' => sanitize_key((string) ($props['ref'] ?? '')),
                'name' => self::short($props['name'] ?? '', 80),
            ],
            // Bundle cards: the page's quantity steps as cards (1 piece, 2 pieces ...).
            'bundles' => [
                'title' => self::short($props['title'] ?? ''),
                'popular' => max(0, min(10, (int) ($props['popular'] ?? 0))),
                'showSingle' => !array_key_exists('showSingle', $props) || !empty($props['showSingle']),
            ],
            // "Someone just ordered" popup: real recent orders (first name and district only), shown after a delay.
            'proof' => [
                'days' => max(1, min(30, (int) ($props['days'] ?? 7))),
                'delay' => max(2, min(60, (int) ($props['delay'] ?? 6))),
                'gap' => max(6, min(120, (int) ($props['gap'] ?? 18))),
                'min' => max(1, min(5, (int) ($props['min'] ?? 3))),
            ],
            // A row of reassurance badges picked from a fixed list; the seller may reword each.
            'trust' => [
                'title' => self::short($props['title'] ?? ''),
                'badges' => self::trust_badges($props['badges'] ?? []),
            ],
            'whatsapp' => [
                'number' => substr(preg_replace('/[^0-9]/', '', (string) ($props['number'] ?? '')) ?? '', 0, 15),
                'label' => self::short($props['label'] ?? '', 40),
                'message' => self::long($props['message'] ?? '', 200),
            ],
            // One row of 1 to 4 columns, each a short list of blocks.
            'columns' => self::columns($props),
            // Another plugin's shortcode, run on the page.
            'shortcode' => ['code' => self::shortcode($props['code'] ?? '')],
            'html' => [
                'html' => self::html($props['html'] ?? '', $stored),
                // This block's own CSS and JavaScript.
                'css' => self::css($props['css'] ?? ''),
                'js' => ($stored || self::can_script()) ? self::js($props['js'] ?? '') : '',
            ],
            default => null,
        };
        if ($clean === null) {
            return null;
        }
        $id = sanitize_key((string) ($section['id'] ?? ''));
        if ($id === '') {
            $id = 's_' . wp_generate_password(8, false, false);
        }
        // The owner's own name for the section, shown only in the editor's list.
        $name = self::short($section['name'] ?? '', 60);
        return [
            'id' => $id,
            'type' => $type,
            'hidden' => !empty($section['hidden']),
            'props' => $clean,
            'style' => self::style($type, $section['style'] ?? []),
        ] + ($name !== '' ? ['name' => $name] : [])
            // The order form already has its own id (#bpr-order).
            + (($anchor = $type === 'order_form' ? '' : self::anchor($section['anchor'] ?? '')) !== '' ? ['anchor' => $anchor] : [])
            + (($class = self::classes($section['className'] ?? '')) !== '' ? ['className' => $class] : []);
    }

    /**
     * Whether two add-ons are the same choice. A store product's name and price are
     * read live, so only what the page owner picks is compared.
     */
    private static function same_bump(array $a, array $b): bool {
        $key = static function (array $bump): array {
            $custom = $bump['source'] !== 'woocommerce';
            return [
                (bool) $bump['enabled'],
                $bump['source'],
                (int) $bump['productId'],
                (bool) $bump['checkedDefault'],
                $custom ? $bump['name'] : '',
                $custom ? (float) $bump['price'] : 0.0,
            ];
        };
        return $key($a) === $key($b);
    }

    /**
     * One add-on. A store product only when the main product is one too.
     *
     * @return array<string, mixed>
     */
    private static function bump(array $bump, string $source): array {
        $is_wc = $source === 'woocommerce' && ($bump['source'] ?? '') === 'woocommerce' && (int) ($bump['productId'] ?? 0) > 0;
        return [
            'source' => $is_wc ? 'woocommerce' : 'custom',
            'productId' => $is_wc ? max(0, (int) $bump['productId']) : 0,
            'enabled' => !empty($bump['enabled']),
            'name' => self::short($bump['name'] ?? '', 120),
            'price' => self::money($bump['price'] ?? 0),
            'imageUrl' => self::url($bump['imageUrl'] ?? ''),
            'checkedDefault' => !empty($bump['checkedDefault']),
        ];
    }

    /**
     * @param array<string, mixed>|null $stored The page's saved offer, to tell which add-on field a client changed.
     */
    public static function offer(array $offer, ?array $stored = null): array {
        $outside = self::money($offer['shippingOutside'] ?? $offer['shipping'] ?? 0);
        $inside = array_key_exists('shippingInside', $offer)
            ? self::money($offer['shippingInside'])
            : $outside;
        $default_shipping = self::money($offer['shippingDefault'] ?? $outside);
        $zones = self::shipping_zones($offer, $inside, $outside, $default_shipping);
        $raw_bumps = is_array($offer['bumps'] ?? null) && $offer['bumps'] !== []
            ? $offer['bumps']
            : (is_array($offer['bump'] ?? null) ? [$offer['bump']] : []);
        $product_id = max(0, (int) ($offer['productId'] ?? 0));
        // Several products: the buyer ticks any of these. The first one also stands as the page's product.
        $items = self::offer_items($offer['items'] ?? []);
        $multi = !empty($offer['multi']) && ($offer['source'] ?? '') === 'woocommerce';
        // Products written by hand can be several too.
        $custom_items = self::custom_items($offer['customItems'] ?? []);
        $custom_multi = !empty($offer['multi']) && ($offer['source'] ?? '') !== 'woocommerce' && $custom_items !== [];
        $variation_id = max(0, (int) ($offer['variationId'] ?? 0));
        if ($multi && $items !== []) {
            $product_id = $items[0]['productId'];
            $variation_id = $items[0]['variationId'];
        }
        $source = ($offer['source'] ?? '') === 'woocommerce' && $product_id > 0 ? 'woocommerce' : 'custom';
        $bumps = [];
        foreach (array_slice($raw_bumps, 0, 3) as $raw) {
            if (is_array($raw)) {
                $bumps[] = self::bump($raw, $source);
            }
        }
        // An older client edits only 'bump' and sends back the 'bumps' it read; a newer one
        // edits 'bumps' and may send back the old 'bump'. Compared with the saved page, the
        // field that changed is the one the client meant.
        if (is_array($offer['bump'] ?? null) && is_array($offer['bumps'] ?? null)) {
            $legacy = self::bump($offer['bump'], $source);
            if ($bumps === []) {
                $bumps = [$legacy];
            } elseif ($stored !== null) {
                $saved_list = is_array($stored['bumps'] ?? null) && $stored['bumps'] !== []
                    ? $stored['bumps']
                    : (is_array($stored['bump'] ?? null) ? [$stored['bump']] : []);
                $saved_first = isset($saved_list[0]) && is_array($saved_list[0]) ? self::bump($saved_list[0], $source) : self::bump([], $source);
                if (self::same_bump($legacy, $saved_first) === false && self::same_bump($bumps[0], $saved_first)) {
                    $bumps[0] = $legacy;
                }
            }
        }
        return [
            // Show the product's gallery under the main image (store products with several images).
            'gallery' => !array_key_exists('gallery', $offer) || !empty($offer['gallery']),
            // "Only 3 left", from the real stock, when it is at or below this number.
            'stockHint' => !empty($offer['stockHint']),
            'stockHintMax' => max(1, min(50, (int) ($offer['stockHintMax'] ?? 10))),
            'source' => $source,
            'productId' => $source === 'woocommerce' ? $product_id : 0,
            'variationId' => $source === 'woocommerce' ? $variation_id : 0,
            'multi' => $source === 'woocommerce' ? $multi && $items !== [] : $custom_multi,
            'items' => $source === 'woocommerce' ? $items : [],
            'customItems' => $custom_items,
            // The buyer picks the delivery area (and its charge) instead of it following the address.
            'shippingChoice' => !empty($offer['shippingChoice']),
            'shippingOptions' => self::shipping_options($offer['shippingOptions'] ?? []),
            'productName' => self::short($offer['productName'] ?? '', 180),
            'price' => self::money($offer['price'] ?? 0),
            'compareAt' => self::money($offer['compareAt'] ?? 0),
            // Quantity discounts: "buy 2 or more, save 50".
            'tiers' => \Bepari\Orders\Pricing::clean_tiers($offer['tiers'] ?? []),
            'shipping' => $default_shipping,
            'shippingDefault' => $default_shipping,
            // Delivery is free once the goods (after discounts) reach this amount. 0 turns it off.
            'freeShippingOver' => self::money($offer['freeShippingOver'] ?? 0),
            'shippingInside' => $inside,
            'shippingOutside' => $outside,
            'shippingZones' => $zones,
            // Delivery charge: these zones, the store's WooCommerce zones, or WooCommerce first and these when no zone matches.
            'shippingSource' => $source === 'woocommerce' && in_array($offer['shippingSource'] ?? '', ['woocommerce', 'auto'], true) ? (string) $offer['shippingSource'] : 'bepari',
            'imageUrl' => self::url($offer['imageUrl'] ?? ''),
            // Add-ons beside the order summary (up to 3); 'bump' stays as the first, for older readers.
            'bumps' => $bumps,
            'bump' => $bumps[0] ?? self::bump([], 'custom'),
            // One offer on the thank-you message, added to the same order with a tap.
            'upsell' => \Bepari\Orders\Upsell::clean($offer['upsell'] ?? [], $source === 'woocommerce'),
        ];
    }

    /**
     * The hand-written products of a several-products page. A row still being
     * typed (no name yet) is kept; the page leaves it out until it has one.
     *
     * @param mixed $items
     * @return list<array{id:int,name:string,price:float,regularPrice:float,imageUrl:string,selected:bool,required:bool}>
     */
    private static function custom_items($items): array {
        $out = [];
        foreach (array_slice((array) $items, 0, \Bepari\Orders\Cart::MAX_ITEMS) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? 0);
            while ($id <= 0 || isset($out[$id])) {
                $id = wp_rand(100000, 999999999);
            }
            $required = !empty($item['required']);
            $out[$id] = [
                'id' => $id,
                'name' => self::short($item['name'] ?? '', 180),
                'price' => self::money($item['price'] ?? 0),
                'regularPrice' => self::money($item['regularPrice'] ?? 0),
                'imageUrl' => self::url($item['imageUrl'] ?? ''),
                'selected' => $required || !empty($item['selected']),
                'required' => $required,
            ];
        }
        return array_values($out);
    }

    /**
     * The products of a several-products page: only ids and how each starts are saved.
     * A required product is always in the cart.
     *
     * @param mixed $items
     * @return list<array{productId:int,variationId:int,selected:bool,required:bool}>
     */
    private static function offer_items($items): array {
        $out = [];
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $product_id = max(0, (int) ($item['productId'] ?? 0));
            $variation_id = max(0, (int) ($item['variationId'] ?? 0));
            $key = $variation_id ?: $product_id;
            if ($product_id <= 0 || isset($out[$key])) {
                continue;
            }
            $required = !empty($item['required']);
            $out[$key] = ['productId' => $product_id, 'variationId' => $variation_id, 'selected' => $required || !empty($item['selected']), 'required' => $required];
        }
        return array_slice(array_values($out), 0, \Bepari\Orders\Cart::MAX_ITEMS);
    }

    /**
     * @param mixed $options
     * @return list<array{id:string,label:string,price:float}>
     */
    private static function shipping_options($options): array {
        $out = [];
        foreach (array_slice((array) $options, 0, \Bepari\Orders\Cart::MAX_AREAS) as $option) {
            if (!is_array($option)) {
                continue;
            }
            $id = sanitize_key((string) ($option['id'] ?? ''));
            if ($id === '' || isset($out[$id])) {
                $id = 'a_' . strtolower(wp_generate_password(6, false, false));
            }
            $out[$id] = [
                'id' => $id,
                'label' => self::short($option['label'] ?? '', 80),
                'price' => self::money($option['price'] ?? 0),
            ];
        }
        return array_values($out);
    }

    /**
     * @return list<array{id:string,label:string,price:float,districtIds:list<string>,upazilaIds:list<string>}>
     */
    private static function shipping_zones(array $offer, float $inside, float $outside, float $default): array {
        $zones = [];
        if (isset($offer['shippingZones']) && is_array($offer['shippingZones']) && $offer['shippingZones'] !== []) {
            foreach (array_slice($offer['shippingZones'], 0, 20) as $zone) {
                if (!is_array($zone)) {
                    continue;
                }
                $id = sanitize_key((string) ($zone['id'] ?? ''));
                if ($id === '') {
                    $id = 'z_' . wp_generate_password(6, false, false);
                }
                $districts = [];
                foreach ((array) ($zone['districtIds'] ?? []) as $did) {
                    $did = sanitize_text_field((string) $did);
                    if ($did !== '') {
                        $districts[] = $did;
                    }
                }
                $upazilas = [];
                foreach ((array) ($zone['upazilaIds'] ?? []) as $uid) {
                    $uid = sanitize_text_field((string) $uid);
                    if ($uid !== '') {
                        $upazilas[] = $uid;
                    }
                }
                $zones[] = [
                    'id' => $id,
                    'label' => self::short($zone['label'] ?? '', 80),
                    'price' => self::money($zone['price'] ?? $default),
                    'districtIds' => array_values(array_unique($districts)),
                    'upazilaIds' => array_values(array_unique($upazilas)),
                ];
            }
            return $zones;
        }
        // Migrate legacy inside/outside Dhaka into two zones.
        return [
            [
                'id' => 'inside_dhaka',
                'label' => 'Inside Dhaka',
                'price' => $inside,
                'districtIds' => ['47'],
                'upazilaIds' => [],
            ],
            [
                'id' => 'outside_dhaka',
                'label' => 'Outside Dhaka',
                'price' => $outside,
                'districtIds' => [],
                'upazilaIds' => [],
            ],
        ];
    }

    public static function ab(array $ab, bool $stored = false): array {
        $sections = [];
        foreach (array_slice((array) ($ab['sections'] ?? []), 0, 24) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $clean = self::section($section, $stored);
            if ($clean !== null && $clean['type'] !== 'order_form') {
                $sections[] = $clean;
            }
        }
        $split = (int) ($ab['split'] ?? 50);
        return [
            'enabled' => !empty($ab['enabled']),
            'split' => max(10, min(90, $split)),
            'sections' => $sections,
        ];
    }

    public static function checkout(array $checkout): array {
        $base = Templates::checkout('en');
        $fields = is_array($checkout['fields'] ?? null) ? $checkout['fields'] : [];
        foreach ($base['fields'] as $key => $field) {
            $incoming = is_array($fields[$key] ?? null) ? $fields[$key] : [];
            $enabled = array_key_exists('enabled', $incoming) ? !empty($incoming['enabled']) : $field['enabled'];
            $required = array_key_exists('required', $incoming) ? !empty($incoming['required']) : $field['required'];
            if (!$enabled) {
                $required = false;
            }
            $base['fields'][$key] = [
                'enabled' => $enabled,
                'required' => $required,
                // The page owner's own name for the field ('' = the standard one).
                'label' => self::short($incoming['label'] ?? '', 60),
            ];
        }
        $base['fields']['name']['enabled'] = true;
        $base['fields']['phone']['enabled'] = true;
        $base['fields']['name']['required'] = true;
        $base['fields']['phone']['required'] = true;

        $allowed = ['cod', 'manual_bkash', 'manual_nagad', 'sslcommerz'];
        $payments = [];
        foreach ((array) ($checkout['payments'] ?? []) as $method) {
            $method = sanitize_key((string) $method);
            if (in_array($method, $allowed, true) && !in_array($method, $payments, true)) {
                $payments[] = $method;
            }
        }
        $base['payments'] = $payments === [] ? ['cod'] : $payments;

        $position = (string) ($checkout['summaryPosition'] ?? 'right');
        $base['summaryPosition'] = in_array($position, ['left', 'right', 'bottom'], true) ? $position : 'right';

        $badges = [];
        foreach ((array) ($checkout['trustBadges'] ?? []) as $badge) {
            $badge = sanitize_key((string) $badge);
            if (in_array($badge, ['secure', 'cod', 'delivery'], true) && !in_array($badge, $badges, true)) {
                $badges[] = $badge;
            }
        }
        $base['trustBadges'] = $badges;
        $base['deliveryNote'] = self::long($checkout['deliveryNote'] ?? '', 300);
        // Where the buyer lands after ordering: below on this page, a clean screen of its own, or a WordPress page.
        $thanks = is_array($checkout['thanks'] ?? null) ? $checkout['thanks'] : [];
        $thanks_mode = in_array($thanks['mode'] ?? '', ['separate', 'page'], true) ? $thanks['mode'] : 'same';
        $base['thanks'] = ['mode' => $thanks_mode, 'pageId' => max(0, (int) ($thanks['pageId'] ?? 0))];
        // One short line right under the order button, for example "Pay when it arrives."
        $base['assurance'] = self::short($checkout['assurance'] ?? '', 120);
        // A coupon field, offered only for a WooCommerce product.
        $base['coupon'] = !empty($checkout['coupon']);
        // Two steps: the buyer's details first, then payment.
        $base['multiStep'] = !empty($checkout['multiStep']);
        // An advance (the delivery charge or a set amount) by bKash or Nagad before a COD order is accepted.
        $base['advance'] = \Bepari\Orders\Advance::clean($checkout['advance'] ?? []);
        // A discount for paying everything now (bKash, Nagad or online).
        $base['prepaid'] = \Bepari\Orders\Prepaid::clean($checkout['prepaid'] ?? []);
        $base['customFields'] = self::custom_fields($checkout['customFields'] ?? []);
        $base['fieldOrder'] = self::field_order($checkout['fieldOrder'] ?? [], $base['customFields']);
        return $base;
    }

    /**
     * @return array{title:string,headers:list<string>,rows:list<list<string>>,note:string}
     */
    private static function table(array $props): array {
        $headers = [];
        foreach (array_slice((array) ($props['headers'] ?? []), 0, 6) as $header) {
            $headers[] = self::short($header, 60);
        }
        if ($headers === []) {
            $headers = [''];
        }
        $width = count($headers);
        $rows = [];
        foreach (array_slice((array) ($props['rows'] ?? []), 0, 20) as $row) {
            $cells = [];
            $row = array_values((array) $row);
            for ($i = 0; $i < $width; $i++) {
                $cells[] = self::short($row[$i] ?? '', 80);
            }
            $rows[] = $cells;
        }
        return [
            'title' => self::short($props['title'] ?? ''),
            'headers' => $headers,
            'rows' => $rows,
            'note' => self::long($props['note'] ?? '', 300),
        ];
    }

    /**
     * Formatted text, kept to a few safe tags. Links get rel="noopener".
     */
    /** A section's own HTML id: letters, digits, - and _, starting with a letter. "bpr-" is Bepari's. */
    public static function anchor($raw): string {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', is_scalar($raw) ? (string) $raw : '') ?? '';
        $id = substr(ltrim($id, '0123456789_-'), 0, 60);
        return preg_match('/^bpr[-_]/i', $id) ? '' : $id;
    }

    /** Up to ten extra CSS classes, space separated. */
    public static function classes($raw): string {
        $list = preg_split('/[\s,]+/', is_scalar($raw) ? (string) $raw : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $list = array_filter(array_map(static fn($class) => substr(sanitize_html_class(ltrim($class, '.')), 0, 60), $list));
        return implode(' ', array_slice(array_values(array_unique($list)), 0, 10));
    }

    /** Column layouts and how many columns each has; widths are in the page CSS. */
    public const COLUMN_LAYOUTS = ['1' => 1, '1-1' => 2, '2-1' => 2, '1-2' => 2, '1-1-1' => 3, '1-1-1-1' => 4];
    public const COLUMN_BLOCKS = 8;
    public const COLUMN_GAPS = ['small', 'normal', 'large'];
    public const COLUMN_CARDS = ['', 'line', 'soft', 'shadow'];
    /** Icons for the "icon and text" block; the drawings live in the renderer. */
    public const COLUMN_ICONS = ['check', 'star', 'heart', 'bolt', 'gift', 'cod', 'ret', 'delivery', 'genuine', 'secure', 'support'];

    /**
     * @return array{title:string,layout:string,mobileReverse:bool,align:string,columns:list<array{blocks:list<array<string, mixed>>}>}
     */
    private static function columns(array $props): array {
        $layout = (string) ($props['layout'] ?? '1-1');
        $layout = isset(self::COLUMN_LAYOUTS[$layout]) ? $layout : '1-1';
        $raw = array_values((array) ($props['columns'] ?? []));
        $columns = [];
        for ($i = 0; $i < self::COLUMN_LAYOUTS[$layout]; $i++) {
            $blocks = [];
            $column = is_array($raw[$i] ?? null) ? $raw[$i] : [];
            foreach (array_slice((array) ($column['blocks'] ?? []), 0, self::COLUMN_BLOCKS) as $block) {
                $clean = self::column_block($block);
                if ($clean !== null) {
                    $blocks[] = $clean;
                }
            }
            $columns[] = ['blocks' => $blocks];
        }
        return [
            'title' => self::short($props['title'] ?? ''),
            'layout' => $layout,
            // On phones, the last column first (a picture above its text, say).
            'mobileReverse' => !empty($props['mobileReverse']),
            'align' => ($props['align'] ?? '') === 'center' ? 'center' : 'top',
            // Space between the columns, and an optional card look for each one.
            'gap' => in_array($props['gap'] ?? '', self::COLUMN_GAPS, true) ? $props['gap'] : 'normal',
            'card' => in_array($props['card'] ?? '', self::COLUMN_CARDS, true) ? (string) ($props['card'] ?? '') : '',
            'columns' => $columns,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function column_block($block): ?array {
        if (!is_array($block)) {
            return null;
        }
        return match ((string) ($block['type'] ?? '')) {
            'text' => ['type' => 'text', 'body' => self::rich($block['body'] ?? '')],
            'image' => [
                'type' => 'image',
                'url' => self::url($block['url'] ?? ''),
                'alt' => self::short($block['alt'] ?? '', 120),
                // Optional: the picture is a link (order form, part of the page, or a web address).
                'link' => ((string) ($block['link'] ?? '')) !== '' ? self::link($block['link']) : '',
            ],
            'badge' => [
                'type' => 'badge',
                'text' => self::short($block['text'] ?? '', 40),
                'tone' => in_array($block['tone'] ?? '', ['brand', 'success', 'danger'], true) ? $block['tone'] : 'brand',
            ],
            'spacer' => ['type' => 'spacer', 'size' => in_array($block['size'] ?? '', ['s', 'm', 'l'], true) ? $block['size'] : 'm'],
            'button' => ['type' => 'button', 'label' => self::short($block['label'] ?? '', 40), 'link' => self::link($block['link'] ?? '')],
            'html' => ['type' => 'html', 'html' => self::html($block['html'] ?? '')],
            'shortcode' => ['type' => 'shortcode', 'code' => self::shortcode($block['code'] ?? '')],
            'heading' => ['type' => 'heading', 'text' => self::short($block['text'] ?? '', 120)],
            'icon' => [
                'type' => 'icon',
                'icon' => in_array($block['icon'] ?? '', self::COLUMN_ICONS, true) ? $block['icon'] : 'check',
                'title' => self::short($block['title'] ?? '', 80),
                'text' => self::short($block['text'] ?? '', 300),
            ],
            'video' => ['type' => 'video', 'url' => self::video_url($block['url'] ?? '')],
            'divider' => ['type' => 'divider'],
            default => null,
        };
    }

    /** A button goes to the order form, another part of the page (#name), or a web address. */
    private static function link($value): string {
        $link = trim((string) $value);
        if ($link === '') {
            return '#bpr-order';
        }
        if (preg_match('/^#[A-Za-z][\w-]*$/', $link)) {
            return $link;
        }
        $url = self::url($link);
        return $url !== '' ? $url : '#bpr-order';
    }

    /** One or more shortcodes as typed: text only, starting with "[". */
    public static function shortcode($value): string {
        $code = trim(wp_strip_all_tags((string) $value));
        $code = bepari_clip($code, 1000);
        return str_starts_with($code, '[') ? $code : '';
    }

    public static function rich($value): string {
        $allowed = [
            'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [],
            'ul' => [], 'ol' => [], 'li' => [], 'h3' => [], 'h4' => [], 'blockquote' => [],
            'a' => ['href' => true, 'target' => true, 'rel' => true],
        ];
        $html = wp_kses(bepari_clip((string) $value, 8000), $allowed, ['http', 'https', 'mailto', 'tel']);
        $html = (string) preg_replace('/<a /i', '<a rel="noopener" ', $html);
        $html = (string) preg_replace('/(<a [^>]*)rel="noopener" ([^>]*rel=)/i', '$1$2', $html);
        return trim($html);
    }

    public const CUSTOM_TYPES = ['text', 'textarea', 'select', 'date'];
    public const STANDARD_ORDER = ['name', 'phone', 'email', 'area', 'address', 'note'];

    /**
     * Fields the page owner adds to the order form (up to 5): a label, a kind
     * (text, long text, a choice from a list, a date) and whether it is required.
     *
     * @param mixed $raw
     * @return list<array{id:string,label:string,type:string,options:list<string>,required:bool}>
     */
    public static function custom_fields($raw): array {
        $out = [];
        $seen = [];
        foreach (array_slice((array) $raw, 0, 20) as $field) {
            if (!is_array($field) || count($out) >= 5) {
                continue;
            }
            $label = self::short($field['label'] ?? '', 60);
            if ($label === '') {
                continue;
            }
            $id = sanitize_key((string) ($field['id'] ?? ''));
            if (!preg_match('/^c_[a-z0-9]{4,12}$/', $id) || isset($seen[$id])) {
                $id = 'c_' . strtolower(wp_generate_password(6, false, false));
            }
            $seen[$id] = true;
            $type = in_array($field['type'] ?? '', self::CUSTOM_TYPES, true) ? (string) $field['type'] : 'text';
            $options = [];
            if ($type === 'select') {
                foreach (array_slice((array) ($field['options'] ?? []), 0, 20) as $option) {
                    $option = self::short($option, 60);
                    if ($option !== '' && !in_array($option, $options, true)) {
                        $options[] = $option;
                    }
                }
                if ($options === []) {
                    $type = 'text';
                }
            }
            $out[] = ['id' => $id, 'label' => $label, 'type' => $type, 'options' => $options, 'required' => !empty($field['required'])];
        }
        return $out;
    }

    /**
     * The order of the form's fields. Division, district and upazila move together as "area".
     *
     * @param mixed $raw
     * @return list<string>
     */
    public static function field_order($raw, array $custom): array {
        $all = array_merge(self::STANDARD_ORDER, array_column($custom, 'id'));
        $order = [];
        foreach ((array) $raw as $key) {
            $key = sanitize_key((string) $key);
            if (in_array($key, $all, true) && !in_array($key, $order, true)) {
                $order[] = $key;
            }
        }
        foreach ($all as $key) {
            if (!in_array($key, $order, true)) {
                $order[] = $key;
            }
        }
        return $order;
    }

    private static function short($value, int $limit = 120): string {
        $text = sanitize_text_field((string) $value);
        return bepari_clip($text, $limit);
    }

    private static function long($value, int $limit = 800): string {
        $text = sanitize_textarea_field((string) $value);
        return bepari_clip($text, $limit);
    }

    private static function html($value, bool $stored = false): string {
        unset($stored);
        $html = bepari_clip(trim((string) $value), 20000);
        if ($html === '') {
            return '';
        }
        $allowed = wp_kses_allowed_html('post');
        $allowed['iframe'] = [
            'src' => true,
            'width' => true,
            'height' => true,
            'frameborder' => true,
            'allow' => true,
            'allowfullscreen' => true,
            'loading' => true,
            'referrerpolicy' => true,
            'title' => true,
            'style' => true,
            'class' => true,
        ];
        foreach (['div', 'span', 'section', 'p', 'h1', 'h2', 'h3', 'h4', 'a', 'img', 'ul', 'ol', 'li', 'table', 'tr', 'td', 'th'] as $tag) {
            if (!isset($allowed[$tag])) {
                $allowed[$tag] = [];
            }
            $allowed[$tag]['style'] = true;
            $allowed[$tag]['class'] = true;
        }
        $clean = wp_kses($html, $allowed);
        return self::filter_iframes($clean);
    }

    public static function clean_html(string $html): string {
        return self::html($html, false);
    }

    private static function filter_iframes(string $html): string {
        if ($html === '' || stripos($html, '<iframe') === false) {
            return $html;
        }
        $ok = [
            'www.youtube.com',
            'youtube.com',
            'www.youtube-nocookie.com',
            'youtube-nocookie.com',
            'player.vimeo.com',
        ];
        $wrapped = '<div id="bepari-html-root">' . $html . '</div>';
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return (string) preg_replace('/<iframe\b[^>]*>.*?<\/iframe>|<iframe\b[^>]*>?/is', '', $html);
        }
        $iframes = $dom->getElementsByTagName('iframe');
        $remove = [];
        foreach ($iframes as $iframe) {
            if (!$iframe instanceof \DOMElement) {
                continue;
            }
            $src = $iframe->getAttribute('src');
            $host = strtolower((string) (wp_parse_url(html_entity_decode($src, ENT_QUOTES | ENT_HTML5), PHP_URL_HOST) ?? ''));
            if (!in_array($host, $ok, true)) {
                $remove[] = $iframe;
                continue;
            }
            $iframe->setAttribute('loading', 'lazy');
            $iframe->removeAttribute('style');
        }
        foreach ($remove as $node) {
            $node->parentNode?->removeChild($node);
        }
        $root = $dom->getElementById('bepari-html-root');
        if (!$root) {
            return '';
        }
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }

    private static function url($value): string {
        $url = esc_url_raw((string) $value);
        if ($url === '' || !wp_http_validate_url($url)) {
            return '';
        }
        return $url;
    }

    private static function money($value): float {
        $number = round((float) $value, 2);
        if ($number < 0) {
            return 0.0;
        }
        if ($number > 10000000) {
            return 10000000.0;
        }
        return $number;
    }

    private static function datetime($value): string {
        $value = sanitize_text_field((string) $value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value)) {
            return '';
        }
        return substr($value, 0, 16);
    }

    public const TRUST_KEYS = ['cod', 'ret', 'delivery', 'genuine', 'secure', 'support'];

    /** @return list<array{key: string, text: string}> */
    private static function trust_badges($value): array {
        $out = [];
        foreach (is_array($value) ? $value : [] as $row) {
            $key = is_array($row) ? (string) ($row['key'] ?? '') : '';
            if (!in_array($key, self::TRUST_KEYS, true) || isset($out[$key])) {
                continue;
            }
            $out[$key] = ['key' => $key, 'text' => self::short($row['text'] ?? '', 40)];
        }
        return array_values($out);
    }

    private static function lines($value, int $max): array {
        $lines = is_array($value) ? $value : preg_split('/\r\n|\r|\n/', (string) $value);
        $clean = [];
        foreach ($lines as $line) {
            $line = self::short($line, 160);
            if ($line === '') {
                continue;
            }
            $clean[] = $line;
            if (count($clean) >= $max) {
                break;
            }
        }
        return $clean;
    }

    private static function gallery_images($items): array {
        $clean = [];
        foreach ((array) $items as $item) {
            $url = self::url(is_array($item) ? ($item['url'] ?? '') : $item);
            if ($url === '') {
                continue;
            }
            $clean[] = ['url' => $url, 'alt' => is_array($item) ? self::short($item['alt'] ?? '', 120) : ''];
            if (count($clean) >= 8) {
                break;
            }
        }
        return $clean;
    }

    private static function video_reviews($items): array {
        $clean = [];
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = self::video_url($item['url'] ?? '');
            $name = self::short($item['name'] ?? '', 60);
            if ($url === '' && $name === '') {
                continue;
            }
            $clean[] = ['name' => $name, 'url' => $url, 'text' => self::short($item['text'] ?? '', 160)];
            if (count($clean) >= 6) {
                break;
            }
        }
        return $clean;
    }

    /** A Messenger page name from a bare name or a m.me / facebook.com link. */
    private static function messenger($value): string {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if (str_contains($value, '/')) {
            $path = (string) wp_parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_PATH);
            $parts = array_values(array_filter(explode('/', $path)));
            $value = $parts ? (string) end($parts) : '';
        }
        return substr(preg_replace('/[^A-Za-z0-9._-]/', '', $value) ?? '', 0, 80);
    }

    /** Only YouTube and Vimeo links are kept; anything else is dropped. */
    private static function video_url($value): string {
        $url = self::url($value);
        if ($url === '') {
            return '';
        }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^(www|m)\./', '', $host) ?? '';
        $allowed = ['youtube.com', 'youtu.be', 'youtube-nocookie.com', 'vimeo.com', 'player.vimeo.com'];
        return in_array($host, $allowed, true) ? $url : '';
    }

    private static function compare_rows($items): array {
        $clean = [];
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [
                'label' => self::short($item['label'] ?? '', 80),
                'us' => self::short($item['us'] ?? '', 30),
                'them' => self::short($item['them'] ?? '', 30),
            ];
            if ($row['label'] === '' && $row['us'] === '' && $row['them'] === '') {
                continue;
            }
            $clean[] = $row;
            if (count($clean) >= 8) {
                break;
            }
        }
        return $clean;
    }

    private static function pairs($items, string $a, string $b, int $max): array {
        $clean = [];
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $left = self::short($item[$a] ?? '');
            $right = self::long($item[$b] ?? '');
            if ($left === '' && $right === '') {
                continue;
            }
            $clean[] = [$a => $left, $b => $right];
            if (count($clean) >= $max) {
                break;
            }
        }
        return $clean;
    }

    private static function reviews($items): array {
        $clean = [];
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = self::short($item['name'] ?? '');
            $text = self::long($item['text'] ?? '');
            if ($name === '' && $text === '') {
                continue;
            }
            $rating = (int) ($item['rating'] ?? 5);
            $clean[] = [
                'name' => $name,
                'text' => $text,
                'rating' => max(1, min(5, $rating)),
                'verified' => !empty($item['verified']),
                // A buyer's photo, when the review came with one.
                'imageUrl' => self::url($item['imageUrl'] ?? ''),
            ];
            if (count($clean) >= 8) {
                break;
            }
        }
        return $clean;
    }
}
