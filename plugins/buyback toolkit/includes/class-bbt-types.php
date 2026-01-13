<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Types {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin) { $this->p = $plugin; }

    public function hooks(): void {
        add_action( 'init', [ $this, 'register_types' ] );
        add_action( 'init', [ $this, 'register_statuses' ], 11 );
        add_filter( 'display_post_states', [ $this, 'list_table_post_states' ], 10, 2 );
    }

    public function register_types(): void {
        register_post_type( BBT_Plugin::CPT_ITEM, [
            'label' => __( 'Buyback Items', 'buyback-toolkit' ),
            'labels' => [ 'singular_name' => __( 'Buyback Item', 'buyback-toolkit' ) ],
            'public' => true,
            'show_in_rest' => true,
            'supports' => [ 'title', 'editor', 'thumbnail', 'excerpt' ],
            'has_archive' => true,
            'menu_icon' => 'dashicons-smartphone',
        ] );

        register_taxonomy( BBT_Plugin::TAX_CAT, BBT_Plugin::CPT_ITEM, [
            'label' => __( 'Buyback Categories', 'buyback-toolkit' ),
            'public' => true,
            'hierarchical' => true,
            'show_in_rest' => true,
        ] );

        register_post_type( BBT_Plugin::CPT_ORDER, [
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

    public function register_statuses(): void {
        foreach ( $this->status_labels() as $slug => $label ) {
            register_post_status( $slug, [
                'label'                     => $label,
                'public'                    => false,
                'exclude_from_search'       => true,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                'label_count'               => _n_noop(
                    "$label <span class=\"count\">(%s)</span>",
                    "$label <span class=\"count\">(%s)</span>",
                    'buyback-toolkit'
                ),
            ] );
        }
    }

    public function status_labels(): array {
        return [
            BBT_Plugin::ST_PENDING         => __( 'Pending', 'buyback-toolkit' ),
            BBT_Plugin::ST_UNDER_REVIEW    => __( 'Under review', 'buyback-toolkit' ),
            BBT_Plugin::ST_COMPLETED_PAID  => __( 'Completed & Paid', 'buyback-toolkit' ),
            BBT_Plugin::ST_PRICE_SUGGESTED => __( 'New price suggestion', 'buyback-toolkit' ),
            BBT_Plugin::ST_RETURN          => __( 'Return', 'buyback-toolkit' ),
        ];
    }

    public function list_table_post_states( $states, $post ) {
        if ( $post->post_type !== BBT_Plugin::CPT_ORDER ) return $states;
        $map = $this->status_labels();
        if ( isset( $map[ $post->post_status ] ) ) {
            $states[ $post->post_status ] = $map[ $post->post_status ];
        }
        return $states;
    }

    public function badge_html( int $post_id, string $status = '' ): string {
        $st = $status ?: get_post_status( $post_id );
        if ( $st === 'publish' ) { $st = BBT_Plugin::ST_PENDING; }

        $map = $this->status_labels();
        $label = $map[ $st ] ?? $st;

        $cls = 'pending';
        if ( $st === BBT_Plugin::ST_UNDER_REVIEW ) $cls = 'under-review';
        elseif ( $st === BBT_Plugin::ST_COMPLETED_PAID ) $cls = 'completed';
        elseif ( $st === BBT_Plugin::ST_PRICE_SUGGESTED ) $cls = 'price-suggested';
        elseif ( $st === BBT_Plugin::ST_RETURN ) $cls = 'return';

        return '<span class="bbt-badge ' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</span>';
    }

    public function condition_labels(): array {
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

    public function condition_description( string $key ): string {
        $map = [
            'new' => __('Brand new and sealed. No signs of use.','buyback-toolkit'),
            'like_new' => __('Like new: minimal or no signs of wear.','buyback-toolkit'),
            'excellent' => __('Top condition, barely visible marks.','buyback-toolkit'),
            'very_good' => __('Very good, light micro-scratches possible.','buyback-toolkit'),
            'good' => __('Used with visible wear, fully functional.','buyback-toolkit'),
            'heavily_used' => __('Heavy wear with scratches/dents — may be limited in function.','buyback-toolkit'),
            'defective' => __('Defective or heavily limited functionality.','buyback-toolkit'),
        ];
        return $map[$key] ?? '';
    }

    public function accessory_labels(): array {
        return [
            'box' => __('Original box','buyback-toolkit'),
            'cable' => __('Original cable','buyback-toolkit'),
            'battery_ok' => __('Battery OK','buyback-toolkit'),
            'apple_id_removed' => __('Apple ID removed','buyback-toolkit'),
            'full_functionality' => __('Fully functional','buyback-toolkit'),
        ];
    }
}
