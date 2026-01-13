<?php
namespace BIO\Queue;
defined('ABSPATH') || exit;

class Bootstrap {
    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'bulk_page']);
        add_action('bio/optimize_attachment', [__CLASS__, 'process'], 10, 2);
    }

    public static function bulk_page(): void {
        add_submenu_page('upload.php', __('BIO Bulk Optimize','buyback-image-optimizer'), __('BIO Bulk','buyback-image-optimizer'), 'upload_files', 'bio-bulk', [__CLASS__, 'render_bulk']);
    }

    public static function render_bulk(): void {
        if (!current_user_can('upload_files')) wp_die();
        if (isset($_POST['bio_bulk_start']) && check_admin_referer('bio_bulk')) {
            $args = ['post_type'=>'attachment', 'post_status'=>'inherit', 'posts_per_page'=>-1, 'fields'=>'ids'];
            $ids = get_posts($args);
            foreach ($ids as $id) {
                QueueService::enqueue($id, ['profile'=>\BIO\Admin\Settings::get()['profile']]);
            }
            echo '<div class="updated"><p>'.esc_html__('Bulk jobs enqueued. Processing in background.', 'buyback-image-optimizer').'</p></div>';
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('BIO Bulk Optimize', 'buyback-image-optimizer'); ?></h1>
            <form method="post"><?php wp_nonce_field('bio_bulk'); ?>
                <p><?php esc_html_e('Scan entire media library and enqueue optimization jobs.', 'buyback-image-optimizer'); ?></p>
                <p><button class="button button-primary" name="bio_bulk_start" value="1"><?php esc_html_e('Start Bulk Optimization', 'buyback-image-optimizer'); ?></button></p>
            </form>
        </div>
        <?php
    }

    public static function process(int $attachment_id, array $payload = []): void {
        $profile = $payload['profile'] ?? 'balanced';
        $svc = \BIO\Container::instance()->get('optimizer');
        $res = $svc->optimize($attachment_id, $profile);
        if (empty($res['ok'])) {
            self::dead_letter($attachment_id, $payload, $res['error'] ?? 'unknown');
        }
    }

    private static function dead_letter(int $attachment_id, array $payload, string $error): void {
        global $wpdb;
        $table = $wpdb->prefix . 'bio_dead_letter';
        $wpdb->insert($table, [
            'attachment_id' => $attachment_id,
            'payload' => wp_json_encode($payload),
            'error' => $error,
            'created_at' => current_time('mysql', 1)
        ]);
    }
}
