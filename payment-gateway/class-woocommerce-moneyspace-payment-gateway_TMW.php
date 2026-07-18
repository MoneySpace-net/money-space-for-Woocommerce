<?php

namespace MoneySpace\Payments;
if ( !defined( 'ABSPATH')) exit;

use WC_Payment_Gateway;
use WC_Payment_Gateways;
use MoneySpace\Mslogs;

/**
 * WC MoneySpace TrueMoney Wallet (TMW) Gateway Class.
 *
 * Integrates the MoneySpace Direct Payment API v2 (JWT-based) for
 * TrueMoney Wallet payments: create payment token -> get payment
 * options -> do payment -> submit OTP. Unlike Cards/QR/Installment,
 * TMW's do-payment response does not return a browsable hosted page
 * to redirect the customer to (its "data" field is the raw
 * e-wallet/submit-otp API endpoint) - the OTP step is rendered and
 * driven from this receipt page via AJAX instead.
 *
 * @see https://docs.moneyspace.net/document#tag/direct-payment/post/merchantapi/v2/api/payment/create/tmw
 * @see https://docs.moneyspace.net/guides/payment-token/how-to-generate
 */
class MNS_Payment_Gateway_TMW extends WC_Payment_Gateway {

    use MNS_Payment_Gateway_Common;

    public $domain;
    public $instructions;
    private $logger;

    public function __construct() {
        $this->logger = wc_get_logger();
        $this->domain = 'money-space';

        $this->id = MONEYSPACE_ID_TMW;
        $this->title = $this->get_option( 'title' );
        $this->icon = apply_filters('moneyspace_gateway_icon', MONEYSPACE_LOGO_TMW, '');
        $this->method_title = MONEYSPACE_METHOD_TITLE . " ( TrueMoney Wallet )";
        $this->method_description = defined('MONEYSPACE_DESCRIPTION_TMW') ? MONEYSPACE_DESCRIPTION_TMW : 'Pay with TrueMoney Wallet';
        $this->has_fields = true;

        $this->init_form_fields();
        $this->init_settings();

        $this->enabled = $this->get_option('enabled');
        $this->description = $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_page'));
        add_action('woocommerce_receipt_' . $this->id, array($this, 'paymentgateway_form'), 10, 1);

        add_action('wp_ajax_moneyspace_tmw_submit_otp', array($this, 'ajax_submit_otp'));
        add_action('wp_ajax_nopriv_moneyspace_tmw_submit_otp', array($this, 'ajax_submit_otp'));
        add_action('wp_ajax_moneyspace_tmw_resend_otp', array($this, 'ajax_resend_otp'));
        add_action('wp_ajax_nopriv_moneyspace_tmw_resend_otp', array($this, 'ajax_resend_otp'));

        // Clean up dangling MoneySpace-side transactions when an order is
        // cancelled before the customer finishes the OTP step - covers both
        // manual cancellation and WooCommerce's pending-order auto-cancel.
        add_action('woocommerce_order_status_cancelled', array($this, 'maybe_void_on_cancel'));
    }

