<?php
namespace BIO\Optimizer;
defined('ABSPATH') || exit;

class OptimizerService {
    private array $breakpoints = [320,480,768,1024,1280,1536];

    public function get_breakpoints(): array {
        return $this->breakpoints;
    }

    public function optimize(int $attachment_id, string $profile = 'balanced'): array {
        $file = get_attached_file($attachment_id);
        if (!$file || !file_exists($file)) {
            return ['ok'=>false, 'error'=>'file_missing'];
        }
        $mime = get_post_mime_type($attachment_id);
        $size = filesize($file) ?: 0;
        $settings = \BIO\Admin\Settings::get();
        if ($size > 0 && $size < (int)$settings['min_size_skip']) {
            return ['ok'=>true, 'skipped'=>'too_small'];
        }

        // Backup original if not exists
        $backup = $this->ensure_backup($attachment_id, $file);

        // Detect graphics vs photos (very simple heuristic: unique colors ratio)
        $is_graphics = apply_filters('bio_is_graphics', $this->is_graphics($file, $mime), $attachment_id, $mime);

        // Generate derivatives + avif/webp versions
        $meta = wp_get_attachment_metadata($attachment_id);
        if (empty($meta['width']) || empty($meta['height'])) {
            $image = wp_get_image_editor($file);
            if (!is_wp_error($image)) {
                $size_data = $image->get_size();
                $meta['width'] = $size_data['width'] ?? 0;
                $meta['height'] = $size_data['height'] ?? 0;
                wp_update_attachment_metadata($attachment_id, $meta);
            }
        }

        $variants = $this->build_variants($file, $meta, $profile, $is_graphics);
        update_post_meta($attachment_id, '_bio_variants', $variants);
        update_post_meta($attachment_id, '_bio_profile', $profile);
        update_post_meta($attachment_id, '_bio_last_run', time());

        return ['ok'=>true, 'variants'=>$variants, 'backup'=>$backup];
    }

