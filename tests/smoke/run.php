<?php
/**
 * MoneySpace smoke tests.
 *
 * Runs the payment routes against fake MoneySpace API responses, once with
 * HPOS and once with legacy (posts) order storage, and restores the store's
 * storage settings afterwards. No real API calls, no real payments.
 *
 * LOCAL SITES ONLY: creates and deletes orders and switches order storage.
 *
 * Usage (inside the WordPress container):
 *   php wp-content/plugins/<plugin>/tests/smoke/run.php
 *       [--modes=hpos,legacy|current] [--view-dir=/path/to/view] [--verbose]
 *
 * --view-dir runs the route checks against another copy of view/, e.g. an
 * older release, to confirm the tests fail where that code is broken.
 *
 * @package MoneySpace
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require __DIR__ . '/lib.php';

$mst_opts = getopt( '', array( 'suite:', 'view-dir:', 'modes:', 'verbose' ) );

if ( isset( $mst_opts['suite'] ) ) {
	mst_suite( $mst_opts['suite'], isset( $mst_opts['view-dir'] ) ? $mst_opts['view-dir'] : '', isset( $mst_opts['verbose'] ) );
	exit;
}

exit( mst_orchestrate( $mst_opts ) );

/* ------------------------------------------------------------------------- */
/* Orchestrator: one suite process per storage mode.                          */
/* ------------------------------------------------------------------------- */

/**
 * Run the suite for each storage mode and restore the original settings.
 *
 * @param array $opts CLI options.
 * @return int Exit code.
 */
