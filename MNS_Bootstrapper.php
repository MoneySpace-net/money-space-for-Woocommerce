<?php

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'MONEYSPACE_PLUGIN_FILE' ) ) {
    define( 'MONEYSPACE_PLUGIN_FILE', __FILE__ );
}

define('MONEYSPACE_ID', 'moneyspace');
define('MONEYSPACE_ID_QRPROM', 'moneyspace_qrprom');
define('MONEYSPACE_ID_INSTALLMENT', 'moneyspace_installment');
define('MONEYSPACE_ID_TMW', 'moneyspace_tmw');
define('MONEYSPACE_TITLE', 'Money Space');
define('MONEYSPACE_API_ENDPOINT', 'https://a.moneyspace.net');
define('MONEYSPACE_STATIC_URL_ENDPOINT', 'https://a.moneyspace.net/static'); //'http://127.0.0.1:8000/static');
define('MONEYSPACE_API_URL_CREATE_LINK_PAYMENT', MONEYSPACE_API_ENDPOINT . '/payment/CreateTransaction');
define('MONEYSPACE_API_URL_CHECK_PAYMENT', MONEYSPACE_API_ENDPOINT . '/CheckPayment');
define('MONEYSPACE_API_URL_CREATE', MONEYSPACE_API_ENDPOINT . '/CreateTransactionID');
define('MONEYSPACE_API_URL_CHECK', MONEYSPACE_API_ENDPOINT . '/CheckOrderID');
define('MONEYSPACE_API_URL_GETPAY', MONEYSPACE_API_ENDPOINT . '/Getpay');
define('MONEYSPACE_API_URL_PAY', MONEYSPACE_API_ENDPOINT . '/Pay');
define('MONEYSPACE_API_URL_V2_CREATE_PAYMENT', 'https://www.moneyspace.net/merchantapi/v2/createpayment/obj');
define('MONEYSPACE_API_URL_CREATE_INSTALLMENT', 'https://a.moneyspace.net/payment/Createinstallment/');

// Direct Payment API v2 (JWT-based) - TrueMoney Wallet (TMW)
// Note: the "/tmw" suffixed paths shown in the MoneySpace docs UI (e.g. .../create/tmw)
// are documentation-navigation artifacts only - the docs site's own JS rewrites them
// back to the generic path after render. The real HTTP endpoints are unsuffixed and
// shared with the Cards flow; bankProvider/payType in the request body select TMW.
//
// Paths are kept separate from the host so moneyspace_api_v2_url() (includes/helper.php)
// can switch between production and sandbox at request time based on the "Test mode"
// setting, rather than being fixed at bootstrap.
define('MONEYSPACE_API_V2_ENDPOINT', 'https://www.moneyspace.net');
define('MONEYSPACE_API_V2_ENDPOINT_SANDBOX', 'https://stage.moneysp.net');
define('MONEYSPACE_API_V2_PATH_CREATE', '/merchantapi/v2/api/payment/create');
define('MONEYSPACE_API_V2_PATH_OPTIONS', '/merchantapi/v2/api/payment/options');
define('MONEYSPACE_API_V2_PATH_DO_PAYMENT', '/merchantapi/v2/api/payment/do-payment');
define('MONEYSPACE_API_V2_PATH_RESEND_OTP', '/merchantapi/v2/api/e-wallet/resend-otp');
define('MONEYSPACE_API_V2_PATH_SUBMIT_OTP', '/merchantapi/v2/api/e-wallet/submit-otp');
define('MONEYSPACE_API_V2_PATH_INQUIRY', '/merchantapi/v2/api/payment/inquiry');
define('MONEYSPACE_API_V2_PATH_VOID', '/merchantapi/v2/api/payment/void');
define('MONEYSPACE_LOGO', MONEYSPACE_STATIC_URL_ENDPOINT . '/img/type/Master_VISA_JCB_UNION_180.png');
define('MONEYSPACE_LOGO_QR', MONEYSPACE_STATIC_URL_ENDPOINT. '/img/type/QRCode_160.png');
define('MONEYSPACE_LOGO_INSTALLMENT', MONEYSPACE_STATIC_URL_ENDPOINT . '/img/type/Installment_220.png');
define('MONEYSPACE_LOGO_TMW', plugins_url( "includes/images/moneyspace-tmw-logo.svg", __FILE__ ) );
define('MONEYSPACE_PAYMENT_FORM_CSS', plugins_url( "includes/css/moneyspace.css", __FILE__ ) );
define('MONEYSPACE_METHOD_TITLE', 'Money Space for WooCommerce');
// define('MONEYSPACE_TIME_ZONE', "Asia/Bangkok");
define('MONEYSPACE_CANCEL_TRANSACTION', 'https://a.moneyspace.net/merchantapi/cancelpayment');
define('MONEYSPACE_CHECK_PAYMENT', 'https://a.moneyspace.net/CheckPayment');
define('MONEYSPACE_CHECK_PAYMENT_STATUS', '/ms/check-payment/');

define("MONEYSPACE_ROOT", __DIR__."/");
define("MONEYSPACE_ROOT_URL", plugin_dir_url(__FILE__));
define("MONEYSPACE_PAYMENT_TYPE_CARD", "card");
define("MONEYSPACE_PAYMENT_TYPE_QR", "qrnone");
define("MONEYSPACE_PAYMENT_TYPE_INSTALLMENT", "installment");
define("MONEYSPACE_PAYMENT_TYPE_TMW", "tmw");

if (get_locale() == 'th') {
    include_once "includes/th.php";
} else {
    include_once "includes/eng.php";
}