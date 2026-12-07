<?php
/**
 * Suggested privacy-policy text for Settings > Privacy.
 *
 * @package Noksha
 */

namespace Noksha\Admin;

final class Privacy {
    public function register(): void {
        add_action('admin_init', [$this, 'add_policy_content']);
    }

    public function add_policy_content(): void {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        wp_add_privacy_policy_content('Noksha', wp_kses_post(wpautop($this->content(), false)));
    }

    private function content(): string {
        $sections = [
            [
                __('What we collect when you order', 'noksha'),
                __('When you place an order on one of our landing pages we store your name, phone number, email address (if given), delivery address with division, district and upazila, the products and amounts ordered, the payment method and any payment transaction ID you enter.', 'noksha'),
            ],
            [
                __('Technical and marketing data', 'noksha'),
                __('With each order we also store your IP address and browser user agent, plus campaign details from the page address or cookies (UTM tags, fbclid, gclid, ttclid and the Meta _fbp and _fbc cookies). We use these to stop fraudulent or repeated orders and to measure which advertising works.', 'noksha'),
            ],
            [
                __('Unfinished orders', 'noksha'),
                __('If you type your name and phone number into the order form but do not finish, we may keep them as an incomplete order so our team can call you about it.', 'noksha'),
            ],
            [
                __('Data kept in your browser', 'noksha'),
                __('The landing page saves a random visit ID in your browser storage (localStorage) and the campaign details of your visit in session storage. They are used to count page views and checkouts and do not identify you by themselves.', 'noksha'),
            ],
            [
                __('Who we share it with', 'noksha'),
                __('Only the services we have switched on receive data, and only what they need: bKash receives the order amount and transaction details; SSLCommerz receives the order amount and your name, phone, email and address; the courier service (Steadfast, Pathao, RedX) receives your name, phone, address and the cash to collect; the SMS provider (BulkSMSBD) receives your phone number and the message text; Meta (Facebook) may receive your phone, email, name, district and division in hashed form, together with your IP address, browser user agent and Meta cookie IDs, to measure ad results. Each service handles the data under its own privacy policy.', 'noksha'),
            ],
            [
                __('Recent orders popup', 'noksha'),
                __('If a page has the recent orders popup switched on, visitors may see a short message such as "Rahim from Dhaka just ordered". It shows only the first name and the district of recent orders placed on that same page. No phone number, address or full name is shown.', 'noksha'),
            ],
            [
                __('Scroll report', 'noksha'),
                __('Landing pages note which sections a visitor scrolled to, so the shop owner can see where people lose interest. Only the anonymous visit ID that the page view already uses is stored with the section name. Nothing is linked to a name, phone number or address.', 'noksha'),
            ],
            [
                __('Fraud prevention', 'noksha'),
                __('Phone numbers linked to fake or abusive orders may be added to a block list so further orders from them can be refused.', 'noksha'),
            ],
            [
                __('Delivery problems', 'noksha'),
                __('When a text message, courier booking or payment check fails, the shop keeps a short note of it, with the order number and phone number, for 30 days so the team can sort it out.', 'noksha'),
            ],
            [
                __('How long we keep it', 'noksha'),
                __('Page views and unfinished orders are deleted automatically after the number of days set in the plugin settings. [Edit this: state how long you keep orders and block-list entries, for example for as long as needed for accounting and delivery disputes.] You can ask us to see or delete the data we hold about you.', 'noksha'),
            ],
        ];

        $html = '<p class="privacy-policy-tutorial">' . esc_html__('Noksha stores order and lead data in its own database tables. Adjust the text below to match the services you have turned on, then copy it into your privacy policy.', 'noksha') . '</p>';
        foreach ($sections as $section) {
            $html .= '<h3>' . esc_html($section[0]) . '</h3><p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'noksha') . ' </strong>' . esc_html($section[1]) . '</p>';
        }
        return $html;
    }
}
