<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Shared MoneySpace API credentials, common to every payment method
 * (Card, QR, Installment, TrueMoney Wallet) instead of living only on the
 * Card gateway's own settings. Lazily migrates from the legacy
 * woocommerce_moneyspace_settings location the first time it's read, so
 * existing merchants never lose their configured credentials.
 *
 * @return string
 */
function moneyspace_get_secret_id() {
    $value = get_option('moneyspace_secret_id', '');
    if (!empty($value)) {
        return $value;
    }

    $legacy = get_option('woocommerce_moneyspace_settings', array());
    $legacy_value = isset($legacy['secret_id']) ? $legacy['secret_id'] : '';
    if (!empty($legacy_value)) {
        update_option('moneyspace_secret_id', $legacy_value);
    }

    return $legacy_value;
}

/**
 * @see moneyspace_get_secret_id()
 * @return string
 */
function moneyspace_get_secret_key() {
    $value = get_option('moneyspace_secret_key', '');
    if (!empty($value)) {
        return $value;
    }

    $legacy = get_option('woocommerce_moneyspace_settings', array());
    $legacy_value = isset($legacy['secret_key']) ? $legacy['secret_key'] : '';
    if (!empty($legacy_value)) {
        update_option('moneyspace_secret_key', $legacy_value);
    }

    return $legacy_value;
}

/**
 * Whether Test mode is enabled on the shared MoneySpace settings tab.
 * Currently only affects the Direct Payment API v2 (TrueMoney Wallet), since
 * that's the only integration with a documented sandbox host
 * (stage.moneysp.net) - the legacy v1 API used by Card/QR/Installment has no
 * confirmed sandbox equivalent, so it always stays on production.
 *
 * @return bool
 */
function moneyspace_is_test_mode() {
    return get_option('moneyspace_test_mode', 'no') === 'yes';
}

/**
 * Build a Direct Payment API v2 URL for the given path, switching between
 * production and sandbox based on moneyspace_is_test_mode().
 *
 * @param string $path One of the MONEYSPACE_API_V2_PATH_* constants.
 * @return string
 */
function moneyspace_api_v2_url($path) {
    $base = moneyspace_is_test_mode() ? MONEYSPACE_API_V2_ENDPOINT_SANDBOX : MONEYSPACE_API_V2_ENDPOINT;
    return $base . $path;
}

/**
 * Safely mask sensitive card data for logging
 * PCI DSS compliant - only shows last 4 digits
 */
function moneyspace_mask_card_data($card_data) {
    $masked_data = [];
    
    foreach ($card_data as $key => $value) {
        if (stripos($key, 'card') !== false || stripos($key, 'cvv') !== false) {
            if (stripos($key, 'number') !== false && strlen($value) >= 4) {
                // Show only last 4 digits for card numbers
                $masked_data[$key] = 'XXXX-XXXX-XXXX-' . substr($value, -4);
            } elseif (stripos($key, 'cvv') !== false) {
                // Never show CVV
                $masked_data[$key] = $value ? 'XXX' : 'EMPTY';
            } elseif (stripos($key, 'holder') !== false || stripos($key, 'name') !== false) {
                // Show card holder name (not sensitive per PCI DSS)
                $masked_data[$key] = $value ?: 'EMPTY';
            } else {
                // Other card data like expiry (not sensitive per PCI DSS)
                $masked_data[$key] = $value ?: 'EMPTY';
            }
        } else {
            // Non-card data, safe to log
            $masked_data[$key] = $value;
        }
    }
    
    return $masked_data;
}

/**
 * Reduce a payload to the fields that may be written to the debug log.
 *
 * Allow-list: only the order ID, amount and API status are kept. Customer
 * details, card data, credentials and return URLs are always dropped.
 *
 * @param array $data Payload.
 * @return array
 */
function moneyspace_filter_sensitive_data( $data ) {
    if ( ! is_array( $data ) ) {
        return array();
    }

    return array_intersect_key( $data, array_flip( array( 'order_id', 'amount', 'status' ) ) );
}

/**
 * Get the MoneySpace API credentials from the shared MoneySpace settings.
 *
 * @return array{secret_id: string, secret_key: string}
 */
