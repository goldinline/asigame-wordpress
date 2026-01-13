<?php
$model = get_post_meta(get_the_ID(),'_bb_model',true);
$ean   = get_post_meta(get_the_ID(),'_bb_ean',true);
$active= get_post_meta(get_the_ID(),'_bb_is_active',true) === '1';
?>
<article class="card">
  <a href="<?php the_permalink(); ?>" aria-label="<?php the_title_attribute(); ?>">
    <div class="thumb"><?php if ( has_post_thumbnail() ) the_post_thumbnail('large'); ?></div>
  </a>
  <div class="p">
    <h3 style="margin:.1em 0 .3em"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3>
    <?php if($model): ?><div class="meta"><?php _e('Model:','buyback-atelier'); ?> <?php echo esc_html($model); ?></div><?php endif; ?>
    <?php if($ean): ?><div class="meta"><?php _e('EAN:','buyback-atelier'); ?> <?php echo esc_html($ean); ?></div><?php endif; ?>
    <div style="margin-top:8px"><?php echo $active ? '<span class="badge">'.esc_html__('Active','buyback-atelier').'</span>' : '<span class="badge">'.esc_html__('Unavailable','buyback-atelier').'</span>'; ?></div>
    <div style="margin-top:12px">
      <a class="btn btn-primary" href="<?php the_permalink(); ?>"><?php _e('Sell this device','buyback-atelier'); ?></a>
    </div>
  </div>
</article>