<?php
/**
 * Admin and public REST routes.
 *
 * @package Bepari
 */

namespace Bepari\Rest;

use Bepari\Admin\Prefs;
use Bepari\Analytics\Tracker;
use Bepari\Brand\Tokens;
use Bepari\Caps;
use Bepari\Fraud\Blacklist;
use Bepari\I18n\Locale;
use Bepari\Leads\Repository as Leads;
use Bepari\Options;
use Bepari\Orders\Checkout;
use Bepari\Orders\Repository as Orders;
use Bepari\Pages\PostType;
use Bepari\Pages\Renderer;
use Bepari\Pages\Repository as Pages;
use Bepari\Pages\Sanitizer;
use Bepari\Payments\SslCommerzGateway;
use Bepari\Region\Geo;
use Bepari\Region\Phone;
use Bepari\Payments\WalletVerifier;
use Bepari\Shipping\Manager as Shipping;
use Bepari\Shipping\Webhooks;
use Bepari\Support\RateLimit;

final class Controller {
    public function register(): void {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void {
        $admin = [
            'permission_callback' => [$this, 'can_manage'],
        ];
        $public = [
            'permission_callback' => '__return_true',
        ];

        register_rest_route('bepari/v1', '/locale', [
            'methods' => 'POST',
            'callback' => [$this, 'locale'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/prefs', [
            ['methods' => 'GET', 'callback' => [$this, 'get_prefs']] + $admin,
            ['methods' => 'PUT', 'callback' => [$this, 'put_prefs']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/shell', [
            'methods' => 'GET',
            'callback' => [$this, 'get_shell'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/settings', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_settings'],
                'permission_callback' => [$this, 'can_manage'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'put_settings'],
                'permission_callback' => [$this, 'can_settings'],
            ],
        ]);
        register_rest_route('bepari/v1', '/brand', [
            ['methods' => 'GET', 'callback' => [$this, 'get_brand']] + $admin,
            ['methods' => 'PUT', 'callback' => [$this, 'put_brand']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/tracking/meta-check', [
            'methods' => 'POST',
            'callback' => [$this, 'meta_check'],
            'permission_callback' => [$this, 'can_settings'],
        ]);
        register_rest_route('bepari/v1', '/sms/test', [
            'methods' => 'POST',
            'callback' => [$this, 'sms_test'],
        ] + $admin);
        register_rest_route('bepari/v1', '/pages', [
            ['methods' => 'GET', 'callback' => [$this, 'list_pages']] + $admin,
            ['methods' => 'POST', 'callback' => [$this, 'create_page']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/quick', [
            'methods' => 'POST',
            'callback' => [$this, 'quick_page'],
        ] + $admin);
        register_rest_route('bepari/v1', '/pages/check', [
            'methods' => 'POST',
            'callback' => [$this, 'check_page'],
        ] + $admin);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)', [
            ['methods' => 'GET', 'callback' => [$this, 'get_page']] + $admin,
            ['methods' => 'PUT', 'callback' => [$this, 'put_page']] + $admin,
            ['methods' => 'DELETE', 'callback' => [$this, 'delete_page']] + $admin,
        ]);
        // Everything the editor needs to open a page, in one request.
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/editor', [
            ['methods' => 'GET', 'callback' => [$this, 'open_in_editor']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/export', [
            ['methods' => 'GET', 'callback' => [$this, 'export_page']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/translation', [
            ['methods' => 'POST', 'callback' => [$this, 'link_translation']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/translation/copy', [
            ['methods' => 'POST', 'callback' => [$this, 'copy_translation']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/import', [
            ['methods' => 'POST', 'callback' => [$this, 'import_page']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/versions', [
            ['methods' => 'GET', 'callback' => [$this, 'page_versions']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/versions/(?P<version>\d+)/restore', [
            ['methods' => 'POST', 'callback' => [$this, 'restore_page_version']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/duplicate', [
            ['methods' => 'POST', 'callback' => [$this, 'duplicate_page']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/wp-pages', [
            ['methods' => 'GET', 'callback' => [$this, 'wp_pages']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/library', [
            ['methods' => 'GET', 'callback' => [$this, 'get_library']] + $admin,
            ['methods' => 'POST', 'callback' => [$this, 'save_to_library']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/library/(?P<id>[a-z0-9_]+)', [
            ['methods' => 'DELETE', 'callback' => [$this, 'delete_from_library']] + $admin,
            ['methods' => 'PUT', 'callback' => [$this, 'update_shared_block']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/pages/from-products', [
            ['methods' => 'POST', 'callback' => [$this, 'pages_from_products']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/wc-products', [
            ['methods' => 'GET', 'callback' => [$this, 'wc_products']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/wc-products/(?P<id>\d+)/suggestions', [
            ['methods' => 'GET', 'callback' => [$this, 'wc_suggestions']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/preview', [
            'methods' => 'POST',
            'callback' => [$this, 'preview'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders', [
            'methods' => 'GET',
            'callback' => [$this, 'list_orders'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/counts', [
            'methods' => 'GET',
            'callback' => [$this, 'order_counts'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/export', [
            'methods' => 'GET',
            'callback' => [$this, 'export_orders'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/bulk', [
            'methods' => 'POST',
            'callback' => [$this, 'bulk_orders'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)', [
            ['methods' => 'GET', 'callback' => [$this, 'get_order']] + $admin,
            ['methods' => 'PUT', 'callback' => [$this, 'put_order']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)/confirm-trx', [
            'methods' => 'POST',
            'callback' => [$this, 'confirm_trx'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)/reject-trx', [
            'methods' => 'POST',
            'callback' => [$this, 'reject_trx'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)/ship', [
            'methods' => 'POST',
            'callback' => [$this, 'ship_order'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)/print', [
            'methods' => 'GET',
            'callback' => [$this, 'print_order'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)/settle-cod', [
            'methods' => 'POST',
            'callback' => [$this, 'settle_cod'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/orders/(?P<id>\d+)/verify-trx', [
            'methods' => 'POST',
            'callback' => [$this, 'verify_trx'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/webhooks/(?P<courier>steadfast|pathao|redx)', [
            'methods' => 'POST',
            'callback' => [$this, 'courier_webhook'],
        ] + $public);
        register_rest_route('bepari/v1', '/shipping', [
            'methods' => 'GET',
            'callback' => [$this, 'shipping_quote'],
        ] + $public);
        register_rest_route('bepari/v1', '/recent', [
            'methods' => 'GET',
            'callback' => [$this, 'recent_orders'],
        ] + $public);
        register_rest_route('bepari/v1', '/live', [
            'methods' => 'GET',
            'callback' => [$this, 'live'],
        ] + $public);
        register_rest_route('bepari/v1', '/coupon', [
            'methods' => 'POST',
            'callback' => [$this, 'coupon'],
        ] + $public);
        register_rest_route('bepari/v1', '/reviews', [
            'methods' => 'GET',
            'callback' => [$this, 'list_reviews'],
        ] + $admin);
        register_rest_route('bepari/v1', '/reviews/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'review_action'],
        ] + $admin);
        register_rest_route('bepari/v1', '/upsell', [
            'methods' => 'POST',
            'callback' => [$this, 'upsell'],
        ] + $public);
        register_rest_route('bepari/v1', '/pages/(?P<id>\d+)/upsell-stats', [
            'methods' => 'GET',
            'callback' => [$this, 'upsell_stats'],
        ] + $admin);
        register_rest_route('bepari/v1', '/otp/send', [
            'methods' => 'POST',
            'callback' => [$this, 'send_otp'],
        ] + $public);
        register_rest_route('bepari/v1', '/leads', [
            'methods' => 'GET',
            'callback' => [$this, 'list_leads'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/leads/capture', [
            'methods' => 'POST',
            'callback' => [$this, 'capture_lead'],
        ] + $public);
        register_rest_route('bepari/v1', '/blacklist', [
            ['methods' => 'GET', 'callback' => [$this, 'list_blacklist']] + $admin,
            ['methods' => 'POST', 'callback' => [$this, 'add_blacklist']] + $admin,
            ['methods' => 'DELETE', 'callback' => [$this, 'remove_blacklist']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/onboarding', [
            ['methods' => 'GET', 'callback' => [$this, 'get_onboarding']] + $admin,
            ['methods' => 'PUT', 'callback' => [$this, 'put_onboarding']] + $admin,
        ]);
        register_rest_route('bepari/v1', '/analytics', [
            'methods' => 'GET',
            'callback' => [$this, 'analytics'],
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/reach', [
            'methods' => 'GET',
            'callback' => static fn (\WP_REST_Request $request): array => Tracker::reach_report((int) $request->get_param('page_id'), (int) $request->get_param('range')),
            'permission_callback' => [$this, 'can_manage'],
        ]);
        // Before real orders: what is still set for testing, or missing.
        register_rest_route('bepari/v1', '/go-live', [
            'methods' => 'GET',
            'callback' => static fn (): array => \Bepari\Admin\GoLive::report(),
            'permission_callback' => [$this, 'can_manage'],
        ]);
        // What did not go through, and the money left for SMS.
        register_rest_route('bepari/v1', '/failures', [
            [
                'methods' => 'GET',
                'callback' => function (): array {
                    \Bepari\Notify\SmsBalance::refresh_if_due();
                    return $this->failure_report();
                },
                'permission_callback' => [$this, 'can_manage'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => function (): array {
                    \Bepari\Support\Failures::clear();
                    return $this->failure_report();
                },
                'permission_callback' => [$this, 'can_manage'],
            ],
        ]);
        register_rest_route('bepari/v1', '/failures/(?P<id>[a-f0-9]{16})', [
            'methods' => 'DELETE',
            'callback' => function (\WP_REST_Request $request): array {
                \Bepari\Support\Failures::dismiss((string) $request['id']);
                return $this->failure_report();
            },
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/failures/balance', [
            'methods' => 'POST',
            'callback' => function (): array {
                \Bepari\Notify\SmsBalance::refresh();
                return $this->failure_report();
            },
            'permission_callback' => [$this, 'can_manage'],
        ]);
        // One buyer's data: find, copy, erase. By email, phone number or order number.
        foreach (['find' => 'privacy_find', 'export' => 'privacy_export', 'erase' => 'privacy_erase'] as $path => $callback) {
            register_rest_route('bepari/v1', '/privacy/' . $path, [
                'methods' => 'POST',
                'callback' => [$this, $callback],
                'permission_callback' => [$this, 'can_settings'],
            ]);
        }
        // Old page-view records and unfinished orders: what is due, and clean now.
        register_rest_route('bepari/v1', '/cleanup', [
            'methods' => 'GET',
            'callback' => static fn (): array => \Bepari\Support\Cleanup::status(),
            'permission_callback' => [$this, 'can_settings'],
        ]);
        register_rest_route('bepari/v1', '/cleanup/run', [
            'methods' => 'POST',
            'callback' => static function (): array {
                \Bepari\Support\Cleanup::run();
                return \Bepari\Support\Cleanup::status();
            },
            'permission_callback' => [$this, 'can_settings'],
        ]);
        register_rest_route('bepari/v1', '/ad-results', [
            'methods' => 'GET',
            'callback' => static fn (\WP_REST_Request $request): array => \Bepari\Analytics\AdResults::report((int) $request->get_param('range')),
            'permission_callback' => [$this, 'can_manage'],
        ]);
        // Product costs and courier charges; answers with the fresh report.
        register_rest_route('bepari/v1', '/ad-costs', [
            'methods' => 'POST',
            'callback' => static function (\WP_REST_Request $request): array {
                \Bepari\Analytics\AdResults::save_costs((array) $request->get_json_params() + (array) $request->get_body_params());
                return \Bepari\Analytics\AdResults::report((int) $request->get_param('range'));
            },
            'permission_callback' => [$this, 'can_manage'],
        ]);
        // What a campaign cost over the chosen days; answers with the fresh report.
        register_rest_route('bepari/v1', '/ad-spend', [
            'methods' => 'POST',
            'callback' => static function (\WP_REST_Request $request) {
                $range = (int) $request->get_param('range');
                $saved = \Bepari\Analytics\AdResults::save_spend(
                    (string) $request->get_param('source'),
                    (string) $request->get_param('campaign'),
                    (float) $request->get_param('amount'),
                    $range
                );
                return is_wp_error($saved) ? $saved : \Bepari\Analytics\AdResults::report($range);
            },
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/geo', [
            'methods' => 'GET',
            'callback' => static function () {
                return Geo::data();
            },
            'permission_callback' => [$this, 'can_manage'],
        ]);
        register_rest_route('bepari/v1', '/events', [
            'methods' => 'POST',
            'callback' => [$this, 'event'],
        ] + $public);
        register_rest_route('bepari/v1', '/nonce', [
            'methods' => 'GET',
            'callback' => [$this, 'public_nonce'],
        ] + $public);
        register_rest_route('bepari/v1', '/checkout', [
            'methods' => 'POST',
            'callback' => [$this, 'checkout'],
        ] + $public);
        register_rest_route('bepari/v1', '/sslcommerz/return', [
            'methods' => ['GET', 'POST'],
            'callback' => [$this, 'ssl_return'],
        ] + $public);
        register_rest_route('bepari/v1', '/sslcommerz/ipn', [
            'methods' => 'POST',
            'callback' => [$this, 'ssl_ipn'],
        ] + $public);
    }

    public function can_manage(): bool {
        return Caps::can_manage();
    }

    public function can_settings(): bool {
        return Caps::can_settings();
    }

    public function locale(\WP_REST_Request $request): array {
        $locale = $request->get_param('locale') === 'bn' ? 'bn' : 'en';
        Locale::persist($locale);
        return ['locale' => $locale];
    }

    public function get_prefs(): array {
        return ['theme' => Prefs::theme()];
    }

    public function put_prefs(\WP_REST_Request $request): array {
        $params = $this->params($request);
        $theme = Prefs::persist_theme((string) ($params['theme'] ?? Prefs::theme()));
        return ['theme' => $theme];
    }

    /** @return array{rows:list<array<string,mixed>>,balance:array<string,mixed>,mode:string} */
    private function failure_report(): array {
        return [
            'rows' => \Bepari\Support\Failures::all(),
            'balance' => \Bepari\Notify\SmsBalance::status(),
            'mode' => \Bepari\Notify\Sms::mode(),
        ];
    }

    private function privacy_found(\WP_REST_Request $request): array {
        $who = \Bepari\Privacy\PersonalData::resolve((string) $request->get_param('query'));
        return \Bepari\Privacy\PersonalData::find($who['email'], $who['phone']);
    }

    public function privacy_find(\WP_REST_Request $request): array {
        return \Bepari\Privacy\PersonalData::summary($this->privacy_found($request));
    }

    public function privacy_export(\WP_REST_Request $request): array {
        return ['groups' => \Bepari\Privacy\PersonalData::export($this->privacy_found($request))];
    }

    public function privacy_erase(\WP_REST_Request $request): array {
        $found = $this->privacy_found($request);
        $result = \Bepari\Privacy\PersonalData::erase($found);
        return $result + ['summary' => \Bepari\Privacy\PersonalData::summary($this->privacy_found($request))];
    }

    public function get_shell(): array {
        return Prefs::shell_counts();
    }

    public function get_settings(): array {
        return Options::public_settings();
    }

    public function put_settings(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        return Options::update_settings(is_array($params) ? $params : []);
    }

    /** Values typed but not saved yet can be checked too; what is left out comes from the settings. */
    public function meta_check(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        $params = is_array($params) ? $params : [];
        $saved = Options::settings()['pixels'];
        $token = sanitize_text_field(trim((string) ($params['token'] ?? '')));
        if ($token === '' || !empty(Options::locked_secrets()['meta_capi_token'])) {
            $token = (string) Options::secrets()['meta_capi_token'];
        }
        return \Bepari\Analytics\MetaCheck::run(
            \Bepari\Analytics\PixelInput::meta((string) ($params['pixel'] ?? $saved['meta'])),
            $token,
            \Bepari\Analytics\PixelInput::test_code((string) ($params['test_code'] ?? $saved['meta_test']))
        );
    }

    public function sms_test(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        $phone = \Bepari\Region\Phone::normalize((string) (is_array($params) ? ($params['phone'] ?? '') : ''));
        return \Bepari\Notify\Sms::send_test($phone !== '' ? $phone : (string) (is_array($params) ? ($params['phone'] ?? '') : ''));
    }

    public function get_brand(): array {
        return [
            'tokens' => Tokens::current(),
            'presets' => Tokens::presets(),
            'fonts' => $this->fonts(),
        ];
    }

    public function put_brand(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        $tokens = Tokens::save(is_array($params) ? $params : []);
        return ['tokens' => $tokens];
    }

    public function list_pages(\WP_REST_Request $request): array {
        $page = max(1, (int) $request->get_param('page'));
        $per_page = max(1, min(100, (int) ($request->get_param('per_page') ?: 50)));
        $query = new \WP_Query([
            'post_type' => PostType::TYPE,
            'post_status' => ['publish', 'draft'],
            'posts_per_page' => $per_page,
            'paged' => $page,
            'orderby' => 'modified',
            'order' => 'DESC',
        ]);
        $posts = $query->posts;
        $ids = array_map(static fn ($post) => (int) $post->ID, $posts);
        $counts = Tracker::page_counts($ids);
        $pages = [];
        foreach ($posts as $post) {
            $stats = $counts[(int) $post->ID] ?? ['visits' => 0, 'orders' => 0, 'buyers' => 0];
            $visits = $stats['visits'];
            $orders = $stats['orders'];
            $doc = Pages::document((int) $post->ID);
            $colors = Tokens::merge($doc['tokens'] ?? null)['color'] ?? [];
            $pages[] = [
                'id' => (int) $post->ID,
                'title' => $post->post_title,
                'slug' => $post->post_name,
                'language' => get_post_meta($post->ID, '_bepari_language', true) === 'bn' ? 'bn' : 'en',
                'status' => $post->post_status === 'publish' ? 'publish' : 'draft',
                'link' => $post->post_status === 'publish' ? get_permalink($post) : '',
                'visits' => $visits,
                'orders' => $orders,
                'conversion' => $visits > 0 ? round(((int) $stats['buyers']) / $visits * 100, 1) : 0,
                'updatedAt' => get_post_modified_time('c', true, $post),
                'previewLink' => $post->post_status === 'publish' ? '' : (string) get_preview_post_link($post),
                'image' => (string) ($doc['offer']['imageUrl'] ?? ''),
                'brand' => (string) ($colors['brand'] ?? ''),
                'price' => (float) ($doc['offer']['price'] ?? 0),
            ];
        }
        $total = (int) $query->found_posts;
        return [
            'pages' => $pages,
            'total' => $total,
            'page' => $page,
            'perPage' => $per_page,
            'totalPages' => max(1, (int) ceil($total / $per_page)),
        ];
    }

    public function create_page(\WP_REST_Request $request) {
        $template = sanitize_key((string) $request->get_param('template'));
        $lang = $request->get_param('language') === 'bn' ? 'bn' : 'en';
        $title = sanitize_text_field((string) $request->get_param('title'));
        // From "My templates" when a library id is given.
        $library = sanitize_key((string) $request->get_param('library'));
        $id = $library !== ''
            ? \Bepari\Pages\Library::create_page($library, $title)
            : Pages::create($template, $lang, $title);
        if (is_wp_error($id)) {
            return $id;
        }
        return Pages::payload($id);
    }

    /** A draft page from the easy setup's answers. */
    public function quick_page(\WP_REST_Request $request) {
        $params = $request->get_json_params();
        $id = \Bepari\Pages\QuickSetup::create(is_array($params) ? $params : []);
        return is_wp_error($id) ? $id : Pages::payload($id);
    }

    /** What to look at before the page (as it is in the editor) goes live. */
    public function check_page(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        $doc = Sanitizer::document(is_array($params) ? $params : []);
        $doc['offer'] = \Bepari\Catalog\WcProduct::apply($doc['offer']);
        return ['issues' => \Bepari\Pages\Checkup::run($doc)];
    }

    public function duplicate_page(\WP_REST_Request $request) {
        $id = Pages::duplicate((int) $request['id'], sanitize_text_field((string) $request->get_param('title')));
        return is_wp_error($id) ? $id : Pages::payload($id);
    }

    /** The store's published WordPress pages, to pick a confirmation page from. */
    public function wp_pages(): array {
        $pages = get_posts([
            'post_type' => 'page',
            'post_status' => 'publish',
            'has_password' => false,
            'numberposts' => 200,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);
        return ['items' => array_map(static fn($page) => [
            'id' => (int) $page->ID,
            'title' => $page->post_title !== '' ? $page->post_title : '#' . $page->ID,
        ], $pages)];
    }

    public function get_library(): array {
        return ['items' => \Bepari\Pages\Library::all()];
    }

    public function save_to_library(\WP_REST_Request $request) {
        $params = $request->get_json_params();
        $params = is_array($params) ? $params : [];
        $name = (string) ($params['name'] ?? '');
        $section = is_array($params['section'] ?? null) ? $params['section'] : [];
        $item = match ((string) ($params['kind'] ?? '')) {
            'page' => \Bepari\Pages\Library::save_page((int) ($params['pageId'] ?? 0), $name, is_array($params['page'] ?? null) ? $params['page'] : null),
            'shared' => \Bepari\Pages\Library::save_shared($section, $name),
            default => \Bepari\Pages\Library::save_section($section, $name),
        };
        if (is_wp_error($item)) {
            return $item;
        }
        return ['id' => $item['id'], 'items' => \Bepari\Pages\Library::all()];
    }

    /**
     * Save a shared block for every page that uses it.
     */
    public function update_shared_block(\WP_REST_Request $request) {
        $params = $request->get_json_params();
        $item = \Bepari\Pages\Library::update_shared((string) $request['id'], is_array($params['section'] ?? null) ? $params['section'] : []);
        if (is_wp_error($item)) {
            return $item;
        }
        return ['items' => \Bepari\Pages\Library::all(), 'pages' => count(\Bepari\Pages\Library::pages_using_shared((string) $request['id']))];
    }

    public function delete_from_library(\WP_REST_Request $request) {
        if (!\Bepari\Pages\Library::delete((string) $request['id'])) {
            return new \WP_Error('bepari_not_found', 'Not in the library.', ['status' => 404]);
        }
        return ['items' => \Bepari\Pages\Library::all()];
    }

    public function get_page(\WP_REST_Request $request) {
        return Pages::payload((int) $request['id']);
    }

    /**
     * The page with what the editor would otherwise fetch one by one: the library,
     * the settings, how far visitors scroll, and the first preview. A preview that
     * fails to render is left out; the editor then asks for it on its own.
     */
    public function open_in_editor(\WP_REST_Request $request) {
        $id = (int) $request['id'];
        $page = Pages::payload($id);
        if (is_wp_error($page)) {
            return $page;
        }
        $html = null;
        try {
            // The same document the editor would send back for its first preview.
            $sent = json_decode((string) wp_json_encode($page), true);
            $html = $this->preview_html(is_array($sent) ? $sent : []);
        } catch (\Throwable $error) {
            $html = null;
        }
        return [
            'page' => $page,
            'library' => \Bepari\Pages\Library::all(),
            'settings' => Options::public_settings(),
            'reach' => Tracker::reach_report($id, 30),
            'html' => $html,
        ];
    }

    public function put_page(\WP_REST_Request $request) {
        $params = $request->get_json_params();
        return Pages::update((int) $request['id'], is_array($params) ? $params : []);
    }

    /**
     * Link this page to a page in the other language (pageId 0 unlinks).
     */
    public function link_translation(\WP_REST_Request $request) {
        $id = (int) $request['id'];
        $linked = \Bepari\Pages\Translation::link($id, (int) $request->get_param('pageId'));
        if (is_wp_error($linked)) {
            return $linked;
        }
        return ['translation' => \Bepari\Pages\Translation::of($id)];
    }

    /**
     * Make a linked draft copy of this page in the other language.
     */
    public function copy_translation(\WP_REST_Request $request) {
        $id = (int) $request['id'];
        $copy = \Bepari\Pages\Translation::create_copy($id);
        if (is_wp_error($copy)) {
            return $copy;
        }
        return ['id' => $copy, 'translation' => \Bepari\Pages\Translation::of($id)];
    }

    /**
     * The whole page as one file's content.
     */
    public function export_page(\WP_REST_Request $request) {
        return \Bepari\Pages\Transfer::export((int) $request['id']);
    }

    /**
     * A new draft page from an exported file.
     */
    public function import_page(\WP_REST_Request $request) {
        $params = $request->get_json_params();
        $params = is_array($params) ? $params : [];
        return \Bepari\Pages\Transfer::import($params['data'] ?? null, sanitize_text_field((string) ($params['title'] ?? '')));
    }

    /**
     * Earlier states of a page, newest first.
     */
    public function page_versions(\WP_REST_Request $request): array|\WP_Error {
        $post = get_post((int) $request['id']);
        if (!$post || $post->post_type !== PostType::TYPE) {
            return new \WP_Error('bepari_not_found', 'Page not found.', ['status' => 404]);
        }
        return ['versions' => \Bepari\Pages\Versions::all($post->ID)];
    }

    /**
     * Put a page back to an earlier state (the current one is kept as a version).
     */
    public function restore_page_version(\WP_REST_Request $request) {
        $result = \Bepari\Pages\Versions::restore((int) $request['id'], (int) $request['version']);
        if (is_wp_error($result)) {
            return $result;
        }
        return ['page' => $result, 'versions' => \Bepari\Pages\Versions::all((int) $request['id'])];
    }

    public function delete_page(\WP_REST_Request $request): array|\WP_Error {
        $post = get_post((int) $request['id']);
        if (!$post || $post->post_type !== PostType::TYPE) {
            return new \WP_Error('bepari_not_found', 'Page not found.', ['status' => 404]);
        }
        wp_delete_post($post->ID, true);
        return ['deleted' => true];
    }

    /**
     * One draft page per chosen store product. Returns what was made and what was not.
     */
    public function pages_from_products(\WP_REST_Request $request): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $request->get_param('productIds')))));
        $ids = array_slice($ids, 0, \Bepari\Pages\FromProduct::MAX);
        $lang = $request->get_param('language') === 'bn' ? 'bn' : 'en';
        $made = [];
        $failed = [];
        foreach ($ids as $product_id) {
            $result = \Bepari\Pages\FromProduct::create($product_id, $lang);
            if (is_wp_error($result)) {
                $failed[] = ['productId' => $product_id, 'message' => $result->get_error_message()];
            } else {
                $made[] = $result;
            }
        }
        return ['made' => $made, 'failed' => $failed];
    }

    public function wc_suggestions(\WP_REST_Request $request) {
        return \Bepari\Catalog\WcSuggest::for_product((int) $request['id']);
    }

    public function wc_products(\WP_REST_Request $request): array {
        $active = \Bepari\Catalog\WcProduct::active();
        return [
            'active' => $active,
            'products' => $active
                ? \Bepari\Catalog\WcProduct::search(sanitize_text_field((string) $request->get_param('q')), 20, !empty($request->get_param('simple')), !empty($request->get_param('options')))
                : [],
        ];
    }

    public function preview(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        return ['html' => $this->preview_html(is_array($params) ? $params : [])];
    }

    /** @param array<string,mixed> $params The page as the editor holds it. */
    private function preview_html(array $params): string {
        $doc = Sanitizer::document($params);
        $doc['offer'] = \Bepari\Catalog\WcProduct::apply($doc['offer']);
        $doc['id'] = (int) ($params['id'] ?? 0);
        $doc['title'] = sanitize_text_field((string) ($params['title'] ?? ''));
        // The linked other-language page is read from the site, not from the request.
        $doc['translation'] = $doc['id'] > 0 ? \Bepari\Pages\Translation::of($doc['id']) : null;
        return Renderer::document($doc, true);
    }

    public function list_orders(\WP_REST_Request $request): array {
        return Orders::query([
            'search' => sanitize_text_field((string) $request->get_param('search')),
            'status' => sanitize_key((string) $request->get_param('status')),
            'page' => (int) $request->get_param('page'),
            'per_page' => (int) ($request->get_param('per_page') ?: 50),
            'from' => sanitize_text_field((string) $request->get_param('from')),
            'to' => sanitize_text_field((string) $request->get_param('to')),
            'payment_method' => sanitize_key((string) $request->get_param('payment_method')),
        ]);
    }

    public function order_counts(\WP_REST_Request $request): array {
        return Orders::counts([
            'search' => sanitize_text_field((string) $request->get_param('search')),
            'from' => sanitize_text_field((string) $request->get_param('from')),
            'to' => sanitize_text_field((string) $request->get_param('to')),
            'payment_method' => sanitize_key((string) $request->get_param('payment_method')),
        ]);
    }

    public function get_order(\WP_REST_Request $request) {
        $order = Orders::find((int) $request['id']);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        return Orders::detail($order);
    }

    public function put_order(\WP_REST_Request $request) {
        $order = Orders::find((int) $request['id']);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        $params = $this->params($request);
        $fields = [];
        $status = sanitize_key((string) ($params['status'] ?? $request->get_param('status') ?? ''));
        if ($status !== '') {
            if (!in_array($status, Orders::STATUSES, true)) {
                return new \WP_Error('bepari_invalid_status', 'Unknown status.', ['status' => 400]);
            }
            if (!Orders::can_transition((string) $order['status'], $status)) {
                return new \WP_Error('bepari_bad_transition', 'That status change is not allowed.', ['status' => 400]);
            }
            $fields['status'] = $status;
        }
        if (array_key_exists('collect_amount', $params) || $request->has_param('collect_amount')) {
            $collect = round((float) ($params['collect_amount'] ?? $request->get_param('collect_amount')), 2);
            if ($collect < 0 || $collect > (float) $order['total']) {
                return new \WP_Error('bepari_invalid_collect', 'Collect amount must be between 0 and the order total.', ['status' => 400]);
            }
            $fields['collect_amount'] = $collect;
        }
        $customer_in = [];
        foreach ([
            'name' => 'customer_name',
            'customer_name' => 'customer_name',
            'phone' => 'phone',
            'email' => 'email',
            'address' => 'address',
            'divisionId' => 'division_id',
            'division_id' => 'division_id',
            'districtId' => 'district_id',
            'district_id' => 'district_id',
            'upazilaId' => 'upazila_id',
            'upazila_id' => 'upazila_id',
            'division' => 'division_name',
            'division_name' => 'division_name',
            'district' => 'district_name',
            'district_name' => 'district_name',
            'upazila' => 'upazila_name',
            'upazila_name' => 'upazila_name',
        ] as $in => $out) {
            if (array_key_exists($in, $params)) {
                $customer_in[$out] = $params[$in];
            }
        }
        if ($customer_in !== []) {
            $customer = Orders::validate_customer_fields($customer_in);
            if (is_wp_error($customer)) {
                return $customer;
            }
            $fields = array_merge($fields, $customer);
        }
        if (array_key_exists('note', $params) && is_string($params['note']) && trim($params['note']) !== '') {
            Orders::add_note((int) $order['id'], sanitize_textarea_field($params['note']));
        }
        if ($fields === [] && !array_key_exists('note', $params)) {
            return new \WP_Error('bepari_empty', 'Nothing to update.', ['status' => 400]);
        }
        if ($fields !== []) {
            $changed = [];
            foreach ($fields as $key => $value) {
                if ((string) ($order[$key] ?? '') !== (string) $value) {
                    $changed[$key] = true;
                }
            }
            Orders::update((int) $order['id'], $fields);
            if ($customer_in !== [] && $changed !== []) {
                $bits = [];
                foreach (array_keys($customer_in) as $key) {
                    if (isset($changed[$key])) {
                        $bits[] = $key;
                    }
                }
                if ($bits !== []) {
                    Orders::add_note((int) $order['id'], 'Customer updated: ' . implode(', ', $bits));
                }
            }
        }
        return Orders::detail(Orders::find((int) $order['id']));
    }

    public function confirm_trx(\WP_REST_Request $request) {
        $order = Orders::find((int) $request['id']);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        $advance = (float) ($order['advance'] ?? 0);
        if ($advance > 0 && $order['trx_id'] !== '') {
            // The advance arrived: the order is confirmed, the courier collects the rest.
            if (!Orders::can_transition((string) $order['status'], 'confirmed')) {
                return new \WP_Error('bepari_bad_transition', 'This order cannot be confirmed from its current status.', ['status' => 409]);
            }
            Orders::update((int) $order['id'], ['status' => 'confirmed', 'trx_verified' => 1]);
            Orders::update_payment((int) $order['id'], ['status' => 'paid', 'transaction_id' => $order['trx_id']], (string) $order['advance_method']);
            return Orders::detail(Orders::find((int) $order['id']));
        }
        if (!in_array($order['payment_method'], ['manual_bkash', 'manual_nagad'], true) || $order['trx_id'] === '') {
            return new \WP_Error('bepari_trx_required', 'This order has no TrxID to confirm.', ['status' => 400]);
        }
        if (Orders::trx_exists($order['trx_id'], (int) $order['id'])) {
            return new \WP_Error('bepari_trx_duplicate', 'This TrxID is already used on another order.', ['status' => 409]);
        }
        // Already paid by wallet: without an amount typed by the shop, the courier collects only what is left.
        $collect = $request->has_param('collect_amount')
            ? round((float) $request->get_param('collect_amount'), 2)
            : Orders::collect_once_paid($order);
        if ($collect < 0 || $collect > (float) $order['total']) {
            return new \WP_Error('bepari_invalid_collect', 'Collect amount must be between 0 and the order total.', ['status' => 400]);
        }
        if (!Orders::can_transition((string) $order['status'], 'paid')) {
            return new \WP_Error('bepari_bad_transition', 'This order cannot be marked paid from its current status.', ['status' => 409]);
        }
        Orders::update((int) $order['id'], [
            'status' => 'paid',
            'trx_verified' => 1,
            'collect_amount' => $collect,
        ]);
        Orders::update_payment((int) $order['id'], [
            'status' => 'paid',
            'transaction_id' => $order['trx_id'],
        ]);
        return Orders::detail(Orders::find((int) $order['id']));
    }

    public function reject_trx(\WP_REST_Request $request) {
        $order = Orders::find((int) $request['id']);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        $advance = (float) ($order['advance'] ?? 0) > 0;
        if ((!$advance && !in_array($order['payment_method'], ['manual_bkash', 'manual_nagad'], true)) || $order['trx_id'] === '') {
            return new \WP_Error('bepari_trx_required', 'This order has no TrxID to reject.', ['status' => 400]);
        }
        if (!Orders::can_transition((string) $order['status'], 'cancelled')) {
            return new \WP_Error('bepari_bad_transition', 'This order cannot be cancelled from its current status.', ['status' => 409]);
        }
        Orders::update((int) $order['id'], [
            'status' => 'cancelled',
            'trx_verified' => 0,
        ]);
        Orders::update_payment((int) $order['id'], [
            'status' => 'failed',
        ], $advance ? (string) $order['advance_method'] : '');
        return Orders::detail(Orders::find((int) $order['id']));
    }

    public function bulk_orders(\WP_REST_Request $request) {
        $params = $this->params($request);
        $ids = is_array($params['ids'] ?? null) ? $params['ids'] : [];
        $status = sanitize_key((string) ($params['status'] ?? ''));
        if (!in_array($status, Orders::STATUSES, true)) {
            return new \WP_Error('bepari_invalid_status', 'Unknown status.', ['status' => 400]);
        }
        $updated = Orders::bulk_status($ids, $status);
        return ['ok' => true, 'updated' => $updated];
    }

    public function public_nonce(): array {
        return [
            'nonce' => \Bepari\Support\PublicNonce::create(),
            'createdAt' => time(),
        ];
    }

    public function export_orders(\WP_REST_Request $request) {
        $rows = Orders::export_rows([
            'search' => sanitize_text_field((string) $request->get_param('search')),
            'status' => sanitize_key((string) $request->get_param('status')),
            'from' => sanitize_text_field((string) $request->get_param('from')),
            'to' => sanitize_text_field((string) $request->get_param('to')),
            'payment_method' => sanitize_key((string) $request->get_param('payment_method')),
            'limit' => 5000,
        ]);
        $lines = [];
        $lines[] = 'order_number,status,name,phone,email,division,district,upazila,address,method,trx_id,trx_verified,subtotal,shipping,total,collect_amount,utm_source,utm_medium,utm_campaign,fbclid,ttclid,created_at';
        foreach ($rows as $row) {
            $attr = Orders::decode_attribution($row['attribution'] ?? '');
            $lines[] = self::csv_line([
                $row['order_number'],
                $row['status'],
                $row['customer_name'],
                $row['phone'],
                $row['email'],
                $row['division_name'],
                $row['district_name'],
                $row['upazila_name'],
                (string) $row['address'],
                $row['payment_method'],
                $row['trx_id'],
                (int) $row['trx_verified'],
                $row['subtotal'],
                $row['shipping'],
                $row['total'],
                $row['collect_amount'] ?? $row['total'],
                $attr['utm_source'] ?? '',
                $attr['utm_medium'] ?? '',
                $attr['utm_campaign'] ?? '',
                $attr['fbclid'] ?? '',
                $attr['ttclid'] ?? '',
                $row['created_at'],
            ]);
        }
        // UTF-8 BOM so Excel opens Bangla correctly.
        return [
            'filename' => 'bepari-orders.csv',
            'csv' => "\xEF\xBB\xBF" . implode("\n", $lines),
        ];
    }

    public function get_onboarding(): array {
        return Options::onboarding();
    }

    public function put_onboarding(\WP_REST_Request $request): array {
        return Options::update_onboarding($this->params($request));
    }

    public function ship_order(\WP_REST_Request $request) {
        $params = $this->params($request);
        $courier = sanitize_key((string) ($params['courier'] ?? ''));
        $force = !empty($params['force']);
        return (new Shipping())->book((int) $request['id'], $courier, $force, (string) ($params['tracking_code'] ?? ''));
    }

    public function print_order(\WP_REST_Request $request) {
        $ids = [(int) $request['id']];
        $extra = $request->get_param('ids');
        if (is_array($extra)) {
            foreach ($extra as $id) {
                $ids[] = (int) $id;
            }
        } elseif (is_string($extra) && $extra !== '') {
            foreach (explode(',', $extra) as $part) {
                $ids[] = (int) trim($part);
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        $details = [];
        foreach ($ids as $id) {
            $order = Orders::find($id);
            if (!$order) {
                continue;
            }
            $details[] = Orders::detail($order);
        }
        if ($details === []) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }

        $layout = sanitize_key((string) ($request->get_param('layout') ?: 'a4'));
        if (!in_array($layout, ['a4', 'labels'], true)) {
            $layout = 'a4';
        }

        ob_start();
        if (count($details) === 1) {
            $bepari_order = $details[0];
        } else {
            $bepari_orders = $details;
        }
        $bepari_layout = $layout;
        include BEPARI_DIR . 'templates/packing-slip.php';
        $html = (string) ob_get_clean();
        return ['html' => $html];
    }

    public function list_leads(\WP_REST_Request $request): array {
        return Leads::query([
            'page' => (int) $request->get_param('page'),
            'per_page' => (int) ($request->get_param('per_page') ?: 50),
        ]) + [
            // The reminder SMS: on or off, and what it brought back.
            'reminderOn' => \Bepari\Leads\Reminders::enabled(),
            'recovery' => \Bepari\Leads\Reminders::stats(),
        ];
    }

    public function capture_lead(\WP_REST_Request $request) {
        if (RateLimit::hit('lead', 40)) {
            return new \WP_Error('bepari_rate', 'Too many requests.', ['status' => 429]);
        }
        $params = $this->params($request);
        if (!\Bepari\Support\PublicNonce::verify((string) ($params['nonce'] ?? ''))) {
            return new \WP_Error('bepari_nonce', 'The form expired.', ['status' => 403]);
        }
        $page_id = (int) ($params['page_id'] ?? 0);
        $post = get_post($page_id);
        if (!$post || $post->post_type !== PostType::TYPE || $post->post_status !== 'publish') {
            return new \WP_Error('bepari_not_found', 'Page not found.', ['status' => 404]);
        }
        $phone = Phone::normalize((string) ($params['phone'] ?? ''));
        if (Phone::error($phone) || Blacklist::has($phone)) {
            return ['ok' => true];
        }
        $session = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['session_id'] ?? '')) ?? '';
        $name = trim(bepari_clip(sanitize_text_field((string) ($params['name'] ?? '')), 100));
        Leads::capture($page_id, $phone, $session, $name);
        return ['ok' => true];
    }

    public function list_blacklist(): array {
        return ['phones' => Blacklist::all()];
    }

    public function add_blacklist(\WP_REST_Request $request) {
        $params = $this->params($request);
        $result = Blacklist::add((string) ($params['phone'] ?? ''), (string) ($params['note'] ?? ''));
        if (is_wp_error($result)) {
            return $result;
        }
        return ['phones' => $result];
    }

    public function remove_blacklist(\WP_REST_Request $request) {
        $phone = (string) ($request->get_param('phone') ?? '');
        if ($phone === '') {
            $params = $this->params($request);
            $phone = (string) ($params['phone'] ?? '');
        }
        return ['phones' => Blacklist::remove($phone)];
    }

    private static function csv_line(array $fields): string {
        $out = [];
        foreach ($fields as $field) {
            $value = (string) $field;
            // Formula injection guard for Excel/Sheets. Plain numbers and phone numbers
            // (e.g. +8801712345678, -5) are safe and must stay untouched.
            if (
                $value !== ''
                && preg_match('/^[=+\-@\t\r]/', $value)
                && !preg_match('/^[+\-]?\d+(\.\d+)?$/', $value)
            ) {
                $value = "'" . $value;
            }
            if (str_contains($value, '"') || str_contains($value, ',') || str_contains($value, "\n")) {
                $value = '"' . str_replace('"', '""', $value) . '"';
            }
            $out[] = $value;
        }
        return implode(',', $out);
    }

    public function analytics(\WP_REST_Request $request): array {
        $range = (int) $request->get_param('range');
        return Tracker::report($range);
    }

    public function event(\WP_REST_Request $request) {
        if (RateLimit::hit('event')) {
            return new \WP_Error('bepari_rate', 'Too many events.', ['status' => 429]);
        }
        $params = $this->params($request);
        if (!\Bepari\Support\PublicNonce::verify((string) ($params['nonce'] ?? ''))) {
            return new \WP_Error('bepari_nonce', 'The form expired.', ['status' => 403]);
        }
        $event = sanitize_key((string) ($params['event'] ?? ''));
        if (!in_array($event, ['page_view', 'checkout_start', 'reach'], true)) {
            return new \WP_Error('bepari_event', 'Unknown event.', ['status' => 400]);
        }
        $page_id = (int) ($params['page_id'] ?? 0);
        $post = get_post($page_id);
        if (!$post || $post->post_type !== PostType::TYPE) {
            return new \WP_Error('bepari_not_found', 'Page not found.', ['status' => 404]);
        }
        $session = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['session_id'] ?? '')) ?? '';
        if (strlen($session) < 8) {
            return ['ok' => true];
        }
        if ($event === 'reach') {
            Tracker::record_reach($page_id, $session, is_array($params['sections'] ?? null) ? $params['sections'] : []);
            return ['ok' => true];
        }
        $variant = strtolower((string) ($params['variant'] ?? ''));
        $variant = in_array($variant, ['a', 'b'], true) ? $variant : '';
        Tracker::record($page_id, $event, $session, $variant);
        return ['ok' => true];
    }

    /**
     * The delivery charge for a district from the store's WooCommerce zones.
     * cost is null when no zone delivers there; 'fallback' says the page's own
     * charges apply then (Auto). Never cached.
     */
    /** Latest orders on a page, as first name + district, for the social proof popup. Cached for a few minutes. */
    public function recent_orders(\WP_REST_Request $request) {
        if (RateLimit::hit('recent', 120)) {
            return new \WP_Error('bepari_rate', 'Too many requests.', ['status' => 429]);
        }
        $page_id = (int) $request->get_param('page_id');
        $post = get_post($page_id);
        if (!$post || $post->post_type !== \Bepari\Pages\PostType::TYPE || $post->post_status !== 'publish') {
            return ['orders' => []];
        }
        $days = 7;
        foreach (Pages::document($page_id)['sections'] as $section) {
            if ($section['type'] === 'proof' && empty($section['hidden'])) {
                $days = (int) $section['props']['days'];
            }
        }
        $key = 'bepari_recent_' . $page_id . '_' . $days;
        $orders = get_transient($key);
        if (!is_array($orders)) {
            $orders = \Bepari\Orders\Repository::recent_for_page($page_id, $days, 8);
            set_transient($key, $orders, 5 * MINUTE_IN_SECONDS);
        }
        return ['orders' => $orders];
    }

    public function shipping_quote(\WP_REST_Request $request) {
        if (RateLimit::hit('shipping', 240)) {
            return new \WP_Error('bepari_rate', 'Too many requests.', ['status' => 429]);
        }
        $page_id = (int) $request->get_param('page_id');
        $post = get_post($page_id);
        if (!$post || $post->post_type !== \Bepari\Pages\PostType::TYPE || $post->post_status !== 'publish') {
            return new \WP_Error('bepari_page_closed', 'This page is not taking orders.', ['status' => 404]);
        }
        $doc = Pages::document($page_id);
        $offer = \Bepari\Catalog\WcProduct::apply($doc['offer'], max(0, (int) $request->get_param('variation_id')));
        $source = \Bepari\Shipping\WcRates::source($offer);
        $data = ['source' => $source, 'cost' => null, 'label' => '', 'fallback' => $source === 'auto', 'ready' => true];
        $district = \Bepari\Region\Geo::district(sanitize_text_field((string) $request->get_param('district_id')));
        $bumps = \Bepari\Orders\Pricing::chosen_bumps($offer, ['bumps' => (array) $request->get_param('bumps')]);
        $qty = max(1, min(10, (int) ($request->get_param('qty') ?: 1)));
        $ready = true;
        if (\Bepari\Orders\Cart::is_multi($offer)) {
            $cart = \Bepari\Orders\Cart::from_input($offer, $request->get_param('items'), $bumps);
            $ready = $cart['problem'] === '';
            $offer['cart'] = $cart['lines'];
            $qty = \Bepari\Orders\Cart::pieces($cart['lines']);
            // Nothing picked yet is not "no delivery": the page keeps its own charge.
            $data['ready'] = $ready;
        }
        if ($source !== 'bepari' && $district !== null && $ready) {
            $tier = \Bepari\Orders\Pricing::tier_discount($offer, $qty, \Bepari\Orders\Cart::total(\Bepari\Orders\Cart::lines($offer, $qty)));
            $coupon = \Bepari\Catalog\WcCoupon::clean((string) $request->get_param('coupon'));
            $coupon_discount = 0.0;
            if ($coupon !== '' && \Bepari\Catalog\WcCoupon::enabled_for($doc)) {
                $checked = \Bepari\Catalog\WcCoupon::preview($offer, $qty, array_column($bumps, 'index'), $coupon);
                $coupon_discount = is_wp_error($checked) ? 0.0 : (float) $checked['discount'];
                $coupon = is_wp_error($checked) ? '' : $coupon;
            }
            $quote = \Bepari\Shipping\WcRates::quote($offer, $qty, $bumps, $district['id'], $district['name'], '', $tier + $coupon_discount, $coupon);
            if ($quote !== null) {
                $data['cost'] = $quote['cost'];
                $data['label'] = $quote['label'];
            }
        }
        $response = new \WP_REST_Response($data);
        $response->header('Cache-Control', 'no-store, max-age=0');
        return $response;
    }

    /**
     * Live price and stock for a landing page. A page cache can serve old HTML;
     * the page asks this once on load and corrects itself. Never cached.
     */
    public function live(\WP_REST_Request $request) {
        if (RateLimit::hit('live', 240)) {
            return new \WP_Error('bepari_rate', 'Too many requests.', ['status' => 429]);
        }
        $page_id = (int) $request->get_param('page_id');
        $post = get_post($page_id);
        if (!$post || $post->post_type !== \Bepari\Pages\PostType::TYPE || $post->post_status !== 'publish') {
            return new \WP_Error('bepari_page_closed', 'This page is not taking orders.', ['status' => 404]);
        }
        $offer = Pages::document($page_id)['offer'];
        $data = ['source' => 'custom', 'tiers' => $offer['tiers'] ?? []];
        if (\Bepari\Catalog\WcProduct::is_wc_offer($offer)) {
            $wc = is_array($offer['wc'] ?? null) ? $offer['wc'] : [];
            $data = [
                'source' => 'woocommerce',
                'tiers' => $offer['tiers'] ?? [],
                'price' => (float) $offer['price'],
                'compareAt' => (float) $offer['compareAt'],
                'variationId' => (int) $offer['variationId'],
                'available' => !empty($wc['available']),
                'stock' => $wc['stock'] ?? null,
                'backorders' => !empty($wc['backorders']),
                'variations' => array_map(static function (array $row): array {
                    return [
                        'id' => (int) $row['id'],
                        'price' => (float) $row['price'],
                        'regularPrice' => (float) $row['regularPrice'],
                        'stock' => $row['stock'],
                        'backorders' => !empty($row['backorders']),
                        'inStock' => !empty($row['inStock']),
                    ];
                }, is_array($wc['variations'] ?? null) ? $wc['variations'] : []),
                'bumps' => array_map(static function ($bump): array {
                    return ['enabled' => !empty($bump['enabled']), 'price' => (float) ($bump['price'] ?? 0)];
                }, is_array($offer['bumps'] ?? null) ? $offer['bumps'] : []),
            ];
            if (\Bepari\Orders\Cart::is_multi($offer)) {
                $data['items'] = array_map(static function (array $row): array {
                    return [
                        'id' => (int) $row['buyId'],
                        'price' => (float) $row['price'],
                        'regularPrice' => (float) $row['regularPrice'],
                        'available' => !empty($row['available']),
                        'maxQty' => (int) $row['maxQty'],
                    ];
                }, $offer['items']);
            }
        }
        $response = new \WP_REST_Response($data);
        $response->header('Cache-Control', 'no-store, max-age=0');
        return $response;
    }

    /**
     * What a coupon would take off, for the page's order summary. Saves nothing.
     */
    /**
     * The buyer's answer to the offer after the order. The order's key proves it is theirs.
     */
    public function upsell(\WP_REST_Request $request) {
        if (RateLimit::hit('upsell', 30)) {
            return new \WP_Error('bepari_rate', 'Too many requests.', ['status' => 429]);
        }
        $params = $this->params($request);
        if (!\Bepari\Support\PublicNonce::verify((string) ($params['nonce'] ?? ''))) {
            return new \WP_Error('bepari_nonce', 'The form expired.', ['status' => 403]);
        }
        $order = Orders::find_by_number(sanitize_text_field((string) ($params['number'] ?? '')));
        if (!$order || !hash_equals(Renderer::order_key($order), (string) ($params['key'] ?? ''))) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 403]);
        }
        $lang = ($order['language'] ?? 'en') === 'bn' ? 'bn' : 'en';
        if (($params['answer'] ?? '') !== 'yes') {
            \Bepari\Orders\Upsell::decline($order);
            return ['ok' => true];
        }
        $result = \Bepari\Orders\Upsell::accept($order);
        if (is_wp_error($result)) {
            return new \WP_Error('bepari_upsell_gone', \Bepari\I18n\Catalog::line($lang, 'upsell_gone'), ['status' => 409]);
        }
        $total = Renderer::money($result['total'], $lang);
        return [
            'ok' => true,
            'total' => $result['total'],
            'totalText' => $total,
            'message' => sprintf(\Bepari\I18n\Catalog::line($lang, 'upsell_added'), $total),
        ];
    }

    public function list_reviews(\WP_REST_Request $request): array {
        $status = $request->get_param('status') === 'approved' ? 'approved' : 'waiting';
        return [
            'reviews' => \Bepari\Reviews\Reviews::all($status),
            'askOn' => \Bepari\Reviews\Reviews::enabled(),
        ];
    }

    public function review_action(\WP_REST_Request $request) {
        $action = sanitize_key((string) $request->get_param('action'));
        if (!in_array($action, ['approve', 'hold', 'delete', 'show'], true)) {
            return new \WP_Error('bepari_bad_action', 'Unknown action.', ['status' => 400]);
        }
        return \Bepari\Reviews\Reviews::act((int) $request['id'], $action);
    }

    public function upsell_stats(\WP_REST_Request $request): array {
        return \Bepari\Orders\Upsell::stats((int) $request['id']);
    }

    public function coupon(\WP_REST_Request $request) {
        if (RateLimit::hit('coupon', 30)) {
            return new \WP_Error('bepari_rate', 'Too many attempts.', ['status' => 429]);
        }
        $params = $this->params($request);
        // Same form token as checkout (dev-bepari): it does not depend on who is signed in.
        if (!\Bepari\Support\PublicNonce::verify((string) ($params['nonce'] ?? ''))) {
            return new \WP_Error('bepari_nonce', 'The form expired.', ['status' => 403]);
        }
        $page_id = (int) ($params['page_id'] ?? 0);
        $post = get_post($page_id);
        if (!$post || $post->post_type !== \Bepari\Pages\PostType::TYPE || $post->post_status !== 'publish') {
            return new \WP_Error('bepari_page_closed', 'This page is not taking orders.', ['status' => 409]);
        }
        $doc = Pages::document($page_id);
        $lang = $doc['language'];
        if (!\Bepari\Catalog\WcCoupon::enabled_for($doc)) {
            return new \WP_Error('bepari_coupon_invalid', \Bepari\I18n\Catalog::line($lang, 'coupon_invalid'), ['status' => 400]);
        }
        $offer = \Bepari\Catalog\WcProduct::apply($doc['offer'], max(0, (int) ($params['variation_id'] ?? 0)));
        $qty = max(1, min(10, (int) ($params['qty'] ?? 1)));
        $indexes = array_column(\Bepari\Orders\Pricing::chosen_bumps($offer, $params), 'index');
        if (\Bepari\Orders\Cart::is_multi($offer)) {
            $cart = \Bepari\Orders\Cart::from_input($offer, $params['items'] ?? []);
            if ($cart['problem'] !== '') {
                return new \WP_Error('bepari_coupon_invalid', \Bepari\I18n\Catalog::line($lang, $cart['problem']), ['status' => 400]);
            }
            $offer['cart'] = $cart['lines'];
            $qty = \Bepari\Orders\Cart::pieces($cart['lines']);
        }
        $result = \Bepari\Catalog\WcCoupon::preview($offer, $qty, $indexes, (string) ($params['code'] ?? ''));
        if (is_wp_error($result)) {
            $message = $result->get_error_message();
            return new \WP_Error('bepari_coupon_invalid', $message !== '' ? $message : \Bepari\I18n\Catalog::line($lang, 'coupon_invalid'), ['status' => 400]);
        }
        return ['ok' => true, 'discount' => $result['discount'], 'code' => $result['code']];
    }

    public function send_otp(\WP_REST_Request $request) {
        if (RateLimit::hit('otp')) {
            return new \WP_Error('bepari_rate', 'Too many OTP requests.', ['status' => 429]);
        }
        $params = $this->params($request);
        if (!\Bepari\Support\PublicNonce::verify((string) ($params['nonce'] ?? ''))) {
            return new \WP_Error('bepari_nonce', 'The form expired.', ['status' => 403]);
        }
        $lang = ($params['lang'] ?? '') === 'bn' ? 'bn' : 'en';
        return \Bepari\Notify\Otp::send((string) ($params['phone'] ?? ''), $lang);
    }

    public function verify_trx(\WP_REST_Request $request) {
        $result = WalletVerifier::verify_order((int) $request['id']);
        if (empty($result['ok'])) {
            return new \WP_Error('bepari_verify_failed', (string) ($result['message'] ?? 'Verify failed.'), ['status' => 400]);
        }
        $order = Orders::find((int) $request['id']);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        $detail = Orders::detail($order);
        $detail['verify'] = $result;
        return $detail;
    }

    public function courier_webhook(\WP_REST_Request $request) {
        return Webhooks::handle((string) $request['courier'], $request);
    }

    public function settle_cod(\WP_REST_Request $request) {
        $order = Orders::find((int) $request['id']);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        if (($order['payment_method'] ?? '') !== 'cod') {
            return new \WP_Error('bepari_not_cod', 'Only COD orders can be settled.', ['status' => 400]);
        }
        $params = $this->params($request);
        $expected = (float) ($order['collect_amount'] ?? $order['total']);
        $received = $request->has_param('received') || array_key_exists('received', $params)
            ? round((float) ($params['received'] ?? $request->get_param('received')), 2)
            : $expected;
        if ($received < 0 || $received > ((float) $order['total'] + 1)) {
            return new \WP_Error('bepari_invalid_collect', 'Received amount looks invalid.', ['status' => 400]);
        }
        $short = max(0, round($expected - $received, 2));
        $fields = [
            'cod_received' => $received,
            'cod_settled' => 1,
            'cod_settled_at' => current_time('mysql'),
            'cod_short' => $short,
            'collect_amount' => $received,
        ];
        // Never flip a returned order back to delivered.
        if (($order['status'] ?? '') !== 'returned' && !in_array($order['status'], ['delivered', 'paid'], true)) {
            if (Orders::can_transition((string) $order['status'], 'delivered')) {
                $fields['status'] = 'delivered';
            }
        }
        Orders::update((int) $order['id'], $fields);
        if ($short > 0) {
            Orders::add_note((int) $order['id'], sprintf('COD short: ৳%.2f (expected ৳%.2f, received ৳%.2f)', $short, $expected, $received));
        }
        return Orders::detail(Orders::find((int) $order['id']));
    }

    public function checkout(\WP_REST_Request $request) {
        $params = $this->params($request);
        return (new Checkout())->place($params);
    }

    public function ssl_return(\WP_REST_Request $request): void {
        $url = (new SslCommerzGateway())->handle_return($request);
        wp_safe_redirect($url);
        exit;
    }

    public function ssl_ipn(\WP_REST_Request $request): \WP_REST_Response {
        $code = (new SslCommerzGateway())->handle_ipn($request);
        return new \WP_REST_Response(['ok' => $code === 200], $code);
    }

    private function params(\WP_REST_Request $request): array {
        $json = $request->get_json_params();
        return is_array($json) ? $json : $request->get_params();
    }

    private function fonts(): array {
        return [
            '"Source Sans 3", "Noto Sans Bengali", sans-serif',
            '"Noto Sans", "Noto Sans Bengali", sans-serif',
            'system-ui, "Noto Sans Bengali", sans-serif',
            '"Hind Siliguri", "Source Sans 3", sans-serif',
            '"Anek Bangla", "Source Sans 3", sans-serif',
            '"Noto Sans Bengali", "Source Sans 3", sans-serif',
        ];
    }

}
