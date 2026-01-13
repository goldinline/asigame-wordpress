<?php
namespace BIO\Rewriter;
defined('ABSPATH') || exit;

class Bootstrap {
    public static function init(): void {
        add_filter('post_thumbnail_html', [__CLASS__, 'filter_html'], 20, 5);
        add_filter('wp_get_attachment_image_attributes', [__CLASS__, 'attrs'], 20, 3);
        add_action('wp_head', [__CLASS__, 'maybe_preload'], 2);
    }

    public static function filter_html($html, $post_id, $post_thumbnail_id, $size, $attr) {
        return RewriterService::instance()->rewrite_html($post_thumbnail_id, $size, $attr) ?: $html;
    }

    public static function attrs($attr, $attachment, $size) {
        // Ensure width/height for CLS
        if (empty($attr['width']) || empty($attr['height'])) {
            $meta = wp_get_attachment_metadata($attachment->ID);
            if (!empty($meta['width']) && !empty($meta['height'])) {
                $attr['width'] = (int)$meta['width'];
                $attr['height'] = (int)$meta['height'];
            }
        }
        // Default lazy unless hero
        if (!isset($attr['loading'])) $attr['loading'] = 'lazy';
        if (!isset($attr['decoding'])) $attr['decoding'] = 'async';
        return $attr;
    }

    public static function maybe_preload(): void {
        $settings = \BIO\Admin\Settings::get();
        if (empty($settings['preload_hero'])) return;
        // Very light heuristic: preload first image on singular
        if (is_singular()) {
            global $post;
            if (!$post) return;
            $thumb_id = get_post_thumbnail_id($post);
            if ($thumb_id) {
                $src = wp_get_attachment_image_url($thumb_id, 'full');
                if ($src) {
                    echo '<link rel="preload" as="image" href="'.esc_url($src).'" imagesrcset="'.esc_attr($src).'">';
                }
            }
        }
    }
}
