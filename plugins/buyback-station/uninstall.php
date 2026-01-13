<?php
// If uninstall not called from WordPress, exit.
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }

global $wpdb;

$tables = [
    $wpdb->prefix . 'bbs_orders',
    $wpdb->prefix . 'bbs_labels',
    $wpdb->prefix . 'bbs_rules',
    $wpdb->prefix . 'bbs_events',
    $wpdb->prefix . 'bbs_audits',
];

foreach ($tables as $t) {
    // Keep it simple and defensive.
    $wpdb->query("DROP TABLE IF EXISTS `$t`");
}

// Remove options
delete_option('bbs_carriers');
delete_option('bbs_branding');
delete_option('bbs_webhooks');
delete_option('bbs_advanced');
delete_option('bbs_version');

// (Roles/caps are left as-is per WP convention.)
