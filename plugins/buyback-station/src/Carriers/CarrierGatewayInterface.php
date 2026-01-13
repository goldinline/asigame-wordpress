<?php
namespace BBS\Carriers;

if (!defined('ABSPATH')) { exit; }

interface CarrierGatewayInterface {
    /**
     * Rate shop for an order; MUST return an array of simple rate arrays.
     * Each rate: ['carrier'=>'DHL_DE','service'=>'Paket','amount_cents'=>999,'currency'=>'EUR','eta_days'=>2]
     */
    public function getRates(array $order): array;

    /**
     * Buy a label for the order given a rate; MUST return:
     * ['tracking_number' => '1Z...', 'label_format'=>'PDF_4x6', 'binary' => (string bytes)]
     */
    public function buyLabel(array $order, array $rate): array;

    /** Optional: void a label by tracking number */
    public function voidLabel(string $trackingNumber): bool;
}
