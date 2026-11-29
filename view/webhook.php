<?php

if ( ! defined( 'ABSPATH' ) ) exit;

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- External webhook uses HMAC signature verification instead of nonces.
$moneyspace_get_post_value = static function ($key) {
    // Raw value: it is part of the signed string, so it must not be altered.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Signed with HMAC, verified below.
    $value = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
    return is_string($value) ? $value : '';
};

$moneyspace_transection_id = $moneyspace_get_post_value('transectionID');
$moneyspace_getorderid = $moneyspace_get_post_value('orderid');
$moneyspace_amount = $moneyspace_get_post_value('amount');
$moneyspace_status = $moneyspace_get_post_value('status');
$moneyspace_hash = $moneyspace_get_post_value('hash');

if ('' === $moneyspace_transection_id || '' === $moneyspace_getorderid || '' === $moneyspace_hash) {
    return;
}

preg_match('!\d+!', $moneyspace_getorderid, $moneyspace_order_id_match);
$moneyspace_order = wc_get_order($moneyspace_order_id_match[0] ?? 0);
if (!$moneyspace_order) {
    return;
}

$moneyspace_payment_gateway_id = defined('MONEYSPACE_ID') ? MONEYSPACE_ID : 'moneyspace';
$moneyspace_payment_gateway_qr_id = defined('MONEYSPACE_ID_QRPROM') ? MONEYSPACE_ID_QRPROM : 'moneyspace_qrnone';
$moneyspace_payment_gateway_installment_id = defined('MONEYSPACE_ID_INSTALLMENT') ? MONEYSPACE_ID_INSTALLMENT : 'moneyspace_installment';

$moneyspace_payment_gateways = WC_Payment_Gateways::instance()->payment_gateways();
$moneyspace_payment_gateway = $moneyspace_payment_gateways[$moneyspace_payment_gateway_id] ?? null;
$moneyspace_payment_gateway_qr = $moneyspace_payment_gateways[$moneyspace_payment_gateway_qr_id] ?? null;
$moneyspace_payment_gateway_installment = $moneyspace_payment_gateways[$moneyspace_payment_gateway_installment_id] ?? null;
$moneyspace_secret_key = (string) moneyspace_get_secret_key();
if ('' === $moneyspace_secret_key) {
    return;
}

$moneyspace_expected_hash = hash_hmac(
    'sha256',
    $moneyspace_transection_id . $moneyspace_amount . $moneyspace_status . $moneyspace_getorderid,
    $moneyspace_secret_key
);
if (!hash_equals($moneyspace_expected_hash, $moneyspace_hash)) {
    return;
}

if ($moneyspace_order->is_paid()) {
    return;
}

if ('paysuccess' !== $moneyspace_status) {
    $moneyspace_order->update_status('failed');
    return;
}

$moneyspace_payment_type = $moneyspace_order->get_meta('MONEYSPACE_PAYMENT_TYPE', true);
if (empty($moneyspace_payment_type)) {
    $moneyspace_payment_method = $moneyspace_order->get_payment_method();
    if ($moneyspace_payment_method === $moneyspace_payment_gateway_id) {
        $moneyspace_payment_type = 'Card';
    } elseif ($moneyspace_payment_method === $moneyspace_payment_gateway_qr_id) {
        $moneyspace_payment_type = 'Qrnone';
    } elseif ($moneyspace_payment_method === $moneyspace_payment_gateway_installment_id) {
        $moneyspace_payment_type = 'Installment';
    }
}

$moneyspace_gateway_settings = array(
    'Card' => $moneyspace_payment_gateway->settings ?? array(),
    'Qrnone' => $moneyspace_payment_gateway_qr->settings ?? array(),
    'Installment' => $moneyspace_payment_gateway_installment->settings ?? array(),
);
$moneyspace_selected_settings = $moneyspace_gateway_settings[$moneyspace_payment_type] ?? null;
if (null === $moneyspace_selected_settings) {
    return;
}

if (($moneyspace_selected_settings['ms_stock_setting'] ?? '') !== 'Disable') {
    wc_reduce_stock_levels($moneyspace_order->get_id());
}

$moneyspace_success_status = $moneyspace_selected_settings['order_status_if_success'] ?? '';
$moneyspace_order->update_status('' === $moneyspace_success_status ? 'processing' : $moneyspace_success_status);

if ('Qrnone' === $moneyspace_payment_type && '' !== $moneyspace_success_status) {
    wp_safe_redirect(esc_url_raw($moneyspace_order->get_checkout_order_received_url()));
    exit;
}

