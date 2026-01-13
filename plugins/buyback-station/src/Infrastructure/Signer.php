<?php
namespace BBS\Infrastructure;

if (!defined('ABSPATH')) { exit; }

class Signer {
    private static function secret(): string {
        // Use your custom secret if set; otherwise fall back to WP salts
        $webhooks = get_option('bbs_webhooks', []);
        $secret = isset($webhooks['download_secret']) && $webhooks['download_secret']
            ? (string) $webhooks['download_secret']
            : (defined('AUTH_KEY') ? AUTH_KEY : wp_salt('auth'));
        return hash('sha256', $secret, true); // binary key
    }

    /** Base64 URL-safe encoder (no padding) */
    private static function b64url(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** Create signature for a data string using HMAC-SHA256 */
    public static function sign(string $data): string {
        $mac = hash_hmac('sha256', $data, self::secret(), true);
        return self::b64url($mac);
    }

    /** Timing-safe signature verify */
    public static function verify(string $data, string $sig): bool {
        $calc = self::sign($data);
        if (strlen($calc) !== strlen($sig)) return false;
        $res = 0;
        for ($i = 0, $n = strlen($calc); $i < $n; $i++) {
            $res |= ord($calc[$i]) ^ ord($sig[$i]);
        }
        return $res === 0;
    }
}
