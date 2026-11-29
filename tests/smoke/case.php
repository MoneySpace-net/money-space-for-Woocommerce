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
$_REQUEST = $_GET;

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
