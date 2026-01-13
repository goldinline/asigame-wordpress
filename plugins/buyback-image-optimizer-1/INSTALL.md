# Buyback Image Optimizer (BIO) – Install & First‑Run

## Requirements
- WordPress 6.5+
- PHP 8.1+
- Imagick (recommended) or GD
- (Optional) WooCommerce, Astra, Elementor

## Install
1. Upload `buyback-image-optimizer.zip` in **Plugins → Add New** and activate.
2. Go to **BIO Images** (left sidebar).
3. Choose **Profile** (Balanced is default) and **CDN mode** (Local or Prefix).

## Migration / Rollback
- BIO backs up originals to `wp-content/uploads/bio-originals/` on first optimize.
- Dry run: run bulk with a 10% sample by optimizing a subset from Media Library first.
- Roll back a single image or all via CLI: `wp bio rollback 123` or `wp bio rollback all`.

## First‑Run Checklist
- Visit a product page and ensure the hero image is `<picture>` with AVIF/WebP sources and correct `sizes`/`srcset`.
- Check Site Health → BIO test for AVIF/WebP support.
- Enable **Preload hero** if your LCP is the featured image.
- If using a CDN, set **CDN prefix** and purge cache.

## Gutenberg / Elementor Notes
- Gutenberg: BIO filters `render_block` for `core/image` and `core/gallery`.
- Elementor: BIO rewrites widget output where attachments are detected (`wp-image-ID`).