function moneyspace_get_credentials() {
    return array(
        'secret_id'  => trim( (string) moneyspace_get_secret_id() ),
        'secret_key' => trim( (string) moneyspace_get_secret_key() ),
    );
}

/**
 * Read the status field from a MoneySpace API response body.
 *
 * @param string $body Raw response body.
 * @return string
 */
function moneyspace_api_status_from_body( $body ) {
    $decoded = json_decode( (string) $body );
    if ( is_array( $decoded ) && isset( $decoded[0]->status ) && is_scalar( $decoded[0]->status ) ) {
        return (string) $decoded[0]->status;
    }

    return 'invalid response';
}

/**
 * Write a debug log entry that holds only the order ID, amount and API status.
 *
 * @param int    $type        Log type shown on the diagnostics page.
 * @param string $description Short description of the API call.
 * @param int    $order_id    WooCommerce order ID.
 * @param mixed  $amount      Order amount.
 * @param string $api_status  Status returned by the API, or the HTTP error.
 * @return void
 */
function moneyspace_log_api_result( $type, $description, $order_id, $amount, $api_status ) {
    if ( ! class_exists( '\MoneySpace\Mslogs' ) ) {
        return;
    }

    $entry = moneyspace_filter_sensitive_data(
        array(
            'order_id' => absint( $order_id ),
            'amount'   => is_numeric( $amount ) ? round( (float) $amount, 2 ) : '',
            'status'   => substr( sanitize_text_field( (string) $api_status ), 0, 200 ),
        )
    );

    ( new \MoneySpace\Mslogs() )->insert( $entry['status'], $type, $description, gmdate( 'Y-m-d H:i:s' ), wp_json_encode( $entry ) );
}

/**
 * Whether the datetime parameter of a diagnostics (/ms/info) link is recent.
 *
 * Accepts YmdHis, a Unix timestamp, or any format strtotime() understands.
 * Timestamps without a timezone are checked as both UTC and Asia/Bangkok.
 *
 * @param string $datetime Value of the datetime query parameter.
 * @return bool
 */
function moneyspace_info_datetime_is_fresh( $datetime ) {
    $datetime = trim( (string) $datetime );
    if ( '' === $datetime ) {
        return false;
    }

    $max_age    = 5 * MINUTE_IN_SECONDS;
    $max_future = 2 * MINUTE_IN_SECONDS; // Clock drift between servers.
    $now        = time();
    $timestamps = array();

    if ( preg_match( '/^\d{10}$/', $datetime ) ) {
        $timestamps[] = (int) $datetime;
    } else {
        foreach ( array( 'UTC', 'Asia/Bangkok' ) as $timezone ) {
            $zone   = new DateTimeZone( $timezone );
            $parsed = preg_match( '/^\d{14}$/', $datetime )
                ? DateTime::createFromFormat( 'YmdHis', $datetime, $zone )
                : date_create( $datetime, $zone );
            if ( $parsed ) {
                $timestamps[] = $parsed->getTimestamp();
            }
        }
    }

    foreach ( $timestamps as $timestamp ) {
        $age = $now - $timestamp;
        if ( $age <= $max_age && $age >= -$max_future ) {
            return true;
        }
    }

    return false;
}

/**
 * Verify whether current request can access an order context.
 *
 * Allows:
 * - Admins with manage_woocommerce
 * - The customer who owns the order (logged-in)
 * - Guests when a valid WooCommerce order key is provided
 */
function moneyspace_can_access_order($order, $provided_key = '') {
    if (!$order || !is_object($order) || !method_exists($order, 'get_id')) {
        return false;
    }

    if (function_exists('current_user_can') && current_user_can('manage_woocommerce')) {
        return true;
    }

    $current_user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
    if ($current_user_id && method_exists($order, 'get_user_id') && (int) $order->get_user_id() === $current_user_id) {
        return true;
    }

    $order_key = method_exists($order, 'get_order_key') ? (string) $order->get_order_key() : '';
    $provided_key = (string) $provided_key;
    if ($order_key && $provided_key && function_exists('hash_equals') && hash_equals($order_key, $provided_key)) {
        return true;
    }

    return false;
}

function moneyspace_set_title_html($title) {
    return $title; //  '<h1><b>'.$title.'</b></h1>';
}

