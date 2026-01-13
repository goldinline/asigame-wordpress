<?php
/**
 * Template Name: Buyback Home (Landing)
 */
get_header(); ?>
<section class="container hero" style="padding:34px 0">
  <h1><?php bloginfo('name'); ?></h1>
  <p class="meta"><?php bloginfo('description'); ?></p>
  <div style="margin-top:12px"><a class="btn btn-primary" href="<?php echo esc_url( get_post_type_archive_link('buyback_item') ); ?>"><?php _e('Start selling','buyback-atelier'); ?></a></div>
</section>
<section class="container" style="margin-top:10px">
  <div class="grid" style="grid-template-columns:repeat(3,1fr)">
    <div class="card p"><strong><?php _e('Get Paid Fast','buyback-atelier'); ?></strong><p class="meta"><?php _e('Same‑day processing after inspection.','buyback-atelier'); ?></p></div>
    <div class="card p"><strong><?php _e('Multiple Payment Options','buyback-atelier'); ?></strong><p class="meta"><?php _e('Bank transfer or PayPal — your choice.','buyback-atelier'); ?></p></div>
    <div class="card p"><strong><?php _e('Free Prepaid Shipping','buyback-atelier'); ?></strong><p class="meta"><?php _e('We provide the label — you drop it off.','buyback-atelier'); ?></p></div>
  </div>
</section>
<section class="container" style="margin-top:18px">
  <h2><?php _e('How it works','buyback-atelier'); ?></h2>
  <div class="grid" style="grid-template-columns:repeat(3,1fr)">
    <div class="card p"><span class="badge">1</span> <?php _e('Get your quote','buyback-atelier'); ?></div>
    <div class="card p"><span class="badge">2</span> <?php _e('Ship your device','buyback-atelier'); ?></div>
    <div class="card p"><span class="badge">3</span> <?php _e('Get paid','buyback-atelier'); ?></div>
  </div>
</section>
<section class="container" style="margin:18px 0">
  <h2><?php _e('Latest devices','buyback-atelier'); ?></h2>
  <div class="grid">
    <?php $q = new WP_Query(['post_type'=>'buyback_item','posts_per_page'=>6]);
    if($q->have_posts()): while($q->have_posts()): $q->the_post(); get_template_part('template-parts/buyback-item-card'); endwhile; wp_reset_postdata(); endif; ?>
  </div>
  <div style="margin-top:12px"><a class="btn" href="<?php echo esc_url( get_post_type_archive_link('buyback_item') ); ?>"><?php _e('Browse all','buyback-atelier'); ?></a></div>
</section>
<?php get_footer(); ?>