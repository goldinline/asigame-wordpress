<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Pricing {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function calculate_price( int $product_id, string $cond_key, array $acc, bool $premium ): float {
        $base = (float) get_post_meta( $product_id, '_bb_base_price', true );
        $mult = (array) get_post_meta( $product_id, '_bb_multipliers', true );
        $ded  = (array) get_post_meta( $product_id, '_bb_deductions', true );
        $p_on = get_post_meta( $product_id, '_bb_premium_enabled', true ) === '1';
        $p_adj= (float) get_post_meta( $product_id, '_bb_premium_adjust', true );

        $price = $base;
        if ( $cond_key && isset($mult[$cond_key]) ) {
            $price *= (float)$mult[$cond_key];
        }
        foreach ( $acc as $k => $v ) {
            if ( ! $v ) {
                $price -= (float)($ded[$k] ?? 0);
            }
        }
        if ( $p_on && $premium ) {
            $price += $p_adj;
        }
        return max(0, round($price, 2));
    }
}