function moneyspace_set_item_message($items) {
    $items_msg = "";
    $prefix = "";

    foreach ($items as $key => $item) {
        $product = wc_get_product($item['product_id']);
        if (count($items) > 1) {
            $prefix = ($key+1) . ". ";
        }

        $items_msg .= $prefix . $product->get_name() . "  " . $product->get_price() . "฿" . " ( " . $item['quantity'] . " qty ) ";
    }
    return $items_msg;
}

function moneyspace_set_body($order_id, $order, $gateways, $amount, $items_msg, $message, $feeType, $ms_time, $gatewayType = "card") {
    $order_firstname = "";
    $order_lastname = "";
    $order_email = "";
    $order_phone = "";
    $order_address = "";

    $order_firstname = $gateways['moneyspace']->settings['ms_firstname'] == "yes" ? $order->get_billing_first_name() : "สมชาย";
    $order_lastname = $gateways['moneyspace']->settings['ms_lastname'] == "yes" ? $order->get_billing_last_name() : "ค้าขายดี";
    $order_email = $gateways['moneyspace']->settings['ms_email'] == "yes" ? $order->get_billing_email() : "test@test.com";
    $order_phone = $gateways['moneyspace']->settings['ms_phone'] == "yes" ? $order->get_billing_phone() : "0111111111";
    $order_address = $gateways['moneyspace']->settings['ms_address'] == "yes" ? $order->get_billing_address_1() . " " . $order->get_billing_address_2() . " " . $order->get_billing_city() . " " . $order->get_billing_postcode() : "P23 สุขุมวิท 23";
    

    return array("firstname" => $order_firstname
            , "lastname" => $order_lastname
            , "email" => $order_email
            , "phone" => $order_phone
            , "address" => $order_address
            , "amount" => $amount
            , "currency" => "THB"
            , "timeHash" => $ms_time
            , "description" => $items_msg
            , "message" => "Order ID#".$order_id
            , "feeType" => $feeType // "include"
            , "customer_order_id" => $order_id . "MS" . $ms_time
            , "gatewayType" => $gatewayType);
}

function moneyspace_set_req_message($ms_secret_id, $ms_secret_key, $body_post, $payment_type, $return_url, $hash_body = "") {
    $ms_body = array(
        "secret_id" => $ms_secret_id,
        "secret_key" => $ms_secret_key,
        'firstname' => $body_post["firstname"],
        'lastname' => $body_post["lastname"],
        'email' => $body_post["email"],
        'phone' => $body_post["phone"],
        'amount' => round($body_post["amount"], 2),
        'description' => preg_replace( "/<br>|\n/", "", $body_post["description"] ),
        'address' => $body_post["address"],
        'message' => $body_post["message"],
        'feeType' => $body_post["feeType"],
        'order_id' => $body_post["customer_order_id"],
        "payment_type" => $payment_type, //"card",
        'success_Url' => $return_url,
        'fail_Url' => $return_url,
        'cancel_Url' => $return_url,
        "agreement" => 1,
    );

    // if (strtolower($body_post["feeType"]) == "exclude") {
    //     unset($ms_body['payment_type']);
    //     $ms_body['currency'] = $body_post["currency"];
    //     $ms_body['gatewayType'] = $body_post["gatewayType"];
    //     $ms_body['timeHash'] = $body_post["timeHash"];
    //     $ms_body['hash'] = $hash_body;
    // }

    return $ms_body;
}

/**
 * Resolve a TrueMoney Wallet (TMW) order's real payment status via the
 * MoneySpace Direct Payment API v2 inquiry endpoint, and update the
 * WooCommerce order accordingly. Shared by the return-URL handler
 * (view/process-payment.php) and the submit-otp AJAX handler, since both
 * need to confirm the actual bank-side outcome rather than assume success.
 *
 * @param \WC_Order $order
 * @return array{status: string|null, raw: object|null}
 */
