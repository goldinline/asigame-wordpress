<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Cart {

    /** @var BBT_Plugin */
    private $p;

    public function __construct($plugin){ $this->p = $plugin; }

    public function hooks(): void {
        add_action('init', [ $this, 'init_cart_session' ], 1);
        add_filter('wp_nav_menu_items', [ $this, 'add_cart_menu_item' ], 10, 2);
    }

    public function init_cart_session(): void {
        if ( is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) ) {
            // Still allow session in REST if you want; remove this block if your REST endpoints need session.
        }

        if ( ! session_id() ) {
            // Safer session start
            if ( ! headers_sent() ) {
                session_start();
            }
        }

        if ( ! isset($_SESSION['bbt_cart']) || ! is_array($_SESSION['bbt_cart']) ) {
            $_SESSION['bbt_cart'] = [];
        }
    }

    public function get_cart(): array {
        $this->init_cart_session();
        return $_SESSION['bbt_cart'];
    }

    public function add_item(array $item): void {
        $this->init_cart_session();
        $_SESSION['bbt_cart'][] = $item;
    }

    public function remove_index(int $index): bool {
        $this->init_cart_session();
        if ( $index < 0 || ! isset($_SESSION['bbt_cart'][$index]) ) return false;
        array_splice($_SESSION['bbt_cart'], $index, 1);
        return true;
    }

    public function clear(): void {
        $this->init_cart_session();
        $_SESSION['bbt_cart'] = [];
    }

    public function count(): int {
        return count($this->get_cart());
    }

    public function total(): float {
        $t = 0.0;
        foreach($this->get_cart() as $item){
            $t += (float)($item['final_price'] ?? 0);
        }
        return $t;
    }

    private function get_page_url_by_slug(string $slug, string $fallback): string {
        $page = get_page_by_path($slug);
        if ( $page ) return get_permalink($page->ID);
        return home_url($fallback);
    }

    public function cart_url(): string {
        return $this->get_page_url_by_slug('buyback-cart', '/buyback-cart/');
    }

    public function checkout_url(): string {
        return $this->get_page_url_by_slug('buyback-checkout', '/buyback-checkout/');
    }

    public function add_cart_menu_item($items, $args) {
        $this->init_cart_session();
        $cart_count = $this->count();

        if ($cart_count > 0) {
            $cart_url = $this->cart_url();
            $cart_item = '<li class="menu-item bbt-cart-menu-item"><a href="' . esc_url($cart_url) . '">' .
                esc_html__('Cart', 'buyback-toolkit') . ' <span class="bbt-cart-count">' . (int)$cart_count . '</span></a></li>';
            $items .= $cart_item;
        }
        return $items;
    }
}
