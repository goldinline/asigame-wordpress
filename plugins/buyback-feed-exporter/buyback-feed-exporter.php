<?php
/**
 * Plugin Name: Buyback Feed Exporter
 * Description: Exports buyback assortment as a CSV feed for affiliates with ≤15-minute freshness, token protection, computed pricing (base × multipliers) and cache prewarming.
 * Version: 1.1.1
 * Author: Broda Megso
 * Requires PHP: 7.4
 * Requires at least: 6.0
 * License: GPLv2 or later
 * Text Domain: buyback-feed-exporter
 */

namespace BBT\Feed;

if (!defined('ABSPATH')) exit;

final class Plugin {
    const OPT_KEY   = 'bbt_feed_settings_v1';
    const CRON_HOOK = 'bbt_feed_prewarm_cron';
    const CACHE_KEY = 'bbt_feed_cached_payload';
    const CACHE_META= 'bbt_feed_cached_meta';

    // --- Enhanced Defaults matching Buyback Toolkit ---
    const DEFAULTS = [
        'enabled'            => 0,
        'feed_slug'          => '/buyback-feed.csv',
        'cache_ttl'          => 900, // 15 minutes
        'post_type'          => 'buyback_item', // Matches Buyback Toolkit CPT
        'only_instock'       => 1, // Woo only
        'include_taxonomies' => [],
        'exclude_taxonomies' => [],
        'taxonomy'           => '',
        'price_map'          => [
            'price_new'          => '', // Direct mapping fields left empty by default
            'price_likenew'      => '',
            'price_excellent'    => '',
            'price_verygood'     => '',
            'price_good'         => '',
            'price_heavilyused'  => '',
            'price_defective'    => '',
        ],

        // === Computed pricing (base × multipliers) - Core Enhancement ===
        // Modes: auto (use direct if any mapped; else computed), direct (per-condition meta), computed (base × multipliers only)
        'pricing_mode'       => 'computed', // Default to computed for Buyback Toolkit
        'base_price_key'     => '_bb_base_price', // Default Buyback Toolkit base price key
        'multipliers_key'    => '_bb_multipliers', // Default Buyback Toolkit multipliers key
        // Keys inside the multipliers array that map to CSV columns
        'multiplier_map'     => [
            'price_new'         => 'new',       // Match Buyback Toolkit multiplier keys
            'price_likenew'     => 'like_new',
            'price_excellent'   => 'excellent',
            'price_verygood'    => 'very_good',
            'price_good'        => 'good',
            'price_heavilyused' => 'heavily_used',
            'price_defective'   => 'defective',
        ],
        'decimal_precision'  => 2,

        'use_custom_url_base'=> 0,
        'custom_url_base'    => '',
        'access_mode'        => 'public', // public|token
        'access_token'       => '',
        'cron_enabled'       => 1,
        'cron_interval'      => 900, // seconds
    ];

    private static $instance;

    public static function instance() : self {
        return self::$instance ?? (self::$instance = new self());
    }

