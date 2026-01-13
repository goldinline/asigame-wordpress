<?php
namespace BBS\REST;

use WP_REST_Request;
use BBS\Infrastructure\Signer;

if (!defined('ABSPATH')) { exit; }

class DownloadController {
    public function register_routes(): void {
        register_rest_route('bbs/v1', '/labels/download', [
            'methods'  => 'GET',
            'callback' => [$this, 'download'],
            'permission_callback' => '__return_true',
            'args' => [
                'lid' => ['type'=>'integer','required'=>true],
                'exp' => ['type'=>'integer','required'=>true],
                'sig' => ['type'=>'string','required'=>true],
            ]
        ]);
    }

    public function download(WP_REST_Request $req) {
        global $wpdb;
        $labels = $wpdb->prefix . 'bbs_labels';

        $lid = (int) $req->get_param('lid');
        $exp = (int) $req->get_param('exp');
        $sig = (string) $req->get_param('sig');

        if ($exp < time()) {
            return new \WP_Error('expired', __('This link has expired.', 'buyback-station'), ['status'=>403]);
        }

        $data = "lid={$lid}&exp={$exp}";
        if (!Signer::verify($data, $sig)) {
            return new \WP_Error('bad_sig', __('Invalid signature.', 'buyback-station'), ['status'=>403]);
        }

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `$labels` WHERE `id`=%d", $lid), ARRAY_A);
        if (!$row) {
            return new \WP_Error('not_found', __('Label not found.', 'buyback-station'), ['status'=>404]);
        }

        // Check revoked flag in meta
        $meta = [];
        if (!empty($row['meta'])) {
            $decoded = json_decode($row['meta'], true);
            if (is_array($decoded)) $meta = $decoded;
        }
        if (!empty($meta['revoked'])) {
            return new \WP_Error('revoked', __('This download has been revoked.', 'buyback-station'), ['status'=>403]);
        }

        $path = (string) ($row['label_path'] ?? '');
        if (!$path || !file_exists($path)) {
            return new \WP_Error('missing_file', __('Label file not found.', 'buyback-station'), ['status'=>404]);
        }

        $adv = get_option('bbs_advanced', []);
        $disp = $adv['download_disposition'] ?? 'inline';
        if ($disp !== 'attachment' && $disp !== 'inline') $disp = 'inline';

        // Stream PDF
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: '.$disp.'; filename="label-'.$row['tracking_number'].'.pdf"');
        header('X-Content-Type-Options: nosniff');

        readfile($path);
        exit;
    }
}
