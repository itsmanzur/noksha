<?php
/**
 * Creates the store data the browser tests need, and writes where it is to
 * the JSON file named in the BPR_E2E_OUT environment variable.
 *
 * Run with: wp eval-file wp-content/plugins/bepari/tests/e2e/fixture.php
 * Remove with: wp eval-file wp-content/plugins/bepari/tests/e2e/teardown.php
 *
 * @package Bepari
 */

use Bepari\Pages\Repository as Pages;

if (!defined('ABSPATH')) {
    exit(1);
}

$out = getenv('BPR_E2E_OUT');
if (!$out) {
    fwrite(STDERR, "Set BPR_E2E_OUT to the JSON file to write.\n");
    exit(1);
}

/**
 * A small coloured picture in the media library, so the gallery has real images.
 */
function bpr_e2e_image(string $name, array $rgb): int {
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $upload = wp_upload_dir();
    $path = trailingslashit($upload['path']) . $name . '.png';
    $image = imagecreatetruecolor(400, 400);
    imagefill($image, 0, 0, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
    imagepng($image, $path);
    $id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit'], $path);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $path));
    return (int) $id;
}

$images = [
    bpr_e2e_image('bpr-e2e-front', [200, 60, 60]),
    bpr_e2e_image('bpr-e2e-back', [60, 160, 80]),
    bpr_e2e_image('bpr-e2e-detail', [60, 90, 200]),
    bpr_e2e_image('bpr-e2e-variation', [230, 190, 40]),
];

// A shirt in two sizes, both for sale, with a description, a material, three pictures and reviews.
$shirt = new WC_Product_Variable();
$shirt->set_name('E2E Shirt');
$shirt->set_status('publish');
$shirt->set_short_description('A soft everyday shirt that keeps its shape wash after wash.');
$shirt->set_description('<p>Made from combed cotton.</p><ul><li>Soft combed cotton</li><li>Machine washable</li><li>Does not shrink</li></ul>');
$shirt->set_image_id($images[0]);
$shirt->set_gallery_image_ids([$images[1], $images[2]]);
$size = new WC_Product_Attribute();
$size->set_name('Size');
$size->set_options(['S', 'L']);
$size->set_visible(true);
$size->set_variation(true);
$material = new WC_Product_Attribute();
$material->set_name('Material');
$material->set_options(['Combed cotton']);
$material->set_visible(true);
$material->set_variation(false);
$shirt->set_attributes([$size, $material]);
$shirt_id = $shirt->save();
$variations = [];
foreach (['S' => ['500', 5], 'L' => ['650', 3]] as $label => [$price, $stock]) {
    $variation = new WC_Product_Variation();
    $variation->set_parent_id($shirt_id);
    $variation->set_attributes(['size' => $label]);
    $variation->set_regular_price($price);
    $variation->set_manage_stock(true);
    $variation->set_stock_quantity($stock);
    $variation->set_status('publish');
    if ($label === 'L') {
        $variation->set_image_id($images[3]);
    }
    $variations[$label] = $variation->save();
}
WC_Product_Variable::sync($shirt_id);

// Reviews: two that count (one from a verified buyer), a 3-star one and one still waiting.
foreach ([
    ['Nasrin', 'Fits well and the cotton feels great.', 5, 1, true],
    ['Imran', 'Good shirt, delivery took two days.', 4, 1, false],
    ['Rupa', 'It is fine, nothing special.', 3, 1, false],
    ['Karim', 'Waiting for approval, should not show.', 5, 0, false],
] as [$author, $text, $stars, $approved, $verified]) {
    $comment_id = wp_insert_comment([
        'comment_post_ID' => $shirt_id,
        'comment_author' => $author,
        'comment_author_email' => strtolower($author) . '@example.invalid',
        'comment_content' => $text,
        'comment_type' => 'review',
        'comment_approved' => $approved,
    ]);
    update_comment_meta($comment_id, 'rating', $stars);
    if ($verified) {
        update_comment_meta($comment_id, 'verified', 1);
    }
}
WC_Comments::clear_transients($shirt_id);

$addon = new WC_Product_Simple();
$addon->set_name('E2E Addon');
$addon->set_regular_price('200');
$addon->set_manage_stock(true);
$addon->set_stock_quantity(10);
$addon->set_status('publish');
$addon_id = $addon->save();

$coupon = new WC_Coupon();
$coupon->set_code('e2e10');
$coupon->set_discount_type('percent');
$coupon->set_amount(10);
$coupon_id = $coupon->save();

// A page that asks only for a name and a phone, so the browser test stays short.
$page_id = Pages::create('single', 'en', 'E2E landing');
$doc = Pages::payload($page_id);
$offer = $doc['offer'];
$offer['source'] = 'woocommerce';
$offer['productId'] = $shirt_id;
$offer['bumps'] = [
    ['enabled' => true, 'source' => 'woocommerce', 'productId' => $addon_id, 'checkedDefault' => false],
    ['enabled' => true, 'source' => 'custom', 'name' => 'Gift wrap', 'price' => 30, 'checkedDefault' => false],
];
$checkout = $doc['checkout'];
foreach (['division', 'district', 'upazila', 'address'] as $field) {
    $checkout['fields'][$field] = ['enabled' => false, 'required' => false];
}
$offer['tiers'] = [['qty' => 2, 'discount' => 50], ['qty' => 3, 'discount' => 100]];
$offer['stockHint'] = true;
$offer['stockHintMax'] = 10;
$checkout['payments'] = ['cod'];
$checkout['coupon'] = true;
// The page's own name for a field, and an added (optional) choice.
$checkout['fields']['name']['label'] = 'Your name';
$checkout['customFields'] = [['id' => 'c_when01', 'label' => 'Delivery time', 'type' => 'select', 'options' => ['Morning', 'Evening'], 'required' => false]];
// FAQ on larger screens only, the guarantee on phones only; live words in the product heading.
$sections = $doc['sections'];
foreach ($sections as $i => $section) {
    if ($section['type'] === 'product') {
        $sections[$i]['props']['title'] = 'Now {price}, {stock} left';
    }
    if ($section['type'] === 'faq') {
        $sections[$i]['style']['show'] = 'desktop';
    }
    if ($section['type'] === 'guarantee') {
        $sections[$i]['style']['show'] = 'mobile';
    }
}
// Bundle cards just above the order form.
$form_at = count($sections);
foreach ($sections as $i => $section) {
    if ($section['type'] === 'order_form') {
        $form_at = $i;
    }
}
array_splice($sections, $form_at, 0, [
    ['type' => 'bundles', 'props' => ['title' => 'Pick a pack', 'popular' => 2, 'showSingle' => true]],
    // "Show when": a section that starts in 30 days, and one only for when the product is sold out.
    ['type' => 'text', 'props' => ['title' => 'Coming offer', 'body' => '<p>Later</p>'], 'style' => ['when' => 'dates', 'from' => wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS) . 'T09:00']],
    ['type' => 'text', 'props' => ['title' => 'Back soon', 'body' => '<p>Sold out</p>'], 'style' => ['when' => 'sold_out']],
]);
Pages::update($page_id, ['status' => 'publish', 'slug' => 'e2e-bepari', 'offer' => $offer, 'checkout' => $checkout, 'sections' => $sections]);

