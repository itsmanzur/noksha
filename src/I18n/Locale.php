<?php
/**
 * Per-user admin language. The rest of wp-admin stays on the site locale.
 *
 * @package Bepari
 */

namespace Bepari\I18n;

use Bepari\Options;

final class Locale {
    public function register(): void {
        add_filter('determine_locale', [$this, 'filter_locale']);
        add_action('init', [$this, 'load_textdomain']);
    }

    public function load_textdomain(): void {
        load_plugin_textdomain('bepari', false, dirname(plugin_basename(BEPARI_FILE)) . '/languages');
    }

    public function filter_locale($locale): string {
        $locale = is_string($locale) ? $locale : 'en_US';
        if (!$this->is_bepari_request()) {
            return $locale;
        }
        $pref = isset($_COOKIE['bepari_locale']) ? sanitize_key(wp_unslash($_COOKIE['bepari_locale'])) : '';
        if ($pref === 'bn') {
            return 'bn_BD';
        }
        if ($pref === 'en') {
            return 'en_US';
        }
        return $locale;
    }

    public static function preference(): string {
        $pref = '';
        if (is_user_logged_in()) {
            $pref = (string) get_user_meta(get_current_user_id(), 'bepari_locale', true);
        }
        // Someone whose WordPress profile is in Bangla reads this screen in Bangla too.
        if ($pref !== 'en' && $pref !== 'bn' && is_user_logged_in() && str_starts_with(get_user_locale(), 'bn')) {
            $pref = 'bn';
        }
        if ($pref !== 'en' && $pref !== 'bn') {
            $pref = Options::settings()['default_language'] === 'bn' ? 'bn' : 'en';
        }
        return $pref;
    }

    public static function persist(string $locale): void {
        $locale = $locale === 'bn' ? 'bn' : 'en';
        update_user_meta(get_current_user_id(), 'bepari_locale', $locale);
        $path = defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/';
        setcookie('bepari_locale', $locale, [
            'expires' => time() + YEAR_IN_SECONDS,
            'path' => $path,
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['bepari_locale'] = $locale;
    }

    private function is_bepari_request(): bool {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
        if (str_contains($uri, '/wp-json/bepari/')) {
            return true;
        }
        if (!is_admin()) {
            return false;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return $page === 'bepari';
    }
}
