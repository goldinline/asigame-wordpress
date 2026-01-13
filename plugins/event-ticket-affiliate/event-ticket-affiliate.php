<?php
/**
 * Plugin Name: Event Ticket Affiliate
 * Description: Affiliate tracking with approvals, payouts, and a theme-friendly dashboard.
 * Version: 1.8
 * Author: Leo Koder
 * License: GPLv2
 */

defined('ABSPATH') || exit;

define('ETA_VERSION', '1.8');
define('ETA_TABLE_CLICKS', 'eta_affiliate_clicks');
define('ETA_TABLE_SALES',  'eta_affiliate_sales');
define('ETA_PATH', plugin_dir_path(__FILE__));
define('ETA_URL',  plugin_dir_url(__FILE__));
define('ETA_COOKIE_NAME', 'eta_affiliate');

/** Load textdomain on init (WordPress 6.7 requirement) */
add_action('init', function () {
    load_plugin_textdomain('eta', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);

/** Activation / Deactivation */
register_activation_hook(__FILE__, 'eta_activate_plugin');
register_deactivation_hook(__FILE__, 'eta_deactivate_plugin');

function eta_activate_plugin() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset = $wpdb->get_charset_collate();

    // Clicks
    $clicks_table = $wpdb->prefix . ETA_TABLE_CLICKS;
    $clicks_sql = "CREATE TABLE $clicks_table (
        id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        affiliate_id bigint(20) UNSIGNED NOT NULL,
        product_id bigint(20) UNSIGNED DEFAULT NULL,
        click_time datetime NOT NULL,
        ip_address varchar(45) NOT NULL,
        referrer varchar(255) DEFAULT NULL,
        user_agent text DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY affiliate_id (affiliate_id),
        KEY product_id (product_id)
    ) $charset;";
    dbDelta($clicks_sql);

    // Sales
    $sales_table = $wpdb->prefix . ETA_TABLE_SALES;
    $sales_sql = "CREATE TABLE $sales_table (
        id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        affiliate_id bigint(20) UNSIGNED NOT NULL,
        product_id bigint(20) UNSIGNED DEFAULT NULL,
        transaction_id varchar(100) NOT NULL,
        sale_amount decimal(10,2) NOT NULL,
        commission decimal(10,2) NOT NULL,
        commission_rate decimal(5,2) NOT NULL,
        currency varchar(10) DEFAULT 'EUR',
        sale_time datetime NOT NULL,
        status enum('pending','approved','paid','denied') DEFAULT 'pending',
        PRIMARY KEY  (id),
        KEY affiliate_id (affiliate_id),
        KEY product_id (product_id),
        UNIQUE KEY transaction_id (transaction_id)
    ) $charset;";
    dbDelta($sales_sql);

    // Ensure columns/index/enum on older installs
    $cols = $wpdb->get_col("DESC $sales_table", 0);
    if ($cols && !in_array('currency', $cols, true)) {
        $wpdb->query("ALTER TABLE $sales_table ADD COLUMN currency varchar(10) DEFAULT 'EUR' AFTER commission_rate");
    }
    $wpdb->query("ALTER TABLE $sales_table MODIFY COLUMN status enum('pending','approved','paid','denied') NOT NULL DEFAULT 'pending'");
    $wpdb->query("ALTER TABLE $sales_table DROP INDEX transaction_id");
    $wpdb->query("ALTER TABLE $sales_table ADD UNIQUE KEY transaction_id (transaction_id)");

    // Options
    add_option('eta_default_commission', 15);
    add_option('eta_cookie_duration', 30);
    add_option('eta_currency', 'EUR'); // display fallback
    add_option('eta_product_post_type', 'product');

    // Roles
    if (!get_role('eta_affiliate_pending')) add_role('eta_affiliate_pending', __('Pending Affiliate', 'eta'), ['read' => true]);
    if (!get_role('eta_affiliate'))        add_role('eta_affiliate', __('Affiliate', 'eta'),        ['read' => true]);
}

function eta_deactivate_plugin() {
    remove_role('eta_affiliate_pending');
    remove_role('eta_affiliate');
}

/** ============================================================
 *  MAIN
 * ============================================================ */
class Event_Ticket_Affiliate {
    private static $instance = null;
    public static function get_instance() { return self::$instance ?: (self::$instance = new self()); }

    public function __construct() {
        add_action('init',                       [$this, 'init_hooks']);
        add_action('wp_enqueue_scripts',         [$this, 'enqueue_scripts']);
        add_action('admin_enqueue_scripts',      [$this, 'admin_enqueue_scripts']);
        add_action('admin_menu',                 [$this, 'admin_menu']);
        add_action('admin_init',                 [$this, 'admin_settings']);
        add_action('wp',                         [$this, 'track_click']);

        // Health & Payout endpoints
        add_action('admin_post_eta_fix_schema',      [$this, 'handle_fix_schema']);
        add_action('admin_post_eta_mark_paid',       [$this, 'handle_mark_paid']);
        add_action('admin_post_eta_mark_pending',    [$this, 'handle_mark_pending']);
        add_action('admin_post_eta_mark_approved',   [$this, 'handle_mark_approved']);
        add_action('admin_post_eta_mark_denied',     [$this, 'handle_mark_denied']);
        add_action('admin_post_eta_mark_all_paid',   [$this, 'handle_mark_all_paid']);
        add_action('admin_post_eta_approve_all',     [$this, 'handle_approve_all']);

        // NEW: CSV export endpoint
        add_action('admin_post_eta_export_sales',    [$this, 'handle_export_sales']);

        // Shortcodes
        add_shortcode('eta_registration',            [$this, 'registration_shortcode']);
        add_shortcode('eta_login',                   [$this, 'login_shortcode']);
        add_shortcode('eta_dashboard',               [$this, 'dashboard_shortcode']);

        // WooCommerce integration
        add_action('woocommerce_checkout_create_order', [$this, 'attach_affiliate_to_order'], 10, 2);
        add_action('woocommerce_thankyou',              [$this, 'record_woocommerce_sale'],   10, 1);
        add_action('woocommerce_order_status_completed',[$this, 'record_woocommerce_sale'],   10, 1);
    }

    public function init_hooks() {
        $this->handle_registration();
        $this->handle_payout_request();
    }

    /* -------------------------
     * Affiliate management
     * ------------------------- */
    public function register_affiliate($user_data) {
        $user_id = wp_insert_user([
            'user_login' => sanitize_user($user_data['username']),
            'user_email' => sanitize_email($user_data['email']),
            'user_pass'  => $user_data['password'],
            'role'       => 'eta_affiliate_pending'
        ]);
        if (is_wp_error($user_id)) return $user_id;

        $token = wp_generate_password(12, false);
        update_user_meta($user_id, 'eta_affiliate_token', $token);
        update_user_meta($user_id, 'eta_affiliate_data', [
            'commission_rate' => get_option('eta_default_commission', 15),
            'status'          => 'pending',
            'payout_method'   => '',
            'payout_details'  => ''
        ]);
        wp_mail(get_option('admin_email'), __('New Affiliate Application', 'eta'),
            sprintf(__('A new affiliate has registered: %s', 'eta'), $user_data['email']));
        return $user_id;
    }

    public function approve_affiliate($user_id) {
        $user = new WP_User($user_id);
        $user->set_role('eta_affiliate');
        $data = get_user_meta($user_id, 'eta_affiliate_data', true);
        $data['status'] = 'approved';
        update_user_meta($user_id, 'eta_affiliate_data', $data);

        $info = get_userdata($user_id);
        $subject = __('Affiliate Application Approved', 'eta');
        $message  = sprintf(__('Hello %s,', 'eta'), $info->display_name) . "\n\n";
        $message .= __('Your affiliate application has been approved!', 'eta') . "\n\n";
        $message .= __('Dashboard:', 'eta') . ' ' . home_url('/affiliate-dashboard');
        wp_mail($info->user_email, $subject, $message);
    }

    /* -------------------------
     * Tracking
     * ------------------------- */
    public function get_tracking_url($affiliate_id, $product_id = null) {
        $token = get_user_meta($affiliate_id, 'eta_affiliate_token', true);
        if (!$token) return '';
        $args = ['ref'=>$token, 'utm_source'=>'affiliate','utm_medium'=>'referral','utm_campaign'=>'event-tickets'];
        if ($product_id) $args['product'] = (int)$product_id;
        return add_query_arg($args, home_url('/'));
    }

