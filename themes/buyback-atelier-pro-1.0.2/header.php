<?php ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
  <meta charset="<?php bloginfo('charset'); ?>" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<a class="screen-reader-text" href="#content"><?php _e('Skip to content','buyback-atelier'); ?></a>
<header class="site-header" role="banner">
  <div class="container header-inner">
    <a class="brand" href="<?php echo esc_url(home_url('/')); ?>">
      <?php if ( function_exists('the_custom_logo') ) { the_custom_logo(); } ?>
      <span><?php bloginfo('name'); ?></span>
    </a>
    <button class="nav-toggle" aria-expanded="false" aria-controls="primary-menu" aria-label="Menu">☰</button>
    <nav class="nav" id="primary-menu" aria-label="Primary">
      <?php wp_nav_menu([
        'theme_location'=>'primary',
        'container'=>false,
        'menu_class'=>'menu',
        'items_wrap'=>'<ul class="%2$s">%3$s</ul>',
        'fallback_cb'=>false
      ]); ?>
    </nav>
  </div>
</header>
<main id="content" class="site-main" role="main">