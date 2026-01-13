<?php
namespace BIO\CLI;
defined('ABSPATH') || exit;

use WP_CLI;

class Commands {
    /**
     * Optimize all attachments.
     *
     * ## OPTIONS
     * [--profile=<profile>]
     * : lossless|balanced|aggressive
     *
     * ## EXAMPLES
     *     wp bio optimize all --profile=balanced
     */
    public function optimize($args, $assoc_args) {
        $profile = $assoc_args['profile'] ?? 'balanced';
        if ($args && $args[0] !== 'all') {
            $id = (int)$args[0];
            $this->opt_one($id, $profile);
            return;
        }
        $q = new \WP_Query([
            'post_type'=>'attachment', 'post_status'=>'inherit', 'fields'=>'ids', 'posts_per_page'=>-1
        ]);
        $svc = \BIO\Container::instance()->get('optimizer');
        $count = 0;
        foreach ($q->posts as $id) {
            $res = $svc->optimize($id, $profile);
            if (!empty($res['ok'])) $count++;
            WP_CLI::log("Optimized #$id");
        }
        WP_CLI::success("Optimized {$count} attachments.");
    }

    private function opt_one(int $id, string $profile): void {
        $svc = \BIO\Container::instance()->get('optimizer');
        $res = $svc->optimize($id, $profile);
        if (!empty($res['ok'])) {
            WP_CLI::success("Optimized #$id");
        } else {
            WP_CLI::error("Failed: #$id");
        }
    }

    /**
     * Rollback images to originals.
     *
     * ## OPTIONS
     * <target>
     * : 'all' or attachment ID
     *
     * ## EXAMPLES
     *     wp bio rollback all
     *     wp bio rollback 123
     */
    public function rollback($args) {
        $target = $args[0] ?? 'all';
        $svc = \BIO\Container::instance()->get('optimizer');
        if ($target === 'all') {
            $q = new \WP_Query(['post_type'=>'attachment','post_status'=>'inherit','fields'=>'ids','posts_per_page'=>-1]);
            $count=0;
            foreach ($q->posts as $id) {
                if ($svc->rollback($id)) $count++;
            }
            \WP_CLI::success("Rolled back {$count} attachments.");
        } else {
            $id = (int)$target;
            if ($svc->rollback($id)) \WP_CLI::success("Rolled back #$id"); else \WP_CLI::error("Failed.");
        }
    }

    /**
     * Regenerate BIO derivatives.
     *
     * ## EXAMPLES
     *     wp bio regen
     */
    public function regen() {
        $q = new \WP_Query(['post_type'=>'attachment','post_status'=>'inherit','fields'=>'ids','posts_per_page'=>-1]);
        $svc = \BIO\Container::instance()->get('optimizer');
        foreach ($q->posts as $id) {
            $svc->optimize($id, get_post_meta($id, '_bio_profile', true) ?: 'balanced');
            \WP_CLI::log("Rebuilt #$id");
        }
        \WP_CLI::success('Regeneration complete.');
    }
}
