<?php get_header(); ?>
<?php if ( function_exists('ba_breadcrumbs') ) ba_breadcrumbs(); ?>
<div class="container hero">
  <h1><?php post_type_archive_title(); ?></h1>
  <p class="meta"><?php _e('Browse devices and start your quote.','buyback-atelier'); ?></p>
</div>
<div class="container">
  <div class="grid">
  <?php if ( have_posts() ) : while ( have_posts() ) : the_post();
    get_template_part('template-parts/buyback-item-card');
  endwhile; else: ?>
    <p><?php _e('No devices found.','buyback-atelier'); ?></p>
  <?php endif; ?>
  </div>
  <div style="margin:24px 0"><?php the_posts_pagination(); ?></div>
</div>
<?php get_footer(); ?>