    public function track_click() {
        if (!isset($_GET['ref'])) return;

        global $wpdb;
        $token = sanitize_text_field($_GET['ref']);
        $affiliate = $wpdb->get_row($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key='eta_affiliate_token' AND meta_value=%s", $token
        ));
        if (!$affiliate) return;

        $product_id = null;
        if (isset($_GET['product'])) {
            $pid = absint($_GET['product']);
            if (get_post_status($pid)) $product_id = $pid;
        }

        // record click
        $wpdb->insert($wpdb->prefix . ETA_TABLE_CLICKS, [
            'affiliate_id' => (int)$affiliate->user_id,
            'product_id'   => $product_id,
            'click_time'   => current_time('mysql'),
            'ip_address'   => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : '',
            'referrer'     => isset($_SERVER['HTTP_REFERER']) ? sanitize_text_field($_SERVER['HTTP_REFERER']) : '',
            'user_agent'   => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_textarea_field($_SERVER['HTTP_USER_AGENT']) : ''
        ]);

        // cookie
        $cookie_days = (int)get_option('eta_cookie_duration', 30);
        $cookie_val  = ['token'=>$token, 'product_id'=>$product_id];
        setcookie(ETA_COOKIE_NAME, wp_json_encode($cookie_val), time() + ($cookie_days * DAY_IN_SECONDS), '/');

