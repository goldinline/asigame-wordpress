<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Utils {
    public static function num($v): float {
        return is_numeric($v) ? (float)$v : 0.0;
    }
}
