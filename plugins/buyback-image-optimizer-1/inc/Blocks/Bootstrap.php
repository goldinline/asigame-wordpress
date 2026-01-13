<?php
namespace BIO\Blocks;
defined('ABSPATH') || exit;

class Bootstrap {
    public static function init(): void {
        add_filter('render_block', [__CLASS__, 'filter_block'], 20, 2);
    }

    public static function filter_block(string $content, array $block): string {
        if (($block['blockName'] ?? '') === 'core/image' && !empty($block['attrs']['id'])) {
            $custom = \BIO\Rewriter\RewriterService::instance()->rewrite_html((int)$block['attrs']['id'], 'full', []);
            if ($custom) return $custom;
        }
        if (($block['blockName'] ?? '') === 'core/gallery' && !empty($block['innerBlocks'])) {
            // Rewrite each inner image
            foreach ($block['innerBlocks'] as $ib) {
                if (($ib['blockName'] ?? '') === 'core/image' && !empty($ib['attrs']['id'])) {
                    $custom = \BIO\Rewriter\RewriterService::instance()->rewrite_html((int)$ib['attrs']['id'], 'full', []);
                    if ($custom) {
                        $content = str_replace($ib['innerHTML'] ?? '', $custom, $content);
                    }
                }
            }
        }
        return $content;
    }
}
