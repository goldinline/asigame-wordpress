<?php
namespace BBS\Carriers;

if (!defined('ABSPATH')) { exit; }

/**
 * Calls EasyPost REST API using wp_remote_post/wp_remote_get.
 * - Rates: create a Shipment (customer -> warehouse), return rates.
 * - Buy:   buy that shipment and download label PDF bytes.
 *
 * Requirements:
 * - Settings: option('bbs_carriers') with 'easypost_key', 'warehouse', 'defaults', 'label_format'
 */
class EasyPostGateway implements CarrierGatewayInterface {

    private function key(): string {
        $opt = get_option('bbs_carriers', []);
        return (string)($opt['easypost_key'] ?? '');
    }

    private function authHeader(): array {
        // Basic auth with API key as username (no password)
        $key = $this->key();
        return ['Authorization' => 'Basic ' . base64_encode($key . ':')];
    }

    private function endpoint(string $path): string {
        return 'https://api.easypost.com/v2' . $path;
    }

    private static function grams_to_ounces(int $g): float {
        return round($g / 28.349523125, 2);
    }

    /** Map our order row to EasyPost address structs */
    private function buildAddresses(array $order): array {
        $car = get_option('bbs_carriers', []);
        $wh  = $car['warehouse'] ?? [];

        // Customer origin: we only have 'ship_to' raw; try best-effort mapping
        $shipRaw = [];
        if (!empty($order['ship_to'])) {
            $decoded = json_decode($order['ship_to'], true);
            if (is_array($decoded)) $shipRaw = $decoded;
        }
        $customer_name = $order['customer_name'] ?: ($shipRaw['name'] ?? 'Customer');
        $customer_addr = [
            'name'    => $customer_name,
            'street1' => $shipRaw['street1'] ?? ($shipRaw['raw'] ?? ''),
            'street2' => $shipRaw['street2'] ?? '',
            'city'    => $shipRaw['city'] ?? '',
            'state'   => $shipRaw['state'] ?? '',
            'zip'     => $shipRaw['zip'] ?? '',
            'country' => strtoupper($shipRaw['country'] ?? 'DE'),
            'phone'   => $shipRaw['phone'] ?? '',
            'email'   => $order['customer_email'] ?? '',
          ];

        $warehouse = [
            'name'    => $wh['name']    ?? '',
            'street1' => $wh['street1'] ?? '',
            'street2' => $wh['street2'] ?? '',
            'city'    => $wh['city']    ?? '',
            'state'   => $wh['state']   ?? '',
            'zip'     => $wh['zip']     ?? '',
            'country' => strtoupper($wh['country'] ?? ''),
            'phone'   => $wh['phone']   ?? '',
            'email'   => $wh['email']   ?? '',
        ];

        return [$customer_addr, $warehouse];
    }

    public function getRates(array $order): array {
        $car = get_option('bbs_carriers', []);
        $defs= $car['defaults'] ?? [];
        $weight_g = (int)($order['weight_grams'] ?? $defs['weight_grams'] ?? 200);
        $oz = self::grams_to_ounces($weight_g);

        [$from, $to] = $this->buildAddresses($order); // from=customer, to=warehouse

        $payload = [
            'shipment' => [
                'to_address'   => $to,
                'from_address' => $from,
                'parcel' => [
                    'weight' => $oz, // ounces
                    // Easypost supports dims via length/width/height in inches (optional)
                ],
                'options' => [
                    'label_format' => 'PDF',
                    'label_size'   => '4x6',
                    // 'delivery_confirmation' => ($defs['signature']??0) ? 'SIGNATURE' : 'NONE'
                ],
            ],
        ];

        $response = wp_remote_post($this->endpoint('/shipments'), [
            'headers' => $this->authHeader() + ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($payload),
            'timeout' => 20,
        ]);

        if (is_wp_error($response)) {
            throw new \RuntimeException('EasyPost error: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code >= 300 || !is_array($body) || empty($body['rates'])) {
            $msg = isset($body['error']['message']) ? $body['error']['message'] : 'Unknown response';
            throw new \RuntimeException('EasyPost rates failed: ' . $msg);
        }

        // Keep shipment id so we can buy later
        $rates = [];
        foreach ($body['rates'] as $r) {
            $amount_cents = (int) round(((float)$r['rate']) * 100);
            $rates[] = [
                'carrier'      => $r['carrier'],
                'service'      => $r['service'],
                'amount_cents' => $amount_cents,
                'currency'     => $r['currency'] ?? 'EUR',
                'eta_days'     => $r['delivery_days'] ?? null,
                // pass-through for buy:
                '_shipment_id' => $body['id'],
                '_rate_id'     => $r['id'],
            ];
        }

        // Sort by price asc
        usort($rates, function($a,$b){ return ($a['amount_cents'] <=> $b['amount_cents']); });

        return $rates;
    }

    public function buyLabel(array $order, array $rate): array {
        // If caller didn’t pass a rate from getRates, fetch cheapest
        if (empty($rate['_shipment_id']) || empty($rate['_rate_id'])) {
            $rates = $this->getRates($order);
            if (!$rates) throw new \RuntimeException('No rates available.');
            $rate = $rates[0];
        }

        // Buy shipment
        $buyPayload = [
            'rate' => ['id' => $rate['_rate_id']],
        ];

        $response = wp_remote_post($this->endpoint('/shipments/' . rawurlencode($rate['_shipment_id']) . '/buy'), [
            'headers' => $this->authHeader() + ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($buyPayload),
            'timeout' => 20,
        ]);

        if (is_wp_error($response)) {
            throw new \RuntimeException('EasyPost buy error: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code >= 300 || !is_array($body) || empty($body['postage_label'])) {
            $msg = isset($body['error']['message']) ? $body['error']['message'] : 'Unknown response';
            throw new \RuntimeException('EasyPost buy failed: ' . $msg);
        }

        $tracking = $body['tracking_code'] ?? '';
        $label_url = $body['postage_label']['label_pdf_url'] ?? ($body['postage_label']['label_url'] ?? '');

        if (!$label_url) {
            throw new \RuntimeException('EasyPost did not return a label URL.');
        }

        // Download the PDF bytes
        $pdfResp = wp_remote_get($label_url, ['timeout' => 20]);
        if (is_wp_error($pdfResp)) {
            throw new \RuntimeException('Label download failed: ' . $pdfResp->get_error_message());
        }
        $pdfBytes = (string) wp_remote_retrieve_body($pdfResp);
        if (strlen($pdfBytes) < 100) {
            throw new \RuntimeException('Downloaded label is too small (invalid PDF).');
        }

        return [
            'tracking_number' => $tracking,
            'label_format'    => 'PDF_4x6',
            'binary'          => $pdfBytes,
            'meta'            => [
                'shipment_id' => $body['id'] ?? null,
                'rate_id'     => $rate['_rate_id'] ?? null,
                'carrier'     => $rate['carrier'] ?? null,
                'service'     => $rate['service'] ?? null,
            ],
        ];
    }

    public function voidLabel(string $trackingNumber): bool {
        // In EasyPost, voiding is done on the Shipment; skipping for MVP.
        return false;
    }
}
