<?php
/**
 * Runs one route view in its own PHP process and reports what it did.
 *
 * Views call exit() and declare functions, so each case needs a fresh
 * process. The result is printed as a "##MST##{json}" line on shutdown.
 *
 * Input (argv[1], base64 JSON):
 *   view         file under view/ (or a template path when "template" is set)
 *   pid          order ID passed to the view as $pid
 *   get          query parameters; "__NONCE__:<action>" is replaced by a nonce
 *   api          HTTP mock scenario (see mst_install_http_mock)
 *   view_dir     directory to load the view from (default: plugin view/)
 *   blank_secret simulate an empty MoneySpace secret key
 *   template     render a QR template for the order instead of a view
 *   post         POST parameters (slashed like a real request)
 *   call         run code instead of a view: tmw_process_payment,
 *                tmw_resolve, tmw_receipt, tmw_submit_otp, tmw_resend_otp,
 *                tmw_recheck (with attempt), cancel_order, cancel_unpaid_filter,
 *                installment_process_payment (with user),
 *                gateway_process_payment / gateway_receipt (with gateway)
 *
 * @package MoneySpace
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require __DIR__ . '/lib.php';

$mst_in = json_decode( base64_decode( isset( $argv[1] ) ? $argv[1] : '' ), true );
if ( ! is_array( $mst_in ) ) {
	fwrite( STDERR, "case.php: bad input\n" );
	exit( 2 );
}

mst_load_wp();
mst_install_http_mock( isset( $mst_in['api'] ) ? $mst_in['api'] : array() );

if ( ! empty( $mst_in['blank_secret'] ) ) {
	add_filter( 'pre_option_moneyspace_secret_key', '__return_empty_string' );
	add_filter(
		'option_woocommerce_moneyspace_settings',
		function ( $value ) {
			if ( is_array( $value ) ) {
				$value['secret_key'] = '';
			}
			return $value;
		}
	);
}

// Customer session, so WooCommerce notices can be checked ("session" => true).
if ( ! empty( $mst_in['session'] ) && function_exists( 'WC' ) ) {
	WC()->initialize_session();
}

$GLOBALS['mst_result'] = array(
	'status'   => 200,
	'redirect' => null,
);

add_filter(
	'status_header',
	function ( $header, $code ) {
		$GLOBALS['mst_result']['status'] = (int) $code;
		return $header;
	},
	10,
	2
);
add_filter(
	'wp_redirect',
	function ( $location, $status ) {
		$GLOBALS['mst_result']['redirect'] = $location;
		$GLOBALS['mst_result']['status']   = (int) $status;
		return $location;
	},
	10,
	2
);

register_shutdown_function(
	function () {
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		$out = $GLOBALS['mst_output'];
		$result               = $GLOBALS['mst_result'];
		$result['calls']      = isset( $GLOBALS['mst_calls'] ) ? $GLOBALS['mst_calls'] : array();
		$result['notices']    = ( function_exists( 'WC' ) && WC()->session ) ? wc_get_notices() : null;
		$result['output_len'] = strlen( $out );
		$result['output']     = substr( $out, 0, 20000 );
		$error                = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			$result['fatal'] = $error['message'] . ' @ ' . $error['file'] . ':' . $error['line'];
		}
		fwrite( STDOUT, "\n##MST##" . wp_json_encode( $result ) . "\n" );
	}
);

$_GET = array();
foreach ( ( isset( $mst_in['get'] ) ? $mst_in['get'] : array() ) as $mst_key => $mst_value ) {
	if ( is_string( $mst_value ) && 0 === strpos( $mst_value, '__NONCE__:' ) ) {
		$mst_value = wp_create_nonce( substr( $mst_value, strlen( '__NONCE__:' ) ) );
	}
	$_GET[ $mst_key ] = $mst_value;
}
$mst_post = isset( $mst_in['post'] ) ? $mst_in['post'] : array();
foreach ( $mst_post as $mst_key => $mst_value ) {
	if ( is_string( $mst_value ) && 0 === strpos( $mst_value, '__NONCE__:' ) ) {
		$mst_post[ $mst_key ] = wp_create_nonce( substr( $mst_value, strlen( '__NONCE__:' ) ) );
	}
}
$_POST    = wp_slash( $mst_post );
$_REQUEST = array_merge( $_GET, $_POST );

$pid = (int) $mst_in['pid']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the views read $pid.

// Capture output through a callback: WordPress flushes all buffers on
// shutdown before our handler runs, and this keeps what it flushes.
$GLOBALS['mst_output'] = '';
ob_start(
	function ( $buffer ) {
		$GLOBALS['mst_output'] .= $buffer;
		return '';
	}
);

if ( ! empty( $mst_in['call'] ) ) {
	if ( function_exists( 'wc_load_cart' ) ) {
		wc_load_cart(); // Session for notices, as on a real checkout request.
	}
	$mst_gateways = WC_Payment_Gateways::instance()->payment_gateways(); // Registers gateway hooks.
	$mst_order    = wc_get_order( $pid );

	switch ( $mst_in['call'] ) {
		case 'tmw_process_payment':
			if ( ! defined( 'REST_REQUEST' ) ) {
				define( 'REST_REQUEST', true ); // Blocks checkout path: no form nonce.
			}
			$mst_return = $mst_gateways[ MONEYSPACE_ID_TMW ]->process_payment( $pid );
			$GLOBALS['mst_result']['return'] = isset( $mst_return['result'] ) ? $mst_return['result'] : null;
			break;
		case 'tmw_resolve':
			$mst_return = moneyspace_tmw_resolve_status( $mst_order );
			$GLOBALS['mst_result']['return'] = $mst_return['status'];
			break;
		case 'tmw_receipt':
			$mst_gateways[ MONEYSPACE_ID_TMW ]->paymentgateway_form( $pid );
			break;
		case 'tmw_submit_otp':
			$mst_gateways[ MONEYSPACE_ID_TMW ]->ajax_submit_otp(); // Sends JSON and exits.
			break;
		case 'tmw_resend_otp':
			$mst_gateways[ MONEYSPACE_ID_TMW ]->ajax_resend_otp(); // Sends JSON and exits.
			break;
		case 'tmw_order_status':
			$mst_gateways[ MONEYSPACE_ID_TMW ]->ajax_order_status(); // Sends JSON and exits.
			break;
		case 'tmw_cancel':
			$mst_gateways[ MONEYSPACE_ID_TMW ]->ajax_cancel_order(); // Sends JSON and exits.
			break;
		case 'tmw_recheck':
			moneyspace_tmw_recheck_order( $pid, isset( $mst_in['attempt'] ) ? (int) $mst_in['attempt'] : 1 );
			break;
		case 'cancel_unpaid_filter':
			// What WooCommerce asks before auto-cancelling an unpaid order.
			$GLOBALS['mst_result']['return'] = apply_filters( 'woocommerce_cancel_unpaid_order', true, $mst_order );
			break;
		case 'installment_process_payment':
			if ( ! defined( 'REST_REQUEST' ) ) {
				define( 'REST_REQUEST', true );
			}
			wp_set_current_user( isset( $mst_in['user'] ) ? (int) $mst_in['user'] : 0 );
			$mst_return = $mst_gateways[ MONEYSPACE_ID_INSTALLMENT ]->process_payment( $pid );
			$GLOBALS['mst_result']['return'] = isset( $mst_return['result'] ) ? $mst_return['result'] : null;
			break;
		case 'gateway_process_payment':
			$mst_return = $mst_gateways[ $mst_in['gateway'] ]->process_payment( $pid );
			$GLOBALS['mst_result']['return'] = isset( $mst_return['result'] ) ? $mst_return['result'] : null;
			break;
		case 'gateway_receipt':
			$mst_gateways[ $mst_in['gateway'] ]->paymentgateway_form( $pid );
			wp_print_footer_scripts(); // Inline QR page script.
			break;
		case 'render_cart_block':
			// Cart page built with the Cart block, after a cancel notice was added.
			if ( ! empty( $mst_in['notice'] ) ) {
				wc_add_notice( moneyspace_order_cancelled_notice(), 'notice' );
			}
			if ( ! empty( $mst_in['failed'] ) ) {
				wc_add_notice( moneyspace_cancel_failed_notice(), 'error' );
			}
			wc_add_notice( 'Other plugin notice', 'notice' );
			echo do_blocks( '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart"></div><!-- /wp:woocommerce/cart -->' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			break;
		case 'thankyou_text':
			// What the order-received page runs for its "Thank you" text.
			echo esc_html( apply_filters( 'woocommerce_thankyou_order_received_text', 'MST-THANKS', $mst_order ) );
			break;
		case 'cleanup_files':
			moneyspace_remove_obsolete_files();
			break;
		case 'uninstall':
			define( 'WP_UNINSTALL_PLUGIN', 'money-space/moneyspace_payment_gateway.php' );
			include \MoneySpace\MoneySpacePayment::plugin_abspath() . 'uninstall.php';
			break;
		case 'cancel_order':
			$mst_order->update_status( 'cancelled', 'Smoke test cancel.' );
			break;
	}
	exit;
}

if ( ! empty( $mst_in['template'] ) ) {
	// Same as the QR gateway's receipt page: write the QR time, then render.
	update_post_meta( $pid, 'MONEYSPACE_QR_TIME', time() );
	$mst_gateways = WC_Payment_Gateways::instance()->payment_gateways();
	load_template(
		\MoneySpace\MoneySpacePayment::plugin_abspath() . 'templates/qrnone/' . $mst_in['template'],
		false,
		array(
			'order_id'           => $pid,
			'payment_gateway_qr' => $mst_gateways[ MONEYSPACE_ID_QRPROM ],
			'image_qrprom'       => base64_encode( 'smoke-test-image' ),
		)
	);
	wp_print_footer_scripts();
	exit;
}

$mst_view_dir = ! empty( $mst_in['view_dir'] ) ? rtrim( $mst_in['view_dir'], '/' ) : \MoneySpace\MoneySpacePayment::plugin_abspath() . 'view';
include $mst_view_dir . '/' . $mst_in['view'];
exit;
