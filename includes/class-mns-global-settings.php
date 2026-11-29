<?php

namespace MoneySpace;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A dedicated "MoneySpace" tab under WooCommerce > Settings holding the
 * Secret ID / Secret Key credentials shared by every MoneySpace payment
 * method (Card, QR, Installment, TrueMoney Wallet).
 *
 * Previously these two fields only lived on the Card gateway's own
 * settings page, so merchants who didn't enable Card had nowhere obvious
 * to configure credentials the other methods silently depended on. This
 * class centralizes them; moneyspace_get_secret_id()/moneyspace_get_secret_key()
 * in includes/helper.php read from here (with a one-time lazy migration
 * from the old location so existing merchants keep their settings).
 */
class MNS_Global_Settings {

    const OPTION_SECRET_ID = 'moneyspace_secret_id';
    const OPTION_SECRET_KEY = 'moneyspace_secret_key';
    const OPTION_TEST_MODE = 'moneyspace_test_mode';

    public static function init() {
        add_filter('woocommerce_settings_tabs_array', array(__CLASS__, 'add_settings_tab'), 50);
        add_action('woocommerce_settings_tabs_moneyspace', array(__CLASS__, 'settings_tab'));
        add_action('woocommerce_update_options_moneyspace', array(__CLASS__, 'update_settings'));
    }

    public static function add_settings_tab($settings_tabs) {
        $settings_tabs['moneyspace'] = defined('MONEYSPACE_TITLE') ? MONEYSPACE_TITLE : 'MoneySpace';
        return $settings_tabs;
    }

    public static function get_settings() {
        return apply_filters('moneyspace_global_settings_fields', array(
            array(
                'title' => defined('MONEYSPACE_FORM_FIELD_HEADER_SETTING_MS') ? MONEYSPACE_FORM_FIELD_HEADER_SETTING_MS : 'MoneySpace',
                'type'  => 'title',
                'id'    => 'moneyspace_global_settings_title',
                'desc'  => defined('MONEYSPACE_GLOBAL_SETTINGS_DESC') ? MONEYSPACE_GLOBAL_SETTINGS_DESC : 'Shared by every MoneySpace payment method.',
            ),
            array(
                // 'title' is esc_html()'d by WC_Admin_Settings::output_fields() for generic
                // settings tabs (unlike each gateway's own WC_Settings_API-rendered page,
                // which allows raw HTML there) - so the <code> markup has to live in 'desc'
                // instead, which is passed through wp_kses_post() and renders correctly.
                'title' => (defined('MONEYSPACE_HEAD_DOMAIN_WEBHOOK') ? MONEYSPACE_HEAD_DOMAIN_WEBHOOK : 'Domain and Webhook'),
                'type'  => 'title',
                'id'    => 'moneyspace_global_domain_webhook_title',
                'desc'  => (defined('MONEYSPACE_DOMAIN_WEBHOOK') ? MONEYSPACE_DOMAIN_WEBHOOK : '')
                    . '<br /><br />'
                    . (defined('MONEYSPACE_YOUR_DOMAIN') ? MONEYSPACE_YOUR_DOMAIN : 'Domain') . ' : <code>' . esc_html(get_site_url()) . '</code>'
                    . '<br />'
                    . (defined('MONEYSPACE_YOUR_WEBHOOK') ? MONEYSPACE_YOUR_WEBHOOK : 'Webhook') . ' : <code>' . esc_html(get_site_url()) . '/ms/webhook</code>',
            ),
            array(
                'title'       => __('Secret ID', 'money-space'),
                'type'        => 'text',
                'id'          => self::OPTION_SECRET_ID,
                'desc_tip'    => true,
                'description' => defined('MONEYSPACE_GLOBAL_SECRET_SHARED_DESC') ? MONEYSPACE_GLOBAL_SECRET_SHARED_DESC : 'Shared across all MoneySpace payment methods.',
            ),
            array(
                'title'       => __('Secret Key', 'money-space'),
                'type'        => 'password',
                'id'          => self::OPTION_SECRET_KEY,
                'desc_tip'    => true,
                'description' => defined('MONEYSPACE_GLOBAL_SECRET_SHARED_DESC') ? MONEYSPACE_GLOBAL_SECRET_SHARED_DESC : 'Shared across all MoneySpace payment methods.',
            ),
            array(
                'title'   => defined('MONEYSPACE_GLOBAL_TEST_MODE_LABEL') ? MONEYSPACE_GLOBAL_TEST_MODE_LABEL : 'Test mode',
                'type'    => 'checkbox',
                'id'      => self::OPTION_TEST_MODE,
                'default' => 'no',
                'desc'    => defined('MONEYSPACE_GLOBAL_TEST_MODE_DESC') ? MONEYSPACE_GLOBAL_TEST_MODE_DESC : 'Use the MoneySpace sandbox environment. Currently only applies to TrueMoney Wallet - Card, QR PromptPay, and Monthly Installments always use production.',
            ),
            array('type' => 'sectionend', 'id' => 'moneyspace_global_settings_title'),
        ));
    }

    public static function settings_tab() {
        // Make sure a pre-existing Card-gateway secret_id/secret_key shows up here
        // even before this tab has ever been saved (lazy migration).
        if (function_exists('moneyspace_get_secret_id')) {
            moneyspace_get_secret_id();
        }
        if (function_exists('moneyspace_get_secret_key')) {
            moneyspace_get_secret_key();
        }

        woocommerce_admin_fields(self::get_settings());
        self::render_secret_key_toggle();
    }

    /**
     * Add a show/hide button next to the masked Secret Key field so it can
     * be verified on demand instead of staying permanently hidden.
     */
    private static function render_secret_key_toggle() {
        ?>
        <script type="text/javascript">
        (function () {
            var field = document.getElementById(<?php echo wp_json_encode( self::OPTION_SECRET_KEY ); ?>);
            if (!field) {
                return;
            }

            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'button';
            toggle.style.marginLeft = '6px';
            toggle.style.display = 'inline-flex';
            toggle.style.alignItems = 'center';
            toggle.style.justifyContent = 'center';
            toggle.style.verticalAlign = 'middle';
            toggle.setAttribute('aria-label', <?php echo wp_json_encode( __( 'Show secret key', 'money-space' ) ); ?>);

            var icon = document.createElement('span');
            icon.className = 'dashicons dashicons-visibility';
            icon.style.width = '20px';
            icon.style.height = '20px';
            icon.style.lineHeight = '20px';
            toggle.appendChild(icon);

            toggle.addEventListener('click', function () {
                var showing = field.type === 'text';
                field.type = showing ? 'password' : 'text';
                icon.className = showing ? 'dashicons dashicons-visibility' : 'dashicons dashicons-hidden';
                toggle.setAttribute(
                    'aria-label',
                    showing
                        ? <?php echo wp_json_encode( __( 'Show secret key', 'money-space' ) ); ?>
                        : <?php echo wp_json_encode( __( 'Hide secret key', 'money-space' ) ); ?>
                );
            });

            field.parentNode.insertBefore(toggle, field.nextSibling);
        })();
        </script>
        <?php
    }

    public static function update_settings() {
        woocommerce_update_options(self::get_settings());
    }
}