function mst_orchestrate( array $opts ) {
	mst_load_wp();

	$enabled_opt = 'woocommerce_custom_orders_table_enabled';
	$sync_opt    = 'woocommerce_custom_orders_table_data_sync_enabled';
	$original    = array(
		$enabled_opt => get_option( $enabled_opt ),
		$sync_opt    => get_option( $sync_opt ),
	);

	$restore = function () use ( $original ) {
		foreach ( $original as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
	};
	register_shutdown_function( $restore );

	$modes = isset( $opts['modes'] ) ? array_filter( explode( ',', $opts['modes'] ) ) : array( 'hpos', 'legacy' );
	$pass  = 0;
	$fail  = 0;

	foreach ( $modes as $mode ) {
		if ( 'hpos' === $mode ) {
			update_option( $enabled_opt, 'yes' );
			update_option( $sync_opt, 'no' );
		} elseif ( 'legacy' === $mode ) {
			update_option( $enabled_opt, 'no' );
			update_option( $sync_opt, 'no' );
		} elseif ( 'current' !== $mode ) {
			fwrite( STDERR, "Unknown mode: $mode\n" );
			return 2;
		}

		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --suite=' . escapeshellarg( $mode );
		if ( ! empty( $opts['view-dir'] ) ) {
			$cmd .= ' --view-dir=' . escapeshellarg( $opts['view-dir'] );
		}
		if ( isset( $opts['verbose'] ) ) {
			$cmd .= ' --verbose';
		}

		$output = array();
		exec( $cmd . ' 2>&1', $output );
		foreach ( $output as $line ) {
			if ( preg_match( '/^##SUMMARY## pass=(\d+) fail=(\d+)$/', $line, $m ) ) {
				$pass += (int) $m[1];
				$fail += (int) $m[2];
				continue;
			}
			echo $line, "\n";
		}
	}

	$restore();

	echo "\n", str_repeat( '=', 60 ), "\n";
	printf( "TOTAL: %d passed, %d failed\n", $pass, $fail );
	echo "Order storage settings restored.\n";

	return $fail > 0 || 0 === $pass ? 1 : 0;
}

/* ------------------------------------------------------------------------- */
/* Helpers used by the suite.                                                 */
/* ------------------------------------------------------------------------- */

/**
 * Record and print one check.
 *
 * @param string $id     Case ID.
 * @param string $title  What is checked.
 * @param bool   $ok     Result.
 * @param string $detail Shown when the check fails.
 * @return void
 */
function mst_check( $id, $title, $ok, $detail = '' ) {
	$GLOBALS['mst_pass'] += $ok ? 1 : 0;
	$GLOBALS['mst_fail'] += $ok ? 0 : 1;
	printf( "  %s  %-4s %s%s\n", $ok ? 'PASS' : 'FAIL', $id, $title, ( ! $ok && '' !== $detail ) ? "\n              -> $detail" : '' );
}

/**
 * Create a test order of 1 THB (a fee line, so stock is never touched).
 *
 * @param string $status Order status without the wc- prefix.
 * @param string $method Payment method ID.
 * @param array  $meta   Order meta.
 * @return WC_Order
 */
function mst_new_order( $status, $method, array $meta = array() ) {
	$order = new WC_Order();
	$fee   = new WC_Order_Item_Fee();
	$fee->set_name( 'MoneySpace smoke test' );
	$fee->set_amount( '1' );
	$fee->set_total( '1' );
	$order->add_item( $fee );
	$order->set_payment_method( $method );
	$order->set_billing_email( 'smoke-test@example.invalid' );
	$order->set_billing_first_name( 'Smoke' );
	$order->calculate_totals( false );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->update_meta_data( '_moneyspace_smoke_test', '1' );
	$order->set_status( $status );
	$order->save();

	// The QR gateway writes this one with update_post_meta(); do the same.
	update_post_meta( $order->get_id(), 'MONEYSPACE_QR_TIME', time() );

	$GLOBALS['mst_orders'][] = $order->get_id();
	return $order;
}

/**
 * Meta of an order placed with the QR gateway.
 *
 * @param bool $with_transaction Include the MoneySpace transaction ID.
 * @return array
 */
function mst_qr_meta( $with_transaction = true ) {
	$meta = array(
		'MONEYSPACE_PAYMENT_TYPE'        => 'Qrnone',
		'MONEYSPACE_TRANSACTION_ORDERID' => 'MSTORDER' . wp_rand( 1000, 9999 ),
		// Keys used by releases before 3.1.5, so --view-dir runs see a QR order too.
		'MNS_PAYMENT_TYPE'               => 'Qrnone',
	);
	if ( $with_transaction ) {
		$meta['MONEYSPACE_TRANSACTION'] = 'MSTTX' . wp_rand( 1000, 9999 );
		$meta['MNS_transaction']        = $meta['MONEYSPACE_TRANSACTION'];
	}
	return $meta;
}

/**
 * Run a view in a child process.
 *
 * @param array $in Case input (see case.php).
 * @return array Result.
 */
function mst_case( array $in ) {
	if ( ! empty( $GLOBALS['mst_view_dir'] ) && empty( $in['template'] ) ) {
		$in['view_dir'] = $GLOBALS['mst_view_dir'];
	}

	$cmd    = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/case.php' ) . ' ' . escapeshellarg( base64_encode( wp_json_encode( $in ) ) );
	$output = (string) shell_exec( $cmd . ' 2>&1' );

	wp_cache_flush();

	if ( ! preg_match( '/##MST##(.*)$/m', $output, $m ) ) {
		return array(
			'status' => -1,
			'error'  => trim( substr( $output, -400 ) ),
			'calls'  => array(),
		);
	}

	$result = json_decode( $m[1], true );
	if ( $GLOBALS['mst_verbose'] ) {
		printf( "        [%s %s] status=%s redirect=%s calls=%s\n", $in['view'] ?? $in['template'], $in['pid'], $result['status'], $result['redirect'] ?? '-', implode( ',', $result['calls'] ) );
	}
	return $result;
}

/**
 * Reload an order from the database.
 *
 * @param int $id Order ID.
 * @return WC_Order|false
 */
function mst_reload( $id ) {
	wp_cache_flush();
	return wc_get_order( $id );
}

/**
 * Short description of a case result for failure messages.
 *
 * @param array         $r     Case result.
 * @param WC_Order|bool $order Order after the case.
 * @return string
 */
function mst_describe( array $r, $order = false ) {
	$parts = array( 'http=' . $r['status'] );
	if ( ! empty( $r['redirect'] ) ) {
		$parts[] = 'redirect=' . $r['redirect'];
	}
	if ( $order ) {
		$parts[] = 'order=' . $order->get_status();
	}
	if ( ! empty( $r['calls'] ) ) {
		$parts[] = 'api=' . implode(
			',',
			array_map(
				function ( $url ) {
					return basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ); // No query string: it can hold credentials.
				},
				$r['calls']
			)
		);
	}
	if ( ! empty( $r['fatal'] ) ) {
		$parts[] = 'FATAL ' . $r['fatal'];
	}
	if ( ! empty( $r['error'] ) ) {
		$parts[] = 'ERROR ' . $r['error'];
	}
	return implode( ' ', $parts );
}

