<?php
namespace BBS\Notifications;

if (!defined('ABSPATH')) { exit; }

class Mailer {
    /**
     * Send the label email to the customer with a download link and return address.
     * $order: array row from wp_bbs_orders
     * $label: array including 'label_url' (string), 'tracking_number' (string)
     */
    public function sendLabelToCustomer(array $order, array $label): bool {
        $branding = get_option('bbs_branding', [
            'company_name'   => get_bloginfo('name'),
            'return_address' => '',
            'logo_url'       => '',
            'primary_color'  => '#2271b1',
        ]);

        $to      = $order['customer_email'] ?: '';
        if (!$to) return false;

        $subject = sprintf(__('Your prepaid shipping label for %s', 'buyback-station'), $branding['company_name']);

        $labelBtn = sprintf(
            '<a href="%s" style="display:inline-block;padding:12px 18px;background:%s;color:#fff;text-decoration:none;border-radius:6px;" target="_blank">%s</a>',
            esc_url($label['label_url']),
            esc_attr($branding['primary_color']),
            esc_html__('Download Label (PDF)', 'buyback-station')
        );

        $returnAddress = $branding['return_address'] ? wp_kses_post($branding['return_address']) : '';
        $customerName  = esc_html($order['customer_name'] ?: '');
        $tracking      = esc_html($label['tracking_number'] ?? '');
        $logo          = $branding['logo_url'] ? '<p><img src="'.esc_url($branding['logo_url']).'" alt="" style="max-width:200px;height:auto"></p>' : '';

        $device = '';
        if (!empty($order['device'])) {
            $d = json_decode($order['device'], true);
            if (is_array($d) && !empty($d)) {
                $pairs = [];
                foreach ($d as $k=>$v) { $pairs[] = esc_html(ucfirst($k).': '.(is_scalar($v)?$v:json_encode($v))); }
                $device = '<p style="margin:.5em 0"><strong>'.esc_html__('Device','buyback-station').':</strong> '.implode(' • ',$pairs).'</p>';
            }
        }

        $html = '
        <div style="font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;line-height:1.55;color:#222">
          '.$logo.'
          <h2 style="color:#111;margin:0 0 .4em 0">'.esc_html__('Your Prepaid Shipping Label','buyback-station').'</h2>
          <p>'.esc_html__('Hello','buyback-station').' '.$customerName.',</p>
          <p>'.esc_html__('Thanks for choosing our buyback service. Use the button below to download your shipping label.','buyback-station').'</p>
          <p>'.$labelBtn.'</p>
          '.($tracking ? '<p><strong>'.esc_html__('Tracking Number','buyback-station').':</strong> '.$tracking.'</p>' : '').'
          '.$device.'
          <hr style="border:none;border-top:1px solid #eee;margin:20px 0">
          <h3 style="margin:.2em 0">'.esc_html__('Send your device to','buyback-station').'</h3>
          <div>'.$returnAddress.'</div>
          <hr style="border:none;border-top:1px solid #eee;margin:20px 0">
          <p style="margin:.3em 0"><strong>✔ '.esc_html__('Battery','buyback-station').':</strong> '.esc_html__('> 85% is OK.','buyback-station').'</p>
          <p style="margin:.3em 0"><strong>✔ '.esc_html__('Remove Apple ID','buyback-station').':</strong> '.esc_html__('Please sign out of iCloud and disable Find My.','buyback-station').'</p>
          <p style="margin:.3em 0"><strong>✔ '.esc_html__('Factory reset','buyback-station').':</strong> '.esc_html__('Reset the device before shipping.','buyback-station').'</p>
          <p style="color:#666;font-size:12px;margin-top:24px">'.esc_html__('If you did not request this, please ignore this email.','buyback-station').'</p>
        </div>';

        $headers = ['Content-Type: text/html; charset=UTF-8'];
        return (bool) wp_mail($to, $subject, $html, $headers);
    }
}
