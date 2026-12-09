<?php
/**
 * What a seller should look at before a page goes live.
 *
 * Returns codes, not sentences: the editor words them in the admin's language
 * and offers a button that goes to the place to fix each one.
 *
 * - error: buyers cannot order, so publishing waits.
 * - warn:  the page works, but something is probably not what the seller wants.
 *
 * @package Bepari
 */

namespace Bepari\Pages;

use Bepari\Catalog\WcProduct;
use Bepari\Options;
use Bepari\Orders\Cart;
use Bepari\Payments\Manager;

final class Checkup {
    /** Shorter texts ("500 ml") could easily be the seller's own. */
    private const SAMPLE_MIN = 12;

    /** Where sample text lives, by section type: prop name, and the keys of its list rows. */
    private const SAMPLE_FIELDS = [
        'hero' => ['title' => [], 'subtitle' => []],
        'product' => ['title' => [], 'text' => [], 'bullets' => []],
        'benefits' => ['items' => ['text']],
        'reviews' => ['items' => ['text']],
        'faq' => ['items' => ['a']],
        'guarantee' => ['title' => [], 'text' => []],
        'compare' => ['rows' => ['label']],
    ];

    /**
     * @param array<string, mixed> $doc Cleaned page document with a resolved offer.
     * @return list<array<string, mixed>>
     */
    public static function run(array $doc): array {
        $issues = [];
        $offer = $doc['offer'];
        $sections = array_values(array_filter($doc['sections'], static fn($section) => empty($section['hidden'])));
        $add = static function (string $code, string $level, array $more = []) use (&$issues): void {
            $issues[] = ['code' => $code, 'level' => $level] + $more;
        };

        if (array_filter($sections, static fn($section) => $section['type'] === 'order_form') === []) {
            $add('no_order_form', 'error');
        }

        if (WcProduct::is_wc_offer($offer)) {
            if (empty($offer['wc']['available'])) {
                $add('product_unavailable', 'error', ['tab' => 'offer']);
            } elseif (Cart::is_multi($offer)) {
                $gone = count(array_filter($offer['items'], static fn($item) => empty($item['available'])));
                if ($gone > 0) {
                    $add('items_unavailable', 'warn', ['tab' => 'offer', 'count' => $gone]);
                }
            }
        } else {
            $prices = Cart::is_multi($offer) ? array_column($offer['items'], 'price') : [$offer['price']];
            if ($prices === [] || min(array_map('floatval', $prices)) <= 0) {
                $add('no_price', 'warn', ['tab' => 'offer']);
            }
            $has_photo = (string) $offer['imageUrl'] !== '' || array_filter($sections, static fn($section) => (string) ($section['props']['imageUrl'] ?? '') !== '') !== [];
            if (!$has_photo) {
                $add('no_photo', 'warn', ['tab' => 'offer']);
            }
        }

        $wanted = $doc['checkout']['payments'];
        $ready = (new Manager())->available($wanted);
        if ($ready === []) {
            $add('no_payment', 'error', ['screen' => 'payments']);
        } else {
            foreach (array_diff($wanted, $ready) as $method) {
                $add('payment_not_ready', 'warn', ['screen' => 'payments', 'method' => $method]);
            }
        }

        if (($doc['checkout']['advance']['mode'] ?? 'off') !== 'off' && \Bepari\Orders\Advance::wallets() === []) {
            $add('advance_no_wallet', 'warn', ['screen' => 'payments']);
        }

        if (WcProduct::is_wc_offer($offer) && \Bepari\Shipping\WcRates::source($offer) !== 'bepari') {
            // The store's own delivery zones decide; nothing to check here.
        } else {
            $areas = Cart::areas($offer, (string) $doc['language']);
            $charges = $areas !== []
                ? array_column($areas, 'price')
                : [(float) $offer['shippingInside'], (float) $offer['shippingOutside']];
            if (array_sum($charges) <= 0) {
                $add('free_delivery', 'warn', ['tab' => 'delivery']);
            }
        }

        $samples = self::samples();
        foreach ($sections as $section) {
            $type = (string) $section['type'];
            if (isset($samples[$type]) && array_intersect(self::texts($type, $section['props']), $samples[$type]) !== []) {
                $add('sample_text', 'warn', ['sectionId' => $section['id'], 'sectionType' => $type]);
            }
            if ($type === 'whatsapp' && (string) ($section['props']['number'] ?? '') === '' && (string) (Options::settings()['whatsapp'] ?? '') === '') {
                $add('whatsapp_no_number', 'warn', ['sectionId' => $section['id']]);
            }
        }

        // Errors first.
        usort($issues, static fn($a, $b) => ($a['level'] === 'error' ? 0 : 1) <=> ($b['level'] === 'error' ? 0 : 1));
        return $issues;
    }

    /**
     * Every built-in template's own words, by section type.
     *
     * @return array<string, list<string>>
     */
    private static function samples(): array {
        $out = [];
        foreach (Templates::ids() as $template) {
            foreach (['en', 'bn'] as $lang) {
                $doc = Templates::make($template, $lang);
                foreach ($doc['sections'] as $section) {
                    $type = (string) $section['type'];
                    // Cleaned like a saved page, so the two compare equal.
                    $clean = Sanitizer::section($section + ['id' => 's_sample'], true);
                    if ($clean !== null && isset(self::SAMPLE_FIELDS[$type])) {
                        $out[$type] = array_merge($out[$type] ?? [], self::texts($type, $clean['props']));
                    }
                }
            }
        }
        return array_map(static fn($list) => array_values(array_unique($list)), $out);
    }

    /** @return list<string> */
    private static function texts(string $type, array $props): array {
        $found = [];
        foreach (self::SAMPLE_FIELDS[$type] ?? [] as $prop => $keys) {
            foreach ((array) ($props[$prop] ?? []) as $value) {
                if (is_array($value)) {
                    foreach ($keys as $key) {
                        $found[] = (string) ($value[$key] ?? '');
                    }
                } else {
                    $found[] = (string) $value;
                }
            }
        }
        return array_values(array_filter($found, static fn($text) => bepari_clip($text, self::SAMPLE_MIN - 1) !== $text));
    }
}
