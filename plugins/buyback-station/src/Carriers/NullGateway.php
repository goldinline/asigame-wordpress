<?php
namespace BBS\Carriers;

if (!defined('ABSPATH')) { exit; }

class NullGateway implements CarrierGatewayInterface {
    public function getRates(array $order): array {
        return [[
            'carrier' => 'NULL',
            'service' => 'Dev-Standard',
            'amount_cents' => 0,
            'currency' => 'EUR',
            'eta_days' => 3,
        ]];
    }

    public function buyLabel(array $order, array $rate): array {
        $tracking = 'NULL-' . time();
        $title = 'Buyback Station DEV Label';
        $lines = [
            $title,
            'Order ID: ' . ($order['id'] ?? 'n/a'),
            'Tracking: ' . $tracking,
            'Carrier : ' . ($rate['carrier'] ?? 'NULL') . ' / ' . ($rate['service'] ?? 'Dev-Standard'),
            'Note    : This is a development label for testing only.'
        ];

        $pdf = self::generateSimplePdf($lines);

        return [
            'tracking_number' => $tracking,
            'label_format'    => 'PDF_4x6',
            'binary'          => $pdf,
        ];
    }

    public function voidLabel(string $trackingNumber): bool {
        return true;
    }

    /**
     * Generate a valid PDF (Letter size) with a few lines of text.
     * No external libraries needed. Computes xref offsets correctly.
     */
    private static function generateSimplePdf(array $lines): string {
        // Helpers
        $esc = function(string $s): string {
            // Escape backslashes and parentheses for PDF string literals
            $s = str_replace('\\', '\\\\', $s);
            $s = str_replace('(', '\\(', $s);
            $s = str_replace(')', '\\)', $s);
            return $s;
        };

        // Build the text content stream (top-left origin after transforms)
        $yStart = 750;       // start near top
        $lineGap = 20;       // gap between lines
        $fontSize = 14;

        $content = "BT\n/F1 {$fontSize} Tf\n72 {$yStart} Td\n"; // move to (72, yStart)
        $first = true;
        foreach ($lines as $i => $line) {
            if (!$first) {
                $content .= "0 -{$lineGap} Td\n";
            }
            $first = false;
            $content .= "(" . $esc($line) . ") Tj\n";
        }
        $content .= "ET\n";

        // Objects
        $objects = [];

        // 1: Catalog
        $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";

        // 2: Pages
        $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";

        // 3: Page
        // MediaBox Letter size [0 0 612 792], simple resources with Helvetica font
        $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>";

        // 4: Contents (stream)
        $contentLen = strlen($content);
        $objects[] = "<< /Length {$contentLen} >>\nstream\n{$content}\nendstream";

        // 5: Font
        $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";

        // Assemble with xref
        $pdf = "%PDF-1.4\n";
        $offsets = [0]; // obj 0 is free
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $n = $i + 1;
            $pdf .= "{$n} 0 obj\n{$obj}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objects) + 1; // including obj 0
        $pdf .= "xref\n0 {$count}\n";
        // free object 0
        $pdf .= sprintf("%010d %05d f \n", 0, 65535);
        // others
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d %05d n \n", $offsets[$i], 0);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

        return $pdf;
    }
}
