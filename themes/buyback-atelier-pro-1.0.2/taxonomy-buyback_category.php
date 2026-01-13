<?php get_header(); $term = get_queried_object(); ?>
<?php if ( function_exists('ba_breadcrumbs') ) ba_breadcrumbs(); ?>
<div class="container hero">
  <h1><?php echo esc_html($term->name); ?></h1>
  <?php if ( ! empty($term->description) ) : ?><p class="meta"><?php echo esc_html($term->description); ?></p><?php endif; ?>
</div>
<div class="container">
  <div class="grid">
  <?php if ( have_posts() ) : while ( have_posts() ) : the_post();
    get_template_part('template-parts/buyback-item-card');
  endwhile; else: ?>
    <p><?php _e('No devices in this category yet.','buyback-atelier'); ?></p>
  <?php endif; ?>
  </div>
  <div style="margin:24px 0"><?php the_posts_pagination(); ?></div>
</div>
<?php get_footer(); ?>