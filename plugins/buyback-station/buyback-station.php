<?php
/**
 * Plugin Name: Buyback Station
 * Description: Centralize buyback orders, create shipping labels, track shipments, and automate notifications.
 * Version: 0.1.0
 * Author: Broda Megso
 * Text Domain: buyback-station
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) { exit; }

define('BBS_VERSION', '0.1.0');
define('BBS_FILE', __FILE__);
define('BBS_DIR', plugin_dir_path(__FILE__));
define('BBS_URL', plugin_dir_url(__FILE__));

/**
 * Super-simple PSR-4 autoloader for the BBS\ namespace.
 */
spl_autoload_register(function ($class) {
    if (strpos($class, 'BBS\\') !== 0) return;
    $rel = str_replace('BBS\\', '', $class);
    $path = BBS_DIR . 'src/' . str_replace('\\', '/', $rel) . '.php';
    if (file_exists($path)) require_once $path;
});

/**
 * Helper accessor for the plugin singleton (handy in hooks).
 */
function bbs() {
    return \BBS\Plugin::instance();
}

/**
 * Activation: create tables, roles/caps.
 */
register_activation_hook(__FILE__, function () {
    \BBS\Infrastructure\DB\Installer::activate();
});

/**
 * Deactivation: nothing destructive (keep data).
 */
register_deactivation_hook(__FILE__, function () {
    // Reserved for future: unschedule cron, etc.
});

/**
 * Bootstrap plugin.
 */
add_action('plugins_loaded', function () {
    // i18n
    load_plugin_textdomain('buyback-station', false, dirname(plugin_basename(__FILE__)) . '/languages');
    // run
    bbs()->init();
});
