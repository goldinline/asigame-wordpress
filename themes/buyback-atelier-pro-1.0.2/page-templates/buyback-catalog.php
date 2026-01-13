<?php
/**
 * Template Name: Buyback Catalog
 */
get_header();
$paged = max(1, get_query_var('paged') ?: get_query_var('page') ?: 1);
$args  = [ 'post_type'=>'buyback_item', 'posts_per_page'=>12, 'paged'=>$paged ];
if ( ! empty($_GET['cat']) ) $args['tax_query']=[[ 'taxonomy'=>'buyback_category','field'=>'slug','terms'=>sanitize_text_field($_GET['cat']) ]];
if ( ! empty($_GET['s']) ) $args['s'] = sanitize_text_field($_GET['s']);
$q = new WP_Query($args);
?>
<div class="container hero"><h1><?php the_title(); ?></h1><p class="meta"><?php _e('Browse devices and start your quote.','buyback-atelier'); ?></p></div>
<div class="container">
  <?php $terms = get_terms(['taxonomy'=>'buyback_category','hide_empty'=>false]); if( ! is_wp_error($terms) && $terms ): ?>
    <nav class="nav" style="flex-wrap:wrap;gap:8px;margin-bottom:14px">
      <a class="btn btn-ghost" href="<?php echo esc_url( get_permalink() ); ?>"><?php esc_html_e('All','buyback-atelier'); ?></a>
      <?php foreach($terms as $t): $url = add_query_arg('cat',$t->slug,get_permalink()); ?>
        <a class="btn btn-ghost" href="<?php echo esc_url($url); ?>"><?php echo esc_html($t->name); ?></a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>

  <form class="filter" method="get" action="<?php echo esc_url( get_permalink() ); ?>" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:12px">
    <input type="text" name="s" placeholder="<?php echo esc_attr__('Search…','buyback-atelier'); ?>" value="<?php echo isset($_GET['s'])?esc_attr($_GET['s']):''; ?>"/>
    <?php if( ! empty($_GET['cat']) ): ?><input type="hidden" name="cat" value="<?php echo esc_attr($_GET['cat']); ?>" /><?php endif; ?>
    <button class="btn btn-primary" type="submit"><?php esc_html_e('Filter','buyback-atelier'); ?></button>
  </form>

  <?php if ( $q->have_posts() ) : ?>
    <div class="grid">
      <?php while ( $q->have_posts() ) : $q->the_post(); get_template_part('template-parts/buyback-item-card'); endwhile; ?>
    </div>
    <div class="p" style="margin:24px 0;">
      <?php echo paginate_links(['total'=>$q->max_num_pages]); ?>
    </div>
  <?php else: ?>
    <p><?php esc_html_e('No devices found.','buyback-atelier'); ?></p>
  <?php endif; wp_reset_postdata(); ?>
</div>
<?php get_footer(); ?>