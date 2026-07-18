<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Base64url encode (RFC 4648 §5), no padding.
 */
function moneyspace_base64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Build a JWT (HS256) payload for the MoneySpace Direct Payment API v2.
 *
 * @see https://docs.moneyspace.net/guides/payment-token/how-to-generate
 *
 * @param array  $claims Claim set, e.g. secretId, orderId, amount, customer, url, additionalRef.
 * @param string $secret Merchant secret_key used to sign the token.
 * @return string
 */
function moneyspace_jwt_encode(array $claims, $secret) {
    $header = array('alg' => 'HS256', 'typ' => 'JWT');

    $segments = array(
        moneyspace_base64url_encode(wp_json_encode($header)),
        moneyspace_base64url_encode(wp_json_encode($claims)),
    );

    $signing_input = implode('.', $segments);
    $signature = hash_hmac('sha256', $signing_input, $secret, true);
    $segments[] = moneyspace_base64url_encode($signature);

    return implode('.', $segments);
}
