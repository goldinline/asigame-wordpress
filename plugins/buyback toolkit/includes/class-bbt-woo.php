<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Woo {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function hooks(): void {
        add_action( 'init', [ $this, 'maybe_setup_wc' ], 20 );
        add_filter( 'woocommerce_shipstation_export_statuses', [ $this, 'shipstation_statuses' ] );
    }

    public function maybe_setup_wc(): void {
        if ( ! class_exists('WooCommerce') || ! class_exists('WC_Product_Simple') ) return;

        $pid = (int) get_option( BBT_Plugin::OPT_WC_PRODUCT_ID );
        if ( $pid && get_post_status($pid) ) return;

        $product = new WC_Product_Simple();
        $product->set_name( __( 'Buyback Mail-in', 'buyback-toolkit' ) );
        $product->set_status( 'private' );
        $product->set_catalog_visibility( 'hidden' );
        $product->set_regular_price( 0 );
        $product->set_price( 0 );
        $product->set_tax_status( 'none' );
        $product->set_sold_individually( true );
        $product->set_virtual( false );
        $product->set_manage_stock( false );
        $product->set_weight( '0.1' );
        $product->save();

        update_option( BBT_Plugin::OPT_WC_PRODUCT_ID, $product->get_id() );
    }

    public function shipstation_statuses( $statuses ) {
        if ( ! is_array($statuses) ) $statuses = [];
        $statuses[] = 'on-hold';
        $statuses[] = 'processing';
        $statuses[] = 'completed';
        return array_values(array_unique($statuses));
    }

    public function wc_create_buyback_order( int $cpt_order_id, array $payload ): int {
        if ( ! function_exists('wc_create_order') ) return 0;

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

        $order = wc_create_order(['status' => 'on-hold']);
        $order->set_created_via('buyback_toolkit');
        $order->set_customer_note(sprintf('Buyback CPT Order #%d', $cpt_order_id));
        $order->set_address($billing, 'billing');
        $order->set_address($shipping, 'shipping');

        $prod_id = (int) get_option( BBT_Plugin::OPT_WC_PRODUCT_ID );
        if ( $prod_id && ($product = wc_get_product($prod_id)) ) {
            $order->add_product($product, 1);
        } else {
            $item = new WC_Order_Item_Product();
            $item->set_name( __( 'Buyback Mail-in', 'buyback-toolkit' ) );
            $item->set_quantity(1);
            $order->add_item($item);
        }

        $ship = new WC_Order_Item_Shipping();
        $ship->set_method_title( __( 'Prepaid Return Label', 'buyback-toolkit' ) );
        $ship->set_total(0);
        $order->add_item($ship);

        $order->update_meta_data('_bbt_cpt_order_id', $cpt_order_id);
        $order->update_meta_data('_bbt_device_post', (int)($payload['product_id'] ?? 0));
        $order->update_meta_data('_bbt_condition', sanitize_key($payload['condition'] ?? ''));
        $order->update_meta_data('_bbt_accessories', wp_json_encode($payload['accessories'] ?? []));
        $order->update_meta_data('_bbt_premium', !empty($payload['premium']) ? '1' : '0');
        $order->update_meta_data('_bbt_offer_price', BBT_Utils::num($payload['price'] ?? 0));
        $order->update_meta_data('_bbt_payout_method', sanitize_text_field($payload['payout'] ?? ''));

        if ( ($payload['payout'] ?? '') === 'bank' ) {
            $order->update_meta_data('_bbt_bank_holder', sanitize_text_field($payload['bank']['holder'] ?? ''));
            $order->update_meta_data('_bbt_bank_iban', sanitize_text_field($payload['bank']['iban'] ?? ''));
            $order->update_meta_data('_bbt_bank_bic', sanitize_text_field($payload['bank']['bic'] ?? ''));
        } else {
            $order->update_meta_data('_bbt_paypal_email', sanitize_email($payload['paypal']['email'] ?? ''));
        }

        $order->calculate_totals();
        $order->save();

        return (int) $order->get_id();
    }

    public function wc_create_combined_order( array $cart_items, array $customer ): int {
        if ( ! function_exists('wc_create_order') ) return 0;

        $billing = [
            'first_name' => $customer['first'] ?? '',
            'last_name'  => $customer['last'] ?? '',
            'email'      => $customer['email'] ?? '',
            'phone'      => $customer['phone'] ?? '',
            'address_1'  => $customer['address']['line1'] ?? '',
            'address_2'  => $customer['address']['line2'] ?? '',
            'city'       => $customer['address']['city'] ?? '',
            'state'      => $customer['address']['state'] ?? '',
            'postcode'   => $customer['address']['postcode'] ?? '',
            'country'    => $customer['address']['country'] ?? ( function_exists('WC') ? WC()->countries->get_base_country() : '' ),
        ];
        $shipping = $billing;

        $order = wc_create_order(['status' => 'on-hold']);
        $order->set_created_via('buyback_toolkit');
        $order->set_customer_note(__('Buyback Order with multiple items.', 'buyback-toolkit'));
        $order->set_address($billing, 'billing');
        $order->set_address($shipping, 'shipping');

        $prod_id = (int) get_option( BBT_Plugin::OPT_WC_PRODUCT_ID );
        $product = ($prod_id) ? wc_get_product($prod_id) : null;

        $total_offer = 0.0;

        foreach ($cart_items as $item) {
            $item_os = new WC_Order_Item_Product();
            if ($product) {
                $item_os->set_product($product);
            }
            $item_os->set_name( $item['title'] . ' (' . $item['condition_label'] . ')' );
            $item_os->set_quantity(1);
            $item_os->set_total(0); // Buyback = 0 to customer, we pay them.
            
            $item_os->add_meta_data('_bbt_cpt_id', $item['cpt_id'] ?? 0);
            $item_os->add_meta_data('_bbt_condition', $item['condition_label']);
            $item_os->add_meta_data('_bbt_price', $item['final_price']);
            $item_os->add_meta_data('Buyback Price', '€' . number_format_i18n((float)$item['final_price'], 2));

            $order->add_item($item_os);
            $total_offer += (float)$item['final_price'];
        }

        $ship = new WC_Order_Item_Shipping();
        $ship->set_method_title( __( 'Prepaid Return Label', 'buyback-toolkit' ) );
        $ship->set_total(0);
        $order->add_item($ship);

        $order->update_meta_data('_bbt_payout_method', sanitize_text_field($customer['payout'] ?? ''));
        if ( ($customer['payout'] ?? '') === 'bank' ) {
            $order->update_meta_data('_bbt_bank_holder', sanitize_text_field($customer['bank']['holder'] ?? ''));
            $order->update_meta_data('_bbt_bank_iban', sanitize_text_field($customer['bank']['iban'] ?? ''));
            $order->update_meta_data('_bbt_bank_bic', sanitize_text_field($customer['bank']['bic'] ?? ''));
        } else {
            $order->update_meta_data('_bbt_paypal_email', sanitize_email($customer['paypal']['email'] ?? ''));
        }
        
        $order->update_meta_data('_bbt_total_offer', $total_offer);
        $order->add_order_note( sprintf( __('Total Buyback Offer: €%s', 'buyback-toolkit'), number_format_i18n($total_offer, 2) ) );

        $order->calculate_totals();
        $order->save();

        return (int) $order->get_id();
    }

    public function maybe_sync_wc_status( int $cpt_order_id, string $new_status ): void {
        $wc_id = (int) get_post_meta( $cpt_order_id, '_bb_wc_order_id', true );
        if ( ! $wc_id || ! class_exists('WC_Order') ) return;

        $order = wc_get_order($wc_id);
        if ( ! $order ) return;

        switch ($new_status) {
            case BBT_Plugin::ST_PENDING:
                $order->set_status('on-hold');
                $order->add_order_note(__('Buyback status: Pending', 'buyback-toolkit'));
                break;
            case BBT_Plugin::ST_UNDER_REVIEW:
                $order->set_status('processing');
                $order->add_order_note(__('Buyback status: Under review (device received).', 'buyback-toolkit'));
                break;
            case BBT_Plugin::ST_COMPLETED_PAID:
                $order->set_status('completed');
                $order->add_order_note(__('Buyback completed & paid.', 'buyback-toolkit'));
                break;
            case BBT_Plugin::ST_PRICE_SUGGESTED:
                $order->set_status('on-hold'); // Keep order open
                $sug = get_post_meta($cpt_order_id, '_bb_price_suggested', true);
                
                $msg = __("We have inspected your device.", 'buyback-toolkit') . "\n";
                if ($sug) {
                    $msg .= sprintf( __("Updated Offer Price: €%s", 'buyback-toolkit'), number_format_i18n((float)$sug, 2) ) . "\n";
                }
                $msg .= __("Please log in or reply to this email to accept or decline the new offer.", 'buyback-toolkit');
                
                // Add as 'customer note' (true) -> Triggers email to customer
                $order->add_order_note( $msg, true );
                break;
            case BBT_Plugin::ST_RETURN:
                $order->set_status('on-hold');
                $order->add_order_note(__('Buyback marked as Return (send back to customer).', 'buyback-toolkit'));
                break;
        }
        $order->save();
    }
}
