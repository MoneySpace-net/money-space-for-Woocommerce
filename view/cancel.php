<?php
/**
 * Cancel route for an expired QR payment: GET /ms/cancel/<order_id>.
 *
 * Only reachable from the QR payment page, which adds the order key and a
 * nonce bound to the order. Only unpaid orders placed with the QR gateway are
 * cancelled, and only after the MoneySpace API confirms they were not paid.
 *
 * @package MoneySpace
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$moneyspace_pid   = isset( $pid ) ? absint( $pid ) : 0;
$moneyspace_order = $moneyspace_pid ? wc_get_order( $moneyspace_pid ) : false;

if ( ! $moneyspace_order ) {
    status_header( 404 );
    nocache_headers();
    exit;
}

$moneyspace_order_id = $moneyspace_order->get_id();

// The nonce is mandatory and bound to this order.
$moneyspace_nonce = isset( $_GET['ms_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['ms_nonce'] ) ) : '';
if ( '' === $moneyspace_nonce || ! wp_verify_nonce( $moneyspace_nonce, 'moneyspace_cancel_' . $moneyspace_order_id ) ) {
    status_header( 403 );
    nocache_headers();
    exit;
}

$moneyspace_provided_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
if ( ! moneyspace_can_access_order( $moneyspace_order, $moneyspace_provided_key ) ) {
    status_header( 404 );
    nocache_headers();
    exit;
}

nocache_headers();

$moneyspace_received_url = $moneyspace_order->get_checkout_order_received_url();
// "Cancel order" button on the QR page, rather than the QR expiring.
$moneyspace_by_customer = isset( $_GET['by'] ) && 'customer' === sanitize_key( wp_unslash( $_GET['by'] ) );
$moneyspace_payment_type = (string) $moneyspace_order->get_meta( 'MONEYSPACE_PAYMENT_TYPE', true );

// Leave the order untouched unless it is an unpaid QR order.
if (
    MONEYSPACE_ID_QRPROM !== $moneyspace_order->get_payment_method()
    || ( '' !== $moneyspace_payment_type && 'Qrnone' !== $moneyspace_payment_type )
) {
    wp_safe_redirect( $moneyspace_received_url );
    exit;
}
if ( ! $moneyspace_order->needs_payment() ) {
    // Paid, or cancelled already (e.g. by the payment status check).
    wp_safe_redirect( moneyspace_closed_order_url( $moneyspace_order ) );
    exit;
}

$moneyspace_credentials = moneyspace_get_credentials();
$moneyspace_transaction = (string) $moneyspace_order->get_meta( 'MONEYSPACE_TRANSACTION', true );

if ( '' !== $moneyspace_transaction ) {
    $moneyspace_qr_status = moneyspace_get_qr_payment_status(
        $moneyspace_credentials['secret_id'],
        $moneyspace_credentials['secret_key'],
        $moneyspace_transaction
    );

    // Paid, or the API could not confirm it is unpaid: never cancel.
    if ( 'unpaid' !== $moneyspace_qr_status ) {
        if ( 'unknown' === $moneyspace_qr_status && $moneyspace_by_customer ) {
            // The customer asked to cancel: say it did not work.
            if ( WC()->session ) {
                wc_add_notice( moneyspace_cancel_failed_notice(), 'error' );
            }
            wp_safe_redirect( wc_get_cart_url() );
            exit;
        }
        wp_safe_redirect( $moneyspace_received_url );
        exit;
    }

    // Best effort: void the QR on the MoneySpace side so it cannot be paid later.
    wp_remote_post(
        MONEYSPACE_CANCEL_TRANSACTION,
        array(
            'method'  => 'POST',
            'timeout' => 120,
            'body'    => array(
                'secret_id'      => $moneyspace_credentials['secret_id'],
                'secret_key'     => $moneyspace_credentials['secret_key'],
                'transaction_ID' => $moneyspace_transaction,
            ),
        )
    );
}

do_action( 'woocommerce_cancelled_order', $moneyspace_order_id );
$moneyspace_order->update_status(
    'cancelled',
    $moneyspace_by_customer ? 'Cancelled by the customer on the QR payment page.' : 'QR code expired without payment.'
);
// Cart with "Your order was cancelled." (get_cancel_order_url() is HTML-escaped
// and would ask WooCommerce to cancel the order a second time).
wp_safe_redirect( moneyspace_closed_order_url( $moneyspace_order ) );
exit;

/**
 * Ask MoneySpace whether a QR transaction was paid.
 *
 * @param string $secret_id      MoneySpace secret ID.
 * @param string $secret_key     MoneySpace secret key.
 * @param string $transaction_id MoneySpace transaction ID.
 * @return string 'paid', 'unpaid', or 'unknown' when the API gives no usable answer.
 */
function moneyspace_get_qr_payment_status( $secret_id, $secret_key, $transaction_id ) {
    if ( '' === $secret_id || '' === $secret_key ) {
        return 'unknown';
    }

    $response = wp_remote_post(
        MONEYSPACE_CHECK_PAYMENT,
        array(
            'method'  => 'POST',
            'timeout' => 120,
            'body'    => array(
                'secret_id'      => $secret_id,
                'secret_key'     => $secret_key,
                'transaction_ID' => $transaction_id,
            ),
        )
    );

    if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
        return 'unknown';
    }

    $decoded = json_decode( wp_remote_retrieve_body( $response ) );
    $field   = 'transaction id';
    if ( ! is_array( $decoded ) || ! isset( $decoded[0]->$field->status ) || ! is_scalar( $decoded[0]->$field->status ) ) {
        return 'unknown';
    }

    return 'pay success' === strtolower( (string) $decoded[0]->$field->status ) ? 'paid' : 'unpaid';
}
