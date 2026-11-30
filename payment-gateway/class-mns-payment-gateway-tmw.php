<?php

namespace MoneySpace\Payments;
if ( !defined( 'ABSPATH')) exit;

use WC_Payment_Gateway;
use WC_Payment_Gateways;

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

    /**
     * How long an OTP session is reused when the payment page is reloaded.
     * MoneySpace accepts an OTP for 15 minutes; keep a minute of margin.
     */
    const OTP_SESSION_SECONDS = 840;

    /** Seconds before "Resend OTP" can be used after an OTP is sent. */
    const OTP_RESEND_COOLDOWN = 60;

    /** Seconds between the OTP page's order status checks. */
    const ORDER_STATUS_INTERVAL = 10;

    public $domain;
    public $instructions;

    public function __construct() {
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
        add_action('wp_ajax_moneyspace_tmw_order_status', array($this, 'ajax_order_status'));
        add_action('wp_ajax_nopriv_moneyspace_tmw_order_status', array($this, 'ajax_order_status'));
        add_action('wp_ajax_moneyspace_tmw_cancel', array($this, 'ajax_cancel_order'));
        add_action('wp_ajax_nopriv_moneyspace_tmw_cancel', array($this, 'ajax_cancel_order'));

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

        $order->delete_meta_data('MONEYSPACE_TRANSACTION');
        $order->delete_meta_data('MONEYSPACE_QR_URL');
        $order->update_meta_data('MONEYSPACE_PAYMENT_TYPE', 'Tmw');
        $order->update_meta_data('MONEYSPACE_TMW_PHONE', $phone);
        // A new checkout attempt starts a new OTP session on the payment page.
        $order->delete_meta_data('MONEYSPACE_TMW_OTP_TOKEN');
        $order->delete_meta_data('MONEYSPACE_TMW_OTP_SENT_AT');
        $order->save();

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
        $phone = (string) $order->get_meta('MONEYSPACE_TMW_PHONE', true);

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

        // Reloading the page must not send a new OTP: the code already sent by
        // SMS would stop working. Reuse the session while it is still valid.
        if (!$this->restart_requested($order) && $this->has_active_otp_session($order)) {
            $this->render_otp_form($order);
            return;
        }

        // Starting a new session: void the previous MoneySpace transaction first.
        $previous = $this->end_otp_session($order);
        if ('paid' === $previous) {
            // The earlier attempt was paid after all.
            moneyspace_tmw_resolve_status($order);
            wc_print_notice(esc_html(self::otp_text('MONEYSPACE_TMW_ALREADY_PAID', 'This order has already been paid.')), 'success');
            echo '<p><a class="button" href="' . esc_url($order->get_checkout_order_received_url()) . '">' . esc_html(self::otp_text('MONEYSPACE_TMW_VIEW_ORDER', 'View order')) . '</a></p>';
            return;
        }
        if ('unknown' === $previous) {
            // Never start a second payment while the first one may have gone through.
            wc_print_notice(esc_html(self::otp_text('MONEYSPACE_TMW_CHECK_LATER', 'We could not check your previous payment attempt. Please reload this page in a moment.')), 'error');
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
            wc_print_notice(MONEYSPACE_NOTICE_ERROR_SETUP, 'error');
            return;
        }

        $create_body = wp_remote_retrieve_body($create_response);
        $create_json = json_decode($create_body);

        if (empty($create_json) || !isset($create_json->status) || $create_json->status != 200 || empty($create_json->token)) {
            $error_message = isset($create_json->message) ? $create_json->message : MONEYSPACE_NOTICE_ERROR_SETUP;
            wc_print_notice(esc_html($error_message), 'error');
            return;
        }

        $token = $create_json->token;

        // Persist the orderId used to sign this JWT so status inquiry can look it up later.
        $order->update_meta_data('MONEYSPACE_TRANSACTION_ORDERID', $ms_order_id);
        $order->update_meta_data('MONEYSPACE_TMW_TOKEN', $token);
        $order->save();

        // Fetch payment options as part of the documented Direct Payment API flow.
        $options_response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_OPTIONS), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('token' => $token)),
        ));

        $do_payment_url = moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_DO_PAYMENT);
        $do_payment_response = wp_remote_post($do_payment_url, array(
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
            wc_print_notice(MONEYSPACE_NOTICE_ERROR_SETUP, 'error');
            return;
        }

        $do_payment_body = wp_remote_retrieve_body($do_payment_response);
        $do_payment_json = json_decode($do_payment_body);

        if (empty($do_payment_json) || !isset($do_payment_json->status) || $do_payment_json->status != 200 || empty($do_payment_json->token)) {
            $error_message = isset($do_payment_json->message) ? $do_payment_json->message : MONEYSPACE_NOTICE_ERROR_SETUP;
            wc_print_notice(esc_html($error_message), 'error');
            return;
        }

        // This token is distinct from the create-step token; it authenticates the
        // resend-otp / submit-otp calls only.
        $order->update_meta_data('MONEYSPACE_TMW_OTP_TOKEN', $do_payment_json->token);
        $order->update_meta_data('MONEYSPACE_TMW_OTP_SENT_AT', time());
        $order->save();

        $this->render_otp_form($order);
    }

    /**
     * Whether the order has an OTP session that can still be used.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function has_active_otp_session($order) {
        $token   = (string) $order->get_meta('MONEYSPACE_TMW_OTP_TOKEN', true);
        $sent_at = (int) $order->get_meta('MONEYSPACE_TMW_OTP_SENT_AT', true);

        return '' !== $token && $sent_at > 0 && (time() - $sent_at) < self::OTP_SESSION_SECONDS;
    }

    /**
     * Nonce action for the "Start payment again" link. It includes the current
     * MoneySpace order ID, so reloading an old restart link does nothing once
     * a new session has started.
     *
     * @param \WC_Order $order Order.
     * @return string
     */
    private static function restart_nonce_action($order) {
        return 'moneyspace_tmw_restart_' . $order->get_id() . '_' . (string) $order->get_meta('MONEYSPACE_TRANSACTION_ORDERID', true);
    }

    /**
     * Whether this page load comes from a valid "Start payment again" link.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function restart_requested($order) {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
        if (empty($_GET['ms_tmw_restart'])) {
            return false;
        }
        $nonce = isset($_GET['ms_tmw_nonce']) ? sanitize_text_field(wp_unslash($_GET['ms_tmw_nonce'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return '' !== $nonce && false !== wp_verify_nonce($nonce, self::restart_nonce_action($order));
    }

    /**
     * End the current OTP session: void its MoneySpace transaction (only if
     * MoneySpace confirms it was not paid) and forget the OTP token.
     *
     * @param \WC_Order $order Order.
     * @return string Result of moneyspace_tmw_void_transaction(): voided, paid,
     *                unknown, skipped or failed. The token is kept for paid/unknown.
     */
    private function end_otp_session($order) {
        $result = function_exists('moneyspace_tmw_void_transaction') ? moneyspace_tmw_void_transaction($order) : 'skipped';
        if ('paid' === $result || 'unknown' === $result) {
            return $result;
        }
        $order->delete_meta_data('MONEYSPACE_TMW_OTP_TOKEN');
        $order->delete_meta_data('MONEYSPACE_TMW_OTP_SENT_AT');
        $order->save();
        return $result;
    }

    /**
     * Text for the OTP step, from the locale constants in includes/th.php / eng.php.
     *
     * @param string $constant Constant name.
     * @param string $fallback English text when the constant is missing.
     * @return string
     */
    private static function otp_text($constant, $fallback) {
        return defined($constant) ? constant($constant) : $fallback;
    }

    /**
     * Phone number with the middle digits hidden, e.g. 092-xxx-8254.
     *
     * @param string $phone Phone number.
     * @return string
     */
    private static function mask_phone($phone) {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (strlen($digits) < 7) {
            return '';
        }
        return substr($digits, 0, 3) . '-xxx-' . substr($digits, -4);
    }

    /**
     * Turn a MoneySpace submit-otp / resend-otp error into what the customer
     * should do next.
     *
     * @param string $api_message Message from the API.
     * @return array{code: string, message: string, seconds?: int}
     */
    private static function classify_otp_error($api_message) {
        $text = strtolower((string) $api_message);

        // One wrong OTP invalidates it: the API requires a resend before the next try.
        if (false !== strpos($text, 'requested otp is invalid') || false !== strpos($text, 'otp input limit')) {
            return array(
                'code'    => 'resend_required',
                'message' => self::otp_text('MONEYSPACE_TMW_OTP_WRONG', 'Incorrect OTP. Press "Resend OTP" to get a new code, then enter the new code.'),
            );
        }

        if (false !== strpos($text, 'otp resend limit')) {
            return array(
                'code'    => 'restart',
                'message' => self::otp_text('MONEYSPACE_TMW_OTP_LIMIT', 'You have reached the OTP limit for this payment. Please start the payment again.'),
            );
        }

        if (false !== strpos($text, 'time to resend otp has expired') || false !== strpos($text, 'used or expired')) {
            return array(
                'code'    => 'restart',
                'message' => self::otp_text('MONEYSPACE_TMW_OTP_EXPIRED', 'This OTP has expired. Please start the payment again.'),
            );
        }

        if (preg_match('/after\s+(\d+)\s*second/', $text, $match)) {
            return array(
                'code'    => 'wait',
                'seconds' => (int) $match[1],
                'message' => sprintf(self::otp_text('MONEYSPACE_TMW_OTP_RESEND_WAIT', 'Please wait %d seconds before requesting a new OTP.'), (int) $match[1]),
            );
        }

        return array(
            'code'    => 'error',
            'message' => '' !== (string) $api_message ? (string) $api_message : self::otp_text('MONEYSPACE_TMW_OTP_RESEND_FAILED', 'Could not send the OTP.'),
        );
    }

    /**
     * Render the OTP entry step and drive resend-otp / submit-otp via AJAX,
     * since MoneySpace does not provide a hosted page to redirect to for TMW.
     *
     * The API returns no OTP reference code, so the page shows the masked
     * phone number and the time of the latest OTP instead. That time comes
     * from the customer's device clock, not the site's timezone setting.
     */
    private function render_otp_form($order) {
        $order_id = $order->get_id();
        $ajax_url = admin_url('admin-ajax.php');
        $nonce = wp_create_nonce('moneyspace_tmw_otp');
        $order_key = $order->get_order_key();
        $masked_phone = self::mask_phone($order->get_meta('MONEYSPACE_TMW_PHONE', true));
        $sent_at = (int) $order->get_meta('MONEYSPACE_TMW_OTP_SENT_AT', true);
        $sent_at = $sent_at > 0 ? $sent_at : time();
        $cooldown = max(0, self::OTP_RESEND_COOLDOWN - (time() - $sent_at));
        $restart_url = add_query_arg(
            array(
                'ms_tmw_restart' => 1,
                'ms_tmw_nonce'   => wp_create_nonce(self::restart_nonce_action($order)),
            ),
            $order->get_checkout_payment_url(true)
        );

        $text = array(
            'sentAt'        => self::otp_text('MONEYSPACE_TMW_OTP_SENT_AT', 'Latest OTP sent at %s'),
            'empty'         => self::otp_text('MONEYSPACE_TMW_OTP_EMPTY', 'Please enter the OTP.'),
            'confirmed'     => self::otp_text('MONEYSPACE_TMW_OTP_CONFIRMED', 'Payment confirmed, redirecting...'),
            'invalid'       => self::otp_text('MONEYSPACE_TMW_OTP_INVALID', 'Invalid OTP, please try again.'),
            'network'       => self::otp_text('MONEYSPACE_TMW_OTP_NETWORK', 'Network error, please try again.'),
            'resent'        => self::otp_text('MONEYSPACE_TMW_OTP_RESENT', 'A new OTP has been sent.'),
            'resendFailed'  => self::otp_text('MONEYSPACE_TMW_OTP_RESEND_FAILED', 'Could not send the OTP.'),
            'resend'        => self::otp_text('MONEYSPACE_TMW_OTP_RESEND', 'Resend OTP'),
            'cancelConfirm' => moneyspace_text('MONEYSPACE_CANCEL_ORDER_CONFIRM', 'Cancel this order?'),
            'cancelFailed'  => moneyspace_cancel_failed_notice(),
        );
        ?>
        <div id="moneyspace-tmw-otp">
            <h3><?php echo esc_html(self::otp_text('MONEYSPACE_TMW_OTP_TITLE', 'Confirm your TrueMoney Wallet payment')); ?></h3>
            <p>
                <?php
                if ('' !== $masked_phone) {
                    echo esc_html(sprintf(self::otp_text('MONEYSPACE_TMW_OTP_SENT_TO', 'An OTP has been sent to %s.'), $masked_phone));
                } else {
                    echo esc_html(self::otp_text('MONEYSPACE_TMW_OTP_SENT', 'An OTP has been sent to your TrueMoney Wallet registered phone number.'));
                }
                ?>
                <br />
                <small id="moneyspace_tmw_otp_sent_at"></small>
            </p>
            <p class="form-row form-row-wide">
                <label for="moneyspace_tmw_otp_input"><?php echo esc_html(self::otp_text('MONEYSPACE_TMW_OTP_LABEL', 'OTP code')); ?></label>
                <input type="tel" id="moneyspace_tmw_otp_input" maxlength="8" autocomplete="one-time-code" inputmode="numeric" />
            </p>
            <p class="moneyspace-tmw-otp-actions">
                <button type="button" id="moneyspace_tmw_otp_submit" class="button alt"><?php echo esc_html(self::otp_text('MONEYSPACE_TMW_OTP_CONFIRM', 'Confirm Payment')); ?></button>
                <button type="button" id="moneyspace_tmw_otp_resend" class="button"><?php echo esc_html($text['resend']); ?></button>
                <a id="moneyspace_tmw_otp_restart" class="button alt" href="<?php echo esc_url($restart_url); ?>" style="display:none"><?php echo esc_html(self::otp_text('MONEYSPACE_TMW_OTP_RESTART', 'Start payment again')); ?></a>
                <button type="button" id="moneyspace_tmw_otp_cancel" class="button moneyspace-cancel-order"><?php echo esc_html(moneyspace_text('MONEYSPACE_CANCEL_ORDER', 'Cancel order')); ?></button>
            </p>
            <div id="moneyspace_tmw_otp_message" role="status" aria-live="polite"></div>
        </div>
        <script type="text/javascript">
        (function () {
            var ajaxUrl = <?php echo wp_json_encode( $ajax_url ); ?>;
            var nonce = <?php echo wp_json_encode( $nonce ); ?>;
            var orderId = <?php echo wp_json_encode( $order_id ); ?>;
            var orderKey = <?php echo wp_json_encode( $order_key ); ?>;
            var text = <?php echo wp_json_encode( $text ); ?>;
            var sentAtMs = <?php echo wp_json_encode( $sent_at * 1000 ); ?>;
            var initialCooldown = <?php echo wp_json_encode( $cooldown ); ?>;
            var resendCooldown = <?php echo wp_json_encode( self::OTP_RESEND_COOLDOWN ); ?>;

            var submitBtn = document.getElementById('moneyspace_tmw_otp_submit');
            var resendBtn = document.getElementById('moneyspace_tmw_otp_resend');
            var restartBtn = document.getElementById('moneyspace_tmw_otp_restart');
            var cancelBtn = document.getElementById('moneyspace_tmw_otp_cancel');
            var statusIntervalMs = <?php echo wp_json_encode( self::ORDER_STATUS_INTERVAL * 1000 ); ?>;
            var statusTimer = null;
            var input = document.getElementById('moneyspace_tmw_otp_input');
            var message = document.getElementById('moneyspace_tmw_otp_message');
            var sentAt = document.getElementById('moneyspace_tmw_otp_sent_at');

            // busy: a request is running. needsResend: the last OTP was rejected and
            // MoneySpace requires a new one. restart: this OTP session is over.
            var state = { busy: false, needsResend: false, restart: false, cooldown: 0 };
            var cooldownTimer = null;

            function render() {
                submitBtn.disabled = state.busy || state.needsResend || state.restart;
                input.disabled = state.needsResend || state.restart;
                resendBtn.disabled = state.busy || state.restart || state.cooldown > 0;
                // No cancel while an OTP is being confirmed or resent: the two
                // requests would race at MoneySpace.
                cancelBtn.disabled = state.busy;
                resendBtn.textContent = state.cooldown > 0 ? text.resend + ' (' + state.cooldown + ')' : text.resend;
                resendBtn.style.display = state.restart ? 'none' : '';
                restartBtn.style.display = state.restart ? '' : 'none';
            }

            // Shown in the device's own timezone, so it matches the clock the
            // customer sees whatever the site's timezone setting is.
            function markSent(timestampMs) {
                var time = new Date(timestampMs || Date.now()).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false });
                sentAt.textContent = text.sentAt.replace('%s', time);
            }

            function setMessage(value, isError) {
                message.textContent = value || '';
                message.style.color = isError ? '#b32d2e' : '#2e7d32';
            }

            function startCooldown(seconds) {
                if (cooldownTimer) {
                    clearInterval(cooldownTimer);
                }
                state.cooldown = seconds;
                render();
                cooldownTimer = setInterval(function () {
                    state.cooldown -= 1;
                    if (state.cooldown <= 0) {
                        state.cooldown = 0;
                        clearInterval(cooldownTimer);
                        cooldownTimer = null;
                    }
                    render();
                }, 1000);
            }

            // Leave the OTP page for good: stop the status checks, lock the form.
            function leave(url) {
                clearInterval(statusTimer);
                submitBtn.disabled = true;
                resendBtn.disabled = true;
                cancelBtn.disabled = true;
                window.location.href = url;
            }

            function handleError(data, fallback) {
                data = data || {};
                setMessage(data.message || fallback, true);
                if (data.code === 'closed' && data.redirect) {
                    // Order cancelled or closed meanwhile: leave the OTP page.
                    leave(data.redirect);
                    return;
                }
                if (data.code === 'resend_required') {
                    state.needsResend = true;
                    input.value = '';
                } else if (data.code === 'restart') {
                    state.restart = true;
                } else if (data.code === 'wait' && data.seconds) {
                    startCooldown(parseInt(data.seconds, 10));
                }
                render();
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
                    setMessage(text.empty, true);
                    return;
                }

                state.busy = true;
                setMessage('');
                render();

                post('moneyspace_tmw_submit_otp', { otp: otp }).then(function (json) {
                    state.busy = false;
                    if (json && json.success && json.data && json.data.redirect) {
                        setMessage(text.confirmed, false);
                        state.restart = false;
                        submitBtn.disabled = true;
                        resendBtn.disabled = true;
                        window.location.href = json.data.redirect;
                        return;
                    }
                    handleError(json && json.data, text.invalid);
                }).catch(function () {
                    state.busy = false;
                    setMessage(text.network, true);
                    render();
                });
            });

            resendBtn.addEventListener('click', function () {
                state.busy = true;
                setMessage('');
                render();

                post('moneyspace_tmw_resend_otp', {}).then(function (json) {
                    state.busy = false;
                    if (json && json.success) {
                        state.needsResend = false;
                        input.value = '';
                        markSent(json.data && json.data.sent_at ? json.data.sent_at * 1000 : 0);
                        setMessage(text.resent, false);
                        startCooldown(resendCooldown);
                        input.focus();
                        return;
                    }
                    handleError(json && json.data, text.resendFailed);
                }).catch(function () {
                    state.busy = false;
                    setMessage(text.network, true);
                    render();
                });
            });

            cancelBtn.addEventListener('click', function () {
                if (state.busy || !window.confirm(text.cancelConfirm)) {
                    return;
                }
                state.busy = true;
                cancelBtn.disabled = true;
                setMessage('');
                render();

                post('moneyspace_tmw_cancel', {}).then(function (json) {
                    state.busy = false;
                    var data = (json && json.data) || {};
                    if (data.redirect) {
                        leave(data.redirect);
                        return;
                    }
                    cancelBtn.disabled = false;
                    setMessage(data.message || text.cancelFailed, true);
                    render();
                }).catch(function () {
                    state.busy = false;
                    cancelBtn.disabled = false;
                    setMessage(text.network, true);
                    render();
                });
            });

            // The order can be closed while the customer is on this page (paid
            // by the background re-check, cancelled by the store or the stock
            // hold): check it now and then, without calling MoneySpace.
            statusTimer = setInterval(function () {
                if (state.busy) {
                    return;
                }
                post('moneyspace_tmw_order_status', {}).then(function (json) {
                    var data = (json && json.data) || {};
                    if (data.redirect) {
                        leave(data.redirect);
                    }
                }).catch(function () {});
            }, statusIntervalMs);

            // Show when the current OTP was sent; on a reload, continue its cooldown.
            markSent(sentAtMs);
            if (initialCooldown > 0) {
                startCooldown(initialCooldown);
            } else {
                render();
            }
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
            wp_send_json_error(array('code' => 'error', 'message' => __('Invalid order.', 'money-space')));
        }

        $this->stop_if_order_closed($order);

        if (!preg_match('/^[0-9]{4,8}$/', $otp)) {
            wp_send_json_error(array('code' => 'error', 'message' => self::otp_text('MONEYSPACE_TMW_OTP_INVALID_FORMAT', 'Please enter a valid OTP.')));
        }

        $otp_token = $order->get_meta('MONEYSPACE_TMW_OTP_TOKEN', true);
        if (empty($otp_token)) {
            wp_send_json_error(array('code' => 'restart', 'message' => self::otp_text('MONEYSPACE_TMW_OTP_EXPIRED', 'This OTP has expired. Please start the payment again.')));
        }

        $response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_SUBMIT_OTP), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('token' => $otp_token, 'otp' => $otp)),
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('code' => 'error', 'message' => self::otp_text('MONEYSPACE_TMW_OTP_NETWORK', 'Network error, please try again.')));
        }

        $body = wp_remote_retrieve_body($response);
        $json = json_decode($body);
        $status = isset($json->status) ? (int) $json->status : 0;
        $api_message = isset($json->message) ? (string) $json->message : '';

        // Accepted, or already submitted from another tab: ask MoneySpace for the result.
        if ($status === 200 || $status === 202 || false !== stripos($api_message, 'has submitted otp')) {
            $result = function_exists('moneyspace_tmw_resolve_status') ? moneyspace_tmw_resolve_status($order) : array('status' => null);

            if (in_array($result['status'], array('success', 'pending'), true)) {
                if ($result['status'] === 'success' && function_exists('WC') && WC() && WC()->cart) {
                    WC()->cart->empty_cart();
                }
                if ($result['status'] === 'pending' && function_exists('moneyspace_tmw_schedule_recheck')) {
                    // MoneySpace has not finished yet: check again in the background.
                    moneyspace_tmw_schedule_recheck($order->get_id());
                }
                wp_send_json_success(array('redirect' => $order->get_checkout_order_received_url()));
            }

            wp_send_json_error(array('code' => 'error', 'message' => self::otp_text('MONEYSPACE_TMW_OTP_NOT_CONFIRMED', 'Payment could not be confirmed. Please contact the store.')));
        }

        $error = self::classify_otp_error($api_message);
        if ('restart' === $error['code']) {
            $this->forget_otp_token($order);
        }
        wp_send_json_error($error);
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
            wp_send_json_error(array('code' => 'error', 'message' => __('Invalid order.', 'money-space')));
        }

        $this->stop_if_order_closed($order);

        $otp_token = $order->get_meta('MONEYSPACE_TMW_OTP_TOKEN', true);
        if (empty($otp_token)) {
            wp_send_json_error(array('code' => 'restart', 'message' => self::otp_text('MONEYSPACE_TMW_OTP_EXPIRED', 'This OTP has expired. Please start the payment again.')));
        }

        $response = wp_remote_post(moneyspace_api_v2_url(MONEYSPACE_API_V2_PATH_RESEND_OTP), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'method' => 'POST',
            'timeout' => 120,
            'body' => wp_json_encode(array('token' => $otp_token)),
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('code' => 'error', 'message' => self::otp_text('MONEYSPACE_TMW_OTP_NETWORK', 'Network error, please try again.')));
        }

        $body = wp_remote_retrieve_body($response);
        $json = json_decode($body);
        $status = isset($json->status) ? (int) $json->status : 0;

        if ($status === 200) {
            $sent_at = time();
            $order->update_meta_data('MONEYSPACE_TMW_OTP_SENT_AT', $sent_at);
            $order->save();
            wp_send_json_success(array('sent_at' => $sent_at));
        }

        $error = self::classify_otp_error(isset($json->message) ? (string) $json->message : '');
        if ('restart' === $error['code']) {
            $this->forget_otp_token($order);
        }
        wp_send_json_error($error);
    }

    /**
     * Forget an OTP token MoneySpace no longer accepts, so the next load of the
     * payment page starts a new session instead of reusing it.
     *
     * @param \WC_Order $order Order.
     * @return void
     */
    /**
     * Stop an OTP submit/resend when the order no longer needs payment.
     *
     * The OTP page does not notice when the order is cancelled meanwhile (stock
     * hold expired, cancelled by the merchant). If the void at MoneySpace
     * failed, a submitted OTP could still take the payment for a cancelled
     * order, so MoneySpace is not called. Paid orders go to the order page;
     * cancelled ones to the cart with "Your order was cancelled.".
     *
     * @param \WC_Order $order Order.
     * @return void Sends JSON and exits when the order is closed.
     */
    private function stop_if_order_closed($order) {
        if ($order->needs_payment()) {
            return;
        }
        if ($order->is_paid()) {
            wp_send_json_success(array('redirect' => $order->get_checkout_order_received_url()));
        }
        wp_send_json_error(array(
            'code' => 'closed',
            'message' => $order->has_status('cancelled')
                ? moneyspace_order_cancelled_notice()
                : self::otp_text('MONEYSPACE_TMW_ORDER_CLOSED', 'This order can no longer be paid.'),
            'redirect' => moneyspace_closed_order_url($order),
        ));
    }

    /**
     * Check the order and its key for an OTP page AJAX request.
     *
     * @return \WC_Order Sends a JSON error and exits when invalid.
     */
    private function ajax_order() {
        check_ajax_referer('moneyspace_tmw_otp', 'nonce');

        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order_key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
        $order = wc_get_order($order_id);

        if (!$order || $order->get_payment_method() !== $this->id || !function_exists('moneyspace_can_access_order') || !moneyspace_can_access_order($order, $order_key)) {
            wp_send_json_error(array('code' => 'error', 'message' => __('Invalid order.', 'money-space')));
        }
        return $order;
    }

    /**
     * AJAX: OTP page status check. Reads the order only (no MoneySpace call).
     */
    public function ajax_order_status() {
        $order = $this->ajax_order();
        $this->stop_if_order_closed($order);
        wp_send_json_success(array('status' => 'pending'));
    }

    /**
     * AJAX: "Cancel order" on the OTP page.
     *
     * MoneySpace is asked first: a paid order is marked paid instead, and when
     * the status cannot be confirmed the order is not cancelled. Cancelling
     * voids the MoneySpace transaction (maybe_void_on_cancel).
     */
    public function ajax_cancel_order() {
        $order = $this->ajax_order();
        $this->stop_if_order_closed($order);

        if ('' !== (string) $order->get_meta('MONEYSPACE_TRANSACTION_ORDERID', true)) {
            $result = moneyspace_tmw_resolve_status($order);
            if ('success' === $result['status'] || 'cancelled' === $result['status']) {
                // Paid after all, or already cancelled at MoneySpace.
                $this->stop_if_order_closed(wc_get_order($order->get_id()));
            }
            if (null === $result['status']) {
                wp_send_json_error(array('code' => 'error', 'message' => moneyspace_cancel_failed_notice()));
            }
            $order = wc_get_order($order->get_id());
        }

        $order->update_status('cancelled', 'Cancelled by the customer on the TrueMoney Wallet OTP page.');
        $this->stop_if_order_closed(wc_get_order($order->get_id()));
    }

    private function forget_otp_token($order) {
        $order->delete_meta_data('MONEYSPACE_TMW_OTP_TOKEN');
        $order->delete_meta_data('MONEYSPACE_TMW_OTP_SENT_AT');
        $order->save();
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

        if (!function_exists('moneyspace_tmw_void_transaction')) {
            return;
        }

        if ('paid' === moneyspace_tmw_void_transaction($order)) {
            $order->add_order_note('MoneySpace reports this TrueMoney Wallet payment as paid, but the order was cancelled. The payment was not voided. Please review the order: restore it, or refund the customer from the MoneySpace dashboard.');
        }
    }

}
