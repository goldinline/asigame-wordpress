<?php
/**
 * Plugin Name: Buyback Toolkit
 * Description: Enhanced buyback system with editable pricing, customer details persistence, cart functionality, and condition-based UI.
 * Version: 1.7.0
 * Author: Broda Megso
 * Text Domain: buyback-toolkit
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'BBT_VERSION', '1.7.0' );
define( 'BBT_PATH', plugin_dir_path( __FILE__ ) );
define( 'BBT_URL', plugin_dir_url( __FILE__ ) );

require_once BBT_PATH . 'includes/class-bbt-utils.php';
require_once BBT_PATH . 'includes/class-bbt-types.php';
require_once BBT_PATH . 'includes/class-bbt-cart.php';
require_once BBT_PATH . 'includes/class-bbt-pricing.php';
require_once BBT_PATH . 'includes/class-bbt-woo.php';
require_once BBT_PATH . 'includes/class-bbt-emails.php';
require_once BBT_PATH . 'includes/class-bbt-admin.php';
require_once BBT_PATH . 'includes/class-bbt-frontend.php';
require_once BBT_PATH . 'includes/class-bbt-rest.php';
require_once BBT_PATH . 'includes/class-bbt-plugin.php';

add_action('plugins_loaded', function(){
    BBT_Plugin::instance();
});