// A second page that asks for the district and takes delivery from WooCommerce zones (Auto).
$ship_page_id = Pages::create('single', 'en', 'E2E delivery');
$ship_doc = Pages::payload($ship_page_id);
$ship_offer = $ship_doc['offer'];
$ship_offer['source'] = 'woocommerce';
$ship_offer['productId'] = $shirt_id;
$ship_offer['shippingSource'] = 'auto';
$ship_checkout = $ship_doc['checkout'];
foreach (['upazila', 'address'] as $field) {
    $ship_checkout['fields'][$field] = ['enabled' => false, 'required' => false];
}
$ship_checkout['payments'] = ['cod'];
// This page uses the two-step form.
$ship_checkout['multiStep'] = true;
Pages::update($ship_page_id, ['status' => 'publish', 'slug' => 'e2e-bepari-ship', 'offer' => $ship_offer, 'checkout' => $ship_checkout]);
$districts = [];
foreach (Bepari\Region\Geo::data()['divisions'] as $division) {
    foreach ($division['districts'] as $district) {
        if (in_array($district['en'], ['Dhaka', 'Gazipur', 'Sylhet'], true)) {
            $districts[strtolower($district['en'])] = ['division' => (string) $division['id'], 'district' => (string) $district['id']];
        }
    }
}

