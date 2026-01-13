<?php
namespace BBS\Infrastructure\DB;

if (!defined('ABSPATH')) { exit; }

class Installer {
    public static function activate(): void {
        self::create_tables();
        self::add_roles_caps();
        update_option('bbs_version', BBS_VERSION, false);
    }

    private static function create_tables(): void {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $orders  = $wpdb->prefix . 'bbs_orders';
        $labels  = $wpdb->prefix . 'bbs_labels';
        $rules   = $wpdb->prefix . 'bbs_rules';
        $events  = $wpdb->prefix . 'bbs_events';
        $audits  = $wpdb->prefix . 'bbs_audits';

        // Using LONGTEXT to store JSON-encoded blobs for broader MySQL compatibility.
        $sql = [];

        $sql[] = "CREATE TABLE IF NOT EXISTS `$orders` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `woo_order_id` BIGINT UNSIGNED NULL,
            `source` VARCHAR(50) NOT NULL DEFAULT 'woo',
            `external_id` VARCHAR(100) NULL,
            `status` VARCHAR(40) NOT NULL DEFAULT 'quoted',
            `customer_email` VARCHAR(190) NULL,
            `customer_name` VARCHAR(190) NULL,
            `ship_to` LONGTEXT NULL,
            `device` LONGTEXT NOT NULL,
            `condition_json` LONGTEXT NOT NULL,
            `quoted_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `final_price` DECIMAL(10,2) NULL,
            `currency` CHAR(3) NOT NULL DEFAULT 'EUR',
            `weight_grams` INT NULL,
            `dimensions` LONGTEXT NULL,
            `meta` LONGTEXT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_source_ext` (`source`,`external_id`),
            KEY `idx_status` (`status`),
            KEY `idx_woo_order_id` (`woo_order_id`)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE IF NOT EXISTS `$labels` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `order_id` BIGINT UNSIGNED NOT NULL,
            `carrier` VARCHAR(60) NOT NULL,
            `service` VARCHAR(80) NULL,
            `rate_cents` INT NULL,
            `currency` CHAR(3) NOT NULL DEFAULT 'EUR',
            `tracking_number` VARCHAR(80) NULL,
            `label_format` VARCHAR(20) NOT NULL DEFAULT 'PDF_4x6',
            `label_path` VARCHAR(255) NULL,
            `meta` LONGTEXT NULL,
            `purchased_at` DATETIME NULL,
            `voided_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_order` (`order_id`),
            UNIQUE KEY `uniq_tracking` (`tracking_number`)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE IF NOT EXISTS `$rules` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(190) NOT NULL,
            `priority` INT NOT NULL DEFAULT 100,
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `stop_processing` TINYINT(1) NOT NULL DEFAULT 0,
            `conditions` LONGTEXT NOT NULL,
            `actions` LONGTEXT NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_active_priority` (`active`,`priority`)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE IF NOT EXISTS `$events` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `order_id` BIGINT UNSIGNED NOT NULL,
            `type` VARCHAR(60) NOT NULL,
            `payload` LONGTEXT NULL,
            `occurred_at` DATETIME NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_order_type_time` (`order_id`,`type`,`occurred_at`)
        ) $charset_collate;";

        $sql[] = "CREATE TABLE IF NOT EXISTS `$audits` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `order_id` BIGINT UNSIGNED NOT NULL,
            `actor_user_id` BIGINT UNSIGNED NULL,
            `action` VARCHAR(80) NOT NULL,
            `before_snapshot` LONGTEXT NULL,
            `after_snapshot` LONGTEXT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_order_created` (`order_id`,`created_at`)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        foreach ($sql as $q) {
            dbDelta($q);
        }
    }

    private static function add_roles_caps(): void {
        // Caps
        $caps_manager = [
            'bbs_manage',
            'bbs_orders_read',
            'bbs_orders_edit',
            'bbs_buy_labels',
            'bbs_rules_manage',
            'bbs_settings_manage',
            'bbs_logs_read',
            'bbs_payouts_manage',
        ];
        $caps_agent = [
            'bbs_orders_read',
            'bbs_orders_edit',
            'bbs_buy_labels',
        ];
        $caps_accountant = [
            'bbs_orders_read',
            'bbs_payouts_manage',
            'bbs_logs_read',
        ];

        // Roles
        add_role('buyback_manager', __('Buyback Manager', 'buyback-station'), array_fill_keys($caps_manager, true));
        add_role('buyback_agent', __('Buyback Agent', 'buyback-station'), array_fill_keys($caps_agent, true));
        add_role('buyback_accountant', __('Buyback Accountant', 'buyback-station'), array_fill_keys($caps_accountant, true));

        // Also grant admins full caps
        $admin = get_role('administrator');
        if ($admin) {
            foreach (array_unique(array_merge($caps_manager, $caps_agent, $caps_accountant)) as $cap) {
                $admin->add_cap($cap);
            }
        }
    }
}
