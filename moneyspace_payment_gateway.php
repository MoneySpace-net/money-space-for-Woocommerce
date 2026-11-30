<?php
/**
 * @wordpress-plugin
 * Plugin Name:       Money Space
 * Plugin URI:        https://github.com/MoneySpace-net/money-space-for-Woocommerce/releases
 * Description:       Would you like to provide a streamlined and secure checkout experience for your customer? Every business does. Payment process is vital to the success of eCommerce businesses. While WooCommerce merchants maximize their online products, we can help you take care of  payments and deliver a better overall customer experience for your online customers. By integrating your WooCommerce store with your MoneySpace Payment Gateway account, your customer can pay for their products securely through credit card online. MoneySpace also supports up to 27 foreign currencies and Alipay/ WechatPay payments so you can begin receiving payment and expand your customer base worldwide. MoneySpace is PCI DSS certified and had been approved by Bank of Thailand as a payment method. To get to know more about MoneySpace payment gateway, visit our website at https://www.moneyspace.net
 * Version:           3.2.0
 * Author:            Money Space
 * Author URI:        https://moneyspace.net
 * Text Domain:       money-space
 * Domain Path:       /languages
 * Copyright:         Copyright (c) 2024 Money Space
 * License:           GPL-2.0+
 * Requires at least: 4.9
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   10.7
 * 
 * @package MoneySpace
 */

namespace MoneySpace;
if ( ! defined( 'ABSPATH' ) ) exit;

use MoneySpace\MNS_Router_Utility;
use MoneySpace\MNS_Router_Page;
use MoneySpace\MNS_Router;
use MoneySpace\MNS_Processpayment;
use MoneySpace\MNS_Webhook;
use MoneySpace\MNS_Cancel;
use MoneySpace\MNS_Info;
use MoneySpace\MNS_CheckPayment;
use MoneySpace\Payments\MoneySpace_CreditCard;
use MoneySpace\Payments\MoneySpace_QRCode;
use MoneySpace\Payments\MoneySpace_CreditCard_Installment;
use MoneySpace\Payments\MoneySpace_TMW;
use MoneySpace\MNS_Global_Settings;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

MoneySpacePayment::Import('mns-bootstrapper.php');

class MoneySpacePayment {

    public $moneyspace_active_plugins;
    public $updater;

    public function __construct() {

    }

    public static function Factory() {
        return new MoneySpacePayment();
    }

    public function Initialize() {
        
        // Get active plugins from WordPress
        $active_plugins = (array) get_option('active_plugins', array());
        
        // For multisite, also check network activated plugins
        if (is_multisite()) {
            $network_plugins = (array) get_site_option('active_sitewide_plugins', array());
            $active_plugins = array_merge($active_plugins, array_keys($network_plugins));
        }
        
        $this->moneyspace_active_plugins = apply_filters('moneyspace_active_plugins', $active_plugins);
        
        if (in_array('woocommerce/woocommerce.php', $this->moneyspace_active_plugins)) {
            add_action('plugins_loaded', array($this, 'load_MS_Payment_Gateway'));
            add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_action_links'));
        }
    }

