<?php
namespace BIO\Admin;
defined('ABSPATH') || exit;

class SiteHealth {
    public static function test_image_support(): array {
        $imagick = extension_loaded('imagick');
        $gd = extension_loaded('gd');
        $supports_avif = false;
        $supports_webp = false;
        if ($imagick) {
            $im = new \Imagick();
            $formats = $im->queryFormats();
            $supports_avif = in_array('AVIF', $formats, true);
            $supports_webp = in_array('WEBP', $formats, true);
        } elseif ($gd) {
            $supports_webp = function_exists('imagewebp');
            $supports_avif = function_exists('imageavif');
        }
        $status = ($supports_webp || $supports_avif) ? 'good' : 'recommended';
        return [
            'label' => __('BIO image format support', 'buyback-image-optimizer'),
            'status' => $status,
            'badge' => [ 'label' => 'BIO', 'color' => 'blue' ],
            'description' => sprintf('<p>%s</p>', esc_html__('Checks for AVIF/WebP support via Imagick or GD.', 'buyback-image-optimizer')),
            'actions' => '',
            'test' => 'bio_image_support'
        ];
    }
}
