<?php
namespace BIO;
defined('ABSPATH') || exit;

class Container {
    private static ?Container $instance = null;
    private array $services = [];

    public static function instance(): self {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    public function get(string $id) {
        if (!isset($this->services[$id])) {
            $this->services[$id] = $this->build($id);
        }
        return $this->services[$id];
    }

    private function build(string $id) {
        return match($id) {
            'optimizer' => new \BIO\Optimizer\OptimizerService(),
            'rewriter'  => new \BIO\Rewriter\RewriterService(),
            'queue'     => new \BIO\Queue\QueueService(),
            default     => null
        };
    }
}
