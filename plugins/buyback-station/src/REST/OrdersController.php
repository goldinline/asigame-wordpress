<?php
namespace BBS\REST;

use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) { exit; }

class OrdersController {
    public function register_routes(): void {
        register_rest_route('bbs/v1', '/ping', [
            'methods'  => 'GET',
            'callback' => [$this, 'ping'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('bbs/v1', '/orders', [
            'methods'  => 'GET',
            'callback' => [$this, 'list_orders'],
            'permission_callback' => function () {
                return current_user_can('bbs_orders_read');
            },
            'args' => [
                'status' => ['type' => 'string', 'required' => false],
            ]
        ]);
    }

    public function ping(WP_REST_Request $req): WP_REST_Response {
        return new WP_REST_Response(['ok' => true, 'version' => BBS_VERSION], 200);
        }

    public function list_orders(WP_REST_Request $req): WP_REST_Response {
        global $wpdb;
        $table = $wpdb->prefix . 'bbs_orders';
        $status = $req->get_param('status');

        if ($status) {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM `$table` WHERE `status` = %s ORDER BY id DESC LIMIT 50", $status), ARRAY_A);
        } else {
            $rows = $wpdb->get_results("SELECT * FROM `$table` ORDER BY id DESC LIMIT 50", ARRAY_A);
        }

        return new WP_REST_Response(['orders' => $rows], 200);
    }
}
