<?php
namespace BIO\WooIntegration;
defined('ABSPATH') || exit;

class Bootstrap {
    public static function init(): void {
        // Single product image
        add_filter('woocommerce_single_product_image_thumbnail_html', [__CLASS__, 'filter_html'], 20, 2);
        add_filter('woocommerce_single_product_image_html', [__CLASS__, 'filter_html'], 20, 2);
    }

    public static function filter_html($html, $post_id) {
        $thumb_id = get_post_thumbnail_id($post_id);
        if ($thumb_id) {
            $custom = \BIO\Rewriter\RewriterService::instance()->rewrite_html($thumb_id, 'full', []);
            if ($custom) return $custom;
        }
        return $html;
    }
}