function moneyspace_tmw_resolve_status($order) {
    if (!$order) {
        return array('status' => null, 'raw' => null);
    }

    // Settled orders (paid, cancelled, refunded) are never changed here.
    if (!$order->needs_payment()) {
        if ($order->is_paid()) {
            return array('status' => 'success', 'raw' => null);
        }
        return array('status' => $order->has_status('cancelled') ? 'cancelled' : null, 'raw' => null);
    }

    $order_id = $order->get_id();
    $payment_gateways = WC_Payment_Gateways::instance()->payment_gateways();
    $moneyspace_gw = $payment_gateways[MONEYSPACE_ID] ?? null;
    $tmw_gw = $payment_gateways[MONEYSPACE_ID_TMW] ?? null;

    if (!$moneyspace_gw || !$tmw_gw) {
        return array('status' => null, 'raw' => null);
    }

    $order_select_tmw = $tmw_gw->settings['order_status_if_success'] ?? '';
    $tmw_stock_setting = $tmw_gw->settings['ms_stock_setting'] ?? '';

    $inquiry = moneyspace_tmw_inquiry($order);
    if ('http' === $inquiry['error'] || 'no_transaction' === $inquiry['error']) {
        return array('status' => null, 'raw' => null);
    }

    $status_obj = $inquiry['raw'];
    $order_status = $inquiry['status'];

    if ('invalid' === $inquiry['error']) {
        $order->add_order_note('MoneySpace TMW inquiry returned an empty or invalid response; keeping the order pending to avoid a false failure.');
        $order->update_status('wc-pending');
        return array('status' => 'pending', 'raw' => $status_obj);
    }

    if (in_array($order_status, array('PAY_SUCCESS', 'CAPTURED'), true)) {
        $wc_status = empty($order_select_tmw) ? 'wc-processing' : $order_select_tmw;
        $order->update_meta_data('MONEYSPACE_PAYMENT_PAID', $status_obj->amount ?? '');
        $order->update_meta_data('MONEYSPACE_PAYMENT_STATUS', $order_status);
        $order->update_status($wc_status);
        if ($tmw_stock_setting != 'Disable') {
            wc_reduce_stock_levels($order_id);
        }
        return array('status' => 'success', 'raw' => $status_obj);
    }

    if (in_array($order_status, array('PENDING', 'PENDING_CAPTURED'), true)) {
        $order->update_meta_data('MONEYSPACE_PAYMENT_STATUS', $order_status);
        $order->update_status('wc-pending');
        return array('status' => 'pending', 'raw' => $status_obj);
    }

    if ($order_status === 'CANCELED') {
        $order->update_status('wc-cancelled');
        return array('status' => 'cancelled', 'raw' => $status_obj);
    }

    if (in_array($order_status, array('FAILED', 'DECLINED', 'REJECTED', 'EXPIRED'), true)) {
        $order->add_order_note('MoneySpace TMW payment declined. Status: "' . $order_status . '"');
        $order->update_status('wc-failed');
        return array('status' => 'failed', 'raw' => $status_obj);
    }

    $order->add_order_note('MoneySpace TMW inquiry returned an unknown status ("' . $order_status . '"); keeping the order pending while the payment state is rechecked.');
    $order->update_status('wc-pending');
    return array('status' => 'pending', 'raw' => $status_obj);
}

/**
 * Void a TrueMoney Wallet transaction that never completed - e.g. the order
 * was cancelled (manually, or by WooCommerce's own pending-order auto-cancel)
 * before the customer finished the OTP step, leaving a dangling transaction
 * on MoneySpace's side. Safe to call on any order; it's a no-op if no TMW
 * transaction was ever created, or one already succeeded (refunds are a
 * separate flow from void).
 *
 * @param \WC_Order $order
 * @return bool True if a void was attempted and MoneySpace confirmed it.
 */
/**
 * Read order meta through the WooCommerce order API, falling back to post meta
 * for orders whose data was written with update_post_meta() before 3.2.0
 * (on HPOS stores that data is not visible through the order API).
 *
 * @param WC_Order $order Order.
 * @param string   $key   Meta key.
 * @return string
 */
function moneyspace_get_order_meta($order, $key) {
    $value = $order->get_meta($key, true);
    if ('' === $value || null === $value) {
        $value = get_post_meta($order->get_id(), $key, true);
    }
    return is_scalar($value) ? (string) $value : '';
}

/**
 * Ask MoneySpace for the state of the order's TrueMoney Wallet transaction.
 * Does not change the order.
 *
 * @param WC_Order $order Order.
 * @return array{status: string, raw: mixed, error: string} error is '' on
 *               success, or no_transaction, http, invalid.
 */
