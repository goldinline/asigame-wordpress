<?php
namespace BBS\Labels;

use BBS\Infrastructure\Files;
use BBS\Infrastructure\Logger;
use BBS\Carriers\NullGateway;
use BBS\Carriers\EasyPostGateway;
use BBS\Carriers\CarrierGatewayInterface;

if (!defined('ABSPATH')) { exit; }

class LabelService {

    private function gateway(): CarrierGatewayInterface {
        $car = get_option('bbs_carriers', []);
        $mode = $car['mode'] ?? 'dev';
        if ($mode === 'easypost' && !empty($car['easypost_key'])) {
            return new EasyPostGateway();
        }
        return new NullGateway(); // fallback
    }

    /**
     * Create and persist a label using the active gateway.
     * Returns the inserted label row (incl. signed label_url).
     */
    public function createAndPersistDevLabel(array $order): array {
        global $wpdb;
        $labelsTable = $wpdb->prefix . 'bbs_labels';

        $gw = $this->gateway();

        // Get best rate & buy
        $rates = $gw->getRates($order);
        if (!$rates) throw new \RuntimeException('No rates available.');
        $rate  = $rates[0];

        $result = $gw->buyLabel($order, $rate);

        $binary = (string) ($result['binary'] ?? '');
        if (strlen($binary) < 100) {
            throw new \RuntimeException('Label generator returned invalid PDF bytes.');
        }

        $ym   = date('Y/m');
        $dir  = Files::uploads_dir('labels/' . $ym);
        $fname= 'order-' . $order['id'] . '-' . sanitize_file_name($result['tracking_number']) . '.pdf';
        $path = trailingslashit($dir) . $fname;

        file_put_contents($path, $binary);
        @chmod($path, 0644);

        $meta = [
            'dev'     => ($gw instanceof NullGateway) ? 1 : 0,
            'gateway' => ($gw instanceof NullGateway) ? 'null' : 'easypost',
            'extra'   => $result['meta'] ?? [],
            'revoked' => 0,
        ];

        $wpdb->insert($labelsTable, [
            'order_id'        => (int) $order['id'],
            'carrier'         => $rate['carrier'],
            'service'         => $rate['service'],
            'rate_cents'      => $rate['amount_cents'],
            'currency'        => $rate['currency'],
            'tracking_number' => $result['tracking_number'],
            'label_format'    => 'PDF_4x6',
            'label_path'      => $path,
            'meta'            => wp_json_encode($meta),
            'purchased_at'    => current_time('mysql'),
        ]);
        $rowId = (int) $wpdb->insert_id;

        $row = [
            'id'              => $rowId,
            'order_id'        => (int)$order['id'],
            'carrier'         => $rate['carrier'],
            'service'         => $rate['service'],
            'rate_cents'      => $rate['amount_cents'],
            'currency'        => $rate['currency'],
            'tracking_number' => $result['tracking_number'],
            'label_format'    => 'PDF_4x6',
            'label_path'      => $path,
            'meta'            => wp_json_encode($meta),
            'purchased_at'    => current_time('mysql'),
        ];

        $row['label_url'] = \BBS\Labels\SignedUrl::forLabelId($rowId);
        Logger::info('Label created & stored', ['order_id' => $order['id'], 'tracking' => $result['tracking_number'], 'gateway' => $meta['gateway']]);

        return $row;
    }

    /** Already added earlier */
    public function setRevoked(int $labelId, bool $revoked = true): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'bbs_labels';
        $row   = $wpdb->get_row($wpdb->prepare("SELECT id, meta FROM `$table` WHERE id=%d", $labelId), ARRAY_A);
        if (!$row) return false;

        $meta = [];
        if (!empty($row['meta'])) {
            $decoded = json_decode($row['meta'], true);
            if (is_array($decoded)) $meta = $decoded;
        }
        $meta['revoked'] = $revoked ? 1 : 0;

        return (bool) $wpdb->update($table,
            ['meta' => wp_json_encode($meta)],
            ['id' => $labelId],
            ['%s'],
            ['%d']
        );
    }
}