    public function load_MS_Payment_Gateway() {
        add_filter('woocommerce_payment_gateways', array($this, 'add_MS_Payemnt_Gateway'));
        // Trait must load before any gateway class that `use`s it.
        MoneySpacePayment::Import('payment-gateway/trait-mns-payment-gateway-common.php');
        MoneySpacePayment::Import('payment-gateway/class-mns-payment-gateway.php');
        MoneySpacePayment::Import('payment-gateway/class-mns-payment-gateway-qr.php');
        MoneySpacePayment::Import('payment-gateway/class-mns-payment-gateway-installment.php');
        MoneySpacePayment::Import('payment-gateway/class-mns-payment-gateway-tmw.php');

        MoneySpacePayment::Import('includes/helper.php');
        MoneySpacePayment::Import('includes/class-mns-global-settings.php');
        MNS_Global_Settings::init();

        // load the base class
        MoneySpacePayment::Import('includes/class-mns-router-utility.php');

        add_action('MoneySpaceInit', array($this, 'MNS_Router_load'));
        do_action('MoneySpaceInit');

        
        add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'woocommerce_gateway_moneyspace_woocommerce_block_support' ) );
    }

    public function add_MS_Payemnt_Gateway($gateways) {
        $gateways[] = 'MoneySpace\Payments\MNS_Payment_Gateway';
        $gateways[] = 'MoneySpace\Payments\MNS_Payment_Gateway_QR';
        $gateways[] = 'MoneySpace\Payments\MNS_Payment_Gateway_INSTALLMENT';
        $gateways[] = 'MoneySpace\Payments\MNS_Payment_Gateway_TMW';
        $gateways[] = 'MoneySpace\Payments\MNS_Payment_Gateway_Test';
        return $gateways;
    }

    public function add_action_links($links)
    {
        $mylinks = array(
            '<a href="' . admin_url('admin.php?page=wc-settings&tab=checkout&section=moneyspace') . '">' . MONEYSPACE_SETTING_LINK . '</a>',
        );
        return array_merge($links, $mylinks);
    }

    public function MNS_Router_load()
    {
        // load the base class
        MoneySpacePayment::Import('includes/class-mns-router-utility.php');

        if (MNS_Router_Utility::prerequisites_met(phpversion(), get_bloginfo('version'))) {
            // we can continue. Load all supporting files and hook into wordpress
            MoneySpacePayment::Import('includes/class-mns-router.php');
            MoneySpacePayment::Import('includes/class-mns-route.php');
            MoneySpacePayment::Import('includes/class-mns-router-page.php');
            MoneySpacePayment::Import('router/class-mns-processpayment.php');
            MoneySpacePayment::Import('router/class-mns-webhook.php');
            MoneySpacePayment::Import('router/class-mns-cancel.php');
            MoneySpacePayment::Import('router/class-mns-info.php');
            MoneySpacePayment::Import('router/class-mns-checkpayment.php');
            MoneySpacePayment::Import('includes/helper.php');
            MoneySpacePayment::Import('includes/class-mslogs.php');
            MoneySpacePayment::Import('includes/jwt.php');

            add_action(Mslogs::CLEANUP_HOOK, array(Mslogs::class, 'delete_expired_rows'));
            Mslogs::maybe_upgrade();

            add_action('init', array(MNS_Router_Utility::class, 'init'), -100, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_Router_Page::class, 'init'), 0, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_Router::class, 'init'), 1, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_Processpayment::class, 'init'), 1, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_Webhook::class, 'init'), 1, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_Cancel::class, 'init'), 1, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_Info::class, 'init'), 1, 0);
            add_action(MNS_Router_Utility::MONEYSPACE_PLUGIN_INIT_HOOK, array(MNS_CheckPayment::class, 'init'), 1, 0);

            add_action('admin_enqueue_scripts', array($this, 'load_custom_wp_admin_style'));
            add_action('wp_enqueue_scripts', array($this, 'load_checkout_style'));
            add_filter('wc_order_statuses', 'moneyspace_wc_renaming_order_status');
        }
    }

    public function load_custom_wp_admin_style(){
        wp_register_style( "moneyspace-style", MONEYSPACE_PAYMENT_FORM_CSS, array(), "1.0.0", "");
        wp_enqueue_style( "moneyspace-style", MONEYSPACE_PAYMENT_FORM_CSS, array(), "1.0.0", "");
        wp_register_style( 'custom_wp_admin_css', plugin_dir_url( __FILE__ )."includes/css/admin-style.css", false, '1.0.0' );
        wp_enqueue_style( 'custom_wp_admin_css' );
    }

    /**
     * includes/css/moneyspace.css contains rules meant for the classic
     * checkout page itself (payment method icon sizing, form field styling)
     * but was previously only ever enqueued via admin_enqueue_scripts, so it
     * never actually loaded where those rules apply - e.g. externally hosted
     * gateway icons with no intrinsic size (like TrueMoney Wallet's) would
     * render at full native size instead of being constrained to match the
     * other payment method icons.
     */
    public function load_checkout_style() {
        if ( is_checkout() || is_wc_endpoint_url( 'order-pay' ) ) {
            // Version from the file time, so browsers load the stylesheet again after an update.
            $css_version = (string) filemtime( plugin_dir_path( __FILE__ ) . 'includes/css/moneyspace.css' );
            wp_register_style( "moneyspace-checkout-style", MONEYSPACE_PAYMENT_FORM_CSS, array(), $css_version );
            wp_enqueue_style( "moneyspace-checkout-style" );
        }
    }

    /**
	 * Plugin url.
	 *
	 * @return string
	 */
	public static function plugin_url() {
		return untrailingslashit( plugins_url( '/', __FILE__ ) );
	}

	/**
	 * Plugin url.
	 *
	 * @return string
	 */
	public static function plugin_abspath() {
		return trailingslashit( plugin_dir_path( __FILE__ ) );
	}

    public static function Import($file) {
        return require_once MoneySpacePayment::plugin_abspath().$file;
    }

    /**
	 * Registers WooCommerce Blocks integration.
	 *
	 */
	public static function woocommerce_gateway_moneyspace_woocommerce_block_support() {
		if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
            
            add_action('wp_enqueue_scripts', function() {
                wp_register_style( 'moneyspace-block-style', plugin_dir_url( __FILE__ )."assets/js/frontend/blocks-ms-creditcard.css", array(), "1.0.0", "");
                wp_enqueue_style('moneyspace-block-style');
                
                // Enqueue notice clearing utility on checkout page
                if ( is_checkout() || is_wc_endpoint_url('order-pay') ) {
                    wp_enqueue_script(
                        'moneyspace-notice-clearing',
                        plugin_dir_url( __FILE__ ) . 'assets/js/frontend/moneyspace-notice-clearing.js',
                        array(),
                        '1.0.0',
                        true
                    );
                }
            });

			MoneySpacePayment::Import('includes/blocks/class-moneyspace-creditcard.php');
            MoneySpacePayment::Import('includes/blocks/class-moneyspace-qrcode.php');
            MoneySpacePayment::Import('includes/blocks/class-moneyspace-creditcard-installment.php');
            MoneySpacePayment::Import('includes/blocks/class-moneyspace-tmw.php');

			add_action(
				'woocommerce_blocks_payment_method_type_registration',
				function(PaymentMethodRegistry $payment_method_registry ) {
					$payment_method_registry->register( new MoneySpace_CreditCard() );
                    $payment_method_registry->register( new MoneySpace_QRCode() );
                    $payment_method_registry->register( new MoneySpace_CreditCard_Installment() );
                    $payment_method_registry->register( new MoneySpace_TMW() );
				}
			);
		}
	}
}

MoneySpacePayment::Factory()->Initialize();

// Order storage (HPOS) and Cart/Checkout Blocks are supported: order data is
// read and written through the WooCommerce order API.
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('moneyspace_ms_logs_cleanup');
    wp_unschedule_hook('moneyspace_tmw_recheck');
});