function moneyspace_tmw_inquiry($order) {
    $transaction_order_id = (string) $order->get_meta('MONEYSPACE_TRANSACTION_ORDERID', true);
    if ('' === $transaction_order_id) {
        return array('status' => '', 'raw' => null, 'error' => 'no_transaction');
    }

    $ms_secret_id = moneyspace_get_secret_id();
    $ms_secret_key = moneyspace_get_secret_key();
    $payload = function_exists('moneyspace_jwt_encode')
        ? moneyspace_jwt_encode(array('secretId' => $ms_secret_id, 'orderId' => $transaction_order_id), $ms_secret_key)
        : '';

    $response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_INQUIRY), array(
        'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
        'method' => 'POST',
        'timeout' => 120,
        'body' => wp_json_encode(array('payload' => $payload)),
    ));

    if (is_wp_error($response)) {
        return array('status' => '', 'raw' => null, 'error' => 'http');
    }

    $status_obj = json_decode(wp_remote_retrieve_body($response));
    if (empty($status_obj) || !is_object($status_obj)) {
        return array('status' => '', 'raw' => $status_obj, 'error' => 'invalid');
    }

    return array(
        'status' => isset($status_obj->orderStatus) ? strtoupper((string) $status_obj->orderStatus) : '',
        'raw'    => $status_obj,
        'error'  => '',
    );
}

/**
 * Void the order's TrueMoney Wallet transaction at MoneySpace, but only after
 * MoneySpace confirms it was not paid.
 *
 * @param WC_Order $order Order.
 * @return string voided, paid (not voided), unknown (status could not be
 *                confirmed, not voided), skipped (no transaction) or failed.
 */
function moneyspace_tmw_void_transaction($order) {
    if (!$order) {
        return 'skipped';
    }

    $transaction_order_id = $order->get_meta('MONEYSPACE_TRANSACTION_ORDERID', true);
    if (empty($transaction_order_id)) {
        return 'skipped';
    }

    $paid_statuses = array('PAY_SUCCESS', 'CAPTURED');
    if (in_array($order->get_meta('MONEYSPACE_PAYMENT_STATUS', true), $paid_statuses, true)) {
        return 'paid';
    }

    // The local status can be out of date: ask MoneySpace before voiding.
    $inquiry = moneyspace_tmw_inquiry($order);
    if ('' !== $inquiry['error']) {
        $order->add_order_note('MoneySpace TrueMoney Wallet transaction ' . $transaction_order_id . ' was not voided because its payment status could not be confirmed. Please check it in the MoneySpace dashboard.');
        return 'unknown';
    }
    if (in_array($inquiry['status'], $paid_statuses, true)) {
        $order->update_meta_data('MONEYSPACE_PAYMENT_STATUS', $inquiry['status']);
        $order->save();
        return 'paid';
    }

    $ms_secret_id = moneyspace_get_secret_id();
    $ms_secret_key = moneyspace_get_secret_key();

    $payload = function_exists('moneyspace_jwt_encode')
        ? moneyspace_jwt_encode(array('secretId' => $ms_secret_id, 'orderId' => $transaction_order_id), $ms_secret_key)
        : '';

    $response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_VOID), array(
        'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
        'method' => 'POST',
        'timeout' => 120,
        'body' => wp_json_encode(array('payload' => $payload)),
    ));

    if (is_wp_error($response)) {
        return 'failed';
    }

    $body = wp_remote_retrieve_body($response);
    $json = json_decode($body);
    return (isset($json->status) && (int) $json->status === 200) ? 'voided' : 'failed';
}

/**
 * Minutes after OTP confirmation at which a still-pending TrueMoney Wallet
 * payment is checked again. The last check happens before WooCommerce
 * cancels unpaid orders (hold stock, 60 minutes by default).
 *
 * @return int[]
 */
function moneyspace_tmw_recheck_delays() {
    return array_map('absint', (array) apply_filters('moneyspace_tmw_recheck_delays', array(2, 5, 10, 20)));
}

/**
 * Schedule a status re-check for a TrueMoney Wallet order that MoneySpace
 * still reports as pending.
 *
 * @param int $order_id Order ID.
 * @param int $attempt  1-based attempt number.
 * @return bool Whether a check was scheduled.
 */