        if ($product_id) {
            $url = get_permalink($product_id);
            if ($url) {
                $utm=[]; foreach(['utm_source','utm_medium','utm_campaign'] as $k){ if(isset($_GET[$k])) $utm[$k]=sanitize_text_field($_GET[$k]); }
                wp_redirect(add_query_arg($utm, $url)); exit;
            }
        }
    }

    /** Attach affiliate to order during checkout */
    public function attach_affiliate_to_order($order, $data) {
        if (empty($_COOKIE[ETA_COOKIE_NAME])) return;

        global $wpdb;
        $raw    = stripslashes($_COOKIE[ETA_COOKIE_NAME]);
        $cookie = json_decode($raw, true);

        if (is_array($cookie) && !empty($cookie['token'])) {
            $token      = sanitize_text_field($cookie['token']);
            $product_id = !empty($cookie['product_id']) ? absint($cookie['product_id']) : null;
        } else { $token = sanitize_text_field($raw); $product_id = null; }

        $affiliate_id = $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key='eta_affiliate_token' AND meta_value=%s", $token
        ));
        if (!$affiliate_id) return;

        $order->update_meta_data('_eta_affiliate_id', (int)$affiliate_id);
        if ($product_id) $order->update_meta_data('_eta_affiliate_product_id', $product_id);
        $order->update_meta_data('_eta_affiliate_token', $token);
    }

    /** Create commission row (initially pending) */
    public function record_woocommerce_sale($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return;

        $affiliate_id = (int)$order->get_meta('_eta_affiliate_id');
        if (!$affiliate_id) return;

        global $wpdb;
        $table = $wpdb->prefix . ETA_TABLE_SALES;

        // dedupe
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE transaction_id=%s LIMIT 1", (string)$order_id));
        if ($exists) return;

        $base_amount = (float)$order->get_subtotal();
        $adata = get_user_meta($affiliate_id, 'eta_affiliate_data', true);
        $rate  = isset($adata['commission_rate']) ? (float)$adata['commission_rate'] : (float)get_option('eta_default_commission', 15);

        $commission = round(($base_amount * $rate) / 100, 2);
        $product_id = (int)$order->get_meta('_eta_affiliate_product_id') ?: null;
        $currency   = $order->get_currency() ?: get_option('woocommerce_currency', 'EUR');

        $result = $wpdb->insert($table, [
            'affiliate_id'    => $affiliate_id,
            'product_id'      => $product_id,
            'transaction_id'  => (string)$order_id,
            'sale_amount'     => $base_amount,
            'commission'      => $commission,
            'commission_rate' => $rate,
            'currency'        => $currency,
            'sale_time'       => current_time('mysql'),
            'status'          => 'pending'
        ], ['%d','%d','%s','%f','%f','%f','%s','%s','%s']);

        if ($result === false) {
            error_log('ETA: insert failed for order '.$order_id.' — '.$wpdb->last_error);
            return;
        }

        if (isset($_COOKIE[ETA_COOKIE_NAME])) setcookie(ETA_COOKIE_NAME, '', time() - 3600, '/');
        $this->send_sale_notification($affiliate_id, $commission, $order_id);
    }

    /* -------------------------
     * Shortcodes / Dashboard
     * ------------------------- */
    public function registration_shortcode() {
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            $adata = get_user_meta($user->ID, 'eta_affiliate_data', true);
            if ($adata) {
                if (($adata['status'] ?? 'pending') === 'approved') {
                    return '<div class="eta-notice">'.__('You are already an approved affiliate.', 'eta').'</div>';
                }
                return '<div class="eta-notice">'.__('Your application is pending approval.', 'eta').'</div>';
            }
            ob_start(); ?>
            <div class="eta-application-form">
                <h3><?php _e('Become an Affiliate', 'eta'); ?></h3>
                <p><?php _e('You are logged in. Apply to become an affiliate partner:', 'eta'); ?></p>
                <form method="post" action="">
                    <input type="hidden" name="eta_action" value="apply">
                    <?php wp_nonce_field('affiliate_apply', '_wpnonce'); ?>
                    <button type="submit" class="eta-button"><?php _e('Apply Now', 'eta'); ?></button>
                </form>
            </div>
            <?php return ob_get_clean();
        }

        $err = isset($_GET['eta_error']) ? '<div class="eta-notice eta-error">'.esc_html(urldecode($_GET['eta_error'])).'</div>' : '';

        ob_start(); ?>
        <div class="eta-registration-form">
            <h3><?php _e('Become an Affiliate Partner', 'eta'); ?></h3>
            <?php echo $err; ?>
            <form method="post" action="">
                <input type="hidden" name="eta_action" value="register">
                <?php wp_nonce_field('affiliate_signup', '_wpnonce'); ?>
                <div class="eta-form-group">
                    <label for="eta_username"><?php _e('Username', 'eta'); ?> *</label>
                    <input type="text" name="username" id="eta_username" required class="eta-input">
                </div>
                <div class="eta-form-group">
                    <label for="eta_email"><?php _e('Email', 'eta'); ?> *</label>
                    <input type="email" name="email" id="eta_email" required class="eta-input">
                </div>
                <div class="eta-form-group">
                    <label for="eta_password"><?php _e('Password', 'eta'); ?> *</label>
                    <input type="password" name="password" id="eta_password" required class="eta-input">
                </div>
                <button type="submit" class="eta-button"><?php _e('Apply Now', 'eta'); ?></button>
            </form>
        </div>
        <?php return ob_get_clean();
    }

    public function login_shortcode() {
        if (is_user_logged_in()) return $this->dashboard_shortcode();
        $error = (isset($_GET['login']) && $_GET['login']==='failed') ? '<div class="eta-notice eta-error">'.__('Login failed. Please check your credentials.', 'eta').'</div>' : '';
        ob_start(); ?>
        <div class="eta-login-form">
            <h3><?php _e('Affiliate Login', 'eta'); ?></h3>
            <?php echo $error; ?>
            <form name="loginform" action="<?php echo esc_url(wp_login_url()); ?>" method="post">
                <div class="eta-form-group">
                    <label for="eta_login_username"><?php _e('Username or Email', 'eta'); ?> *</label>
                    <input type="text" name="log" id="eta_login_username" required class="eta-input">
                </div>
                <div class="eta-form-group">
                    <label for="eta_login_password"><?php _e('Password', 'eta'); ?> *</label>
                    <input type="password" name="pwd" id="eta_login_password" required class="eta-input">
                </div>
                <div class="eta-form-group eta-remember">
                    <label><input type="checkbox" name="rememberme" value="forever"> <?php _e('Remember Me', 'eta'); ?></label>
                </div>
                <input type="hidden" name="redirect_to" value="<?php echo esc_url(home_url('/affiliate-dashboard')); ?>">
                <button type="submit" name="wp-submit" class="eta-button"><?php _e('Log In', 'eta'); ?></button>
                <div class="eta-login-links">
                    <a href="<?php echo esc_url(wp_lostpassword_url()); ?>"><?php _e('Lost your password?', 'eta'); ?></a> |
                    <a href="<?php echo esc_url(home_url('/affiliate-registration')); ?>"><?php _e('Register', 'eta'); ?></a>
                </div>
            </form>
        </div>
        <?php return ob_get_clean();
    }

    public function dashboard_shortcode() {
        if (!is_user_logged_in()) {
            return '<div class="eta-notice">'.sprintf(__('Please <a href="%s">log in</a> to access the affiliate dashboard.', 'eta'), esc_url(home_url('/affiliate-login'))).'</div>';
        }
        $user = wp_get_current_user();
        $adata = get_user_meta($user->ID, 'eta_affiliate_data', true);
        if (!$adata || ($adata['status'] ?? 'pending') !== 'approved') {
            return '<div class="eta-notice">'.__('Your affiliate application is pending approval.', 'eta').'</div>';
        }

        ob_start(); ?>
        <div class="eta-dashboard-container">
            <div class="eta-dashboard">
                <div class="eta-dashboard-header">
                    <div class="eta-welcome-section">
                        <h2><?php _e('Welcome,', 'eta'); ?> <span class="eta-highlight"><?php echo esc_html($user->display_name); ?></span></h2>
                        <p><?php _e('Here\'s your affiliate performance overview', 'eta'); ?></p>
                    </div>
                    <div class="eta-account-summary">
                        <div class="eta-balance">
                            <span class="eta-label"><?php _e('Available Balance', 'eta'); ?></span>
                            <span class="eta-amount"><?php echo $this->format_currency($this->get_pending_commission($user->ID)); ?></span>
                        </div>
                    </div>
                </div>

                <div class="eta-dashboard-stats"><?php $this->display_affiliate_stats($user->ID); ?></div>

                <div class="eta-dashboard-content">
                    <div class="eta-dashboard-section eta-tracking-section">
                        <h3><?php _e('Your Tracking Links', 'eta'); ?></h3>
                        <div class="eta-section-content">
                            <div class="eta-form-group">
                                <label><?php _e('Main Tracking Link', 'eta'); ?></label>
                                <div class="eta-tracking-link-container">
                                    <input type="text" id="eta-tracking-link" value="<?php echo esc_url($this->get_tracking_url($user->ID)); ?>" readonly class="eta-input">
                                    <button onclick="etaCopyTrackingLink()" class="eta-button eta-copy-btn"><?php _e('Copy', 'eta'); ?></button>
                                </div>
                            </div>
                            <div class="eta-form-group">
                                <?php
                                $post_type = get_option('eta_product_post_type', 'product');
                                $products = get_posts([
                                    'post_type'=>$post_type,'post_status'=>'publish','posts_per_page'=>-1,'orderby'=>'title','order'=>'ASC'
                                ]);
                                ?>
                                <label><?php _e('Product-Specific Link', 'eta'); ?></label>
                                <select name="eta_product_id" id="eta-product-id" class="eta-input">
                                    <option value=""><?php _e('All Products', 'eta'); ?></option>
                                    <?php foreach ($products as $p): ?>
                                        <option value="<?php echo esc_attr($p->ID); ?>"><?php echo esc_html($p->post_title); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="eta-tracking-link-container">
                                    <input type="text" id="eta-product-tracking-link" value="<?php echo esc_url($this->get_tracking_url($user->ID)); ?>" readonly class="eta-input">
                                    <button type="button" onclick="etaCopyProductTrackingLink()" class="eta-button eta-copy-btn"><?php _e('Copy', 'eta'); ?></button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="eta-dashboard-section eta-payout-section">
                        <h3><?php _e('Request Payout', 'eta'); ?></h3>
                        <div class="eta-section-content"><?php $this->display_payout_form($user->ID); ?></div>
                    </div>
                </div>

                <div class="eta-recent-activity">
                    <h3><?php _e('Recent Commissions', 'eta'); ?></h3>
                    <?php $this->display_recent_commissions($user->ID); ?>
                </div>
            </div>
        </div>

        <input type="hidden" id="eta-base-tracking-url" value="<?php echo esc_url($this->get_tracking_url($user->ID)); ?>">

        <script>
        function etaCopyTrackingLink(){const t=document.getElementById("eta-tracking-link");t.select();t.setSelectionRange(0,99999);document.execCommand("copy");const b=document.querySelector(".eta-copy-btn"),o=b.innerHTML;b.innerHTML="<?php _e('Copied!', 'eta'); ?>";setTimeout(()=>{b.innerHTML=o},2e3)}
        function etaCopyProductTrackingLink(){const t=document.getElementById("eta-product-tracking-link");t.select();t.setSelectionRange(0,99999);document.execCommand("copy");const b=document.querySelectorAll(".eta-copy-btn")[1],o=b.innerHTML;b.innerHTML="<?php _e('Copied!', 'eta'); ?>";setTimeout(()=>{b.innerHTML=o},2e3)}
        document.getElementById('eta-product-id').addEventListener('change',function(){const base=document.getElementById('eta-base-tracking-url').value;const pid=this.value;let url=base;if(pid){url=base+(base.includes('?')?'&':'?')+'product='+pid;}document.getElementById('eta-product-tracking-link').value=url;});
        </script>
        <?php return ob_get_clean();
    }

    /* -------------------------
     * Admin: menus/settings/pages
     * ------------------------- */
    public function admin_menu() {
        add_menu_page(__('Event Affiliates', 'eta'), __('Event Affiliates', 'eta'), 'manage_options', 'eta-affiliates', [$this, 'admin_affiliates_page'], 'dashicons-groups', 30);
        add_submenu_page('eta-affiliates', __('Settings', 'eta'),      __('Settings', 'eta'),      'manage_options', 'eta-settings', [$this, 'admin_settings_page']);
        add_submenu_page('eta-affiliates', __('Sales Reports', 'eta'),  __('Sales Reports', 'eta'), 'manage_options', 'eta-sales',    [$this, 'admin_sales_page']);
        add_submenu_page('eta-affiliates', __('Health Check', 'eta'),   __('Health Check', 'eta'),  'manage_options', 'eta-health',   [$this, 'admin_health_page']);

        // NEW: Export Sales submenu
        add_submenu_page(
            'eta-affiliates',
            __('Export Sales', 'eta'),
            __('Export Sales', 'eta'),
            'manage_options',
            'eta-export',
            [$this, 'admin_export_page']
        );
    }

    public function admin_settings() {
        register_setting('eta_settings_group', 'eta_default_commission');
        register_setting('eta_settings_group', 'eta_cookie_duration');
        register_setting('eta_settings_group', 'eta_currency');
        register_setting('eta_settings_group', 'eta_product_post_type');

        add_settings_section('eta_general_settings', __('General Settings', 'eta'), null, 'eta-settings');
        add_settings_field('eta_default_commission', __('Default Commission Rate (%)', 'eta'), [$this, 'commission_field_callback'], 'eta-settings', 'eta_general_settings');
        add_settings_field('eta_cookie_duration',    __('Tracking Cookie Duration (Days)', 'eta'), [$this, 'cookie_field_callback'], 'eta-settings', 'eta_general_settings');
        add_settings_field('eta_currency',           __('Default Currency (display)', 'eta'),      [$this, 'currency_field_callback'],'eta-settings', 'eta_general_settings');
        add_settings_field('eta_product_post_type',  __('Product Post Type', 'eta'),                [$this, 'product_post_type_callback'], 'eta-settings', 'eta_general_settings');
    }

    public function admin_affiliates_page() {
        ?>
        <div class="wrap">
            <h1><?php _e('Affiliate Partners', 'eta'); ?></h1>
            <?php $this->display_affiliates_table(); ?>
        </div>
        <?php
    }

    public function display_affiliates_table() {
        $affiliates = get_users(['role__in'=>['eta_affiliate','eta_affiliate_pending'],'orderby'=>'registered','order'=>'DESC']);
        if (isset($_GET['action'], $_GET['user_id']) && $_GET['action']==='approve' && isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'approve_affiliate')) {
            $this->approve_affiliate(absint($_GET['user_id']));
            echo '<div class="notice notice-success"><p>' . __('Affiliate approved!', 'eta') . '</p></div>';
        } ?>
        <table class="wp-list-table widefat fixed striped">
            <thead><tr>
                <th><?php _e('ID', 'eta'); ?></th>
                <th><?php _e('Username', 'eta'); ?></th>
                <th><?php _e('Email', 'eta'); ?></th>
                <th><?php _e('Status', 'eta'); ?></th>
                <th><?php _e('Commission', 'eta'); ?></th>
                <th><?php _e('Sales', 'eta'); ?></th>
                <th><?php _e('Earnings', 'eta'); ?></th>
                <th><?php _e('Actions', 'eta'); ?></th>
            </tr></thead>
            <tbody>
            <?php if (empty($affiliates)) : ?>
                <tr><td colspan="8"><?php _e('No affiliates found.', 'eta'); ?></td></tr>
            <?php else : foreach ($affiliates as $a) :
                $aid   = $a->ID;
                $adata = get_user_meta($aid, 'eta_affiliate_data', true);
                $status = $adata['status'] ?? 'pending';
                $stats  = $this->get_affiliate_stats($aid); ?>
                <tr>
                    <td><?php echo esc_html($aid); ?></td>
                    <td><?php echo esc_html($a->user_login); ?></td>
                    <td><?php echo esc_html($a->user_email); ?></td>
                    <td><?php echo esc_html(ucfirst($status)); ?></td>
                    <td><?php echo esc_html(($adata['commission_rate'] ?? get_option('eta_default_commission', 15))) . '%'; ?></td>
                    <td><?php echo number_format_i18n($stats['sales']); ?></td>
                    <td><?php echo $this->format_currency($stats['earnings']); ?></td>
                    <td>
                        <?php if ($status === 'pending') : ?>
                            <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=eta-affiliates&action=approve&user_id=' . $aid),'approve_affiliate')); ?>"><?php _e('Approve', 'eta'); ?></a> |
                        <?php endif; ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=eta-sales&affiliate_id=' . $aid)); ?>"><?php _e('View Sales', 'eta'); ?></a> |
                        <a href="<?php echo esc_url(admin_url('user-edit.php?user_id=' . $aid)); ?>"><?php _e('Edit', 'eta'); ?></a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php
    }

    private function get_affiliate_stats($affiliate_id) {
        global $wpdb;
        $t = $wpdb->prefix . ETA_TABLE_SALES;
        $stats = ['sales'=>0,'earnings'=>0];
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) as sales, SUM(commission) as earnings
             FROM $t WHERE affiliate_id=%d AND status<>'denied'", $affiliate_id
        ));
        if ($row) { $stats['sales'] = (int)($row->sales ?: 0); $stats['earnings'] = (float)($row->earnings ?: 0); }
        return $stats;
    }

    public function admin_sales_page() {
        global $wpdb;
        $table = $wpdb->prefix . ETA_TABLE_SALES;
        $affiliate_id = isset($_GET['affiliate_id']) ? absint($_GET['affiliate_id']) : 0;

        if ($affiliate_id) {
            $affiliate = get_user_by('id', $affiliate_id);
            if (!$affiliate) { echo '<div class="notice notice-error"><p>' . __('Invalid affiliate', 'eta') . '</p></div>'; return; }
            $sales = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE affiliate_id=%d ORDER BY sale_time DESC", $affiliate_id)); ?>
            <div class="wrap">
                <h1><?php printf(__('Sales for %s', 'eta'), $affiliate->user_login); ?></h1>

                <?php
                // Bulk approve all pending
                $approve_all = wp_nonce_url(
                    admin_url('admin-post.php?action=eta_approve_all&affiliate_id=' . (int)$affiliate_id . '&redirect=' . urlencode($_SERVER['REQUEST_URI'])),
                    'eta_approve_all_' . (int)$affiliate_id
                );
                // Bulk pay all approved
                $pay_all = wp_nonce_url(
                    admin_url('admin-post.php?action=eta_mark_all_paid&affiliate_id=' . (int)$affiliate_id . '&redirect=' . urlencode($_SERVER['REQUEST_URI'])),
                    'eta_mark_all_paid_' . (int)$affiliate_id
                );
                ?>
                <a href="<?php echo esc_url($approve_all); ?>" class="button" style="margin:10px 10px 10px 0">
                    <?php _e('Approve ALL Pending for this Affiliate', 'eta'); ?>
                </a>
                <a href="<?php echo esc_url($pay_all); ?>" class="button button-primary" style="margin:10px 0">
                    <?php _e('Mark ALL Approved as Paid for this Affiliate', 'eta'); ?>
                </a>

                <table class="wp-list-table widefat fixed striped">
                    <thead><tr>
                        <th><?php _e('ID', 'eta'); ?></th>
                        <th><?php _e('Transaction ID', 'eta'); ?></th>
                        <th><?php _e('Product', 'eta'); ?></th>
                        <th><?php _e('Date', 'eta'); ?></th>
                        <th><?php _e('Sale Amount', 'eta'); ?></th>
                        <th><?php _e('Commission Rate', 'eta'); ?></th>
                        <th><?php _e('Commission', 'eta'); ?></th>
                        <th><?php _e('Status', 'eta'); ?></th>
                        <th><?php _e('Actions', 'eta'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($sales)) : ?>
                        <tr><td colspan="9"><?php _e('No sales found', 'eta'); ?></td></tr>
                    <?php else : foreach ($sales as $sale) :
                        $product_title = $sale->product_id ? get_the_title($sale->product_id) : __('All Products', 'eta');
                        $redirect = urlencode($_SERVER['REQUEST_URI']);
                        ?>
                        <tr>
                            <td><?php echo esc_html($sale->id); ?></td>
                            <td><?php echo esc_html($sale->transaction_id); ?></td>
                            <td><?php echo esc_html($product_title); ?></td>
                            <td><?php echo date_i18n(get_option('date_format'), strtotime($sale->sale_time)); ?></td>
                            <td><?php echo esc_html(number_format((float)$sale->sale_amount, 2) . ' ' . $sale->currency); ?></td>
                            <td><?php echo esc_html($sale->commission_rate); ?>%</td>
                            <td><?php echo esc_html(number_format((float)$sale->commission, 2) . ' ' . $sale->currency); ?></td>
                            <td><?php echo esc_html(ucfirst($sale->status)); ?></td>
                            <td><?php echo $this->actions_html($sale->id, $sale->status, $redirect); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        } else {
            $sales = $wpdb->get_results("SELECT s.*, u.user_login FROM $table s LEFT JOIN {$wpdb->users} u ON s.affiliate_id=u.ID ORDER BY s.sale_time DESC"); ?>
            <div class="wrap">
                <h1><?php _e('All Affiliate Sales', 'eta'); ?></h1>
                <table class="wp-list-table widefat fixed striped">
                    <thead><tr>
                        <th><?php _e('ID', 'eta'); ?></th>
                        <th><?php _e('Affiliate', 'eta'); ?></th>
                        <th><?php _e('Transaction ID', 'eta'); ?></th>
                        <th><?php _e('Product', 'eta'); ?></th>
                        <th><?php _e('Date', 'eta'); ?></th>
                        <th><?php _e('Sale Amount', 'eta'); ?></th>
                        <th><?php _e('Commission', 'eta'); ?></th>
                        <th><?php _e('Status', 'eta'); ?></th>
                        <th><?php _e('Actions', 'eta'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($sales)) : ?>
                        <tr><td colspan="9"><?php _e('No sales found', 'eta'); ?></td></tr>
                    <?php else : foreach ($sales as $sale) :
                        $product_title = $sale->product_id ? get_the_title($sale->product_id) : __('All Products', 'eta');
                        $redirect = urlencode($_SERVER['REQUEST_URI']); ?>
                        <tr>
                            <td><?php echo esc_html($sale->id); ?></td>
                            <td>
                                <?php if ($sale->user_login) : ?>
                                    <a href="<?php echo admin_url('admin.php?page=eta-sales&affiliate_id=' . (int)$sale->affiliate_id); ?>">
                                        <?php echo esc_html($sale->user_login); ?>
                                    </a>
                                <?php else : _e('Unknown', 'eta'); endif; ?>
                            </td>
                            <td><?php echo esc_html($sale->transaction_id); ?></td>
                            <td><?php echo esc_html($product_title); ?></td>
                            <td><?php echo date_i18n(get_option('date_format'), strtotime($sale->sale_time)); ?></td>
                            <td><?php echo esc_html(number_format((float)$sale->sale_amount, 2) . ' ' . $sale->currency); ?></td>
                            <td><?php echo esc_html(number_format((float)$sale->commission, 2) . ' ' . $sale->currency); ?></td>
                            <td><?php echo esc_html(ucfirst($sale->status)); ?></td>
                            <td><?php echo $this->actions_html($sale->id, $sale->status, $redirect); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }
    }

    private function actions_html($sale_id, $status, $redirect_encoded) {
        $links = [];
        if ($status === 'pending') {
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_approved&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_approved_'.(int)$sale_id
            )).'">'.esc_html__('Approve', 'eta').'</a>';
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_denied&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_denied_'.(int)$sale_id
            )).'" style="color:#b32d2e">'.esc_html__('Deny', 'eta').'</a>';
        } elseif ($status === 'approved') {
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_paid&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_paid_'.(int)$sale_id
            )).'" style="font-weight:600">'.esc_html__('Mark as Paid', 'eta').'</a>';
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_pending&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_pending_'.(int)$sale_id
            )).'">'.esc_html__('Revert to Pending', 'eta').'</a>';
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_denied&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_denied_'.(int)$sale_id
            )).'" style="color:#b32d2e">'.esc_html__('Deny', 'eta').'</a>';
        } elseif ($status === 'paid') {
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_approved&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_approved_'.(int)$sale_id
            )).'">'.esc_html__('Revert to Approved', 'eta').'</a>';
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_pending&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_pending_'.(int)$sale_id
            )).'">'.esc_html__('Revert to Pending', 'eta').'</a>';
        } else { // denied
            $links[] = '<a href="'.esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=eta_mark_pending&sale_id='.(int)$sale_id.'&redirect='.$redirect_encoded),
                'eta_mark_pending_'.(int)$sale_id
            )).'">'.esc_html__('Reopen (Pending)', 'eta').'</a>';
        }
        return implode(' | ', $links);
    }

    public function admin_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php _e('Affiliate Settings', 'eta'); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields('eta_settings_group'); do_settings_sections('eta-settings'); submit_button(); ?>
            </form>
        </div>
        <?php
    }

    /** NEW: Export Sales admin page */
    public function admin_export_page() {
        if ( ! current_user_can('manage_options')) {
            wp_die(__('Forbidden', 'eta'));
        }

        $affiliates = get_users(['role__in' => ['eta_affiliate','eta_affiliate_pending'], 'orderby' => 'user_login', 'order' => 'ASC']);
        ?>
        <div class="wrap">
            <h1><?php _e('Export Affiliate Sales (CSV)', 'eta'); ?></h1>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:760px;">
                <?php wp_nonce_field('eta_export_sales'); ?>
                <input type="hidden" name="action" value="eta_export_sales">

                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="eta_export_aff"><?php _e('Affiliate', 'eta'); ?></label></th>
                        <td>
                            <select name="affiliate_id" id="eta_export_aff">
                                <option value="0"><?php _e('All affiliates', 'eta'); ?></option>
                                <?php foreach ($affiliates as $u): ?>
                                    <option value="<?php echo (int)$u->ID; ?>"><?php echo esc_html($u->user_login . ' (#' . $u->ID . ')'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="eta_export_status"><?php _e('Status', 'eta'); ?></label></th>
                        <td>
                            <select name="status" id="eta_export_status">
                                <option value=""><?php _e('Any', 'eta'); ?></option>
                                <option value="pending"><?php _e('Pending', 'eta'); ?></option>
                                <option value="approved"><?php _e('Approved', 'eta'); ?></option>
                                <option value="paid"><?php _e('Paid', 'eta'); ?></option>
                                <option value="denied"><?php _e('Denied', 'eta'); ?></option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="eta_export_from"><?php _e('From date', 'eta'); ?></label></th>
                        <td><input type="date" name="date_from" id="eta_export_from"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="eta_export_to"><?php _e('To date', 'eta'); ?></label></th>
                        <td><input type="date" name="date_to" id="eta_export_to"></td>
                    </tr>
                </table>

                <?php submit_button(__('Download CSV', 'eta'), 'primary', 'submit', false); ?>
            </form>
            <p class="description"><?php _e('Exports transaction_id, affiliate_id, product_id, date, sale_amount, commission_rate, commission, currency, status.', 'eta'); ?></p>
        </div>
        <?php
    }

    /* -------------------------
     * Forms
     * ------------------------- */
    private function handle_registration() {
        if (!isset($_POST['eta_action'])) return;

        if ($_POST['eta_action'] === 'register') {
            if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'affiliate_signup')) wp_die(__('Security check failed', 'eta'));
            $u = ['username'=>sanitize_user($_POST['username']),'email'=>sanitize_email($_POST['email']),'password'=>$_POST['password']];
            $res = $this->register_affiliate($u);
            if (is_wp_error($res)) {
                wp_redirect(home_url('/affiliate-registration?eta_error=' . urlencode($res->get_error_message()))); exit;
            }
            $user = wp_signon(['user_login'=>$u['username'],'user_password'=>$u['password'],'remember'=>true], false);
            if (is_wp_error($user)) {
                wp_redirect(home_url('/affiliate-login?login=failed&error=' . urlencode(__('Account created but login failed. Please login manually.', 'eta')))); exit;
            }
            wp_set_current_user($user->ID); wp_set_auth_cookie($user->ID);
            wp_redirect(home_url('/affiliate-dashboard')); exit;
        }

        if ($_POST['eta_action'] === 'apply') {
            if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'affiliate_apply')) wp_die(__('Security check failed', 'eta'));
            $uid = get_current_user_id();
            if (!get_user_meta($uid, 'eta_affiliate_data', true)) {
                update_user_meta($uid, 'eta_affiliate_token', wp_generate_password(12, false));
                update_user_meta($uid, 'eta_affiliate_data', ['commission_rate'=>get_option('eta_default_commission', 15), 'status'=>'pending']);
                $user = new WP_User($uid); $user->set_role('eta_affiliate_pending');
                wp_mail(get_option('admin_email'), __('New Affiliate Application', 'eta'),
                    sprintf(__('A user has applied to become an affiliate: %s', 'eta'), $user->user_email));
            }
            echo '<div class="eta-notice eta-success">' . __('Application submitted! Your account is pending approval.', 'eta') . '</div>';
        }
    }

    private function handle_payout_request() {
        if (!isset($_POST['eta_payout_request'])) return;
        $uid = get_current_user_id();
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'payout_request')) wp_die(__('Security check failed', 'eta'));

        $payout = [
            'method'       => sanitize_text_field($_POST['payout_method']),
            'details'      => sanitize_text_field($_POST['payment_details']),
            'amount'       => (float)$_POST['amount'],
            'status'       => 'requested',
            'request_date' => current_time('mysql')
        ];
        update_user_meta($uid, 'eta_payout_request', $payout);

        $admin_email = get_option('admin_email');
        $uinfo = get_userdata($uid);
        $msg  = sprintf(__('Affiliate %s has requested a payout:', 'eta'), $uinfo->user_login) . "\n\n";
        $msg .= sprintf(__('Amount: %s', 'eta'), $this->format_currency($payout['amount'])) . "\n";
        $msg .= sprintf(__('Method: %s', 'eta'), $payout['method']) . "\n";
        $msg .= sprintf(__('Details: %s', 'eta'), $payout['details']) . "\n";
        wp_mail($admin_email, __('New Payout Request', 'eta'), $msg);

        echo '<div class="eta-notice eta-success">' . __('Payout request submitted! We will process it shortly.', 'eta') . '</div>';
    }

    /* -------------------------
     * Dashboard helpers
     * ------------------------- */
    private function display_payout_form($user_id) {
        $req = get_user_meta($user_id, 'eta_payout_request', true);
        $available = $this->get_pending_commission($user_id); // approved, not paid
        if ($req && ($req['status'] ?? '') === 'requested') {
            echo '<div class="eta-notice">' . __('Your payout request is being processed.', 'eta') . '</div>'; return;
        } ?>
        <form method="post" action="">
            <input type="hidden" name="eta_payout_request" value="1">
            <?php wp_nonce_field('payout_request', '_wpnonce'); ?>
            <div class="eta-form-group">
                <label><?php _e('Payout Method', 'eta'); ?> *</label>
                <select name="payout_method" required class="eta-input">
                    <option value=""><?php _e('Select Method', 'eta'); ?></option>
                    <option value="paypal"><?php _e('PayPal', 'eta'); ?></option>
                    <option value="bank"><?php _e('Bank Transfer', 'eta'); ?></option>
                    <option value="stripe"><?php _e('Stripe', 'eta'); ?></option>
                </select>
            </div>
            <div class="eta-form-group">
                <label><?php _e('Payment Details', 'eta'); ?> *</label>
                <input type="text" name="payment_details" required class="eta-input" placeholder="<?php esc_attr_e('Email, account number, etc.', 'eta'); ?>">
            </div>
            <div class="eta-form-group">
                <label><?php _e('Amount', 'eta'); ?> *</label>
                <input type="number" name="amount" step="0.01" min="1" max="<?php echo esc_attr($available); ?>" value="<?php echo esc_attr($available); ?>" required class="eta-input">
                <p class="eta-description"><?php printf(__('Available: %s', 'eta'), $this->format_currency($available)); ?></p>
            </div>
            <button type="submit" class="eta-button"><?php _e('Request Payout', 'eta'); ?></button>
        </form>
        <?php
    }

    private function display_affiliate_stats($affiliate_id) {
        global $wpdb;
        $clicks_table = $wpdb->prefix . ETA_TABLE_CLICKS;
        $sales_table  = $wpdb->prefix . ETA_TABLE_SALES;

        $clicks = (int)($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $clicks_table WHERE affiliate_id=%d", $affiliate_id)) ?: 0);
        $row    = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) as sales, SUM(commission) as earnings
             FROM $sales_table WHERE affiliate_id=%d AND status<>'denied'", $affiliate_id
        ));
        $sales_count = (int)($row->sales ?? 0);
        $earnings    = (float)($row->earnings ?? 0);
        $conversion  = $clicks > 0 ? round(($sales_count / $clicks) * 100, 2) : 0;
        ?>
        <div class="eta-stat-box"><div class="eta-stat-content"><h4><?php _e('Total Clicks', 'eta'); ?></h4><p><?php echo number_format_i18n($clicks); ?></p></div></div>
        <div class="eta-stat-box"><div class="eta-stat-content"><h4><?php _e('Tickets Sold', 'eta'); ?></h4><p><?php echo number_format_i18n($sales_count); ?></p></div></div>
        <div class="eta-stat-box"><div class="eta-stat-content"><h4><?php _e('Conversion Rate', 'eta'); ?></h4><p><?php echo number_format_i18n($conversion, 2); ?>%</p></div></div>
        <div class="eta-stat-box"><div class="eta-stat-content"><h4><?php _e('Total Earnings', 'eta'); ?></h4><p><?php echo $this->format_currency($earnings); ?></p></div></div>
        <?php
    }

    private function display_recent_commissions($affiliate_id) {
        global $wpdb;
        $t = $wpdb->prefix . ETA_TABLE_SALES;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE affiliate_id=%d ORDER BY sale_time DESC LIMIT 5", $affiliate_id));
        if (empty($rows)) { echo '<p class="eta-no-commissions">' . __('No commissions yet. Start promoting to earn!', 'eta') . '</p>'; return; }
        ?>
        <div class="eta-commission-list">
            <?php foreach ($rows as $r) :
                $title = $r->product_id ? get_the_title($r->product_id) : __('General', 'eta');
                $date  = date_i18n(get_option('date_format'), strtotime($r->sale_time));
                $cls   = $r->status === 'paid' ? 'eta-paid' : ($r->status==='denied' ? 'eta-pending' : ''); ?>
                <div class="eta-commission-item">
                    <div class="eta-commission-details">
                        <div class="eta-commission-header">
                            <span class="eta-product"><?php echo esc_html($title); ?></span>
                            <span class="eta-date"><?php echo esc_html($date); ?></span>
                        </div>
                        <div class="eta-commission-meta">
                            <span class="eta-amount"><?php echo esc_html(number_format((float)$r->commission, 2) . ' ' . $r->currency); ?></span>
                            <span class="eta-status <?php echo esc_attr($cls); ?>"><?php echo esc_html(ucfirst($r->status)); ?></span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /** Available balance == approved but not yet paid */
    private function get_pending_commission($affiliate_id) {
        global $wpdb;
        $t = $wpdb->prefix . ETA_TABLE_SALES;
        return (float)($wpdb->get_var($wpdb->prepare(
            "SELECT SUM(commission) FROM $t WHERE affiliate_id=%d AND status='approved'", $affiliate_id
        )) ?: 0);
    }

    private function send_sale_notification($affiliate_id, $commission, $order_id) {
        $user = get_user_by('id', $affiliate_id);
        if (!$user) return;
        $subject = __('New Commission Earned!', 'eta');
        $message  = sprintf(__('Hello %s,', 'eta'), $user->display_name) . "\n\n";
        $message .= sprintf(__('You just earned %s commission for order #%s', 'eta'), $this->format_currency($commission), $order_id) . "\n\n";
        $message .= __('View your dashboard:', 'eta') . "\n" . home_url('/affiliate-dashboard');
        wp_mail($user->user_email, $subject, $message);
    }

    private function format_currency($amount, $currency = null) {
        if (!$currency) $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : get_option('eta_currency', 'EUR');
        return number_format((float)$amount, 2) . ' ' . $currency;
    }

    /* -------------------------
     * Health check & schema fix
     * ------------------------- */
    public function admin_health_page() {
        if (isset($_GET['fixed']) && $_GET['fixed']=='1') {
            $result = get_transient('eta_fix_schema_result');
            if ($result) {
                echo '<div class="notice notice-success"><p><strong>' . esc_html__('Schema fixes applied.', 'eta') . '</strong></p><ul>';
                foreach ($result as $line) echo '<li>' . esc_html($line) . '</li>';
                echo '</ul></div>'; delete_transient('eta_fix_schema_result');
            } else {
                echo '<div class="notice notice-success"><p><strong>' . esc_html__('Schema ok.', 'eta') . '</strong></p></div>';
            }
        }

        $status = $this->get_schema_status();

        echo '<div class="wrap"><h1>' . esc_html__('Event Affiliates – Health Check', 'eta') . '</h1>';
        echo '<p>' . esc_html__('This tool checks and repairs the affiliate database tables/columns.', 'eta') . '</p>';

        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>'.esc_html__('Check','eta').'</th><th>'.esc_html__('Status','eta').'</th></tr></thead><tbody>';
        foreach ($status['rows'] as $row) {
            echo '<tr><td>'.esc_html($row['label']).'</td><td>'.($row['ok'] ? '✅ '.esc_html__('OK','eta') : '❌ '.esc_html($row['message'])).'</td></tr>';
        }
        echo '</tbody></table>';

        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:15px">';
        wp_nonce_field('eta_fix_schema');
        echo '<input type="hidden" name="action" value="eta_fix_schema">';
        echo '<button class="button button-primary">'.esc_html__('Fix Schema','eta').'</button>';
        echo '</form></div>';
    }

    public function handle_fix_schema() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('eta_fix_schema');
        $log = $this->apply_schema_fixes();
        set_transient('eta_fix_schema_result', $log, 60);
        wp_redirect(admin_url('admin.php?page=eta-health&fixed=1')); exit;
    }

    private function get_schema_status() {
        global $wpdb;
        $rows = [];
        $sales_table  = $wpdb->prefix . ETA_TABLE_SALES;
        $clicks_table = $wpdb->prefix . ETA_TABLE_CLICKS;

        $rows[] = ['label'=>sprintf(__('Table %s exists','eta'), $sales_table),  'ok'=>$this->table_exists($sales_table),  'message'=>__('Missing','eta')];
        $rows[] = ['label'=>sprintf(__('Table %s exists','eta'), $clicks_table), 'ok'=>$this->table_exists($clicks_table), 'message'=>__('Missing','eta')];
        $rows[] = ['label'=>sprintf(__('Column %s.currency present','eta'), $sales_table), 'ok'=>$this->column_exists($sales_table, 'currency'), 'message'=>__('Missing','eta')];
        $rows[] = ['label'=>sprintf(__('Unique index on %s(transaction_id)','eta'), $sales_table), 'ok'=>$this->index_exists($sales_table,'transaction_id',true), 'message'=>__('Missing','eta')];
        $rows[] = ['label'=>sprintf(__('Status enum is up-to-date on %s','eta'), $sales_table), 'ok'=>true, 'message'=>''];
        return ['rows'=>$rows];
    }

    private function apply_schema_fixes() {
        global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $log = []; $charset = $wpdb->get_charset_collate();
        $clicks_table = $wpdb->prefix . ETA_TABLE_CLICKS;
        $sales_table  = $wpdb->prefix . ETA_TABLE_SALES;

        $c_sql = "CREATE TABLE $clicks_table (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            affiliate_id bigint(20) UNSIGNED NOT NULL,
            product_id bigint(20) UNSIGNED DEFAULT NULL,
            click_time datetime NOT NULL,
            ip_address varchar(45) NOT NULL,
            referrer varchar(255) DEFAULT NULL,
            user_agent text DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY affiliate_id (affiliate_id),
            KEY product_id (product_id)
        ) $charset;";
        dbDelta($c_sql); $log[] = sprintf(__('Ensured table %s','eta'), $clicks_table);

        $s_sql = "CREATE TABLE $sales_table (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            affiliate_id bigint(20) UNSIGNED NOT NULL,
            product_id bigint(20) UNSIGNED DEFAULT NULL,
            transaction_id varchar(100) NOT NULL,
            sale_amount decimal(10,2) NOT NULL,
            commission decimal(10,2) NOT NULL,
            commission_rate decimal(5,2) NOT NULL,
            currency varchar(10) DEFAULT 'EUR',
            sale_time datetime NOT NULL,
            status enum('pending','approved','paid','denied') DEFAULT 'pending',
            PRIMARY KEY  (id),
            KEY affiliate_id (affiliate_id),
            KEY product_id (product_id),
            UNIQUE KEY transaction_id (transaction_id)
        ) $charset;";
        dbDelta($s_sql); $log[] = sprintf(__('Ensured table %s','eta'), $sales_table);

        if (!$this->column_exists($sales_table, 'currency')) {
            $wpdb->query("ALTER TABLE $sales_table ADD COLUMN currency varchar(10) DEFAULT 'EUR' AFTER commission_rate");
            $log[] = __('Added column currency','eta');
        }
        $wpdb->query("ALTER TABLE $sales_table MODIFY COLUMN status enum('pending','approved','paid','denied') NOT NULL DEFAULT 'pending'");
        $log[] = __('Normalized status enum','eta');
        if (!$this->index_exists($sales_table,'transaction_id',true)) {
            $wpdb->query("ALTER TABLE $sales_table DROP INDEX transaction_id");
            $wpdb->query("ALTER TABLE $sales_table ADD UNIQUE KEY transaction_id (transaction_id)");
            $log[] = __('Added unique index transaction_id','eta');
        }
        return $log;
    }

    private function table_exists($table) { global $wpdb; $like=$wpdb->esc_like($table); $found=$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s",$like)); return ($found===$table); }
    private function column_exists($table,$col){ global $wpdb; return (bool)$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM $table LIKE %s",$col)); }
    private function index_exists($table,$index,$unique=false){ global $wpdb; $row=$wpdb->get_row($wpdb->prepare("SELECT NON_UNIQUE FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s AND INDEX_NAME=%s LIMIT 1", DB_NAME,$table,$index)); if(!$row) return false; return $unique?((int)$row->NON_UNIQUE===0):true; }

    /* -------------------------
     * Payout / Approvals handlers
     * ------------------------- */
    public function handle_mark_paid() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $id = isset($_GET['sale_id']) ? absint($_GET['sale_id']) : 0;
        check_admin_referer('eta_mark_paid_' . $id);
        if (!$id) wp_die('Invalid sale');
        global $wpdb; $t=$wpdb->prefix . ETA_TABLE_SALES;
        $wpdb->update($t, ['status'=>'paid'], ['id'=>$id], ['%s'], ['%d']);

        $row = $wpdb->get_row($wpdb->prepare("SELECT affiliate_id, commission, currency, transaction_id FROM $t WHERE id=%d", $id));
        if ($row && $row->affiliate_id) {
            $u = get_user_by('id', (int)$row->affiliate_id);
            if ($u) {
                wp_mail($u->user_email, __('Commission Paid','eta'),
                    sprintf(__('Hello %s, your commission for order #%s (amount: %.2f %s) has been marked as PAID.','eta'),
                        $u->display_name, $row->transaction_id, (float)$row->commission, $row->currency));
            }
        }
        wp_safe_redirect(!empty($_GET['redirect']) ? esc_url_raw($_GET['redirect']) : admin_url('admin.php?page=eta-sales')); exit;
    }

    public function handle_mark_pending() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $id = isset($_GET['sale_id']) ? absint($_GET['sale_id']) : 0;
        check_admin_referer('eta_mark_pending_' . $id);
        global $wpdb; $t=$wpdb->prefix . ETA_TABLE_SALES;
        $wpdb->update($t, ['status'=>'pending'], ['id'=>$id], ['%s'], ['%d']);
        wp_safe_redirect(!empty($_GET['redirect']) ? esc_url_raw($_GET['redirect']) : admin_url('admin.php?page=eta-sales')); exit;
    }

    public function handle_mark_approved() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $id = isset($_GET['sale_id']) ? absint($_GET['sale_id']) : 0;
        check_admin_referer('eta_mark_approved_' . $id);
        global $wpdb; $t=$wpdb->prefix . ETA_TABLE_SALES;
        $wpdb->update($t, ['status'=>'approved'], ['id'=>$id], ['%s'], ['%d']);
        wp_safe_redirect(!empty($_GET['redirect']) ? esc_url_raw($_GET['redirect']) : admin_url('admin.php?page=eta-sales')); exit;
    }

    public function handle_mark_denied() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $id = isset($_GET['sale_id']) ? absint($_GET['sale_id']) : 0;
        check_admin_referer('eta_mark_denied_' . $id);
        global $wpdb; $t=$wpdb->prefix . ETA_TABLE_SALES;
        $wpdb->update($t, ['status'=>'denied'], ['id'=>$id], ['%s'], ['%d']);
        wp_safe_redirect(!empty($_GET['redirect']) ? esc_url_raw($_GET['redirect']) : admin_url('admin.php?page=eta-sales')); exit;
    }

    /** Bulk: mark all approved as paid for affiliate */
    public function handle_mark_all_paid() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $aid = isset($_GET['affiliate_id']) ? absint($_GET['affiliate_id']) : 0;
        check_admin_referer('eta_mark_all_paid_' . $aid);
        global $wpdb; $t=$wpdb->prefix . ETA_TABLE_SALES;

        $total = (float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(commission),0) FROM $t WHERE affiliate_id=%d AND status='approved'", $aid));
        $wpdb->query($wpdb->prepare("UPDATE $t SET status='paid' WHERE affiliate_id=%d AND status='approved'", $aid));

        $req = get_user_meta($aid, 'eta_payout_request', true);
        if (is_array($req) && ($req['status'] ?? '') === 'requested') {
            $req['status'] = 'paid'; $req['processed_date'] = current_time('mysql');
            update_user_meta($aid, 'eta_payout_request', $req);
        }
        if ($total > 0) {
            $u = get_user_by('id', $aid);
            if ($u) {
                wp_mail($u->user_email, __('Payout Completed','eta'),
                    sprintf(__('Hello %s, your approved commissions totaling %.2f have been marked as PAID.','eta'), $u->display_name, $total));
            }
        }
        wp_safe_redirect(!empty($_GET['redirect']) ? esc_url_raw($_GET['redirect']) : admin_url('admin.php?page=eta-sales&affiliate_id='.$aid)); exit;
    }

    /** Bulk: approve all pending for affiliate */
    public function handle_approve_all() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $aid = isset($_GET['affiliate_id']) ? absint($_GET['affiliate_id']) : 0;
        check_admin_referer('eta_approve_all_' . $aid);
        global $wpdb; $t=$wpdb->prefix . ETA_TABLE_SALES;
        $wpdb->query($wpdb->prepare("UPDATE $t SET status='approved' WHERE affiliate_id=%d AND status='pending'", $aid));
        wp_safe_redirect(!empty($_GET['redirect']) ? esc_url_raw($_GET['redirect']) : admin_url('admin.php?page=eta-sales&affiliate_id='.$aid)); exit;
    }

    /* -------------------------
     * Assets (FRONTEND + ADMIN)
     * ------------------------- */
    public function enqueue_scripts() {
        $css = "
        .eta-dashboard-container{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Oxygen-Sans,Ubuntu,Cantarell,'Helvetica Neue',sans-serif;color:#333;max-width:1200px;margin:0 auto;padding:20px;box-sizing:border-box}
        .eta-dashboard-container *,.eta-dashboard-container *::before,.eta-dashboard-container *::after{box-sizing:border-box;margin:0;padding:0;font-size:14px;line-height:1.5}
        .eta-dashboard-header{display:flex;flex-wrap:wrap;justify-content:space-between;background:linear-gradient(135deg,#4361ee,#3a0ca3);color:#fff;padding:25px;border-radius:12px;margin-bottom:25px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
        .eta-welcome-section h2{font-size:24px;font-weight:600;margin:0 0 10px}.eta-welcome-section .eta-highlight{color:#ffd166}.eta-welcome-section p{margin:0;opacity:.9;font-size:16px}
        .eta-account-summary{text-align:right}.eta-balance .eta-label{display:block;font-size:14px;opacity:.8;margin-bottom:5px}.eta-balance .eta-amount{font-size:24px;font-weight:700;display:block}
        .eta-dashboard-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px;margin-bottom:30px}
        .eta-stat-box{background:#fff;border-radius:12px;padding:20px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
        .eta-stat-content h4{margin:0 0 10px;font-size:16px;font-weight:600;color:#6c757d}.eta-stat-content p{margin:0;font-size:24px;font-weight:700;color:#212529}
        .eta-dashboard-content{display:grid;grid-template-columns:1fr;gap:25px;margin-bottom:30px}@media (min-width:992px){.eta-dashboard-content{grid-template-columns:1fr 1fr}}
        .eta-dashboard-section{background:#fff;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08);overflow:hidden}
        .eta-dashboard-section h3{margin:0;padding:18px 25px;background:#f8f9fa;font-size:18px;font-weight:600}.eta-section-content{padding:25px}
        .eta-form-group{margin-bottom:20px}.eta-form-group label{display:block;margin-bottom:8px;font-weight:600;color:#212529}
        .eta-tracking-link-container{display:flex;margin-top:8px}.eta-tracking-link-container .eta-input{border-radius:12px 0 0 12px;border-right:none}
        .eta-button{background:#4361ee;color:#fff;border:0;padding:12px 20px;font-size:15px;font-weight:600;border-radius:0 12px 12px 0;cursor:pointer;transition:all .3s ease}
        .eta-button:hover{background:#3a0ca3}.eta-copy-btn{white-space:nowrap}
        .eta-recent-activity{background:#fff;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08);padding:25px}.eta-recent-activity h3{margin:0 0 20px;font-size:18px;font-weight:600}
        .eta-commission-list{display:grid;gap:15px}.eta-commission-item{display:flex;align-items:center;padding:15px;border-radius:10px;background:#f8f9fa}
        .eta-commission-header{display:flex;justify-content:space-between;margin-bottom:5px}.eta-commission-header .eta-product{font-weight:600}.eta-commission-header .eta-date{color:#6c757d;font-size:14px}
        .eta-commission-meta{display:flex;justify-content:space-between}.eta-commission-meta .eta-amount{font-weight:700;color:#4361ee}
        .eta-commission-meta .eta-status{font-weight:600;font-size:14px;padding:3px 10px;border-radius:20px}
        .eta-status.eta-paid{background:rgba(76,201,240,.2);color:#4cc9f0}.eta-status.eta-pending{background:rgba(247,37,133,.2);color:#f72585}
        .eta-no-commissions{text-align:center;padding:20px;color:#6c757d}
        .eta-notice{padding:15px;margin:0 0 20px;border-radius:8px;font-size:16px;background:#f8f9fa;border-left:4px solid #4361ee}
        .eta-notice.eta-success{border-left-color:#4cc9f0;background:#f0f9ff}.eta-notice.eta-error{border-left-color:#f72585;background:#fff0f7}
        .eta-registration-form,.eta-login-form,.eta-application-form{max-width:500px;margin:20px auto;padding:30px;background:#fff;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
        .eta-registration-form h3,.eta-login-form h3,.eta-application-form h3{margin-top:0;margin-bottom:20px;text-align:center;color:#4361ee}
        .eta-login-links a{color:#4361ee;text-decoration:none}.eta-login-links a:hover{text-decoration:underline;color:#3a0ca3}
        @media (max-width:768px){.eta-dashboard-header{flex-direction:column;text-align:center}.eta-account-summary{text-align:center;margin-top:20px}.eta-tracking-link-container{flex-direction:column}.eta-tracking-link-container .eta-input{border-radius:12px;border-right:1px solid #e9ecef;margin-bottom:10px}}

        /* ===========================
           BORDER STYLING (theme-proof)
           =========================== */
        .eta-dashboard-container .eta-input,
        .eta-registration-form .eta-input,
        .eta-login-form .eta-input,
        .eta-application-form .eta-input,
        .eta-dashboard-container select.eta-input,
        .eta-registration-form select.eta-input {
            width:100%;
            padding:12px 14px;
            border:2px solid #cc9966 !important;
            border-radius:12px !important;
            background:#fff !important;
            transition:border-color .25s ease, box-shadow .25s ease, transform .05s ease;
            outline:0 !important;
        }
        .eta-dashboard-container .eta-input:hover,
        .eta-registration-form .eta-input:hover,
        .eta-login-form .eta-input:hover,
        .eta-application-form .eta-input:hover {
            box-shadow:0 2px 10px rgba(204,153,102,.15) !important;
            transform:translateY(-1px);
        }
        .eta-dashboard-container .eta-input:focus,
        .eta-registration-form .eta-input:focus,
        .eta-login-form .eta-input:focus,
        .eta-application-form .eta-input:focus {
            border-color:#b37a3e !important;
            box-shadow:0 0 0 4px rgba(204,153,102,.25) !important;
        }
        .eta-dashboard-container .eta-form-group input[type='checkbox'],
        .eta-login-form .eta-form-group input[type='checkbox']{
            accent-color:#cc9966;
            transform:scale(1.05);
        }
        .eta-dashboard-container .eta-tracking-link-container .eta-input{
            border-right:none !important;
            border-radius:12px 0 0 12px !important;
        }
        .eta-dashboard-container .eta-tracking-link-container .eta-button{
            border:2px solid #cc9966;
            border-left:none;
            border-radius:0 12px 12px 0 !important;
            box-shadow:0 2px 10px rgba(67,97,238,.08);
        }
        .eta-dashboard-container .eta-description,
        .eta-registration-form .eta-description{
            color:#6b635a;
            font-size:12px;
            margin-top:6px;
        }";
        wp_add_inline_style('wp-block-library', $css);
    }

    public function admin_enqueue_scripts($hook) {
        // Load styling on our admin pages (including new Export page)
        if (strpos($hook,'eta-affiliates')===false && strpos($hook,'eta-sales')===false && strpos($hook,'eta-health')===false && strpos($hook,'eta-export')===false && strpos($hook,'eta-settings')===false) {
            return;
        }
        $css = ".wrap h1{margin-bottom:25px}.wp-list-table th,.wp-list-table td{padding:12px;font-size:14px}.wp-list-table th{font-weight:600;background:#f1f1f1}.wp-list-table.widefat{border-collapse:collapse;width:100%;border:1px solid #e5e5e5}.wp-list-table.widefat td,.wp-list-table.widefat th{border:1px solid #e5e5e5}.wp-list-table.widefat.striped>tbody>:nth-child(odd){background:#f9f9f9}.notice{margin:10px 0}.button{margin-bottom:20px}";
        wp_add_inline_style('common', $css);
    }

    /* -------------------------
     * CSV Export handler
     * ------------------------- */
    public function handle_export_sales() {
        if ( ! current_user_can('manage_options')) {
            wp_die(__('Forbidden', 'eta'));
        }
        check_admin_referer('eta_export_sales');

        global $wpdb;
        $t = $wpdb->prefix . ETA_TABLE_SALES;

        $affiliate_id = isset($_POST['affiliate_id']) ? absint($_POST['affiliate_id']) : 0;
        $status       = isset($_POST['status']) ? sanitize_text_field($_POST['status']) : '';
        $date_from    = !empty($_POST['date_from']) ? sanitize_text_field($_POST['date_from']) : '';
        $date_to      = !empty($_POST['date_to']) ? sanitize_text_field($_POST['date_to']) : '';

        $where  = [];
        $params = [];

        if ($affiliate_id) { $where[] = 'affiliate_id = %d'; $params[] = $affiliate_id; }
        if ($status !== '') { $where[] = 'status = %s'; $params[] = $status; }
        if ($date_from) { $where[] = 'DATE(sale_time) >= %s'; $params[] = $date_from; }
        if ($date_to)   { $where[] = 'DATE(sale_time) <= %s'; $params[] = $date_to; }

        $sql = "SELECT transaction_id, affiliate_id, product_id, sale_time, sale_amount, commission_rate, commission, currency, status
                FROM $t";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY sale_time DESC';

        $query = $params ? $wpdb->prepare($sql, $params) : $sql;
        $rows  = $wpdb->get_results($query, ARRAY_A);

        $filename = 'affiliate-sales-' . date('Ymd-His') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        $out = fopen('php://output', 'w');
        fputcsv($out, ['transaction_id','affiliate_id','product_id','sale_time','sale_amount','commission_rate','commission','currency','status']);

        if ($rows) {
            foreach ($rows as $r) {
                $line = [
                    $r['transaction_id'],
                    (int)$r['affiliate_id'],
                    $r['product_id'] !== null ? (int)$r['product_id'] : '',
                    $r['sale_time'],
                    number_format((float)$r['sale_amount'], 2, '.', ''),
                    number_format((float)$r['commission_rate'], 2, '.', ''),
                    number_format((float)$r['commission'], 2, '.', ''),
                    $r['currency'],
                    $r['status'],
                ];
                fputcsv($out, $line);
            }
        }
        fclose($out);
        exit;
    }
}

/** Bootstrap */
add_action('plugins_loaded', function(){ Event_Ticket_Affiliate::get_instance(); });