// A page selling several products: the buyer ticks any of them and picks the delivery area.
$many_page_id = Pages::create('single', 'en', 'E2E many');
$many_doc = Pages::payload($many_page_id);
$many_offer = $many_doc['offer'];
$many_offer['source'] = 'woocommerce';
$many_offer['multi'] = true;
$many_offer['items'] = [
    ['productId' => $addon_id, 'selected' => true],
    ['productId' => $shirt_id, 'variationId' => $variations['S']],
    ['productId' => $shirt_id, 'variationId' => $variations['L']],
];
$many_offer['shippingChoice'] = true;
$many_offer['shippingOptions'] = [['id' => 'all', 'label' => 'All Bangladesh', 'price' => 85], ['id' => 'city', 'label' => 'Dhaka city', 'price' => 55]];
$many_offer['bumps'] = [];
$many_offer['bump'] = ['enabled' => false];
$many_offer['tiers'] = [['qty' => 3, 'discount' => 50]];
$many_checkout = $many_doc['checkout'];
foreach (['division', 'district', 'upazila', 'address'] as $field) {
    $many_checkout['fields'][$field] = ['enabled' => false, 'required' => false];
}
$many_checkout['payments'] = ['cod'];
$many_checkout['coupon'] = true;
Pages::update($many_page_id, ['status' => 'publish', 'slug' => 'e2e-bepari-many', 'offer' => $many_offer, 'checkout' => $many_checkout]);

// A copy for the editor test to change and save.
$many_edit_id = Pages::duplicate($many_page_id, 'E2E many for editing');

// A page that asks everyone for the delivery charge as an advance, by bKash.
$settings_before = get_option('bepari_settings', []);
$wallet_settings = is_array($settings_before) ? $settings_before : [];
if (trim((string) ($wallet_settings['gateways']['manual_bkash']['number'] ?? '')) === '' || empty($wallet_settings['gateways']['manual_bkash']['enabled'])) {
    $wallet_settings['gateways']['manual_bkash'] = array_merge((array) ($wallet_settings['gateways']['manual_bkash'] ?? []), ['enabled' => true, 'number' => '01700000002']);
    update_option('bepari_settings', $wallet_settings, false);
}
$advance_page_id = Pages::create('single', 'en', 'E2E advance');
$advance_doc = Pages::payload($advance_page_id);
$advance_checkout = $advance_doc['checkout'];
foreach (['division', 'district', 'upazila'] as $field) {
    $advance_checkout['fields'][$field] = ['enabled' => false, 'required' => false];
}
$advance_checkout['payments'] = ['cod'];
$advance_checkout['advance'] = ['mode' => 'delivery', 'who' => 'all'];
// bKash in full, with a discount for paying now.
$advance_checkout['payments'] = ['cod', 'manual_bkash'];
$advance_checkout['prepaid'] = ['type' => 'fixed', 'amount' => 30];
Pages::update($advance_page_id, ['status' => 'publish', 'slug' => 'e2e-bepari-advance', 'checkout' => $advance_checkout]);

// A page with the newer looks: two copies of a tabs section, full and wide
// sections, four columns with the newer blocks, and lines around the order button.
$looks_page_id = Pages::create('single', 'en', 'E2E looks');
$looks_doc = Pages::payload($looks_page_id);
$looks_offer = $looks_doc['offer'];
$looks_offer['price'] = 500;
$looks_offer['shippingInside'] = 60;
$looks_offer['shippingOutside'] = 120;
$looks_checkout = $looks_doc['checkout'];
$looks_checkout['fields']['upazila'] = ['enabled' => false, 'required' => false];
$looks_checkout['payments'] = ['cod'];
$looks_checkout['assurance'] = 'Pay when it arrives.';
$looks_form = array_values(array_filter($looks_doc['sections'], static fn($s) => $s['type'] === 'order_form'))[0];
$looks_form['props']['stickyLabel'] = 'Buy it now';
$looks_tabs = ['type' => 'tabs', 'props' => ['title' => 'Details', 'items' => [['title' => 'About', 'text' => 'First panel text.'], ['title' => 'Delivery', 'text' => 'Second panel text.']]]];
$looks_column = static fn(string $icon, string $title) => ['blocks' => [
    ['type' => 'badge', 'text' => 'New', 'tone' => 'success'],
    ['type' => 'heading', 'text' => $title],
    ['type' => 'icon', 'icon' => $icon, 'title' => $title, 'text' => 'A short line about it.'],
    ['type' => 'divider'],
    ['type' => 'button', 'label' => 'Order', 'link' => '#bpr-order'],
]];
Pages::update($looks_page_id, ['status' => 'publish', 'slug' => 'e2e-bepari-looks', 'offer' => $looks_offer, 'checkout' => $looks_checkout, 'sections' => [
    $looks_tabs,
    $looks_tabs,
    ['type' => 'text', 'props' => ['title' => 'Edge to edge', 'body' => '<p>Full</p>'], 'style' => ['width' => 'full', 'bg' => 'dark', 'space' => 'none', 'align' => 'center']],
    ['type' => 'columns', 'props' => ['title' => 'Why us', 'layout' => '1-1-1-1', 'card' => 'line', 'columns' => [
        $looks_column('check', 'Checked'), $looks_column('star', 'Loved'), $looks_column('bolt', 'Quick'), $looks_column('gift', 'Gifted'),
    ]], 'style' => ['width' => 'wide']],
    $looks_form,
]]);