function moneyspace_tmw_schedule_recheck($order_id, $attempt = 1) {
    $delays = moneyspace_tmw_recheck_delays();
    $attempt = (int) $attempt;
    if ($attempt < 1 || $attempt > count($delays)) {
        return false;
    }

    $args = array((int) $order_id, $attempt);
    if (!wp_next_scheduled('moneyspace_tmw_recheck', $args)) {
        wp_schedule_single_event(time() + $delays[$attempt - 1] * MINUTE_IN_SECONDS, 'moneyspace_tmw_recheck', $args);
    }
    return true;
}

/**
 * WP-Cron: check a pending TrueMoney Wallet payment again.
 *
 * @param int $order_id Order ID.
 * @param int $attempt  Attempt number.
 * @return void
 */
function moneyspace_tmw_recheck_order($order_id, $attempt = 1) {
    $order = wc_get_order($order_id);
    if (!$order || MONEYSPACE_ID_TMW !== $order->get_payment_method() || !$order->needs_payment()) {
        return;
    }

    $result = moneyspace_tmw_resolve_status($order);
    if (null === $result['status'] || 'pending' === $result['status']) {
        moneyspace_tmw_schedule_recheck($order_id, (int) $attempt + 1);
    }
}

/**
 * Before WooCommerce cancels an unpaid TrueMoney Wallet order, ask MoneySpace
 * whether it was paid. Paid orders are marked paid instead of cancelled; orders
 * whose status cannot be confirmed are kept for the next run.
 *
 * @param bool     $cancel Whether WooCommerce will cancel the order.
 * @param WC_Order $order  Order.
 * @return bool
 */
function moneyspace_tmw_filter_cancel_unpaid_order($cancel, $order) {
    if (!$cancel || !$order || !defined('MONEYSPACE_ID_TMW') || MONEYSPACE_ID_TMW !== $order->get_payment_method()) {
        return $cancel;
    }
    if ('' === (string) $order->get_meta('MONEYSPACE_TRANSACTION_ORDERID', true)) {
        return $cancel; // OTP step never started: nothing to check.
    }

    $result = moneyspace_tmw_resolve_status($order);
    return 'pending' === $result['status'];
}

add_action('moneyspace_tmw_recheck', 'moneyspace_tmw_recheck_order', 10, 2);
add_filter('woocommerce_cancel_unpaid_order', 'moneyspace_tmw_filter_cancel_unpaid_order', 10, 2);

function moneyspace_array_select_keys(array $select_keys, array $array_source) {
    $result = array();
    foreach ($array_source as $key => $value) {
        if (in_array($key, $select_keys)) {
            $result[$key] = $value;
        }
    }

    return $result;
}

/**
 * Mark a legacy-API (Card / QR PromptPay / Installment) order as paid:
 * set its configured "order status if success", reduce stock, and record
 * the paid amount/status meta. Shared by view/process-payment.php (the
 * customer's own return-URL redirect) and view/check-payment.php (browser
 * polling for QR) so both paths apply the exact same logic in-process,
 * instead of view/check-payment.php firing an unreliable self-referential
 * wp_remote_post() loopback to trigger process-payment.php's copy of it.
 *
 * @param \WC_Order $order
 * @param string $payment_type One of 'Card', 'Qrnone', 'Installment'.
 * @param object $status_obj Decoded status object with ->status / ->amount.
 * @return bool True if the order was found and updated.
 */
/**
 * Text from the locale constants in includes/th.php / eng.php.
 *
 * @param string $constant Constant name.
 * @param string $fallback English text when the constant is missing.
 * @return string
 */
function moneyspace_text($constant, $fallback) {
    return defined($constant) ? (string) constant($constant) : $fallback;
}

/**
 * Notice when a customer's cancel request could not be completed.
 *
 * @return string
 */
function moneyspace_cancel_failed_notice() {
    return moneyspace_text('MONEYSPACE_CANCEL_ORDER_FAILED', 'We could not cancel your order right now. Please try again or contact the store.');
}

/**
 * WooCommerce's "Your order was cancelled." notice text (translated by WooCommerce).
 *
 * @return string
 */
function moneyspace_order_cancelled_notice() {
    return __('Your order was cancelled.', 'woocommerce'); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own notice and translation.
}

