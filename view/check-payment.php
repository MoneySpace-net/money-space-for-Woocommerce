<?php

if ( ! defined( 'ABSPATH' ) ) exit;

$moneyspace_pid = absint($pid);
$moneyspace_order = wc_get_order($moneyspace_pid);
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Order key validation used instead
$moneyspace_provided_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

header('Content-Type: application/json; charset=' . get_option('blog_charset'));

if (!$moneyspace_order || (function_exists('moneyspace_can_access_order') && !moneyspace_can_access_order($moneyspace_order, $moneyspace_provided_key))) {
    status_header(403);
    echo wp_json_encode(['error' => 'forbidden']);
    exit;
}

$moneyspace_ms_secret_id = moneyspace_get_secret_id();
$moneyspace_ms_secret_key = moneyspace_get_secret_key();

$moneyspace_ms_body = array(
    "transaction_ID" => get_post_meta($moneyspace_pid, 'MONEYSPACE_TRANSACTION', true),
    "secret_id" => $moneyspace_ms_secret_id,
    "secret_key" => $moneyspace_ms_secret_key
);

$moneyspace_response = array();

$moneyspace_response = wp_remote_post(MONEYSPACE_API_URL_CHECK_PAYMENT, array(
    'method' => 'POST',
    'timeout' => 120,
    'body' => $moneyspace_ms_body
));

$moneyspace_body = is_wp_error($moneyspace_response) ? '' : wp_remote_retrieve_body($moneyspace_response);
$moneyspace_data_status = $moneyspace_body ? json_decode($moneyspace_body) : null;
$moneyspace_transaction_ID = "transaction id";
$moneyspace_status_obj = (is_array($moneyspace_data_status) && isset($moneyspace_data_status[0]->$moneyspace_transaction_ID))
    ? $moneyspace_data_status[0]->$moneyspace_transaction_ID
    : null;

$moneyspace_result = new stdClass();
$moneyspace_result->order_id = $moneyspace_order->get_id();
$moneyspace_result->transaction_id = get_post_meta($moneyspace_pid, 'MNS_transaction', true);
$moneyspace_result->status = isset($moneyspace_status_obj->status) ? $moneyspace_status_obj->status : 'Unknown';

if ($moneyspace_result->status == "Pay Success") {
    // Update the order in-process rather than firing a wp_remote_post() loopback
    // back to this same site: self-referential HTTP requests are unreliable
    // (blocked/timed out in many hosting setups, always in local Docker), and
    // this page's JS redirects the browser to the thank-you page as soon as it
    // sees "Pay Success" here - without that update actually landing, the order
    // stays "pending" even though the customer sees a success page.
    $moneyspace_payment_type = get_post_meta($moneyspace_pid, 'MONEYSPACE_PAYMENT_TYPE', true);
    if (function_exists('moneyspace_finalize_legacy_payment_success')) {
        moneyspace_finalize_legacy_payment_success($moneyspace_order, $moneyspace_payment_type, $moneyspace_status_obj);
    }
}

echo json_encode($moneyspace_result);