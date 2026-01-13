<?php get_header(); ?>
<?php if ( function_exists('ba_breadcrumbs') ) ba_breadcrumbs(); ?>
<div class="container" style="padding:24px 0">
  <?php while ( have_posts() ) : the_post(); ?>
    <article class="content"><?php the_content(); ?></article>
  <?php endwhile; ?>
</div>
<?php get_footer(); ?>