/**
 * Whether a URL was requested during a case.
 *
 * @param array  $r   Case result.
 * @param string $url URL.
 * @return bool
 */
function mst_called( array $r, $url ) {
	return in_array( $url, $r['calls'], true );
}

/**
 * Order notes added after the given note count.
 *
 * @param int $order_id Order ID.
 * @return string[]
 */
function mst_notes( $order_id ) {
	return array_map(
		function ( $note ) {
			return $note->content;
		},
		wc_get_order_notes( array( 'order_id' => $order_id ) )
	);
}

/* ------------------------------------------------------------------------- */
/* The suite.                                                                 */
/* ------------------------------------------------------------------------- */

/**
 * Run every check in the current storage mode.
 *
 * @param string $mode     hpos, legacy or current.
 * @param string $view_dir Alternative view/ directory, or ''.
 * @param bool   $verbose  Print every case result.
 * @return void
 */
function mst_suite( $mode, $view_dir, $verbose ) {
	mst_load_wp();
	mst_install_http_mock( array(), true );

	$GLOBALS['mst_pass']     = 0;
	$GLOBALS['mst_fail']     = 0;
	$GLOBALS['mst_orders']   = array();
	$GLOBALS['mst_view_dir'] = $view_dir;
	$GLOBALS['mst_verbose']  = $verbose;

	register_shutdown_function(
		function () {
			foreach ( $GLOBALS['mst_orders'] as $id ) {
				$order = wc_get_order( $id );
				if ( $order && $order->get_meta( '_moneyspace_smoke_test' ) ) {
					$order->delete( true );
				}
			}
			printf( "##SUMMARY## pass=%d fail=%d\n", $GLOBALS['mst_pass'], $GLOBALS['mst_fail'] );
		}
	);

	$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

	echo "\n", str_repeat( '=', 60 ), "\n";
	printf( "Mode: %s (order storage: %s)%s\n", $mode, $hpos ? 'HPOS' : 'legacy posts', $view_dir ? "  view/: $view_dir" : '' );
	echo str_repeat( '=', 60 ), "\n";

	mst_suite_storage( $mode, $hpos );
	mst_suite_loader();
	mst_suite_cancel();
	mst_suite_info();
	mst_suite_process_payment();
	mst_suite_check_payment();
	mst_suite_templates();
	mst_suite_logs();
}

/**
 * The requested storage mode is the one in use.
 *
 * @param string $mode Requested mode.
 * @param bool   $hpos Whether HPOS is in use.
 * @return void
 */
function mst_suite_storage( $mode, $hpos ) {
	global $wpdb;
	echo "\n[Storage]\n";

	if ( 'current' !== $mode ) {
		mst_check( 'S1', "WooCommerce uses the requested storage ($mode)", ( 'hpos' === $mode ) === $hpos );
	}

	$order = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	if ( $hpos ) {
		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wc_orders WHERE id = %d", $order->get_id() ) ); // phpcs:ignore WordPress.DB
		mst_check( 'S2', 'Test order is stored in wc_orders', $found === $order->get_id() );
	} else {
		mst_check( 'S2', 'Test order is stored in wp_posts', 'shop_order' === get_post_type( $order->get_id() ) );
	}
	mst_check( 'S3', 'Order meta reads back through the order API', 'Qrnone' === mst_reload( $order->get_id() )->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ) );
}

/**
 * Renamed files load: gateways, classes, routes.
 *
 * @return void
 */
