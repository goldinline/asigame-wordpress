<?php
namespace BBS\Admin\Screens;

if (!defined('ABSPATH')) { exit; }

class SettingsScreen {
    public function render(): void {
        if (!current_user_can('bbs_settings_manage')) {
            wp_die(__('You do not have permission to view this page.', 'buyback-station'));
        }

        if (!empty($_POST['bbs_settings_nonce']) && wp_verify_nonce($_POST['bbs_settings_nonce'], 'bbs_save_settings')) {
            // Branding
            $branding = [
                'company_name'   => sanitize_text_field($_POST['company_name'] ?? ''),
                'return_address' => wp_kses_post($_POST['return_address'] ?? ''),
                'logo_url'       => esc_url_raw($_POST['logo_url'] ?? ''),
                'primary_color'  => sanitize_hex_color($_POST['primary_color'] ?? '#2271b1'),
            ];
            update_option('bbs_branding', $branding, false);

            // Automation / Downloads
            $advanced = get_option('bbs_advanced', []);
            $advanced['auto_issue_labels']      = !empty($_POST['auto_issue_labels']) ? 1 : 0;
            $advanced['email_on_label']         = !empty($_POST['email_on_label']) ? 1 : 0;
            $advanced['download_lifetime_days'] = max(1, (int)($_POST['download_lifetime_days'] ?? 7));
            $disp = in_array(($_POST['download_disposition'] ?? 'inline'), ['inline','attachment'], true) ? $_POST['download_disposition'] : 'inline';
            $advanced['download_disposition']   = $disp;
            update_option('bbs_advanced', $advanced, false);

            // Secret (optional)
            $webhooks = get_option('bbs_webhooks', []);
            $secret   = trim((string)($_POST['download_secret'] ?? ''));
            if ($secret !== '') {
                $webhooks['download_secret'] = $secret;
            }
            update_option('bbs_webhooks', $webhooks, false);

            // CARRIERS
            $carriers = get_option('bbs_carriers', []);
            $carriers['mode']           = in_array(($_POST['carrier_mode'] ?? 'dev'), ['dev','easypost'], true) ? $_POST['carrier_mode'] : 'dev';
            $carriers['easypost_key']   = trim((string)($_POST['easypost_key'] ?? ''));
            $carriers['label_format']   = in_array(($_POST['carrier_label_format'] ?? 'PDF_4x6'), ['PDF_4x6','ZPL'], true) ? $_POST['carrier_label_format'] : 'PDF_4x6';

            // Warehouse (Return) address (structured for carrier APIs)
            $carriers['warehouse'] = [
                'name'    => sanitize_text_field($_POST['wh_name'] ?? ''),
                'street1' => sanitize_text_field($_POST['wh_street1'] ?? ''),
                'street2' => sanitize_text_field($_POST['wh_street2'] ?? ''),
                'city'    => sanitize_text_field($_POST['wh_city'] ?? ''),
                'state'   => sanitize_text_field($_POST['wh_state'] ?? ''),
                'zip'     => sanitize_text_field($_POST['wh_zip'] ?? ''),
                'country' => strtoupper(sanitize_text_field($_POST['wh_country'] ?? '')),
                'phone'   => sanitize_text_field($_POST['wh_phone'] ?? ''),
                'email'   => sanitize_email($_POST['wh_email'] ?? ''),
            ];

            // Defaults
            $carriers['defaults'] = [
                'weight_grams' => max(1, (int)($_POST['def_weight_grams'] ?? 200)),
                'length_cm'    => max(1, (int)($_POST['def_length_cm'] ?? 20)),
                'width_cm'     => max(1, (int)($_POST['def_width_cm'] ?? 15)),
                'height_cm'    => max(1, (int)($_POST['def_height_cm'] ?? 5)),
                'signature'    => !empty($_POST['def_signature']) ? 1 : 0,
                'insurance'    => !empty($_POST['def_insurance']) ? 'quoted_price' : 'none',
            ];

            update_option('bbs_carriers', $carriers, false);

            echo '<div class="updated notice"><p>' . esc_html__('Settings saved.', 'buyback-station') . '</p></div>';
        }

        $branding = get_option('bbs_branding', [
            'company_name'   => '',
            'return_address' => '',
            'logo_url'       => '',
            'primary_color'  => '#2271b1',
        ]);
        $advanced = get_option('bbs_advanced', [
            'auto_issue_labels'      => 0,
            'email_on_label'         => 1,
            'download_lifetime_days' => 7,
            'download_disposition'   => 'inline',
        ]);
        $webhooks = get_option('bbs_webhooks', []);
        $carriers = get_option('bbs_carriers', [
            'mode' => 'dev',
            'easypost_key' => '',
            'label_format' => 'PDF_4x6',
            'warehouse' => ['name'=>'','street1'=>'','street2'=>'','city'=>'','state'=>'','zip'=>'','country'=>'','phone'=>'','email'=>''],
            'defaults' => ['weight_grams'=>200,'length_cm'=>20,'width_cm'=>15,'height_cm'=>5,'signature'=>0,'insurance'=>'none'],
        ]);

        echo '<div class="wrap bbs-wrap">';
        echo '<h1>' . esc_html__('Buyback Station — Settings', 'buyback-station') . '</h1>';
        echo '<form method="post">';
        wp_nonce_field('bbs_save_settings', 'bbs_settings_nonce');

        // Branding
        echo '<h2 class="title">'.esc_html__('Branding', 'buyback-station').'</h2>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th><label for="company_name">Company Name</label></th><td><input type="text" name="company_name" id="company_name" value="' . esc_attr($branding['company_name']) . '" class="regular-text" /></td></tr>';
        echo '<tr><th><label for="return_address">Return Address (as HTML)</label></th><td><textarea name="return_address" id="return_address" class="large-text" rows="4">' . esc_textarea($branding['return_address']) . '</textarea></td></tr>';
        echo '<tr><th><label for="logo_url">Logo URL</label></th><td><input type="url" name="logo_url" id="logo_url" value="' . esc_attr($branding['logo_url']) . '" class="regular-text" /></td></tr>';
        echo '<tr><th><label for="primary_color">Primary Color</label></th><td><input type="text" name="primary_color" id="primary_color" value="' . esc_attr($branding['primary_color']) . '" class="regular-text" /></td></tr>';
        echo '</tbody></table>';

        // Automation
        echo '<h2 class="title" style="margin-top:24px">'.esc_html__('Automation', 'buyback-station').'</h2>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th><label for="auto_issue_labels">Auto-issue label on submission</label></th><td><label><input type="checkbox" name="auto_issue_labels" id="auto_issue_labels" value="1" '.checked(1,$advanced['auto_issue_labels'],false).'> ' . esc_html__('Generate a label immediately after the customer submits the send-in form.', 'buyback-station') . '</label></td></tr>';
        echo '<tr><th><label for="email_on_label">Email customer when label created</label></th><td><label><input type="checkbox" name="email_on_label" id="email_on_label" value="1" '.checked(1,$advanced['email_on_label'],false).'> ' . esc_html__('Send the label by email automatically after it is created.', 'buyback-station') . '</label></td></tr>';
        echo '</tbody></table>';

        // Downloads
        echo '<h2 class="title" style="margin-top:24px">'.esc_html__('Downloads', 'buyback-station').'</h2>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th><label for="download_lifetime_days">Signed link lifetime (days)</label></th><td><input type="number" min="1" max="365" name="download_lifetime_days" id="download_lifetime_days" value="' . (int)$advanced['download_lifetime_days'] . '" class="small-text" /> ';
        echo '<span class="description">'.esc_html__('How long emailed label links stay valid.', 'buyback-station').'</span></td></tr>';
        echo '<tr><th><label for="download_disposition">Download behavior</label></th><td><select name="download_disposition" id="download_disposition">';
        echo '<option value="inline" '.selected('inline',$advanced['download_disposition'],false).'>'.esc_html__('Open in browser (inline)', 'buyback-station').'</option>';
        echo '<option value="attachment" '.selected('attachment',$advanced['download_disposition'],false).'>'.esc_html__('Force download (attachment)', 'buyback-station').'</option>';
        echo '</select></td></tr>';
        echo '<tr><th><label for="download_secret">Signing secret (optional)</label></th><td><input type="text" name="download_secret" id="download_secret" value="" class="regular-text" placeholder="Leave blank to keep existing" />';
        echo '<p class="description">'.esc_html__('Rotate to invalidate all future links; existing generated links remain governed by expiry + revoke.', 'buyback-station').'</p></td></tr>';
        echo '</tbody></table>';

        // Carriers
        echo '<h2 class="title" style="margin-top:24px">'.esc_html__('Carriers', 'buyback-station').'</h2>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th>'.esc_html__('Mode','buyback-station').'</th><td><label><input type="radio" name="carrier_mode" value="dev" '.checked('dev',$carriers['mode'],false).'> '.esc_html__('Dev (fake labels)', 'buyback-station').'</label><br>';
        echo '<label><input type="radio" name="carrier_mode" value="easypost" '.checked('easypost',$carriers['mode'],false).'> '.esc_html__('EasyPost (real labels)', 'buyback-station').'</label></td></tr>';
        echo '<tr><th><label for="easypost_key">EasyPost API Key</label></th><td><input type="text" name="easypost_key" id="easypost_key" value="'.esc_attr($carriers['easypost_key']).'" class="regular-text" placeholder="EASYPOST_API_KEY" />';
        echo '<p class="description">'.esc_html__('Use a Production key for live labels, Test key for sandbox.', 'buyback-station').'</p></td></tr>';
        echo '<tr><th><label for="carrier_label_format">Label format</label></th><td><select name="carrier_label_format" id="carrier_label_format">';
        echo '<option value="PDF_4x6" '.selected('PDF_4x6',$carriers['label_format'],false).'>PDF 4×6</option>';
        echo '<option value="ZPL" '.selected('ZPL',$carriers['label_format'],false).'>ZPL</option>';
        echo '</select></td></tr>';
        echo '</tbody></table>';

        echo '<h3 style="margin-top:10px">'.esc_html__('Warehouse / Return Address (used as destination)', 'buyback-station').'</h3>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th><label for="wh_name">Name</label></th><td><input type="text" name="wh_name" id="wh_name" value="'.esc_attr($carriers['warehouse']['name']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_street1">Street 1</label></th><td><input type="text" name="wh_street1" id="wh_street1" value="'.esc_attr($carriers['warehouse']['street1']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_street2">Street 2</label></th><td><input type="text" name="wh_street2" id="wh_street2" value="'.esc_attr($carriers['warehouse']['street2']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_city">City</label></th><td><input type="text" name="wh_city" id="wh_city" value="'.esc_attr($carriers['warehouse']['city']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_state">State/Province</label></th><td><input type="text" name="wh_state" id="wh_state" value="'.esc_attr($carriers['warehouse']['state']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_zip">ZIP/Postal</label></th><td><input type="text" name="wh_zip" id="wh_zip" value="'.esc_attr($carriers['warehouse']['zip']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_country">Country (ISO 2)</label></th><td><input type="text" name="wh_country" id="wh_country" value="'.esc_attr($carriers['warehouse']['country']).'" class="small-text" maxlength="2"></td></tr>';
        echo '<tr><th><label for="wh_phone">Phone</label></th><td><input type="text" name="wh_phone" id="wh_phone" value="'.esc_attr($carriers['warehouse']['phone']).'" class="regular-text"></td></tr>';
        echo '<tr><th><label for="wh_email">Email</label></th><td><input type="email" name="wh_email" id="wh_email" value="'.esc_attr($carriers['warehouse']['email']).'" class="regular-text"></td></tr>';
        echo '</tbody></table>';

        echo '<h3 style="margin-top:10px">'.esc_html__('Default Parcel & Options', 'buyback-station').'</h3>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th><label for="def_weight_grams">Weight (grams)</label></th><td><input type="number" name="def_weight_grams" id="def_weight_grams" value="'.(int)$carriers['defaults']['weight_grams'].'" class="small-text"></td></tr>';
        echo '<tr><th>Dims (cm)</th><td>';
        echo 'L <input type="number" name="def_length_cm" value="'.(int)$carriers['defaults']['length_cm'].'" class="small-text"> ';
        echo 'W <input type="number" name="def_width_cm"  value="'.(int)$carriers['defaults']['width_cm'].'" class="small-text"> ';
        echo 'H <input type="number" name="def_height_cm" value="'.(int)$carriers['defaults']['height_cm'].'" class="small-text">';
        echo '</td></tr>';
        echo '<tr><th><label for="def_signature">Signature required</label></th><td><label><input type="checkbox" name="def_signature" id="def_signature" value="1" '.checked(1,$carriers['defaults']['signature'],false).'> ' . esc_html__('Require signature (if supported)', 'buyback-station') . '</label></td></tr>';
        echo '<tr><th><label for="def_insurance">Insurance</label></th><td><label><input type="checkbox" name="def_insurance" id="def_insurance" value="1" '.checked('quoted_price',$carriers['defaults']['insurance'],false).'> ' . esc_html__('Insure for quoted price', 'buyback-station') . '</label></td></tr>';
        echo '</tbody></table>';

        submit_button(__('Save Settings', 'buyback-station'));
        echo '</form>';
        echo '</div>';
    }
}
