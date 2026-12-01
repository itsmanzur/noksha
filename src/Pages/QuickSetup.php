<?php
/**
 * A page from a few plain answers: what is sold, the delivery charge and a
 * colour. Meant for someone who has never built a page.
 *
 * Only the seller's own words and store data go on the page. A template's
 * sample text (another product, invented reviews) is never copied. The page is
 * a draft until the seller publishes it.
 *
 * @package Noksha
 */

namespace Noksha\Pages;

use Noksha\Catalog\WcProduct;
use Noksha\Catalog\WcSuggest;
use Noksha\I18n\Catalog;
use Noksha\Orders\Cart;
use Noksha\Payments\Manager;

final class QuickSetup {
    /** Colour looks the seller can pick from; each is a template's colours. */
    public const DESIGNS = ['single', 'fashion', 'food', 'health', 'home', 'beauty', 'gadget'];

    /**
     * @param array<string, mixed> $input source ('woocommerce'|'custom'), productIds, name, price,
     *                                    compareAt, imageUrl, description, title, inside, outside,
     *                                    shortForm, design, language.
     * @return int|\WP_Error The new draft page id.
     */
    public static function create(array $input) {
        $lang = ($input['language'] ?? '') === 'bn' ? 'bn' : 'en';
        $bn = $lang === 'bn';
        $word = static fn(string $en, string $bangla): string => $bn ? $bangla : $en;
        $from_store = ($input['source'] ?? '') === 'woocommerce';

        $products = $from_store ? self::products((array) ($input['productIds'] ?? [])) : [];
        $name = sanitize_text_field((string) ($input['name'] ?? ''));
        $price = round((float) ($input['price'] ?? 0), 2);
        if ($from_store && $products === []) {
            return self::error('noksha_quick_product', $word('Choose at least one product.', 'অন্তত একটি পণ্য বেছে নিন।'));
        }
        if (!$from_store && $name === '') {
            return self::error('noksha_quick_name', $word('Write the product name.', 'পণ্যের নাম লিখুন।'));
        }
        if (!$from_store && $price <= 0) {
            return self::error('noksha_quick_price', $word('Write the price.', 'দাম লিখুন।'));
        }

        $several = count($products) > 1;
        $suggest = count($products) === 1 ? WcSuggest::for_product($products[0]->get_id()) : null;
        $suggest = is_array($suggest) ? $suggest : null;
        $title = sanitize_text_field((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = $several
                ? $word('Our products', 'আমাদের পণ্য')
                : ($from_store ? $products[0]->get_name() : $name);
        }

        $page_id = Repository::create('single', $lang, $title);
        if (is_wp_error($page_id)) {
            return $page_id;
        }
        $doc = Repository::payload($page_id);

        $inside = max(0.0, round((float) ($input['inside'] ?? 0), 2));
        $outside = max(0.0, round((float) ($input['outside'] ?? 0), 2));
        $short_form = !empty($input['shortForm']);
        $offer = $doc['offer'];
        $offer['shippingInside'] = $inside;
        $offer['shippingOutside'] = $outside;
        $offer['shipping'] = $outside;
        $offer['shippingDefault'] = $outside;
        $offer['shippingZones'] = [
            ['id' => 'inside_dhaka', 'label' => 'Inside Dhaka', 'price' => $inside, 'districtIds' => ['47'], 'upazilaIds' => []],
            ['id' => 'outside_dhaka', 'label' => 'Outside Dhaka', 'price' => $outside, 'districtIds' => [], 'upazilaIds' => []],
        ];
        // The short form has no district lists, so the buyer picks the area itself.
        $offer['shippingChoice'] = $short_form;
        $offer['shippingOptions'] = [];

        if (!$from_store) {
            $image = esc_url_raw((string) ($input['imageUrl'] ?? ''));
            $compare = round((float) ($input['compareAt'] ?? 0), 2);
            $offer['source'] = 'custom';
            $offer['productName'] = $name;
            $offer['price'] = $price;
            $offer['compareAt'] = $compare > $price ? $compare : 0;
            $offer['imageUrl'] = $image;
        } else {
            $offer['source'] = 'woocommerce';
            $offer['productId'] = $products[0]->get_id();
            $offer['variationId'] = 0;
            if ($several) {
                $offer['multi'] = true;
                $offer['items'] = self::items($products);
            }
        }

        $checkout = $doc['checkout'];
        if ($short_form) {
            foreach (['division', 'district', 'upazila'] as $field) {
                $checkout['fields'][$field] = ['enabled' => false, 'required' => false];
            }
        }
        // Cash on delivery, and the wallets already set up under Payments.
        $checkout['payments'] = array_values(array_unique(array_merge(
            ['cod'],
            (new Manager())->available(['manual_bkash', 'manual_nagad'])
        )));
        // The template's note promises delivery times the seller never gave.
        $checkout['deliveryNote'] = '';

        $description = sanitize_textarea_field((string) ($input['description'] ?? ''));
        $sections = [
            self::section('hero', [
                'eyebrow' => '',
                'title' => $several ? $title : ($suggest['hero']['title'] ?? $name),
                'subtitle' => ($suggest['hero']['subtitle'] ?? '') !== ''
                    ? $suggest['hero']['subtitle']
                    : $word('Pay in cash when the parcel arrives.', 'পার্সেল হাতে পেয়ে টাকা দিন।'),
                'imageUrl' => '',
                'buttonLabel' => $word('Order now', 'এখনই অর্ডার'),
            ]),
        ];
        if (!empty($suggest['benefits'])) {
            $sections[] = self::section('benefits', ['title' => $word('Why this product', 'এই পণ্যের বৈশিষ্ট্য'), 'items' => $suggest['benefits']]);
        }
        $text = $suggest !== null ? (string) $suggest['info']['text'] : $description;
        $bullets = $suggest !== null ? (array) $suggest['info']['bullets'] : [];
        if ($text !== '' || $bullets !== []) {
            $sections[] = self::section('product', [
                'title' => $word('Details', 'বিস্তারিত'),
                'text' => $text,
                'imageUrl' => '',
                'bullets' => $bullets,
            ]);
        }
        if (!empty($suggest['reviews'])) {
            $sections[] = self::section('reviews', ['title' => $word('From customers', 'যারা নিয়েছেন'), 'items' => $suggest['reviews']]);
        }
        $money = static fn(float $amount): string => $amount > 0 ? Renderer::money($amount, $lang) : $word('free', 'ফ্রি');
        $sections[] = self::section('faq', [
            'title' => $word('Questions', 'সাধারণ প্রশ্ন'),
            'items' => [
                [
                    'q' => $word('How much is delivery?', 'ডেলিভারি চার্জ কত?'),
                    'a' => Catalog::line($lang, 'area_inside') . ': ' . $money($inside) . ($bn ? '। ' : '. ')
                        . Catalog::line($lang, 'area_outside') . ': ' . $money($outside) . ($bn ? '।' : '.'),
                ],
                [
                    'q' => $word('When do I pay?', 'টাকা কখন দেব?'),
                    'a' => $word('You can pay in cash when the parcel reaches you.', 'পার্সেল হাতে পাওয়ার সময় নগদ টাকা দিতে পারবেন।'),
                ],
            ],
        ]);
        $sections[] = self::section('order_form', [
            'title' => $word('Order now', 'অর্ডার করুন'),
            'buttonLabel' => $word('Place order', 'অর্ডার কনফার্ম করুন'),
        ]);

        $design = sanitize_key((string) ($input['design'] ?? 'single'));
        $look = Niches::has($design) ? Niches::build($design, $lang) : null;

        $saved = Repository::update($page_id, [
            'status' => 'draft',
            'offer' => $offer,
            'checkout' => $checkout,
            'sections' => $sections,
            'tokens' => $look['tokens'] ?? null,
            'motion' => $look['motion'] ?? 'simple',
        ]);
        if (is_wp_error($saved)) {
            wp_delete_post($page_id, true);
            return $saved;
        }
        return (int) $page_id;
    }

    /**
     * The chosen store products that can be sold on a page.
     *
     * @return list<\WC_Product>
     */
    private static function products(array $ids): array {
        if (!WcProduct::active()) {
            return [];
        }
        $out = [];
        foreach (array_slice(array_unique(array_filter(array_map('intval', $ids))), 0, Cart::MAX_ITEMS) as $id) {
            $product = wc_get_product($id);
            if ($product && $product->get_status() === 'publish' && in_array($product->get_type(), ['simple', 'variable'], true)
                && $product->is_purchasable() && (float) $product->get_price() > 0) {
                $out[] = $product;
            }
        }
        return $out;
    }

    /**
     * Cards for a several-products page: a product with options gives one per option.
     *
     * @param list<\WC_Product> $products
     * @return list<array{productId:int,variationId:int,selected:bool}>
     */
    private static function items(array $products): array {
        $items = [];
        foreach ($products as $product) {
            $options = $product->is_type('variable') ? $product->get_children() : [0];
            foreach ($options as $variation_id) {
                $items[] = [
                    'productId' => $product->get_id(),
                    'variationId' => (int) $variation_id,
                    'selected' => $items === [],
                ];
            }
        }
        return array_slice($items, 0, Cart::MAX_ITEMS);
    }

    /** @return array<string, mixed> */
    private static function section(string $type, array $props): array {
        return [
            'id' => 's_' . wp_generate_password(8, false, false),
            'type' => $type,
            'hidden' => false,
            'props' => $props,
            'style' => [],
        ];
    }

    private static function error(string $code, string $message): \WP_Error {
        return new \WP_Error($code, $message, ['status' => 400]);
    }
}
