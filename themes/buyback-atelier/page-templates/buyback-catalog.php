<?php
/**
 * Template Name: Buyback Catalog
 * Description: Grid of Buyback Items with category chips.
 */
get_header();

$paged = max( 1, get_query_var('paged') ?: get_query_var('page') ?: 1 );
$args  = [
  'post_type'      => 'buyback_item',
  'posts_per_page' => 12,
  'paged'          => $paged,
];

// Optional category filter via ?cat=slug
if ( ! empty($_GET['cat']) ) {
  $args['tax_query'] = [[
    'taxonomy' => 'buyback_category',
    'field'    => 'slug',
    'terms'    => sanitize_text_field($_GET['cat']),
  ]];
}

$q = new WP_Query($args);
?>
<div class="container hero"><h1><?php the_title(); ?></h1></div>
<div class="container">

  <?php // Category chips
  $terms = get_terms(['taxonomy'=>'buyback_category','hide_empty'=>false]);
  if ( ! is_wp_error($terms) && $terms ) : ?>
    <nav class="nav" style="flex-wrap:wrap;gap:8px;margin-bottom:14px">
      <a class="btn btn-ghost" href="<?php echo esc_url( get_permalink() ); ?>"><?php esc_html_e('All','buyback-atelier'); ?></a>
      <?php foreach($terms as $t):
        $url = add_query_arg('cat', $t->slug, get_permalink()); ?>
        <a class="btn btn-ghost" href="<?php echo esc_url($url); ?>"><?php echo esc_html($t->name); ?></a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>

  <div class="grid">
    <?php if ( $q->have_posts() ) :
      while ( $q->have_posts() ) : $q->the_post();
        get_template_part('template-parts/buyback-item-card');
      endwhile;
    else: ?>
      <p><?php esc_html_e('No devices found.','buyback-atelier'); ?></p>
    <?php endif; wp_reset_postdata(); ?>
  </div>

  <div class="p" style="margin:24px 0;">
    <?php echo paginate_links(['total' => $q->max_num_pages]); ?>
  </div>
</div>
<?php get_footer(); ?>
