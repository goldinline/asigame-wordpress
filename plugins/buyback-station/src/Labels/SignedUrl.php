<?php
namespace BBS\Labels;

use BBS\Infrastructure\Signer;

if (!defined('ABSPATH')) { exit; }

class SignedUrl {
    public static function forLabelId(int $labelId, ?int $lifetimeSeconds = null): string {
        $adv = get_option('bbs_advanced', []);
        $days = (int)($adv['download_lifetime_days'] ?? 7);
        $days = $days > 0 ? $days : 7;
        $ttl  = $lifetimeSeconds ?? ($days * 24 * 3600);

        $exp = time() + max(60, $ttl);
        $data = "lid={$labelId}&exp={$exp}";
        $sig  = Signer::sign($data);
        $base = rest_url('bbs/v1/labels/download');

        return add_query_arg([
            'lid' => $labelId,
            'exp' => $exp,
            'sig' => $sig,
        ], $base);
    }
}
