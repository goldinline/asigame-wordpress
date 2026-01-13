<?php
namespace BBS\Admin;

use BBS\Admin\Screens\DashboardScreen;
use BBS\Admin\Screens\SettingsScreen;

if (!defined('ABSPATH')) { exit; }

class Menu {
    public function hooks(): void {
        add_action('admin_menu', [$this, 'register']);
    }

    public function register(): void {
        $cap = 'bbs_orders_read';
        $slug = 'buyback-station';

        add_menu_page(
            __('Buyback Station', 'buyback-station'),
            __('Buyback Station', 'buyback-station'),
            $cap,
            $slug,
            [new DashboardScreen(), 'render'],
            'dashicons-archive',
            56
        );

        add_submenu_page(
            $slug,
            __('Dashboard', 'buyback-station'),
            __('Dashboard', 'buyback-station'),
            $cap,
            $slug,
            [new DashboardScreen(), 'render']
        );

        add_submenu_page(
            $slug,
            __('Settings', 'buyback-station'),
            __('Settings', 'buyback-station'),
            'bbs_settings_manage',
            'buyback-station-settings',
            [new SettingsScreen(), 'render']
        );
    }
}
