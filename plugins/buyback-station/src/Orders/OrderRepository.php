<?php
namespace BBS\Orders;

if (!defined('ABSPATH')) { exit; }

class OrderRepository {
    public function create(array $data): int {
        global $wpdb;
        $table = $wpdb->prefix . 'bbs_orders';

        $row = [
            'woo_order_id'   => $data['woo_order_id'] ?? null,
            'source'         => $data['source'] ?? 'woo',
            'external_id'    => $data['external_id'] ?? null,
            'status'         => $data['status'] ?? 'quoted',
            'customer_email' => $data['customer_email'] ?? null,
            'customer_name'  => $data['customer_name'] ?? null,
            'ship_to'        => isset($data['ship_to']) ? wp_json_encode($data['ship_to']) : null,
            'device'         => wp_json_encode($data['device'] ?? []),
            'condition_json' => wp_json_encode($data['condition'] ?? []),
            'quoted_price'   => $data['quoted_price'] ?? 0.00,
            'final_price'    => $data['final_price'] ?? null,
            'currency'       => $data['currency'] ?? 'EUR',
            'weight_grams'   => $data['weight_grams'] ?? null,
            'dimensions'     => isset($data['dimensions']) ? wp_json_encode($data['dimensions']) : null,
            'meta'           => isset($data['meta']) ? wp_json_encode($data['meta']) : null,
        ];

        $ok = $wpdb->insert($table, $row);
        if (!$ok) return 0;
        return (int) $wpdb->insert_id;
    }

    public function find(int $id): ?array {
        global $wpdb;
        $table = $wpdb->prefix . 'bbs_orders';
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `$table` WHERE id = %d", $id), ARRAY_A);
        return $row ?: null;
    }
}
