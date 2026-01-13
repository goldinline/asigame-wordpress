<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Admin {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function hooks(): void {
        add_action( 'add_meta_boxes', [ $this, 'metaboxes' ] );
        add_action( 'save_post', [ $this, 'save_item_meta' ] );
        add_action( 'save_post', [ $this, 'save_order_admin' ] );

        add_filter( 'manage_edit-' . BBT_Plugin::CPT_ORDER . '_columns', [ $this, 'order_columns' ] );
        add_action( 'manage_' . BBT_Plugin::CPT_ORDER . '_posts_custom_column', [ $this, 'order_column_content' ], 10, 2 );

        add_action( 'admin_head', [ $this, 'admin_styles' ] );
        add_action( 'admin_footer', [ $this, 'admin_list_scripts' ] );

        add_action( 'wp_ajax_bbt_set_status', [ $this, 'ajax_set_status' ] );

        add_action('admin_enqueue_scripts', [ $this, 'admin_scripts' ]);
        add_action('wp_ajax_bbt_upload_reevaluation_image', [ $this, 'ajax_upload_reevaluation_image' ]);
        add_action('wp_ajax_nopriv_bbt_upload_reevaluation_image', [ $this, 'ajax_upload_reevaluation_image' ]);
    }

    public function admin_scripts($hook) {
        global $post;
        if (($hook === 'post-new.php' || $hook === 'post.php') && $post && $post->post_type === BBT_Plugin::CPT_ORDER) {
            wp_enqueue_media();
        }
    }

    public function admin_styles(): void {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen || $screen->post_type !== BBT_Plugin::CPT_ORDER ) return;
        ?>
        <style>
            .column-bb_status .bbt-badge{display:inline-block;border-radius:999px;padding:2px 8px;font-size:11px;font-weight:600;line-height:1}
            .bbt-badge.pending{background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe}
            .bbt-badge.under-review{background:#fff7ed;color:#9a3412;border:1px solid #fed7aa}
            .bbt-badge.completed{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
            .bbt-badge.price-suggested{background:#fefce8;color:#854d0e;border:1px solid #fde68a}
            .bbt-badge.return{background:#fee2e2;color:#991b1b;border:1px solid #fecaca}
            .bbt-status-ctrl{margin-top:6px;display:flex;gap:6px;align-items:center;flex-wrap:wrap}
            .bbt-status-ctrl select,.bbt-status-ctrl input{font-size:12px;padding:2px 6px;max-width:140px}
            .bbt-status-ctrl .bbt-apply{padding:2px 8px}
            .bbt-status-ctrl .bbt-suggest{display:none}
            .bbt-status-ctrl.show-suggest .bbt-suggest{display:inline-block}

            /* Metabox Styles */
            .bbt-meta-table { width: 100%; border-collapse: collapse; }
            .bbt-meta-table th { text-align: left; padding: 10px; width: 30%; vertical-align: top; }
            .bbt-meta-table td { padding: 5px; }
            .bbt-meta-table input[type=text], .bbt-meta-table input[type=number] { width: 100%; max-width: 300px; }
            .bbt-section-title { font-size: 14px; font-weight: 700; margin: 20px 0 10px; border-bottom: 1px solid #ddd; padding-bottom: 5px; }
            
            .bbt-order-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
            .bbt-box { background: #f9f9f9; padding: 15px; border: 1px solid #ddd; border-radius: 5px; }
            .bbt-box h4 { margin-top: 0; border-bottom: 1px solid #eee; padding-bottom: 8px; }
            .bbt-customer-data p { margin: 0.5em 0; }
        </style>
        <?php
    }

    public function admin_list_scripts(): void {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== 'edit-' . BBT_Plugin::CPT_ORDER ) return;
        $nonce = wp_create_nonce( 'bbt_status_nonce' );
        ?>
        <script>
        (function(){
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
                    data.append('_wpnonce','<?php echo esc_js($nonce); ?>');
                    if(select.value === 'bbt-price-suggested' && suggest.value.trim()){
                        data.append('suggest', suggest.value.trim());
                    }

                    fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: data.toString() })
                        .then(r=>r.json())
                        .then(function(res){
                            if(!res || !res.ok){ alert((res && res.error) ? res.error : 'Error'); return; }
                            var badge = ctrl.parentElement.querySelector('.bbt-badge');
                            if(badge){ badge.outerHTML = res.badge_html; }
                        })
                        .catch(function(){ alert('Network error'); });
                }
                applyBtn.addEventListener('click', apply);
            });
        })();
        </script>
        <?php
    }

    public function metaboxes(): void {
        add_meta_box( 'bb_item_meta', __( 'Buyback Settings', 'buyback-toolkit' ), [ $this, 'metabox_item' ], BBT_Plugin::CPT_ITEM, 'normal', 'high' );
        add_meta_box( 'bb_order_details', __( 'Buyback Order Details', 'buyback-toolkit' ), [ $this, 'metabox_order_details' ], BBT_Plugin::CPT_ORDER, 'normal', 'high' );
        add_meta_box( 'bb_order_status',  __( 'Status & Actions', 'buyback-toolkit' ), [ $this, 'metabox_order_status' ],  BBT_Plugin::CPT_ORDER, 'side', 'high' );
    }

    public function metabox_item( $post ) {
        wp_nonce_field( 'bbt_save_' . $post->ID, 'bbt_nonce' );
        $model = get_post_meta( $post->ID, '_bb_model', true );
        $ean   = get_post_meta( $post->ID, '_bb_ean', true );
        $base  = get_post_meta( $post->ID, '_bb_base_price', true );
        $active= get_post_meta( $post->ID, '_bb_is_active', true ) === '1';

        $mult  = (array) get_post_meta( $post->ID, '_bb_multipliers', true );
        $ded   = (array) get_post_meta( $post->ID, '_bb_deductions', true );

        $prem_on    = get_post_meta( $post->ID, '_bb_premium_enabled', true ) === '1';
        $prem_lbl   = get_post_meta( $post->ID, '_bb_premium_label', true );
        $prem_desc  = get_post_meta( $post->ID, '_bb_premium_desc', true );
        $prem_adj   = get_post_meta( $post->ID, '_bb_premium_adjust', true );

        $conds = $this->p->types->condition_labels();
        $accs  = $this->p->types->accessory_labels();
        ?>
        <table class="bbt-meta-table">
            <tr>
                <th><?php _e('Device Model', 'buyback-toolkit'); ?></th>
                <td><input type="text" name="bbt[model]" value="<?php echo esc_attr($model); ?>"></td>
            </tr>
            <tr>
                <th><?php _e('EAN / Code', 'buyback-toolkit'); ?></th>
                <td><input type="text" name="bbt[ean]" value="<?php echo esc_attr($ean); ?>"></td>
            </tr>
            <tr>
                <th><?php _e('Base Price (€)', 'buyback-toolkit'); ?></th>
                <td><input type="number" step="0.01" name="bbt[base]" value="<?php echo esc_attr($base); ?>"></td>
            </tr>
            <tr>
                <th><?php _e('Active for Buyback?', 'buyback-toolkit'); ?></th>
                <td><label><input type="checkbox" name="bbt[active]" value="1" <?php checked($active); ?>> <?php _e('Yes', 'buyback-toolkit'); ?></label></td>
            </tr>
        </table>

        <div class="bbt-section-title"><?php _e('Condition Multipliers (0.0 - 1.0)', 'buyback-toolkit'); ?></div>
        <table class="bbt-meta-table">
            <?php foreach($conds as $k => $l): ?>
            <tr>
                <th><?php echo esc_html($l); ?></th>
                <td><input type="number" step="0.01" max="1" name="bbt[mult][<?php echo esc_attr($k); ?>]" value="<?php echo esc_attr($mult[$k] ?? ''); ?>" placeholder="e.g. 0.85"></td>
            </tr>
            <?php endforeach; ?>
        </table>

        <div class="bbt-section-title"><?php _e('Deductions for missing items (€)', 'buyback-toolkit'); ?></div>
        <table class="bbt-meta-table">
            <?php foreach($accs as $k => $l): ?>
            <tr>
                <th><?php echo esc_html($l); ?></th>
                <td><input type="number" step="0.01" name="bbt[deduct][<?php echo esc_attr($k); ?>]" value="<?php echo esc_attr($ded[$k] ?? ''); ?>" placeholder="e.g. 10.00"></td>
            </tr>
            <?php endforeach; ?>
        </table>

        <div class="bbt-section-title"><?php _e('Premium Service', 'buyback-toolkit'); ?></div>
        <table class="bbt-meta-table">
            <tr>
                <th><?php _e('Enable Premium Option?', 'buyback-toolkit'); ?></th>
                <td><label><input type="checkbox" name="bbt[premium_on]" value="1" <?php checked($prem_on); ?>> <?php _e('Yes', 'buyback-toolkit'); ?></label></td>
            </tr>
            <tr>
                <th><?php _e('Button Label', 'buyback-toolkit'); ?></th>
                <td><input type="text" name="bbt[premium_label]" value="<?php echo esc_attr($prem_lbl); ?>" placeholder="Premium 24-h Check"></td>
            </tr>
            <tr>
                <th><?php _e('Description', 'buyback-toolkit'); ?></th>
                <td><textarea name="bbt[premium_desc]" style="width:100%" rows="2"><?php echo esc_textarea($prem_desc); ?></textarea></td>
            </tr>
            <tr>
                <th><?php _e('Price Adjustment (€)', 'buyback-toolkit'); ?></th>
                <td><input type="number" step="0.01" name="bbt[premium_adjust]" value="<?php echo esc_attr($prem_adj); ?>" placeholder="+10 or -5"></td>
            </tr>
        </table>
        <?php
    }

    public function metabox_order_details( $post ) {
        wp_nonce_field( 'bbt_order_save_' . $post->ID, 'bbt_order_nonce' );
        
        $item_id = get_post_meta( $post->ID, '_bb_item_id', true );
        $data    = get_post_meta( $post->ID, '_bb_full_data', true );
        if ( ! is_array($data) ) $data = [];

        $inspect = get_post_meta( $post->ID, '_bb_inspection_data', true );
        if ( ! is_array($inspect) ) $inspect = [];

        $active_cond = $inspect['condition'] ?? ($data['condition'] ?? '');
        $active_acc  = $inspect['accessories'] ?? ($data['accessories'] ?? []);

        $cond_label = $data['condition_label'] ?? '-';
        if ( isset($inspect['condition']) && $inspect['condition'] !== ($data['condition']??'') ) {
            $ls = $this->p->types->condition_labels();
            $cond_label .= ' <span style="color:#d97706">(' . __('changed to:', 'buyback-toolkit') . ' ' . ($ls[$inspect['condition']]??$inspect['condition']) . ')</span>'; 
        }

        $wc_id = get_post_meta( $post->ID, '_bb_wc_order_id', true );
        $order = $wc_id ? wc_get_order($wc_id) : null;
        ?>
        <div class="bbt-order-grid">
            <div class="bbt-col-left">
                <div class="bbt-box bbt-customer-data">
                    <h4><?php _e('Customer Information', 'buyback-toolkit'); ?></h4>
                    <?php if ($order): ?>
                        <p>
                            <strong><?php echo esc_html( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ); ?></strong><br>
                            <a href="mailto:<?php echo esc_attr( $order->get_billing_email() ); ?>"><?php echo esc_html( $order->get_billing_email() ); ?></a><br>
                            <?php echo esc_html( $order->get_billing_phone() ); ?><br>
                            <?php echo esc_html( $order->get_billing_address_1() ); ?> <?php echo esc_html( $order->get_billing_address_2() ); ?><br>
                            <?php echo esc_html( $order->get_billing_postcode() . ' ' . $order->get_billing_city() ); ?>
                        </p>
                        <p style="border-top:1px solid #eee; padding-top:8px; margin-top:8px">
                            <strong><?php _e('Related WC Order:', 'buyback-toolkit'); ?></strong> 
                            <a href="<?php echo get_edit_post_link($wc_id); ?>">#<?php echo intval($wc_id); ?></a>
                        </p>
                    <?php else: ?>
                        <p><?php _e('No linked WooCommerce order found.', 'buyback-toolkit'); ?></p>
                        <?php if(!empty($data)): ?><p><em>(Legacy Data: <?php echo esc_html($data['email']??''); ?>)</em></p><?php endif; ?>
                    <?php endif; ?>

                    <h4 style="margin-top:15px"><?php _e('Payout Method', 'buyback-toolkit'); ?></h4>
                    <?php 
                    if ($order) {
                        $pm = $order->get_meta('_bbt_payout_method');
                        if ($pm === 'paypal') {
                            echo '<p><strong>PayPal:</strong> ' . esc_html($order->get_meta('_bbt_paypal_email')) . '</p>';
                        } elseif ($pm === 'bank') {
                            echo '<p><strong>Bank Transfer:</strong><br>';
                            echo __('Holder:', 'buyback-toolkit') . ' ' . esc_html($order->get_meta('_bbt_bank_holder')) . '<br>';
                            echo __('IBAN:', 'buyback-toolkit') . ' ' . esc_html($order->get_meta('_bbt_bank_iban')) . '<br>';
                            echo __('BIC:', 'buyback-toolkit') . ' ' . esc_html($order->get_meta('_bbt_bank_bic')) . '</p>';
                        } else {
                            echo '<p>Unknown method</p>';
                        }
                    }
                    ?>
                </div>

                <div class="bbt-box" style="margin-top:20px;">
                    <h4><?php _e('Device Summary', 'buyback-toolkit'); ?></h4>
                    <p><strong><?php _e('Item:', 'buyback-toolkit'); ?></strong> <?php echo esc_html(get_the_title($item_id)); ?></p>
                    <p><strong><?php _e('Customer Condition:', 'buyback-toolkit'); ?></strong> <?php echo wp_kses_post($cond_label); ?></p>
                    <?php 
                        $final_price = (float)($data['final_price']??0);
                        $sug_price   = (float) get_post_meta($post->ID, '_bb_price_suggested', true);
                    ?>
                    <p><strong><?php _e('Offer Price:', 'buyback-toolkit'); ?></strong> 
                    <?php if ( $sug_price > 0 && $sug_price != $final_price ): ?>
                        <del style="color:#888">€<?php echo number_format_i18n($final_price, 2); ?></del>
                        &nbsp;<strong style="color:#d97706">€<?php echo number_format_i18n($sug_price, 2); ?></strong>
                    <?php else: ?>
                        €<?php echo number_format_i18n($final_price, 2); ?>
                    <?php endif; ?>
                    </p>
                </div>
            </div>

            <div class="bbt-col-right">
                <div class="bbt-box">
                    <h4><?php _e('Inspection & Verification', 'buyback-toolkit'); ?></h4>
                    <p class="description"><?php _e('Verify the device condition below. Changes here will be saved as inspection data.', 'buyback-toolkit'); ?></p>
                    
                    <div style="margin-top:15px">
                        <strong><?php _e('Condition:', 'buyback-toolkit'); ?></strong><br>
                        <?php 
                        $all_conds = $this->p->types->condition_labels();
                        foreach ($all_conds as $ckey => $clabel): 
                        ?>
                        <label style="margin-right:10px; display:inline-block;">
                            <input type="radio" name="bbt_inspect[condition]" value="<?php echo esc_attr($ckey); ?>" <?php checked($active_cond, $ckey); ?>> 
                            <?php echo esc_html($clabel); ?>
                        </label><br>
                        <?php endforeach; ?>
                    </div>

                    <div style="margin-top:15px">
                        <strong><?php _e('Accessories / Checks (Uncheck if missing/failed):', 'buyback-toolkit'); ?></strong><br>
                        <?php 
                        $all_accs = $this->p->types->accessory_labels();
                        foreach ($all_accs as $akey => $alabel): 
                            $is_checked = !empty($active_acc[$akey]);
                        ?>
                        <label style="margin-right:10px; display:block;">
                            <input type="checkbox" name="bbt_inspect[accessories][<?php echo esc_attr($akey); ?>]" value="1" <?php checked($is_checked); ?>> 
                            <?php echo esc_html($alabel); ?>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="bbt-section-title"><?php _e('Offer Adjustment', 'buyback-toolkit'); ?></div>
                    <p><?php _e('If inspection differs from customer declaration, enter new price below.', 'buyback-toolkit'); ?></p>
                    
                    <?php $sug = get_post_meta($post->ID, '_bb_price_suggested', true); ?>
                    <label>
                        <strong><?php _e('Re-evaluated / Suggested Price (€):', 'buyback-toolkit'); ?></strong><br>
                        <input type="number" step="0.01" name="bbt_price_suggested" value="<?php echo esc_attr($sug); ?>" style="width:100px">
                    </label>

                    <br><br>
                    <label>
                        <strong><?php _e('Internal / Re-evaluation Note:', 'buyback-toolkit'); ?></strong><br>
                        <textarea name="bbt_reeval_notice" style="width:100%" rows="3"><?php echo esc_textarea(get_post_meta($post->ID, '_bb_reeval_notice', true)); ?></textarea>
                    </label>
                </div>
            </div>
        </div>
        <?php
    }

    public function metabox_order_status( $post ) {
        $status = get_post_status( $post->ID );
        if ( $status === 'publish' ) $status = BBT_Plugin::ST_PENDING;
        $labels = $this->p->types->status_labels();
        ?>
        <label><strong><?php _e('Current Status:', 'buyback-toolkit'); ?></strong></label>
        <select name="bbt_order_status" style="width:100%; margin-top:5px; margin-bottom:10px;">
            <?php foreach( $labels as $slug => $label ): ?>
                <option value="<?php echo esc_attr($slug); ?>" <?php selected($status, $slug); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <button class="button button-primary button-large" style="width:100%"><?php _e('Update Order', 'buyback-toolkit'); ?></button>
        <?php
    }

    public function save_item_meta( $post_id ): void {        if ( get_post_type($post_id) !== BBT_Plugin::CPT_ITEM ) return;
        if ( ! isset($_POST['bbt_nonce']) || ! wp_verify_nonce($_POST['bbt_nonce'], 'bbt_save_' . $post_id) ) return;
        if ( defined('DOING_AUTOSAVE') && DOING_AUTOSAVE ) return;
        if ( ! current_user_can('edit_post', $post_id) ) return;

        $in = isset($_POST['bbt']) ? (array)$_POST['bbt'] : [];
        update_post_meta( $post_id, '_bb_model', sanitize_text_field($in['model'] ?? '') );
        update_post_meta( $post_id, '_bb_ean', sanitize_text_field($in['ean'] ?? '') );
        update_post_meta( $post_id, '_bb_base_price', BBT_Utils::num($in['base'] ?? 0) );
        update_post_meta( $post_id, '_bb_is_active', !empty($in['active']) ? '1' : '0' );

        $mult = array_map(['BBT_Utils','num'], (array)($in['mult'] ?? []));
        $ded  = array_map(['BBT_Utils','num'], (array)($in['deduct'] ?? []));
        update_post_meta( $post_id, '_bb_multipliers', $mult );
        update_post_meta( $post_id, '_bb_deductions', $ded );

        update_post_meta( $post_id, '_bb_premium_enabled', !empty($in['premium_on']) ? '1' : '0' );
        update_post_meta( $post_id, '_bb_premium_label', sanitize_text_field($in['premium_label'] ?? '') );
        update_post_meta( $post_id, '_bb_premium_desc', wp_kses_post($in['premium_desc'] ?? '') );
        update_post_meta( $post_id, '_bb_premium_adjust', BBT_Utils::num($in['premium_adjust'] ?? 0) );
    }

    public function save_order_admin( $post_id ): void {
        if ( get_post_type($post_id) !== BBT_Plugin::CPT_ORDER ) return;
        if ( defined('DOING_AUTOSAVE') && DOING_AUTOSAVE ) return;
        if ( ! current_user_can('edit_post', $post_id) ) return;

        // Save suggested price
        if ( isset($_POST['bbt_price_suggested']) ) {
            update_post_meta( $post_id, '_bb_price_suggested', BBT_Utils::num($_POST['bbt_price_suggested']) );
        }
        
        // Save Inspection Data (Condition & Accessories edits)
        if ( isset($_POST['bbt_inspect']) ) {
            $raw_insp = (array) $_POST['bbt_inspect'];
            $inspect_data = [
                'condition' => sanitize_key($raw_insp['condition'] ?? ''),
                'accessories' => []
            ];
            // Process checkboxes
            if ( isset($raw_insp['accessories']) && is_array($raw_insp['accessories']) ) {
                foreach($raw_insp['accessories'] as $akey => $val) {
                    if ($val) $inspect_data['accessories'][$akey] = true; 
                }
            }
            update_post_meta( $post_id, '_bb_inspection_data', $inspect_data );
        }
        
        if (isset($_POST['bbt_reeval_notice'])) {
            update_post_meta($post_id, '_bb_reeval_notice', sanitize_textarea_field($_POST['bbt_reeval_notice']));
        }

        if ( isset($_POST['bbt_reevaluation_image_id']) ) {
            update_post_meta($post_id, '_bb_reevaluation_image_id', (int)$_POST['bbt_reevaluation_image_id']);
        }

        if ( ! isset($_POST['bbt_order_nonce']) || ! wp_verify_nonce($_POST['bbt_order_nonce'], 'bbt_order_save_' . $post_id) ) return;
        
        // Status Update
        if ( ! empty($_POST['bbt_order_status']) ) {
            $new_status = sanitize_key($_POST['bbt_order_status']);
            $allowed    = array_keys( $this->p->types->status_labels() );
            if ( in_array($new_status, $allowed, true) ) {
                $post = get_post($post_id);
                if ( $post && $post->post_status !== $new_status ) {
                    wp_update_post(['ID' => $post_id, 'post_status' => $new_status]);
                     if (isset($this->p->woo)) {
                        $this->p->woo->maybe_sync_wc_status($post_id, $new_status);
                    }
                }
            }
        }
    }

    public function ajax_set_status(): void {
        if ( ! current_user_can('edit_posts') ) {
            wp_send_json([ 'ok' => false, 'error' => __( 'Permission denied', 'buyback-toolkit' ) ]);
        }
        check_ajax_referer('bbt_status_nonce');

        $post_id = isset($_POST['post_id']) ? (int)$_POST['post_id'] : 0;
        $status  = sanitize_key($_POST['status'] ?? '');
        $allowed = array_keys( $this->p->types->status_labels() );

        if ( ! $post_id || get_post_type($post_id) !== BBT_Plugin::CPT_ORDER ) {
            wp_send_json([ 'ok' => false, 'error' => __( 'Invalid order', 'buyback-toolkit' ) ]);
        }
        if ( ! in_array($status, $allowed, true) ) {
            wp_send_json([ 'ok' => false, 'error' => __( 'Invalid status', 'buyback-toolkit' ) ]);
        }

        if ( $status === BBT_Plugin::ST_PRICE_SUGGESTED && isset($_POST['suggest']) ) {
            update_post_meta($post_id, '_bb_price_suggested', BBT_Utils::num($_POST['suggest']));
        }

        $cur = get_post_status($post_id);
        if ( $cur !== $status ) {
            wp_update_post([ 'ID' => $post_id, 'post_status' => $status ]);
             if (isset($this->p->woo)) {
                $this->p->woo->maybe_sync_wc_status($post_id, $status);
            }
        }

        wp_send_json([
            'ok' => true,
            'badge_html' => $this->p->types->badge_html($post_id, $status),
        ]);
    }

    public function order_columns( $cols ): array {
        return [
            'cb'         => $cols['cb'] ?? '',
            'title'      => __( 'Order', 'buyback-toolkit' ),
            'bb_device'  => __( 'Device', 'buyback-toolkit' ),
            'bb_customer'=> __( 'Customer', 'buyback-toolkit' ),
            'bb_price'   => __( 'Price', 'buyback-toolkit' ),
            'bb_payout'  => __( 'Payout', 'buyback-toolkit' ),
            'bb_status'  => __( 'Status', 'buyback-toolkit' ),
            'date'       => __( 'Date', 'buyback-toolkit' ),
        ];
    }

    public function order_column_content( $col, $post_id ): void {
        switch ($col) {
            case 'bb_device':
                $pid = (int) get_post_meta($post_id, '_bb_item_id', true);
                echo esc_html(get_the_title($pid));
                break;

            case 'bb_customer':
                $email  = get_post_meta($post_id, '_bb_customer_email', true);
                if ( $wc_id = get_post_meta($post_id, '_bb_wc_order_id', true) ) {
                    $order = wc_get_order($wc_id);
                    if($order) echo esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) . '<br><small>'.esc_html($email).'</small>';
                    else echo esc_html($email);
                } else {
                    echo esc_html($email);
                }
                break;

            case 'bb_price':
                $pr = get_post_meta($post_id, '_bb_offer_price', true);
                echo '€' . number_format_i18n((float)$pr, 2);
                break;

            case 'bb_payout':
                 $wc_id = get_post_meta($post_id, '_bb_wc_order_id', true);
                 $payout = '-';
                 if ($wc_id && function_exists('wc_get_order')) {
                     $o = wc_get_order($wc_id);
                     if($o) $payout = $o->get_meta('_bbt_payout_method');
                 }
                echo $payout ? esc_html(ucfirst($payout)) : '—';
                break;

            case 'bb_status':
                echo $this->p->types->badge_html($post_id);

                $map = $this->p->types->status_labels();
                $cur = get_post_status($post_id);
                if ($cur === 'publish') $cur = BBT_Plugin::ST_PENDING;

                echo '<div class="bbt-status-ctrl" data-postid="' . (int)$post_id . '">';
                echo '<select>';
                foreach ($map as $slug => $label) {
                    echo '<option value="' . esc_attr($slug) . '"' . selected($cur, $slug, false) . '>' . esc_html($label) . '</option>';
                }
                echo '</select>';
                echo '<input type="number" step="0.01" class="bbt-suggest" placeholder="€" />';
                echo '<button type="button" class="button button-small bbt-apply">' . esc_html__('Apply', 'buyback-toolkit') . '</button>';
                echo '</div>';
                break;
        }
    }

    public function ajax_upload_reevaluation_image(): void {
        if (!current_user_can('upload_files') || !wp_verify_nonce($_POST['nonce'] ?? '', 'bbt_upload_nonce')) {
            wp_send_json_error('Unauthorized');
        }
        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $uploadedfile = $_FILES['bbt_reevaluation_image'] ?? null;
        if (!$uploadedfile) wp_send_json_error('No file');

        $movefile = wp_handle_upload($uploadedfile, ['test_form' => false]);
        if ($movefile && !isset($movefile['error'])) {
            $attachment = [
                'post_mime_type' => $movefile['type'],
                'post_title'     => preg_replace('/\.[^.]+$/', '', basename($movefile['file'])),
                'post_content'   => '',
                'post_status'    => 'inherit'
            ];
            $attach_id = wp_insert_attachment($attachment, $movefile['file']);
            wp_send_json_success(['id' => $attach_id, 'url' => $movefile['url']]);
        }

        wp_send_json_error($movefile['error'] ?? 'Upload error');
    }
}
