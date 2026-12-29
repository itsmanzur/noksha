<?php
/**
 * WordPress admin screen that mounts the Bepari app.
 *
 * @package Bepari
 */

namespace Bepari\Admin;

use Bepari\Brand\Tokens;
use Bepari\Caps;
use Bepari\I18n\Locale;
use Bepari\Options;
// Prefs lives in this namespace.

final class Menu {
    public function register(): void {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_filter('admin_body_class', [$this, 'body_class']);
    }

    public function menu(): void {
        add_menu_page(
            'Bepari',
            'Bepari',
            Caps::MANAGE,
            'bepari',
            [$this, 'render'],
            'dashicons-welcome-widgets-menus',
            56
        );
    }

    public function render(): void {
        echo '<div id="bepari-root"></div>';
    }

    public function body_class(string $classes): string {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && $screen->id === 'toplevel_page_bepari') {
            $classes .= ' bepari-screen';
        }
        return $classes;
    }

    public function assets(string $hook): void {
        if ($hook !== 'toplevel_page_bepari') {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_style(
            'bepari-fonts',
            BEPARI_URL . 'assets/fonts.css',
            [],
            BEPARI_VERSION
        );

        $asset_path = BEPARI_DIR . 'build/admin.asset.php';
        $script_path = BEPARI_DIR . 'build/admin.js';
        if (!is_file($asset_path) || !is_file($script_path)) {
            wp_add_inline_style('wp-admin', '');
            add_action('admin_notices', static function (): void {
                echo '<div class="notice notice-error"><p>' . esc_html__('Bepari admin assets are missing. Run npm run build inside the plugin folder.', 'bepari') . '</p></div>';
            });
            return;
        }

        $asset = require $asset_path;
        $dependencies = array_values(array_filter(
            (array) ($asset['dependencies'] ?? []),
            static function ($handle): bool {
                return is_string($handle) && wp_script_is($handle, 'registered');
            }
        ));
        wp_enqueue_script(
            'bepari-admin',
            BEPARI_URL . 'build/admin.js',
            $dependencies,
            $asset['version'],
            true
        );
        $style_deps = ['bepari-fonts'];
        if (is_file(BEPARI_DIR . 'build/admin.css')) {
            wp_enqueue_style(
                'bepari-admin-app',
                BEPARI_URL . 'build/admin.css',
                $style_deps,
                $asset['version'] . '.' . (int) filemtime(BEPARI_DIR . 'build/admin.css')
            );
            wp_style_add_data('bepari-admin-app', 'rtl', 'replace');
            $style_deps[] = 'bepari-admin-app';
        }
        if (is_file(BEPARI_DIR . 'build/style-admin.css')) {
            wp_enqueue_style(
                'bepari-admin',
                BEPARI_URL . 'build/style-admin.css',
                $style_deps,
                // The asset version is the script's hash; add the stylesheet's own time so a
                // CSS-only change is not served from the browser cache.
                $asset['version'] . '.' . (int) filemtime(BEPARI_DIR . 'build/style-admin.css')
            );
            wp_style_add_data('bepari-admin', 'rtl', 'replace');
        }
        $locale = Locale::preference();
        $user = wp_get_current_user();
        $settings = Options::settings();
        $store = trim((string) ($settings['store_name'] ?? ''));
        if ($store === '') {
            $store = trim((string) get_bloginfo('name')) ?: 'Bepari';
        }
        wp_add_inline_script(
            'bepari-admin',
            'window.bepariBoot = ' . wp_json_encode([
                'root' => esc_url_raw(rest_url('bepari/v1/')),
                'adminUrl' => esc_url_raw(admin_url()),
                'nonce' => wp_create_nonce('wp_rest'),
                'locale' => $locale,
                'theme' => Prefs::theme(),
                'tokens' => Tokens::current(),
                'sandbox' => (bool) $settings['sandbox'],
                'user' => $user->display_name,
                'userInitial' => strtoupper(substr((string) ($user->display_name ?: $user->user_login), 0, 1)),
                'storeName' => $store,
                'counts' => Prefs::shell_counts(),
                // Minutes ahead of UTC: saved times are in the site's time zone, not the browser's.
                'utcOffset' => intdiv(wp_timezone()->getOffset(new \DateTimeImmutable('now')), 60),
                // Sent with the page so the first screen does not have to ask for them.
                'onboarding' => Options::onboarding(),
                'hasPages' => get_posts([
                    'post_type' => \Bepari\Pages\PostType::TYPE,
                    'post_status' => 'any',
                    'numberposts' => 1,
                    'fields' => 'ids',
                ]) !== [],
                'debug' => defined('WP_DEBUG') && WP_DEBUG,
                'unfilteredHtml' => current_user_can('unfiltered_html'),
                'version' => BEPARI_VERSION,
            ]) . ';',
            'before'
        );
    }
}
