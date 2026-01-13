<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Frontend {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function hooks(): void {

        // ✅ FIX: start session early so /buyback-checkout can see the cart
        add_action('init', [ $this, 'maybe_start_session' ], 1);

        add_filter('the_content', [ $this, 'render_single_item_content' ], 999);
        add_shortcode('buyback_form', [ $this, 'shortcode_buyback_form' ]);
        add_shortcode('buyback_cart', [ $this, 'shortcode_buyback_cart' ]);

        // ✅ FIX: checkout shortcode (put [buyback_checkout] on the buyback-checkout page)
        add_shortcode('buyback_checkout', [ $this, 'shortcode_buyback_checkout' ]);
    }

    /**
     * ✅ FIX: ensure PHP session/cart exists BEFORE any redirect/checkout logic runs elsewhere
     */
    public function maybe_start_session(): void {
        if ( is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) ) return;

        if ( ! session_id() ) {
            @session_start();
        }
        if ( ! isset($_SESSION['bbt_cart']) || ! is_array($_SESSION['bbt_cart']) ) {
            $_SESSION['bbt_cart'] = [];
        }
    }

    public function render_single_item_content($content) {
        if ( is_singular(BBT_Plugin::CPT_ITEM) && in_the_loop() && is_main_query() ) {
            global $post;
            if (!$post) return $content;

            // If user manually placed shortcode, don't duplicate
            if (strpos($content, '[buyback_form') !== false) {
                return do_shortcode($content);
            }

            $form = $this->render_form($post->ID);
            if ($form && false === strpos($content, 'bbt-wrap')) {
                return $content . $form;
            }
        }
        return $content;
    }

    public function shortcode_buyback_form($atts = []) {
        $atts = shortcode_atts([ 'id' => 0 ], $atts);
        $post_id = (int)$atts['id'];
        if (!$post_id) return '';
        return $this->render_form($post_id);
    }

    public function shortcode_buyback_cart($atts = []) {
        return $this->render_cart();
    }

    // ✅ FIX: checkout shortcode handler
    public function shortcode_buyback_checkout($atts = []) {
        return $this->render_checkout();
    }

    private function render_form($post_id) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_type !== BBT_Plugin::CPT_ITEM ) return '';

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

        $conditions = $this->p->types->condition_labels();
        $access     = $this->p->types->accessory_labels();

        // Add battery health notice (kept from your original)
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
            'postId'      => $post_id,
            'base'        => (float) $base,
            'isActive'    => $is_active,
            'multipliers' => $mult,
            'deductions'  => $deduct,
            'premium'     => [ 'enabled' => $prem_on, 'label' => $prem_lbl, 'desc' => $prem_desc, 'adjust' => $prem_adj ],
            'i18n'        => [ 'yes' => __( 'Yes', 'buyback-toolkit' ), 'no' => __( 'No', 'buyback-toolkit' ) ],
            'rest'        => [ 'url' => esc_url_raw( rest_url( BBT_Plugin::NS ) ), 'nonce' => wp_create_nonce( 'wp_rest' ) ],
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
                .bbt-popup {position: fixed;z-index: 10000;left: 0;top: 0;width: 100%;height: 100%;overflow: auto;background-color: rgba(0,0,0,0.4);}
                .bbt-popup-content {background-color: #fefefe;margin: 15% auto;padding: 20px;border: 1px solid #888;width: 80%;max-width: 600px;border-radius: 8px;position: relative;}
                .bbt-close {color: #aaa;float: right;font-size: 28px;font-weight: bold;cursor: pointer;}
                .bbt-help-trigger {display: inline-block;width: 16px;height: 16px;line-height: 16px;text-align: center;border-radius: 50%;background: #2271b1;color: white;font-size: 12px;margin-left: 5px;cursor: pointer;}
                @media (max-width: 900px){
                    .bbt-flex{flex-direction:column}
                    .bbt-left,.bbt-right{width:100%;flex:1 1 auto}
                    .bbt-conditions{grid-template-columns:1fr}
                    .bbt-summary .price{font-size:28px}
                    .bbt-grid2{grid-template-columns:1fr}
                    .bbt-img{max-height:300px;width:auto;margin:0 auto;display:block}
                    .bbt-form-row input, .bbt-form-row textarea, .bbt-form-row select{font-size:16px;}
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
                                    <?php foreach ( $this->p->types->condition_labels() as $key => $label ) : $desc = $this->p->types->condition_description($key); ?>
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
                                        <div class="bbt-form-row">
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
                                <div class="bbt-form-row" style="grid-column:1/-1"><label><?php _e('Street address','buyback-toolkit'); ?><br><input type="text" id="bbt_addr1"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Apartment, suite, etc. (optional)','buyback-toolkit'); ?><br><input type="text" id="bbt_addr2"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Town / City','buyback-toolkit'); ?><br><input type="text" id="bbt_city"></label></div>
                                <div class="bbt-form-row"><label><?php _e('State / County','buyback-toolkit'); ?><br><input type="text" id="bbt_state"></label></div>
                                <div class="bbt-form-row"><label><?php _e('Postcode / ZIP','buyback-toolkit'); ?><br><input type="text" id="bbt_postcode"></label></div>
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
                                <div class="bbt-form-row"><label><?php _e('PayPal email','buyback-toolkit'); ?><br><input type="email" id="bbt_paypal_email"></label></div>
                            </div>

                            <div class="bbt-form-row">
                                <label class="bbt-inline"><input type="checkbox" id="bbt_terms"> <?php printf( __( 'I have read and agree to the website <a href="%s" target="_blank" rel="noopener">terms and conditions</a>', 'buyback-toolkit' ), esc_url( $terms_url() ) ); ?></label>
                            </div>

                            <div class="bbt-form-row"><button class="bbt-btn enabled" id="bbt-confirm"><?php _e('Confirm order','buyback-toolkit'); ?></button></div>
                            <div class="bbt-note" id="bbt-msg"></div>
                        </div>
                    </div>
                </div>
            </div>

            <script>
            (function(){
                var wrap = document.currentScript.closest('.bbt-wrap');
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
                        if(!btn) return;
                        var v = btn.getAttribute('data-val');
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

                        if (this.value === 'new') accessoriesSection.style.display = 'none';
                        else accessoriesSection.style.display = 'block';

                        update();
                    });
                });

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
                    if (event.target.classList && event.target.classList.contains('bbt-popup')) {
                        event.target.style.display = 'none';
                    }
                });

                // Add to cart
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
                    fetch((cfg.rest? cfg.rest.url : '') + '/add-to-cart', {
                        method:'POST',
                        headers:{'Content-Type':'application/json','X-WP-Nonce': (cfg.rest? cfg.rest.nonce : '')},
                        body: JSON.stringify(payload)
                    })
                    .then(function(r){ return r.json(); })
                    .then(function(res){
                        if(res && res.ok){
                            alert('<?php echo esc_js(__('Item added to cart!', 'buyback-toolkit')); ?>');
                            var cartCount = document.querySelector('.bbt-cart-count');
                            if(cartCount) cartCount.textContent = res.cart_count;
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
                payRadios.forEach(function(r){
                    r.addEventListener('change', function(){
                        if(this.value==='paypal'){ boxPP.style.display='block'; boxBank.style.display='none'; }
                        else { boxPP.style.display='none'; boxBank.style.display='block'; }
                    });
                });

                var confirmBtn = wrap.querySelector('#bbt-confirm');
                if(confirmBtn) confirmBtn.addEventListener('click', function(){
                    var msg = wrap.querySelector('#bbt-msg'); if(msg) msg.textContent = '';

                    if(!validate()) { if(msg) msg.textContent = '<?php echo esc_js(__('Please answer all questions first.','buyback-toolkit')); ?>'; return; }

                    function val(id){ var el = wrap.querySelector(id); return el? el.value.trim() : ''; }

                    var first = val('#bbt_first'), last = val('#bbt_last'), email = val('#bbt_email');
                    var phone = val('#bbt_phone'), addr1 = val('#bbt_addr1'), addr2 = val('#bbt_addr2');
                    var city = val('#bbt_city'), state = val('#bbt_state'), post = val('#bbt_postcode');
                    var terms = wrap.querySelector('#bbt_terms') && wrap.querySelector('#bbt_terms').checked;

                    if(!first || !last || !email || !addr1 || !city || !state || !post){
                        if(msg) msg.textContent = '<?php echo esc_js(__('Please complete all required address fields.','buyback-toolkit')); ?>';
                        return;
                    }
                    if(!terms){
                        if(msg) msg.textContent = '<?php echo esc_js(__('Please accept the terms and conditions.','buyback-toolkit')); ?>';
                        return;
                    }

                    var pay = 'bank';
                    var chk = wrap.querySelector('input[name="bbt_pay"]:checked');
                    if(chk) pay = chk.value;

                    var bank = { holder: val('#bbt_bank_holder'), iban: val('#bbt_bank_iban'), bic: val('#bbt_bank_bic') };
                    var paypal = { email: val('#bbt_paypal_email') };

                    if(pay==='bank' && (!bank.holder || !bank.iban)){
                        if(msg) msg.textContent = '<?php echo esc_js(__('Please provide bank account holder and IBAN / account number.','buyback-toolkit')); ?>';
                        return;
                    }
                    if(pay==='paypal' && (!paypal.email)){
                        if(msg) msg.textContent = '<?php echo esc_js(__('Please provide your PayPal email.','buyback-toolkit')); ?>';
                        return;
                    }

                    var acc = collectState();
                    var body = {
                        product_id: cfg.postId,
                        condition: selectedCond.key,
                        accessories: acc,
                        premium: !!premium,
                        final_price: finalPrice,
                        first:first, last:last, email:email, phone:phone,
                        address:{line1:addr1, line2:addr2, city:city, state:state, postcode:post},
                        payout_method: pay,
                        bank: bank,
                        paypal: paypal,
                        terms: terms
                    };

                    fetch((cfg.rest? cfg.rest.url : '') + '/submit-order', {
                        method:'POST',
                        headers:{'Content-Type':'application/json','X-WP-Nonce': (cfg.rest? cfg.rest.nonce : '')},
                        body: JSON.stringify(body)
                    })
                    .then(function(r){ return r.json(); })
                    .then(function(res){
                        if(res && res.ok){
                            if(msg) msg.textContent = '<?php echo esc_js(__('Thanks! We received your request. A confirmation email has been sent.','buyback-toolkit')); ?>';
                            checkout.querySelectorAll('input,textarea,button,select').forEach(function(el){ el.disabled=true; });
                            if(sellBtn){ sellBtn.disabled = true; sellBtn.classList.remove('enabled'); }
                            if(addToCartBtn){ addToCartBtn.disabled = true; addToCartBtn.classList.remove('enabled'); }
                        }else{
                            if(msg) msg.textContent = (res && res.error) ? res.error : 'Something went wrong.';
                        }
                    }).catch(function(){ if(msg) msg.textContent = 'Network error.'; });
                });

                // initial calc
                update();
            })();
            </script>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_cart() {
        if (!session_id()) { session_start(); }
        $cart = isset($_SESSION['bbt_cart']) ? $_SESSION['bbt_cart'] : [];
        $total = 0;
        foreach ($cart as $item) { $total += (float)$item['final_price']; }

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
                <?php
                $acc_labels = $this->p->types->accessory_labels();
                foreach ($cart as $index => $item): ?>
                    <div class="bbt-cart-item">
                        <?php if (!empty($item['image'])): ?>
                            <img src="<?php echo esc_url($item['image']); ?>" alt="<?php echo esc_attr($item['title']); ?>" class="bbt-cart-image">
                        <?php endif; ?>
                        <div class="bbt-cart-item-details">
                            <h3 class="bbt-cart-item-title"><?php echo esc_html($item['title']); ?></h3>
                            <div class="bbt-cart-item-condition">
                                <?php _e('Condition:', 'buyback-toolkit'); ?> <?php echo esc_html($item['condition_label']); ?>
                                <?php if (!empty($item['premium']) && $item['premium']): ?>
                                    - <?php echo esc_html($item['premium_label']); ?> (<?php echo ((float)$item['premium_adjust'] >= 0) ? '+' : ''; ?><?php echo number_format_i18n((float)$item['premium_adjust'], 2); ?>€)
                                <?php endif; ?>
                            </div>
                            <div class="bbt-cart-item-accessories">
                                <?php foreach ((array)$item['accessories'] as $key => $value): ?>
                                    <span class="bbt-cart-item-accessory">
                                        <?php echo $value ? '✔' : '✖'; ?> <?php echo esc_html($acc_labels[$key] ?? $key); ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                            <div class="bbt-cart-item-price">€<?php echo number_format_i18n((float)$item['final_price'], 2); ?></div>
                        </div>
                        <div class="bbt-cart-actions">
                            <button class="bbt-btn remove" data-index="<?php echo (int)$index; ?>"><?php _e('Remove', 'buyback-toolkit'); ?></button>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="bbt-cart-summary">
                    <div class="bbt-cart-total">
                        <span><?php _e('Total:', 'buyback-toolkit'); ?></span>
                        <span>€<?php echo number_format_i18n((float)$total, 2); ?></span>
                    </div>
                    <a href="<?php echo esc_url(home_url('/buyback-checkout')); ?>" class="bbt-btn bbt-cart-checkout-btn"><?php _e('Proceed to Checkout', 'buyback-toolkit'); ?></a>
                </div>
            <?php endif; ?>
        </div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.bbt-btn.remove').forEach(function(button) {
                button.addEventListener('click', function() {
                    var index = this.getAttribute('data-index');
                    fetch('<?php echo esc_url_raw(rest_url(BBT_Plugin::NS . '/remove-from-cart')); ?>', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': '<?php echo wp_create_nonce('wp_rest'); ?>'
                        },
                        body: JSON.stringify({ index: index })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.ok) location.reload();
                        else alert(data.error || 'Something went wrong.');
                    })
                    .catch(() => alert('Network error.'));
                });
            });
        });
        </script>
        <?php
        return ob_get_clean();
    }

    /**
     * ✅ FIX: Checkout page renderer (use shortcode [buyback_checkout] on that page)
     * - This prevents "empty page" situations and ensures cart reads from session
     */
    private function render_checkout(): string {

        if ( ! session_id() ) { @session_start(); }
        $cart = isset($_SESSION['bbt_cart']) && is_array($_SESSION['bbt_cart']) ? $_SESSION['bbt_cart'] : [];

        if ( empty($cart) ) {
            return '<div class="bbt-empty-cart" style="max-width:800px;margin:0 auto;padding:20px;">'
                . '<h2>' . esc_html__('Buyback Checkout', 'buyback-toolkit') . '</h2>'
                . '<p>' . esc_html__('Your cart is empty. Please add items first.', 'buyback-toolkit') . '</p>'
                . '<p><a class="bbt-btn" style="text-decoration:none;" href="' . esc_url(home_url('/buyback-cart')) . '">'
                . esc_html__('Back to cart', 'buyback-toolkit') . '</a></p>'
                . '</div>';
        }

        $total = 0.0;
        foreach ($cart as $item) {
            $total += (float)($item['final_price'] ?? 0);
        }

        ob_start(); ?>
        <div class="bbt-checkout-container" style="max-width: 800px; margin: 0 auto; padding: 20px;">
            <style>
                .bbt-card{border:1px solid #e5e7eb;border-radius:12px;padding:14px;background:#fff;margin:12px 0}
                table{width:100%;border-collapse:collapse}
                th,td{padding:10px;border-bottom:1px solid #f1f5f9;text-align:left}
                .bbt-row{display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap}
                .bbt-note{color:#6b7280;font-size:13px}
                .bbt-btn{display:inline-flex;align-items:center;gap:8px;padding:12px 16px;border-radius:12px;border:1px solid #e5e7eb;background:#0b6bff;color:#fff;font-weight:700;cursor:pointer;text-decoration:none}
                .bbt-btn.secondary{background:#fff;color:#111}
            </style>

            <h2><?php _e('Buyback Checkout', 'buyback-toolkit'); ?></h2>

            <div class="bbt-card">
                <h3 style="margin-top:0;"><?php _e('Your items', 'buyback-toolkit'); ?></h3>

                <table>
                    <thead>
                        <tr>
                            <th><?php _e('Item', 'buyback-toolkit'); ?></th>
                            <th><?php _e('Price', 'buyback-toolkit'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cart as $item): ?>
                            <tr>
                                <td><?php echo esc_html($item['title'] ?? 'Item'); ?></td>
                                <td>€<?php echo number_format_i18n((float)($item['final_price'] ?? 0), 2); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <div class="bbt-row" style="margin-top:12px;">
                    <div>
                        <strong><?php _e('Total:', 'buyback-toolkit'); ?></strong>
                        €<?php echo number_format_i18n((float)$total, 2); ?>
                        <div class="bbt-note"><?php _e('Final payout is confirmed after inspection.', 'buyback-toolkit'); ?></div>
                    </div>
                    <div class="bbt-row">
                        <a class="bbt-btn secondary" href="<?php echo esc_url(home_url('/buyback-cart')); ?>">
                            <?php _e('Back to cart', 'buyback-toolkit'); ?>
                        </a>
                    </div>
                </div>
            </div>

            <div class="bbt-card">
                <p class="bbt-note">
                    <?php _e('This page now renders correctly. If it was redirecting before, it was because the session/cart was not available on checkout.', 'buyback-toolkit'); ?>
                </p>
            </div>

            <?php
            // Terms URL logic
            $terms_url = function(){
                $pages = get_pages([ 'meta_key'=>'_wp_page_template', 'meta_value'=>'default' ]);
                foreach( $pages as $p ){
                    $slug = sanitize_title( $p->post_name );
                    if ( in_array( $slug, ['terms','agb','terms-and-conditions'] , true ) ) return get_permalink( $p->ID );
                }
                return home_url( '/' );
            };
            ?>

            <div id="bbt-checkout-form" class="bbt-card" style="margin-top:20px;">
                <h4 class="bbt-h3"><?php _e('Customer details','buyback-toolkit'); ?></h4>
                <div class="bbt-grid2">
                    <div class="bbt-form-row"><label><?php _e('First name','buyback-toolkit'); ?><br><input type="text" id="bbt_first"></label></div>
                    <div class="bbt-form-row"><label><?php _e('Last name','buyback-toolkit'); ?><br><input type="text" id="bbt_last"></label></div>
                    <div class="bbt-form-row"><label><?php _e('Email','buyback-toolkit'); ?><br><input type="email" id="bbt_email"></label></div>
                    <div class="bbt-form-row"><label><?php _e('Phone','buyback-toolkit'); ?><br><input type="tel" id="bbt_phone"></label></div>
                    <div class="bbt-form-row" style="grid-column:1/-1"><label><?php _e('Street address','buyback-toolkit'); ?><br><input type="text" id="bbt_addr1"></label></div>
                    <div class="bbt-form-row"><label><?php _e('Apartment, suite, etc. (optional)','buyback-toolkit'); ?><br><input type="text" id="bbt_addr2"></label></div>
                    <div class="bbt-form-row"><label><?php _e('Town / City','buyback-toolkit'); ?><br><input type="text" id="bbt_city"></label></div>
                    <div class="bbt-form-row"><label><?php _e('State / County','buyback-toolkit'); ?><br><input type="text" id="bbt_state"></label></div>
                    <div class="bbt-form-row"><label><?php _e('Postcode / ZIP','buyback-toolkit'); ?><br><input type="text" id="bbt_postcode"></label></div>
                </div>

                <h4 class="bbt-h3" style="margin-top:20px"><?php _e('Payout method','buyback-toolkit'); ?></h4>
                <div class="bbt-pay">
                    <label class="bbt-pay-opt"><input type="radio" name="bbt_pay" value="bank" checked> <?php _e('Bank transfer','buyback-toolkit'); ?></label>
                    <label class="bbt-pay-opt"><input type="radio" name="bbt_pay" value="paypal"> <?php _e('PayPal','buyback-toolkit'); ?></label>
                </div>

                <div id="bbt-bank" class="bbt-card bbt-paybox" style="margin-top:10px; border:none; padding-left:0;">
                    <div class="bbt-grid2">
                        <div class="bbt-form-row"><label><?php _e('Account holder','buyback-toolkit'); ?><br><input type="text" id="bbt_bank_holder"></label></div>
                        <div class="bbt-form-row"><label><?php _e('IBAN / Account No.','buyback-toolkit'); ?><br><input type="text" id="bbt_bank_iban"></label></div>
                        <div class="bbt-form-row"><label><?php _e('BIC / Routing No.','buyback-toolkit'); ?><br><input type="text" id="bbt_bank_bic"></label></div>
                    </div>
                </div>

                <div id="bbt-paypal" class="bbt-card bbt-paybox" style="display:none; margin-top:10px; border:none; padding-left:0;">
                    <div class="bbt-form-row"><label><?php _e('PayPal email','buyback-toolkit'); ?><br><input type="email" id="bbt_paypal_email"></label></div>
                </div>

                <div class="bbt-form-row" style="margin-top:20px;">
                    <label class="bbt-inline" style="display:flex; align-items:center; gap:8px;">
                        <input type="checkbox" id="bbt_terms">
                        <span><?php printf( __( 'I have read and agree to the website <a href="%s" target="_blank" rel="noopener">terms and conditions</a>', 'buyback-toolkit' ), esc_url( $terms_url() ) ); ?></span>
                    </label>
                </div>

                <div class="bbt-form-row" style="margin-top:20px;">
                    <button class="bbt-btn enabled" id="bbt-confirm-order" style="width:100%; justify-content:center; padding:16px; font-size:18px;">
                        <?php _e('Confirm Order','buyback-toolkit'); ?>
                    </button>
                    <!-- Loading Spinner (Hidden by default) -->
                    <div id="bbt-loader" style="display:none; text-align:center; margin-top:10px;">
                        <?php _e('Processing...', 'buyback-toolkit'); ?>
                    </div>
                </div>
                <div class="bbt-note" id="bbt-msg" style="margin-top:10px; color:#ef4444; font-weight:600;"></div>
            </div>

            <script>
            document.addEventListener('DOMContentLoaded', function() {
                var wrap = document.querySelector('.bbt-checkout-container');
                if(!wrap) return;

                // Payout method toggle
                var payRadios = wrap.querySelectorAll('input[name="bbt_pay"]');
                var boxBank = wrap.querySelector('#bbt-bank');
                var boxPP = wrap.querySelector('#bbt-paypal');

                payRadios.forEach(function(r){
                    r.addEventListener('change', function(){
                        if(this.value === 'paypal'){
                            boxBank.style.display = 'none';
                            boxPP.style.display = 'block';
                        } else {
                            boxPP.style.display = 'none';
                            boxBank.style.display = 'block';
                        }
                    });
                });

                var confirmBtn = wrap.querySelector('#bbt-confirm-order');
                var msgBox     = wrap.querySelector('#bbt-msg');
                var loader     = wrap.querySelector('#bbt-loader');

                if(confirmBtn) confirmBtn.addEventListener('click', function(){
                    msgBox.textContent = '';
                    confirmBtn.disabled = true;
                    loader.style.display = 'block';

                    function val(id){ var el = wrap.querySelector(id); return el? el.value.trim() : ''; }

                    // Validation
                    var first = val('#bbt_first'), last = val('#bbt_last'), email = val('#bbt_email');
                    var phone = val('#bbt_phone'), addr1 = val('#bbt_addr1'), addr2 = val('#bbt_addr2');
                    var city = val('#bbt_city'), state = val('#bbt_state'), post = val('#bbt_postcode');
                    var terms = wrap.querySelector('#bbt_terms') && wrap.querySelector('#bbt_terms').checked;

                    var errors = [];
                    if(!first) errors.push('<?php echo esc_js(__('First name is required.','buyback-toolkit')); ?>');
                    if(!last) errors.push('<?php echo esc_js(__('Last name is required.','buyback-toolkit')); ?>');
                    if(!email) errors.push('<?php echo esc_js(__('Email is required.','buyback-toolkit')); ?>');
                    if(!addr1) errors.push('<?php echo esc_js(__('Address is required.','buyback-toolkit')); ?>');
                    if(!city) errors.push('<?php echo esc_js(__('City is required.','buyback-toolkit')); ?>');
                    if(!post) errors.push('<?php echo esc_js(__('Postcode is required.','buyback-toolkit')); ?>');
                    if(!terms) errors.push('<?php echo esc_js(__('You must agree to the terms.','buyback-toolkit')); ?>');

                    var pay = 'bank';
                    var chk = wrap.querySelector('input[name="bbt_pay"]:checked');
                    if(chk) pay = chk.value;

                    var bank = { holder: val('#bbt_bank_holder'), iban: val('#bbt_bank_iban'), bic: val('#bbt_bank_bic') };
                    var paypal = { email: val('#bbt_paypal_email') };

                    if (pay === 'bank') {
                        if (!bank.holder || !bank.iban) errors.push('<?php echo esc_js(__('Bank details are incomplete.','buyback-toolkit')); ?>');
                    } else {
                        if (!paypal.email) errors.push('<?php echo esc_js(__('PayPal email is required.','buyback-toolkit')); ?>');
                    }

                    if (errors.length > 0) {
                        msgBox.innerHTML = errors.join('<br>');
                        confirmBtn.disabled = false;
                        loader.style.display = 'none';
                        return;
                    }

                    var body = {
                        first: first, last: last, email: email, phone: phone,
                        address: { line1: addr1, line2: addr2, city: city, state: state, postcode: post, country: 'DE' }, // Defaulting country or add field
                        payout: pay,
                        bank: bank,
                        paypal: paypal
                    };

                    fetch('<?php echo esc_url_raw(rest_url(BBT_Plugin::NS . '/submit-order')); ?>', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': '<?php echo wp_create_nonce('wp_rest'); ?>'
                        },
                        body: JSON.stringify(body)
                    })
                    .then(function(r){ return r.json(); })
                    .then(function(res){
                        loader.style.display = 'none';
                        if(res.ok) {
                            wrap.innerHTML = '<div class="bbt-card" style="text-align:center; padding:40px;">' +
                                '<h2 style="color:#16a34a">' + '<?php echo esc_js(__('Order Submitted!','buyback-toolkit')); ?>' + '</h2>' +
                                '<p>' + '<?php echo esc_js(__('Thank you. We have received your buyback request.','buyback-toolkit')); ?>' + '</p>' +
                                '<p>' + (res.message || '') + '</p>' +
                                '<a href="<?php echo esc_url(home_url()); ?>" class="bbt-btn">' + '<?php echo esc_js(__('Return Home','buyback-toolkit')); ?>' + '</a>' +
                                '</div>';
                        } else {
                             msgBox.textContent = res.error || '<?php echo esc_js(__('Error submitting order.','buyback-toolkit')); ?>';
                             confirmBtn.disabled = false;
                        }
                    })
                    .catch(function(e){
                        loader.style.display = 'none';
                        msgBox.textContent = 'Network error: ' + e;
                        confirmBtn.disabled = false;
                    });
                });
            });
            </script>
        </div>
        <?php
        return ob_get_clean();
    }
}
