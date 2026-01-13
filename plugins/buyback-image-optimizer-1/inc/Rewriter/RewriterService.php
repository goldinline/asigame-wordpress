<?php
namespace BIO\Rewriter;
defined('ABSPATH') || exit;

class RewriterService {
    private static ?self $inst = null;
    public static function instance(): self { return self::$inst ??= new self(); }

    public function rewrite_html(int $attachment_id, $size, $attr): ?string {
        $variants = get_post_meta($attachment_id, '_bio_variants', true);
        if (empty($variants['sources'])) return null;

        $sizes_attr = $this->sizes_for_context();
        $alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true) ?: get_the_title($attachment_id);
        $fallback = wp_get_attachment_image_url($attachment_id, 'full');
        $w = (int)($variants['width'] ?? 0);
        $h = (int)($variants['height'] ?? 0);
        $fetch = (is_singular() && is_main_query()) ? 'high' : 'auto';

        ob_start(); ?>
<picture class="bio-picture">
    <?php if (!empty($variants['sources']['avif'])): ?>
    <source type="image/avif" srcset="<?php echo esc_attr($this->cdn_url($attachment_id, $variants['sources']['avif']['srcset'])); ?>" sizes="<?php echo esc_attr($sizes_attr); ?>" />
    <?php endif; ?>
    <?php if (!empty($variants['sources']['webp'])): ?>
    <source type="image/webp" srcset="<?php echo esc_attr($this->cdn_url($attachment_id, $variants['sources']['webp']['srcset'])); ?>" sizes="<?php echo esc_attr($sizes_attr); ?>" />
    <?php endif; ?>
    <img src="<?php echo esc_url($fallback); ?>" alt="<?php echo esc_attr($alt); ?>" width="<?php echo esc_attr($w); ?>" height="<?php echo esc_attr($h); ?>" loading="<?php echo esc_attr(is_singular()?'eager':'lazy'); ?>" decoding="async" fetchpriority="<?php echo esc_attr($fetch); ?>" />
</picture>
<?php
        return ob_get_clean();
    }

    private function sizes_for_context(): string {
        if (is_post_type_archive('buyback_item') || is_archive() || is_home() || is_shop()) {
            $sizes = apply_filters('bio_sizes_archive', '(max-width:480px)45vw,(max-width:768px)33vw,300px');
        } elseif (is_singular(['product','buyback_item'])) {
            $sizes = apply_filters('bio_sizes_single', '(max-width:768px)90vw,(max-width:1280px)70vw,800px');
        } else {
            $sizes = '(max-width:768px)90vw,800px';
        }
        return $sizes;
    }

    private function cdn_url(int $attachment_id, string $srcset): string {
        $settings = \BIO\Admin\Settings::get();
        if ($settings['cdn_mode'] !== 'prefix' || empty($settings['cdn_prefix'])) return $srcset;
        $prefix = rtrim($settings['cdn_prefix'], '/');
        // replace each URL-less filename in srcset with CDN prefix + uploads path + filename
        $upload_dir = wp_get_upload_dir();
        $baseurl = rtrim($upload_dir['baseurl'], '/');
        $lines = array_map('trim', explode(',', $srcset));
        $rewritten = [];
        foreach ($lines as $line) {
            if (strpos($line, ' ') !== false) {
                [$fn, $w] = array_map('trim', explode(' ', $line, 2));
                if (str_starts_with($fn, 'http')) {
                    $url = $fn;
                } else {
                    $url = $baseurl . '/' . ltrim($fn, '/');
                }
                $url = $prefix . parse_url($url, PHP_URL_PATH);
                $rewritten[] = $url . ' ' . $w;
            } else {
                $rewritten[] = $line;
            }
        }
        return implode(', ', $rewritten);
    }
}
