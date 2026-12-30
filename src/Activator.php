<?php
/**
 * Installs tables and flushes rewrite rules.
 *
 * @package Bepari
 */

namespace Bepari;

final class Activator {
    public const DB_VERSION = '20';

    /** @var array<string, int> Table suffix → minimum DB version that created it. */
    private const TABLE_SINCE = [
        'orders' => 1,
        'order_items' => 1,
        'payments' => 1,
        'events' => 1,
        'leads' => 2,
        'order_notes' => 7,
        'blacklist' => 7,
    ];

    /**
     * Cached table-existence check based on DB version (avoids SHOW TABLES).
     */
    public static function has_table(string $suffix): bool {
        $need = self::TABLE_SINCE[$suffix] ?? null;
        if ($need === null) {
            return false;
        }
        // Tables were just created by install_tables(); the stored version is stale until the end.
        if (self::$installing) {
            return true;
        }
        if (array_key_exists($suffix, self::$table_memo)) {
            return self::$table_memo[$suffix];
        }
        $installed = (float) get_option('bepari_db_version', '0');
        return self::$table_memo[$suffix] = ($installed >= $need);
    }

    /** @var array<string, bool> */
    private static array $table_memo = [];

    /** True while install/upgrade migrations run (version option not yet bumped). */
    private static bool $installing = false;

    private static function finish_install(): void {
        self::$installing = false;
        self::$table_memo = [];
    }

    /**
     * False while this request still runs older Bepari code next to the new
     * files: during an update, classes loaded before the files changed stay in
     * memory (an old Fraud\Blacklist without migrate_from_option(), say). The
     * upgrade then waits for the next request instead of failing.
     */
    public static function code_is_current(): bool {
        foreach ([
            [\Bepari\Fraud\Blacklist::class, 'migrate_from_option'],
            [\Bepari\Pages\Repository::class, 'fix_duplicate_slugs'],
            [Caps::class, 'install'],
        ] as [$class, $method]) {
            if (!method_exists($class, $method)) {
                return false;
            }
        }
        return true;
    }

    public static function activate(): void {
        if (!self::code_is_current()) {
            // The next request runs maybe_upgrade() with the new code throughout.
            return;
        }
        Caps::install();
        self::migrate_event_column();
        self::install_tables();
        self::$installing = true;
        self::migrate_event_column();
        self::migrate_order_columns();
        self::migrate_paid_collect();
        \Bepari\Fraud\Blacklist::migrate_from_option();
        // v12: drafts could share a published page's slug and hide it (404).
        \Bepari\Pages\Repository::fix_duplicate_slugs();
        self::finish_install();
        $type = new Pages\PostType();
        $type->register();
        if (did_action('init')) {
            $type->register_type();
        }
        flush_rewrite_rules(false);
        update_option('bepari_db_version', self::DB_VERSION, true);
        if (get_option('bepari_settings') === false) {
            add_option('bepari_settings', Options::default_settings(), '', false);
        }
        if (get_option('bepari_secrets') === false) {
            add_option('bepari_secrets', Options::default_secrets(), '', false);
        }
        if (get_option('bepari_tokens') === false) {
            add_option('bepari_tokens', Brand\Tokens::preset('ink'), '', false);
        }
        if (get_option('bepari_onboarding') === false) {
            add_option('bepari_onboarding', [
                'dismissed' => false,
                'payments' => false,
                'test_order' => false,
                'pixels' => false,
            ], '', false);
        }
    }

    public static function deactivate(): void {
        flush_rewrite_rules(false);
        wp_clear_scheduled_hook(\Bepari\Leads\Reminders::HOOK);
        wp_clear_scheduled_hook(\Bepari\Reviews\Reviews::HOOK);
        wp_clear_scheduled_hook(\Bepari\Support\CronWatch::HOOK);
        wp_clear_scheduled_hook(\Bepari\Support\Cleanup::HOOK);
    }