    public function init_form_fields() {
        $this->form_fields = array(
            'header_setting' => array(
                'title' => moneyspace_set_title_html(MONEYSPACE_FORM_FIELD_HEADER_SETTING),
                'type' => 'title'
            ),
            'enabled' => array(
                'title' => MONEYSPACE_FORM_FIELD_ENABLE,
                'type' => 'checkbox',
                'label' => MONEYSPACE_FORM_FIELD_ENABLE_LABEL,
                'default' => 'no'
            ),
            'title' => array(
                'title' => __('Title', 'money-space'),
                'type' => 'text',
                'description' => __('This controls the title which the user sees during checkout.', 'money-space'),
                'default' => defined('MONEYSPACE_PAY_TMW') ? MONEYSPACE_PAY_TMW : 'TrueMoney Wallet',
                'desc_tip' => true,
            ),
            'moneyspace_global_settings_link' => array(
                'title' => sprintf(
                    MONEYSPACE_GLOBAL_SETTINGS_LINK_NOTICE,
                    '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=moneyspace' ) ) . '">',
                    '</a>'
                ),
                'type' => 'title'
            ),
            'order_status_if_success' => array(
                'title' => MONEYSPACE_FORM_FIELD_SET_ORDER_STATUS,
                'type' => 'select',
                'class' => 'wc-enhanced-select',
                'default' => 'wc-completed',
                'desc_tip' => true,
                'options' => wc_get_order_statuses()
            ),
            'description' => array(
                'title' => MONEYSPACE_FORM_FIELD_DESCRIPTION,
                'type' => 'textarea',
                'default' => '',
                'desc_tip' => true
            ),
            'fee_setting' => array(
                'title' => MONEYSPACE_FEE_HEADER,
                'type' => 'select',
                'class' => 'wc-enhanced-select',
                'default' => 'store',
                'desc_tip' => true,
                'options' => ["store" => MONEYSPACE_FEE_INCLUDE, "customer" => MONEYSPACE_FEE_EXCLUDE],
            ),
            'ms_stock_setting' => array(
                'title' => MONEYSPACE_STOCKSETTING_HEAD,
                'type' => 'select',
                'class' => 'wc-enhanced-select',
                'default' => 'Enable',
                'desc_tip' => true,
                'options' => ["Disable" => MONEYSPACE_STOCKSETTING_DISABLE, "Enable" => MONEYSPACE_STOCKSETTING_ENABLE]
            ),
        );
    }

    public function payment_fields() {
        if ($description = $this->get_description()) {
            echo wp_kses_post(wpautop(wptexturize($description)));
        }

        // Nonce to protect classic-checkout form submission (WooCommerce Blocks uses REST auth instead).
        wp_nonce_field( 'moneyspace_tmw_process_payment', 'moneyspace_tmw_nonce' );
        ?>
        <p class="form-row form-row-wide">
            <label for="moneyspace_tmw_phone"><?php echo esc_html(defined('MONEYSPACE_TMW_PHONE_LABEL') ? MONEYSPACE_TMW_PHONE_LABEL : 'TrueMoney Wallet phone number'); ?> <span class="required">*</span></label>
            <input type="tel" class="input-text" id="moneyspace_tmw_phone" name="moneyspace_tmw_phone" maxlength="10" pattern="[0-9]{10}" placeholder="0812345678" />
        </p>
        <?php
    }

    /**
     * Process the payment and return the result.
     *
     * @param int $order_id
     * @return array
     */
    public function process_payment($order_id) {

        $order = wc_get_order($order_id);
        $is_error = false;

        // WooCommerce Blocks uses REST API with its own authentication; classic checkout needs nonce verification.
        $is_rest_request = defined('REST_REQUEST') && REST_REQUEST;

        if (!$is_rest_request) {
            $valid_nonce = false;
            if ( isset( $_POST['moneyspace_tmw_nonce'] ) ) {
                $valid_nonce = wp_verify_nonce( sanitize_key( $_POST['moneyspace_tmw_nonce'] ), 'moneyspace_tmw_process_payment' );
            }
            if ( ! $valid_nonce && isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
                $valid_nonce = wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) ), 'woocommerce-process_checkout' );
            }

            if ( ! $valid_nonce ) {
                wc_add_notice( __( 'Security check failed. Please try again.', 'money-space' ), 'error' );
                return array(
                    'result'   => 'failure',
                    'messages' => 'Security check failed',
                );
            }
        }

        // Read phone number from either WooCommerce Blocks payment_data or classic $_POST.
        $phone = '';
        $payment_data = filter_input( INPUT_POST, 'payment_data', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );
        if ( is_array( $payment_data ) && isset( $payment_data['moneyspace_tmw_phone'] ) ) {
            $phone = sanitize_text_field( $payment_data['moneyspace_tmw_phone'] );
        }
        if (empty($phone)) {
            $phone = isset( $_POST['moneyspace_tmw_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['moneyspace_tmw_phone'] ) ) : '';
        }
        $phone = preg_replace('/\D/', '', $phone);

        if (!preg_match('/^[0-9]{10}$/', $phone) && !$is_error) {
            wc_add_notice(defined('MONEYSPACE_TMW_NOTICE_PHONE_INVALID') ? MONEYSPACE_TMW_NOTICE_PHONE_INVALID : 'Please enter a valid 10-digit TrueMoney Wallet phone number', 'error');
            $is_error = true;
        }

        if (get_woocommerce_currency() != "THB" && !$is_error) {
            wc_add_notice(MONEYSPACE_NOTICE_CURRENCY, 'error');
            $is_error = true;
        }

        if ($is_error) {
            return array(
                'result' => 'failure',
                'messages' => 'Error : invalid payment data',
            );
        }

        delete_post_meta($order_id, 'MONEYSPACE_TRANSACTION');
        delete_post_meta($order_id, 'MONEYSPACE_QR_URL');
        update_post_meta($order_id, 'MONEYSPACE_PAYMENT_TYPE', "Tmw");
        update_post_meta($order_id, 'MONEYSPACE_TMW_PHONE', $phone);

        return $this->_process_external_payment($order);
    }

    public function paymentgateway_form($order_id) {

        $payment_gateways = WC_Payment_Gateways::instance();
        $payment_gateway = $payment_gateways->payment_gateways()[MONEYSPACE_ID_TMW];
        $ms_order_select = $payment_gateway->settings['order_status_if_success'];
        $fee_opt = $payment_gateway->settings['fee_setting'];
        $ms_fee_type = ($fee_opt === 'customer') ? 'EXCLUDE' : 'INCLUDE';

        $ms_secret_id = moneyspace_get_secret_id();
        $ms_secret_key = moneyspace_get_secret_key();
        $ms_time = gmdate("YmdHis");

        $order = wc_get_order($order_id);
        $items = $order->get_items();
        $order_amount = round($order->get_total(), 2);
        $items_msg = moneyspace_set_item_message($items);
        $phone = get_post_meta($order_id, 'MONEYSPACE_TMW_PHONE', true);

        $return_url = add_query_arg(
            'key',
            $order->get_order_key(),
            trailingslashit(get_site_url()) . 'process/payment/' . $order_id
        );
        $return_url = wp_nonce_url( $return_url, 'moneyspace_process_payment', 'ms_nonce' );

        $error_list = array("wc-failed", "wc-cancelled", "wc-refunded");
        if (in_array($ms_order_select, $error_list)) {
            echo esc_html("Error : " . MONEYSPACE_NOTICE_ERROR_CONTINUE);
            return;
        }

        $ms_order_id = $order_id . "MS" . $ms_time;

        // The Direct Payment API v2 rejects "special characters" (currency symbols,
        // parentheses, etc.) in description - unlike the legacy v1 API used by the
        // other gateways. Keep letters (any language), numbers, spaces and basic
        // punctuation only.
        $ms_description = preg_replace( "/<br>|\n/", " ", $items_msg );
        $ms_description = preg_replace( '/[^\p{L}\p{N}\s\.\,\-]/u', '', $ms_description );
        $ms_description = trim( preg_replace( '/\s+/', ' ', $ms_description ) );
        if ($ms_description === '') {
            $ms_description = 'Order ' . $order_id;
        }

        $claims = array(
            'secretId' => $ms_secret_id,
            'orderId' => $ms_order_id,
            'amount' => (string) $order_amount,
            'tokenize' => false,
            'capture' => false,
            'description' => $ms_description,
            'agreement' => '1',
            'customer' => array(
                'firstname' => $order->get_billing_first_name(),
                'lastname' => $order->get_billing_last_name(),
                'email' => $order->get_billing_email(),
                // Billing phone can be empty depending on checkout field settings; the API
                // rejects an empty/invalid phone even at the create step, so fall back to
                // the already-validated TMW wallet phone number.
                'phone' => $order->get_billing_phone() ?: $phone,
                'message' => 'Order ID#' . $order_id,
                'address' => $order->get_billing_address_1() . " " . $order->get_billing_address_2() . " " . $order->get_billing_city() . " " . $order->get_billing_postcode(),
            ),
            'url' => array(
                'success' => $return_url,
                'fail' => $return_url,
            ),
        );

        $payload = moneyspace_jwt_encode($claims, $ms_secret_key);

        $create_response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_CREATE), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('payload' => $payload)),
        ));

        if (is_wp_error($create_response)) {
            (new Mslogs())->insert($create_response->get_error_message(), 5, 'Create Transaction TMW (HTTP error)', gmdate("Y-m-d H:i:s"), $ms_order_id);
            wc_add_notice(MONEYSPACE_NOTICE_ERROR_SETUP, 'error');
            return;
        }

        $create_body = wp_remote_retrieve_body($create_response);
        (new Mslogs())->insert($create_body, 5, 'Create Transaction TMW', gmdate("Y-m-d H:i:s"), $ms_order_id);
        $create_json = json_decode($create_body);

        if (empty($create_json) || !isset($create_json->status) || $create_json->status != 200 || empty($create_json->token)) {
            $error_message = isset($create_json->message) ? $create_json->message : MONEYSPACE_NOTICE_ERROR_SETUP;
            wc_add_notice(esc_html($error_message), 'error');
            return;
        }

        $token = $create_json->token;

        // Persist the orderId used to sign this JWT so status inquiry can look it up later.
        update_post_meta($order_id, 'MONEYSPACE_TRANSACTION_ORDERID', $ms_order_id);
        update_post_meta($order_id, 'MONEYSPACE_TMW_TOKEN', $token);

        // Fetch payment options for logging / future channel validation (per documented flow).
        $options_response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_OPTIONS), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('token' => $token)),
        ));

        if (!is_wp_error($options_response)) {
            (new Mslogs())->insert(wp_remote_retrieve_body($options_response), 5, 'Get Payment Options TMW', gmdate("Y-m-d H:i:s"), $ms_order_id);
        }

        $do_payment_response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_DO_PAYMENT), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array(
                'token' => $token,
                'bankProvider' => 'TMW',
                'payType' => 'TMW_CASH',
                'feeType' => $ms_fee_type,
                'data' => array('phoneNo' => $phone),
            )),
        ));

        if (is_wp_error($do_payment_response)) {
            (new Mslogs())->insert($do_payment_response->get_error_message(), 5, 'Do Payment TMW (HTTP error)', gmdate("Y-m-d H:i:s"), $ms_order_id);
            wc_add_notice(MONEYSPACE_NOTICE_ERROR_SETUP, 'error');
            return;
        }

        $do_payment_body = wp_remote_retrieve_body($do_payment_response);
        (new Mslogs())->insert($do_payment_body, 5, 'Do Payment TMW', gmdate("Y-m-d H:i:s"), $ms_order_id);
        $do_payment_json = json_decode($do_payment_body);

        if (empty($do_payment_json) || !isset($do_payment_json->status) || $do_payment_json->status != 200 || empty($do_payment_json->token)) {
            $error_message = isset($do_payment_json->message) ? $do_payment_json->message : MONEYSPACE_NOTICE_ERROR_SETUP;
            wc_add_notice(esc_html($error_message), 'error');
            return;
        }

        // This token is distinct from the create-step token; it authenticates the
        // resend-otp / submit-otp calls only.
        update_post_meta($order_id, 'MONEYSPACE_TMW_OTP_TOKEN', $do_payment_json->token);

        $this->render_otp_form($order);
    }

    /**
     * Render the OTP entry step and drive resend-otp / submit-otp via AJAX,
     * since MoneySpace does not provide a hosted page to redirect to for TMW.
     */
    private function render_otp_form($order) {
        $order_id = $order->get_id();
        $ajax_url = admin_url('admin-ajax.php');
        $nonce = wp_create_nonce('moneyspace_tmw_otp');
        $order_key = $order->get_order_key();
        ?>
        <div id="moneyspace-tmw-otp">
            <h3><?php esc_html_e('Confirm your TrueMoney Wallet payment', 'money-space'); ?></h3>
            <p><?php esc_html_e('An OTP has been sent to your TrueMoney Wallet registered phone number.', 'money-space'); ?></p>
            <p class="form-row form-row-wide">
                <label for="moneyspace_tmw_otp_input"><?php esc_html_e('OTP code', 'money-space'); ?></label>
                <input type="tel" id="moneyspace_tmw_otp_input" maxlength="8" autocomplete="one-time-code" />
            </p>
            <p>
                <button type="button" id="moneyspace_tmw_otp_submit" class="button alt"><?php esc_html_e('Confirm Payment', 'money-space'); ?></button>
                <button type="button" id="moneyspace_tmw_otp_resend" class="button"><?php esc_html_e('Resend OTP', 'money-space'); ?></button>
            </p>
            <div id="moneyspace_tmw_otp_message" role="status"></div>
        </div>
        <script type="text/javascript">
        (function () {
            var ajaxUrl = <?php echo wp_json_encode( $ajax_url ); ?>;
            var nonce = <?php echo wp_json_encode( $nonce ); ?>;
            var orderId = <?php echo wp_json_encode( $order_id ); ?>;
            var orderKey = <?php echo wp_json_encode( $order_key ); ?>;

            var submitBtn = document.getElementById('moneyspace_tmw_otp_submit');
            var resendBtn = document.getElementById('moneyspace_tmw_otp_resend');
            var input = document.getElementById('moneyspace_tmw_otp_input');
            var message = document.getElementById('moneyspace_tmw_otp_message');

            function setMessage(text, isError) {
                message.textContent = text || '';
                message.style.color = isError ? '#b32d2e' : '#2e7d32';
            }

            function setBusy(isBusy) {
                submitBtn.disabled = isBusy;
                resendBtn.disabled = isBusy;
            }

            function post(action, extra) {
                var params = new URLSearchParams();
                params.set('action', action);
                params.set('nonce', nonce);
                params.set('order_id', orderId);
                params.set('order_key', orderKey);
                Object.keys(extra || {}).forEach(function (key) {
                    params.set(key, extra[key]);
                });

                return fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: params.toString(),
                }).then(function (res) { return res.json(); });
            }

            submitBtn.addEventListener('click', function () {
                var otp = (input.value || '').trim();
                if (!otp) {
                    setMessage(<?php echo wp_json_encode( __( 'Please enter the OTP.', 'money-space' ) ); ?>, true);
                    return;
                }

                setBusy(true);
                setMessage('');

                post('moneyspace_tmw_submit_otp', { otp: otp }).then(function (json) {
                    if (json && json.success && json.data && json.data.redirect) {
                        setMessage(<?php echo wp_json_encode( __( 'Payment confirmed, redirecting...', 'money-space' ) ); ?>, false);
                        window.location.href = json.data.redirect;
                        return;
                    }
                    setBusy(false);
                    setMessage((json && json.data && json.data.message) || <?php echo wp_json_encode( __( 'Invalid OTP, please try again.', 'money-space' ) ); ?>, true);
                }).catch(function () {
                    setBusy(false);
                    setMessage(<?php echo wp_json_encode( __( 'Network error, please try again.', 'money-space' ) ); ?>, true);
                });
            });

            var resendCooldown = 0;
            var resendTimer = null;
            var resendLabel = <?php echo wp_json_encode( __( 'Resend OTP', 'money-space' ) ); ?>;

            function tickResend() {
                resendCooldown -= 1;
                if (resendCooldown <= 0) {
                    clearInterval(resendTimer);
                    resendTimer = null;
                    resendBtn.disabled = false;
                    resendBtn.textContent = resendLabel;
                    return;
                }
                resendBtn.textContent = resendLabel + ' (' + resendCooldown + ')';
            }

            function startResendCooldown(seconds) {
                if (resendTimer) {
                    clearInterval(resendTimer);
                }
                resendCooldown = seconds;
                resendBtn.disabled = true;
                resendTimer = setInterval(tickResend, 1000);
                tickResend();
            }

            // The do-payment call already triggered the first OTP send, so start the
            // cooldown live as soon as the form renders instead of showing a static
            // "please wait" message the first time the customer clicks resend.
            startResendCooldown(60);

            resendBtn.addEventListener('click', function () {
                setBusy(true);
                setMessage('');

                post('moneyspace_tmw_resend_otp', {}).then(function (json) {
                    setBusy(false);
                    submitBtn.disabled = false;
                    if (json && json.success) {
                        setMessage((json.data && json.data.message) || <?php echo wp_json_encode( __( 'A new OTP has been sent.', 'money-space' ) ); ?>, false);
                        startResendCooldown(60);
                    } else {
                        var apiMessage = (json && json.data && json.data.message) || <?php echo wp_json_encode( __( 'Could not resend OTP.', 'money-space' ) ); ?>;
                        setMessage(apiMessage, true);
                        // Parse "...after 48 seconds" style messages to keep the countdown
                        // in sync with the real server-side rate limit instead of guessing.
                        var match = /after\s+(\d+)\s*second/i.exec(apiMessage);
                        if (match) {
                            startResendCooldown(parseInt(match[1], 10));
                        }
                    }
                }).catch(function () {
                    setBusy(false);
                    setMessage(<?php echo wp_json_encode( __( 'Network error, please try again.', 'money-space' ) ); ?>, true);
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * AJAX: verify the customer-entered OTP and finalize the order.
     */
    public function ajax_submit_otp() {
        check_ajax_referer('moneyspace_tmw_otp', 'nonce');

        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order_key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
        $otp = isset($_POST['otp']) ? sanitize_text_field(wp_unslash($_POST['otp'])) : '';
        $order = wc_get_order($order_id);

        if (!$order || !function_exists('moneyspace_can_access_order') || !moneyspace_can_access_order($order, $order_key)) {
            wp_send_json_error(array('message' => __('Invalid order.', 'money-space')));
        }

        if (!preg_match('/^[0-9]{4,8}$/', $otp)) {
            wp_send_json_error(array('message' => __('Please enter a valid OTP.', 'money-space')));
        }

        $otp_token = get_post_meta($order_id, 'MONEYSPACE_TMW_OTP_TOKEN', true);
        if (empty($otp_token)) {
            wp_send_json_error(array('message' => __('Payment session expired. Please try again.', 'money-space')));
        }

        $response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_SUBMIT_OTP), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('token' => $otp_token, 'otp' => $otp)),
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('message' => __('Network error, please try again.', 'money-space')));
        }

        $body = wp_remote_retrieve_body($response);
        (new Mslogs())->insert($body, 5, 'Submit OTP TMW', gmdate("Y-m-d H:i:s"), (string) $order_id);
        $json = json_decode($body);
        $status = isset($json->status) ? (int) $json->status : 0;

        if ($status === 200 || $status === 202) {
            $result = function_exists('moneyspace_tmw_resolve_status') ? moneyspace_tmw_resolve_status($order) : array('status' => null);

            if (in_array($result['status'], array('success', 'pending'), true)) {
                if ($result['status'] === 'success' && function_exists('WC') && WC() && WC()->cart) {
                    WC()->cart->empty_cart();
                }
                wp_send_json_success(array('redirect' => $order->get_checkout_order_received_url()));
            }

            wp_send_json_error(array('message' => __('Payment could not be confirmed. Please contact support.', 'money-space')));
        }

        $message = isset($json->message) ? $json->message : __('Invalid OTP, please try again.', 'money-space');
        wp_send_json_error(array('message' => $message));
    }

    /**
     * AJAX: request a new OTP for the current do-payment session.
     */
    public function ajax_resend_otp() {
        check_ajax_referer('moneyspace_tmw_otp', 'nonce');

        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order_key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
        $order = wc_get_order($order_id);

        if (!$order || !function_exists('moneyspace_can_access_order') || !moneyspace_can_access_order($order, $order_key)) {
            wp_send_json_error(array('message' => __('Invalid order.', 'money-space')));
        }

        $otp_token = get_post_meta($order_id, 'MONEYSPACE_TMW_OTP_TOKEN', true);
        if (empty($otp_token)) {
            wp_send_json_error(array('message' => __('Payment session expired. Please try again.', 'money-space')));
        }

        $response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_RESEND_OTP), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('token' => $otp_token)),
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('message' => __('Network error, please try again.', 'money-space')));
        }

        $body = wp_remote_retrieve_body($response);
        (new Mslogs())->insert($body, 5, 'Resend OTP TMW', gmdate("Y-m-d H:i:s"), (string) $order_id);
        $json = json_decode($body);
        $status = isset($json->status) ? (int) $json->status : 0;

        if ($status === 200) {
            wp_send_json_success(array('message' => __('A new OTP has been sent.', 'money-space')));
        }

        $message = isset($json->message) ? $json->message : __('Could not resend OTP.', 'money-space');
        wp_send_json_error(array('message' => $message));
    }

    /**
     * Fired on woocommerce_order_status_cancelled. Voids the MoneySpace-side
     * transaction if this order was paid via TMW and never completed, so it
     * doesn't linger as a dangling pending transaction on their end.
     */
    public function maybe_void_on_cancel($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() !== $this->id) {
            return;
        }

        if (function_exists('moneyspace_tmw_void_transaction')) {
            moneyspace_tmw_void_transaction($order);
        }
    }

}