// Several written products (one always in the cart), with the confirmation on a
// screen of its own and on a WordPress page, each with an order to look at.
add_filter('bepari_rate_limits', static function (array $limits): array {
    $limits['checkout'] = 100000;
    $limits['phone_checkout'] = 100000;
    return $limits;
});
$thanks_wp_id = (int) wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'E2E thank you page', 'post_name' => 'e2e-bepari-thank-you', 'post_content' => '<p>Our own thank-you words.</p>']);
$cart_ids = [];
$cart_urls = [];
foreach (['cart' => ['mode' => 'separate'], 'wpthanks' => ['mode' => 'page', 'pageId' => $thanks_wp_id]] as $key => $thanks) {
    $cart_id = Pages::create('single', 'en', 'E2E ' . $key);
    $cart_doc = Pages::payload($cart_id);
    $cart_offer = $cart_doc['offer'];
    $cart_offer['source'] = 'custom';
    $cart_offer['multi'] = true;
    $cart_offer['customItems'] = [
        ['id' => 111111, 'name' => 'Honey jar', 'price' => 500, 'required' => true],
        ['id' => 222222, 'name' => 'Spoon', 'price' => 50, 'selected' => true],
        ['id' => 333333, 'name' => 'Gift box', 'price' => 80],
    ];
    $cart_offer['bumps'] = [];
    $cart_offer['bump'] = ['enabled' => false];
    $cart_checkout = $cart_doc['checkout'];
    foreach (['division', 'district', 'upazila', 'address'] as $field) {
        $cart_checkout['fields'][$field] = ['enabled' => false, 'required' => false];
    }
    $cart_checkout['payments'] = ['cod'];
    $cart_checkout['thanks'] = $thanks;
    Pages::update($cart_id, ['status' => 'publish', 'slug' => 'e2e-bepari-' . $key, 'offer' => $cart_offer, 'checkout' => $cart_checkout]);
    $placed = (new Bepari\Orders\Checkout())->place([
        'nonce' => Bepari\Support\PublicNonce::create(), 'page_id' => $cart_id, 'name' => 'E2E Buyer', 'phone' => '01999000111',
        'payment_method' => 'cod', 'items' => [['id' => 111111, 'qty' => 1]], 'session_id' => 'e2e' . $key . '01',
    ]);
    $cart_ids[$key] = $cart_id;
    $cart_urls[$key] = get_permalink($cart_id);
    $cart_urls[$key . 'Thanks'] = is_array($placed) ? $placed['thanksUrl'] : '';
}

// A copy for the editor test to change and save.
$cart_edit_id = Pages::duplicate($cart_ids['cart'], 'E2E cart for editing');

// An order waiting for the buyer's confirmation, and its SMS link. Earlier runs may
// have used up the checkout limits for this phone and address, so they are lifted here.
add_filter('bepari_rate_limits', static function (array $limits): array {
    $limits['checkout'] = 100000;
    $limits['phone_checkout'] = 100000;
    return $limits;
});
// Its own page with a written product, so the shirt's stock stays for the other tests.
$confirm_page_id = Pages::create('single', 'en', 'E2E confirm');
$confirm_checkout = Pages::payload($confirm_page_id)['checkout'];
foreach (['division', 'district', 'upazila', 'address'] as $field) {
    $confirm_checkout['fields'][$field] = ['enabled' => false, 'required' => false];
}
$confirm_checkout['payments'] = ['cod'];
Pages::update($confirm_page_id, ['status' => 'publish', 'slug' => 'e2e-bepari-confirm', 'checkout' => $confirm_checkout]);
$confirm_result = (new Bepari\Orders\Checkout())->place([
    'nonce' => Bepari\Support\PublicNonce::create(),
    'page_id' => $confirm_page_id,
    'name' => 'E2E Buyer',
    'phone' => '01999000111',
    'payment_method' => 'cod',
    'qty' => 1,
    'session_id' => 'e2econfirm01',
]);
$confirm_order = is_array($confirm_result) ? Bepari\Orders\Repository::find_by_number($confirm_result['orderNumber']) : null;