/**
 * Where to send the customer once a QR order no longer needs payment.
 *
 * Cancelled orders go to the cart with WooCommerce's "Your order was cancelled."
 * notice (the order-received page would thank them for the order); any other
 * status goes to the order-received page.
 *
 * @param \WC_Order $order Order.
 * @return string Unescaped URL.
 */
function moneyspace_closed_order_url($order) {
    if (!$order->has_status('cancelled')) {
        return $order->get_checkout_order_received_url();
    }

    if (function_exists('WC') && WC()->session) {
        WC()->session->set('order_awaiting_payment', false);
        if (!wc_has_notice(moneyspace_order_cancelled_notice(), 'notice')) {
            wc_add_notice(moneyspace_order_cancelled_notice(), 'notice');
        }
    }

    return wc_get_cart_url();
}

/**
 * Show the plugin's cancel notices on the Cart block.
 *
 * The classic cart (shortcode) prints session notices; the Cart block does not,
 * so the customer would land on the cart with no word of the cancellation and
 * the notice would show up later on another page. Only these notices are taken
 * out of the session; other notices are left as they are.
 *
 * @param string $content Block HTML.
 * @return string
 */
function moneyspace_cart_block_cancel_notice($content) {
    if (!function_exists('WC') || !WC()->session) {
        return $content;
    }

    $ours = array(
        'notice' => moneyspace_order_cancelled_notice(),
        'error' => moneyspace_cancel_failed_notice(),
    );
    $notices = wc_get_notices();
    $html = '';
    foreach ($ours as $type => $text) {
        if (!wc_has_notice($text, $type)) {
            continue;
        }
        $notices[$type] = array_values(array_filter(
            $notices[$type],
            function ($notice) use ($text) {
                return $text !== (is_array($notice) ? $notice['notice'] : $notice);
            }
        ));
        $html .= wc_get_template_html('notices/' . $type . '.php', array('notices' => array(array('notice' => $text, 'data' => array()))));
    }
    if ('' === $html) {
        return $content;
    }
    wc_set_notices(array_filter($notices));

    return '<div class="woocommerce-notices-wrapper">' . $html . '</div>' . $content;
}
add_filter('render_block_woocommerce/cart', 'moneyspace_cart_block_cancel_notice');

function moneyspace_finalize_legacy_payment_success($order, $payment_type, $status_obj) {
    if (!$order) {
        return false;
    }

    // Already settled (e.g. completed by the merchant): nothing to finalize.
    if (!$order->needs_payment()) {
        return true;
    }

    $gateway_id = null;
    switch ($payment_type) {
        case 'Card':
            $gateway_id = MONEYSPACE_ID;
            break;
        case 'Qrnone':
            $gateway_id = MONEYSPACE_ID_QRPROM;
            break;
        case 'Installment':
            $gateway_id = MONEYSPACE_ID_INSTALLMENT;
            break;
        default:
            return false;
    }

    $gateway = WC_Payment_Gateways::instance()->payment_gateways()[$gateway_id] ?? null;
    if (!$gateway) {
        return false;
    }

    $order_id = $order->get_id();
    $order_select = $gateway->settings['order_status_if_success'] ?? '';
    $stock_setting = $gateway->settings['ms_stock_setting'] ?? '';

    if (empty($order_select)) {
        $order->update_status('wc-processing');
    } else {
        $order->update_status($order_select);
    }

    if ($stock_setting != 'Disable') {
        wc_reduce_stock_levels($order_id);
    }

    update_post_meta($order_id, 'MONEYSPACE_PAYMENT_PAID', $status_obj->amount ?? '');
    update_post_meta($order_id, 'MONEYSPACE_PAYMENT_STATUS', $status_obj->status ?? '');

    return true;
}

function moneyspace_wc_renaming_order_status( $order_statuses ) {
    foreach ( $order_statuses as $key => $status ) {
        if ( 'wc-completed' === $key ) {
            $order_statuses['wc-completed'] = MONEYSPACE_ORDER_STATUS_COMPLETED;
        }
    }
    return $order_statuses;
}

