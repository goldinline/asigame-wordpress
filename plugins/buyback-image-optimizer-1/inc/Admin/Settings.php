<?php
namespace BIO\Admin;
defined('ABSPATH') || exit;

class Settings {
    const OPTION = 'bio_settings';

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'register']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_head', [__CLASS__, 'help_tabs']);
    }

    public static function defaults(): array {
        return [
            'profile' => 'balanced', // lossless|balanced|aggressive
            'min_size_skip' => 16384,
            'preload_hero' => 1,
            'cdn_mode' => 'local', // local|prefix
            'cdn_prefix' => '',
            'debug' => 0,
            'bypass' => [],
        ];
    }

    public static function get(): array {
        return wp_parse_args(get_option(self::OPTION, []), self::defaults());
    }

    public static function menu(): void {
        add_menu_page(
            __('Buyback Image Optimizer', 'buyback-image-optimizer'),
            __('BIO Images', 'buyback-image-optimizer'),
            'manage_options',
            'bio-settings',
            [__CLASS__, 'render'],
            'dashicons-format-image',
            59
        );
    }

    public static function register(): void {
        register_setting('bio', self::OPTION);
        add_settings_section('bio_overview', __('Overview', 'buyback-image-optimizer'), '__return_false', 'bio');
        add_settings_field('profile', __('Compression Profile', 'buyback-image-optimizer'), [__CLASS__, 'field_profile'], 'bio', 'bio_overview');
        add_settings_field('cdn', __('CDN Mode', 'buyback-image-optimizer'), [__CLASS__, 'field_cdn'], 'bio', 'bio_overview');
        add_settings_field('min_size_skip', __('Skip files smaller than (bytes)', 'buyback-image-optimizer'), [__CLASS__, 'field_min'], 'bio', 'bio_overview');
        add_settings_field('preload_hero', __('Preload hero (LCP) image', 'buyback-image-optimizer'), [__CLASS__, 'field_preload'], 'bio', 'bio_overview');
        add_settings_field('debug', __('Debug log', 'buyback-image-optimizer'), [__CLASS__, 'field_debug'], 'bio', 'bio_overview');
    }

    public static function assets($hook): void {
        if (str_contains($hook, 'bio-settings')) {
            wp_enqueue_style('bio-admin', plugins_url('../../assets/admin.css', __FILE__), [], \BIO_VERSION);
            wp_enqueue_script('bio-admin', plugins_url('../../assets/admin.js', __FILE__), ['jquery'], \BIO_VERSION, true);
        }
    }

    public static function render(): void {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Buyback Image Optimizer', 'buyback-image-optimizer'); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields('bio'); do_settings_sections('bio'); submit_button(); ?>
            </form>
            <hr/>
            <h2><?php esc_html_e('Tools', 'buyback-image-optimizer'); ?></h2>
            <p><?php esc_html_e('Scan library, bulk optimize, purge derived sizes, export/import settings.', 'buyback-image-optimizer'); ?></p>
            <p>
                <a href="<?php echo esc_url(admin_url('upload.php?page=bio-bulk')); ?>" class="button button-primary">
                    <?php esc_html_e('Open Bulk Optimizer', 'buyback-image-optimizer'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    public static function help_tabs(): void {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'toplevel_page_bio-settings') return;
        $screen->add_help_tab([
            'id' => 'bio-help',
            'title' => __('Help', 'buyback-image-optimizer'),
            'content' => '<p>' . esc_html__('BIO converts images to AVIF/WebP, rewrites HTML to <picture>, and prevents CLS by adding intrinsic width/height.', 'buyback-image-optimizer') . '</p>',
        ]);
    }

    public static function field_profile(): void {
        $opt = self::get();
        ?>
        <select name="<?php echo esc_attr(self::OPTION); ?>[profile]">
            <option value="lossless" <?php selected($opt['profile'], 'lossless'); ?>><?php esc_html_e('Lossless', 'buyback-image-optimizer'); ?></option>
            <option value="balanced" <?php selected($opt['profile'], 'balanced'); ?>><?php esc_html_e('Balanced (default)', 'buyback-image-optimizer'); ?></option>
            <option value="aggressive" <?php selected($opt['profile'], 'aggressive'); ?>><?php esc_html_e('Aggressive', 'buyback-image-optimizer'); ?></option>
        </select>
        <?php
    }

    public static function field_cdn(): void {
        $opt = self::get();
        ?>
        <label>
            <select name="<?php echo esc_attr(self::OPTION); ?>[cdn_mode]">
                <option value="local" <?php selected($opt['cdn_mode'], 'local'); ?>><?php esc_html_e('Local rewrite', 'buyback-image-optimizer'); ?></option>
                <option value="prefix" <?php selected($opt['cdn_mode'], 'prefix'); ?>><?php esc_html_e('CDN prefix', 'buyback-image-optimizer'); ?></option>
            </select>
        </label>
        <input type="text" name="<?php echo esc_attr(self::OPTION); ?>[cdn_prefix]" value="<?php echo esc_attr($opt['cdn_prefix']); ?>" placeholder="https://cdn.example.com"/>
        <?php
    }

    public static function field_min(): void {
        $opt = self::get();
        ?>
        <input type="number" min="0" step="1" name="<?php echo esc_attr(self::OPTION); ?>[min_size_skip]" value="<?php echo esc_attr((int)$opt['min_size_skip']); ?>" />
        <?php
    }

    public static function field_preload(): void {
        $opt = self::get();
        ?>
        <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[preload_hero]" value="1" <?php checked($opt['preload_hero'], 1); ?>/> <?php esc_html_e('Add <link rel="preload"> for LCP', 'buyback-image-optimizer'); ?></label>
        <?php
    }

    public static function field_debug(): void {
        $opt = self::get();
        ?>
        <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[debug]" value="1" <?php checked($opt['debug'], 1); ?>/> <?php esc_html_e('Enable debug logging', 'buyback-image-optimizer'); ?></label>
        <?php
    }
}
