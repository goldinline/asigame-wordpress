<?php get_header(); ?>
<div class="container hero"><h1><?php bloginfo('name'); ?></h1><p class="meta"><?php bloginfo('description'); ?></p></div>
<div class="container">
  <?php if ( have_posts() ) : while ( have_posts() ) : the_post(); ?>
    <article class="card" style="margin-bottom:18px">
      <div class="p">
        <h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
        <div class="meta"><?php the_time(get_option('date_format')); ?></div>
        <div><?php the_excerpt(); ?></div>
      </div>
    </article>
  <?php endwhile; the_posts_pagination(); else: ?>
    <p><?php _e('Nothing found.','buyback-atelier'); ?></p>
  <?php endif; ?>
</div>
<?php get_footer(); ?>