<?php
namespace BBS\Frontend;

use BBS\Orders\OrderRepository;
use BBS\Labels\LabelService;
use BBS\Notifications\Mailer;

if (!defined('ABSPATH')) { exit; }

class Shortcodes {
    public function register(): void {
        add_shortcode('bbs_tracking', [$this, 'tracking_shortcode']);
        add_shortcode('bbs_sendin_form', [$this, 'sendin_form_shortcode']);
    }

    public function tracking_shortcode($atts = [], $content = ''): string {
        $html = '<div class="bbs-tracking">';
        $html .= '<h3>' . esc_html__('Track your shipment', 'buyback-station') . '</h3>';
        $html .= '<form method="get" action="">';
        $html .= '<label>' . esc_html__('Email', 'buyback-station') . ' <input type="email" name="bbs_email" required></label> ';
        $html .= '<label>' . esc_html__('Order #', 'buyback-station') . ' <input type="text" name="bbs_order" required></label> ';
        $html .= '<button type="submit" class="button button-primary">' . esc_html__('Lookup', 'buyback-station') . '</button>';
        $html .= '</form>';
        $html .= '<p class="description">' . esc_html__('(Demo) This will show tracking events in a later step.', 'buyback-station') . '</p>';
        $html .= '</div>';
        return $html;
    }

    public function sendin_form_shortcode($atts = [], $content = ''): string {
        $notice = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_bbs_sendin'])) {
            try {
                if (!wp_verify_nonce($_POST['_bbs_sendin'], 'bbs_sendin')) {
                    throw new \RuntimeException('Security check failed (nonce).');
                }

                $name    = isset($_POST['bbs_name'])    ? sanitize_text_field((string)$_POST['bbs_name']) : '';
                $email   = isset($_POST['bbs_email'])   ? sanitize_email((string)$_POST['bbs_email'])      : '';
                $address = isset($_POST['bbs_address']) ? wp_kses_post((string)$_POST['bbs_address'])      : '';

                if ($name === '' || $email === '' || !is_email($email) || $address === '') {
                    throw new \InvalidArgumentException('Please fill all required fields correctly.');
                }

                // Create order
                $repo = new OrderRepository();
                $orderId = $repo->create([
                    'source'         => 'front_form',
                    'status'         => 'quoted',
                    'customer_email' => $email,
                    'customer_name'  => $name,
                    'ship_to'        => ['raw' => $address],
                    'device'         => ['model' => 'Unknown'],
                    'condition'      => ['grade' => 'unknown'],
                    'quoted_price'   => 0.00,
                    'currency'       => 'EUR',
                ]);

                if (!$orderId) {
                    throw new \RuntimeException('Order insert failed (check DB tables/permissions).');
                }

                $advanced = get_option('bbs_advanced', ['auto_issue_labels'=>0,'email_on_label'=>1]);

                if (!empty($advanced['auto_issue_labels'])) {
                    $orderRow = $repo->find($orderId);
                    if (!$orderRow) {
                        throw new \RuntimeException('Order created but could not be retrieved.');
                    }

                    // Create dev label (signed link) and email (if enabled)
                    $labelService = new LabelService();
                    $label = $labelService->createAndPersistDevLabel($orderRow);

                    if (!empty($advanced['email_on_label'])) {
                        (new Mailer())->sendLabelToCustomer($orderRow, [
                            'label_url'       => $label['label_url'],
                            'tracking_number' => $label['tracking_number'] ?? '',
                        ]);
                    }

                    $notice = '<div class="notice notice-success" style="padding:10px;margin:10px 0;">'
                        . esc_html__('Thank you! Your order was created and a shipping label has been emailed to you.', 'buyback-station')
                        . '</div>';

                } else {
                    $notice = '<div class="notice notice-success" style="padding:10px;margin:10px 0;">'
                        . esc_html__('Thank you! Your order was created. We will email your shipping label soon.', 'buyback-station')
                        . '</div>';
                }

            } catch (\Throwable $e) {
                // Log the real reason and show a friendly notice
                error_log('[BBS] sendin_form error: ' . $e->getMessage());
                $notice = '<div class="notice notice-error" style="padding:10px;margin:10px 0;">'
                    . esc_html__('There was a problem submitting your form. Please try again or contact support.', 'buyback-station')
                    . '</div>';
            }
        }

        // Render the form
        $html = '<div class="bbs-sendin">';
        $html .= '<h3>' . esc_html__('Send in your device', 'buyback-station') . '</h3>';
        $html .= $notice;
        $html .= '<form method="post" action="">';
        $html .= wp_nonce_field('bbs_sendin', '_bbs_sendin', true, false);
        $html .= '<p><label>' . esc_html__('Full Name', 'buyback-station') . ' <input type="text" name="bbs_name" required></label></p>';
        $html .= '<p><label>' . esc_html__('Email', 'buyback-station') . ' <input type="email" name="bbs_email" required></label></p>';
        $html .= '<p><label>' . esc_html__('Address', 'buyback-station') . '<br><textarea name="bbs_address" rows="4" required></textarea></label></p>';
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__('Submit', 'buyback-station') . '</button></p>';
        $html .= '</form>';
        $html .= '<p class="description">' . esc_html__('(Demo) On submit we create an order and, if enabled, generate a dev label and email it.', 'buyback-station') . '</p>';
        $html .= '</div>';

        return $html;
    }
}