function mst_suite_loader() {
	echo "\n[Plugin loading]\n";

	$gateways = WC_Payment_Gateways::instance()->payment_gateways();
	$missing  = array();
	foreach ( array( MONEYSPACE_ID, MONEYSPACE_ID_QRPROM, MONEYSPACE_ID_INSTALLMENT, MONEYSPACE_ID_TMW ) as $id ) {
		if ( empty( $gateways[ $id ] ) ) {
			$missing[] = $id;
		}
	}
	mst_check( 'W1', 'All 4 payment gateways are registered', ! $missing, 'missing: ' . implode( ', ', $missing ) );

	$types   = array(
		'MoneySpace\Mslogs'                               => 'class_exists',
		'MoneySpace\MNS_Router'                           => 'class_exists',
		'MoneySpace\MNS_Global_Settings'                  => 'class_exists',
		'MoneySpace\Payments\MNS_Payment_Gateway_Common' => 'trait_exists',
	);
	$missing = array();
	foreach ( $types as $name => $exists ) {
		if ( ! $exists( $name ) ) {
			$missing[] = $name;
		}
	}
	mst_check( 'W2', 'Core classes and the gateway trait are loaded', ! $missing, 'missing: ' . implode( ', ', $missing ) );

	// Real HTTP requests to this site, for paths that return before any API call.
	$order = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$host  = wp_parse_url( home_url(), PHP_URL_HOST );
	$port  = wp_parse_url( home_url(), PHP_URL_PORT );
	$paths = array(
		'/ms/cancel/' . $order->get_id()                  => array( 403 ),
		'/ms/info'                                        => array( 403 ),
		'/process/payment/' . $order->get_id() . '?key=x' => array( 404 ),
		'/ms/check-payment/' . $order->get_id()           => array( 403 ),
	);
	foreach ( $paths as $path => $expected ) {
		$response = wp_remote_get(
			'http://127.0.0.1' . $path,
			array(
				'headers'     => array( 'Host' => $host . ( $port ? ':' . $port : '' ) ),
				'redirection' => 0,
				'timeout'     => 15,
			)
		);
		$code     = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_response_code( $response );
		mst_check( 'W3', "Route is wired: GET $path -> " . implode( '/', $expected ), in_array( $code, $expected, true ), "got $code" );
	}
}

/**
 * GET /ms/cancel/<id>.
 *
 * @return void
 */
function mst_suite_cancel() {
	echo "\n[Cancel route /ms/cancel/<id>]\n";

	$run = function ( WC_Order $order, array $get, array $api = array() ) {
		return mst_case(
			array(
				'view' => 'cancel.php',
				'pid'  => $order->get_id(),
				'get'  => $get,
				'api'  => $api,
			)
		);
	};
	$nonce = function ( $order ) {
		return '__NONCE__:moneyspace_cancel_' . $order->get_id();
	};

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C1', 'No nonce -> 403, order not cancelled', 403 === $r['status'] && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'processing', MONEYSPACE_ID, array( 'MONEYSPACE_PAYMENT_TYPE' => 'Card', 'MNS_PAYMENT_TYPE' => 'Card' ) );
	$r = $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C1b', 'No nonce on a paid card order -> order not cancelled', 'processing' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => 'deadbeef00' ), array( 'check_payment' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C2', 'Invalid nonce -> 403, order not cancelled', 403 === $r['status'] && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	$o     = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$other = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r     = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $other ) ), array( 'check_payment' => 'unpaid' ) );
	$a     = mst_reload( $o->get_id() );
	mst_check( 'C3', "Nonce of another order -> 403, order not cancelled", 403 === $r['status'] && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C4', 'Valid nonce but no order key -> 403/404, order not cancelled', in_array( $r['status'], array( 403, 404 ), true ) && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	foreach ( array( 'processing', 'completed', 'on-hold' ) as $i => $status ) {
		$o = mst_new_order( $status, MONEYSPACE_ID_QRPROM, mst_qr_meta() );
		$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => 'unpaid' ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'C5' . chr( 97 + $i ), "Valid link on a $status order -> order unchanged", $status === $a->get_status() && ! mst_called( $r, MONEYSPACE_CANCEL_TRANSACTION ), mst_describe( $r, $a ) );
	}

	$o = mst_new_order( 'pending', MONEYSPACE_ID, array( 'MONEYSPACE_PAYMENT_TYPE' => 'Card', 'MNS_PAYMENT_TYPE' => 'Card' ) );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C6', 'Valid link on a pending card order -> order unchanged', 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C7', 'Pending QR order that MoneySpace reports as paid -> not cancelled', 'cancelled' !== $a->get_status() && ! mst_called( $r, MONEYSPACE_CANCEL_TRANSACTION ), mst_describe( $r, $a ) );

	foreach ( array( 'error' => 'timeout', 'http500' => 'HTTP 500', 'invalid' => 'invalid JSON' ) as $mode => $label ) {
		$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
		$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => $mode ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'C8', "Payment check fails ($label) -> order not cancelled", 'pending' === $a->get_status(), mst_describe( $r, $a ) );
	}

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	$expired_note = (bool) preg_grep( '/QR code expired without payment/', mst_notes( $o->get_id() ) );
	mst_check(
		'C9',
		'Expired unpaid QR order -> cancelled, note added, QR voided at MoneySpace',
		'cancelled' === $a->get_status() && $expired_note && mst_called( $r, MONEYSPACE_CANCEL_TRANSACTION ),
		mst_describe( $r, $a ) . ( $expired_note ? '' : ' (no expiry note)' )
	);

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta( false ) );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C10', 'QR order without a MoneySpace transaction -> cancelled', 'cancelled' === $a->get_status(), mst_describe( $r, $a ) );
}

