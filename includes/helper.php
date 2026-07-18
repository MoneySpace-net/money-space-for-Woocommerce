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
 * Remove sensitive payment data from arrays before logging
 * PCI DSS compliance - never log full card numbers or CVV
 */
function moneyspace_filter_sensitive_data($data) {
    $sensitive_keys = [
        'cardNumber', 'cardnumber', 'card_number',
        'cardCVV', 'cardcvv', 'cvv', 'cvc', 'security_code',
        'card_cvv', 'card_cvc',
        'secret_id', 'secret_key'
    ];
    
    return array_diff_key($data, array_flip($sensitive_keys));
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

    $order_id = $order->get_id();
    $payment_gateways = WC_Payment_Gateways::instance()->payment_gateways();
    $moneyspace_gw = $payment_gateways[MONEYSPACE_ID] ?? null;
    $tmw_gw = $payment_gateways[MONEYSPACE_ID_TMW] ?? null;

    if (!$moneyspace_gw || !$tmw_gw) {
        return array('status' => null, 'raw' => null);
    }

    $ms_secret_id = $moneyspace_gw->settings['secret_id'] ?? '';
    $ms_secret_key = $moneyspace_gw->settings['secret_key'] ?? '';
    $order_select_tmw = $tmw_gw->settings['order_status_if_success'] ?? '';
    $tmw_stock_setting = $tmw_gw->settings['ms_stock_setting'] ?? '';

    $transaction_order_id = get_post_meta($order_id, 'MONEYSPACE_TRANSACTION_ORDERID', true);

    $payload = function_exists('moneyspace_jwt_encode')
        ? moneyspace_jwt_encode(array('secretId' => $ms_secret_id, 'orderId' => $transaction_order_id), $ms_secret_key)
        : '';

    $response = wp_remote_post(MONEYSPACE_API_URL_V2_INQUIRY, array(
        'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
        'method' => 'POST',
        'timeout' => 120,
        'body' => wp_json_encode(array('payload' => $payload)),
    ));

    if (is_wp_error($response)) {
        return array('status' => null, 'raw' => null);
    }

    $status_obj = json_decode(wp_remote_retrieve_body($response));
    $order_status = isset($status_obj->orderStatus) ? $status_obj->orderStatus : '';

    if (in_array($order_status, array('PAY_SUCCESS', 'CAPTURED'), true)) {
        $wc_status = empty($order_select_tmw) ? 'wc-processing' : $order_select_tmw;
        $order->update_status($wc_status);
        if ($tmw_stock_setting != 'Disable') {
            wc_reduce_stock_levels($order_id);
        }
        update_post_meta($order_id, 'MONEYSPACE_PAYMENT_PAID', $status_obj->amount ?? '');
        update_post_meta($order_id, 'MONEYSPACE_PAYMENT_STATUS', $order_status);
        return array('status' => 'success', 'raw' => $status_obj);
    }

    if (in_array($order_status, array('PENDING', 'PENDING_CAPTURED'), true)) {
        $order->update_status('wc-pending');
        update_post_meta($order_id, 'MONEYSPACE_PAYMENT_STATUS', $order_status);
        return array('status' => 'pending', 'raw' => $status_obj);
    }

    if ($order_status === 'CANCELED') {
        $order->update_status('wc-cancelled');
        return array('status' => 'cancelled', 'raw' => $status_obj);
    }

    $order->add_order_note('MoneySpace TMW payment declined. Status: "' . $order_status . '"');
    $order->update_status('wc-failed');
    return array('status' => 'failed', 'raw' => $status_obj);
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