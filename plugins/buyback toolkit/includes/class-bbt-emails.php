<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Emails {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function hooks(): void {
        add_action('transition_post_status', [ $this, 'on_transition_status' ], 10, 3);
    }

    public function on_transition_status( $new, $old, $post ): void {
        if ( $post->post_type !== BBT_Plugin::CPT_ORDER ) return;
        if ( $new === $old ) return;

        if ( $new === 'publish' ) $new = BBT_Plugin::ST_PENDING;

        $allowed = array_keys( $this->p->types->status_labels() );
        if ( in_array($new, $allowed, true) ) {
            $this->p->woo->maybe_sync_wc_status( (int)$post->ID, $new );
            $this->send_status_email( (int)$post->ID, $new, $old );
        }
    }

    public function send_status_email( int $order_id, string $status_new, string $status_old = '' ): void {
        $email = get_post_meta( $order_id, '_bb_order_customer_email', true );
        if ( ! $email || ! is_email($email) ) return;

        $first = get_post_meta( $order_id, '_bb_order_first', true );
        $last  = get_post_meta( $order_id, '_bb_order_last', true );
        $pid   = (int) get_post_meta( $order_id, '_bb_order_product', true );
        $device= $pid ? get_the_title($pid) : __( 'your device', 'buyback-toolkit' );
        $offer = (float) get_post_meta( $order_id, '_bb_order_price', true );
        $site  = wp_specialchars_decode( get_bloginfo('name'), ENT_QUOTES );

        $mapL  = $this->p->types->status_labels();
        $status_label = $mapL[$status_new] ?? $status_new;

        $subject = sprintf( __( 'Update: %s – %s', 'buyback-toolkit' ), $device, $status_label );

        $body = sprintf(
            __( "Hello %s %s,\nWe've updated the status of your buyback for %s to: %s.\n\n", 'buyback-toolkit' ),
            $first, $last, $device, $status_label
        );

        if ( $status_new === BBT_Plugin::ST_UNDER_REVIEW ) {
            $body .= __( "We've received your device and it's now being inspected by our technicians.", 'buyback-toolkit' ) . "\n\n";
        } elseif ( $status_new === BBT_Plugin::ST_COMPLETED_PAID ) {
            $body .= sprintf( __( "Great news! Your buyback is complete. The final payout is €%s.", 'buyback-toolkit' ), number_format_i18n($offer, 2 ) ) . "\n\n";
        } elseif ( $status_new === BBT_Plugin::ST_PRICE_SUGGESTED ) {
            $sug = (float) get_post_meta( $order_id, '_bb_price_suggested', true );
            $reeval_condition = get_post_meta( $order_id, '_bb_reeval_condition', true );
            $reeval_notice = get_post_meta( $order_id, '_bb_reeval_notice', true );

            $body .= $sug > 0
                ? sprintf( __( "After review, we suggest a new price of €%s.", 'buyback-toolkit' ), number_format_i18n($sug, 2) ) . "\n"
                : __( "After review, we've proposed a new price.", 'buyback-toolkit' ) . "\n";

            if ($reeval_condition) {
                $conditions = $this->p->types->condition_labels();
                $body .= sprintf( __( "Reevaluated condition: %s", 'buyback-toolkit' ), $conditions[$reeval_condition] ?? $reeval_condition ) . "\n";
            }
            if ($reeval_notice) {
                $body .= __( "Additional note: ", 'buyback-toolkit' ) . $reeval_notice . "\n";
            }
            $body .= __( "Please reply to this email to ACCEPT or DECLINE.", 'buyback-toolkit' ) . "\n\n";
        } elseif ( $status_new === BBT_Plugin::ST_RETURN ) {
            $body .= __( "We'll return your device to the shipping address on file. We'll share tracking details once shipped.", 'buyback-toolkit' ) . "\n\n";
        } elseif ( $status_new === BBT_Plugin::ST_PENDING ) {
            $body .= __( "Your request is pending. If you haven't shipped yet, please send your device using the label instructions.", 'buyback-toolkit' ) . "\n\n";
        }

        $body .= sprintf( __( "Thank you!\n— %s", 'buyback-toolkit' ), $site );

        wp_mail($email, $subject, $body);
    }
}
