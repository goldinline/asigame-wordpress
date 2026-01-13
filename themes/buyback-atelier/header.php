<?php ?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo('charset'); ?>" /><meta name="viewport" content="width=device-width, initial-scale=1" /><?php wp_head(); ?></head>
<body <?php body_class(); ?>>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="<?php echo esc_url(home_url('/')); ?>"><?php if ( has_custom_logo() ) { the_custom_logo(); } ?><span><?php bloginfo('name'); ?></span></a>
    <button class="menu-toggle" aria-controls="primary-menu" aria-expanded="false">☰ <span><?php esc_html_e('Menu','buyback-atelier'); ?></span></button>
    <nav class="nav" id="primary-menu" aria-label="<?php esc_attr_e('Primary','buyback-atelier'); ?>">
      <?php wp_nav_menu(['theme_location'=>'primary','container'=>false,'menu_class'=>'menu primary-menu','fallback_cb'=>false]); ?>
    </nav>
  </div>
</header>
<main class="site-main">