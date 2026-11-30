<?php

if ( ! defined( 'ABSPATH' ) ) exit;

$moneyspace_qr_time = get_post_meta($moneyspace_order_id, 'MONEYSPACE_QR_TIME', true);


$moneyspace_auto_cancel = $moneyspace_payment_gateway_qr->settings['auto_cancel'];
$moneyspace_auto_check_result_time = ! empty( $moneyspace_payment_gateway_qr->settings['auto_check_result_time'] )
    ? (int) $moneyspace_payment_gateway_qr->settings['auto_check_result_time']
    : 2000;
$moneyspace_enable_auto_check_result = $moneyspace_payment_gateway_qr->settings['enable_auto_check_result'];
$moneyspace_order_key = $moneyspace_order ? (string) $moneyspace_order->get_order_key() : '';
// Raw (unescaped) URL: it is JSON-encoded into inline JS below, so
// wp_nonce_url()'s &amp; encoding would break the query string.
$moneyspace_cancel_url = add_query_arg(
    array(
        'key'      => $moneyspace_order_key,
        'ms_nonce' => wp_create_nonce( 'moneyspace_cancel_' . $moneyspace_order_id ),
    ),
    trailingslashit( get_site_url() ) . 'ms/cancel/' . $moneyspace_order_id
);
// "Cancel order" button: same route, the order note says the customer cancelled.
$moneyspace_customer_cancel_url = add_query_arg( 'by', 'customer', $moneyspace_cancel_url );
$moneyspace_check_url = add_query_arg(
    'key',
    $moneyspace_order_key,
    get_site_url() . MONEYSPACE_CHECK_PAYMENT_STATUS . $moneyspace_order_id
);

?>
<div style="text-align: center;">
    <img type="image/jpeg" style="display: initial" src="data:image/png;base64,<?php echo esc_attr($moneyspace_image_qrprom); ?>"/>
    <br />
    <a id="qrnone1" href="data:image/png;base64,<?php echo esc_attr($moneyspace_image_qrprom); ?>" download="qrcode.png" target="_blank" rel="noopener">
        <?php echo esc_html('Download QR'); ?>
    </a>
    <p>
        <button type="button" id="moneyspace_qr_cancel" class="button moneyspace-cancel-order"><?php echo esc_html( moneyspace_text( 'MONEYSPACE_CANCEL_ORDER', 'Cancel order' ) ); ?></button>
    </p>
</div>

<?php

if(empty($moneyspace_auto_cancel)){
    $moneyspace_limit_time = 1200;
}else{
    $moneyspace_limit_time = $moneyspace_auto_cancel;
}
// Expiry as a Unix time in milliseconds: the browser counts down from it with
// its own clock, whatever its time zone.
$moneyspace_expires_ms = ( (int) $moneyspace_qr_time + (int) $moneyspace_limit_time ) * 1000;

wp_register_script('moneyspace-qrnone', '', array(), false, true);
wp_enqueue_script('moneyspace-qrnone');
wp_add_inline_script( 'moneyspace-qrnone','
var autoCheckIntervalMs = ' . $moneyspace_auto_check_result_time . ';
var cancelUrl = ' . wp_json_encode($moneyspace_cancel_url) . ';
var checkUrl = ' . wp_json_encode($moneyspace_check_url) . ';
var customerCancelUrl = ' . wp_json_encode($moneyspace_customer_cancel_url) . ';
var cancelConfirmText = ' . wp_json_encode( moneyspace_text( 'MONEYSPACE_CANCEL_ORDER_CONFIRM', 'Cancel this order?' ) ) . ';
var receivedUrl = ' . wp_json_encode($moneyspace_order->get_checkout_order_received_url()) . ';
var expiresAt = ' . $moneyspace_expires_ms . ';
var timerId = null;
var checkId = null;

// Stop the countdown and the status checks, then leave the page.
function leaveQrPage(url) {
    clearInterval(timerId);
    clearInterval(checkId);
    window.location = url;
}

function startTimer() {
    timerId = setInterval(function () {
        var distance = expiresAt - new Date().getTime();

        if (distance <= 0) {
            leaveQrPage(cancelUrl);
        } else {
            var minutes = Math.floor(distance / (1000 * 60));
            var seconds = Math.floor((distance % (1000 * 60)) / 1000);
            if (document.getElementById("showTime") !== null) {
                document.getElementById("showTime").innerHTML = ("QR Code จะหมดอายุในอีก "+minutes + " นาที " + seconds + " วินาที ");
            }
        }
    }, 1000);
}

function checkPayment() {
    checkId = setInterval(function() {
        if (expiresAt <= new Date().getTime()) {
            clearInterval(checkId);
            return;
        }
        fetch(checkUrl)
        .then(function(res) {
            return res.json();
        })
        .then(function(res) {
            if (res.status === "Pay Success") {
                leaveQrPage(res.process_url || receivedUrl);
            } else if (res.status === "Cancel") {
                // Cancelled on the MoneySpace side: the cancel route checks it
                // again and cancels the order.
                leaveQrPage(cancelUrl);
            } else if (res.redirect_url) {
                // The order no longer needs payment (paid or cancelled elsewhere).
                leaveQrPage(res.redirect_url);
            }
        })
        .catch(function() {});
    }, autoCheckIntervalMs);
}

// "Cancel order": if the QR was paid meanwhile, finish the payment instead;
// otherwise the cancel route checks with MoneySpace again and cancels.
var cancelButton = document.getElementById("moneyspace_qr_cancel");
if (cancelButton) {
    cancelButton.addEventListener("click", function () {
        if (!window.confirm(cancelConfirmText)) {
            return;
        }
        cancelButton.disabled = true;
        fetch(checkUrl)
        .then(function(res) {
            return res.json();
        })
        .then(function(res) {
            if (res.status === "Pay Success") {
                leaveQrPage(res.process_url || receivedUrl);
            } else if (res.redirect_url) {
                leaveQrPage(res.redirect_url);
            } else {
                leaveQrPage(customerCancelUrl);
            }
        })
        .catch(function() {
            leaveQrPage(customerCancelUrl);
        });
    });
}

startTimer();
var enableAutoCheckResult = "'.$moneyspace_enable_auto_check_result.'";
if (enableAutoCheckResult == "") {
    enableAutoCheckResult = "yes";
}

if (enableAutoCheckResult == "yes") {
    checkPayment();
}
');

?>