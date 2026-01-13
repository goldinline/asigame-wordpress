<?php
/**
 * Plugin Name: Buyback Image Optimizer (BIO)
 * Plugin URI: https://example.com/bio
 * Description: Production-ready image optimizer for buyback sites. AVIF/WebP conversion, responsive <picture>, queues, and WP-CLI. Compatible with Astra, WooCommerce, Gutenberg, and Elementor.
 * Version: 1.0.0
 * Author: Broda Megso
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Text Domain: buyback-image-optimizer
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

if (!defined('BIO_PLUGIN_FILE')) define('BIO_PLUGIN_FILE', __FILE__);
if (!defined('BIO_PLUGIN_DIR'))  define('BIO_PLUGIN_DIR', plugin_dir_path(__FILE__));
if (!defined('BIO_PLUGIN_URL'))  define('BIO_PLUGIN_URL', plugin_dir_url(__FILE__));
if (!defined('BIO_VERSION'))     define('BIO_VERSION', '1.0.0');

// Autoloader (PSR-4-ish for inc/ namespace BIO\)
spl_autoload_register(function($class){
    if (strpos($class, 'BIO\\') !== 0) return;
    $rel = str_replace(['BIO\\', '\\'], ['', '/'], $class);
    $file = BIO_PLUGIN_DIR . 'inc/' . $rel . '.php';
    if (file_exists($file)) require_once $file;
});

// Load textdomain
add_action('plugins_loaded', function(){
    load_plugin_textdomain('buyback-image-optimizer', false, dirname(plugin_basename(BIO_PLUGIN_FILE)) . '/languages/');
});

// Constants
define('BIO_ORIGINALS_DIR', wp_normalize_path(WP_CONTENT_DIR . '/uploads/bio-originals'));

// Activation: create DLQ table
register_activation_hook(__FILE__, function(){
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $table = $wpdb->prefix . 'bio_dead_letter';
    $sql = "CREATE TABLE IF NOT EXISTS `$table` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        attachment_id BIGINT UNSIGNED NULL,
        payload LONGTEXT NULL,
        error TEXT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    if (!file_exists(BIO_ORIGINALS_DIR)) {
        wp_mkdir_p(BIO_ORIGINALS_DIR);
    }
});

// Settings bootstrap & admin
add_action('init', function(){
    BIO\Container::instance(); // build container
    BIO\Admin\Settings::init();
    BIO\Queue\Bootstrap::init();
    BIO\Rewriter\Bootstrap::init();
    BIO\WooIntegration\Bootstrap::init();
    BIO\Blocks\Bootstrap::init();
    BIO\Elementor\Bootstrap::init();
});

// Site Health
add_filter('site_status_tests', function($tests){
    $tests['direct']['bio_image_support'] = [
        'test' => ['BIO\\Admin\\SiteHealth','test_image_support']
    ];
    return $tests;
});

// CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('bio', 'BIO\\CLI\\Commands');
}
