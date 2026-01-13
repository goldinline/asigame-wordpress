<?php
if ( ! defined('ABSPATH') ) exit;

if ( ! function_exists('ba_setup') ){
  function ba_setup(){
    load_theme_textdomain('buyback-atelier', get_template_directory().'/languages');
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('html5', ['script','style','search-form','gallery','caption']);
    add_theme_support('custom-logo', [
      'height'      => 80,
      'width'       => 240,
      'flex-height' => true,
      'flex-width'  => true,
      'unlink-homepage-logo' => false,
    ]);
    register_nav_menus([
      'primary' => __('Primary Menu','buyback-atelier'),
      'footer'  => __('Footer Menu','buyback-atelier')
    ]);
  }
}
add_action('after_setup_theme','ba_setup');

function ba_ver($path){ $f = get_template_directory().$path; return file_exists($f)? filemtime($f) : '1.0.2'; }

add_action('wp_enqueue_scripts', function(){
  wp_enqueue_style('ba-style', get_stylesheet_uri(), [], ba_ver('/style.css'));
  wp_enqueue_script('ba-theme', get_template_directory_uri().'/assets/js/theme.js', [], ba_ver('/assets/js/theme.js'), true);
});

add_action('customize_register', function($wp){
  $wp->add_section('ba_style', ['title'=>__('Theme Style','buyback-atelier'),'priority'=>30]);
  $wp->add_setting('ba_brand', ['default'=>'#0b6bff','transport'=>'postMessage']);
  $wp->add_control(new WP_Customize_Color_Control($wp,'ba_brand',[ 'label'=>__('Brand color','buyback-atelier'),'section'=>'ba_style']));
  $wp->add_setting('ba_container',['default'=>1200,'transport'=>'postMessage']);
  $wp->add_control('ba_container',['type'=>'number','label'=>__('Max container width (px)','buyback-atelier'),'section'=>'ba_style','input_attrs'=>['min'=>960,'max'=>1440]]);
  $wp->add_setting('ba_logo_h',['default'=>40,'transport'=>'postMessage']);
  $wp->add_control('ba_logo_h',['type'=>'number','label'=>__('Logo height (desktop, px)','buyback-atelier'),'section'=>'ba_style','input_attrs'=>['min'=>20,'max'=>160,'step'=>1]]);
  $wp->add_setting('ba_logo_h_m',['default'=>32,'transport'=>'postMessage']);
  $wp->add_control('ba_logo_h_m',['type'=>'number','label'=>__('Logo height (mobile, px)','buyback-atelier'),'section'=>'ba_style','input_attrs'=>['min'=>16,'max'=>120,'step'=>1]]);
});

add_action('wp_head', function(){
  $brand = get_theme_mod('ba_brand','#0b6bff');
  $container = (int) get_theme_mod('ba_container',1200);
  $logo_h = (int) get_theme_mod('ba_logo_h',40);
  $logo_h_m = (int) get_theme_mod('ba_logo_h_m',32);
  echo '<style>:root{--brand:'.esc_attr($brand).';--container:'.esc_attr($container).'px;--logo-h:'.esc_attr($logo_h).'px;--logo-h-m:'.esc_attr($logo_h_m).'px;}</style>';
});

function ba_breadcrumbs(){
  if ( is_front_page() ) return;
  $items = [['url'=>home_url('/'),'label'=>__('Home','buyback-atelier')]];
  if ( is_tax('buyback_category') ){
    $term = get_queried_object();
    $items[] = ['url'=>'','label'=>$term->name];
  } elseif ( is_singular('buyback_item') ){
    $items[] = ['url'=> get_post_type_archive_link('buyback_item'), 'label'=>__('Buyback Items','buyback-atelier')];
    $items[] = ['url'=>'','label'=>get_the_title()];
  } elseif ( is_post_type_archive('buyback_item') ){
    $items[] = ['url'=>'','label'=>__('Buyback Items','buyback-atelier')];
  }
  if ( count($items) <= 1 ) return;
  echo '<nav class="breadcrumbs container" aria-label="Breadcrumbs" itemscope itemtype="https://schema.org/BreadcrumbList">';
  foreach($items as $i=>$it){
    echo '<span itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
    if($it['url']) echo '<a itemprop="item" href="'.esc_url($it['url']).'"><span itemprop="name">'.esc_html($it['label']).'</span></a>';
    else echo '<span itemprop="name">'.esc_html($it['label']).'</span>';
    echo '<meta itemprop="position" content="'.($i+1).'" />';
    if($i < count($items)-1) echo ' / ';
    echo '</span>';
  }
  echo '</nav>';
}
