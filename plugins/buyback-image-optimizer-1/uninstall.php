<?php
// Optional cleanup – keep originals by default.
if (!defined('WP_UNINSTALL_PLUGIN')) exit;
$opt = get_option('bio_settings', []);
if (!empty($opt['cleanup_on_uninstall'])) {
    delete_option('bio_settings');
    global $wpdb;
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}bio_dead_letter");
    // Do not remove backups unless explicitly requested to avoid data loss.
}
