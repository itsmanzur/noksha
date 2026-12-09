<?php
/**
 * Public landing styles, pixels, and the order form script.
 *
 * @package Bepari
 */

namespace Bepari\Front;

use Bepari\Brand\Tokens;
use Bepari\Options;
use Bepari\Pages\PostType;
use Bepari\Pages\Renderer;
use Bepari\Pages\Repository;

final class Assets {
    public function register(): void {
        add_action('template_redirect', [$this, 'prime_variant'], 1);
        add_action('template_redirect', [$this, 'nocache_thankyou'], 0);
        add_action('wp_enqueue_scripts', [$this, 'enqueue']);
        add_action('wp_print_styles', [$this, 'dequeue_theme'], 100);
        // A fast page: only Bepari's own files (see lean()).
        add_action('template_redirect', [$this, 'lean_head'], 20);
        add_action('wp_enqueue_scripts', [$this, 'lean_scripts'], PHP_INT_MAX);
        add_action('wp_print_footer_scripts', [$this, 'lean_scripts'], 1);
        add_action('wp_head', [$this, 'seo'], 5);
        add_action('wp_head', [$this, 'pixels'], 20);
        add_filter('pre_get_document_title', [$this, 'document_title']);
        add_filter('rocket_cache_reject_uri', [$this, 'exclude_cache']);
        add_filter('sgo_javascript_combine_exclude_js_files', [$this, 'exclude_js']);
        add_filter('template_include', [$this, 'template']);
    }

