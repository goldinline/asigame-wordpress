<?php
namespace BBS\Admin\Screens;

use BBS\Orders\OrderRepository;
use BBS\Labels\LabelService;
use BBS\Notifications\Mailer;

if (!defined('ABSPATH')) { exit; }

class DashboardScreen {
    public function render(): void {
        if (!current_user_can('bbs_orders_read')) {
            wp_die(__('You do not have permission to view this page.', 'buyback-station'));
        }

        $notice = '';

        // Create dev label by Order ID
        if (!empty($_POST['bbs_dev_label_nonce']) && wp_verify_nonce($_POST['bbs_dev_label_nonce'], 'bbs_dev_label')) {
            if (!current_user_can('bbs_buy_labels')) wp_die(__('You do not have permission to buy labels.', 'buyback-station'));
            $orderId = isset($_POST['bbs_order_id']) ? (int) $_POST['bbs_order_id'] : 0;
            if ($orderId > 0) {
                $repo = new OrderRepository();
                $order = $repo->find($orderId);
                if ($order) {
                    $label = (new LabelService())->createAndPersistDevLabel($order);
                    $adv = get_option('bbs_advanced', ['email_on_label'=>1]);
                    if (!empty($adv['email_on_label'])) {
                        (new \BBS\Notifications\Mailer())->sendLabelToCustomer($order, [
                            'label_url'       => $label['label_url'],
                            'tracking_number' => $label['tracking_number'] ?? '',
                        ]);
                    }
                    $notice .= '<div class="updated notice"><p>'.esc_html__('Dev label created.', 'buyback-station').' <a target="_blank" href="'.esc_url($label['label_url']).'">'.esc_html__('Open Link','buyback-station').'</a></p></div>';
                } else {
                    $notice .= '<div class="error notice"><p>'.esc_html__('Order not found.', 'buyback-station').'</p></div>';
                }
            }
        }

        // Revoke / Unrevoke by Label ID
        if (!empty($_POST['bbs_revoke_nonce']) && wp_verify_nonce($_POST['bbs_revoke_nonce'], 'bbs_revoke')) {
            if (!current_user_can('bbs_buy_labels')) wp_die(__('You do not have permission.', 'buyback-station'));
            $labelId = (int) ($_POST['bbs_label_id'] ?? 0);
            $doRevoke = isset($_POST['bbs_do_revoke']) ? (int)$_POST['bbs_do_revoke'] : 1;
            if ($labelId > 0) {
                $ok = (new LabelService())->setRevoked($labelId, $doRevoke === 1);
                if ($ok) {
                    $notice .= '<div class="updated notice"><p>'.($doRevoke ? esc_html__('Label revoked. Links will no longer work.', 'buyback-station') : esc_html__('Label un-revoked. Links will work again (until they expire).', 'buyback-station')).'</p></div>';
                } else {
                    $notice .= '<div class="error notice"><p>'.esc_html__('Could not update label.', 'buyback-station').'</p></div>';
                }
            }
        }

        echo '<div class="wrap bbs-wrap">';
        echo '<h1>Buyback Station</h1>';
        echo '<p class="description">Plugin installed successfully. Tables & roles are ready.</p>';
        echo '<ul class="bbs-checklist">';
        echo '<li>✔ Database tables created</li>';
        echo '<li>✔ Roles & capabilities added</li>';
        echo '<li>✔ REST API initialized</li>';
        echo '<li>✔ Shortcodes registered: <code>[bbs_tracking]</code>, <code>[bbs_sendin_form]</code></li>';
        echo '</ul>';

        echo $notice;

        echo '<hr style="margin:20px 0">';
        echo '<h2>'.esc_html__('Quick Tools', 'buyback-station').'</h2>';

        // Create dev label
        echo '<form method="post" style="display:flex;gap:8px;align-items:center;margin-bottom:12px;">';
        wp_nonce_field('bbs_dev_label', 'bbs_dev_label_nonce');
        echo '<label>'.esc_html__('Order ID', 'buyback-station').' <input type="number" min="1" name="bbs_order_id" required></label>';
        echo '<button type="submit" class="button button-primary">'.esc_html__('Create Dev Label', 'buyback-station').'</button>';
        echo '</form>';
        echo '<p class="description">'.esc_html__('Generates a test label and (optionally) emails the customer.', 'buyback-station').'</p>';

        // Revoke / Unrevoke
        echo '<form method="post" style="display:flex;gap:8px;align-items:center;margin-top:20px;">';
        wp_nonce_field('bbs_revoke', 'bbs_revoke_nonce');
        echo '<label>'.esc_html__('Label ID', 'buyback-station').' <input type="number" min="1" name="bbs_label_id" required></label>';
        echo '<select name="bbs_do_revoke"><option value="1">'.esc_html__('Revoke', 'buyback-station').'</option><option value="0">'.esc_html__('Un-revoke', 'buyback-station').'</option></select>';
        echo '<button type="submit" class="button">'.esc_html__('Apply', 'buyback-station').'</button>';
        echo '</form>';
        echo '<p class="description">'.esc_html__('Revoking instantly disables all signed links for that label. Un-revoking re-enables them until they expire.', 'buyback-station').'</p>';

        echo '</div>';
    }
}
