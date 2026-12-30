<?php
/**
 * Plugin Name: Bepari
 * Description: Landing pages, COD orders, courier and SMS for Bangladeshi shops.
 * Version: 0.6.10
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Author: Bepari
 * Text Domain: bepari
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Bepari
 */

if (!defined('ABSPATH')) {
    exit;
}

define('BEPARI_VERSION', '0.6.10');
define('BEPARI_FILE', __FILE__);
define('BEPARI_DIR', plugin_dir_path(__FILE__));
define('BEPARI_URL', plugin_dir_url(__FILE__));

if (version_compare(PHP_VERSION, '8.1', '<')) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
            'Bepari needs PHP 8.1 or newer. This site is running PHP %s.',
            PHP_VERSION
        )) . '</p></div>';
    });
    return;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Bepari\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = BEPARI_DIR . 'src/' . str_replace('\\', '/', $relative) . '.php';
    if (function_exists('wp_normalize_path')) {
        $path = wp_normalize_path($path);
    }
    if (is_file($path)) {
        require_once $path;
    }
});

/**
 * Shorten text when the mbstring extension is turned off.
 */
function bepari_clip(string $text, int $limit): string {
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $limit);
    }
    return substr($text, 0, $limit);
}

/**
 * Activation stays inside WordPress even when table setup fails.
 */
function bepari_activate(): void {
    try {
        if (!is_file(BEPARI_DIR . 'src/Activator.php')) {
            update_option(
                'bepari_activation_error',
                'Bepari is missing src/Activator.php. Copy the whole bepari folder into wp-content/plugins/bepari.',
                false
            );
            return;
        }
        \Bepari\Activator::activate();
        delete_option('bepari_activation_error');
    } catch (\Throwable $error) {
        update_option('bepari_activation_error', $error->getMessage(), false);
    }
}

/**
 * A caught error is shown once: a fault that is still there saves it again on the
 * next request, while an old one (a hiccup during an update) does not stay forever.
 */
function bepari_activation_notice(): void {
    $message = get_option('bepari_activation_error');
    // Left for someone who can act on it.
    if (!is_string($message) || $message === '' || !current_user_can('activate_plugins')) {
        return;
    }
    echo '<div class="notice notice-error"><p>' . esc_html('Bepari: ' . $message) . '</p></div>';
    delete_option('bepari_activation_error');
}

register_activation_hook(BEPARI_FILE, 'bepari_activate');
register_deactivation_hook(BEPARI_FILE, ['Bepari\\Activator', 'deactivate']);
add_action('admin_notices', 'bepari_activation_notice');

add_action('plugins_loaded', static function (): void {
    try {
        Bepari\Plugin::instance()->boot();
    } catch (\Throwable $error) {
        update_option('bepari_activation_error', $error->getMessage(), false);
    }
});
