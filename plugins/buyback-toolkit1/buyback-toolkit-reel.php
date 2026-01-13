<?php
/**
 * Plugin Name: Buyback Toolkit
 * Description: Enhanced buyback system with editable pricing, customer details persistence, cart functionality, and condition-based UI.
 * Version: 1.7.0
 * Author: Broda Megso
 * Text Domain: buyback-toolkit
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Enhanced_Buyback_Toolkit {
    const CPT_ITEM   = 'buyback_item';
    const CPT_ORDER  = 'buyback_order';
    const TAX_CAT    = 'buyback_category';
    const NS         = 'buyback/v1';
    const OPT_WC_PRODUCT_ID = 'bbt_wc_product_id';
    // Custom post status slugs
    const ST_PENDING         = 'bbt-pending';
    const ST_UNDER_REVIEW    = 'bbt-under-review';
    const ST_COMPLETED_PAID  = 'bbt-completed-paid';
    const ST_PRICE_SUGGESTED = 'bbt-price-suggested';
    const ST_RETURN          = 'bbt-return';
    
    public function __construct() {
        add_action( 'init',               [ $this, 'register_types' ] );
        add_action( 'init',               [ $this, 'register_statuses' ], 11 );
        // Admin UI
        add_action( 'add_meta_boxes',     [ $this, 'metaboxes' ] );
        add_action( 'save_post',          [ $this, 'save_item_meta' ] );
        add_action( 'save_post',          [ $this, 'save_order_admin' ] );
        add_filter( 'manage_edit-' . self::CPT_ORDER . '_columns', [ $this, 'order_columns' ] );
        add_action( 'manage_' . self::CPT_ORDER . '_posts_custom_column', [ $this, 'order_column_content' ], 10, 2 );
        add_action( 'admin_head',         [ $this, 'admin_styles' ] );
        add_action( 'admin_footer',       [ $this, 'admin_list_scripts' ] );
        add_filter( 'display_post_states',[ $this, 'list_table_post_states' ], 10, 2 );
        add_action( 'wp_ajax_bbt_set_status', [ $this, 'ajax_set_status' ] );
        // Emails + WC sync on ANY status change
        add_action( 'transition_post_status', [ $this, 'on_transition_status' ], 10, 3 );
        // Frontend
        add_action( 'rest_api_init',      [ $this, 'rest_endpoints' ] );
        add_filter( 'the_content',        [ $this, 'render_single_item_content' ] );
        add_shortcode( 'buyback_form',    [ $this, 'shortcode_buyback_form' ] );
        add_shortcode( 'buyback_cart',    [ $this, 'shortcode_buyback_cart' ] );
        // WooCommerce/ShipStation
        add_action( 'init',               [ $this, 'maybe_setup_wc' ], 20 );
        add_filter( 'woocommerce_shipstation_export_statuses', [ $this, 'shipstation_statuses' ] );
        // New hooks for enhanced functionality
        add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);
        add_action('wp_ajax_bbt_upload_reevaluation_image', [$this, 'ajax_upload_reevaluation_image']);
        add_action('wp_ajax_nopriv_bbt_upload_reevaluation_image', [$this, 'ajax_upload_reevaluation_image']);
        
        // Initialize cart session
        add_action('init', [$this, 'init_cart_session']);
        
        // Add cart menu item
        add_filter('wp_nav_menu_items', [$this, 'add_cart_menu_item'], 10, 2);
    }
    
    public function init_cart_session() {
        if (!session_id()) {
            session_start();
        }
        if (!isset($_SESSION['bbt_cart'])) {
            $_SESSION['bbt_cart'] = [];
        }
    }
    
    /*-------------------------------------*
     * Types & Taxonomy
     *-------------------------------------*/
    public function register_types() {
        register_post_type( self::CPT_ITEM, [
            'label' => __( '<p style="font-size: 2rem; color: #dc3545; font-weight: 900; margin: 0 0 8px;">
    Switching to iPhone 17?
  </p>
  <p style="font-size: 1.8rem; color: #212529; font-weight: 700; margin: 0;">
    Don’t let your old phone collect dust—cash it in now!
  </p>', 'buyback-toolkit' ),
            'labels' => [ 'singular_name' => __( 'Buyback Item', 'buyback-toolkit' ) ],
            'public' => true,
            'show_in_rest' => true,
            'supports' => [ 'title', 'editor', 'thumbnail', 'excerpt' ],
            'has_archive' => true,
            'menu_icon' => 'dashicons-smartphone',
        ] );
        register_taxonomy( self::TAX_CAT, self::CPT_ITEM, [
            'label' => __( 'Buyback Categories', 'buyback-toolkit' ),
            'public' => true,
            'hierarchical' => true,
            'show_in_rest' => true,
        ] );
        register_post_type( self::CPT_ORDER, [
            'label' => __( 'Buyback Orders', 'buyback-toolkit' ),
            'public' => false,
            'show_ui' => true,
            'supports' => [ 'title' ],
            'show_in_menu' => true,
            'menu_icon' => 'dashicons-archive',
            'capability_type' => 'post',
            'map_meta_cap' => true,
        ] );
    }
    /*-------------------------------------*
     * Custom Statuses
     *-------------------------------------*/
    public function register_statuses() {
        $map = $this->status_labels();
        foreach ( $map as $slug => $label ) {
            register_post_status( $slug, [
                'label'                     => $label,
                'public'                    => false,
                'exclude_from_search'       => true,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                'label_count'               => _n_noop( "$label <span class=\"count\">(%s)</span>", "$label <span class=\"count\">(%s)</span>", 'buyback-toolkit' ),
            ] );
        }
    }
    public function status_labels() {
        return [
            self::ST_PENDING         => __( 'Pending', 'buyback-toolkit' ),
            self::ST_UNDER_REVIEW    => __( 'Under review', 'buyback-toolkit' ),
            self::ST_COMPLETED_PAID  => __( 'Completed & Paid', 'buyback-toolkit' ),
            self::ST_PRICE_SUGGESTED => __( 'New price suggestion', 'buyback-toolkit' ),
            self::ST_RETURN          => __( 'Return', 'buyback-toolkit' ),
        ];
    }
    public function list_table_post_states( $states, $post ) {
        if ( $post->post_type !== self::CPT_ORDER ) return $states;
        $map = $this->status_labels();
        if ( isset( $map[ $post->post_status ] ) ) {
            $states[ $post->post_status ] = $map[ $post->post_status ];
        }
        return $states;
    }
    /*-------------------------------------*
     * Admin: styles & list JS
     *-------------------------------------*/
    public function admin_styles() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen || $screen->post_type !== self::CPT_ORDER ) return;
        ?>
        <style>
            .column-bb_status .bbt-badge{display:inline-block;border-radius:999px;padding:2px 8px;font-size:11px;font-weight:600;line-height:1}
            .bbt-badge.pending{background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe}
            .bbt-badge.under-review{background:#fff7ed;color:#9a3412;border:1px solid #fed7aa}
            .bbt-badge.completed{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
            .bbt-badge.price-suggested{background:#fefce8;color:#854d0e;border:1px solid #fde68a}
            .bbt-badge.return{background:#fee2e2;color:#991b1b;border:1px solid #fecaca}
            .bbt-meta table.widefat td,.bbt-meta table.widefat th{vertical-align:top}
            .bbt-meta small.mono{font-family:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace}
            /* inline controls under Status column */
            .bbt-status-ctrl{margin-top:6px;display:flex;gap:6px;align-items:center;flex-wrap:wrap}
            .bbt-status-ctrl select,.bbt-status-ctrl input{font-size:12px;padding:2px 6px;max-width:140px}
            .bbt-status-ctrl .bbt-apply{padding:2px 8px}
            .bbt-status-ctrl .bbt-suggest{display:none}
            .bbt-status-ctrl.show-suggest .bbt-suggest{display:inline-block}
            /* Popup styles */
            .bbt-popup {
                position: fixed;
                z-index: 10000;
                left: 0;
                top: 0;
                width: 100%;
                height: 100%;
                overflow: auto;
                background-color: rgba(0,0,0,0.4);
            }
            .bbt-popup-content {
                background-color: #fefefe;
                margin: 15% auto;
                padding: 20px;
                border: 1px solid #888;
                width: 80%;
                max-width: 600px;
                border-radius: 8px;
                position: relative;
            }
            .bbt-close {
                color: #aaa;
                float: right;
                font-size: 28px;
                font-weight: bold;
                cursor: pointer;
            }
            .bbt-help-trigger {
                display: inline-block;
                width: 16px;
                height: 16px;
                line-height: 16px;
                text-align: center;
                border-radius: 50%;
                background: #2271b1;
                color: white;
                font-size: 12px;
                margin-left: 5px;
                cursor: pointer;
            }
        </style>
        <?php
    }
    public function admin_scripts($hook) {
        global $post;
        if (($hook == 'post-new.php' || $hook == 'post.php') && $post->post_type == self::CPT_ORDER) {
            wp_enqueue_media();
        }
    }
    public function admin_list_scripts() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== 'edit-' . self::CPT_ORDER ) return;
        $nonce = wp_create_nonce( 'bbt_status_nonce' );
        ?>
        <script>
        (function(){
            function rowWrap(el, cls){ while(el && !el.classList.contains('column-bb_status')){ el = el.parentElement; } return el; }
            document.querySelectorAll('.bbt-status-ctrl').forEach(function(ctrl){
                var select = ctrl.querySelector('select');
                var suggest = ctrl.querySelector('.bbt-suggest');
                var applyBtn = ctrl.querySelector('.bbt-apply');
                function toggleSuggest(){
                    ctrl.classList.toggle('show-suggest', select.value === 'bbt-price-suggested');
                }
                select.addEventListener('change', toggleSuggest); toggleSuggest();
                function apply(){
                    var id = ctrl.getAttribute('data-postid');
                    if(!id) return;
                    var data = new URLSearchParams();
                    data.append('action','bbt_set_status');
                    data.append('post_id', id);
                    data.append('status', select.value);
                    data.append('_wpnonce','<?php echo esc_js( $nonce ); ?>');
                    if(select.value === 'bbt-price-suggested' && suggest.value.trim()){
                        data.append('suggest', suggest.value.trim());
                    }
                    ctrl.classList.add('updating');
                    fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: data.toString() })
                        .then(r=>r.json()).then(function(res){
                            ctrl.classList.remove('updating');
                            if(!res || !res.ok){ alert((res && res.error) ? res.error : 'Error'); return; }
                            // swap badge
                            var col = rowWrap(ctrl);
                            if(col){
                                var badge = col.querySelector('.bbt-badge');
                                if(badge){ badge.outerHTML = res.badge_html; }
                            }
                        }).catch(function(){ ctrl.classList.remove('updating'); alert('Network error'); });
                }
                applyBtn.addEventListener('click', apply);
            });
        })();
        </script>
        <?php
    }
    /*-------------------------------------*
     * Admin: Metaboxes
     *-------------------------------------*/
    public function metaboxes() {
        // Item edit
        add_meta_box( 'bb_item_meta', __( 'Buyback Settings', 'buyback-toolkit' ), [ $this, 'metabox_item' ], self::CPT_ITEM, 'normal', 'high' );
        // Buyback order view
        add_meta_box( 'bb_order_details', __( 'Buyback Order Details', 'buyback-toolkit' ), [ $this, 'metabox_order_details' ], self::CPT_ORDER, 'normal', 'high' );
        add_meta_box( 'bb_order_status',  __( 'Status & Actions', 'buyback-toolkit' ), [ $this, 'metabox_order_status' ],  self::CPT_ORDER, 'side', 'high' );
    }
    public function metabox_item( $post ) {
        wp_nonce_field( 'bbt_save_' . $post->ID, 'bbt_nonce' );
        $base      = get_post_meta( $post->ID, '_bb_base_price', true );
        $model     = get_post_meta( $post->ID, '_bb_model', true );
        $ean       = get_post_meta( $post->ID, '_bb_ean', true );
        $is_active = get_post_meta( $post->ID, '_bb_is_active', true );
        $mult      = (array) get_post_meta( $post->ID, '_bb_multipliers', true );
        $deduct    = (array) get_post_meta( $post->ID, '_bb_deductions', true );
        $prem_on   = get_post_meta( $post->ID, '_bb_premium_enabled', true );
        $prem_lbl  = get_post_meta( $post->ID, '_bb_premium_label', true );
        $prem_desc = get_post_meta( $post->ID, '_bb_premium_desc', true );
        $prem_adj  = get_post_meta( $post->ID, '_bb_premium_adjust', true );
        $conditions = $this->condition_labels();
        $access     = $this->accessory_labels();
        ?>
        <style>
            .bbt-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:14px}
            .bbt-card{border:1px solid #e5e7eb;border-radius:12px;padding:12px;background:#fff}
            .bbt-card h4{margin:.2em 0 .6em}
            .bbt-inline{display:flex;align-items:center;gap:8px}
            @media (max-width: 900px){.bbt-grid{grid-template-columns:1fr}}
        </style>
        <div class="bbt-grid">
            <div class="bbt-card">
                <h4><?php _e('Basics','buyback-toolkit'); ?></h4>
                <p><label><?php _e('Model (optional)','buyback-toolkit'); ?> <br><input type="text" name="bbt[model]" value="<?php echo esc_attr($model); ?>" class="regular-text"></label></p>
                <p><label><?php _e('EAN (optional)','buyback-toolkit'); ?> <br><input type="text" name="bbt[ean]" value="<?php echo esc_attr($ean); ?>" class="regular-text"></label></p>
                <p><label><?php _e('Base price (EUR)','buyback-toolkit'); ?> <br><input type="number" step="0.01" min="0" name="bbt[base]" value="<?php echo esc_attr($base); ?>" class="small-text"></label></p>
                <p class="bbt-inline"><label><input type="checkbox" name="bbt[active]" value="1" <?php checked( $is_active, '1' ); ?>> <?php _e('Purchasing Active? (if unchecked, customers will see an "Unavailable" notice and the Sell button stays disabled)','buyback-toolkit'); ?></label></p>
            </div>
            <div class="bbt-card">
                <h4><?php _e('Condition multipliers','buyback-toolkit'); ?></h4>
                <?php foreach ( $conditions as $key => $label ) : $val = isset($mult[$key]) ? $mult[$key] : ''; ?>
                    <p><label><?php echo esc_html($label); ?> <small>(×)</small><br><input type="number" step="0.01" min="0" name="bbt[mult][<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($val); ?>" class="small-text"></label></p>
                <?php endforeach; ?>
            </div>
            <div class="bbt-card">
                <h4><?php _e('Accessory deductions (applied when customer selects "No")','buyback-toolkit'); ?></h4>
                <?php foreach ( $access as $key => $label ) : $val = isset($deduct[$key]) ? $deduct[$key] : ''; ?>
                    <p><label><?php echo esc_html($label); ?> <small>(€)</small><br><input type="number" step="0.01" min="0" name="bbt[deduct][<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($val); ?>" class="small-text"></label></p>
                <?php endforeach; ?>
            </div>
            <div class="bbt-card">
                <h4><?php _e('Premium 24-h check (optional add-on)','buyback-toolkit'); ?></h4>
                <p class="bbt-inline"><label><input type="checkbox" name="bbt[premium_on]" value="1" <?php checked( $prem_on, '1' ); ?>> <?php _e('Enable Premium 24-h Check for this product','buyback-toolkit'); ?></label></p>
                <p><label><?php _e('Label','buyback-toolkit'); ?> <br><input type="text" name="bbt[premium_label]" value="<?php echo esc_attr( $prem_lbl ?: 'Premium 24-h Check' ); ?>" class="regular-text"></label></p>
                <p><label><?php _e('Description','buyback-toolkit'); ?> <br><textarea name="bbt[premium_desc]" rows="3" class="large-text"><?php echo esc_textarea( $prem_desc ?: __('Faster processing and priority inspection within 24 hours.','buyback-toolkit') ); ?></textarea></label></p>
                <p><label><?php _e('Price adjustment (EUR — can be positive or negative)','buyback-toolkit'); ?> <br><input type="number" step="0.01" name="bbt[premium_adjust]" value="<?php echo esc_attr( $prem_adj !== '' ? $prem_adj : '-10' ); ?>" class="small-text"></label></p>
            </div>
        </div>
        <?php
    }
    /* Order view: Details panel */
    public function metabox_order_details( $post ) {
        $pid     = (int) get_post_meta( $post->ID, '_bb_order_product', true );
        $device  = $pid ? get_the_title( $pid ) : '';
        $cond    = get_post_meta( $post->ID, '_bb_order_condition', true );
        $premium = get_post_meta( $post->ID, '_bb_order_premium', true ) === '1';
        $price   = get_post_meta( $post->ID, '_bb_order_price', true );
        $acc     = json_decode( (string) get_post_meta( $post->ID, '_bb_order_accessories', true ), true );
        if ( ! is_array( $acc ) ) $acc = [];
        $acc_labels = $this->accessory_labels();
        $first   = get_post_meta( $post->ID, '_bb_order_first', true );
        $last    = get_post_meta( $post->ID, '_bb_order_last', true );
        $email   = get_post_meta( $post->ID, '_bb_order_customer_email', true );
        $phone   = get_post_meta( $post->ID, '_bb_order_phone', true );
        $addr    = json_decode( (string) get_post_meta( $post->ID, '_bb_order_address', true ), true );
        $addr    = is_array( $addr ) ? $addr : [];
        $payout  = get_post_meta( $post->ID, '_bb_order_payout', true );
        $iban    = get_post_meta( $post->ID, '_bb_order_bank_iban', true );
        $bic     = get_post_meta( $post->ID, '_bb_order_bank_bic', true );
        $holder  = get_post_meta( $post->ID, '_bb_order_bank_holder', true );
        $ppmail  = get_post_meta( $post->ID, '_bb_order_paypal_email', true );
        $wc_id   = (int) get_post_meta( $post->ID, '_bb_wc_order_id', true );
        $conds = $this->condition_labels();
        ?>
        <div class="bbt-meta">
            <table class="widefat striped"><tbody>
                <tr><th style="width:200px"><?php _e('Device','buyback-toolkit'); ?></th><td><?php echo esc_html( $device ?: '-' ); ?></td></tr>
                <tr><th><?php _e('Condition','buyback-toolkit'); ?></th><td><?php echo esc_html( $conds[ $cond ] ?? $cond ); ?><?php echo $premium ? ' · ' . esc_html__( 'Premium 24-h Check', 'buyback-toolkit' ) : ''; ?></td></tr>
                <tr><th><?php _e('Offered price','buyback-toolkit'); ?></th><td><strong>€<?php echo number_format_i18n( (float) $price, 2 ); ?></strong></td></tr>
                <tr><th><?php _e('Accessories','buyback-toolkit'); ?></th><td>
                    <?php
                        if ( $acc ) {
                            $out = [];
                            foreach ( $acc as $k => $v ) { $out[] = ( $v ? '✔ ' : '✖ ' ) . esc_html( $acc_labels[ $k ] ?? $k ); }
                            echo implode( ' &nbsp;&nbsp; ', $out );
                        } else { echo '—'; }
                    ?>
                </td></tr>
                <!-- Always show customer details -->
                <tr><th colspan="2"><h3><?php _e('Customer Details', 'buyback-toolkit'); ?></h3></th></tr>
                <tr><th><?php _e('Customer','buyback-toolkit'); ?></th><td><?php echo esc_html( trim( $first . ' ' . $last ) ); ?> &middot; <a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a> <?php echo $phone ? ' &middot; ' . esc_html( $phone ) : ''; ?></td></tr>
                <tr><th><?php _e('Address','buyback-toolkit'); ?></th><td>
                    <?php $addr_line = trim( ($addr['line1'] ?? '') . ( ! empty($addr['line2']) ? "
".$addr['line2'] : '' ) . "
" . ($addr['city'] ?? '') . ', ' . ($addr['state'] ?? '') . ' ' . ($addr['postcode'] ?? '') ); echo nl2br( esc_html( $addr_line ) ); ?>
                </td></tr>
                <tr><th><?php _e('Payout method','buyback-toolkit'); ?></th><td>
                    <?php if ( $payout === 'bank' ) : ?>
                        <?php _e('Bank transfer','buyback-toolkit'); ?> — <strong><?php echo esc_html( $holder ); ?></strong><br>
                        <small class="mono">IBAN: <?php echo esc_html( $iban ); ?><?php echo $bic ? ' &middot; BIC: ' . esc_html( $bic ) : ''; ?></small>
                    <?php elseif ( $payout === 'paypal' ) : ?>
                        <?php _e('PayPal','buyback-toolkit'); ?> — <a href="mailto:<?php echo esc_attr( $ppmail ); ?>"><?php echo esc_html( $ppmail ); ?></a>
                    <?php else : ?>—<?php endif; ?>
                </td></tr>
                <tr><th><?php _e('WooCommerce order','buyback-toolkit'); ?></th><td>
                    <?php if ( $wc_id ) : ?><a href="<?php echo esc_url( admin_url( 'post.php?post=' . $wc_id . '&action=edit' ) ); ?>">#<?php echo (int) $wc_id; ?></a><?php else : ?>—<?php endif; ?>
                </td></tr>
            </tbody></table>
        </div>
        <?php
    }
    /* Order view: Status radio with enhanced reevaluation options */
    public function metabox_order_status( $post ) {
        $map = $this->status_labels();
        $current = $post->post_status;
        $suggest = get_post_meta( $post->ID, '_bb_price_suggested', true );
        $reeval_image_id = get_post_meta( $post->ID, '_bb_reevaluation_image_id', true );
        $reeval_image = $reeval_image_id ? wp_get_attachment_url($reeval_image_id) : '';
        wp_nonce_field( 'bbt_order_save_' . $post->ID, 'bbt_order_nonce' );
        ?>
        <p><strong><?php _e('Set status','buyback-toolkit'); ?>:</strong></p>
        <div>
            <?php foreach ( $map as $slug => $label ) : ?>
                <p><label><input type="radio" name="bbt_order_status" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $current, $slug ); ?>> <?php echo esc_html( $label ); ?></label></p>
            <?php endforeach; ?>
        </div>
        <hr>
        <!-- Editable Price Field -->
        <div id="bbt-price-reevaluation" style="<?php echo $current !== self::ST_PRICE_SUGGESTED ? 'display:none;' : ''; ?>">
            <p><label><?php _e('Suggested price (€) for "New price suggestion"','buyback-toolkit'); ?><br>
                <input type="number" step="0.01" name="bbt_price_suggested" value="<?php echo esc_attr( $suggest ); ?>" class="widefat">
            </label></p>
            <!-- Condition Options for Reevaluation -->
            <p><strong><?php _e('Reevaluation Conditions','buyback-toolkit'); ?></strong></p>
            <?php 
            $conditions = $this->condition_labels();
            $current_condition = get_post_meta( $post->ID, '_bb_order_condition', true );
            foreach ( $conditions as $key => $label ) : ?>
                <p><label><input type="radio" name="bbt_reeval_condition" value="<?php echo esc_attr($key); ?>" 
                    <?php checked( $current_condition, $key ); ?>> <?php echo esc_html( $label ); ?></label></p>
            <?php endforeach; ?>
            <!-- Image Upload for Reevaluation -->
            <p><strong><?php _e('Reevaluation Image','buyback-toolkit'); ?></strong></p>
            <div class="bbt-image-upload">
                <input type="hidden" name="bbt_reevaluation_image_id" id="bbt_reevaluation_image_id" value="<?php echo esc_attr($reeval_image_id); ?>">
                <input type="button" class="button bbt-upload-image" value="<?php esc_attr_e('Upload Image', 'buyback-toolkit'); ?>">
                <div class="bbt-image-preview">
                    <?php if ($reeval_image) : ?>
                        <img src="<?php echo esc_url($reeval_image); ?>" style="max-width: 100px; height: auto;">
                    <?php endif; ?>
                </div>
            </div>
            <!-- Additional Notice Field -->
            <p><label><?php _e('Additional notice to customer','buyback-toolkit'); ?><br>
                <textarea name="bbt_reeval_notice" class="widefat" rows="3"><?php echo esc_textarea(get_post_meta($post->ID, '_bb_reeval_notice', true)); ?></textarea>
            </label></p>
        </div>
        <script>
        jQuery(document).ready(function($) {
            // Show/hide reevaluation fields based on status
            $('input[name="bbt_order_status"]').change(function() {
                if ($(this).val() === 'bbt-price-suggested') {
                    $('#bbt-price-reevaluation').show();
                } else {
                    $('#bbt-price-reevaluation').hide();
                }
            });
            // Image upload functionality
            $('.bbt-upload-image').click(function(e) {
                e.preventDefault();
                var frame = wp.media({
                    title: 'Select Reevaluation Image',
                    button: { text: 'Use this image' },
                    multiple: false
                });
                frame.on('select', function() {
                    var attachment = frame.state().get('selection').first().toJSON();
                    $('#bbt_reevaluation_image_id').val(attachment.id);
                    $('.bbt-image-preview').html('<img src="' + attachment.url + '" style="max-width: 100px; height: auto;">');
                });
                frame.open();
            });
        });
        </script>
        <p class="description"><?php _e('Choose a status and click "Update" to save. Customers are notified automatically.', 'buyback-toolkit'); ?></p>
        <?php
    }
    /* Save handlers (Item + Status radio) */
    public function save_item_meta( $post_id ) {
        if ( get_post_type( $post_id ) !== self::CPT_ITEM ) return;
        if ( ! isset( $_POST['bbt_nonce'] ) || ! wp_verify_nonce( $_POST['bbt_nonce'], 'bbt_save_' . $post_id ) ) return;
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        $in = isset($_POST['bbt']) ? (array) $_POST['bbt'] : [];
        update_post_meta( $post_id, '_bb_model', sanitize_text_field( $in['model'] ?? '' ) );
        update_post_meta( $post_id, '_bb_ean', sanitize_text_field( $in['ean'] ?? '' ) );
        update_post_meta( $post_id, '_bb_base_price', $this->num( $in['base'] ?? 0 ) );
        update_post_meta( $post_id, '_bb_is_active', ! empty( $in['active'] ) ? '1' : '0' );
        $mult = array_map( [ $this, 'num' ], (array) ( $in['mult'] ?? [] ) );
        $ded  = array_map( [ $this, 'num' ], (array) ( $in['deduct'] ?? [] ) );
        update_post_meta( $post_id, '_bb_multipliers', $mult );
        update_post_meta( $post_id, '_bb_deductions', $ded );
        update_post_meta( $post_id, '_bb_premium_enabled', ! empty( $in['premium_on'] ) ? '1' : '0' );
        update_post_meta( $post_id, '_bb_premium_label', sanitize_text_field( $in['premium_label'] ?? '' ) );
        update_post_meta( $post_id, '_bb_premium_desc', wp_kses_post( $in['premium_desc'] ?? '' ) );
        update_post_meta( $post_id, '_bb_premium_adjust', $this->num( $in['premium_adjust'] ?? 0 ) );
    }
    public function save_order_admin( $post_id ) {
        if ( get_post_type( $post_id ) !== self::CPT_ORDER ) return;
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        if ( isset( $_POST['bbt_price_suggested'] ) ) {
            update_post_meta( $post_id, '_bb_price_suggested', $this->num( $_POST['bbt_price_suggested'] ) );
        }
        // Save reevaluation data
        if (isset($_POST['bbt_reeval_condition'])) {
            update_post_meta($post_id, '_bb_reeval_condition', sanitize_key($_POST['bbt_reeval_condition']));
        }
        if (isset($_POST['bbt_reevaluation_image_id'])) {
            update_post_meta($post_id, '_bb_reevaluation_image_id', (int)$_POST['bbt_reevaluation_image_id']);
        }
        if (isset($_POST['bbt_reeval_notice'])) {
            update_post_meta($post_id, '_bb_reeval_notice', sanitize_textarea_field($_POST['bbt_reeval_notice']));
        }
        if ( ! isset( $_POST['bbt_order_nonce'] ) || ! wp_verify_nonce( $_POST['bbt_order_nonce'], 'bbt_order_save_' . $post_id ) ) return;
        if ( empty( $_POST['bbt_order_status'] ) ) return;
        $new_status = sanitize_key( $_POST['bbt_order_status'] );
        $allowed    = array_keys( $this->status_labels() );
        if ( ! in_array( $new_status, $allowed, true ) ) return;
        $post = get_post( $post_id );
        if ( $post && $post->post_status !== $new_status ) {
            // Only update; transition_post_status hook will handle WC sync + email
            wp_update_post( [ 'ID' => $post_id, 'post_status' => $new_status ] );
        }
    }
    /*-------------------------------------*
     * Inline list "Set status" (AJAX)
     *-------------------------------------*/
    public function ajax_set_status() {
        if ( ! current_user_can( 'edit_posts' ) ) { wp_send_json( [ 'ok' => false, 'error' => __( 'Permission denied', 'buyback-toolkit' ) ] ); }
        check_ajax_referer( 'bbt_status_nonce' );
        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $status  = sanitize_key( $_POST['status'] ?? '' );
        $allowed = array_keys( $this->status_labels() );
        if ( ! $post_id || get_post_type( $post_id ) !== self::CPT_ORDER ) {
            wp_send_json( [ 'ok' => false, 'error' => __( 'Invalid order', 'buyback-toolkit' ) ] );
        }
        if ( ! in_array( $status, $allowed, true ) ) {
            wp_send_json( [ 'ok' => false, 'error' => __( 'Invalid status', 'buyback-toolkit' ) ] );
        }
        if ( $status === self::ST_PRICE_SUGGESTED && isset($_POST['suggest']) ) {
            update_post_meta( $post_id, '_bb_price_suggested', $this->num( $_POST['suggest'] ) );
        }
        $cur = get_post_status( $post_id );
        if ( $cur !== $status ) {
            wp_update_post( [ 'ID' => $post_id, 'post_status' => $status ] ); // transition hook will fire
        }
        $badge = $this->badge_html( $post_id, $status );
        wp_send_json( [ 'ok' => true, 'badge_html' => $badge ] );
    }
    private function badge_html( $post_id, $status = '' ) {
        $st  = $status ?: get_post_status( $post_id );
        // Map legacy 'publish' (old orders) to Pending for display
        if ( $st === 'publish' ) { $st = self::ST_PENDING; }
        $map = $this->status_labels();
        $label = $map[ $st ] ?? $st;
        $cls = 'pending';
        if ( $st === self::ST_UNDER_REVIEW ) $cls = 'under-review';
        elseif ( $st === self::ST_COMPLETED_PAID ) $cls = 'completed';
        elseif ( $st === self::ST_PRICE_SUGGESTED ) $cls = 'price-suggested';
        elseif ( $st === self::ST_RETURN ) $cls = 'return';
        return '<span class="bbt-badge ' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</span>';
    }
    /*-------------------------------------*
     * WooCommerce helpers
     *-------------------------------------*/
    public function maybe_setup_wc() {
        if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Product_Simple' ) ) return;
        $pid = (int) get_option( self::OPT_WC_PRODUCT_ID );
        if ( $pid && get_post_status( $pid ) ) return;
        $product = new WC_Product_Simple();
        $product->set_name( __( 'Buyback Mail-in', 'buyback-toolkit' ) );
        $product->set_status( 'private' );
        $product->set_catalog_visibility( 'hidden' );
        $product->set_regular_price( 0 );
        $product->set_price( 0 );
        $product->set_tax_status( 'none' );
        $product->set_sold_individually( true );
        $product->set_virtual( false ); // must be shippable for labels
        $product->set_manage_stock( false );
        $product->set_weight( '0.1' );
        $product->save();
        update_option( self::OPT_WC_PRODUCT_ID, $product->get_id() );
    }
    public function shipstation_statuses( $statuses ) {
        if ( ! is_array( $statuses ) ) $statuses = [];
        $statuses[] = 'on-hold';
        $statuses[] = 'processing';
        $statuses[] = 'completed';
        return array_values( array_unique( $statuses ) );
    }
    private function wc_create_buyback_order( $cpt_order_id, $payload ) {
        if ( ! function_exists( 'wc_create_order' ) ) return 0;
        $billing = [
            'first_name' => $payload['first'] ?? '',
            'last_name'  => $payload['last'] ?? '',
            'email'      => $payload['email'] ?? '',
            'phone'      => $payload['phone'] ?? '',
            'address_1'  => $payload['address']['line1'] ?? '',
            'address_2'  => $payload['address']['line2'] ?? '',
            'city'       => $payload['address']['city'] ?? '',
            'state'      => $payload['address']['state'] ?? '',
            'postcode'   => $payload['address']['postcode'] ?? '',
            'country'    => $payload['address']['country'] ?? ( function_exists('WC') ? WC()->countries->get_base_country() : '' ),
        ];
        $shipping = $billing;
        $order = wc_create_order( [ 'status' => 'on-hold' ] );
        $order->set_created_via( 'buyback_toolkit' );
        $order->set_customer_note( sprintf( 'Buyback CPT Order #%d', $cpt_order_id ) );
        $order->set_address( $billing, 'billing' );
        $order->set_address( $shipping, 'shipping' );
        $prod_id = (int) get_option( self::OPT_WC_PRODUCT_ID );
        if ( $prod_id && ( $product = wc_get_product( $prod_id ) ) ) {
            $order->add_product( $product, 1 );
        } else {
            $item = new WC_Order_Item_Product();
            $item->set_name( __( 'Buyback Mail-in', 'buyback-toolkit' ) );
            $item->set_quantity( 1 );
            $order->add_item( $item );
        }
        $ship = new WC_Order_Item_Shipping();
        $ship->set_method_title( __( 'Prepaid Return Label', 'buyback-toolkit' ) );
        $ship->set_total( 0 );
        $order->add_item( $ship );
        // Meta for downstream integrations
        $order->update_meta_data( '_bbt_cpt_order_id', $cpt_order_id );
        $order->update_meta_data( '_bbt_device_post', (int) ( $payload['product_id'] ?? 0 ) );
        $order->update_meta_data( '_bbt_condition', sanitize_key( $payload['condition'] ?? '' ) );
        $order->update_meta_data( '_bbt_accessories', wp_json_encode( $payload['accessories'] ?? [] ) );
        $order->update_meta_data( '_bbt_premium', ! empty( $payload['premium'] ) ? '1' : '0' );
        $order->update_meta_data( '_bbt_offer_price', $this->num( $payload['price'] ?? 0 ) );
        $order->update_meta_data( '_bbt_payout_method', sanitize_text_field( $payload['payout'] ?? '' ) );
        if ( ( $payload['payout'] ?? '' ) === 'bank' ) {
            $order->update_meta_data( '_bbt_bank_holder', sanitize_text_field( $payload['bank']['holder'] ?? '' ) );
            $order->update_meta_data( '_bbt_bank_iban', sanitize_text_field( $payload['bank']['iban'] ?? '' ) );
            $order->update_meta_data( '_bbt_bank_bic', sanitize_text_field( $payload['bank']['bic'] ?? '' ) );
        } else {
            $order->update_meta_data( '_bbt_paypal_email', sanitize_email( $payload['paypal']['email'] ?? '' ) );
        }
        $order->calculate_totals();
        $order->save();
        return (int) $order->get_id();
    }
    private function maybe_sync_wc_status( $cpt_order_id, $new_status ) {
        $wc_id = (int) get_post_meta( $cpt_order_id, '_bb_wc_order_id', true );
        if ( ! $wc_id || ! class_exists( 'WC_Order' ) ) return;
        $order = wc_get_order( $wc_id ); if ( ! $order ) return;
        switch ( $new_status ) {
            case self::ST_PENDING:
                $order->set_status( 'on-hold' );
                $order->add_order_note( __( 'Buyback status: Pending', 'buyback-toolkit' ) );
                break;
            case self::ST_UNDER_REVIEW:
                $order->set_status( 'processing' );
                $order->add_order_note( __( 'Buyback status: Under review (device received).', 'buyback-toolkit' ) );
                break;
            case self::ST_COMPLETED_PAID:
                $order->set_status( 'completed' );
                $order->add_order_note( __( 'Buyback completed & paid.', 'buyback-toolkit' ) );
                break;
            case self::ST_PRICE_SUGGESTED:
                $order->set_status( 'on-hold' );
                $sug = get_post_meta( $cpt_order_id, '_bb_price_suggested', true );
                $msg = $sug ? sprintf( __( 'New price suggested: €%s', 'buyback-toolkit' ), number_format_i18n( (float)$sug, 2 ) ) : __( 'New price suggested.', 'buyback-toolkit' );
                $order->add_order_note( 'Buyback: ' . $msg );
                break;
            case self::ST_RETURN:
                $order->set_status( 'on-hold' );
                $order->add_order_note( __( 'Buyback marked as Return (send back to customer).', 'buyback-toolkit' ) );
                break;
        }
        $order->save();
    }
    /*-------------------------------------*
     * Front-end form (auto) — includes visual condition highlight
     *-------------------------------------*/
    public function render_single_item_content( $content ) {
        if ( is_singular( self::CPT_ITEM ) && in_the_loop() && is_main_query() ) {
            global $post; if ( ! $post ) return $content;
            
            // Get the buyback form
            $form = $this->render_form( $post->ID );
            
            // Return the content (product description) first, then the form
            if ( $form && false === strpos( $content, 'bbt-wrap' ) ) { 
                return $content . $form; 
            }
        }
        return $content;
    }
    
    public function shortcode_buyback_form( $atts = [] ) {
        $atts = shortcode_atts( [ 'id' => 0 ], $atts );
        $post_id = (int) $atts['id'];
        if ( ! $post_id ) return '';
        return $this->render_form( $post_id );
    }
    
    public function shortcode_buyback_cart( $atts = [] ) {
        return $this->render_cart();
    }
    
    private function render_form( $post_id ) {
        $post = get_post( $post_id ); if ( ! $post || $post->post_type !== self::CPT_ITEM ) return '';
        $img  = get_the_post_thumbnail( $post_id, 'large', [ 'class' => 'bbt-img' ] );
        $model     = get_post_meta( $post_id, '_bb_model', true );
        $ean       = get_post_meta( $post_id, '_bb_ean', true );
        $base      = (float) get_post_meta( $post->ID, '_bb_base_price', true );
        $is_active = get_post_meta( $post_id, '_bb_is_active', true ) === '1';
        $mult      = (array) get_post_meta( $post_id, '_bb_multipliers', true );
        $deduct    = (array) get_post_meta( $post_id, '_bb_deductions', true );
        $prem_on   = get_post_meta( $post_id, '_bb_premium_enabled', true ) === '1';
        $prem_lbl  = get_post_meta( $post_id, '_bb_premium_label', true ) ?: 'Premium 24-h Check';
        $prem_desc = get_post_meta( $post_id, '_bb_premium_desc', true ) ?: __( 'Faster processing and priority inspection within 24 hours.', 'buyback-toolkit' );
        $prem_adj  = (float) get_post_meta( $post_id, '_bb_premium_adjust', true );
        $conditions = $this->condition_labels();
        $access     = $this->accessory_labels();
        // Add battery health notice
        $access['battery_ok'] = __('Battery OK (>85% health)', 'buyback-toolkit');
        $terms_url = function(){
            $pages = get_pages([ 'meta_key'=>'_wp_page_template', 'meta_value'=>'default' ]);
            foreach( $pages as $p ){
                $slug = sanitize_title( $p->post_name );
                if ( in_array( $slug, ['terms','agb','terms-and-conditions'] , true ) ) return get_permalink( $p->ID );
            }
            return home_url( '/' );
        };
        $config = [
            'postId'     => $post_id,
            'base'       => (float) $base,
            'isActive'   => $is_active,
            'multipliers'=> $mult,
            'deductions' => $deduct,
            'premium'    => [ 'enabled' => $prem_on, 'label' => $prem_lbl, 'desc' => $prem_desc, 'adjust' => $prem_adj ],
            'i18n'       => [ 'yes' => __( 'Yes', 'buyback-toolkit' ), 'no' => __( 'No', 'buyback-toolkit' ) ],
            'rest'       => [ 'url' => esc_url_raw( rest_url( self::NS ) ), 'nonce' => wp_create_nonce( 'wp_rest' ) ],
        ];
        ob_start(); ?>
        <div class="bbt-wrap" data-config='<?php echo wp_json_encode( $config ); ?>'>
            <style>
                .bbt-wrap{margin-top:14px;border:1px solid #e5e7eb;border-radius:14px;padding:18px;background:#fff}
                .bbt-flex{display:flex;gap:16px;align-items:flex-start}
                .bbt-left{flex:2}.bbt-right{flex:1;position:relative;z-index:20}
                .bbt-card{border:1px solid #e5e7eb;border-radius:12px;padding:12px;background:#fff}
                .bbt-h3{margin:.2em 0 .6em}
                .bbt-conditions{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}
                .bbt-conditions input{display:none}
                .bbt-conditions label{display:block;border:1px solid #e5e7eb;border-radius:10px;padding:10px;cursor:pointer;transition:background .15s ease,border-color .15s ease,box-shadow .15s ease,transform .15s ease}
                .bbt-conditions label.selected{border-color:var(--bbt-accent,#0b6bff);background:var(--bbt-accent-bg,#eef2ff);box-shadow:0 0 0 2px var(--bbt-accent-outline,rgba(11,107,255,.15)) inset;transform:translateY(-1px)}
                .bbt-conditions label.selected strong{color:var(--bbt-accent,#0b6bff)}
                .bbt-conditions label.cond-new{--bbt-accent:#16a34a;--bbt-accent-bg:rgba(22,163,74,.08);--bbt-accent-outline:rgba(22,163,74,.20)}
                .bbt-conditions label.cond-like_new{--bbt-accent:#22c55e;--bbt-accent-bg:rgba(34,197,94,.10);--bbt-accent-outline:rgba(34,197,94,.22)}
                .bbt-conditions label.cond-excellent{--bbt-accent:#10b981;--bbt-accent-bg:rgba(16,185,129,.10);--bbt-accent-outline:rgba(16,185,129,.22)}
                .bbt-conditions label.cond-very_good{--bbt-accent:#84cc16;--bbt-accent-bg:rgba(132,204,22,.10);--bbt-accent-outline:rgba(132,204,22,.22)}
                .bbt-conditions label.cond-good{--bbt-accent:#f59e0b;--bbt-accent-bg:rgba(245,158,11,.10);--bbt-accent-outline:rgba(245,158,11,.22)}
                .bbt-conditions label.cond-heavily_used{--bbt-accent:#f97316;--bbt-accent-bg:rgba(249,115,22,.10);--bbt-accent-outline:rgba(249,115,22,.22)}
                .bbt-conditions label.cond-defective{--bbt-accent:#ef4444;--bbt-accent-bg:rgba(239,68,68,.10);--bbt-accent-outline:rgba(239,68,68,.22)}
                .bbt-desc{color:#6b7280;font-size:13px;margin:.2em 0 0}
                .bbt-toggle{display:flex;gap:8px;flex-wrap:wrap}
                .bbt-toggle button{min-width:48px;min-height:40px;border:1px solid #e5e7eb;background:#fff;border-radius:10px;cursor:pointer}
                .bbt-toggle button.active{background:#0b6bff;color:#fff;border-color:transparent;box-shadow:0 8px 18px rgba(11,107,255,.2)}
                .bbt-summary{position:sticky;top:12px}
                .bbt-summary .price{font-size:32px;line-height:1.1}
                .bbt-list{list-style:none;margin:0;padding:0}
                .bbt-list li{display:flex;align-items:center;gap:8px;margin:6px 0}
                .bbt-ok{color:#16a34a}.bbt-no{color:#991b1b}
                .bbt-btn{display:inline-flex;align-items:center;gap:8px;padding:12px 16px;border-radius:12px;border:1px solid #e5e7eb;background:#0b6bff;color:#fff;font-weight:700;cursor:not-allowed;opacity:.6}
                .bbt-btn.enabled{cursor:pointer;opacity:1}
                .bbt-form-row{margin:8px 0}
                .bbt-form-row input, .bbt-form-row textarea, .bbt-form-row select{width:100%;padding:12px 14px;border:1px solid #e5e7eb;border-radius:10px;background:#fff}
                .bbt-note{color:#6b7280;font-size:13px}
                .bbt-img{border-radius:12px;pointer-events:none;max-width:100%;height:auto}
                .bbt-unavailable{background:#f8fafc;border-color:#cbd5e1}
                .bbt-grid2{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}
                .bbt-pay{display:flex;gap:10px;flex-wrap:wrap}
                .bbt-pay .bbt-pay-opt{display:flex;align-items:center;gap:8px;border:1px solid #e5e7eb;border-radius:10px;padding:8px 12px;cursor:pointer}
                .bbt-paybox{margin-top:8px}
                /* Popup styles */
                .bbt-popup {
                    position: fixed;
                    z-index: 10000;
                    left: 0;
                    top: 0;
                    width: 100%;
                    height: 100%;
                    overflow: auto;
                    background-color: rgba(0,0,0,0.4);
                }
                .bbt-popup-content {
                    background-color: #fefefe;
                    margin: 15% auto;
                    padding: 20px;
                    border: 1px solid #888;
                    width: 80%;
                    max-width: 600px;
                    border-radius: 8px;
                    position: relative;
                }
                .bbt-close {
                    color: #aaa;
                    float: right;
                    font-size: 28px;
                    font-weight: bold;
                    cursor: pointer;
                }
                .bbt-help-trigger {
                    display: inline-block;
                    width: 16px;
                    height: 16px;
                    line-height: 16px;
                    text-align: center;
                    border-radius: 50%;
                    background: #2271b1;
                    color: white;
                    font-size: 12px;
                    margin-left: 5px;
                    cursor: pointer;
                }
                /* Mobile optimization */
                @media (max-width: 900px){ 
                    .bbt-flex{flex-direction:column} 
                    .bbt-left,.bbt-right{width:100%;flex:1 1 auto} 
                    .bbt-conditions{grid-template-columns:1fr} 
                    .bbt-summary .price{font-size:28px} 
                    .bbt-grid2{grid-template-columns:1fr} 
                    .bbt-img{max-height:300px;width:auto;margin:0 auto;display:block}
                    .bbt-form-row input, .bbt-form-row textarea, .bbt-form-row select{font-size:16px;} /* Prevent zoom on iOS */
                }
                @media (max-width: 480px){
                    .bbt-wrap{padding:12px;}
                    .bbt-card{padding:10px;}
                    .bbt-h3{font-size:18px;}
                    .bbt-summary .price{font-size:24px;}
                    .bbt-btn{padding:10px 14px;font-size:16px;}
                }
            </style>
            <div class="bbt-flex">
                <div class="bbt-left">
                    <div class="bbt-card" style="margin-bottom:10px">
                        <div style="display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap">
                            <div style="flex:1;min-width:240px;text-align:center"><?php echo $img ?: ''; ?></div>
                            <div style="flex:2;min-width:260px">
                                <p class="bbt-note">
                                    <?php if ( $model ) : ?><strong><?php _e('Model','buyback-toolkit'); ?>:</strong> <?php echo esc_html($model); ?>&nbsp;&nbsp;<?php endif; ?>
                                    <?php if ( $ean )   : ?><strong><?php _e('EAN','buyback-toolkit'); ?>:</strong> <?php echo esc_html($ean); ?><?php endif; ?>
                                </p>
                                <h3 class="bbt-h3"><?php esc_html_e('Choose condition','buyback-toolkit'); ?></h3>
                                <div class="bbt-conditions">
                                    <?php foreach ( $this->condition_labels() as $key => $label ) : $desc = $this->condition_description($key); ?>
                                        <input type="radio" id="cond_<?php echo esc_attr($key); ?>" name="bbt_cond" value="<?php echo esc_attr($key); ?>">
                                        <label for="cond_<?php echo esc_attr($key); ?>">
                                            <strong><?php echo esc_html($label); ?></strong>
                                            <div class="bbt-desc"><?php echo esc_html($desc); ?></div>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div id="bbt-accessories-section">
                                    <h3 class="bbt-h3" style="margin-top:16px"><?php esc_html_e('Accessories & Questions','buyback-toolkit'); ?></h3>
                                    <?php foreach ( $access as $key => $label ) : 
                                        $help_trigger = '';
                                        if ($key === 'battery_ok') {
                                            $help_trigger = '<span class="bbt-help-trigger" data-popup="battery">?</span>';
                                        } elseif ($key === 'apple_id_removed') {
                                            $help_trigger = '<span class="bbt-help-trigger" data-popup="appleid">?</span>';
                                        }
                                        ?>
                                        <div class="bbt-form-row" <?php echo ($key === 'premium_check') ? 'data-always-show="true"' : ''; ?>>
                                            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
                                                <label><?php echo esc_html($label); ?> <?php echo $help_trigger; ?></label>
                                                <div class="bbt-toggle" data-key="<?php echo esc_attr($key); ?>">
                                                    <button type="button" data-val="yes"><?php _e('Yes','buyback-toolkit'); ?></button>
                                                    <button type="button" data-val="no"><?php _e('No','buyback-toolkit'); ?></button>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php if ( $prem_on ) : ?>
                                    <div class="bbt-form-row" data-always-show="true">
                                        <div class="bbt-card" style="background:#f8fafc">
                                            <div style="display:flex;align-items:flex-start;gap:12px;justify-content:space-between;flex-wrap:wrap">
                                                <div>
                                                    <strong><?php echo esc_html( $prem_lbl ); ?></strong>
                                                    <p class="bbt-note" style="margin:.25em 0 0"><?php echo esc_html( $prem_desc ); ?></p>
                                                </div>
                                                <div class="bbt-toggle" data-key="premium_check">
                                                    <button type="button" data-val="yes"><?php _e('Yes','buyback-toolkit'); ?></button>
                                                    <button type="button" data-val="no"><?php _e('No','buyback-toolkit'); ?></button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <?php if ( ! $is_active ) : ?>
                                    <div class="bbt-card bbt-unavailable" style="margin-top:10px;">
                                        <p class="bbt-unavailable-title"><strong><?php _e('Currently not buying — please check back later','buyback-toolkit'); ?></strong></p>
                                        <p class="bbt-note"><?php _e('You can preview pricing below, but checkout is disabled until this device is available again.','buyback-toolkit'); ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="bbt-right">
                    <div class="bbt-card bbt-summary">
                        <h3 class="bbt-h3"><?php esc_html_e('Summary','buyback-toolkit'); ?></h3>
                        <ul class="bbt-list bbt-choices"></ul>
                        <p class="price">€<span class="bbt-price">0.00</span></p>
                        <button class="bbt-btn" id="bbt-add-to-cart" <?php echo $is_active ? '' : 'disabled'; ?>><?php _e('Add to Cart','buyback-toolkit'); ?></button>
                        <button class="bbt-btn" id="bbt-sell" <?php echo $is_active ? '' : 'disabled'; ?>><?php _e('Sell now','buyback-toolkit'); ?></button>
                        <!-- Popup HTML -->
                        <div id="bbt-battery-popup" class="bbt-popup" style="display:none;">
                            <div class="bbt-popup-content">
                                <span class="bbt-close">&times;</span>
                                <h3><?php _e('How to Check Battery Health', 'buyback-toolkit'); ?></h3>
                                <p><?php _e('To check your battery health:', 'buyback-toolkit'); ?></p>
                                <ol>
                                    <li><?php _e('Go to Settings > Battery', 'buyback-toolkit'); ?></li>
                                    <li><?php _e('Tap on Battery Health', 'buyback-toolkit'); ?></li>
                                    <li><?php _e('Check the Maximum Capacity percentage', 'buyback-toolkit'); ?></li>
                                </ol>
                                <p><?php _e('If it\'s above 85%, your battery is considered OK.', 'buyback-toolkit'); ?></p>
                            </div>
                        </div>
                        <div id="bbt-appleid-popup" class="bbt-popup" style="display:none;">
                            <div class="bbt-popup-content">
                                <span class="bbt-close">&times;</span>
                                <h3><?php _e('How to Remove Apple ID', 'buyback-toolkit'); ?></h3>
                                <p><?php _e('To remove your Apple ID:', 'buyback-toolkit'); ?></p>
                                <ol>
                                    <li><?php _e('Go to Settings > [Your Name]', 'buyback-toolkit'); ?></li>
                                    <li><?php _e('Scroll down and tap Sign Out', 'buyback-toolkit'); ?></li>
                                    <li><?php _e('Enter your Apple ID password and tap Turn Off', 'buyback-toolkit'); ?></li>
                                    <li><?php _e('Choose which data to keep on your device', 'buyback-toolkit'); ?></li>
                                    <li><?php _e('Tap Sign Out again to confirm', 'buyback-toolkit'); ?></li>
                                </ol>
                            </div>
                        </div>
                        <div id="bbt-checkout" style="display:none;margin-top:10px">
                            <h4 class="bbt-h3"><?php _e('Customer details','buyback-toolkit'); ?></h4>
                            <div class="bbt-grid2">
                                <div class="bbt-form-row"><label><?php _e('First name','buyback-toolkit'); ?><br><input type="text" id="bbt_first"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Last name','buyback-toolkit'); ?><br><input type="text" id="bbt_last"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Email','buyback-toolkit'); ?><br><input type="email" id="bbt_email"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Phone','buyback-toolkit'); ?><br><input type="tel" id="bbt_phone"></label></div>
                                <div class="bbt-form-row" style="grid-column:1/-1"><label><?php _e('Street address','buyback-toolkit'); ?><br><input type="text" id="bbt_addr1" placeholder="<?php echo esc_attr__('Address','buyback-toolkit'); ?>"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Apartment, suite, etc. (optional)','buyback-toolkit'); ?><br><input type="text" id="bbt_addr2"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Town / City','buyback-toolkit'); ?><br><input type="text" id="bbt_city"></label></div>
                                <div class="bbt-form-row"><label><?php _e('State / County','buyback-toolkit'); ?><br><input type="text" id="bbt_state"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Postcode / ZIP','buyback-toolkit'); ?><br><input type="text" id="bbt_postcode"></label></div>
                            </div>
                            <div class="bbt-form-row">
                                <label class="bbt-inline">
                                    <input type="checkbox" id="bbt_create_account"> 
                                    <?php _e('Create an account (optional)', 'buyback-toolkit'); ?>
                                </label>
                                <div id="bbt-account-fields" style="display:none;margin-top:10px">
                                    <div class="bbt-form-row"><label><?php _e('Password','buyback-toolkit'); ?><br><input type="password" id="bbt_password"></label></div>
                                    <div class="bbt-form-row"><label><?php _e('Confirm Password','buyback-toolkit'); ?><br><input type="password" id="bbt_password_confirm"></label></div>
                                </div>
                            </div>
                            <h4 class="bbt-h3" style="margin-top:12px"><?php _e('Payout method','buyback-toolkit'); ?></h4>
                            <div class="bbt-pay">
                                <label class="bbt-pay-opt"><input type="radio" name="bbt_pay" value="bank" checked> <?php _e('Bank transfer','buyback-toolkit'); ?></label>
                                <label class="bbt-pay-opt"><input type="radio" name="bbt_pay" value="paypal"> <?php _e('PayPal','buyback-toolkit'); ?></label>
                            </div>
                            <div id="bbt-bank" class="bbt-card bbt-paybox">
                                <div class="bbt-grid2">
                                    <div class="bbt-form-row"><label><?php _e('Account holder','buyback-toolkit'); ?><br><input type="text" id="bbt_bank_holder"></label></div>
                                    <div class="bbt-form-row"><label><?php _e('IBAN / Account No.','buyback-toolkit'); ?><br><input type="text" id="bbt_bank_iban"></label></div>
                                    <div class="bbt-form-row"><label><?php _e('BIC / Routing No.','buyback-toolkit'); ?><br><input type="text" id="bbt_bank_bic"></label></div>
                                </div>
                            </div>
                            <div id="bbt-paypal" class="bbt-card bbt-paybox" style="display:none">
                                <div class="bbt-form-row"><label><?php _e('PayPal email','buyback-toolkit'); ?><br><input type="email" id="bbt_paypal_email" placeholder="you@paypal.com"></label></div>
                            </div>
                            <div class="bbt-form-row">
                                <label class="bbt-inline"><input type="checkbox" id="bbt_terms"> <?php printf( __( 'I have read and agree to the website <a href="https://www.asigame.net/refund_returns/" target="_blank" rel="noopener">terms and conditions</a>', 'buyback-toolkit' ), esc_url( $terms_url() ) ); ?></label>
                            </div>
                            <div class="bbt-form-row"><button class="bbt-btn enabled" id="bbt-confirm"><?php _e('Confirm order','buyback-toolkit'); ?></button></div>
                            <div class="bbt-note" id="bbt-msg"></div>
                        </div>
                    </div>
                </div>
            </div>
            <script>
            (function(){
                var wrap = document.currentScript.previousElementSibling.previousElementSibling.closest('.bbt-wrap') || document.querySelector('.bbt-wrap');
                if(!wrap) return;
                var cfg  = JSON.parse(wrap.getAttribute('data-config') || '{}');
                var priceEl = wrap.querySelector('.bbt-price');
                var sellBtn = wrap.querySelector('#bbt-sell');
                var addToCartBtn = wrap.querySelector('#bbt-add-to-cart');
                var choicesUL = wrap.querySelector('.bbt-choices');
                var checkout = wrap.querySelector('#bbt-checkout');
                var selectedCond = null, premium = null, finalPrice = 0;
                var accessoriesSection = wrap.querySelector('#bbt-accessories-section');
                
                wrap.querySelectorAll('.bbt-conditions label').forEach(function(lbl){
                    var key = (lbl.getAttribute('for') || '').replace('cond_','');
                    if (key) lbl.classList.add('cond-' + key);
                });
                
                function highlightCond(key){
                    wrap.querySelectorAll('.bbt-conditions label').forEach(function(l){ l.classList.remove('selected'); });
                    var sel = wrap.querySelector('label[for="cond_' + key + '"]');
                    if (sel) sel.classList.add('selected');
                }
                
                function fmt(n){ n = Math.max(0, Math.round(n*100)/100); return n.toFixed(2); }
                
                function collectState(){
                    var acc = {};
                    wrap.querySelectorAll('.bbt-toggle').forEach(function(g){
                        var key = g.getAttribute('data-key');
                        var btn = g.querySelector('button.active');
                        if(!btn) return; var v = btn.getAttribute('data-val');
                        if(key === 'premium_check') { premium = (v === 'yes'); }
                        else { acc[key] = (v === 'yes'); }
                    });
                    return acc;
                }
                
                function renderSummary(acc){
                    choicesUL.innerHTML = '';
                    var liC = document.createElement('li');
                    liC.innerHTML = '<strong><?php echo esc_js(__('Condition','buyback-toolkit')); ?>:</strong> ' + (selectedCond? selectedCond.label : '—');
                    choicesUL.appendChild(liC);
                    Object.keys(acc).forEach(function(k){
                        var li = document.createElement('li');
                        var ok = acc[k];
                        li.innerHTML = (ok? '<span class="bbt-ok">✔</span>' : '<span class="bbt-no">✖</span>') + ' ' + labelsAcc[k];
                        choicesUL.appendChild(li);
                    });
                    if(cfg.premium && cfg.premium.enabled){
                        var li = document.createElement('li');
                        var adj = (cfg.premium.adjust>=0? '+' : '') + cfg.premium.adjust + '€';
                        li.innerHTML = (premium? '<span class="bbt-ok">✔</span>' : '<span class="bbt-no">✖</span>') + ' ' + cfg.premium.label + ' (' + adj + ')';
                        choicesUL.appendChild(li);
                    }
                }
                
                function localCalc(acc){
                    var p = cfg.base || 0;
                    if(selectedCond && cfg.multipliers && cfg.multipliers[selectedCond.key]){
                        p = p * parseFloat(cfg.multipliers[selectedCond.key] || 0);
                    }
                    Object.keys(acc).forEach(function(k){
                        if(acc[k] === false){ p -= parseFloat((cfg.deductions||{})[k] || 0); }
                    });
                    if(cfg.premium && cfg.premium.enabled && premium){ p += parseFloat(cfg.premium.adjust || 0); }
                    return Math.max(0, p);
                }
                
                function remoteCalc(acc){
                    var url = (cfg.rest? cfg.rest.url : '') + '/calc-price';
                    var body = { product_id: cfg.postId, condition: selectedCond? selectedCond.key : '', accessories: acc, premium: !!premium };
                    return fetch(url, { method:'POST', headers:{'Content-Type':'application/json','X-WP-Nonce': (cfg.rest? cfg.rest.nonce : '')}, body: JSON.stringify(body) })
                        .then(function(r){ return r.json(); })
                        .catch(function(){ return { price: localCalc(acc) }; });
                }
                
                function update(){
                    var acc = collectState();
                    renderSummary(acc);
                    remoteCalc(acc).then(function(res){
                        finalPrice = (res && typeof res.price !== 'undefined') ? res.price : localCalc(acc);
                        priceEl.textContent = fmt(finalPrice);
                        validate();
                    });
                }
                
                function validate(){
                    var acc = collectState();
                    var need = Object.keys(cfg.deductions || {});
                    // Skip accessory validation if "New" condition is selected
                    var answered = (selectedCond && selectedCond.key === 'new') ? true : need.every(function(k){ return typeof acc[k] !== 'undefined'; });
                    var ok = !!selectedCond && answered && !!cfg.isActive;
                    if(sellBtn){ sellBtn.disabled = !ok; sellBtn.classList.toggle('enabled', ok); }
                    if(addToCartBtn){ addToCartBtn.disabled = !ok; addToCartBtn.classList.toggle('enabled', ok); }
                    return ok;
                }
                
                var labelsAcc = <?php echo wp_json_encode( $access ); ?>;
                var labelsCond = <?php echo wp_json_encode( $conditions ); ?>;
                
                wrap.querySelectorAll('input[name="bbt_cond"]').forEach(function(r){
                    r.addEventListener('change', function(){
                        selectedCond = { key: this.value, label: labelsCond[this.value] };
                        highlightCond(this.value);
                        
                        // Hide accessories section if "New" condition is selected
                        if (this.value === 'new') {
                            accessoriesSection.style.display = 'none';
                        } else {
                            accessoriesSection.style.display = 'block';
                        }
                        
                        update();
                    });
                });
                
                var initChecked = wrap.querySelector('input[name="bbt_cond"]:checked');
                if (initChecked){
                    selectedCond = { key: initChecked.value, label: labelsCond[initChecked.value] };
                    highlightCond(initChecked.value);
                    
                    // Hide accessories section if "New" condition is initially selected
                    if (initChecked.value === 'new') {
                        accessoriesSection.style.display = 'none';
                    }
                    
                    update();
                } else {
                    // If no condition is pre-selected, calculate price with default values
                    update();
                }
                
                wrap.querySelectorAll('.bbt-toggle').forEach(function(g){
                    g.querySelectorAll('button').forEach(function(b){
                        b.addEventListener('click', function(){
                            g.querySelectorAll('button').forEach(function(x){ x.classList.remove('active'); });
                            this.classList.add('active');
                            update();
                        });
                    });
                });
                
                // Popup functionality
                wrap.querySelectorAll('.bbt-help-trigger').forEach(function(trigger) {
                    trigger.addEventListener('click', function() {
                        var popupId = '#bbt-' + this.getAttribute('data-popup') + '-popup';
                        var popup = wrap.querySelector(popupId);
                        if (popup) popup.style.display = 'block';
                    });
                });
                
                wrap.querySelectorAll('.bbt-close').forEach(function(closeBtn) {
                    closeBtn.addEventListener('click', function() {
                        this.closest('.bbt-popup').style.display = 'none';
                    });
                });
                
                window.addEventListener('click', function(event) {
                    if (event.target.classList.contains('bbt-popup')) {
                        event.target.style.display = 'none';
                    }
                });
                
                // Add to cart functionality
                if(addToCartBtn) addToCartBtn.addEventListener('click', function(){
                    if(!validate()) return;
                    var acc = collectState();
                    var payload = {
                        product_id: cfg.postId,
                        condition: selectedCond.key,
                        condition_label: selectedCond.label,
                        accessories: acc,
                        premium: !!premium,
                        premium_label: cfg.premium.label,
                        premium_adjust: cfg.premium.adjust,
                        final_price: finalPrice,
                        title: '<?php echo esc_js(get_the_title($post_id)); ?>',
                        image: '<?php echo esc_js(wp_get_attachment_url(get_post_thumbnail_id($post_id))); ?>'
                    };
                    fetch((cfg.rest? cfg.rest.url : '') + '/add-to-cart', {method:'POST', headers:{'Content-Type':'application/json','X-WP-Nonce': (cfg.rest? cfg.rest.nonce : '')}, body: JSON.stringify(payload)})
                        .then(function(r){ return r.json(); })
                        .then(function(res){
                            if(res && res.ok){
                                alert('<?php echo esc_js(__('Item added to cart!', 'buyback-toolkit')); ?>');
                                // Update cart count in menu if exists
                                var cartCount = document.querySelector('.bbt-cart-count');
                                if(cartCount) {
                                    cartCount.textContent = res.cart_count;
                                }
                            }else{
                                alert((res && res.error) ? res.error : 'Something went wrong.');
                            }
                        }).catch(function(){ alert('Network error.'); });
                });
                
                if(sellBtn) sellBtn.addEventListener('click', function(){
                    if(!validate()) return;
                    checkout.style.display = 'block';
                    checkout.scrollIntoView({behavior:'smooth', block:'center'});
                });
                
                // Payout method toggle
                var payRadios = wrap.querySelectorAll('input[name="bbt_pay"]');
                var boxBank = wrap.querySelector('#bbt-bank');
                var boxPP = wrap.querySelector('#bbt-paypal');
                payRadios.forEach(function(r){ r.addEventListener('change', function(){
                    if(this.value==='paypal'){ boxPP.style.display='block'; boxBank.style.display='none'; }
                    else{ boxPP.style.display='none'; boxBank.style.display='block'; }
                }); });
                
                // Account creation toggle
                var createAccountCheckbox = wrap.querySelector('#bbt_create_account');
                var accountFields = wrap.querySelector('#bbt-account-fields');
                if(createAccountCheckbox) {
                    createAccountCheckbox.addEventListener('change', function(){
                        accountFields.style.display = this.checked ? 'block' : 'none';
                    });
                }
                
                var confirmBtn = wrap.querySelector('#bbt-confirm');
                if(confirmBtn) confirmBtn.addEventListener('click', function(){
                    var msg = wrap.querySelector('#bbt-msg'); if(msg) msg.textContent = '';
                    if(!validate()) { msg.textContent = '<?php echo esc_js(__('Please answer all questions first.','buyback-toolkit')); ?>'; return; }
                    function val(id){ var el = wrap.querySelector(id); return el? el.value.trim() : ''; }
                    var first = val('#bbt_first'), last = val('#bbt_last'), email = val('#bbt_email');
                    var phone = val('#bbt_phone'), addr1 = val('#bbt_addr1'), addr2 = val('#bbt_addr2');
                    var city = val('#bbt_city'), state = val('#bbt_state'), post = val('#bbt_postcode');
                    var terms = wrap.querySelector('#bbt_terms') && wrap.querySelector('#bbt_terms').checked;
                    if(!first || !last || !email || !addr1 || !city || !state || !post){
                        msg.textContent = '<?php echo esc_js(__('Please complete all required address fields.','buyback-toolkit')); ?>';
                        return;
                    }
                    if(!terms){ msg.textContent = '<?php echo esc_js(__('Please accept the terms and conditions.','buyback-toolkit')); ?>'; return; }
                    var pay = 'bank';
                    var chk = wrap.querySelector('input[name="bbt_pay"]:checked');
                    if(chk) pay = chk.value;
                    var bank = { holder: val('#bbt_bank_holder'), iban: val('#bbt_bank_iban'), bic: val('#bbt_bank_bic') };
                    var paypal = { email: val('#bbt_paypal_email') };
                    if(pay==='bank' && (!bank.holder || !bank.iban)){ msg.textContent = '<?php echo esc_js(__('Please provide bank account holder and IBAN / account number.','buyback-toolkit')); ?>'; return; }
                    if(pay==='paypal' && (!paypal.email)){ msg.textContent = '<?php echo esc_js(__('Please provide your PayPal email.','buyback-toolkit')); ?>'; return; }
                    
                    // Account creation
                    var createAccount = wrap.querySelector('#bbt_create_account') && wrap.querySelector('#bbt_create_account').checked;
                    var password = createAccount ? val('#bbt_password') : '';
                    var passwordConfirm = createAccount ? val('#bbt_password_confirm') : '';
                    
                    if(createAccount && (!password || !passwordConfirm)) {
                        msg.textContent = '<?php echo esc_js(__('Please provide a password and confirm it.', 'buyback-toolkit')); ?>';
                        return;
                    }
                    if(createAccount && password !== passwordConfirm) {
                        msg.textContent = '<?php echo esc_js(__('Passwords do not match.', 'buyback-toolkit')); ?>';
                        return;
                    }
                    
                    var acc = collectState();
                    var body = {product_id: cfg.postId, condition: selectedCond.key, accessories: acc, premium: !!premium, final_price: finalPrice,
                        first:first, last:last, email:email, phone:phone,
                        address:{line1:addr1, line2:addr2, city:city, state:state, postcode:post},
                        payout_method: pay, bank: bank, paypal: paypal, terms: terms,
                        create_account: createAccount, password: password};
                    fetch((cfg.rest? cfg.rest.url : '') + '/submit-order', {method:'POST', headers:{'Content-Type':'application/json','X-WP-Nonce': (cfg.rest? cfg.rest.nonce : '')}, body: JSON.stringify(body)})
                        .then(function(r){ return r.json(); })
                        .then(function(res){
                            if(res && res.ok){
                                msg.textContent = '<?php echo esc_js(__('Thanks! We received your request. A confirmation email has been sent.','buyback-toolkit')); ?>';
                                checkout.querySelectorAll('input,textarea,button,select').forEach(function(el){ el.disabled=true; });
                                if(sellBtn){ sellBtn.disabled = true; sellBtn.classList.remove('enabled'); }
                                if(addToCartBtn){ addToCartBtn.disabled = true; addToCartBtn.classList.remove('enabled'); }
                            }else{
                                msg.textContent = (res && res.error) ? res.error : 'Something went wrong.';
                            }
                        }).catch(function(){ if(msg) msg.textContent = 'Network error.'; });
                });
            })();
            </script>
        </div>
        <?php
        return ob_get_clean();
    }
    
    private function render_cart() {
        if (!session_id()) {
            session_start();
        }
        $cart = isset($_SESSION['bbt_cart']) ? $_SESSION['bbt_cart'] : [];
        $total = 0;
        foreach ($cart as $item) {
            $total += $item['final_price'];
        }
        
        ob_start(); ?>
        <div class="bbt-cart-container" style="max-width: 800px; margin: 0 auto; padding: 20px;">
            <style>
                .bbt-cart-container { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif; }
                .bbt-cart-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid #e5e7eb; padding-bottom: 10px; }
                .bbt-cart-title { font-size: 24px; font-weight: 700; color: #1f2937; }
                .bbt-cart-item { display: flex; gap: 20px; padding: 20px 0; border-bottom: 1px solid #e5e7eb; }
                .bbt-cart-image { width: 80px; height: 80px; object-fit: cover; border-radius: 8px; }
                .bbt-cart-item-details { flex: 1; }
                .bbt-cart-item-title { font-size: 18px; font-weight: 600; margin: 0 0 5px 0; }
                .bbt-cart-item-condition { color: #6b7280; font-size: 14px; margin: 0 0 10px 0; }
                .bbt-cart-item-accessories { display: flex; flex-wrap: wrap; gap: 5px; margin: 10px 0; }
                .bbt-cart-item-accessory { background: #f3f4f6; padding: 4px 8px; border-radius: 4px; font-size: 12px; }
                .bbt-cart-item-price { font-size: 18px; font-weight: 700; color: #1f2937; }
                .bbt-cart-actions { display: flex; gap: 10px; }
                .bbt-btn { display: inline-flex; align-items: center; gap: 8px; padding: 12px 16px; border-radius: 12px; border: 1px solid #e5e7eb; background: #0b6bff; color: #fff; font-weight: 700; cursor: pointer; text-decoration: none; }
                .bbt-btn.remove { background: #ef4444; }
                .bbt-cart-summary { margin-top: 30px; padding: 20px; background: #f9fafb; border-radius: 12px; }
                .bbt-cart-total { display: flex; justify-content: space-between; font-size: 24px; font-weight: 700; margin-bottom: 20px; }
                .bbt-cart-checkout-btn { width: 100%; padding: 16px; font-size: 18px; }
                .bbt-empty-cart { text-align: center; padding: 40px 20px; color: #6b7280; font-size: 18px; }
                
                @media (max-width: 768px) {
                    .bbt-cart-container { padding: 15px; }
                    .bbt-cart-header { flex-direction: column; align-items: flex-start; gap: 10px; }
                    .bbt-cart-item { flex-direction: column; }
                    .bbt-cart-image { width: 100%; height: auto; }
                    .bbt-cart-actions { justify-content: flex-end; }
                }
            </style>
            
            <div class="bbt-cart-header">
                <h2 class="bbt-cart-title"><?php _e('Your Buyback Cart', 'buyback-toolkit'); ?></h2>
                <span><?php echo count($cart); ?> <?php _e('items', 'buyback-toolkit'); ?></span>
            </div>
            
            <?php if (empty($cart)): ?>
                <div class="bbt-empty-cart">
                    <?php _e('Your cart is empty. Add some items to get started!', 'buyback-toolkit'); ?>
                </div>
            <?php else: ?>
                <?php foreach ($cart as $index => $item): ?>
                    <div class="bbt-cart-item">
                        <?php if (!empty($item['image'])): ?>
                            <img src="<?php echo esc_url($item['image']); ?>" alt="<?php echo esc_attr($item['title']); ?>" class="bbt-cart-image">
                        <?php endif; ?>
                        <div class="bbt-cart-item-details">
                            <h3 class="bbt-cart-item-title"><?php echo esc_html($item['title']); ?></h3>
                            <div class="bbt-cart-item-condition">
                                <?php _e('Condition:', 'buyback-toolkit'); ?> <?php echo esc_html($item['condition_label']); ?>
                                <?php if (!empty($item['premium']) && $item['premium']): ?>
                                    - <?php echo esc_html($item['premium_label']); ?> (<?php echo $item['premium_adjust'] >= 0 ? '+' : ''; ?><?php echo number_format_i18n($item['premium_adjust'], 2); ?>€)
                                <?php endif; ?>
                            </div>
                            <div class="bbt-cart-item-accessories">
                                <?php foreach ($item['accessories'] as $key => $value): ?>
                                    <span class="bbt-cart-item-accessory">
                                        <?php echo $value ? '✔' : '✖'; ?> <?php echo esc_html($this->accessory_labels()[$key] ?? $key); ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                            <div class="bbt-cart-item-price">€<?php echo number_format_i18n($item['final_price'], 2); ?></div>
                        </div>
                        <div class="bbt-cart-actions">
                            <button class="bbt-btn remove" data-index="<?php echo $index; ?>"><?php _e('Remove', 'buyback-toolkit'); ?></button>
                        </div>
                    </div>
                <?php endforeach; ?>
                
                <div class="bbt-cart-summary">
                    <div class="bbt-cart-total">
                        <span><?php _e('Total:', 'buyback-toolkit'); ?></span>
                        <span>€<?php echo number_format_i18n($total, 2); ?></span>
                    </div>
                    <a href="<?php echo esc_url(home_url('/buyback-checkout')); ?>" class="bbt-btn bbt-cart-checkout-btn"><?php _e('Proceed to Checkout', 'buyback-toolkit'); ?></a>
                </div>
            <?php endif; ?>
        </div>
        
        <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Remove item from cart
            document.querySelectorAll('.bbt-btn.remove').forEach(function(button) {
                button.addEventListener('click', function() {
                    var index = this.getAttribute('data-index');
                    fetch('<?php echo esc_url_raw(rest_url(self::NS . '/remove-from-cart')); ?>', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': '<?php echo wp_create_nonce('wp_rest'); ?>'
                        },
                        body: JSON.stringify({ index: index })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.ok) {
                            location.reload();
                        } else {
                            alert(data.error || 'Something went wrong.');
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('Network error.');
                    });
                });
            });
        });
        </script>
        <?php
        return ob_get_clean();
    }
    
    public function add_cart_menu_item($items, $args) {
        if (!session_id()) {
            session_start();
        }
        $cart_count = isset($_SESSION['bbt_cart']) ? count($_SESSION['bbt_cart']) : 0;
        
        if ($cart_count > 0) {
            $cart_url = home_url('/buyback-cart');
            $cart_item = '<li class="menu-item bbt-cart-menu-item"><a href="' . esc_url($cart_url) . '">' . __('Cart', 'buyback-toolkit') . ' <span class="bbt-cart-count">' . $cart_count . '</span></a></li>';
            $items .= $cart_item;
        }
        
        return $items;
    }
    
    /*-------------------------------------*
     * REST API
     *-------------------------------------*/
    public function rest_endpoints() {
        register_rest_route( self::NS, '/calc-price', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_calc_price' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( self::NS, '/submit-order', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_submit_order' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( self::NS, '/add-to-cart', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_add_to_cart' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( self::NS, '/remove-from-cart', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_remove_from_cart' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( self::NS, '/get-cart', [
            'methods'  => 'GET',
            'callback' => [ $this, 'api_get_cart' ],
            'permission_callback' => '__return_true',
        ] );
    }
    
    public function api_calc_price( $req ) {
        $product_id = (int) ( is_array($req) ? ($req['product_id'] ?? 0) : $req->get_param('product_id') );
        $cond_key   = sanitize_key( is_array($req) ? ($req['condition'] ?? '') : $req->get_param('condition') );
        $acc        = (array) ( is_array($req) ? ($req['accessories'] ?? []) : $req->get_param('accessories') );
        $premium    = (bool) ( is_array($req) ? ($req['premium'] ?? false) : $req->get_param('premium') );
        $price      = $this->calculate_price( $product_id, $cond_key, $acc, $premium );
        return rest_ensure_response( [ 'price' => $price ] );
    }
    
    public function api_add_to_cart( $req ) {
        if (!session_id()) {
            session_start();
        }
        
        $product_id = (int) ( is_array($req) ? ($req['product_id'] ?? 0) : $req->get_param('product_id') );
        $cond_key   = sanitize_key( is_array($req) ? ($req['condition'] ?? '') : $req->get_param('condition') );
        $cond_label = sanitize_text_field( is_array($req) ? ($req['condition_label'] ?? '') : $req->get_param('condition_label') );
        $acc        = (array) ( is_array($req) ? ($req['accessories'] ?? []) : $req->get_param('accessories') );
        $premium    = (bool) ( is_array($req) ? ($req['premium'] ?? false) : $req->get_param('premium') );
        $premium_label = sanitize_text_field( is_array($req) ? ($req['premium_label'] ?? '') : $req->get_param('premium_label') );
        $premium_adjust = (float) ( is_array($req) ? ($req['premium_adjust'] ?? 0) : $req->get_param('premium_adjust') );
        $final_price = (float) ( is_array($req) ? ($req['final_price'] ?? 0) : $req->get_param('final_price') );
        $title      = sanitize_text_field( is_array($req) ? ($req['title'] ?? '') : $req->get_param('title') );
        $image      = esc_url_raw( is_array($req) ? ($req['image'] ?? '') : $req->get_param('image') );
        
        $is_active = get_post_meta( $product_id, '_bb_is_active', true ) === '1';
        if ( ! $is_active ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'This device is currently unavailable for buyback.', 'buyback-toolkit' ) ], 400 );
        }
        
        // Create cart item
        $cart_item = [
            'product_id' => $product_id,
            'condition' => $cond_key,
            'condition_label' => $cond_label,
            'accessories' => $acc,
            'premium' => $premium,
            'premium_label' => $premium_label,
            'premium_adjust' => $premium_adjust,
            'final_price' => $final_price,
            'title' => $title,
            'image' => $image,
            'added_at' => time()
        ];
        
        // Add to cart
        $_SESSION['bbt_cart'][] = $cart_item;
        
        return rest_ensure_response( [ 
            'ok' => true, 
            'cart_count' => count($_SESSION['bbt_cart']),
            'message' => __('Item added to cart', 'buyback-toolkit')
        ] );
    }
    
    public function api_remove_from_cart( $req ) {
        if (!session_id()) {
            session_start();
        }
        
        $index = (int) ( is_array($req) ? ($req['index'] ?? -1) : $req->get_param('index') );
        
        if ($index < 0 || !isset($_SESSION['bbt_cart'][$index])) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Invalid item index', 'buyback-toolkit' ) ], 400 );
        }
        
        // Remove item
        array_splice($_SESSION['bbt_cart'], $index, 1);
        
        return rest_ensure_response( [ 
            'ok' => true, 
            'cart_count' => count($_SESSION['bbt_cart']),
            'message' => __('Item removed from cart', 'buyback-toolkit')
        ] );
    }
    
    public function api_get_cart( $req ) {
        if (!session_id()) {
            session_start();
        }
        
        $cart = isset($_SESSION['bbt_cart']) ? $_SESSION['bbt_cart'] : [];
        $total = 0;
        foreach ($cart as $item) {
            $total += $item['final_price'];
        }
        
        return rest_ensure_response( [ 
            'ok' => true, 
            'cart' => $cart,
            'total' => $total,
            'count' => count($cart)
        ] );
    }
    
    public function api_submit_order( $req ) {
        $product_id = (int) ( is_array($req) ? ($req['product_id'] ?? 0) : $req->get_param('product_id') );
        $cond_key   = sanitize_key( is_array($req) ? ($req['condition'] ?? '') : $req->get_param('condition') );
        $acc        = (array) ( is_array($req) ? ($req['accessories'] ?? []) : $req->get_param('accessories') );
        $premium    = (bool) ( is_array($req) ? ($req['premium'] ?? false) : $req->get_param('premium') );
        $client_price = $this->num( is_array($req) ? ($req['final_price'] ?? 0) : $req->get_param('final_price') );
        $first     = sanitize_text_field( is_array($req) ? ($req['first'] ?? '') : $req->get_param('first') );
        $last      = sanitize_text_field( is_array($req) ? ($req['last'] ?? '') : $req->get_param('last') );
        $email     = sanitize_email( is_array($req) ? ($req['email'] ?? '') : $req->get_param('email') );
        $phone     = sanitize_text_field( is_array($req) ? ($req['phone'] ?? '') : $req->get_param('phone') );
        $address   = (array) ( is_array($req) ? ($req['address'] ?? []) : $req->get_param('address') );
        $payout    = sanitize_text_field( is_array($req) ? ($req['payout_method'] ?? '') : $req->get_param('payout_method') );
        $bank      = (array) ( is_array($req) ? ($req['bank'] ?? []) : $req->get_param('bank') );
        $paypal    = (array) ( is_array($req) ? ($req['paypal'] ?? []) : $req->get_param('paypal') );
        $terms     = (bool)   ( is_array($req) ? ($req['terms'] ?? false) : $req->get_param('terms') );
        $create_account = (bool) ( is_array($req) ? ($req['create_account'] ?? false) : $req->get_param('create_account') );
        $password   = sanitize_text_field( is_array($req) ? ($req['password'] ?? '') : $req->get_param('password') );
        
        $is_active = get_post_meta( $product_id, '_bb_is_active', true ) === '1';
        if ( ! $is_active ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'This device is currently unavailable for buyback.', 'buyback-toolkit' ) ], 400 );
        }
        
        $server_price = $this->calculate_price( $product_id, $cond_key, $acc, $premium );
        
        // Validate
        if ( ! $terms ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'You must agree to the terms and conditions.', 'buyback-toolkit' ) ], 400 );
        }
        if ( empty( $first ) || empty( $last ) || empty( $email ) || ! is_email( $email ) ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Please provide your name and a valid email.', 'buyback-toolkit' ) ], 400 );
        }
        if ( empty( $address['line1'] ) || empty( $address['city'] ) || empty( $address['state'] ) || empty( $address['postcode'] ) ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Please complete all required address fields.', 'buyback-toolkit' ) ], 400 );
        }
        if ( $payout === 'bank' ) {
            if ( empty( $bank['holder'] ) || empty( $bank['iban'] ) ) {
                return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Please provide bank account holder and IBAN / account number.', 'buyback-toolkit' ) ], 400 );
            }
        } elseif ( $payout === 'paypal' ) {
            if ( empty( $paypal['email'] ) || ! is_email( $paypal['email'] ) ) {
                return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Please provide a valid PayPal email.', 'buyback-toolkit' ) ], 400 );
            }
        } else {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Choose a payout method.', 'buyback-toolkit' ) ], 400 );
        }
        
        // Create user account if requested
        $user_id = 0;
        if ($create_account && !empty($password)) {
            $username = sanitize_user($email);
            $user_id = username_exists($username);
            
            if (!$user_id) {
                $user_id = wp_create_user($username, $password, $email);
                if (is_wp_error($user_id)) {
                    return new WP_REST_Response( [ 'ok' => false, 'error' => $user_id->get_error_message() ], 400 );
                }
                
                // Update user meta
                wp_update_user([
                    'ID' => $user_id,
                    'first_name' => $first,
                    'last_name' => $last,
                    'display_name' => $first . ' ' . $last
                ]);
            }
        }
        
        // Create CPT order with custom status "Pending"
        $cpt_order_id = wp_insert_post( [
            'post_type'   => self::CPT_ORDER,
            'post_title'  => sprintf( '%s – %s – €%s', get_the_title( $product_id ), $this->condition_labels()[ $cond_key ] ?? $cond_key, number_format_i18n( $server_price, 2 ) ),
            'post_status' => self::ST_PENDING,
        ] );
        if ( is_wp_error( $cpt_order_id ) ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => __( 'Could not create order.', 'buyback-toolkit' ) ], 500 );
        }
        
        update_post_meta( $cpt_order_id, '_bb_order_product', $product_id );
        update_post_meta( $cpt_order_id, '_bb_order_condition', $cond_key );
        update_post_meta( $cpt_order_id, '_bb_order_accessories', wp_json_encode( $acc ) );
        update_post_meta( $cpt_order_id, '_bb_order_premium', $premium ? '1' : '0' );
        update_post_meta( $cpt_order_id, '_bb_order_price', $server_price );
        // Customer
        update_post_meta( $cpt_order_id, '_bb_order_first', $first );
        update_post_meta( $cpt_order_id, '_bb_order_last', $last );
        update_post_meta( $cpt_order_id, '_bb_order_customer_email', $email );
        update_post_meta( $cpt_order_id, '_bb_order_phone', $phone );
        update_post_meta( $cpt_order_id, '_bb_order_address', wp_json_encode( $address ) );
        // Payment
        update_post_meta( $cpt_order_id, '_bb_order_payout', $payout );
        if ( $payout === 'bank' ) {
            update_post_meta( $cpt_order_id, '_bb_order_bank_holder', sanitize_text_field( $bank['holder'] ?? '' ) );
            update_post_meta( $cpt_order_id, '_bb_order_bank_iban', sanitize_text_field( $bank['iban'] ?? '' ) );
            update_post_meta( $cpt_order_id, '_bb_order_bank_bic', sanitize_text_field( $bank['bic'] ?? '' ) );
        } else {
            update_post_meta( $cpt_order_id, '_bb_order_paypal_email', sanitize_email( $paypal['email'] ?? '' ) );
        }
        
        // If user account was created, link it to the order
        if ($user_id) {
            update_post_meta( $cpt_order_id, '_bb_order_user_id', $user_id );
        }
        
        // Create WooCommerce order
        $wc_order_id = 0;
        if ( class_exists( 'WooCommerce' ) ) {
            $wc_order_id = $this->wc_create_buyback_order( $cpt_order_id, [
                'product_id'  => $product_id,
                'condition'   => $cond_key,
                'accessories' => $acc,
                'premium'     => $premium,
                'price'       => $server_price,
                'payout'      => $payout,
                'bank'        => $bank,
                'paypal'      => $paypal,
                'first'       => $first,
                'last'        => $last,
                'email'       => $email,
                'phone'       => $phone,
                'address'     => $address,
            ] );
            if ( $wc_order_id ) { update_post_meta( $cpt_order_id, '_bb_wc_order_id', $wc_order_id ); }
        }
        
        // Emails to user + admin (submission)
        $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $device = get_the_title( $product_id );
        $cond_label = $this->condition_labels()[ $cond_key ] ?? $cond_key;
        $acc_list = $this->accessory_labels();
        $acc_str = [];
        foreach ( $acc as $k => $v ) { $acc_str[] = ( $v ? '✔ ' : '✖ ' ) . ( $acc_list[$k] ?? $k ); }
        $acc_str = implode( ', ', $acc_str );
        $address_line = trim( ($address['line1'] ?? '') . ( ! empty($address['line2']) ? "
".$address['line2'] : '' ) . "
" . ($address['city'] ?? '') . ', ' . ($address['state'] ?? '') . ' ' . ($address['postcode'] ?? '') );
        $pay_line = $payout === 'bank'
            ? sprintf( "Bank: %s / %s (%s)", $bank['holder'] ?? '', $bank['iban'] ?? '', $bank['bic'] ?? '' )
            : sprintf( "PayPal: %s", $paypal['email'] ?? '' );
        $to_user = $email;
        $sub_user = sprintf( __( 'Your buyback confirmation: %s', 'buyback-toolkit' ), $device );
        $body_user = sprintf( __( "Hello %s %s,
Thanks for your sell-in. Summary:
Device: %s
Condition: %s
Price: €%s
Accessories: %s
Address:
%s
Payout method:
%s
%s
We will contact you with the next steps.
— %s", 'buyback-toolkit' ),
            $first, $last, $device, $cond_label, number_format_i18n( $server_price, 2 ), $acc_str, $address_line, $pay_line,
            ($wc_order_id ? sprintf( __("Your reference order (for shipping label): #%d", 'buyback-toolkit'), $wc_order_id ) : '' ),
            $site
        );
        wp_mail( $to_user, $sub_user, $body_user );
        $admin_to  = get_option( 'admin_email' );
        $sub_admin = sprintf( __( 'New buyback request: %s', 'buyback-toolkit' ), $device );
        $body_admin = sprintf( "Customer: %s %s (%s)
Phone: %s
Device: %s
Condition: %s
Price: €%s
Accessories: %s
Address:
%s
Payout: %s
CPT Order ID: %d%s",
            $first, $last, $email, $phone, $device, $cond_label, number_format_i18n( $server_price, 2 ), $acc_str, $address_line, $pay_line,
            $cpt_order_id, $wc_order_id ? "
WC Order ID: $wc_order_id" : ''
        );
        wp_mail( $admin_to, $sub_admin, $body_admin );
        
        // Clear cart if this was a single item purchase
        if (!session_id()) {
            session_start();
        }
        if (isset($_SESSION['bbt_cart']) && count($_SESSION['bbt_cart']) === 1) {
            $_SESSION['bbt_cart'] = [];
        }
        
        return rest_ensure_response( [ 'ok' => true, 'order_id' => $cpt_order_id, 'price' => $server_price, 'wc_order_id' => $wc_order_id ] );
    }
    /*-------------------------------------*
     * Status change notifications + WC sync
     *-------------------------------------*/
    public function on_transition_status( $new, $old, $post ) {
        if ( $post->post_type !== self::CPT_ORDER ) return;
        if ( $new === $old ) return;
        // Map legacy 'publish' as pending for old orders
        if ( $new === 'publish' ) $new = self::ST_PENDING;
        // Sync WC when we land on one of our statuses
        $allowed = array_keys( $this->status_labels() );
        if ( in_array( $new, $allowed, true ) ) {
            $this->maybe_sync_wc_status( $post->ID, $new );
            $this->send_status_email( $post->ID, $new, $old );
        }
    }
    private function send_status_email( $order_id, $status_new, $status_old = '' ) {
        $email = get_post_meta( $order_id, '_bb_order_customer_email', true );
        if ( ! $email || ! is_email( $email ) ) return;
        $first = get_post_meta( $order_id, '_bb_order_first', true );
        $last  = get_post_meta( $order_id, '_bb_order_last', true );
        $pid   = (int) get_post_meta( $order_id, '_bb_order_product', true );
        $device= $pid ? get_the_title( $pid ) : __( 'your device', 'buyback-toolkit' );
        $offer = (float) get_post_meta( $order_id, '_bb_order_price', true );
        $site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $mapL  = $this->status_labels();
        $status_label = $mapL[ $status_new ] ?? $status_new;
        $subject = sprintf( __( 'Update: %s – %s', 'buyback-toolkit' ), $device, $status_label );
        $body = sprintf( __( "Hello %s %s,
We've updated the status of your buyback for %s to: %s.
", 'buyback-toolkit' ), $first, $last, $device, $status_label );
        if ( $status_new === self::ST_UNDER_REVIEW ) {
            $body .= __( "We've received your device and it's now being inspected by our technicians.", 'buyback-toolkit' ) . "
";
        } elseif ( $status_new === self::ST_COMPLETED_PAID ) {
            $body .= sprintf( __( "Great news! Your buyback is complete. The final payout is €%s. You'll see the funds shortly (depending on your payout method).", 'buyback-toolkit' ), number_format_i18n( $offer, 2 ) ) . "
";
        } elseif ( $status_new === self::ST_PRICE_SUGGESTED ) {
            $sug = (float) get_post_meta( $order_id, '_bb_price_suggested', true );
            $reeval_condition = get_post_meta( $order_id, '_bb_reeval_condition', true );
            $reeval_notice = get_post_meta( $order_id, '_bb_reeval_notice', true );
            if ( $sug > 0 ) {
                $body .= sprintf( __( "After review, we suggest a new price of €%s.", 'buyback-toolkit' ), number_format_i18n( $sug, 2 ) ) . "
";
            } else {
                $body .= __( "After review, we've proposed a new price.", 'buyback-toolkit' ) . "
";
            }
            if ($reeval_condition) {
                $conditions = $this->condition_labels();
                $body .= sprintf( __( "Reevaluated condition: %s", 'buyback-toolkit' ), $conditions[$reeval_condition] ?? $reeval_condition ) . "
";
            }
            if ($reeval_notice) {
                $body .= __( "Additional note: ", 'buyback-toolkit' ) . $reeval_notice . "
";
            }
            $body .= __( "Please reply to this email to ACCEPT or DECLINE.", 'buyback-toolkit' ) . "
";
        } elseif ( $status_new === self::ST_RETURN ) {
            $body .= __( "We'll return your device to the shipping address on file. We'll share tracking details once shipped.", 'buyback-toolkit' ) . "
";
        } elseif ( $status_new === self::ST_PENDING ) {
            $body .= __( "Your request is pending. If you haven't shipped yet, please send your device using the label instructions.", 'buyback-toolkit' ) . "
";
        }
        $body .= sprintf( __( "Thank you!
— %s", 'buyback-toolkit' ), $site );
        wp_mail( $email, $subject, $body );
    }
    /*-------------------------------------*
     * Price math
     *-------------------------------------*/
    private function calculate_price( $product_id, $cond_key, $acc, $premium ) {
        $base = (float) get_post_meta( $product_id, '_bb_base_price', true );
        $mult = (array) get_post_meta( $product_id, '_bb_multipliers', true );
        $ded  = (array) get_post_meta( $product_id, '_bb_deductions', true );
        $p_on   = get_post_meta( $product_id, '_bb_premium_enabled', true ) === '1';
        $p_adj  = (float) get_post_meta( $product_id, '_bb_premium_adjust', true );
        $price = $base;
        if ( $cond_key && isset( $mult[$cond_key] ) ) { $price *= (float) $mult[$cond_key]; }
        foreach ( (array) $acc as $k => $v ) { if ( ! $v ) { $price -= (float) ( $ded[$k] ?? 0 ); } }
        if ( $p_on && $premium ) { $price += $p_adj; }
        return max( 0, round( (float) $price, 2 ) );
    }
    /*-------------------------------------*
     * Admin Orders List
     *-------------------------------------*/
    public function order_columns( $cols ) {
        $new = [
            'cb'         => $cols['cb'] ?? '',
            'title'      => __( 'Order', 'buyback-toolkit' ),
            'bb_device'  => __( 'Device', 'buyback-toolkit' ),
            'bb_customer'=> __( 'Customer', 'buyback-toolkit' ),
            'bb_price'   => __( 'Price', 'buyback-toolkit' ),
            'bb_payout'  => __( 'Payout', 'buyback-toolkit' ),
            'bb_status'  => __( 'Status', 'buyback-toolkit' ),
            'date'       => __( 'Date', 'buyback-toolkit' ),
        ];
        return $new;
    }
    public function order_column_content( $col, $post_id ) {
        switch ( $col ) {
            case 'bb_device':
                $pid = (int) get_post_meta( $post_id, '_bb_order_product', true );
                echo esc_html( get_the_title( $pid ) );
                break;
            case 'bb_customer':
                $first = get_post_meta( $post_id, '_bb_order_first', true );
                $last  = get_post_meta( $post_id, '_bb_order_last', true );
                echo esc_html( trim( "$first $last" ) );
                break;
            case 'bb_price':
                $pr = get_post_meta( $post_id, '_bb_order_price', true );
                echo '€' . number_format_i18n( (float) $pr, 2 );
                break;
            case 'bb_payout':
                $payout = get_post_meta( $post_id, '_bb_order_payout', true );
                echo $payout ? esc_html( ucfirst( $payout ) ) : '—';
                break;
            case 'bb_status':
                // Badge
                echo $this->badge_html( $post_id );
                // Inline control
                $map = $this->status_labels(); $cur = get_post_status( $post_id );
                if ( $cur === 'publish' ) $cur = self::ST_PENDING; // show as pending
                echo '<div class="bbt-status-ctrl" data-postid="' . (int) $post_id . '">';
                echo '<select>';
                foreach ( $map as $slug => $label ) {
                    echo '<option value="' . esc_attr( $slug ) . '"' . selected( $cur, $slug, false ) . '>' . esc_html( $label ) . '</option>';
                }
                echo '</select>';
                echo '<input type="number" step="0.01" class="bbt-suggest" placeholder="€" />';
                echo '<button type="button" class="button button-small bbt-apply">' . esc_html__( 'Apply', 'buyback-toolkit' ) . '</button>';
                echo '</div>';
                break;
        }
    }
    /*-------------------------------------*
     * Labels & helpers
     *-------------------------------------*/
    public function condition_labels() {
        return [
            'new' => __('New','buyback-toolkit'),
            'like_new' => __('Like new','buyback-toolkit'),
            'excellent' => __('Excellent','buyback-toolkit'),
            'very_good' => __('Very good','buyback-toolkit'),
            'good' => __('Good','buyback-toolkit'),
            'heavily_used' => __('Heavily used','buyback-toolkit'),
            'defective' => __('Defective','buyback-toolkit'),
        ];
    }
    public function condition_description( $key ) {
        $map = [
            'new' => __('Brand new and sealed. No signs of use.','buyback-toolkit'),
            'like_new' => __('Like new: minimal or no signs of wear.','buyback-toolkit'),
            'excellent' => __('Top condition, barely visible marks.','buyback-toolkit'),
            'very_good' => __('Very good, light micro-scratches possible.','buyback-toolkit'),
            'good' => __('Used with visible wear, fully functional.','buyback-toolkit'),
            'heavily_used' => __('Heavy wear with scratches/dents — may be limited in function.','buyback-toolkit'),
            'defective' => __('Defective or heavily limited functionality.','buyback-toolkit'),
        ];
        return isset($map[$key]) ? $map[$key] : '';
    }
    public function accessory_labels() {
        return [
            'box' => __('Original box','buyback-toolkit'),
            'cable' => __('Original cable','buyback-toolkit'),
            'battery_ok' => __('Battery OK','buyback-toolkit'),
            'apple_id_removed' => __('Apple ID removed','buyback-toolkit'),
            'full_functionality' => __('Fully functional','buyback-toolkit'),
        ];
    }
    private function num( $v ) { return is_numeric( $v ) ? (float) $v : 0; }
    /**
     * Handle image upload via AJAX
     */
    public function ajax_upload_reevaluation_image() {
        // Check permissions and nonce
        if (!current_user_can('upload_files') || !wp_verify_nonce($_POST['nonce'], 'bbt_upload_nonce')) {
            wp_send_json_error('Unauthorized');
        }
        // Handle file upload
        if (!function_exists('wp_handle_upload')) {
            require_once(ABSPATH . 'wp-admin/includes/file.php');
        }
        $uploadedfile = $_FILES['bbt_reevaluation_image'];
        $upload_overrides = array('test_form' => false);
        $movefile = wp_handle_upload($uploadedfile, $upload_overrides);
        if ($movefile && !isset($movefile['error'])) {
            // Insert attachment
            $attachment = array(
                'post_mime_type' => $movefile['type'],
                'post_title' => preg_replace('/\.[^.]+$/', '', basename($movefile['file'])),
                'post_content' => '',
                'post_status' => 'inherit'
            );
            $attach_id = wp_insert_attachment($attachment, $movefile['file']);
            wp_send_json_success(array('id' => $attach_id, 'url' => $movefile['url']));
        } else {
            wp_send_json_error($movefile['error']);
        }
    }
}
new Enhanced_Buyback_Toolkit();