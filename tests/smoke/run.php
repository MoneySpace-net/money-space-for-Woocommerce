<?php
/**
 * MoneySpace smoke tests.
 *
 * Runs the payment routes against fake MoneySpace API responses under HPOS,
 * HPOS with compatibility mode, and legacy (posts) order storage, and restores
 * the store's storage settings afterwards. No real API calls, no real payments.
 *
 * LOCAL SITES ONLY: creates and deletes orders and switches order storage.
 *
 * Usage (inside the WordPress container):
 *   php wp-content/plugins/<plugin>/tests/smoke/run.php
 *       [--modes=hpos,hpos-sync,legacy|current] [--view-dir=/path/to/view] [--verbose]
 *
 * Modes: hpos (HPOS only), hpos-sync (HPOS + compatibility mode), legacy (posts).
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

	$modes = isset( $opts['modes'] ) ? array_filter( explode( ',', $opts['modes'] ) ) : array( 'hpos', 'hpos-sync', 'legacy' );
	$pass  = 0;
	$fail  = 0;

	foreach ( $modes as $mode ) {
		if ( 'hpos' === $mode ) {
			update_option( $enabled_opt, 'yes' );
			update_option( $sync_opt, 'no' );
		} elseif ( 'hpos-sync' === $mode ) {
			update_option( $enabled_opt, 'yes' );
			update_option( $sync_opt, 'yes' );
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
 * Create a test order (a fee line, so stock is never touched).
 *
 * @param string $status Order status without the wc- prefix.
 * @param string $method Payment method ID.
 * @param array  $meta   Order meta.
 * @param string $amount Order total.
 * @return WC_Order
 */
