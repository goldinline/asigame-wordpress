<?php get_header(); ?>
<?php if ( have_posts() ) : while ( have_posts() ) : the_post(); ?>
  <?php if ( function_exists('ba_breadcrumbs') ) ba_breadcrumbs(); ?>
  <div class="container" style="padding:20px 0">
    <header class="hero"><h1><?php the_title(); ?></h1><?php if ( has_excerpt() ) : ?><p class="meta"><?php the_excerpt(); ?></p><?php endif; ?></header>
    <div style="display:grid; grid-template-columns:1.2fr 1fr; gap:24px">
      <div>
        <?php if ( has_post_thumbnail() ) : ?><div class="card"><div class="thumb"><?php the_post_thumbnail('large'); ?></div></div><?php endif; ?>
        <article class="content" style="margin-top:16px"><?php the_content(); ?></article>
      </div>
      <aside>
        <?php
        $model = get_post_meta(get_the_ID(),'_bb_model',true);
        $ean   = get_post_meta(get_the_ID(),'_bb_ean',true);
        $active= get_post_meta(get_the_ID(),'_bb_is_active',true) === '1';
        ?>
        <div class="card p">
          <h3><?php _e('Device info','buyback-atelier'); ?></h3>
          <?php if($model): ?><div class="meta"><?php _e('Model:','buyback-atelier'); ?> <?php echo esc_html($model); ?></div><?php endif; ?>
          <?php if($ean): ?><div class="meta"><?php _e('EAN:','buyback-atelier'); ?> <?php echo esc_html($ean); ?></div><?php endif; ?>
          <div class="meta" style="margin-top:6px">
            <?php echo $active ? '<span class="badge">'.esc_html__('Active','buyback-atelier').'</span>' : '<span class="badge">'.esc_html__('Unavailable','buyback-atelier').'</span>'; ?>
          </div>
          <p class="meta" style="margin-top:10px"><?php _e('Scroll to the form below to get your instant price.','buyback-atelier'); ?></p>
        </div>
      </aside>
    </div>
  </div>
<?php endwhile; endif; ?>
<?php get_footer(); ?>