// The same page offers one more product after the order; a second order to answer it.
$confirm_offer = Pages::payload($confirm_page_id)['offer'];
$confirm_offer['upsell'] = ['enabled' => true, 'name' => 'E2E Extra Jar', 'price' => 150, 'compareAt' => 200, 'minutes' => 60];
Pages::update($confirm_page_id, ['offer' => $confirm_offer]);
$upsell_result = (new Bepari\Orders\Checkout())->place([
    'nonce' => Bepari\Support\PublicNonce::create(),
    'page_id' => $confirm_page_id,
    'name' => 'E2E Buyer',
    'phone' => '01999000111',
    'payment_method' => 'cod',
    'qty' => 1,
    'session_id' => 'e2eupsell01',
]);
$upsell_order = is_array($upsell_result) ? Bepari\Orders\Repository::find_by_number($upsell_result['orderNumber']) : null;
// The upsell order is delivered later on, for the review test.
$upsell_url = $upsell_order ? add_query_arg(['bpr_order' => $upsell_order['order_number'], 'bpr_key' => Bepari\Pages\Renderer::order_key($upsell_order)], get_permalink($confirm_page_id)) : '';
$confirm_url = $confirm_order ? Bepari\Front\BuyerConfirm::link($confirm_order) : '';

// A delivered order and its review link (on the same written-product page).
$review_result = (new Bepari\Orders\Checkout())->place([
    'nonce' => Bepari\Support\PublicNonce::create(),
    'page_id' => $confirm_page_id,
    'name' => 'E2E Buyer',
    'phone' => '01999000111',
    'payment_method' => 'cod',
    'qty' => 1,
    'session_id' => 'e2ereview01',
    // From an ad: the Ad results test finds it under its campaign.
    'attribution' => ['utm_source' => 'facebook', 'utm_campaign' => 'E2E campaign', 'utm_content' => 'E2E ad'],
]);
$review_url = '';
if (is_array($review_result)) {
    $review_order = Bepari\Orders\Repository::find_by_number($review_result['orderNumber']);
    foreach (['confirmed', 'shipped', 'delivered'] as $step) {
        Bepari\Orders\Repository::update((int) $review_order['id'], ['status' => $step]);
    }
    $review_url = Bepari\Reviews\Reviews::link(Bepari\Orders\Repository::find((int) $review_order['id']));
}

// An administrator to open the editor with.
$login = 'bpr_e2e';
$password = wp_generate_password(24, false);
$user = get_user_by('login', $login);
if ($user) {
    wp_set_password($password, $user->ID);
    $user_id = $user->ID;
} else {
    $user_id = wp_insert_user(['user_login' => $login, 'user_pass' => $password, 'user_email' => 'bpr-e2e@example.invalid', 'role' => 'administrator']);
}

// Earlier runs may have used up the checkout and coupon limits for this address.
global $wpdb;
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_bepari\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bepari\\_rl\\_%'");

update_option('bepari_e2e_state', [
    'pageId' => $page_id,
    'productIds' => [$shirt_id, $addon_id],
    'couponId' => $coupon_id,
    'userId' => (int) $user_id,
    'shipPageId' => $ship_page_id,
    'manyPageId' => $many_page_id,
    'manyEditId' => $many_edit_id,
    'advancePageId' => $advance_page_id,
    'confirmPageId' => $confirm_page_id,
    'looksPageId' => $looks_page_id,
    'cartPageId' => $cart_ids['cart'],
    'wpThanksPageId' => $cart_ids['wpthanks'],
    'thanksWpId' => $thanks_wp_id,
    'cartEditId' => $cart_edit_id,
    'settingsBefore' => $settings_before,
    'attachmentIds' => $images,
], false);

file_put_contents($out, wp_json_encode([
    'pageId' => $page_id,
    'url' => get_permalink($page_id),
    'adminUrl' => admin_url('admin.php?page=bepari'),
    'loginUrl' => wp_login_url(),
    'shirtId' => $shirt_id,
    'shipPageId' => $ship_page_id,
    'shipUrl' => get_permalink($ship_page_id),
    'districts' => $districts,
    'manyPageId' => $many_page_id,
    'manyUrl' => get_permalink($many_page_id),
    'manyEditId' => $many_edit_id,
    'advanceUrl' => get_permalink($advance_page_id),
    'confirmUrl' => $confirm_url,
    'upsellUrl' => $upsell_url,
    'reviewUrl' => $review_url,
    'confirmPageUrl' => get_permalink($confirm_page_id),
    'variations' => $variations,
    'looksUrl' => get_permalink($looks_page_id),
    'cartEditId' => $cart_edit_id,
    'cartUrl' => $cart_urls['cart'],
    'cartThanksUrl' => $cart_urls['cartThanks'],
    'wpThanksUrl' => $cart_urls['wpthanksThanks'],
    'addonId' => $addon_id,
    'user' => $login,
    'password' => $password,
]));
echo "fixture ready\n";
