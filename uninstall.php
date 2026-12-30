<?php
/**
 * Remove Bepari data when the plugin is deleted from WordPress.
 *
 * @package Bepari
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * @param int $blog_id
 */
function bepari_uninstall_site(int $blog_id = 0): void {
    if ($blog_id > 0) {
        switch_to_blog($blog_id);
    }

    global $wpdb;

    // Scheduled tasks and short-lived caches go in any case.
    foreach (['bepari_lead_reminders', 'bepari_review_requests', 'bepari_heartbeat', 'bepari_cleanup'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_bepari\_%' OR option_name LIKE '\_transient\_timeout\_bepari\_%'");

    // Orders, pages and settings stay unless the store asked for them to go
    // (Settings > Advanced), so deleting the plugin by mistake loses nothing.
    $settings = get_option('bepari_settings', []);
    if (empty($settings['remove_data'])) {
        if ($blog_id > 0) {
            restore_current_blog();
        }
        return;
    }

    $tables = [
        'bepari_orders',
        'bepari_order_items',
        'bepari_payments',
        'bepari_events',
        'bepari_leads',
        'bepari_order_notes',
        'bepari_blacklist',
    ];
    foreach ($tables as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    foreach ([
        'bepari_settings',
        'bepari_secrets',
        'bepari_meta_check',
        'bepari_tokens',
        'bepari_db_version',
        'bepari_onboarding',
        'bepari_courier_hooks',
        'bepari_blacklist',
        'bepari_activation_error',
        'bepari_ad_spend',
        'bepari_profit_costs',
        'bepari_library',
        'bepari_cron',
        'bepari_failures',
        'bepari_cleanup',
        'bepari_sms_balance',
    ] as $option) {
        delete_option($option);
    }

    $wpdb->delete($wpdb->usermeta, ['meta_key' => 'bepari_locale']);

    if (get_role('bepari_manager')) {
        remove_role('bepari_manager');
    }
    foreach (wp_roles()->roles as $role_key => $_role) {
        $role = get_role($role_key);
        if (!$role) {
            continue;
        }
        $role->remove_cap('bepari_manage');
        $role->remove_cap('bepari_manage_settings');
    }

    // Landing pages and their saved versions.
    $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('bepari_page', 'bepari_version')");
    foreach ($ids as $id) {
        wp_delete_post((int) $id, true);
    }

    if ($blog_id > 0) {
        restore_current_blog();
    }
}

if (is_multisite()) {
    $site_ids = get_sites(['fields' => 'ids', 'number' => 0]);
    foreach ($site_ids as $site_id) {
        bepari_uninstall_site((int) $site_id);
    }
} else {
    bepari_uninstall_site();
}