    private function __construct() {
        // Endpoint
        add_action('init', [$this, 'add_rewrite_rule']);
        add_filter('query_vars', [$this, 'add_query_var']);
        add_action('template_redirect', [$this, 'maybe_output_feed']);

        // Admin
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_bbt_feed_regenerate', [$this, 'handle_regenerate']);

        // Cache bust
        add_action('save_post', [$this, 'bust_cache_on_content_change'], 10, 2);
        add_action('deleted_post', [$this, 'bust_cache_on_delete'], 10, 1);
        add_action('updated_postmeta', [$this, 'bust_cache_on_price_change'], 10, 4);
        add_action('added_post_meta', [$this, 'bust_cache_on_price_change'], 10, 4);
        add_action('deleted_post_meta', [$this, 'bust_cache_on_price_change'], 10, 4);

        // Cron
        add_filter('cron_schedules', [$this, 'register_custom_cron_schedule']);
        add_action(self::CRON_HOOK, [$this, 'prewarm_cache']);

        // Option update hooks
        add_action('update_option_' . self::OPT_KEY, [$this, 'on_settings_updated'], 10, 3);

        // Activation / deactivation
        register_activation_hook(__FILE__, [__CLASS__, 'activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'deactivate']);
    }

    /* ---------------- Activation / Deactivation ---------------- */

    public static function activate() {
        $settings = get_option(self::OPT_KEY, []);
        if (empty($settings)) {
            add_option(self::OPT_KEY, self::DEFAULTS);
        }
        // Register rewrite & flush
        self::instance()->add_rewrite_rule();
        flush_rewrite_rules(false);

        // Ensure schedule exists then schedule
        self::instance()->register_custom_cron_schedule([]); // Ensure schedule is registered
        $s = self::instance()->settings();
        if (!wp_next_scheduled(self::CRON_HOOK) && !empty($s['cron_enabled'])) {
            wp_schedule_event(time() + 60, 'bbt_feed_custom', self::CRON_HOOK);
        }
    }

    public static function deactivate() {
        // Unschedule
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);
        flush_rewrite_rules(false);
    }

    /* ---------------- Settings helpers ---------------- */

    public function settings() : array {
        $raw = get_option(self::OPT_KEY, []);
        $s = wp_parse_args($raw, self::DEFAULTS);
        $s['price_map'] = wp_parse_args($s['price_map'] ?? [], self::DEFAULTS['price_map']);
        $s['multiplier_map'] = wp_parse_args($s['multiplier_map'] ?? [], self::DEFAULTS['multiplier_map']);
        return $s;
    }

    private function sanitize_settings(array $in) : array {
        $out = self::DEFAULTS;

        $out['enabled']      = !empty($in['enabled']) ? 1 : 0;
        $out['feed_slug']    = '/' . ltrim(sanitize_text_field($in['feed_slug'] ?? self::DEFAULTS['feed_slug']), '/');
        $out['cache_ttl']    = max(60, (int)($in['cache_ttl'] ?? 900));
        $out['post_type']    = sanitize_key($in['post_type'] ?? 'buyback_item');
        $out['only_instock'] = !empty($in['only_instock']) ? 1 : 0;

        $out['taxonomy'] = sanitize_key($in['taxonomy'] ?? '');
        $inc_tax_input = explode(',', sanitize_text_field($in['include_taxonomies'] ?? ''));
        $out['include_taxonomies'] = array_filter(array_map('intval', $inc_tax_input));
        $exc_tax_input = explode(',', sanitize_text_field($in['exclude_taxonomies'] ?? ''));
        $out['exclude_taxonomies'] = array_filter(array_map('intval', $exc_tax_input));

        $map = [];
        foreach (array_keys(self::DEFAULTS['price_map']) as $k) {
            $mk = sanitize_key($in['price_map'][$k] ?? '');
            $map[$k] = $mk;
        }
        $out['price_map'] = $map;

        // Computed pricing
        $out['pricing_mode']    = in_array(($in['pricing_mode'] ?? 'auto'), ['auto','direct','computed'], true) ? $in['pricing_mode'] : 'auto';
        $out['base_price_key']  = sanitize_key($in['base_price_key'] ?? '_bb_base_price');
        $out['multipliers_key'] = sanitize_key($in['multipliers_key'] ?? '_bb_multipliers');
        $mm = [];
        foreach (array_keys(self::DEFAULTS['multiplier_map']) as $k) {
            $mm[$k] = sanitize_key($in['multiplier_map'][$k] ?? self::DEFAULTS['multiplier_map'][$k]);
        }
        $out['multiplier_map']    = $mm;
        $out['decimal_precision'] = max(0, min(6, (int)($in['decimal_precision'] ?? 2)));

        $out['use_custom_url_base'] = !empty($in['use_custom_url_base']) ? 1 : 0;
        $out['custom_url_base']     = esc_url_raw(trim($in['custom_url_base'] ?? ''));

        $mode = in_array(($in['access_mode'] ?? 'public'), ['public','token'], true) ? $in['access_mode'] : 'public';
        $out['access_mode']  = $mode;

        // Token rotation (store hashed)
        $tok = trim((string)($in['access_token'] ?? ''));
        // If a new token is provided, hash it. Otherwise, keep the existing one.
        if ($tok !== '') {
            $out['access_token'] = wp_hash_password($tok);
        } else {
             // Keep existing token if not provided in update
            $existing_settings = $this->settings();
            $out['access_token'] = $existing_settings['access_token'] ?? '';
        }


        $out['cron_enabled'] = !empty($in['cron_enabled']) ? 1 : 0;
        $out['cron_interval']= max(300, (int)($in['cron_interval'] ?? 900));

        return $out;
    }

    /* ---------------- Rewrite & endpoint ---------------- */

    public function add_rewrite_rule() {
        $slug = trim($this->settings()['feed_slug'], '/');
        if ($slug === '') $slug = 'buyback-feed.csv';
        // Accept with or without trailing slash
        add_rewrite_rule('^' . preg_quote($slug, '/') . '/?$', 'index.php?bbt_feed=1', 'top');
    }

    public function add_query_var($vars) {
        $vars[] = 'bbt_feed';
        return $vars;
    }

    public function on_settings_updated($old, $new, $option) {
        // Rewrite flush when slug changed
        $this->add_rewrite_rule();
        flush_rewrite_rules(false);
        // Reschedule cron with new interval
        $this->maybe_reschedule_cron($old, $new, $option);
    }

    public function maybe_output_feed() {
        if ((int)get_query_var('bbt_feed') !== 1) return;

        $s = $this->settings();
        if (empty($s['enabled'])) {
            status_header(404);
            exit;
        }

        // Access control
        if ($s['access_mode'] === 'token') {
            $ok = false; $provided = null;
            $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if ($hdr && stripos($hdr, 'Bearer ') === 0) $provided = trim(substr($hdr, 7));
            if (!$provided && isset($_GET['key'])) $provided = sanitize_text_field((string)$_GET['key']);
            // Use stored hashed token for comparison
            if ($provided && !empty($s['access_token'])) $ok = wp_check_password($provided, $s['access_token']);
            if (!$ok) {
                status_header(401);
                header('Content-Type: text/plain; charset=UTF-8');
                echo 'Unauthorized';
                exit;
            }
        }

        // Headers
        $filename = apply_filters('buyback_feed_filename', 'buyback-feed.csv');
        $headers = [
            'Content-Type'           => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'                 => 'no-cache',
            'Content-Disposition'    => 'inline; filename="' . $filename . '"',
        ];
        $headers = apply_filters('buyback_feed_headers', $headers);
        foreach ($headers as $k => $v) header($k . ': ' . $v);

        // Serve warm cache if fresh
        $cache = wp_cache_get(self::CACHE_KEY, 'bbt_feed');
        $meta  = wp_cache_get(self::CACHE_META, 'bbt_feed');
        $now   = time();

        if ($cache && $meta && isset($meta['generated_at'], $meta['ttl'])) {
            $fresh = ($now - (int)$meta['generated_at']) <= (int)$meta['ttl'];
            if ($fresh) {
                echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel
                echo $cache;
                exit;
            }
        }

        // Build fresh feed
        $result = $this->build_feed_string($s);
        if (is_wp_error($result)) {
            status_header(500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Feed generation failed: ' . $result->get_error_message();
            exit;
        }

        list($csv, $stats) = $result;
        wp_cache_set(self::CACHE_KEY, $csv, 'bbt_feed', (int)$s['cache_ttl']);
        wp_cache_set(self::CACHE_META, [
            'generated_at' => $now,
            'ttl'          => (int)$s['cache_ttl'],
            'count'        => (int)$stats['count'],
            'duration_ms'  => (int)$stats['duration_ms'],
        ], 'bbt_feed', (int)$s['cache_ttl']);

        update_option('bbt_feed_last_log', [
            'generated_at' => current_time('timestamp'),
            'count'        => (int)$stats['count'],
            'duration_ms'  => (int)$stats['duration_ms'],
            'ok'           => 1,
        ], false);

        echo "\xEF\xBB\xBF";
        echo $csv;
        exit;
    }

    /* ---------------- Feed builder ---------------- */

    private function detect_taxonomy(string $post_type) : string {
        if ($post_type === 'product' && taxonomy_exists('product_cat')) return 'product_cat';
        if (taxonomy_exists('buyback_category')) return 'buyback_category'; // Default Buyback Toolkit taxonomy
        $taxes = get_object_taxonomies($post_type, 'objects');
        foreach ($taxes as $t) if (!empty($t->hierarchical)) return $t->name;
        return '';
    }

    /**
     * Builds the CSV feed string.
     *
     * @param array $s Plugin settings.
     * @return array|\WP_Error [CSV string, stats array] on success, WP_Error on failure.
     */
    private function build_feed_string(array $s) {
        $start = microtime(true);

        $post_type = $s['post_type'] ?: 'buyback_item';
        $taxonomy  = $s['taxonomy'] ?: $this->detect_taxonomy($post_type);

        $args = [
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'fields'         => 'ids', // Only fetch IDs for efficiency
            'posts_per_page' => -1,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true, // Disable SQL_CALC_FOUND_ROWS
        ];

        // Handle taxonomy filtering
        $tax_query = [];
        if ($taxonomy) {
            $include_ids = array_filter(array_map('intval', explode(',', $s['include_taxonomies'])));
            $exclude_ids = array_filter(array_map('intval', explode(',', $s['exclude_taxonomies'])));

            if (!empty($include_ids)) {
                $tax_query[] = [
                    'taxonomy' => $taxonomy,
                    'field'    => 'term_id',
                    'terms'    => $include_ids,
                    'operator' => 'IN',
                ];
            }
            if (!empty($exclude_ids)) {
                $tax_query[] = [
                    'taxonomy' => $taxonomy,
                    'field'    => 'term_id',
                    'terms'    => $exclude_ids,
                    'operator' => 'NOT IN',
                ];
            }
        }
        if (!empty($tax_query)) {
            // Combine include/exclude queries correctly
            if (count($tax_query) > 1) {
                 $args['tax_query']['relation'] = 'AND';
            }
            $args['tax_query'] = array_merge($args['tax_query'] ?? [], $tax_query);
        }

        // WooCommerce in-stock filter
        if ($post_type === 'product' && $s['only_instock']) {
            $args['meta_query'][] = [
                'key'   => '_stock_status',
                'value' => 'instock',
            ];
        }

        $args = apply_filters('buyback_feed_query_args', $args, $s);

        $q = new \WP_Query($args);
        if (is_wp_error($q)) {
            update_option('bbt_feed_last_log', [
                'generated_at' => current_time('timestamp'),
                'ok'           => 0,
                'error'        => $q->get_error_message(),
            ], false);
            return $q;
        }

        $ids = $q->posts ?: [];
        if ($ids) {
            // Prime caches for posts and meta to speed up subsequent get_* calls
            update_post_caches($ids, $post_type, false, true);
            update_meta_cache('post', $ids);
        }

        // Stream output to php://temp for memory efficiency on large feeds
        $fh = fopen('php://temp', 'w+');
        if (!$fh) return new \WP_Error('bbt_feed_io', 'Unable to open temp stream for CSV.');

        // Define CSV headers
        $headers = [
            'productid','productname','producturl',
            'price_new','price_likenew','price_excellent','price_verygood','price_good','price_heavilyused','price_defective'
        ];
        fputcsv($fh, $headers);

        $count = 0;
        $price_fields = [
            'price_new','price_likenew','price_excellent','price_verygood',
            'price_good','price_heavilyused','price_defective'
        ];

        foreach ($ids as $id) {
            $title = get_the_title($id);
            $permalink = get_permalink($id);
            if ($s['use_custom_url_base'] && !empty($s['custom_url_base'])) {
                $slug = get_post_field('post_name', $id);
                $permalink = untrailingslashit($s['custom_url_base']) . '/' . $slug . '/';
            }

            $row = [
                'productid'   => (string)$id,
                'productname' => html_entity_decode($title ?? '', ENT_QUOTES, 'UTF-8'),
                'producturl'  => $permalink,
            ];

            // --- Determine Pricing Mode ---
            $mode = $s['pricing_mode'];
            if ($mode === 'auto') {
                $has_direct_mapping = false;
                foreach ($price_fields as $_k) {
                    if (!empty($s['price_map'][$_k])) {
                        $has_direct_mapping = true;
                        break;
                    }
                }
                $mode = $has_direct_mapping ? 'direct' : 'computed';
            }

            if ($mode === 'computed') {
                // --- COMPUTED PRICING LOGIC (Enhanced) ---
                $base_price_raw = get_post_meta($id, $s['base_price_key'], true);
                $base_price = $this->normalize_number($base_price_raw);

                if ($base_price === null) {
                    // If base price is missing/unparseable, leave all prices empty for this item
                    foreach ($price_fields as $key) {
                        $row[$key] = '';
                    }
                } else {
                    $base_price = (float) $base_price;

                    // Retrieve multipliers array (handles serialized PHP arrays)
                    $multipliers_raw = get_post_meta($id, $s['multipliers_key'], true);
                    $multipliers = [];

                    // Ensure $multipliers_raw is an array
                    if (is_array($multipliers_raw)) {
                        $multipliers = $multipliers_raw;
                    } elseif (is_string($multipliers_raw)) {
                         // Attempt to unserialize if it's a string (could be PHP serialized or JSON)
                        $maybe_unserialized = maybe_unserialize($multipliers_raw);
                        if (is_array($maybe_unserialized)) {
                             $multipliers = $maybe_unserialized;
                        } else {
                            // Fallback: Try JSON decode if maybe_unserialize failed
                            $maybe_json = json_decode($multipliers_raw, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($maybe_json)) {
                                $multipliers = $maybe_json;
                            }
                            // If both fail, $multipliers remains empty, leading to empty prices below
                        }
                    }
                    // If $multipliers_raw is neither array nor string, $multipliers stays empty


                    // Calculate price for each condition using the mapped multiplier key
                    foreach ($price_fields as $key) {
                        $mapped_multiplier_key = $s['multiplier_map'][$key] ?? ''; // e.g., 'new', 'likenew'
                        $row[$key] = '';

                        if ($mapped_multiplier_key !== '' && isset($multipliers[$mapped_multiplier_key])) {
                            $multiplier_value_raw = $multipliers[$mapped_multiplier_key];
                            $multiplier_value = $this->normalize_number($multiplier_value_raw);

                            if ($multiplier_value !== null) {
                                $calculated_price = (float) $multiplier_value * $base_price;
                                $row[$key] = number_format($calculated_price, (int)$s['decimal_precision'], '.', '');
                            }
                            // If multiplier value is unparsable, price cell remains empty
                        }
                        // If multiplier key not found in item's data, price cell remains empty
                    }
                }

            } else {
                // --- DIRECT PRICING MODE ---
                foreach ($price_fields as $key) {
                    $mapped_meta_key = $s['price_map'][$key] ?? '';
                    $val = '';
                    if ($mapped_meta_key !== '') {
                        $price_raw = get_post_meta($id, $mapped_meta_key, true);
                        $norm_price = $this->normalize_number($price_raw);
                        if ($norm_price !== null) {
                            $val = number_format((float)$norm_price, (int)$s['decimal_precision'], '.', '');
                        }
                    }
                    $row[$key] = $val;
                }
            }

            // Allow customization per row
            $row = apply_filters('buyback_feed_row', $row, $id, $s);

            // Write row ensuring column order matches header
            fputcsv($fh, [
                $row['productid'] ?? '',
                $row['productname'] ?? '',
                $row['producturl'] ?? '',
                $row['price_new'] ?? '',
                $row['price_likenew'] ?? '',
                $row['price_excellent'] ?? '',
                $row['price_verygood'] ?? '',
                $row['price_good'] ?? '',
                $row['price_heavilyused'] ?? '',
                $row['price_defective'] ?? '',
            ]);
            $count++;
        }

        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        $duration_ms = (int)round((microtime(true) - $start) * 1000);

        return [$csv, ['count'=>$count, 'duration_ms'=>$duration_ms]];
    }

    /**
     * Normalizes a raw price/multiplier string/number to a standard numeric string.
     * Handles common formats like "1.234,56", "1,234.56", "1234.56".
     *
     * @param mixed $raw The raw value to normalize.
     * @return string|null Normalized numeric string, or null if unparseable.
     */
    private function normalize_number($raw) : ?string {
        if ($raw === '' || $raw === null) return null;
        if (is_float($raw) || is_int($raw)) return (string) $raw; // Already numeric

        $str_val = (string) $raw;
        if ($str_val === '0' || $str_val === '0.0' || $str_val === '0.00') return '0';

        // Standardize decimal separator to dot
        // Assumes comma is thousand separator if dot is present, or vice versa.
        if (strpos($str_val, ',') !== false && strpos($str_val, '.') !== false) {
            // Has both, assume comma is thousand sep, dot is decimal
            $str_val = str_replace(',', '', $str_val); // Remove thousand sep
        } elseif (strpos($str_val, ',') !== false) {
            // Only comma, assume it's decimal
            $str_val = str_replace(',', '.', $str_val);
        }
        // Remove any remaining non-numeric characters except dot and minus
        $norm = preg_replace('/[^0-9.\-]/', '', $str_val);

        if (is_numeric($norm)) return $norm;
        return null;
    }


    /* ---------------- Cache & invalidation ---------------- */

    public function prewarm_cache() {
        $s = $this->settings();
        if (empty($s['enabled'])) return;
        $res = $this->build_feed_string($s);
        if (!is_wp_error($res)) {
            list($csv, $stats) = $res;
            wp_cache_set(self::CACHE_KEY, $csv, 'bbt_feed', (int)$s['cache_ttl']);
            wp_cache_set(self::CACHE_META, [
                'generated_at' => time(),
                'ttl'          => (int)$s['cache_ttl'],
                'count'        => (int)$stats['count'],
                'duration_ms'  => (int)$stats['duration_ms'],
            ], 'bbt_feed', (int)$s['cache_ttl']);
            update_option('bbt_feed_last_log', [
                'generated_at' => current_time('timestamp'),
                'count'        => (int)$stats['count'],
                'duration_ms'  => (int)$stats['duration_ms'],
                'ok'           => 1,
                'cron'         => 1,
            ], false);
        } else {
            update_option('bbt_feed_last_log', [
                'generated_at' => current_time('timestamp'),
                'ok'           => 0,
                'error'        => $res->get_error_message(),
                'cron'         => 1,
            ], false);
        }
    }

    public function bust_cache() {
        wp_cache_delete(self::CACHE_KEY, 'bbt_feed');
        wp_cache_delete(self::CACHE_META, 'bbt_feed');
        // Optionally clear last log marker if desired on manual bust
        // delete_option('bbt_feed_last_log');
    }

    public function bust_cache_on_content_change($post_id, $post) {
        $s = $this->settings();
        if ($post && $post->post_type === ($s['post_type'] ?? 'buyback_item')) $this->bust_cache();
    }

    public function bust_cache_on_delete($post_id) {
        $this->bust_cache();
    }

    public function bust_cache_on_price_change($meta_id, $post_id, $meta_key, $_value) {
        $s = $this->settings();
        // Invalidate when mapped price meta changes (direct mode)
        if (in_array($meta_key, array_filter($s['price_map']), true)) $this->bust_cache();
        // Invalidate when computed fields change (base price or multipliers)
        if (in_array($meta_key, [$s['base_price_key'], $s['multipliers_key']], true)) $this->bust_cache();
        // Woo stock status if filtering in-stock
        if ($s['post_type'] === 'product' && $s['only_instock'] && $meta_key === '_stock_status') $this->bust_cache();
    }

    /* ---------------- Cron schedule ---------------- */

    public function register_custom_cron_schedule($schedules) {
        $s = $this->settings();
        $interval = max(300, (int)($s['cron_interval'] ?? 900));
        $schedules['bbt_feed_custom'] = [
            'interval' => $interval,
            'display'  => 'Buyback Feed Prewarm (' . $interval . 's)',
        ];
        return $schedules;
    }

    public function maybe_reschedule_cron($old_value, $value, $option) {
        // Clear existing schedule
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);

        // Schedule new one if enabled
        if (!empty($value['cron_enabled'])) {
            // Ensure custom schedule is registered
            $this->register_custom_cron_schedule([]);
            wp_schedule_event(time() + 60, 'bbt_feed_custom', self::CRON_HOOK);
        }
    }

    /* ---------------- Admin UI ---------------- */

    public function admin_menu() {
        add_options_page(
            __('Buyback Feed', 'buyback-feed-exporter'),
            __('Buyback Feed', 'buyback-feed-exporter'),
            'manage_options',
            'bbt-feed',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting(self::OPT_KEY, self::OPT_KEY, function($in){ return $this->sanitize_settings((array)$in); });

        add_settings_section('bbt_main', __('Feed Settings', 'buyback-feed-exporter'), function(){
            echo '<p>'.esc_html__('Configure the CSV feed for affiliate partners.', 'buyback-feed-exporter').'</p>';
        }, 'bbt-feed');

        // General fields
        $fields = [
            ['enabled','Enable CSV feed','checkbox'],
            ['feed_slug','Feed slug (URL path, e.g., /buyback-feed.csv)','text'],
            ['cache_ttl','Cache TTL (seconds, default 900)','number'],
            ['post_type','Post Type (buyback_item or product for Woo)','text'],
            ['only_instock','WooCommerce: Only in-stock items','checkbox'],
            ['taxonomy','Taxonomy (leave blank to auto-detect, e.g., buyback_category)','text'],
            ['include_taxonomies','Include categories (term IDs, comma-separated)','text'],
            ['exclude_taxonomies','Exclude categories (term IDs, comma-separated)','text'],
            ['use_custom_url_base','Use custom product URL base','checkbox'],
            ['custom_url_base','Custom product URL base (e.g., https://example.com/buyback)','text'],
            ['access_mode','Access Control','select',['public'=>'Public','token'=>'Token required']],
            ['access_token','Access token (plain text; saves hashed). Leave blank to keep unchanged.','password'],
            ['cron_enabled','Enable prewarm WP-Cron','checkbox'],
            ['cron_interval','Prewarm interval seconds (default 900)','number'],
        ];
        foreach ($fields as $f) {
            add_settings_field('bbt_'.$f[0], esc_html($f[1]), [$this,'field_renderer'], 'bbt-feed', 'bbt_main', ['key'=>$f[0], 'type'=>$f[2], 'choices'=>$f[3] ?? []]);
        }

        // Direct per-condition mapping
        add_settings_section('bbt_price', __('Price Source Mapping (Direct)', 'buyback-feed-exporter'), function(){
            echo '<p>'.esc_html__('Map meta keys for each condition directly. Leave blank if using computed pricing.', 'buyback-feed-exporter').'</p>';
        }, 'bbt-feed');

        $price_keys = [
            'price_new'         => 'Meta key for "price_new"',
            'price_likenew'     => 'Meta key for "price_likenew"',
            'price_excellent'   => 'Meta key for "price_excellent"',
            'price_verygood'    => 'Meta key for "price_verygood"',
            'price_good'        => 'Meta key for "price_good"',
            'price_heavilyused' => 'Meta key for "price_heavilyused"',
            'price_defective'   => 'Meta key for "price_defective"',
        ];
        foreach ($price_keys as $k => $label) {
            add_settings_field('bbt_pm_'.$k, esc_html($label), [$this,'price_map_renderer'], 'bbt-feed', 'bbt_price', ['key'=>$k]);
        }

        // Computed pricing section
        add_settings_section('bbt_computed', __('Computed Pricing (Base × Multipliers)', 'buyback-feed-exporter'), function(){
            echo '<p>'.esc_html__('Configure how to calculate prices using a base price and condition multipliers.', 'buyback-feed-exporter').'</p>';
            echo '<p><strong>For Buyback Toolkit:</strong> Use Pricing Mode <code>Computed</code>. Base Meta Key <code>_bb_base_price</code>. Multipliers Meta Key <code>_bb_multipliers</code>.</p>';
        }, 'bbt-feed');

        add_settings_field('bbt_pricing_mode', __('Pricing mode', 'buyback-feed-exporter'), [$this,'field_renderer'], 'bbt-feed', 'bbt_computed', [
            'key'=>'pricing_mode','type'=>'select','choices'=>[
                'auto'=>'Auto (prefer direct mapping; fallback to computed)',
                'direct'=>'Direct (only per-condition meta keys)',
                'computed'=>'Computed (base × multipliers only)',
            ]
        ]);
        add_settings_field('bbt_base_price_key', __('Base price meta key', 'buyback-feed-exporter'), [$this,'field_renderer'], 'bbt-feed', 'bbt_computed', ['key'=>'base_price_key','type'=>'text']);
        add_settings_field('bbt_multipliers_key', __('Multipliers meta key (should contain an array/object)', 'buyback-feed-exporter'), [$this,'field_renderer'], 'bbt-feed', 'bbt_computed', ['key'=>'multipliers_key','type'=>'text']);

        $labels = [
            'price_new'         => 'Multiplier key for NEW (e.g., "new")',
            'price_likenew'     => 'Multiplier key for LIKE NEW (e.g., "like_new")',
            'price_excellent'   => 'Multiplier key for EXCELLENT (e.g., "excellent")',
            'price_verygood'    => 'Multiplier key for VERY GOOD (e.g., "very_good")',
            'price_good'        => 'Multiplier key for GOOD (e.g., "good")',
            'price_heavilyused' => 'Multiplier key for HEAVILY USED (e.g., "heavily_used")',
            'price_defective'   => 'Multiplier key for DEFECTIVE (e.g., "defective")',
        ];
        foreach ($labels as $k=>$label) {
            add_settings_field('bbt_mm_'.$k, esc_html($label), function($args){
                $s = $this->settings();
                $k = $args['key'];
                $name = self::OPT_KEY . '[multiplier_map]['.$k.']';
                printf('<input type="text" name="%s" value="%s" class="regular-text" placeholder="%s"/>',
                    esc_attr($name),
                    esc_attr((string)($s['multiplier_map'][$k] ?? '')),
                    esc_attr($k) // Placeholder shows the CSV column name
                );
                echo '<p class="description">Key inside your <code>' . esc_html($s['multipliers_key']) . '</code> meta array.</p>';
            }, 'bbt-feed', 'bbt_computed', ['key'=>$k]);
        }
        add_settings_field('bbt_decimal_precision', __('Decimal precision', 'buyback-feed-exporter'), [$this,'field_renderer'], 'bbt-feed', 'bbt_computed', ['key'=>'decimal_precision','type'=>'number']);
    }

    public function field_renderer($args) {
        $s = $this->settings();
        $k = $args['key'];
        $type = $args['type'];
        $name = self::OPT_KEY . '[' . $k . ']';

        if ($type === 'checkbox') {
            printf('<label><input type="checkbox" name="%s" value="1" %s> %s</label>',
                esc_attr($name),
                checked(!empty($s[$k]), 1, false),
                ''
            );
        } elseif ($type === 'number') {
            printf('<input type="number" min="0" name="%s" value="%s" class="regular-text" />',
                esc_attr($name),
                esc_attr((string)$s[$k])
            );
        } elseif ($type === 'select') {
            echo '<select name="'.esc_attr($name).'">';
            foreach (($args['choices'] ?? []) as $val => $label) {
                printf('<option value="%s" %s>%s</option>',
                    esc_attr($val),
                    selected($s[$k] ?? '', $val, false),
                    esc_html($label)
                );
            }
            echo '</select>';
        } else {
            $type_attr = $type === 'password' ? 'password' : 'text';
            $value = $type === 'password' ? '' : (string)($s[$k] ?? '');
            printf('<input type="%s" name="%s" value="%s" class="regular-text" />',
                esc_attr($type_attr),
                esc_attr($name),
                esc_attr($value)
            );
            if ($k === 'feed_slug') {
                echo '<p class="description">Must start with "/". Accepted with or without trailing slash.</p>';
            }
            if ($k === 'access_token') {
                echo '<p class="description">Enter a new token to rotate. Leave blank to keep the existing token.</p>';
            }
            if ($k === 'include_taxonomies' || $k === 'exclude_taxonomies') {
                echo '<p class="description">Comma-separated term IDs (e.g., 10,15,22). Leave empty to ignore.</p>';
            }
            if ($k === 'taxonomy') {
                 echo '<p class="description">Leave blank to auto-detect (e.g., buyback_category).</p>';
            }
             if ($k === 'custom_url_base') {
                 echo '<p class="description">Used if "Use custom product URL base" is checked.</p>';
            }
        }
    }

    public function price_map_renderer($args) {
        $s = $this->settings();
        $k = $args['key'];
        $name = self::OPT_KEY . '[price_map][' . $k . ']';
        printf('<input type="text" name="%s" value="%s" class="regular-text" placeholder="%s"/>',
            esc_attr($name),
            esc_attr((string)($s['price_map'][$k] ?? '')),
            esc_attr('_bb_price_' . $k) // Suggestive placeholder
        );
         echo '<p class="description">Meta key storing the direct price for this condition.</p>';
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) return;
        $s = $this->settings();
        $log = get_option('bbt_feed_last_log', []);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Buyback Feed Exporter', 'buyback-feed-exporter'); ?></h1>
            <?php if (!empty($_GET['settings-updated'])): ?>
                <div class="updated notice"><p><?php esc_html_e('Settings saved.', 'buyback-feed-exporter'); ?></p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php
                settings_fields(self::OPT_KEY);
                do_settings_sections('bbt-feed');
                submit_button();
                ?>
            </form>

            <hr/>
            <h2><?php esc_html_e('Actions', 'buyback-feed-exporter'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('bbt_feed_regen'); ?>
                <input type="hidden" name="action" value="bbt_feed_regenerate" />
                <?php submit_button(__('Regenerate now (bust cache)', 'buyback-feed-exporter'), 'secondary'); ?>
            </form>

            <h2><?php esc_html_e('Status', 'buyback-feed-exporter'); ?></h2>
            <table class="widefat striped">
                <tbody>
                <tr><th><?php esc_html_e('Enabled', 'buyback-feed-exporter'); ?></th><td><?php echo $s['enabled'] ? 'Yes' : 'No'; ?></td></tr>
                <tr><th><?php esc_html_e('Feed URL', 'buyback-feed-exporter'); ?></th><td><a href="<?php echo esc_url(home_url($s['feed_slug'])); ?>" target="_blank" rel="noopener"><?php echo esc_html( home_url( $s['feed_slug'] ) ); ?></a></td></tr>
                <tr><th><?php esc_html_e('Cache TTL', 'buyback-feed-exporter'); ?></th><td><?php echo (int)$s['cache_ttl']; ?> s</td></tr>
                <tr><th><?php esc_html_e('Cron prewarm', 'buyback-feed-exporter'); ?></th><td><?php echo $s['cron_enabled'] ? 'On' : 'Off'; ?> (<?php echo (int)$s['cron_interval']; ?> s)</td></tr>
                <tr><th><?php esc_html_e('Access mode', 'buyback-feed-exporter'); ?></th><td><?php echo esc_html(ucfirst($s['access_mode'])); ?><?php if($s['access_mode']==='token'): ?> (<?php echo !empty($s['access_token']) ? 'Token Set' : 'No Token'; ?>)<?php endif;?></td></tr>
                <tr><th><?php esc_html_e('Pricing Mode', 'buyback-feed-exporter'); ?></th><td><?php echo esc_html(strtoupper($s['pricing_mode'])); ?></td></tr>
                <tr><th><?php esc_html_e('Last generation', 'buyback-feed-exporter'); ?></th>
                    <td>
                        <?php
                        if (!empty($log['generated_at'])) {
                            echo esc_html( date_i18n( get_option('date_format').' '.get_option('time_format'), (int)$log['generated_at'] ) );
                            echo ' — ';
                            echo !empty($log['ok']) ? '<span style="color:green;">OK</span>' : '<span style="color:red;">ERROR</span>';
                            if (!empty($log['count'])) echo ' — ' . intval($log['count']) . ' items';
                            if (!empty($log['duration_ms'])) echo ' — ' . intval($log['duration_ms']) . ' ms';
                            if (!empty($log['error'])) echo ' — <strong>Error:</strong> ' . esc_html($log['error']);
                        } else {
                            echo '-';
                        }
                        ?>
                    </td>
                </tr>
                </tbody>
            </table>

            <h3 style="margin-top: 20px;"><?php esc_html_e('Schema & Tips', 'buyback-feed-exporter'); ?></h3>
            <p>
                <strong>CSV Header Schema:</strong><br>
                <code>productid,productname,producturl,price_new,price_likenew,price_excellent,price_verygood,price_good,price_heavilyused,price_defective</code>
            </p>
            <p>
                <strong>Recommended Setup for Buyback Toolkit:</strong> <br>
                Set <strong>Pricing mode</strong> to <code>Computed</code>. <br>
                <strong>Base price meta key:</strong> <code>_bb_base_price</code><br>
                <strong>Multipliers meta key:</strong> <code>_bb_multipliers</code><br>
                Ensure the keys inside your `_bb_multipliers` array match the defaults (e.g., <code>new</code>, <code>like_new</code>, <code>excellent</code>, etc.). The plugin will multiply the base price by the corresponding multiplier for each condition.
            </p>
             <p>
                <strong>Access Token:</strong> If using Token mode, affiliates access the feed via <code>GET /buyback-feed.csv?key=YOUR_TOKEN</code> or by sending an <code>Authorization: Bearer YOUR_TOKEN</code> header.
            </p>
        </div>
        <?php
    }

    public function handle_regenerate() {
        if (!current_user_can('manage_options')) wp_die('Not allowed');
        check_admin_referer('bbt_feed_regen');
        $this->bust_cache();
        $this->prewarm_cache(); // Generates new cache immediately
        wp_redirect(add_query_arg('settings-updated','1', admin_url('options-general.php?page=bbt-feed')));
        exit;
    }
}

Plugin::instance();

/**
 * Public Filters:
 *  - buyback_feed_query_args( array $args, array $settings )
 *  - buyback_feed_row( array $row, int $post_id, array $settings )
 *  - buyback_feed_filename( string $filename )
 *  - buyback_feed_headers( array $headers )
 */
