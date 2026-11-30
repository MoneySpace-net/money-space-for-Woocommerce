<?php

namespace MoneySpace\Payments;

if ( !defined( 'ABSPATH')) exit;

/**
 * Boilerplate shared identically across every MoneySpace gateway
 * (Card, QR, Installment, TrueMoney Wallet). Each gateway still defines
 * its own payment_fields()/process_payment()/paymentgateway_form() -
 * those genuinely differ per payment method - this only covers the parts
 * that were already byte-for-byte duplicated across all four classes.
 */
trait MNS_Payment_Gateway_Common {

    public function thankyou_page() {
        if ($this->instructions) {
            echo wp_kses_post(wpautop(wptexturize($this->instructions)));
        }
    }

    protected function _process_external_payment($order) {
        // Redirect to payment page, where payment form will be printed
        return array(
            'result' => 'success',
            'redirect' => $order->get_checkout_payment_url(true)
        );
    }
}
