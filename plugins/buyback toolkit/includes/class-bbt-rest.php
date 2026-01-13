<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_REST {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function hooks(): void {
        add_action('rest_api_init', [ $this, 'rest_endpoints' ]);
    }

    public function rest_endpoints(): void {
        register_rest_route( BBT_Plugin::NS, '/calc-price', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_calc_price' ],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route( BBT_Plugin::NS, '/add-to-cart', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_add_to_cart' ],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route( BBT_Plugin::NS, '/remove-from-cart', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_remove_from_cart' ],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route( BBT_Plugin::NS, '/get-cart', [
            'methods'  => 'GET',
            'callback' => [ $this, 'api_get_cart' ],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route( BBT_Plugin::NS, '/submit-order', [
            'methods'  => 'POST',
            'callback' => [ $this, 'api_submit_order' ],
            'permission_callback' => '__return_true',
        ]);
    }

    public function api_calc_price( WP_REST_Request $req ) {
        $product_id = (int)$req->get_param('product_id');
        $cond_key   = sanitize_key((string)$req->get_param('condition'));
        $acc        = (array)$req->get_param('accessories');
        $premium    = (bool)$req->get_param('premium');

        $price = $this->p->pricing->calculate_price($product_id, $cond_key, $acc, $premium);
        return rest_ensure_response(['price' => $price]);
    }

    public function api_add_to_cart( WP_REST_Request $req ) {
        $this->p->cart->init_cart_session();

        $product_id = (int)$req->get_param('product_id');
        $is_active  = get_post_meta($product_id, '_bb_is_active', true) === '1';
        if (!$is_active) {
            return new WP_REST_Response(['ok'=>false,'error'=>__('This device is currently unavailable for buyback.','buyback-toolkit')], 400);
        }

        $item = [
            'product_id'      => $product_id,
            'condition'       => sanitize_key((string)$req->get_param('condition')),
            'condition_label' => sanitize_text_field((string)$req->get_param('condition_label')),
            'accessories'     => (array)$req->get_param('accessories'),
            'premium'         => (bool)$req->get_param('premium'),
            'premium_label'   => sanitize_text_field((string)$req->get_param('premium_label')),
            'premium_adjust'  => (float)$req->get_param('premium_adjust'),
            'final_price'     => (float)$req->get_param('final_price'),
            'title'           => sanitize_text_field((string)$req->get_param('title')),
            'image'           => esc_url_raw((string)$req->get_param('image')),
            'added_at'        => time(),
        ];

        $this->p->cart->add_item($item);

        return rest_ensure_response([
            'ok' => true,
            'cart_count' => $this->p->cart->count(),
            'message' => __('Item added to cart','buyback-toolkit')
        ]);
    }

    public function api_remove_from_cart( WP_REST_Request $req ) {
        $this->p->cart->init_cart_session();
        $index = (int)$req->get_param('index');

        if (!$this->p->cart->remove_index($index)) {
            return new WP_REST_Response(['ok'=>false,'error'=>__('Invalid item index','buyback-toolkit')], 400);
        }

        return rest_ensure_response([
            'ok' => true,
            'cart_count' => $this->p->cart->count(),
            'message' => __('Item removed from cart','buyback-toolkit')
        ]);
    }

    public function api_get_cart( WP_REST_Request $req ) {
        return rest_ensure_response([
            'ok' => true,
            'cart' => $this->p->cart->get_cart(),
            'total' => $this->p->cart->total(),
            'count' => $this->p->cart->count(),
        ]);
    }

    public function api_submit_order( WP_REST_Request $req ) {
        $this->p->cart->init_cart_session();
        $cart = $this->p->cart->get_cart();

        if ( empty($cart) ) {
            return new WP_REST_Response(['ok'=>false,'error'=>__('Cart is empty.','buyback-toolkit')], 400);
        }

        // Basic validation
        $first = sanitize_text_field($req->get_param('first'));
        $last  = sanitize_text_field($req->get_param('last'));
        $email = sanitize_email($req->get_param('email'));

        if ( !$first || !$last || !$email ) {
            return new WP_REST_Response(['ok'=>false,'error'=>__('Missing required fields.','buyback-toolkit')], 400);
        }

        $customer = [
            'first' => $first,
            'last'  => $last,
            'email' => $email,
            'phone' => sanitize_text_field($req->get_param('phone')),
            'address' => (array)$req->get_param('address'),
            'payout'  => sanitize_text_field($req->get_param('payout')),
            'bank'    => (array)$req->get_param('bank'),
            'paypal'  => (array)$req->get_param('paypal'),
        ];

        // 1. Create CPT Orders for each item
        $cpt_ids = [];
        $processed_cart = [];

        foreach ($cart as $item) {
            $post_data = [
                'post_type'   => BBT_Plugin::CPT_ORDER,
                'post_status' => 'publish', // or 'pending' if mapped to WP status, otherwise default to publish + custom status
                'post_title'  => sprintf('Order %s - %s %s', date('Y-m-d'), $first, $last),
            ];
            $pid = wp_insert_post($post_data);
            if ( is_wp_error($pid) ) continue;
            
            // Set initial custom status
            // Assuming BBT_Plugin::ST_PENDING is a string value for the status meta or post_status if regestered
            // If they are registered post statuses (which they are in bbt-types), we can use it in post_data if 'publish' is not forced.
            // Let's manually set the meta or status if needed.
            if ( defined('BBT_Plugin::ST_PENDING') ) {
                 // Try to set post status? Or meta. Usually these systems use post_status.
                 // In bbt-types.php: register_statuses() loops keys.
                 // Let's assume ST_PENDING is a valid post status slug.
                 wp_update_post(['ID'=>$pid, 'post_status' => BBT_Plugin::ST_PENDING]);
            }

            // Meta
            update_post_meta($pid, '_bb_item_id', $item['product_id']);
            update_post_meta($pid, '_bb_condition', $item['condition']);
            update_post_meta($pid, '_bb_offer_price', $item['final_price']);
            update_post_meta($pid, '_bb_customer_email', $email);
            update_post_meta($pid, '_bb_full_data', $item);

            $item['cpt_id'] = $pid;
            $processed_cart[] = $item;
            $cpt_ids[] = $pid;
        }

        if ( empty($processed_cart) ) {
             return new WP_REST_Response(['ok'=>false,'error'=>__('Failed to create order records.','buyback-toolkit')], 500);
        }

        // 2. Create Combined WC Order
        $wc_order_id = $this->p->woo->wc_create_combined_order($processed_cart, $customer);

        // 3. Link back
        foreach ($cpt_ids as $pid) {
            update_post_meta($pid, '_bb_wc_order_id', $wc_order_id);
        }

        // 4. Clear cart
        $this->p->cart->clear();

        return rest_ensure_response([
            'ok' => true, 
            'message' => __('Order successfully placed. Check your email for shipping label.','buyback-toolkit'),
            'order_id' => $wc_order_id
        ]);
    }
}
