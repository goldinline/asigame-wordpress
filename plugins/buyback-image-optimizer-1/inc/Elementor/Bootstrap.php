<?php
namespace BIO\Elementor;
defined('ABSPATH') || exit;

class Bootstrap {
    public static function init(): void {
        // Generic safety: wp_get_attachment_image filters already applied by Rewriter. This hook ensures Elementor widgets also pass through.
        add_filter('elementor/widget/render_content', [__CLASS__, 'rewrite_images'], 20, 2);
    }

    public static function rewrite_images($content, $widget) {
        if (strpos($content, 'wp-image-') !== false) {
            // Attempt to replace featured image markup occurrences by attachment IDs
            if (preg_match_all('/wp-image-(\d+)/', $content, $m)) {
                foreach ($m[1] as $id) {
                    $custom = \BIO\Rewriter\RewriterService::instance()->rewrite_html((int)$id, 'full', []);
                    if ($custom) {
                        // Swap first <img ...wp-image-ID...> with <picture>...
                        $content = preg_replace('/<img[^>]*wp-image-'.(int)$id.'[^>]*>/i', $custom, $content, 1);
                    }
                }
            }
        }
        return $content;
    }
}