/**
 * GET /ms/info.
 *
 * @return void
 */
function mst_suite_info() {
	echo "\n[Diagnostics page /ms/info]\n";

	if ( function_exists( 'moneyspace_get_credentials' ) ) {
		$creds = moneyspace_get_credentials();
	} else {
		$creds = array(
			'secret_id'  => (string) moneyspace_get_secret_id(),
			'secret_key' => (string) moneyspace_get_secret_key(),
		);
	}
	if ( '' === $creds['secret_id'] || '' === $creds['secret_key'] ) {
		mst_check( 'I0', 'MoneySpace Secret ID and Secret Key are configured (needed for these checks)', false );
		return;
	}

	$link = function ( $offset_seconds, $tamper = false ) use ( $creds ) {
		$datetime = gmdate( 'YmdHis', time() + $offset_seconds );
		$hash     = hash_hmac( 'sha256', $datetime . $creds['secret_id'], $creds['secret_key'] );
		return array(
			'datetime' => $datetime,
			'hash'     => $tamper ? strrev( $hash ) : $hash,
		);
	};
	$run = function ( array $get, $blank_secret = false ) {
		return mst_case(
			array(
				'view'         => 'info.php',
				'pid'          => 0,
				'get'          => $get,
				'blank_secret' => $blank_secret,
			)
		);
	};

	$r = $run( array() );
	mst_check( 'I1', 'No parameters -> 403', 403 === $r['status'], mst_describe( $r ) );

	$r = $run( $link( 0, true ) );
	mst_check( 'I2', 'Wrong hash -> 403', 403 === $r['status'], mst_describe( $r ) );

	$r = $run( $link( -10 * MINUTE_IN_SECONDS ) );
	mst_check( 'I3', 'Correct hash, 10 minutes old -> 403', 403 === $r['status'], mst_describe( $r ) );

	$r = $run( $link( 10 * MINUTE_IN_SECONDS ) );
	mst_check( 'I4', 'Correct hash, 10 minutes in the future -> 403', 403 === $r['status'], mst_describe( $r ) );

	$r = $run( $link( 0 ) );
	mst_check( 'I5', 'Correct, fresh link -> page shown', 200 === $r['status'] && empty( $r['redirect'] ) && $r['output_len'] > 500 && empty( $r['fatal'] ), mst_describe( $r ) );

	$r = $run( $link( 0 ), true );
	mst_check( 'I6', 'Secret key not configured -> 404', 404 === $r['status'], mst_describe( $r ) );
}

/**
 * GET /process/payment/<id> (customer return URL).
 *
 * @return void
 */
