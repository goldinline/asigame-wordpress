</main>
<footer class="site-footer" role="contentinfo">
  <div class="container footer-inner">
    <div>
      <strong><?php bloginfo('name'); ?></strong>
      <p><?php _e('Trade in devices quickly and securely. Get paid fast.','buyback-atelier'); ?></p>
    </div>
    <div>
      <h4><?php _e('Quick links','buyback-atelier'); ?></h4>
      <?php wp_nav_menu(['theme_location'=>'footer','container'=>false]); ?>
    </div>
    <div>
      <h4><?php _e('Contact','buyback-atelier'); ?></h4>
      <p class="meta">support@example.com<br/>+1 555‑555‑5555</p>
    </div>
  </div>
  <div class="container" style="padding:10px 0; color:var(--muted); font-size:14px">© <?php echo date('Y'); ?> — <?php bloginfo('name'); ?></div>
</footer>
<?php wp_footer(); ?>
</body>
</html>