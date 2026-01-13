<?php
namespace BIO\Queue;
defined('ABSPATH') || exit;

class QueueService {
    public static function enqueue(int $attachment_id, array $payload = []): void {
        if (class_exists('\\ActionScheduler')) {
            as_enqueue_async_action('bio/optimize_attachment', [$attachment_id, $payload], 'bio');
        } else {
            // Fallback: run via shutdown to avoid blocking
            add_action('shutdown', function() use ($attachment_id, $payload){
                do_action('bio/optimize_attachment', $attachment_id, $payload);
            });
        }
    }
}
