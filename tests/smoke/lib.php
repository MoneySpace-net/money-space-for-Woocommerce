<?php
/**
 * Shared helpers for the MoneySpace smoke tests.
 *
 * CLI only. Never run these tests against a live store: they create and
 * delete orders and switch the WooCommerce order storage mode.
 *
 * @package MoneySpace
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

/**
 * Load WordPress and refuse to continue on anything but a local site.
 *
 * @return void
 */
function mst_load_wp() {
	$root = getenv( 'MS_WP_ROOT' ) ? getenv( 'MS_WP_ROOT' ) : dirname( __DIR__, 5 );
	if ( ! file_exists( $root . '/wp-load.php' ) ) {
		fwrite( STDERR, "wp-load.php not found in $root (set MS_WP_ROOT)\n" );
		exit( 2 );
	}

	if ( ! defined( 'WP_USE_THEMES' ) ) {
		define( 'WP_USE_THEMES', false );
	}
	// No WP-Cron spawn requests: they would show up as unexpected HTTP calls.
	if ( ! defined( 'DISABLE_WP_CRON' ) ) {
		define( 'DISABLE_WP_CRON', true );
	}
	require_once $root . '/wp-load.php';

	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$local = in_array( $host, array( 'localhost', '127.0.0.1' ), true )
		|| preg_match( '/\.(test|local|localhost)$/', $host );
	if ( ! $local && '1' !== getenv( 'MS_SMOKE_ALLOW' ) ) {
		fwrite( STDERR, "Refusing to run on $host: smoke tests are for local sites only.\n" );
		exit( 2 );
	}

	// Never send mail from tests.
	add_filter( 'pre_wp_mail', '__return_true' );
}

/**
 * Fake MoneySpace API responses and block every other outgoing request.
 *
 * @param array $api        Scenario per endpoint, e.g. array( 'check_payment' => 'paid' ).
 * @param bool  $allow_self Allow requests to 127.0.0.1 (route wiring checks).
 * @return void
 */
