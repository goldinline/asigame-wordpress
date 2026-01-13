<?php
namespace BBS\Infrastructure;

if (!defined('ABSPATH')) { exit; }

class Logger {
    public static function info(string $msg, array $ctx = []): void {
        self::log('INFO', $msg, $ctx);
    }
    public static function error(string $msg, array $ctx = []): void {
        self::log('ERROR', $msg, $ctx);
    }
    private static function log(string $level, string $msg, array $ctx): void {
        $line = sprintf('[%s] BBS %s: %s %s', date('c'), $level, $msg, $ctx ? json_encode($ctx) : '');
        error_log($line);
    }
}