function moneyspace_update_order_status($order) {

    if ($order) {
        $payment_gateway_id = MONEYSPACE_ID;
        $payment_gateway_qr_id = MONEYSPACE_ID_QRPROM;
        $payment_gateway_installment_id = MONEYSPACE_ID_INSTALLMENT;
    
        $payment_gateways = WC_Payment_Gateways::instance();
        $payment_gateway = $payment_gateways->payment_gateways()[$payment_gateway_id];
        $payment_gateway_qr = $payment_gateways->payment_gateways()[$payment_gateway_qr_id];
        $payment_gateway_installment = $payment_gateways->payment_gateways()[$payment_gateway_installment_id];
    
        $ms_secret_id = moneyspace_get_secret_id();
        $ms_secret_key = moneyspace_get_secret_key();
        $ms_stock_setting = $payment_gateway->settings['ms_stock_setting'];
    
        $ms_order_select = $payment_gateway->settings['order_status_if_success'];
        $ms_order_select_qr = $payment_gateway_qr->settings['order_status_if_success'];
        $ms_order_select_installment = $payment_gateway_installment->settings['order_status_if_success'];

        $MNS_transaction_orderid = get_post_meta($order->get_id(), 'MNS_transaction_orderid', true);
        $MNS_PAYMENT_TYPE = get_post_meta($order->get_id(), 'MNS_PAYMENT_TYPE', true);
        $check_orderid = wp_remote_post(MONEYSPACE_API_URL_CHECK, array(
            'method' => 'POST',
            'timeout' => 120,
            'body' => array(
                'secret_id' => $ms_secret_id,
                'secret_key' => $ms_secret_key,
                'order_id' => $MNS_transaction_orderid,
            )
        ));
    
        if (!is_wp_error($check_orderid)) {
            $json_status = json_decode($check_orderid["body"]);
            
            // Add safety check for API response
            if (empty($json_status) || !is_array($json_status) || !isset($json_status[0])) {
                return false;
            }
            
            // Access the order data using proper property notation
            $response_data = $json_status[0];
            $ms_status = isset($response_data->{'order id'}) ? $response_data->{'order id'} : null;
            
            // Additional safety check for order status
            if (empty($ms_status)) {
                return false;
            }
    
            moneyspace_cancel_payment($order->get_id(), $payment_gateway);
    
            if (isset($ms_status->status) && $ms_status->status == "Pay Success") {
    
                if($MNS_PAYMENT_TYPE == "Card"){
    
                    if(empty($ms_order_select)){
                        $order->update_status("wc-processing");
                    }else{
                        $order->update_status($ms_order_select);
                    }
                }else if($MNS_PAYMENT_TYPE == "Qrnone"){
    
                    if(empty($ms_order_select_qr)){
                        $order->update_status("wc-processing");
                    }else{
                        $order->update_status($ms_order_select_qr);
                    }
                } else if($MNS_PAYMENT_TYPE == "Installment"){
    
                    if(empty($ms_order_select_installment)){
                        $order->update_status("wc-processing");
                    }else{
                        $order->update_status($ms_order_select_installment);
                    }
                }
    
                if ($ms_stock_setting != "Disable") {
                    wc_reduce_stock_levels($order->get_id());
                }
                update_post_meta($order->get_id(), 'MNS_PAYMENT_PAID', $ms_status->amount);
                update_post_meta($order->get_id(), 'MNS_PAYMENT_STATUS', $ms_status->status);
            } else if ($ms_status->status == "Cancel") {
                $order->update_status("wc-cancelled");
            }
        } else {
            
        }
    } else {

    }
}

function moneyspace_cancel_payment($order_id, $payment_gateway)
{
    $MNS_transaction = get_post_meta($order_id, 'MNS_transaction', true);

    $ms_secret_id = moneyspace_get_secret_id();
    $ms_secret_key = moneyspace_get_secret_key();
    // trigger kill transaction id
    $call_cancel = wp_remote_post(MONEYSPACE_CANCEL_TRANSACTION, array(
        'method' => 'POST',
        'timeout' => 120,
        'body' => array(
            'secret_id' => $ms_secret_id,
            'secret_key' => $ms_secret_key,
            'transaction_ID' => $MNS_transaction,
        )
    ));

    $json_status = json_decode($call_cancel["body"]);
    if($json_status[0]->status == "success")
    {
        // TODO
    }
}

?>