function mst_suite_process_payment() {
	echo "\n[Payment return route /process/payment/<id>]\n";

	$run = function ( WC_Order $order, array $api, array $get = null ) {
		return mst_case(
			array(
				'view' => 'process-payment.php',
				'pid'  => $order->get_id(),
				'get'  => null === $get ? array( 'key' => $order->get_order_key() ) : $get,
				'api'  => $api,
			)
		);
	};

	$gateways   = WC_Payment_Gateways::instance()->payment_gateways();
	$qr_success = $gateways[ MONEYSPACE_ID_QRPROM ]->settings['order_status_if_success'] ?? '';
	$qr_success = $qr_success ? preg_replace( '/^wc-/', '', $qr_success ) : 'processing';

	foreach ( array( 'processing', 'completed' ) as $i => $status ) {
		$o = mst_new_order( $status, MONEYSPACE_ID_QRPROM, mst_qr_meta() );
		$r = $run( $o, array( 'check_order' => 'paid' ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'P1' . chr( 97 + $i ), "Revisit on a $status order -> order unchanged", $status === $a->get_status(), mst_describe( $r, $a ) );
	}

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'check_order' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'P2', "Pending order, MoneySpace says paid -> $qr_success", $qr_success === $a->get_status(), mst_describe( $r, $a ) );

	foreach ( array( 'error' => 'timeout', 'http500' => 'HTTP 500', 'invalid' => 'invalid JSON' ) as $mode => $label ) {
		$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
		$r = $run( $o, array( 'check_order' => $mode ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'P3', "Status check fails ($label) -> order stays pending (not failed)", 'pending' === $a->get_status(), mst_describe( $r, $a ) );
	}

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'check_order' => 'declined' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'P4', 'Pending order, MoneySpace says declined -> failed', 'failed' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', 'bacs', mst_qr_meta() );
	$r = $run( $o, array( 'check_order' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'P5', 'Order paid with another method -> unchanged, no API call', 'pending' === $a->get_status() && ! mst_called( $r, MONEYSPACE_API_URL_CHECK ), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'check_order' => 'paid' ), array( 'key' => 'wc_order_wrong' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'P6', 'Wrong order key -> 404, order unchanged', 404 === $r['status'] && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'check_order' => 'paid' ), array( 'key' => $o->get_order_key(), 'ms_nonce' => 'deadbeef00' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'P7', 'Invalid nonce present -> 403, order unchanged', 403 === $r['status'] && 'pending' === $a->get_status(), mst_describe( $r, $a ) );
}

/**
 * GET /ms/check-payment/<id> (polled by the QR page).
 *
 * @return void
 */
function mst_suite_check_payment() {
	echo "\n[QR polling route /ms/check-payment/<id>]\n";

	$run = function ( WC_Order $order, array $get, array $api ) {
		return mst_case(
			array(
				'view' => 'check-payment.php',
				'pid'  => $order->get_id(),
				'get'  => $get,
				'api'  => $api,
			)
		);
	};

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array(), array( 'check_payment' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'K1', 'No order key -> 403, order unchanged', 403 === $r['status'] && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'K2', 'Pending order, MoneySpace says paid -> order marked paid', $a->is_paid(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'completed', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'K3', 'Polling a completed order -> stays completed', 'completed' === $a->get_status(), mst_describe( $r, $a ) );
}

/**
 * QR page templates render with a nonce-protected cancel link.
 *
 * @return void
 */
function mst_suite_templates() {
	echo "\n[QR page templates]\n";

	foreach ( array( 'mns-tpl-qrnone-1.php', 'mns-tpl-qrnone-2.php' ) as $template ) {
		$o   = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
		$r   = mst_case(
			array(
				'template' => $template,
				'view'     => $template,
				'pid'      => $o->get_id(),
			)
		);
		$out = isset( $r['output'] ) ? $r['output'] : '';
		$ok  = empty( $r['fatal'] )
			&& false !== strpos( $out, 'data:image/png;base64' )
			&& preg_match( '#var cancelUrl = "[^"]*ms\\\\?/cancel\\\\?/' . $o->get_id() . '\?[^"]*ms_nonce=[0-9a-f]{10}#', $out )
			&& false !== strpos( $out, $o->get_order_key() );
		mst_check( 'T1', "$template renders QR image and a cancel link with nonce + key", (bool) $ok, mst_describe( $r ) );
	}
}

/**
 * Debug log contents, retention and migration.
 *
 * @return void
 */
function mst_suite_logs() {
	global $wpdb;
	echo "\n[Debug log]\n";

	$table = $wpdb->prefix . 'ms_logs';

	if ( ! function_exists( 'moneyspace_filter_sensitive_data' ) || ! function_exists( 'moneyspace_log_api_result' ) ) {
		mst_check( 'L0', 'Log helpers exist', false );
		return;
	}

	$kept = moneyspace_filter_sensitive_data(
		array(
			'order_id'   => 1,
			'amount'     => '1.00',
			'status'     => 'success',
			'email'      => 'customer@example.com',
			'firstname'  => 'Somchai',
			'phone'      => '0812345678',
			'address'    => '1 Road',
			'cardNumber' => '4111111111111111',
			'secret_key' => 'secret',
			'successUrl' => 'https://shop.example/return?key=wc_order_x',
		)
	);
	ksort( $kept );
	mst_check( 'L1', 'Log filter keeps only order_id, amount, status', array( 'amount', 'order_id', 'status' ) === array_keys( $kept ), 'kept: ' . implode( ', ', array_keys( $kept ) ) );

	moneyspace_log_api_result( 3, 'Smoke test', 123, '1.00', 'success' );
	$row = $wpdb->get_row( "SELECT * FROM `$table` ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB
	$other = $row ? json_decode( $row->m_other, true ) : null;
	$keys  = is_array( $other ) ? array_keys( $other ) : array();
	sort( $keys );
	mst_check( 'L2', 'Gateway log entry holds only order_id, amount, status', array( 'amount', 'order_id', 'status' ) === $keys && 'success' === $row->response, $row ? 'row: ' . $row->response . ' | ' . $row->m_other : 'no row written' );
	if ( $row ) {
		$wpdb->delete( $table, array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB
	}

	$plugin  = \MoneySpace\MoneySpacePayment::plugin_abspath();
	$inserts = array();
	foreach ( array_merge( glob( $plugin . 'payment-gateway/*.php' ), glob( $plugin . 'view/*.php' ) ) as $file ) {
		if ( preg_match( '/->insert\s*\(/', (string) file_get_contents( $file ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$inserts[] = basename( $file );
		}
	}
	mst_check( 'L3', 'Gateways and routes write logs only through moneyspace_log_api_result()', ! $inserts, 'direct inserts in: ' . implode( ', ', $inserts ) );

	if ( class_exists( '\MoneySpace\Mslogs' ) && method_exists( '\MoneySpace\Mslogs', 'delete_expired_rows' ) ) {
		$log = new \MoneySpace\Mslogs();
		$old = $log->insert( 'smoke', 99, 'Smoke test old', gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ), '{}' );
		$new = $log->insert( 'smoke', 99, 'Smoke test new', gmdate( 'Y-m-d H:i:s' ), '{}' );
		\MoneySpace\Mslogs::delete_expired_rows();
		$left = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `$table` WHERE id IN (%d, %d)", $old, $new ) ); // phpcs:ignore WordPress.DB
		mst_check( 'L4', 'Retention removes entries older than 30 days and keeps new ones', array( (string) $new ) === $left, 'left: ' . implode( ',', $left ) );
		$wpdb->delete( $table, array( 'id' => $new ) ); // phpcs:ignore WordPress.DB

		mst_check( 'L5', 'Old log entries were cleared on update (data version ' . \MoneySpace\Mslogs::DATA_VERSION . ')', \MoneySpace\Mslogs::DATA_VERSION === get_option( \MoneySpace\Mslogs::DATA_VERSION_OPTION ) );
		mst_check( 'L6', 'Daily log cleanup is scheduled', (bool) wp_next_scheduled( \MoneySpace\Mslogs::CLEANUP_HOOK ) );
	} else {
		mst_check( 'L4', 'Log retention is implemented', false );
	}
}
