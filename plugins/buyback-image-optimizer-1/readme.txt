=== Buyback Image Optimizer (BIO) ===
Contributors: victorproject
Tags: images, performance, avif, webp, woocommerce, buyback, cwv, responsive
Requires at least: 6.5
Tested up to: 6.6
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

BIO is a production-ready image optimizer tailored for buyback sites. It converts to AVIF/WebP, rewrites HTML to <picture>, sets sizes/srcset, prevents CLS, and queues background jobs. Works with Astra, WooCommerce, Gutenberg, and Elementor.

== Description ==
* AVIF > WebP > original fallback
* Breakpoints: 320, 480, 768, 1024, 1280, 1536
* Archive sizes: (max-width:480px)45vw,(max-width:768px)33vw,300px
* Single sizes: (max-width:768px)90vw,(max-width:1280px)70vw,800px
* Thumbs: 160/320
* Admin bulk optimizer + dead-letter log
* WP-CLI: optimize, rollback, regen
* Site Health tests & CDN prefix mode

== Installation ==
1. Upload the plugin folder to `/wp-content/plugins/` and activate.
2. Go to **BIO Images** → choose Compression Profile and CDN mode.
3. Run **Tools → Bulk** or `wp bio optimize all`

== Frequently Asked Questions ==
= Will it work without Imagick? =
Yes. BIO uses GD fallback when Imagick is unavailable.

= Does it support multisite? =
Yes.

== Changelog ==
= 1.0.0 =
Initial release.