function mst_new_order( $status, $method, array $meta = array(), $amount = '1' ) {
	$order = new WC_Order();
	$fee   = new WC_Order_Item_Fee();
	$fee->set_name( 'MoneySpace smoke test' );
	$fee->set_amount( $amount );
	$fee->set_total( $amount );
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
		// Keys used by releases before 3.2.0, so --view-dir runs see a QR order too.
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
 * Run $fn with an option temporarily changed, then restore it.
 *
 * @param string   $name   Option name.
 * @param callable $mutate Receives the current value (array), returns the new one.
 * @param callable $fn     Code to run.
 * @return mixed What $fn returns.
 */
function mst_with_option( $name, callable $mutate, callable $fn ) {
	$original = get_option( $name, null );
	update_option( $name, $mutate( is_array( $original ) ? $original : array() ) );
	try {
		return $fn();
	} finally {
		if ( null === $original ) {
			delete_option( $name );
		} else {
			update_option( $name, $original );
		}
	}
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
 * @param string $mode     hpos, hpos-sync, legacy or current.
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
				if ( function_exists( 'moneyspace_tmw_recheck_delays' ) ) {
					foreach ( array_keys( moneyspace_tmw_recheck_delays() ) as $i ) {
						wp_clear_scheduled_hook( 'moneyspace_tmw_recheck', array( (int) $id, $i + 1 ) );
					}
				}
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
	mst_suite_cart_block_notice();
	mst_suite_templates();
	mst_suite_webhook();
	mst_suite_tmw();
	mst_suite_installment();
	mst_suite_card_qr_checkout();
	mst_suite_logs();
	mst_suite_housekeeping(); // Last: runs uninstall.php, which drops the log table.
}

/**
 * Order-received page, registered gateways, old file cleanup and uninstall.
 *
 * @return void
 */
function mst_suite_housekeeping() {
	global $wpdb;
	echo "\n[Housekeeping]\n";

	// Order-received page: no MoneySpace call, whatever the payment method.
	$orders = array(
		'bacs'                  => mst_new_order( 'processing', 'bacs' ),
		'card'                  => mst_new_order( 'processing', MONEYSPACE_ID, array( 'MONEYSPACE_PAYMENT_TYPE' => 'Card' ) ),
		'QR with old meta'      => mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, array( 'MNS_PAYMENT_TYPE' => 'Qrnone', 'MNS_transaction_orderid' => 'OLD1', 'MNS_transaction' => 'OLDTX' ) ),
	);
	foreach ( $orders as $label => $o ) {
		$r = mst_case( array( 'call' => 'thankyou_text', 'view' => 'thankyou_text', 'pid' => $o->get_id(), 'api' => array( 'check_order' => 'cancel', 'check_payment' => 'cancel' ) ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'TY1', "Order-received page ($label order) -> no MoneySpace call, order unchanged", empty( $r['calls'] ) && $o->get_status() === $a->get_status() && false !== strpos( (string) $r['output'], 'MST-THANKS' ) && empty( $r['fatal'] ), mst_describe( $r, $a ) );
	}

	// Every gateway class WooCommerce is given exists.
	$missing = array();
	foreach ( apply_filters( 'woocommerce_payment_gateways', array() ) as $gateway ) {
		if ( is_string( $gateway ) && ! class_exists( $gateway ) ) {
			$missing[] = $gateway;
		}
	}
	mst_check( 'W5', 'No gateway class is registered that does not exist', ! $missing, 'missing: ' . implode( ', ', $missing ) );

	// Old files: none of the listed paths is a current file, also on case-insensitive file systems.
	$base    = \MoneySpace\MoneySpacePayment::plugin_abspath();
	$current = array();
	$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		$relative = substr( $file->getPathname(), strlen( $base ) );
		if ( ! preg_match( '#^(\.git|node_modules|tests)/#', $relative ) ) {
			$current[ strtolower( $relative ) ] = true;
		}
	}
	$clash = array_filter(
		moneyspace_obsolete_files(),
		function ( $path ) use ( $current ) {
			return isset( $current[ strtolower( $path ) ] );
		}
	);
	mst_check( 'CL1', 'Old file list (' . count( moneyspace_obsolete_files() ) . ' files) names no current plugin file', ! $clash, 'clash: ' . implode( ', ', $clash ) );

	// Old files left by an FTP copy are deleted once; current files are kept.
	$planted = array( 'router/info.php', 'MNS_Bootstrapper.php', 'includes/libs/vue@2/dist/vue.js' );
	$made    = array();
	foreach ( $planted as $path ) {
		$dir = dirname( $base . $path );
		while ( ! is_dir( $dir ) ) {
			$made[] = $dir;
			$dir    = dirname( $dir );
		}
		wp_mkdir_p( dirname( $base . $path ) );
		file_put_contents( $base . $path, "<?php // old\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}
	$keep = array( 'mns-bootstrapper.php', 'view/info.php', 'router/class-mns-info.php', 'includes/helper.php' );
	delete_option( 'moneyspace_files_cleanup' );
	$r    = mst_case( array( 'call' => 'cleanup_files', 'view' => 'cleanup_files', 'pid' => 0 ) );
	$left = array_filter(
		$planted,
		function ( $path ) use ( $base ) {
			return file_exists( $base . $path );
		}
	);
	$lost = array_filter(
		$keep,
		function ( $path ) use ( $base ) {
			return ! file_exists( $base . $path );
		}
	);
	foreach ( array_reverse( array_unique( $made ) ) as $dir ) {
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	mst_check( 'CL2', 'Old files left by an FTP copy are deleted; current files are kept', ! $left && ! $lost && '3.2.0' === get_option( 'moneyspace_files_cleanup' ) && empty( $r['fatal'] ), 'left: ' . implode( ', ', $left ) . ' lost: ' . implode( ', ', $lost ) . ' ' . mst_describe( $r ) );

	file_put_contents( $base . 'router/info.php', "<?php // old\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	mst_case( array( 'call' => 'cleanup_files', 'view' => 'cleanup_files', 'pid' => 0 ) );
	$again = file_exists( $base . 'router/info.php' );
	wp_delete_file( $base . 'router/info.php' );
	mst_check( 'CL3', 'Cleanup runs once per release (not on every request)', $again, 'file was deleted again' );

	// uninstall.php opened directly (no WordPress): exits quietly.
	$out = shell_exec( 'php ' . escapeshellarg( $base . 'uninstall.php' ) . ' 2>&1' );
	mst_check( 'U1', 'uninstall.php opened directly -> no output, no error', '' === trim( (string) $out ), 'output: ' . $out );

	// Real uninstall: log table and its options removed, settings and credentials kept.
	$secret = get_option( 'moneyspace_secret_key' );
	$table  = $wpdb->prefix . 'ms_logs';
	$r      = mst_case( array( 'call' => 'uninstall', 'view' => 'uninstall', 'pid' => 0 ) );
	$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_delete( 'alloptions', 'options' );
	mst_check(
		'U2',
		'Uninstall -> log table and its options removed, MoneySpace settings and credentials kept',
		! $exists && false === get_option( 'moneyspace_ms_logs_table_ready' ) && $secret === get_option( 'moneyspace_secret_key' ) && false !== get_option( 'woocommerce_' . MONEYSPACE_ID_QRPROM . '_settings' ) && empty( $r['fatal'] ),
		'table exists=' . var_export( $exists, true ) . ' ' . mst_describe( $r )
	);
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
		mst_check( 'S1', "WooCommerce uses the requested storage ($mode)", ( 0 === strpos( $mode, 'hpos' ) ) === $hpos );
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

	// WooCommerce must list the plugin as compatible, not "uncertain" or "incompatible".
	$basename = plugin_basename( \MoneySpace\MoneySpacePayment::plugin_abspath() . 'moneyspace_payment_gateway.php' );
	$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
	foreach ( array( 'custom_order_tables' => 'HPOS', 'cart_checkout_blocks' => 'Cart/Checkout Blocks' ) as $feature => $label ) {
		$lists = $features->get_compatible_plugins_for_feature( $feature, true );
		mst_check( 'W4', "WooCommerce lists the plugin as compatible with $label", in_array( $basename, $lists['compatible'] ?? array(), true ), wp_json_encode( array_map( function ( $list ) use ( $basename ) { return in_array( $basename, $list, true ); }, $lists ) ) );
	}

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
				'view'    => 'cancel.php',
				'pid'     => $order->get_id(),
				'get'     => $get,
				'api'     => $api,
				'session' => true,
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

	// After cancelling: cart page with WooCommerce's notice, not the order-received page.
	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ) ), array( 'check_payment' => 'cancel' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C11', 'Cancelled QR order -> cart page with "Your order was cancelled." notice', 'cancelled' === $a->get_status() && wc_get_cart_url() === $r['redirect'] && mst_has_cancel_notice( $r ), mst_describe( $r, $a ) . ' redirect=' . $r['redirect'] . ' notices=' . wp_json_encode( $r['notices'] ) );

	// Link opened again (or after the status check closed the order): same page, no API call.
	$r = $run( $a, array( 'key' => $a->get_order_key(), 'ms_nonce' => $nonce( $a ) ), array( 'check_payment' => 'unpaid' ) );
	mst_check( 'C12', 'Cancel link on a cancelled QR order -> cart page with notice, no API call', wc_get_cart_url() === $r['redirect'] && mst_has_cancel_notice( $r ) && empty( $r['calls'] ), mst_describe( $r ) . ' redirect=' . $r['redirect'] );

	// "Cancel order" button on the QR page.
	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ), 'by' => 'customer' ), array( 'check_payment' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'C13', 'Cancel button: unpaid QR order -> cancelled, note says customer, cart with notice', 'cancelled' === $a->get_status() && (bool) preg_grep( '/Cancelled by the customer on the QR payment page/', mst_notes( $o->get_id() ) ) && wc_get_cart_url() === $r['redirect'] && mst_has_cancel_notice( $r ), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = $run( $o, array( 'key' => $o->get_order_key(), 'ms_nonce' => $nonce( $o ), 'by' => 'customer' ), array( 'check_payment' => 'error' ) );
	$a = mst_reload( $o->get_id() );
	$failed_notice = false !== strpos( wp_json_encode( $r['notices']['error'] ?? array() ), wp_json_encode( moneyspace_cancel_failed_notice() ) );
	mst_check( 'C14', 'Cancel button, payment status unknown -> order kept, cart with "could not cancel" notice', 'pending' === $a->get_status() && wc_get_cart_url() === $r['redirect'] && $failed_notice, mst_describe( $r, $a ) . ' notices=' . wp_json_encode( $r['notices'] ) );
}

/**
 * Cancel notice on a cart page built with the Cart block.
 *
 * @return void
 */
function mst_suite_cart_block_notice() {
	echo "\n[Cart block notice]\n";

	$o    = mst_new_order( 'cancelled', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r    = mst_case( array( 'call' => 'render_cart_block', 'pid' => $o->get_id(), 'notice' => true ) );
	$out  = (string) ( $r['output'] ?? '' );
	$text = esc_html( moneyspace_order_cancelled_notice() );
	mst_check(
		'CB1',
		'Cart block shows "Your order was cancelled." once, other notices kept in the session',
		1 === substr_count( $out, $text ) && strpos( $out, $text ) < strpos( $out, 'wp-block-woocommerce-cart' ) && ! mst_has_cancel_notice( $r ) && false !== strpos( wp_json_encode( $r['notices'] ), 'Other plugin notice' ) && empty( $r['fatal'] ),
		mst_describe( $r ) . ' notices=' . wp_json_encode( $r['notices'] )
	);

	$r = mst_case( array( 'call' => 'render_cart_block', 'pid' => $o->get_id(), 'failed' => true ) );
	mst_check( 'CB3', 'Cart block shows the "could not cancel" notice', false !== strpos( (string) ( $r['output'] ?? '' ), esc_html( moneyspace_cancel_failed_notice() ) ) && empty( $r['fatal'] ), mst_describe( $r ) );

	$r = mst_case( array( 'call' => 'render_cart_block', 'pid' => $o->get_id() ) );
	mst_check( 'CB2', 'Cart block without the notice -> unchanged', false === strpos( (string) ( $r['output'] ?? '' ), $text ) && empty( $r['fatal'] ), mst_describe( $r ) );
}

/**
 * Whether a case added WooCommerce's "Your order was cancelled." notice.
 *
 * @param array $r Case result.
 * @return bool
 */
function mst_has_cancel_notice( array $r ) {
	foreach ( (array) ( $r['notices']['notice'] ?? array() ) as $notice ) {
		if ( false !== strpos( wp_json_encode( $notice ), wp_json_encode( __( 'Your order was cancelled.', 'woocommerce' ) ) ) ) {
			return true;
		}
	}
	return false;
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
				'view'    => 'check-payment.php',
				'pid'     => $order->get_id(),
				'get'     => $get,
				'api'     => $api,
				'session' => true,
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

	// Success status "processing", so a completed order moved back would show.
	$o = mst_new_order( 'completed', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r = mst_with_option(
		'woocommerce_' . MONEYSPACE_ID_QRPROM . '_settings',
		function ( $settings ) {
			$settings['order_status_if_success'] = 'wc-processing';
			return $settings;
		},
		function () use ( $run, $o ) {
			return $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'paid' ) );
		}
	);
	$a = mst_reload( $o->get_id() );
	mst_check( 'K3', 'Polling a completed order (success status = processing) -> stays completed', 'completed' === $a->get_status(), mst_describe( $r, $a ) );

	// Cancelled on the MoneySpace side: reported to the page, which goes to the cancel route.
	$o    = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	$r    = $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'cancel' ) );
	$a    = mst_reload( $o->get_id() );
	$json = json_decode( (string) ( $r['output'] ?? '' ), true );
	mst_check( 'K4', 'MoneySpace says Cancel -> status "Cancel" returned to the page', 'Cancel' === ( $json['status'] ?? null ) && 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	// Order no longer needs payment (e.g. cancelled by WooCommerce): no API call, page sent on.
	foreach ( array( 'cancelled', 'processing' ) as $status ) {
		$o    = mst_new_order( $status, MONEYSPACE_ID_QRPROM, mst_qr_meta() );
		$r    = $run( $o, array( 'key' => $o->get_order_key() ), array( 'check_payment' => 'paid' ) );
		$a    = mst_reload( $o->get_id() );
		$json = json_decode( (string) ( $r['output'] ?? '' ), true );
		$want = 'cancelled' === $status ? wc_get_cart_url() : $o->get_checkout_order_received_url();
		$page = 'cancelled' === $status ? 'cart page with notice' : 'order page';
		mst_check( 'K5', "Polling a $status order -> no API call, page sent to the $page", empty( $r['calls'] ) && $want === ( $json['redirect_url'] ?? null ) && $status === $a->get_status() && ( 'cancelled' !== $status || mst_has_cancel_notice( $r ) ), mst_describe( $r, $a ) . ' json=' . wp_json_encode( $json ) );
	}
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
			&& false !== strpos( $out, $o->get_order_key() )
			&& false !== strpos( $out, 'id="moneyspace_qr_cancel"' )
			&& preg_match( '#var customerCancelUrl = "[^"]*ms_nonce=[0-9a-f]{10}[^"]*by=customer#', $out );
		mst_check( 'T1', "$template renders QR image, cancel links with nonce + key, and a Cancel order button", (bool) $ok, mst_describe( $r ) );

		// Save the page script for tests/smoke/qr-page.test.js (run by run.sh on the host).
		if ( preg_match( '#(var autoCheckIntervalMs.*?)</script>#s', $out, $m ) ) {
			wp_mkdir_p( __DIR__ . '/.out' );
			file_put_contents( __DIR__ . '/.out/qr-page.js', $m[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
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

/**
 * POST /ms/webhook (signed callback from MoneySpace).
 *
 * @return void
 */
function mst_suite_webhook() {
	echo "\n[Webhook /ms/webhook]\n";

	$key = (string) moneyspace_get_secret_key();
	if ( '' === $key ) {
		mst_check( 'WH0', 'MoneySpace Secret Key is configured (needed for these checks)', false );
		return;
	}

	$sign = function ( WC_Order $order, $status, $signing_key ) {
		$fields = array(
			'transectionID' => 'MSTWH' . wp_rand( 1000, 9999 ),
			'orderid'       => $order->get_id() . 'MS' . gmdate( 'YmdHis' ),
			'amount'        => '1.00',
			'status'        => $status,
		);
		$fields['hash'] = hash_hmac( 'sha256', $fields['transectionID'] . $fields['amount'] . $fields['status'] . $fields['orderid'], $signing_key );
		return $fields;
	};
	$run = function ( array $post ) {
		return mst_case(
			array(
				'view' => 'webhook.php',
				'pid'  => 0,
				'post' => $post,
			)
		);
	};
	$card_meta = array(
		'MONEYSPACE_PAYMENT_TYPE' => 'Card',
		'MNS_PAYMENT_TYPE'        => 'Card',
	);

	$gateways = WC_Payment_Gateways::instance()->payment_gateways();
	$success  = $gateways[ MONEYSPACE_ID ]->settings['order_status_if_success'] ?? '';
	$success  = $success ? preg_replace( '/^wc-/', '', $success ) : 'processing';
	$card_opt = 'woocommerce_' . MONEYSPACE_ID . '_settings';

	$o = mst_new_order( 'pending', MONEYSPACE_ID, $card_meta );
	$r = $run( $sign( $o, 'paysuccess', $key ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'WH1', "Signed paysuccess on a pending card order -> $success", $success === $a->get_status(), mst_describe( $r, $a ) );

	$o    = mst_new_order( 'pending', MONEYSPACE_ID, $card_meta );
	$post = $sign( $o, 'paysuccess', $key );
	$post['hash'] = strrev( $post['hash'] );
	$r = $run( $post );
	$a = mst_reload( $o->get_id() );
	mst_check( 'WH2', 'Wrong signature -> order unchanged', 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	// New installs: the Card gateway settings no longer hold a secret key.
	$o = mst_new_order( 'pending', MONEYSPACE_ID, $card_meta );
	$r = mst_with_option(
		$card_opt,
		function ( $settings ) {
			unset( $settings['secret_id'], $settings['secret_key'] );
			return $settings;
		},
		function () use ( $run, $sign, $o, $key ) {
			return $run( $sign( $o, 'paysuccess', $key ) );
		}
	);
	$a = mst_reload( $o->get_id() );
	mst_check( 'WH3', 'No key in Card settings (new install) -> verified with the shared key', $success === $a->get_status(), mst_describe( $r, $a ) );

	// Key changed on the shared tab while an old one is left in the Card settings.
	$o_new = mst_new_order( 'pending', MONEYSPACE_ID, $card_meta );
	$o_old = mst_new_order( 'pending', MONEYSPACE_ID, $card_meta );
	list( $r_new, $r_old ) = mst_with_option(
		$card_opt,
		function ( $settings ) {
			$settings['secret_key'] = 'old-key-left-in-card-settings';
			return $settings;
		},
		function () use ( $run, $sign, $o_new, $o_old, $key ) {
			return array(
				$run( $sign( $o_new, 'paysuccess', $key ) ),
				$run( $sign( $o_old, 'paysuccess', 'old-key-left-in-card-settings' ) ),
			);
		}
	);
	$a_new = mst_reload( $o_new->get_id() );
	$a_old = mst_reload( $o_old->get_id() );
	mst_check( 'WH4', 'Old key left in Card settings -> shared key accepted, old key rejected', $success === $a_new->get_status() && 'pending' === $a_old->get_status(), 'shared: ' . mst_describe( $r_new, $a_new ) . ' | old: ' . mst_describe( $r_old, $a_old ) );

	$o = mst_new_order( 'processing', MONEYSPACE_ID, $card_meta );
	$r = $run( $sign( $o, 'fail', $key ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'WH5', 'Signed failure on a paid order -> order unchanged', 'processing' === $a->get_status(), mst_describe( $r, $a ) );

	$o = mst_new_order( 'pending', MONEYSPACE_ID, $card_meta );
	$r = $run( $sign( $o, 'fail', $key ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'WH6', 'Signed failure on a pending order -> failed', 'failed' === $a->get_status(), mst_describe( $r, $a ) );
}

/**
 * TrueMoney Wallet: order meta, status inquiry and void.
 *
 * @return void
 */
function mst_suite_tmw() {
	echo "\n[TrueMoney Wallet]\n";

	$inquiry = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_INQUIRY );
	$void    = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_VOID );
	$tmw     = function ( $status, array $meta = array() ) {
		return mst_new_order( $status, MONEYSPACE_ID_TMW, array_merge( array( 'MONEYSPACE_TRANSACTION_ORDERID' => 'MSTTMW' . wp_rand( 1000, 9999 ) ), $meta ) );
	};
	$call    = function ( $what, WC_Order $order, array $extra = array() ) {
		return mst_case(
			array_merge(
				array(
					'call' => $what,
					'view' => $what,
					'pid'  => $order->get_id(),
				),
				$extra
			)
		);
	};

	// Checkout stores what the OTP page and the return route read back later.
	$o = mst_new_order( 'pending', MONEYSPACE_ID_TMW );
	$r = $call( 'tmw_process_payment', $o, array( 'post' => array( 'moneyspace_tmw_phone' => '0812345678' ) ) );
	$a = mst_reload( $o->get_id() );
	mst_check(
		'TM1',
		'Checkout saves payment type and phone readable through the order API',
		'success' === ( $r['return'] ?? null ) && 'Tmw' === $a->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ) && '0812345678' === $a->get_meta( 'MONEYSPACE_TMW_PHONE' ),
		mst_describe( $r, $a ) . ' result=' . ( $r['return'] ?? '-' ) . ' type=' . var_export( $a->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ), true ) . ' phone=' . var_export( $a->get_meta( 'MONEYSPACE_TMW_PHONE' ), true )
	);

	// A later save of the order (stock hold, admin edit, sync) must not drop them.
	$a->add_order_note( 'Smoke test: unrelated update.' );
	$a->set_customer_note( 'Smoke test' );
	$a->save();
	$b = mst_reload( $o->get_id() );
	mst_check( 'TM2', 'Payment data survives a later save of the order', 'Tmw' === $b->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ) && '0812345678' === $b->get_meta( 'MONEYSPACE_TMW_PHONE' ), 'type=' . var_export( $b->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ), true ) . ' phone=' . var_export( $b->get_meta( 'MONEYSPACE_TMW_PHONE' ), true ) );

	$o = $tmw( 'pending' );
	$r = $call( 'tmw_resolve', $o, array( 'api' => array( 'tmw_inquiry' => 'paid' ) ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM3', 'Pending order, inquiry says paid -> paid, status saved', 'success' === ( $r['return'] ?? null ) && $a->is_paid() && 'PAY_SUCCESS' === $a->get_meta( 'MONEYSPACE_PAYMENT_STATUS' ) && mst_called( $r, $inquiry ), mst_describe( $r, $a ) );

	$o = $tmw( 'pending' );
	$r = $call( 'tmw_resolve', $o, array( 'api' => array( 'tmw_inquiry' => 'empty' ) ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM4', 'Pending order, empty inquiry response -> stays pending', 'pending' === $a->get_status(), mst_describe( $r, $a ) );

	foreach ( array( 'completed', 'processing' ) as $i => $status ) {
		$o = $tmw( $status );
		$r = $call( 'tmw_resolve', $o, array( 'api' => array( 'tmw_inquiry' => 'empty' ) ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'TM5' . chr( 97 + $i ), "Re-check on a $status order -> unchanged, no inquiry", $status === $a->get_status() && 'success' === ( $r['return'] ?? null ) && ! mst_called( $r, $inquiry ), mst_describe( $r, $a ) );
	}

	$o = $tmw( 'pending' );
	$r = $call( 'cancel_order', $o, array( 'api' => array( 'tmw_inquiry' => 'unpaid' ) ) );
	mst_check( 'TM6', 'Cancelling an unpaid TMW order (inquiry: unpaid) voids it at MoneySpace', mst_called( $r, $void ), mst_describe( $r ) );

	$o = $tmw( 'processing', array( 'MONEYSPACE_PAYMENT_STATUS' => 'PAY_SUCCESS' ) );
	$r = $call( 'cancel_order', $o );
	mst_check( 'TM7', 'Cancelling a paid TMW order does not void it', ! mst_called( $r, $void ), mst_describe( $r ) );

	mst_suite_tmw_otp( $tmw );
}

/**
 * TrueMoney Wallet OTP page and its AJAX actions.
 *
 * @param callable $tmw Creates a TMW test order.
 * @return void
 */
function mst_suite_tmw_otp( callable $tmw ) {
	echo "\n[TrueMoney Wallet OTP step]\n";

	$otp_order = function ( $status = 'pending' ) use ( $tmw ) {
		return $tmw(
			$status,
			array(
				'MONEYSPACE_PAYMENT_TYPE'  => 'Tmw',
				'MONEYSPACE_TMW_PHONE'     => '0812345678',
				'MONEYSPACE_TMW_OTP_TOKEN' => 'mst-otp-token',
			)
		);
	};
	$ajax = function ( $action, WC_Order $order, array $api, array $post = array() ) {
		$r    = mst_case(
			array(
				'call' => $action,
				'view' => $action,
				'pid'  => $order->get_id(),
				'api'  => $api,
				'post' => array_merge(
					array(
						'nonce'     => '__NONCE__:moneyspace_tmw_otp',
						'order_id'  => $order->get_id(),
						'order_key' => $order->get_order_key(),
					),
					$post
				),
			)
		);
		$json = json_decode( trim( (string) ( $r['output'] ?? '' ) ), true );
		return array( $r, is_array( $json ) ? $json : array() );
	};
	$show = function ( array $json ) {
		return 'json=' . wp_json_encode( $json );
	};

	// Receipt page: masked phone, time of the OTP, hidden restart link.
	$o   = $tmw( 'pending', array( 'MONEYSPACE_PAYMENT_TYPE' => 'Tmw', 'MONEYSPACE_TMW_PHONE' => '0812345678' ) );
	$r   = mst_case( array( 'call' => 'tmw_receipt', 'view' => 'tmw_receipt', 'pid' => $o->get_id(), 'api' => array( 'tmw_inquiry' => 'unpaid' ) ) );
	$out = (string) ( $r['output'] ?? '' );
	$a   = mst_reload( $o->get_id() );
	mst_check(
		'TM8',
		'OTP page shows the masked phone (081-xxx-5678), a place for the OTP time (device clock) and a hidden restart link',
		false !== strpos( $out, '081-xxx-5678' ) && false === strpos( $out, '0812345678' ) && false !== strpos( $out, 'id="moneyspace_tmw_otp_sent_at"' ) && false !== strpos( $out, 'markSent(sentAtMs)' ) && false !== strpos( $out, 'id="moneyspace_tmw_otp_restart"' ) && empty( $r['fatal'] ),
		mst_describe( $r )
	);
	mst_check( 'TM8b', 'OTP page has a "Cancel order" button and checks the order status', false !== strpos( $out, 'id="moneyspace_tmw_otp_cancel"' ) && false !== strpos( $out, "post('moneyspace_tmw_order_status'" ) && false !== strpos( $out, "post('moneyspace_tmw_cancel'" ), mst_describe( $r ) );
	mst_check( 'TM8c', 'OTP page: Cancel order is disabled while an OTP is being confirmed or resent', false !== strpos( $out, 'cancelBtn.disabled = state.busy;' ) && false !== strpos( $out, 'if (state.busy || !window.confirm(text.cancelConfirm))' ), mst_describe( $r ) );
	mst_check( 'TM9', 'OTP token from do-payment is saved through the order API', 'mst-otp-token' === $a->get_meta( 'MONEYSPACE_TMW_OTP_TOKEN' ), 'token=' . var_export( $a->get_meta( 'MONEYSPACE_TMW_OTP_TOKEN' ), true ) );

	foreach ( array( 'wrong' => 'wrong OTP', 'limit' => 'second try on a rejected OTP' ) as $mode => $label ) {
		list( $r, $json ) = $ajax( 'tmw_submit_otp', $otp_order(), array( 'tmw_submit' => $mode ), array( 'otp' => '123456' ) );
		mst_check( 'TM10', "Submit: $label -> customer is told to resend", false === ( $json['success'] ?? null ) && 'resend_required' === ( $json['data']['code'] ?? '' ), $show( $json ) );
	}

	list( $r, $json ) = $ajax( 'tmw_submit_otp', $otp_order(), array( 'tmw_submit' => 'expired' ), array( 'otp' => '123456' ) );
	mst_check( 'TM11', 'Submit: expired OTP -> customer is told to start again', 'restart' === ( $json['data']['code'] ?? '' ), $show( $json ) );

	foreach ( array( 'ok' => 'accepted', 'submitted' => 'already submitted in another tab' ) as $mode => $label ) {
		$o = $otp_order();
		list( $r, $json ) = $ajax( 'tmw_submit_otp', $o, array( 'tmw_submit' => $mode, 'tmw_inquiry' => 'paid' ), array( 'otp' => '123456' ) );
		$a = mst_reload( $o->get_id() );
		mst_check( 'TM12', "Submit: $label, inquiry says paid -> redirect, order paid", true === ( $json['success'] ?? null ) && ! empty( $json['data']['redirect'] ) && $a->is_paid(), $show( $json ) . ' ' . mst_describe( $r, $a ) );
	}

	list( $r, $json ) = $ajax( 'tmw_resend_otp', $otp_order(), array( 'tmw_resend' => 'ok' ) );
	mst_check( 'TM13', 'Resend: sent -> success', true === ( $json['success'] ?? null ), $show( $json ) );

	list( $r, $json ) = $ajax( 'tmw_resend_otp', $otp_order(), array( 'tmw_resend' => 'wait' ) );
	mst_check( 'TM14', 'Resend: too soon -> wait with the seconds from MoneySpace', 'wait' === ( $json['data']['code'] ?? '' ) && 48 === ( $json['data']['seconds'] ?? 0 ), $show( $json ) );

	foreach ( array( 'limit' => 'resend limit reached', 'expired' => 'resend time expired' ) as $mode => $label ) {
		list( $r, $json ) = $ajax( 'tmw_resend_otp', $otp_order(), array( 'tmw_resend' => $mode ) );
		mst_check( 'TM15', "Resend: $label -> customer is told to start again", 'restart' === ( $json['data']['code'] ?? '' ), $show( $json ) );
	}

	$o = $otp_order();
	list( $r, $json ) = $ajax( 'tmw_submit_otp', $o, array( 'tmw_submit' => 'ok' ), array( 'otp' => '123456', 'order_key' => 'wc_order_wrong' ) );
	mst_check( 'TM16', 'Submit with a wrong order key -> rejected, no API call', false === ( $json['success'] ?? null ) && ! mst_called( $r, moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_SUBMIT_OTP ) ), $show( $json ) );

	mst_suite_tmw_session( $tmw );
}

/**
 * TrueMoney Wallet: reloading the payment page reuses the OTP session.
 *
 * @param callable $tmw Creates a TMW test order.
 * @return void
 */
function mst_suite_tmw_session( callable $tmw ) {
	echo "\n[TrueMoney Wallet OTP session]\n";

	$create = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_CREATE );
	$do_pay = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_DO_PAYMENT );
	$void   = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_VOID );
	$page   = function ( WC_Order $order, array $get = array(), array $api = array( 'tmw_inquiry' => 'unpaid' ) ) {
		return mst_case(
			array(
				'call' => 'tmw_receipt',
				'view' => 'tmw_receipt',
				'pid'  => $order->get_id(),
				'get'  => $get,
				'api'  => $api,
			)
		);
	};
	$state  = function ( WC_Order $order ) {
		$a = mst_reload( $order->get_id() );
		return array(
			'token'    => (string) $a->get_meta( 'MONEYSPACE_TMW_OTP_TOKEN' ),
			'sent_at'  => (int) $a->get_meta( 'MONEYSPACE_TMW_OTP_SENT_AT' ),
			'ms_order' => (string) $a->get_meta( 'MONEYSPACE_TRANSACTION_ORDERID' ),
		);
	};
	$calls  = function ( array $r ) {
		return 'api=' . ( $r['calls'] ? implode( ',', array_map( 'basename', $r['calls'] ) ) : 'none' );
	};
	$fresh  = function () use ( $tmw ) {
		return $tmw( 'pending', array( 'MONEYSPACE_PAYMENT_TYPE' => 'Tmw', 'MONEYSPACE_TMW_PHONE' => '0812345678' ) );
	};

	$o  = $fresh();
	$r1 = $page( $o );
	$s1 = $state( $o );
	mst_check( 'TM17', 'First load -> new transaction, OTP sent, send time saved', mst_called( $r1, $create ) && mst_called( $r1, $do_pay ) && '' !== $s1['token'] && $s1['sent_at'] > 0, $calls( $r1 ) );

	$r2 = $page( $o );
	$s2 = $state( $o );
	mst_check( 'TM18', 'Reload within 14 minutes -> same session, no API call, same send time', ! $r2['calls'] && $s1 === $s2 && false !== strpos( (string) $r2['output'], 'moneyspace_tmw_otp_input' ), $calls( $r2 ) );

	$r3 = $page( $o, array( 'ms_tmw_restart' => '1', 'ms_tmw_nonce' => 'deadbeef00' ) );
	mst_check( 'TM19', 'Restart link with an invalid nonce -> session kept, no API call', ! $r3['calls'] && $s1 === $state( $o ), $calls( $r3 ) );

	$restart = array( 'ms_tmw_restart' => '1', 'ms_tmw_nonce' => '__NONCE__:moneyspace_tmw_restart_' . $o->get_id() . '_' . $s1['ms_order'] );
	$a       = mst_reload( $o->get_id() );
	$a->update_meta_data( 'MONEYSPACE_TRANSACTION_ORDERID', 'MSTOLD' . wp_rand( 1000, 9999 ) ); // Distinct from the next one.
	$a->save();
	$restart['ms_tmw_nonce'] = '__NONCE__:moneyspace_tmw_restart_' . $o->get_id() . '_' . $a->get_meta( 'MONEYSPACE_TRANSACTION_ORDERID' );
	$before = $state( $o );
	$r4     = $page( $o, $restart );
	$s4     = $state( $o );
	mst_check( 'TM20', '"Start payment again" -> old transaction voided, new session', mst_called( $r4, $void ) && mst_called( $r4, $create ) && $s4['ms_order'] !== $before['ms_order'], $calls( $r4 ) );

	$r5 = $page( $o, $restart );
	mst_check( 'TM21', 'Reloading the used restart link -> no new session', ! $r5['calls'] && $s4 === $state( $o ), $calls( $r5 ) );

	$a = mst_reload( $o->get_id() );
	$a->update_meta_data( 'MONEYSPACE_TMW_OTP_SENT_AT', time() - 20 * MINUTE_IN_SECONDS );
	$a->save();
	$before = $state( $o );
	$r6     = $page( $o );
	$s6     = $state( $o );
	mst_check( 'TM22', 'Reload after the OTP expired -> old transaction voided, new session', mst_called( $r6, $void ) && mst_called( $r6, $create ) && $s6['sent_at'] > $before['sent_at'], $calls( $r6 ) );

	$a = mst_reload( $o->get_id() );
	$a->update_meta_data( 'MONEYSPACE_TMW_OTP_SENT_AT', time() - 100 );
	$a->save();
	$r7 = mst_case(
		array(
			'call' => 'tmw_resend_otp',
			'view' => 'tmw_resend_otp',
			'pid'  => $o->get_id(),
			'api'  => array( 'tmw_resend' => 'ok' ),
			'post' => array( 'nonce' => '__NONCE__:moneyspace_tmw_otp', 'order_id' => $o->get_id(), 'order_key' => $o->get_order_key() ),
		)
	);
	$s7 = $state( $o );
	mst_check( 'TM23', 'Resend -> send time updated, so a reload shows the new time', $s7['sent_at'] >= time() - 5, 'sent_at=' . $s7['sent_at'] . ' now=' . time() );

	$r8 = mst_case(
		array(
			'call' => 'tmw_submit_otp',
			'view' => 'tmw_submit_otp',
			'pid'  => $o->get_id(),
			'api'  => array( 'tmw_submit' => 'expired' ),
			'post' => array( 'nonce' => '__NONCE__:moneyspace_tmw_otp', 'order_id' => $o->get_id(), 'order_key' => $o->get_order_key(), 'otp' => '123456' ),
		)
	);
	mst_check( 'TM24', 'MoneySpace says the OTP expired -> token forgotten, next load starts over', '' === $state( $o )['token'], 'token=' . $state( $o )['token'] );

	$o = $fresh();
	$page( $o );
	mst_case( array( 'call' => 'tmw_process_payment', 'view' => 'tmw_process_payment', 'pid' => $o->get_id(), 'post' => array( 'moneyspace_tmw_phone' => '0899999999' ) ) );
	$s9 = $state( $o );
	mst_check( 'TM25', 'Checking out again (e.g. another phone) -> old OTP session dropped', '' === $s9['token'] && 0 === $s9['sent_at'], wp_json_encode( $s9 ) );

	// A new session must never start while the previous attempt may have been paid.
	$expired = function () use ( $fresh, $page ) {
		$o = $fresh();
		$page( $o );
		$a = mst_reload( $o->get_id() );
		$a->update_meta_data( 'MONEYSPACE_TMW_OTP_SENT_AT', time() - 20 * MINUTE_IN_SECONDS );
		$a->save();
		return $o;
	};
	$o  = $expired();
	$r  = $page( $o, array(), array( 'tmw_inquiry' => 'paid' ) );
	$a  = mst_reload( $o->get_id() );
	mst_check( 'TM26', 'Expired session that MoneySpace reports paid -> order marked paid, no void, no new session', $a->is_paid() && ! mst_called( $r, $void ) && ! mst_called( $r, $create ) && false !== strpos( (string) $r['output'], 'already been paid' ), $calls( $r ) . ' order=' . $a->get_status() );

	$o  = $expired();
	$r  = $page( $o, array(), array( 'tmw_inquiry' => 'error' ) );
	$a  = mst_reload( $o->get_id() );
	mst_check( 'TM27', 'Expired session, payment status unknown -> no void, no new session, order unchanged', 'pending' === $a->get_status() && ! mst_called( $r, $void ) && ! mst_called( $r, $create ), $calls( $r ) );

	mst_suite_tmw_pending( $tmw );
}

/**
 * TrueMoney Wallet: payments MoneySpace has not finished, cancellation and void.
 *
 * @param callable $tmw Creates a TMW test order.
 * @return void
 */
function mst_suite_tmw_pending( callable $tmw ) {
	echo "\n[TrueMoney Wallet pending payments and cancellation]\n";

	$void    = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_VOID );
	$inquiry = moneyspace_api_v2_url( MONEYSPACE_API_V2_PATH_INQUIRY );
	$call    = function ( $what, WC_Order $order, array $api = array(), array $extra = array() ) {
		return mst_case( array_merge( array( 'call' => $what, 'view' => $what, 'pid' => $order->get_id(), 'api' => $api ), $extra ) );
	};
	$notes   = function ( WC_Order $order, $pattern ) {
		return (bool) preg_grep( $pattern, mst_notes( $order->get_id() ) );
	};

	$o = $tmw( 'pending' );
	$r = $call( 'cancel_order', $o, array( 'tmw_inquiry' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM28', 'Cancelling an order MoneySpace reports paid -> not voided, merchant note added', ! mst_called( $r, $void ) && $notes( $o, '/reports this TrueMoney Wallet payment as paid/' ) && 'PAY_SUCCESS' === $a->get_meta( 'MONEYSPACE_PAYMENT_STATUS' ), mst_describe( $r, $a ) );

	$o = $tmw( 'pending' );
	$r = $call( 'cancel_order', $o, array( 'tmw_inquiry' => 'error' ) );
	mst_check( 'TM29', 'Cancelling when the payment status is unknown -> not voided, merchant note added', ! mst_called( $r, $void ) && $notes( $o, '/was not voided because its payment status could not be confirmed/' ), mst_describe( $r ) );

	foreach ( array( 'paid' => array( false, 'paid -> marked paid, not cancelled' ), 'unpaid' => array( true, 'unpaid -> cancelled' ), 'error' => array( false, 'unknown -> kept for the next run' ) ) as $mode => $expect ) {
		$o = $tmw( 'pending' );
		$r = $call( 'cancel_unpaid_filter', $o, array( 'tmw_inquiry' => $mode ) );
		$a = mst_reload( $o->get_id() );
		$ok = $expect[0] === ( $r['return'] ?? null ) && ( 'paid' !== $mode || $a->is_paid() );
		mst_check( 'TM30', 'Auto-cancel of an unpaid order, MoneySpace says ' . $expect[1], $ok, 'cancel=' . var_export( $r['return'] ?? null, true ) . ' ' . mst_describe( $r, $a ) );
	}

	$o = mst_new_order( 'pending', MONEYSPACE_ID_TMW );
	$r = $call( 'cancel_unpaid_filter', $o, array( 'tmw_inquiry' => 'paid' ) );
	mst_check( 'TM31', 'Auto-cancel of a TMW order that never reached the OTP step -> cancelled, no API call', true === ( $r['return'] ?? null ) && ! mst_called( $r, $inquiry ), mst_describe( $r ) );

	$o = $tmw( 'pending', array( 'MONEYSPACE_PAYMENT_TYPE' => 'Tmw', 'MONEYSPACE_TMW_OTP_TOKEN' => 'mst-otp-token', 'MONEYSPACE_TMW_OTP_SENT_AT' => time() ) );
	$r = $call(
		'tmw_submit_otp',
		$o,
		array( 'tmw_submit' => 'ok', 'tmw_inquiry' => 'unpaid' ),
		array( 'post' => array( 'nonce' => '__NONCE__:moneyspace_tmw_otp', 'order_id' => $o->get_id(), 'order_key' => $o->get_order_key(), 'otp' => '123456' ) )
	);
	mst_check( 'TM32', 'OTP accepted but MoneySpace still pending -> re-check scheduled', (bool) wp_next_scheduled( 'moneyspace_tmw_recheck', array( $o->get_id(), 1 ) ), mst_describe( $r ) );

	$r = $call( 'tmw_recheck', $o, array( 'tmw_inquiry' => 'paid' ), array( 'attempt' => 1 ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM33', 'Re-check: MoneySpace now says paid -> order paid, no further check', $a->is_paid() && ! wp_next_scheduled( 'moneyspace_tmw_recheck', array( $o->get_id(), 2 ) ), mst_describe( $r, $a ) );

	$last = count( moneyspace_tmw_recheck_delays() );
	$o    = $tmw( 'pending' );
	$call( 'tmw_recheck', $o, array( 'tmw_inquiry' => 'unpaid' ), array( 'attempt' => 1 ) );
	$next = (bool) wp_next_scheduled( 'moneyspace_tmw_recheck', array( $o->get_id(), 2 ) );
	$call( 'tmw_recheck', $o, array( 'tmw_inquiry' => 'unpaid' ), array( 'attempt' => $last ) );
	$stop = ! wp_next_scheduled( 'moneyspace_tmw_recheck', array( $o->get_id(), $last + 1 ) );
	mst_check( 'TM34', "Re-check: still pending -> next check scheduled; stops after attempt $last", $next && $stop, 'next=' . var_export( $next, true ) . ' stop=' . var_export( $stop, true ) );

	// Order cancelled while the customer is still on the OTP page, and the void
	// was skipped (status unknown), so the OTP token is still there.
	$otp_post = function ( $action, WC_Order $order, array $post = array(), array $api = array() ) {
		$r    = mst_case(
			array(
				'call' => $action,
				'view' => $action,
				'pid'  => $order->get_id(),
				'api'  => array_merge( array( 'tmw_submit' => 'ok', 'tmw_resend' => 'ok', 'tmw_inquiry' => 'paid' ), $api ),
				'post' => array_merge(
					array(
						'nonce'     => '__NONCE__:moneyspace_tmw_otp',
						'order_id'  => $order->get_id(),
						'order_key' => $order->get_order_key(),
					),
					$post
				),
			)
		);
		$json = json_decode( trim( (string) ( $r['output'] ?? '' ) ), true );
		return array( $r, is_array( $json ) ? $json : array() );
	};
	$o = $tmw( 'pending', array( 'MONEYSPACE_TMW_OTP_TOKEN' => 'mst-otp-token' ) );
	$call( 'cancel_order', $o, array( 'tmw_inquiry' => 'error' ) );
	$token = mst_reload( $o->get_id() )->get_meta( 'MONEYSPACE_TMW_OTP_TOKEN' );
	foreach ( array( 'tmw_submit_otp' => array( 'TM35', 'Submit OTP', array( 'otp' => '123456' ) ), 'tmw_resend_otp' => array( 'TM36', 'Resend OTP', array() ) ) as $action => $c ) {
		list( $r, $json ) = $otp_post( $action, $o, $c[2] );
		$a                = mst_reload( $o->get_id() );
		mst_check(
			$c[0],
			"{$c[1]} on an order cancelled meanwhile -> no MoneySpace call, sent to the cart with the notice",
			'mst-otp-token' === $token && empty( $r['calls'] ) && 'closed' === ( $json['data']['code'] ?? '' ) && wc_get_cart_url() === ( $json['data']['redirect'] ?? '' ) && mst_has_cancel_notice( $r ) && 'cancelled' === $a->get_status(),
			'token=' . var_export( $token, true ) . ' json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r, $a )
		);
	}

	$o = $tmw( 'processing', array( 'MONEYSPACE_TMW_OTP_TOKEN' => 'mst-otp-token' ) );
	list( $r, $json ) = $otp_post( 'tmw_submit_otp', $o, array( 'otp' => '123456' ) );
	mst_check( 'TM37', 'Submit OTP on an order already paid -> no MoneySpace call, sent to the order page', empty( $r['calls'] ) && true === ( $json['success'] ?? null ) && $o->get_checkout_order_received_url() === ( $json['data']['redirect'] ?? '' ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r ) );

	// OTP page status check: reads the order only.
	$tmw_order = function ( $status = 'pending' ) use ( $tmw ) {
		return $tmw( $status, array( 'MONEYSPACE_TMW_OTP_TOKEN' => 'mst-otp-token' ) );
	};
	$o = $tmw_order();
	list( $r, $json ) = $otp_post( 'tmw_order_status', $o );
	mst_check( 'TM38', 'Status check on a pending order -> stays on the page, no MoneySpace call', empty( $r['calls'] ) && true === ( $json['success'] ?? null ) && empty( $json['data']['redirect'] ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r ) );

	$o = $tmw_order( 'processing' );
	list( $r, $json ) = $otp_post( 'tmw_order_status', $o );
	$ok_paid = $o->get_checkout_order_received_url() === ( $json['data']['redirect'] ?? '' );
	$o = $tmw_order();
	$call( 'cancel_order', $o, array( 'tmw_inquiry' => 'unpaid' ) );
	list( $r, $json ) = $otp_post( 'tmw_order_status', $o );
	mst_check( 'TM39', 'Status check: paid order -> order page; cancelled order -> cart with notice; no MoneySpace call', $ok_paid && wc_get_cart_url() === ( $json['data']['redirect'] ?? '' ) && mst_has_cancel_notice( $r ) && empty( $r['calls'] ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r ) );

	// "Cancel order" on the OTP page.
	$o = $tmw_order();
	list( $r, $json ) = $otp_post( 'tmw_cancel', $o, array(), array( 'tmw_inquiry' => 'unpaid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM40', 'Cancel: MoneySpace says unpaid -> order cancelled and voided, cart with notice, note says customer', 'cancelled' === $a->get_status() && mst_called( $r, $void ) && wc_get_cart_url() === ( $json['data']['redirect'] ?? '' ) && mst_has_cancel_notice( $r ) && $notes( $o, '/Cancelled by the customer on the TrueMoney Wallet OTP page/' ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r, $a ) );

	$o = $tmw_order();
	list( $r, $json ) = $otp_post( 'tmw_cancel', $o, array(), array( 'tmw_inquiry' => 'paid' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM41', 'Cancel: MoneySpace says paid -> order paid, not cancelled or voided, sent to the order page', $a->is_paid() && ! mst_called( $r, $void ) && $o->get_checkout_order_received_url() === ( $json['data']['redirect'] ?? '' ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r, $a ) );

	$o = $tmw_order();
	list( $r, $json ) = $otp_post( 'tmw_cancel', $o, array(), array( 'tmw_inquiry' => 'error' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM42', 'Cancel: status unknown -> order kept, customer told to try again, nothing voided', 'pending' === $a->get_status() && ! mst_called( $r, $void ) && empty( $json['data']['redirect'] ) && moneyspace_cancel_failed_notice() === ( $json['data']['message'] ?? '' ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r, $a ) );

	$o = $tmw( 'pending' ); // OTP step never reached: nothing at MoneySpace.
	$o->delete_meta_data( 'MONEYSPACE_TRANSACTION_ORDERID' );
	$o->save();
	list( $r, $json ) = $otp_post( 'tmw_cancel', $o );
	$a = mst_reload( $o->get_id() );
	mst_check( 'TM43', 'Cancel before any MoneySpace transaction -> cancelled without calling MoneySpace', 'cancelled' === $a->get_status() && empty( $r['calls'] ) && wc_get_cart_url() === ( $json['data']['redirect'] ?? '' ), 'json=' . wp_json_encode( $json ) . ' ' . mst_describe( $r, $a ) );

	$other = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM, mst_qr_meta() );
	list( $r, $json ) = $otp_post( 'tmw_cancel', $other );
	mst_check( 'TM44', 'Cancel action on a non-TMW order -> rejected, order unchanged', 'pending' === mst_reload( $other->get_id() )->get_status() && false === ( $json['success'] ?? null ) && empty( $r['calls'] ), 'json=' . wp_json_encode( $json ) );
}

/**
 * Monthly installments: data the payment page reads back.
 *
 * @return void
 */
function mst_suite_installment() {
	echo "\n[Monthly installments]\n";

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$o      = mst_new_order( 'pending', MONEYSPACE_ID_INSTALLMENT, array(), '3500' );
	$r      = mst_case(
		array(
			'call' => 'installment_process_payment',
			'view' => 'installment_process_payment',
			'pid'  => $o->get_id(),
			'user' => $admins ? (int) $admins[0] : 0,
			'post' => array( 'selectbank' => 'KTC', 'KTC_permonths' => '3' ),
		)
	);
	$a      = mst_reload( $o->get_id() );
	$read   = function ( $order ) {
		return moneyspace_get_order_meta( $order, 'MONEYSPACE_INSTALLMENT_BANK_TYPE' ) . '/' . moneyspace_get_order_meta( $order, 'MONEYSPACE_INSTALLMENT_MONTHS' );
	};
	mst_check( 'IN1', 'Checkout saves bank and months through the order API', 'success' === ( $r['return'] ?? null ) && 'KTC' === $a->get_meta( 'MONEYSPACE_INSTALLMENT_BANK_TYPE' ) && '3' === $a->get_meta( 'MONEYSPACE_INSTALLMENT_MONTHS' ) && 'Installment' === $a->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ), mst_describe( $r, $a ) . ' result=' . ( $r['return'] ?? '-' ) . ' bank/months=' . $read( $a ) );

	$a->set_customer_note( 'Smoke test' );
	$a->save();
	$b = mst_reload( $o->get_id() );
	mst_check( 'IN2', 'Bank and months survive a later save of the order', 'KTC/3' === $read( $b ), 'bank/months=' . $read( $b ) );

	// Orders placed before the update stored these with update_post_meta().
	$old = mst_new_order( 'pending', MONEYSPACE_ID_INSTALLMENT, array(), '3500' );
	update_post_meta( $old->get_id(), 'MONEYSPACE_INSTALLMENT_BANK_TYPE', 'BAY' );
	update_post_meta( $old->get_id(), 'MONEYSPACE_INSTALLMENT_MONTHS', '6' );
	$c = mst_reload( $old->get_id() );
	mst_check( 'IN3', 'Order placed before the update (post meta) -> bank and months still read', 'BAY/6' === $read( $c ), 'bank/months=' . $read( $c ) );
}

/**
 * Card and QR PromptPay: checkout step and payment page.
 *
 * @return void
 */
function mst_suite_card_qr_checkout() {
	echo "\n[Card and QR PromptPay checkout]\n";

	$create = MONEYSPACE_API_URL_CREATE_LINK_PAYMENT;
	$run    = function ( $what, $gateway, WC_Order $order, array $post = array() ) {
		return mst_case(
			array(
				'call'    => $what,
				'view'    => $what . ':' . $gateway,
				'gateway' => $gateway,
				'pid'     => $order->get_id(),
				'post'    => $post,
			)
		);
	};

	// Card.
	$o = mst_new_order( 'pending', MONEYSPACE_ID, array( 'MONEYSPACE_TRANSACTION' => 'MSTOLD' ) );
	$r = $run( 'gateway_process_payment', MONEYSPACE_ID, $o );
	$a = mst_reload( $o->get_id() );
	mst_check( 'CD1', 'Card checkout: payment type saved, old transaction cleared (order API)', 'success' === ( $r['return'] ?? null ) && 'Card' === $a->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ) && '' === $a->get_meta( 'MONEYSPACE_TRANSACTION' ), mst_describe( $r, $a ) );

	$r = $run( 'gateway_receipt', MONEYSPACE_ID, $o );
	$a = mst_reload( $o->get_id() );
	mst_check( 'CD2', 'Card payment page: transaction created and saved, customer sent to MoneySpace', mst_called( $r, $create ) && 0 === strpos( (string) $a->get_meta( 'MONEYSPACE_TRANSACTION' ), 'MSTTXN' ) && '' !== $a->get_meta( 'MONEYSPACE_TRANSACTION_ORDERID' ) && 0 === strpos( (string) ( $r['redirect'] ?? '' ), 'https://www.moneyspace.net/payment/' ), mst_describe( $r, $a ) );

	// QR PromptPay.
	$o = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM );
	$r = $run( 'gateway_process_payment', MONEYSPACE_ID_QRPROM, $o, array( 'message_qr' => 'Please gift wrap' ) );
	$a = mst_reload( $o->get_id() );
	mst_check( 'QR1', 'QR checkout: message and payment type saved through the order API', 'success' === ( $r['return'] ?? null ) && 'Please gift wrap' === $a->get_meta( 'MONEYSPACE_SPECIAL_INSTRUCTIONS_TO_MERCHANT' ) && 'Qrnone' === $a->get_meta( 'MONEYSPACE_PAYMENT_TYPE' ), mst_describe( $r, $a ) . ' message=' . var_export( $a->get_meta( 'MONEYSPACE_SPECIAL_INSTRUCTIONS_TO_MERCHANT' ), true ) );

	$a->set_customer_note( 'Smoke test' );
	$a->save();
	$message = moneyspace_get_order_meta( mst_reload( $o->get_id() ), 'MONEYSPACE_SPECIAL_INSTRUCTIONS_TO_MERCHANT' );
	mst_check( 'QR2', 'QR message survives a later save of the order', 'Please gift wrap' === $message, 'message=' . var_export( $message, true ) );

	$long = mst_new_order( 'pending', MONEYSPACE_ID_QRPROM );
	$r    = $run( 'gateway_process_payment', MONEYSPACE_ID_QRPROM, $long, array( 'message_qr' => str_repeat( 'x', 151 ) ) );
	mst_check( 'QR3', 'QR checkout: message over 150 characters -> rejected', 'failure' === ( $r['return'] ?? null ), mst_describe( $r ) . ' result=' . ( $r['return'] ?? '-' ) );

	$r   = $run( 'gateway_receipt', MONEYSPACE_ID_QRPROM, $o );
	$a   = mst_reload( $o->get_id() );
	$out = (string) ( $r['output'] ?? '' );
	mst_check(
		'QR4',
		'QR payment page: transaction created and saved, QR image and nonce-protected cancel link shown',
		mst_called( $r, $create ) && 0 === strpos( (string) $a->get_meta( 'MONEYSPACE_TRANSACTION' ), 'MSTTXN' ) && false !== strpos( $out, base64_encode( 'MST-QR-IMAGE' ) ) && preg_match( '#ms\\\\?/cancel\\\\?/' . $o->get_id() . '\?[^"]*ms_nonce=#', $out ) && empty( $r['fatal'] ),
		mst_describe( $r, $a )
	);
}