    public static function maybe_upgrade(): void {
        $installed = (string) get_option('bepari_db_version', '');
        if ($installed !== self::DB_VERSION && !self::code_is_current()) {
            return;
        }
        if ($installed === self::DB_VERSION) {
            // Expensive SHOW COLUMNS only in admin, at most once per day.
            if (!is_admin()) {
                return;
            }
            if (get_transient('bepari_schema_ok') === '1') {
                return;
            }
            if (self::schema_ready()) {
                set_transient('bepari_schema_ok', '1', DAY_IN_SECONDS);
                return;
            }
        }
        Caps::install();
        self::migrate_event_column();
        self::install_tables();
        self::$installing = true;
        self::migrate_event_column();
        self::migrate_order_columns();
        self::migrate_paid_collect();
        // v17: orders from before already had their Purchase at the order.
        if ($installed !== '' && (int) $installed < 17) {
            global $wpdb;
            $orders = \Bepari\Orders\Repository::table();
            $wpdb->query("UPDATE {$orders} SET purchase_sent_at = created_at WHERE purchase_sent_at IS NULL"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        \Bepari\Fraud\Blacklist::migrate_from_option();
        // v12: drafts could share a published page's slug and hide it (404).
        \Bepari\Pages\Repository::fix_duplicate_slugs();
        self::finish_install();
        if (get_option('bepari_onboarding') === false) {
            add_option('bepari_onboarding', [
                'dismissed' => false,
                'payments' => false,
                'test_order' => false,
                'pixels' => false,
            ], '', false);
        }
        update_option('bepari_db_version', self::DB_VERSION, true);
        set_transient('bepari_schema_ok', '1', DAY_IN_SECONDS);
    }

    /**
     * Orders already paid by wallet or online must not collect the full total at the courier.
     * Only a full total is reset: a smaller amount is what is really left to collect.
     */
    private static function migrate_paid_collect(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'bepari_orders';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            return;
        }
        $rows = $wpdb->get_results(
            "SELECT id FROM {$table}
             WHERE payment_method IN ('manual_bkash','manual_nagad','sslcommerz')
               AND trx_verified = 1
               AND status IN ('paid','confirmed')
               AND (consignment_id = '' OR consignment_id IS NULL)
               AND collect_amount > 0 AND collect_amount >= total",
            ARRAY_A
        );
        if (!is_array($rows) || $rows === []) {
            return;
        }
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $wpdb->update($table, ['collect_amount' => 0, 'updated_at' => current_time('mysql')], ['id' => $id]);
            \Bepari\Orders\Repository::add_note($id, 'collect amount reset to 0 (already paid)');
        }
    }