    public function nocache_thankyou(): void {
        if (!is_singular(PostType::TYPE) && !is_page()) {
            return;
        }
        $order = isset($_GET['bpr_order']) ? sanitize_text_field(wp_unslash($_GET['bpr_order'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($order === '') {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            header('X-LiteSpeed-Cache-Control: no-cache');
            nocache_headers();
        }
    }

    public function prime_variant(): void {
        if (!is_singular(PostType::TYPE)) {
            return;
        }
        $id = (int) get_queried_object_id();
        $payload = Repository::payload($id);
        if (is_wp_error($payload)) {
            return;
        }
        Renderer::variant_for($id, is_array($payload['ab'] ?? null) ? $payload['ab'] : []);
    }

    public function template(string $template): string {
        if (is_singular(PostType::TYPE)) {
            return BEPARI_DIR . 'templates/landing.php';
        }
        return $template;
    }

    public function enqueue(): void {
        // A store page showing an order's confirmation needs the same files, without the landing page's own code.
        $confirmation = is_singular(PostType::TYPE) ? null : Confirmation::context();
        if (!is_singular(PostType::TYPE) && $confirmation === null) {
            return;
        }
        $payload = $confirmation ?? Repository::payload((int) get_queried_object_id());
        if (is_wp_error($payload)) {
            return;
        }
        $payload = Renderer::apply_variant($payload);
        wp_enqueue_style(
            'bepari-fonts',
            BEPARI_URL . 'assets/fonts.css',
            [],
            BEPARI_VERSION
        );
        wp_enqueue_style('bepari-landing', BEPARI_URL . 'assets/landing.css', ['bepari-fonts'], BEPARI_VERSION);
        $tokens = Tokens::merge(is_array($payload['tokens']) ? $payload['tokens'] : null);
        wp_add_inline_style('bepari-landing', Tokens::css($tokens));
        $code = $confirmation === null ? Renderer::custom_code($payload) : ['css' => '', 'js' => []];
        if ($code['css'] !== '') {
            wp_add_inline_style('bepari-landing', $code['css']);
        }
        if ($code['js'] !== []) {
            add_action('wp_footer', static function () use ($code): void {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the seller's own scripts, saved only by users with unfiltered_html.
                echo Renderer::script_tags($code['js']);
            }, 100);
        }
        $hero = '';
        foreach (($payload['sections'] ?? []) as $section) {
            if (($section['type'] ?? '') === 'hero' && !empty($section['props']['imageUrl'])) {
                $hero = (string) $section['props']['imageUrl'];
                break;
            }
        }
        if ($hero === '' && !empty($payload['offer']['imageUrl'])) {
            $hero = (string) $payload['offer']['imageUrl'];
        }
        if ($hero !== '' && $confirmation === null) {
            add_action('wp_head', static function () use ($hero): void {
                echo '<link rel="preload" as="image" href="' . esc_url($hero) . '">' . "\n";
            }, 2);
        }
        wp_enqueue_script('bepari-landing', BEPARI_URL . 'assets/landing.js', [], BEPARI_VERSION, [
            'in_footer' => true,
            'strategy' => 'defer',
        ]);
        wp_add_inline_script(
            'bepari-landing',
            'window.bepariFront = ' . wp_json_encode(Renderer::script_config($payload, false)) . ';',
            'before'
        );
    }

    public function dequeue_theme(): void {
        if (!is_singular(PostType::TYPE)) {
            return;
        }
        global $wp_styles;
        if (!$wp_styles instanceof \WP_Styles) {
            return;
        }
        foreach ((array) $wp_styles->queue as $handle) {
            if (in_array($handle, ['admin-bar', 'bepari-landing', 'bepari-fonts'], true)) {
                continue;
            }
            wp_dequeue_style($handle);
        }
    }

    /** @var array<int, bool> Per page, for this request. */
    private static array $lean = [];

    /**
     * Whether this landing page loads only Bepari's files. Other plugins' and the
     * theme's scripts (jQuery, cart scripts, sliders...) cost a slow phone seconds
     * and the page does not use them. A page with a Shortcode section keeps them,
     * since another plugin's shortcode may need its scripts.
     */
    public static function lean(int $id = 0): bool {
        $id = $id ?: (int) get_queried_object_id();
        if (isset(self::$lean[$id])) {
            return self::$lean[$id];
        }
        $lean = false;
        if ($id > 0 && get_post_type($id) === PostType::TYPE && (Options::settings()['lean_pages'] ?? true)) {
            $payload = Repository::payload($id);
            if (!is_wp_error($payload)) {
                $sections = [];
                foreach ((array) ($payload['sections'] ?? []) as $section) {
                    // A shared section is stored elsewhere: look inside it too.
                    $sections[] = is_array($section) && ($section['type'] ?? '') === 'shared'
                        ? (\Bepari\Pages\Library::shared_section((string) ($section['props']['ref'] ?? '')) ?? [])
                        : $section;
                }
                $lean = !str_contains((string) wp_json_encode($sections), '"type":"shortcode"');
            }
        }
        /**
         * Filters whether a landing page loads only Bepari's own scripts.
         *
         * @param bool $lean True for a fast page.
         * @param int  $id   The landing page.
         */
        return self::$lean[$id] = (bool) apply_filters('bepari_lean_page', $lean, $id);
    }

    public function lean_head(): void {
        if (!is_singular(PostType::TYPE) || !self::lean()) {
            return;
        }
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_print_styles', 'print_emoji_styles');
        // Font preloads that themes print into the head: the page uses its own fonts.
        add_action('wp_head', static function (): void {
            ob_start();
        }, PHP_INT_MIN);
        add_action('wp_head', static function (): void {
            $head = (string) ob_get_clean();
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the head as WordPress printed it, minus other fonts' preloads.
            echo self::strip_font_preloads($head);
        }, PHP_INT_MAX);
    }

    public static function strip_font_preloads(string $html): string {
        return (string) preg_replace_callback('/<link\b[^>]*>\s*/i', static function (array $match): string {
            $tag = $match[0];
            if (!preg_match('/\brel\s*=\s*["\']?preload/i', $tag) || !preg_match('/\bas\s*=\s*["\']?font/i', $tag)) {
                return $tag;
            }
            return str_contains($tag, BEPARI_URL) ? $tag : '';
        }, $html);
    }

    /** Leaves only Bepari's scripts (and the admin bar's) in the queue. */
    public function lean_scripts(): void {
        if (!is_singular(PostType::TYPE) || !self::lean()) {
            return;
        }
        global $wp_scripts;
        if (!$wp_scripts instanceof \WP_Scripts) {
            return;
        }
        $keep = ['bepari-landing', 'admin-bar'];
        $payload = Repository::payload((int) get_queried_object_id());
        // The seller's own scripts may use jQuery.
        if (!is_wp_error($payload) && Renderer::custom_code($payload)['js'] !== []) {
            $keep[] = 'jquery';
        }
        /**
         * Filters the scripts a fast landing page keeps.
         *
         * @param string[] $keep Script handles.
         */
        $keep = (array) apply_filters('bepari_lean_keep_scripts', $keep);
        foreach ((array) $wp_scripts->queue as $handle) {
            if (!in_array($handle, $keep, true)) {
                wp_dequeue_script($handle);
            }
        }
    }

    public function document_title(string $title): string {
        if (!is_singular(PostType::TYPE)) {
            return $title;
        }
        $payload = Repository::payload((int) get_queried_object_id());
        if (is_wp_error($payload)) {
            return $title;
        }
        $seo = Renderer::seo_tags($payload);
        return $seo['title'] !== '' ? $seo['title'] : $title;
    }

    public function seo(): void {
        if (!is_singular(PostType::TYPE)) {
            return;
        }
        $payload = Repository::payload((int) get_queried_object_id());
        if (is_wp_error($payload)) {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seo_tags escapes attributes.
        echo Renderer::seo_tags($payload)['html'];
    }

    /**
     * Keep offer pages out of full-page caches that break checkout/thank-you.
     *
     * @param array<int, string> $uris
     * @return array<int, string>
     */
    public function exclude_cache(array $uris): array {
        $uris[] = '/offer/(.*)';
        $uris[] = '/wp-json/bepari/v1/(.*)';
        return $uris;
    }

    /**
     * @param array<int, string> $files
     * @return array<int, string>
     */
    public function exclude_js(array $files): array {
        $files[] = 'bepari-landing';
        return $files;
    }

    public function pixels(): void {
        if (!is_singular(PostType::TYPE) && Confirmation::context() === null) {
            return;
        }
        $pixels = Options::settings()['pixels'];
        $meta = preg_replace('/\D+/', '', (string) ($pixels['meta'] ?? '')) ?? '';
        $ga = (string) ($pixels['ga4'] ?? '');
        $ga = preg_match('/^G-[A-Z0-9]+$/', $ga) ? $ga : '';
        $tiktok = preg_replace('/[^A-Za-z0-9]/', '', (string) ($pixels['tiktok'] ?? '')) ?? '';
        if ($meta === '' && $ga === '' && $tiktok === '') {
            return;
        }
        // The pixels' own libraries (about 250 KB) load once the page and its order
        // form are ready, so a slow phone spends its bandwidth on the page first.
        // Until then the calls wait in each pixel's queue; nothing is lost.
        echo "<script>window.bprPixelLoad=function(src){var go=function(){var s=document.createElement('script');s.async=!0;s.src=src;document.head.appendChild(s)};document.readyState==='loading'?document.addEventListener('DOMContentLoaded',go):go()};</script>\n";
        if ($meta !== '') {
            echo "<script>!function(f){if(f.fbq)return;var n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];bprPixelLoad('https://connect.facebook.net/en_US/fbevents.js')}(window);fbq('init','" . esc_js($meta) . "');fbq('track','PageView');</script>\n";
        }
        if ($ga !== '') {
            echo "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . esc_js($ga) . "');bprPixelLoad('https://www.googletagmanager.com/gtag/js?id=" . esc_js($ga) . "');</script>\n";
        }
        if ($tiktok !== '') {
            echo "<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=['page','track','identify','instances','debug','on','off','once','ready','alias','group','enableCookie','disableCookie'];ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.load=function(e){bprPixelLoad('https://analytics.tiktok.com/i18n/pixel/events.js');ttq._i=ttq._i||{};ttq._i[e]=[];ttq._t=ttq._t||{};ttq._t[e]=+new Date};}(window,document,'ttq');ttq.load('" . esc_js($tiktok) . "');ttq.page();</script>\n";
        }
    }
}
