<?php
/**
 * Remove Noksha data when the plugin is deleted from WordPress.
 *
 * @package Noksha
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * @param int $blog_id
 */
function noksha_uninstall_site(int $blog_id = 0): void {
    if ($blog_id > 0) {
        switch_to_blog($blog_id);
    }

    global $wpdb;

    // Scheduled tasks and short-lived caches go in any case.
    foreach (['noksha_lead_reminders', 'noksha_review_requests', 'noksha_heartbeat', 'noksha_cleanup'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_noksha\_%' OR option_name LIKE '\_transient\_timeout\_noksha\_%'");

    // Orders, pages and settings stay unless the store asked for them to go
    // (Settings > Advanced), so deleting the plugin by mistake loses nothing.
    $settings = get_option('noksha_settings', []);
    if (empty($settings['remove_data'])) {
        if ($blog_id > 0) {
            restore_current_blog();
        }
        return;
    }

    $tables = [
        'noksha_orders',
        'noksha_order_items',
        'noksha_payments',
        'noksha_events',
        'noksha_leads',
        'noksha_order_notes',
        'noksha_blacklist',
    ];
    foreach ($tables as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    foreach ([
        'noksha_settings',
        'noksha_secrets',
        'noksha_tokens',
        'noksha_db_version',
        'noksha_onboarding',
        'noksha_blacklist',
        'noksha_activation_error',
        'noksha_ad_spend',
        'noksha_profit_costs',
        'noksha_library',
        'noksha_cron',
        'noksha_failures',
        'noksha_cleanup',
        'noksha_sms_balance',
    ] as $option) {
        delete_option($option);
    }

    $wpdb->delete($wpdb->usermeta, ['meta_key' => 'noksha_locale']);

    if (get_role('noksha_manager')) {
        remove_role('noksha_manager');
    }
    foreach (wp_roles()->roles as $role_key => $_role) {
        $role = get_role($role_key);
        if (!$role) {
            continue;
        }
        $role->remove_cap('noksha_manage');
        $role->remove_cap('noksha_manage_settings');
    }

    // Landing pages and their saved versions.
    $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('noksha_page', 'noksha_version')");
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
        noksha_uninstall_site((int) $site_id);
    }
} else {
    noksha_uninstall_site();
}
