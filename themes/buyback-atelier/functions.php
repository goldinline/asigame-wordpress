<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
add_action('after_setup_theme', function(){
  add_theme_support('title-tag');
  add_theme_support('post-thumbnails');
  add_theme_support('html5', ['search-form','gallery','caption','style','script']);
  add_theme_support('custom-logo', [ 'height'=>60, 'width'=>60, 'flex-height'=>true, 'flex-width'=>true ]);
  register_nav_menus(['primary'=>__('Primary Menu','buyback-atelier'),'footer'=>__('Footer Menu','buyback-atelier')]);
});
add_action('wp_enqueue_scripts', function(){
  wp_enqueue_style('buyback-atelier-style', get_stylesheet_uri(), [], '1.0.1');
  if ( file_exists( get_template_directory() . '/assets/css/theme.css' ) ) {
    wp_enqueue_style('buyback-atelier-theme', get_template_directory_uri().'/assets/css/theme.css', ['buyback-atelier-style'], '1.0.1');
  }
  if ( file_exists( get_template_directory() . '/assets/js/theme.js' ) ) {
    wp_enqueue_script('buyback-atelier-theme', get_template_directory_uri().'/assets/js/theme.js', [], '1.0.1', true);
  }
});
function ba_buyback_status_badge( $post_id ){ $is_active = get_post_meta($post_id,'_bb_is_active',true)==='1'; echo $is_active?'<span class="badge">Ankauf aktiv</span>':'<span class="badge" style="background:#fee2e2;color:#991b1b">Warteliste</span>'; }

// Logo max-height control
add_action('customize_register', function($wp_customize){
  $wp_customize->add_setting('ba_logo_height', [
    'default' => 48, 'transport' => 'refresh', 'sanitize_callback' => 'absint'
  ]);
  $wp_customize->add_control('ba_logo_height', [
    'type' => 'range',
    'section' => 'title_tagline',
    'label' => __('Logo height (px)', 'buyback-atelier'),
    'input_attrs' => ['min'=>24,'max'=>120,'step'=>2],
  ]);
});

add_action('wp_enqueue_scripts', function(){
  $h = (int) get_theme_mod('ba_logo_height', 48);
  $css = ".site-header .custom-logo, .brand img{max-height:{$h}px;height:auto;width:auto;}";
  wp_add_inline_style('buyback-atelier-style', $css);
});

?>