    private static function schema_ready(): bool {
        global $wpdb;
        $orders = $wpdb->prefix . 'bepari_orders';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orders)));
        if ($found !== $orders) {
            return false;
        }
        foreach (['otp_verified', 'variant', 'cod_settled', 'call_attempts', 'cod_short', 'wc_order_id', 'discount', 'coupon', 'extra', 'advance', 'advance_method', 'upsell', 'review_asked_at', 'purchase_sent_at'] as $column) {
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$orders} LIKE '{$column}'")) {
                return false;
            }
        }
        // Repository::items() selects these; without them every order shows no items.
        $items = $wpdb->prefix . 'bepari_order_items';
        foreach (['product_id', 'variation_id'] as $column) {
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$items} LIKE '{$column}'")) {
                return false;
            }
        }
        foreach (['bepari_leads', 'bepari_order_notes', 'bepari_blacklist'] as $suffix) {
            $table = $wpdb->prefix . $suffix;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return false;
            }
        }
        foreach (['reminded_at', 'reminder_skipped'] as $column) {
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}bepari_leads LIKE '{$column}'")) {
                return false;
            }
        }
        $events = $wpdb->prefix . 'bepari_events';
        $events_found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($events)));
        if ($events_found === $events && !$wpdb->get_var("SHOW COLUMNS FROM {$events} LIKE 'variant'")) {
            return false;
        }
        // v18: the daily cleanup finds old records by their date.
        if ($events_found === $events && !$wpdb->get_row("SHOW INDEX FROM {$events} WHERE Key_name = 'created_at'")) {
            return false;
        }
        return true;
    }

    private static function migrate_order_columns(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'bepari_orders';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            return;
        }
        $columns = [
            'collect_amount' => 'decimal(12,2) NOT NULL DEFAULT 0.00',
            'attribution' => 'longtext NULL',
            'event_id' => 'varchar(64) NOT NULL DEFAULT \'\'',
            'courier' => 'varchar(32) NOT NULL DEFAULT \'\'',
            'consignment_id' => 'varchar(64) NOT NULL DEFAULT \'\'',
            'tracking_code' => 'varchar(64) NOT NULL DEFAULT \'\'',
            'courier_status' => 'varchar(32) NOT NULL DEFAULT \'\'',
            'otp_verified' => 'tinyint(1) NOT NULL DEFAULT 0',
            'variant' => 'char(1) NOT NULL DEFAULT \'\'',
            'cod_received' => 'decimal(12,2) NULL',
            'cod_settled' => 'tinyint(1) NOT NULL DEFAULT 0',
            'cod_settled_at' => 'datetime NULL',
            'cod_short' => 'decimal(12,2) NOT NULL DEFAULT 0.00',
            'call_attempts' => 'int(11) unsigned NOT NULL DEFAULT 0',
            'last_call_at' => 'datetime NULL',
            'wc_order_id' => 'bigint(20) unsigned NOT NULL DEFAULT 0',
            'discount' => 'decimal(12,2) NOT NULL DEFAULT 0.00',
            'extra' => 'longtext NULL',
            'coupon' => 'varchar(64) NOT NULL DEFAULT \'\'',
            'advance' => 'decimal(12,2) NOT NULL DEFAULT 0.00',
            'advance_method' => 'varchar(32) NOT NULL DEFAULT \'\'',
            'upsell' => 'varchar(16) NOT NULL DEFAULT \'\'',
            'delivered_at' => 'datetime NULL',
            'review_asked_at' => 'datetime NULL',
            'purchase_sent_at' => 'datetime NULL',
        ];
        foreach ($columns as $name => $definition) {
            $exists = $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE '{$name}'");
            if (!$exists) {
                $wpdb->query("ALTER TABLE {$table} ADD COLUMN {$name} {$definition}");
                if ($name === 'collect_amount') {
                    // Only when the column is new: later, 0 means there is nothing left to collect.
                    $wpdb->query("UPDATE {$table} SET collect_amount = total");
                }
            }
        }
        $wpdb->query("UPDATE {$table} SET cod_settled = 0 WHERE cod_settled IS NULL");

        // v14: the reminder SMS to leads, and the order a lead turned into.
        // v19: leads that get no SMS are marked apart from the ones that did.
        $leads = $wpdb->prefix . 'bepari_leads';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($leads))) === $leads) {
            foreach (['reminded_at' => 'datetime NULL', 'reminder_skipped' => 'tinyint(1) NOT NULL DEFAULT 0', 'order_id' => 'bigint(20) unsigned NOT NULL DEFAULT 0'] as $name => $definition) {
                if (!$wpdb->get_var("SHOW COLUMNS FROM {$leads} LIKE '{$name}'")) {
                    $wpdb->query("ALTER TABLE {$leads} ADD COLUMN {$name} {$definition}");
                }
            }
        }

        $items = $wpdb->prefix . 'bepari_order_items';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($items))) === $items) {
            foreach (['product_id', 'variation_id'] as $name) {
                if (!$wpdb->get_var("SHOW COLUMNS FROM {$items} LIKE '{$name}'")) {
                    $wpdb->query("ALTER TABLE {$items} ADD COLUMN {$name} bigint(20) unsigned NOT NULL DEFAULT 0");
                }
            }
        }

        $events = $wpdb->prefix . 'bepari_events';
        $events_found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($events)));
        if ($events_found === $events) {
            $has_variant = $wpdb->get_var("SHOW COLUMNS FROM {$events} LIKE 'variant'");
            if (!$has_variant) {
                $wpdb->query("ALTER TABLE {$events} ADD COLUMN variant char(1) NOT NULL DEFAULT ''");
            }
        }
    }

    /**
     * MySQL 8 reserves EVENT, so the old column name aborts CREATE TABLE.
     */
    private static function migrate_event_column(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'bepari_events';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            return;
        }
        $has_old = $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'event'");
        $has_new = $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'event_name'");
        if ($has_old && !$has_new) {
            $wpdb->query("ALTER TABLE {$table} CHANGE COLUMN `event` `event_name` varchar(32) NOT NULL DEFAULT ''");
            return;
        }
        if ($has_old && $has_new) {
            $wpdb->query("UPDATE {$table} SET `event_name` = `event` WHERE `event_name` = '' AND `event` <> ''");
            $wpdb->query("ALTER TABLE {$table} DROP COLUMN `event`");
        }
    }

    public static function install_tables(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $orders = $wpdb->prefix . 'bepari_orders';
        $items = $wpdb->prefix . 'bepari_order_items';
        $payments = $wpdb->prefix . 'bepari_payments';
        $events = $wpdb->prefix . 'bepari_events';
        $leads = $wpdb->prefix . 'bepari_leads';
        $notes = $wpdb->prefix . 'bepari_order_notes';
        $blacklist = $wpdb->prefix . 'bepari_blacklist';

        $sql = "CREATE TABLE {$orders} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            page_id bigint(20) unsigned NOT NULL DEFAULT 0,
            order_number varchar(32) NOT NULL DEFAULT '',
            status varchar(32) NOT NULL DEFAULT 'pending',
            customer_name varchar(191) NOT NULL DEFAULT '',
            phone varchar(20) NOT NULL DEFAULT '',
            email varchar(191) NOT NULL DEFAULT '',
            division_id varchar(32) NOT NULL DEFAULT '',
            division_name varchar(191) NOT NULL DEFAULT '',
            district_id varchar(32) NOT NULL DEFAULT '',
            district_name varchar(191) NOT NULL DEFAULT '',
            upazila_id varchar(32) NOT NULL DEFAULT '',
            upazila_name varchar(191) NOT NULL DEFAULT '',
            address text NULL,
            payment_method varchar(32) NOT NULL DEFAULT '',
            currency char(3) NOT NULL DEFAULT 'BDT',
            subtotal decimal(12,2) NOT NULL DEFAULT 0.00,
            shipping decimal(12,2) NOT NULL DEFAULT 0.00,
            total decimal(12,2) NOT NULL DEFAULT 0.00,
            qty int(11) unsigned NOT NULL DEFAULT 1,
            risk varchar(16) NOT NULL DEFAULT 'ok',
            trx_id varchar(64) NOT NULL DEFAULT '',
            trx_verified tinyint(1) NOT NULL DEFAULT 0,
            collect_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            attribution longtext NULL,
            event_id varchar(64) NOT NULL DEFAULT '',
            courier varchar(32) NOT NULL DEFAULT '',
            consignment_id varchar(64) NOT NULL DEFAULT '',
            tracking_code varchar(64) NOT NULL DEFAULT '',
            courier_status varchar(32) NOT NULL DEFAULT '',
            otp_verified tinyint(1) NOT NULL DEFAULT 0,
            variant char(1) NOT NULL DEFAULT '',
            cod_received decimal(12,2) NULL,
            cod_settled tinyint(1) NOT NULL DEFAULT 0,
            cod_settled_at datetime NULL,
            cod_short decimal(12,2) NOT NULL DEFAULT 0.00,
            call_attempts int(11) unsigned NOT NULL DEFAULT 0,
            last_call_at datetime NULL,
            wc_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            discount decimal(12,2) NOT NULL DEFAULT 0.00,
            coupon varchar(64) NOT NULL DEFAULT '',
            advance decimal(12,2) NOT NULL DEFAULT 0.00,
            advance_method varchar(32) NOT NULL DEFAULT '',
            upsell varchar(16) NOT NULL DEFAULT '',
            delivered_at datetime NULL,
            review_asked_at datetime NULL,
            purchase_sent_at datetime NULL,
            extra longtext NULL,
            customer_note text NULL,
            session_id varchar(64) NOT NULL DEFAULT '',
            language varchar(8) NOT NULL DEFAULT 'en',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY order_number (order_number),
            KEY page_id (page_id),
            KEY status (status),
            KEY phone (phone),
            KEY wc_order_id (wc_order_id),
            KEY created_at (created_at)
        ) {$charset};
        CREATE TABLE {$items} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            name varchar(191) NOT NULL DEFAULT '',
            qty int(11) unsigned NOT NULL DEFAULT 1,
            price decimal(12,2) NOT NULL DEFAULT 0.00,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY order_id (order_id)
        ) {$charset};
        CREATE TABLE {$payments} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            gateway varchar(32) NOT NULL DEFAULT '',
            amount decimal(12,2) NOT NULL DEFAULT 0.00,
            status varchar(32) NOT NULL DEFAULT 'pending',
            transaction_id varchar(64) NOT NULL DEFAULT '',
            gateway_ref varchar(191) NOT NULL DEFAULT '',
            raw_response longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY order_id (order_id)
        ) {$charset};
        CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            page_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_name varchar(32) NOT NULL DEFAULT '',
            session_id varchar(64) NOT NULL DEFAULT '',
            variant char(1) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY page_event (page_id, event_name, created_at),
            KEY session_id (session_id),
            KEY created_at (created_at)
        ) {$charset};
        CREATE TABLE {$leads} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            page_id bigint(20) unsigned NOT NULL DEFAULT 0,
            phone varchar(20) NOT NULL DEFAULT '',
            name varchar(191) NOT NULL DEFAULT '',
            session_id varchar(64) NOT NULL DEFAULT '',
            converted tinyint(1) NOT NULL DEFAULT 0,
            reminded_at datetime NULL,
            reminder_skipped tinyint(1) NOT NULL DEFAULT 0,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY page_phone (page_id, phone),
            KEY converted (converted, updated_at)
        ) {$charset};
        CREATE TABLE {$notes} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            note text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY order_id (order_id)
        ) {$charset};
        CREATE TABLE {$blacklist} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            phone varchar(20) NOT NULL DEFAULT '',
            note varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY phone (phone)
        ) {$charset};";

        $wpdb->hide_errors();
        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            dbDelta($statement . ';');
        }

        $missing = [];
        foreach (['bepari_orders', 'bepari_order_items', 'bepari_payments', 'bepari_events', 'bepari_leads', 'bepari_order_notes', 'bepari_blacklist'] as $suffix) {
            $name = $wpdb->prefix . $suffix;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
            if ($found !== $name) {
                $missing[] = $name . ($wpdb->last_error !== '' ? ' (' . $wpdb->last_error . ')' : '');
            }
        }
        if ($missing !== []) {
            throw new \RuntimeException(esc_html('Bepari could not create ' . implode(', ', $missing) . '.'));
        }
    }
}
