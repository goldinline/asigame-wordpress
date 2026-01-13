<?php
namespace BBS\Infrastructure;

if (!defined('ABSPATH')) { exit; }

class Files {
    public static function uploads_dir(string $sub = ''): string {
        $wp_uploads = wp_upload_dir(null, false);
        $base = trailingslashit($wp_uploads['basedir']) . 'buyback-station';
        if (!file_exists($base)) wp_mkdir_p($base);
        if ($sub) {
            $path = trailingslashit($base) . ltrim($sub, '/');
            if (!file_exists($path)) wp_mkdir_p($path);
            return $path;
        }
        return $base;
    }

    public static function uploads_url(string $sub = ''): string {
        $wp_uploads = wp_upload_dir(null, false);
        $base = trailingslashit($wp_uploads['baseurl']) . 'buyback-station';
        if ($sub) return trailingslashit($base) . ltrim($sub, '/');
        return $base;
    }

    /** Convert absolute path in /uploads/buyback-station/... to its public URL */
    public static function path_to_url(string $absPath): string {
        $wp_uploads = wp_upload_dir(null, false);
        $basedir = trailingslashit($wp_uploads['basedir']);
        $baseurl = trailingslashit($wp_uploads['baseurl']);
        return str_replace($basedir, $baseurl, $absPath);
    }
}