function mst_install_http_mock( array $api, $allow_self = false ) {
	$GLOBALS['mst_calls'] = array();

	add_filter(
		'pre_http_request',
		function ( $pre, $args, $url ) use ( $api, $allow_self ) {
			if ( $allow_self && '127.0.0.1' === wp_parse_url( $url, PHP_URL_HOST ) ) {
				return false;
			}

			$GLOBALS['mst_calls'][] = $url;

			$reply = function ( $body, $code = 200 ) {
				return array(
					'headers'  => array(),
					'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
					'response' => array(
						'code'    => $code,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			};

			$scenario = function ( $key ) use ( $api ) {
				return isset( $api[ $key ] ) ? $api[ $key ] : 'error';
			};

			$common = function ( $mode, $build_ok ) use ( $reply ) {
				switch ( $mode ) {
					case 'error':
						return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
					case 'http500':
						return $reply( 'Internal Server Error', 500 );
					case 'invalid':
						return $reply( '<html>not json</html>' );
					case 'empty':
						return $reply( '' );
					default:
						return $reply( $build_ok( $mode ) );
				}
			};

			$status_text = array(
				'paid'     => 'Pay Success',
				'unpaid'   => 'Pending',
				'cancel'   => 'Cancel',
				'declined' => 'Fail',
			);

			$check_payment_urls = array_filter(
				array(
					defined( 'MONEYSPACE_CHECK_PAYMENT' ) ? MONEYSPACE_CHECK_PAYMENT : '',
					defined( 'MONEYSPACE_API_URL_CHECK_PAYMENT' ) ? MONEYSPACE_API_URL_CHECK_PAYMENT : '',
				)
			);
			if ( in_array( $url, $check_payment_urls, true ) ) {
				return $common(
					$scenario( 'check_payment' ),
					function ( $mode ) use ( $status_text ) {
						return array( array( 'transaction id' => array( 'status' => $status_text[ $mode ], 'amount' => '1.00' ) ) );
					}
				);
			}

			if ( defined( 'MONEYSPACE_API_URL_CHECK' ) && MONEYSPACE_API_URL_CHECK === $url ) {
				return $common(
					$scenario( 'check_order' ),
					function ( $mode ) use ( $status_text ) {
						return array( array( 'order id' => array( 'status' => $status_text[ $mode ], 'amount' => '1.00' ) ) );
					}
				);
			}

			// v1 CreateTransaction (Card, QR) and the QR image it points to.
			if ( defined( 'MONEYSPACE_API_URL_CREATE_LINK_PAYMENT' ) && MONEYSPACE_API_URL_CREATE_LINK_PAYMENT === $url ) {
				if ( 'error' === ( $api['create_link'] ?? 'ok' ) ) {
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
				}
				return $reply(
					array(
						array(
							'status'         => 'success',
							'transaction_ID' => 'MSTTXN' . wp_rand( 1000, 9999 ),
							'link_payment'   => 'https://www.moneyspace.net/payment/mst-smoke-test',
							'image_qrprom'   => 'https://www.moneyspace.net/qr/mst-smoke-test.png',
						),
					)
				);
			}
			if ( 'https://www.moneyspace.net/qr/mst-smoke-test.png' === $url ) {
				return $reply( 'MST-QR-IMAGE' );
			}

			if ( defined( 'MONEYSPACE_CANCEL_TRANSACTION' ) && MONEYSPACE_CANCEL_TRANSACTION === $url ) {
				return $reply( array( array( 'status' => 'success', 'message' => 'Canceled' ) ) );
			}

			if ( 0 === strpos( $url, 'https://www.moneyspace.net/merchantapi/v1/store/obj' ) ) {
				return $reply(
					array(
						array(
							'Store' => array(
								array(
									'name'      => 'Smoke Test Store',
									'logo'      => '',
									'telephone' => '',
								),
							),
						),
					)
				);
			}

			// Direct Payment API v2 (TrueMoney Wallet), production or sandbox host.
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( defined( 'MONEYSPACE_API_V2_PATH_INQUIRY' ) && MONEYSPACE_API_V2_PATH_INQUIRY === $path ) {
				$order_status = array(
					'paid'     => 'PAY_SUCCESS',
					'unpaid'   => 'PENDING',
					'cancel'   => 'CANCELED',
					'declined' => 'FAILED',
				);
				return $common(
					$scenario( 'tmw_inquiry' ),
					function ( $mode ) use ( $order_status ) {
						return array(
							'orderStatus' => $order_status[ $mode ],
							'amount'      => '1.00',
						);
					}
				);
			}
			if ( defined( 'MONEYSPACE_API_V2_PATH_VOID' ) && MONEYSPACE_API_V2_PATH_VOID === $path ) {
				return $reply( array( 'status' => 200 ) );
			}

			// TMW checkout steps (receipt page): always succeed.
			$v2_ok = array(
				MONEYSPACE_API_V2_PATH_CREATE     => array( 'status' => 200, 'message' => 'Success', 'token' => 'mst-create-token' ),
				MONEYSPACE_API_V2_PATH_OPTIONS    => array( 'status' => 200, 'message' => 'Success' ),
				MONEYSPACE_API_V2_PATH_DO_PAYMENT => array( 'status' => 200, 'message' => 'Success', 'token' => 'mst-otp-token', 'data' => 'https://example.invalid/submit-otp' ),
			);
			if ( isset( $v2_ok[ $path ] ) ) {
				return $reply( $v2_ok[ $path ] );
			}

			// OTP endpoints, with the messages from the MoneySpace API reference.
			$otp_replies = array(
				MONEYSPACE_API_V2_PATH_SUBMIT_OTP => array(
					'key'   => 'tmw_submit',
					'modes' => array(
						'ok'        => array( 200, 'Success' ),
						'wrong'     => array( 400, 'The requested otp is invalid.' ),
						'limit'     => array( 400, 'OTP input limit has been reached. You have attempted 1 times' ),
						'submitted' => array( 400, 'The transaction has submitted otp' ),
						'expired'   => array( 400, 'Payment code has been used or expired.' ),
					),
				),
				MONEYSPACE_API_V2_PATH_RESEND_OTP => array(
					'key'   => 'tmw_resend',
					'modes' => array(
						'ok'      => array( 200, 'Success' ),
						'wait'    => array( 400, 'Please try resending after 48 seconds' ),
						'limit'   => array( 400, 'OTP resend limit has been reached. You have attempted 3 times' ),
						'expired' => array( 400, 'The time to resend OTP has expired' ),
					),
				),
			);
			if ( isset( $otp_replies[ $path ] ) ) {
				$mode = $scenario( $otp_replies[ $path ]['key'] );
				if ( ! isset( $otp_replies[ $path ]['modes'][ $mode ] ) ) {
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
				}
				list( $code, $text ) = $otp_replies[ $path ]['modes'][ $mode ];
				return $reply( array( 'status' => $code, 'message' => $text ) );
			}

			return new WP_Error( 'mst_blocked', 'External HTTP blocked by smoke test: ' . $url );
		},
		1,
		3
	);
}