    private function build_variants(string $file, array $meta, string $profile, bool $is_graphics): array {
        $dir = pathinfo($file, PATHINFO_DIRNAME);
        $name = pathinfo($file, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        $orig_w = (int)($meta['width'] ?? 0);
        $orig_h = (int)($meta['height'] ?? 0);
        if ($orig_w < 1 || $orig_h < 1) {
            $size = getimagesize($file);
            if ($size) { $orig_w = $size[0]; $orig_h = $size[1]; }
        }

        $bps = $this->get_breakpoints();
        $targets = array_values(array_filter($bps, fn($w)=> $w <= $orig_w));

        $formats = ['avif','webp']; // will be pruned based on support
        $supports = $this->format_support();
        if (!$supports['avif']) $formats = array_values(array_diff($formats, ['avif']));
        if (!$supports['webp']) $formats = array_values(array_diff($formats, ['webp']));

        $profile_q = $this->quality_for_profile($profile, $is_graphics);

        $out = ['sources'=>[], 'fallback'=>basename($file), 'width'=>$orig_w, 'height'=>$orig_h];
        foreach ($formats as $fmt) {
            $srcset = [];
            foreach ($targets as $w) {
                $h = (int) round($w * $orig_h / max(1,$orig_w));
                $dest = "{$dir}/{$name}-bio-{$w}.{$fmt}";
                $ok = $this->encode_resized($file, $dest, $w, $h, $fmt, $profile_q[$fmt]);
                if ($ok) $srcset[] = wp_basename($dest) . " {$w}w";
            }
            if (!empty($srcset)) {
                $out['sources'][$fmt] = [
                    'srcset' => implode(', ', $srcset)
                ];
            }
        }
        return $out;
    }

    private function ensure_backup(int $attachment_id, string $file): string {
        $dest = wp_normalize_path(trailingslashit(BIO_ORIGINALS_DIR) . $attachment_id . '-' . wp_basename($file));
        if (!file_exists($dest)) {
            if (!file_exists(BIO_ORIGINALS_DIR)) wp_mkdir_p(BIO_ORIGINALS_DIR);
            @copy($file, $dest);
        }
        return $dest;
    }

    private function is_graphics(string $file, string $mime): bool {
        // Simple heuristic: downscale and count color buckets
        $im = @imagecreatefromstring(file_get_contents($file));
        if (!$im) return false;
        $w = imagesx($im); $h = imagesy($im);
        $thumb = imagecreatetruecolor(64,64);
        imagecopyresampled($thumb, $im, 0,0,0,0,64,64,$w,$h);
        $colors = [];
        for ($y=0;$y<64;$y++) for ($x=0;$x<64;$x++) {
            $rgb = imagecolorat($thumb,$x,$y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $key = (int)($r/16) . '-' . (int)($g/16) . '-' . (int)($b/16);
            $colors[$key] = true;
        }
        imagedestroy($thumb); imagedestroy($im);
        $count = count($colors);
        return ($count < 400); // fewer colors => likely graphics
    }

    private function format_support(): array {
        $avif = false; $webp = false;
        if (extension_loaded('imagick')) {
            $im = new \Imagick(); $formats = $im->queryFormats();
            $avif = in_array('AVIF', $formats, true);
            $webp = in_array('WEBP', $formats, true);
        } elseif (extension_loaded('gd')) {
            $webp = function_exists('imagewebp');
            $avif = function_exists('imageavif');
        }
        return ['avif'=>$avif, 'webp'=>$webp];
    }

    private function quality_for_profile(string $profile, bool $is_graphics): array {
        // Allow overrides
        $defaults = [
            'lossless' => ['avif'=>0, 'webp'=>0],
            'balanced' => ['avif'=>35, 'webp'=> $is_graphics ? 88 : 78],
            'aggressive'=> ['avif'=>30, 'webp'=> $is_graphics ? 70 : 70],
        ];
        $q = $defaults[$profile] ?? $defaults['balanced'];
        return apply_filters('bio_quality_for_mime', $q, $profile, $is_graphics);
    }

    private function encode_resized(string $src, string $dest, int $w, int $h, string $fmt, int $q): bool {
        // Prefer Imagick
        if (extension_loaded('imagick')) {
            try {
                $im = new \Imagick($src);
                $im->setImageColorspace(\Imagick::COLORSPACE_RGB);
                $im->resizeImage($w, $h, \Imagick::FILTER_LANCZOS, 1);
                if ($fmt === 'avif') {
                    $im->setImageFormat('AVIF');
                    if ($q>0) $im->setImageCompressionQuality($q);
                } else {
                    $im->setImageFormat('WEBP');
                    if ($q>0) $im->setImageCompressionQuality($q);
                }
                $im->writeImage($dest);
                $im->clear();
                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }
        // GD fallback
        $info = getimagesize($src);
        $image = null;
        switch ($info['mime'] ?? '') {
            case 'image/jpeg': $image = imagecreatefromjpeg($src); break;
            case 'image/png':  $image = imagecreatefrompng($src);  break;
            case 'image/gif':  $image = imagecreatefromgif($src);  break;
            case 'image/webp': $image = imagecreatefromwebp($src); break;
            default: return false;
        }
        if (!$image) return false;
        $out = imagecreatetruecolor($w, $h);
        imagecopyresampled($out, $image, 0,0,0,0, $w,$h, imagesx($image), imagesy($image));
        $ok = false;
        if ($fmt === 'avif' && function_exists('imageavif')) {
            $ok = imageavif($out, $dest, max(0,min(100,$q)));
        } elseif ($fmt === 'webp' && function_exists('imagewebp')) {
            $ok = imagewebp($out, $dest, max(0,min(100,$q)));
        }
        imagedestroy($out); imagedestroy($image);
        return (bool)$ok;
    }

    public function rollback(int $attachment_id): bool {
        $file = get_attached_file($attachment_id);
        $backup = $this->find_backup($attachment_id);
        if ($backup && file_exists($backup) && $file) {
            return @copy($backup, $file);
        }
        return false;
    }

    private function find_backup(int $attachment_id): ?string {
        $pattern = BIO_ORIGINALS_DIR . '/' . $attachment_id . '-*';
        $files = glob($pattern);
        return $files ? $files[0] : null;
    }
}
