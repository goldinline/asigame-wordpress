<?php
namespace BBS;

use BBS\Admin\Menu;
use BBS\REST\OrdersController;
use BBS\REST\DownloadController;
use BBS\Frontend\Shortcodes;

final class Plugin {
    private static $instance;

    public static function instance(): self {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    public function init(): void {
        // Admin menus & assets
        if (is_admin()) {
            (new Menu())->hooks();
            add_action('admin_enqueue_scripts', function ($hook) {
                if (strpos($hook, 'buyback-station') !== false) {
                    wp_enqueue_style('bbs-admin', BBS_URL . 'assets/admin.css', [], BBS_VERSION);
                }
            });
        }

        // REST API
        add_action('rest_api_init', function () {
            (new OrdersController())->register_routes();
            (new DownloadController())->register_routes(); // <-- important for signed label downloads
        });

        // Front-end shortcodes
        (new Shortcodes())->register();

        // Version marker
        if (!get_option('bbs_version')) {
            update_option('bbs_version', BBS_VERSION, false);
        }
    }
}
