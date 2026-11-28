<?php

if ( ! defined( 'ABSPATH' ) ) exit;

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
 * Get the MoneySpace API credentials from the card gateway settings.
 *
 * Reads the registered gateways rather than only the enabled ones, so the
 * credentials are found even when the card payment method is turned off.
 *
 * @return array{secret_id: string, secret_key: string}
 */
function moneyspace_get_credentials() {
    $credentials = array(
        'secret_id'  => '',
        'secret_key' => '',
    );

    if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
        return $credentials;
    }

    $gateway_id = defined( 'MONEYSPACE_ID' ) ? MONEYSPACE_ID : 'moneyspace';
    $gateways   = WC_Payment_Gateways::instance()->payment_gateways();
    if ( empty( $gateways[ $gateway_id ] ) || ! is_array( $gateways[ $gateway_id ]->settings ) ) {
        return $credentials;
    }

    $settings = $gateways[ $gateway_id ]->settings;
    foreach ( array_keys( $credentials ) as $field ) {
        $credentials[ $field ] = isset( $settings[ $field ] ) ? trim( (string) $settings[ $field ] ) : '';
    }

    return $credentials;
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

function moneyspace_array_select_keys(array $select_keys, array $array_source) {
    $result = array();
    foreach ($array_source as $key => $value) {
        if (in_array($key, $select_keys)) {
            $result[$key] = $value;
        }
    }

    return $result;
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
    
        $ms_secret_id = $payment_gateway->settings['secret_id'];
        $ms_secret_key = $payment_gateway->settings['secret_key'];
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

    $ms_secret_id = $payment_gateway->settings['secret_id'];
    $ms_secret_key = $payment_gateway->settings['secret_key'];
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