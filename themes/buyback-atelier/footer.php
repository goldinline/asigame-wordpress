<?php ?></main>
<footer class="site-footer">
  <div class="container footer-inner">
    <div>&copy; <?php echo esc_html( date('Y') ); ?> <?php bloginfo('name'); ?> — Powered by Buyback Atelier.</div>
    <nav class="nav" aria-label="Footer"><?php wp_nav_menu(['theme_location'=>'footer','container'=>false,'menu_class'=>'menu footer-menu','fallback_cb'=>false]); ?></nav>
  </div>
</footer>
<?php wp_footer(); ?></body></html>