=== Money Space ===
Contributors: moneyspace
Tags: woocommerce, payment gateway, truemoney wallet, promptpay, credit card
Requires at least: 6.2
Tested up to: 7.0
Stable tag: 3.2.0
Requires PHP: 7.4
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept TrueMoney Wallet, PromptPay QR, credit card and installment payments in WooCommerce with the MoneySpace payment gateway for Thai merchants.

== Description ==

Accept TrueMoney Wallet, PromptPay QR, Visa, MasterCard, JCB, UnionPay and installment payments directly on your store with the MoneySpace payment gateway for WooCommerce.

= Take payments easily and directly on your store =

The MoneySpace plugin extends WooCommerce allowing you to take payments directly on your store via MoneySpace’s API.

MoneySpace is available for Store Owners and Merchants in:

* Thailand

MoneySpace is a simple way to accept payments online. With MoneySpace you can accept:

* TrueMoney Wallet: customers confirm the payment with an OTP without leaving your store
* PromptPay QR: customers scan a QR code with any Thai mobile banking app
* Credit and debit cards: Visa, MasterCard, JCB and UnionPay
* Installment plans: pay by installments with supported Thai bank cards

= Why choose MoneySpace? =

MoneySpace has no setup fees, no monthly fees, no hidden costs: you only get charged when you earn money.

== Installation ==

= Requirements =

* WordPress 6.2 or later
* WooCommerce 8.0 or later
* PHP 7.4 or later
* A MoneySpace merchant account (Secret ID and Secret Key)
* An SSL certificate (HTTPS) on your store

= Automatic installation =

1. In your WordPress dashboard, go to Plugins > Add New.
2. Search for "Money Space".
3. Click "Install Now", then "Activate".

= Manual installation =

1. Download the plugin zip file from WordPress.org.
2. In your WordPress dashboard, go to Plugins > Add New > Upload Plugin.
3. Choose the zip file, click "Install Now", then "Activate".

= Setup =

1. Go to WooCommerce > Settings > MoneySpace and enter your Secret ID and Secret Key.
2. Go to WooCommerce > Settings > Payments and enable the MoneySpace payment methods you want to offer.

= Updating =

Automatic updates work like any other plugin. As always, back up your site before updating.

== Frequently Asked Questions ==

= Do I need a MoneySpace account? =

Yes. You need a MoneySpace merchant account to get the Secret ID and Secret Key used by the plugin. Visit [moneyspace.net](https://www.moneyspace.net) to apply.

= Does this require an SSL certificate? =

Yes. Your store must use HTTPS to accept payments with MoneySpace.

= Does it work with the WooCommerce Cart and Checkout blocks? =

Yes. The plugin works with both the block-based Cart and Checkout and the classic shortcode checkout.

= Is it compatible with High-Performance Order Storage (HPOS)? =

Yes. The plugin works whether HPOS is enabled or not.

= How does TrueMoney Wallet payment work? =

At checkout, the customer enters the phone number registered with their TrueMoney Wallet. MoneySpace sends an OTP to that phone, and the customer enters it on your store to complete the payment, without leaving your store.

= Can I test payments before going live? =

Yes, for TrueMoney Wallet. Enable "Test mode" in WooCommerce > Settings > MoneySpace to use the MoneySpace sandbox. Card, PromptPay QR and installment payments always use the live environment.

== Changelog ==

= 3.2.0 - 2026-11-30 =

* Add: New TrueMoney Wallet (TMW) payment method via the MoneySpace Direct Payment API v2, with classic checkout, WooCommerce Blocks checkout, and in-page OTP confirmation
* Add: TrueMoney Wallet transactions are voided automatically if an order is cancelled before the customer completes OTP confirmation, so dangling transactions don't linger on MoneySpace's side
* Add: Optional sandbox/test mode for TrueMoney Wallet, configurable from the shared MoneySpace settings tab
* Add: TrueMoney Wallet OTP step shows the masked phone number and the time of the latest OTP, and tells the customer to request a new code after a wrong OTP (Thai and English)
* Add: Reloading the TrueMoney Wallet payment page keeps the OTP already sent instead of sending a new one; a "Start payment again" button starts a new OTP session when the current one can no longer be used
* Add: TrueMoney Wallet payments that MoneySpace is still processing are checked again in the background, and MoneySpace is asked before an unpaid TrueMoney Wallet order is cancelled or its transaction is voided
* Add: "Cancel order" button on the QR PromptPay and TrueMoney Wallet payment pages; MoneySpace is asked first, so a payment made just before is completed instead of cancelled
* Add: The TrueMoney Wallet OTP page notices when the order is paid or cancelled in the meantime and takes the customer to the right page
* Improve: Secret ID and Secret Key are now configured once in a shared "MoneySpace" settings tab, used by every payment method (Card, QR PromptPay, Monthly Installments, TrueMoney Wallet) instead of only living on the Card gateway's own settings
* Improve: Existing Secret ID/Secret Key values are migrated automatically to the new shared location - no reconfiguration needed
* Improve: Added a show/hide toggle for the Secret Key field on the new settings tab
* Improve: Reduced duplicated code across all four payment gateway classes
* Improve: Stricter request validation on the QR payment cancel route and the diagnostics page
* Improve: The payment return page only updates orders that are still awaiting payment, and no longer marks an order as failed when the payment status check cannot be completed
* Improve: Debug log now stores only the order ID, amount and API status; existing entries are cleared on update and new entries are removed after 30 days
* Improve: The QR PromptPay countdown uses the exact expiry time on the customer's device clock, in any time zone
* Improve: Browsers load the updated checkout stylesheet after a plugin update
* Improve: The order-received page no longer calls the MoneySpace API (it sent two requests with an empty order ID for every order, whatever the payment method)
* Improve: Deleting the plugin removes its debug log table and scheduled events; settings and credentials are kept
* Improve: Files removed or renamed in this release are deleted after the update, also when the new files are copied over the old plugin folder
* Compatibility: QR cancel route reads order data through WooCommerce order APIs (HPOS)
* Compatibility: Declares support for WooCommerce High-Performance Order Storage (HPOS) and Cart/Checkout Blocks, and lists WooCommerce as a required plugin
* Compatibility: Requires WordPress 6.2 or later, as WooCommerce 8.0 does
* Dev: Plugin files renamed to follow WordPress file naming conventions
* Dev: Removed the registration of a payment gateway class that no longer exists
* Fix: Monthly installments keep the selected bank and term on stores using HPOS (High-Performance Order Storage)
* Fix: QR PromptPay checks the length of the newly entered message to the merchant and saves it correctly on HPOS stores
* Fix: QR PromptPay gateway was reading its "order status after payment" and template settings from the Card gateway's settings instead of its own
* Fix: QR PromptPay orders could get stuck "pending" even after a successful payment, because status confirmation relied on an unreliable request the site made to itself; it's now confirmed directly and reliably
* Fix: The QR PromptPay page kept counting down and checking the payment after MoneySpace had cancelled the transaction; the order is now cancelled and the page stops
* Fix: Customers whose QR PromptPay order was cancelled saw the order-received page, or the cart with no message; they now see the cart with "Your order was cancelled." (including the Cart block)
* Fix: TrueMoney Wallet OTP confirmation and resend are refused once the order no longer awaits payment
* Security: Removed TMW API request/response diagnostic logging from production payment flows
* Security: Removed unused legacy code (an orphaned script and related translation strings) that could collect raw credit card numbers/CVV directly in a form - not used by the live checkout flow, removed to reduce PCI compliance scope

= 3.1.4 - 2026-10-31 =

* Fix: QR payment polling now sends successful payments through the browser return handler instead of a failing server-side localhost request
* Fix: Preserve the CheckOrderID status-check flow and response format on the payment return route
* Improve: Use WooCommerce order metadata APIs for transaction and payment-type metadata used by payment status handling
* Security: Verify webhook signatures before changing order status and ignore duplicate callbacks for paid orders


= 3.1.3 - 2026-06-01 =

* Compatibility: Tested up to WordPress 7.0
* Compatibility: Updated minimum PHP requirement to 7.4 (WordPress 7.0 drops PHP 7.2/7.3 support)

= 3.1.2 - 2026-01-13 =

* Fix: Corrected fee setting handling to properly map 'store'/'customer' options
* Fix: Payment gateways now correctly convert fee_setting to include/exclude values
* Improve: Added consistent fee handling across Credit Card, Installment, and QR payment methods
* Debug: Added logging for installment settings in WooCommerce Blocks

= 3.1.1 - 2026-01-09 =

* Cleanup: Removed .vscode IDE settings directory from repository

= 3.1.0 - 2026-01-09 =

* Cleanup: Removed E2E test suite (Playwright) and related test files (e2e directory)
* Cleanup: Removed development documentation files (docs/INDEX.md, docs/TROUBLESHOOTING.md)
* Cleanup: Optimized repository structure for production deployment
* Improve: Reduced repository size by removing non-essential development files

= 3.0.0 - 2026-01-09 =

* Fix: Corrected non-existent WooCommerce hook woocommerce_thankyou_custom to proper woocommerce_thankyou_{payment_method_id}
* Fix: Standardized all database meta keys to use consistent UPPERCASE naming convention
* Fix: Added missing script registration for QR code payment JavaScript
* Fix: Corrected typo in check-payment endpoint ($_GET variable access)
* Fix: JavaScript typo in QR payment checking function
* Improve: Thank you page now properly calls moneyspace_update_order_status()
* Improve: Meta key consistency across all payment methods

= 2.14.0 - 2025-12-23 =

* 2025-12-23 : Security - Improve access control for payment callback/status endpoints
* 2025-12-23 : Security - Harden sensitive data handling (avoid logging secrets)

= 2.13.10 - 2025-12-23 =

* 2025-12-23 : Update WooCommerce Blocks credit card UI to respect fee setting
* 2025-12-23 : Adjust checkout validation to allow redirect flow when fee setting is not "include"
* 2025-12-23 : Improve inline script enqueue for credit card template compatibility

= 2.13.9 - 2025-11-07 =

* 2025-11-07 : Added configurable auto-check interval for QR Code payments
* 2025-11-07 : Improved QR payment user experience with customizable check intervals (5/10/15/30 seconds)
* 2025-11-07 : Fixed bitwise OR operator bug in QR payment status checking
* 2025-11-07 : Enhanced admin settings with auto-check result time option for QR payments
* 2025-11-07 : Improved internationalization for QR payment settings (Thai/English)

= 2.13.8 - 2025-10-11 =

* 2025-10-11 : Enhanced WooCommerce Blocks compatibility and payment method icons
* 2025-10-11 : Improved installment form validation and notice clearing system
* 2025-10-11 : Fixed payment method label display and icon rendering issues
* 2025-10-11 : Enhanced React component error handling and debugging capabilities

= 2.13.7 - 2025-08-25 =

* 2025-08-25 : Clean up development and test files for production deployment
* 2025-08-25 : Remove 11 development documentation files (DEBUG*.md, CONTRIBUTING.md, etc.)
* 2025-08-25 : Remove test utility files (test-*.php, debug-transaction.php, test-debug-utility.html)
* 2025-08-25 : Optimize plugin package size by removing non-essential development files
* 2025-08-25 : Maintain core functionality while reducing codebase complexity

= 2.13.6 - 2025-08-24 =

* 2025-08-24 : Fix production compatibility by making debug file includes conditional
* 2025-08-24 : Prevent fatal errors when debug-config.php is missing in production package
* 2025-08-24 : Ensure blocks-debug-hook.php is only loaded when file exists and WP_DEBUG is enabled
* 2025-08-24 : Improve plugin stability in production environments without development files

= 2.13.5 - 2025-08-18 =

* 2025-08-18 : Fix payment validation to block checkout on error (WooCommerce Blocks)
* 2025-08-18 : Prevent DOM removeChild errors by using CSS-only notice hiding
* 2025-08-18 : Improve payment method switching and validation state reset
* 2025-08-18 : Enhance error logging and debugging for payment forms
* 2025-08-18 : Update compatibility for WooCommerce 9.7.0+
= 2.13.4 - 2025-08-13 =

* 2025-08-13 : Major WooCommerce compatibility update for v9.7.0+
* 2025-08-13 : Replace deprecated onCheckoutValidationBeforeProcessing with onCheckoutValidation
* 2025-08-13 : Replace deprecated onPaymentProcessing with onPaymentSetup
* 2025-08-13 : Enhanced error handling for WP_Error objects in HTTP requests
* 2025-08-13 : Improved React component stability with comprehensive error boundaries
* 2025-08-13 : Removed debug code for production deployment and optimized bundle size
* 2025-08-13 : Added comprehensive project documentation (CONTRIBUTING.md, INSTALLATION.md)
* 2025-08-13 : Updated all payment method components for current WooCommerce Blocks API
* 2025-08-13 : Enhanced payment processing reliability and eliminated console warnings
* 2025-08-13 : Implemented modern PHP 8.0+ practices and improved code quality

= 2.13.3 - 2025-04-28 =

* 2025-04-28 : fix bug plugin not work on wordpress 6.8
* 2025-04-21 : fix bug cannot redeclare cancel_payment
* 2025-01-05 : fix bug update order status after pay
* 2024-12-21 : fix bug for woocommerce 9.5.1 and wordpress 6.7.1
* 2024-07-04 : add feature to download qrcode
* 2024-06-24 : fix bug router not found template and set default params
* 2024-05-27 : UI checkout page show progress when internet slow
* 2024-04-29 : tested up woocommerce 8.8.2 and wordpress 6.5.2
* 2024-04-21 : enhance cc template 2 to call payment link and fix bug installment option
* 2024-04-10 : fix bug filter cc template
* 2024-04-08 : fix bug router not found template, fix bug credit card not validate and remove force timezone when payment creation
* 2024-02-19 : release credit card installment for blocks-based feature and bug fixed credit card form not render exp month and year
* 2024-02-06 : enhance support woocommerce 8.x blocks-based feature
* 2024-01-11 : qr promptpay new option for auto check result
* 2023-10-12 : tested up with 6.3.1
* 2023-06-19 : add option to disable auto check qrnone
* 2023-04-23 : fix bug qrcode can't update payment status
* 2022-10-20 : fix bug qrcode not show on firefox
* 2022-07-10 : custom payment status after payment is completed
* 2022-07-08 : fix bug callback not invalid parameter
* 2022-06-30 : fix bug checking qrnone status from api and set default enable stock reduce and force wc-completed after pay.
* 2022-06-28 : fix bug checking qrnone status from api
* 2022-05-30 : fix bug qrnone not rendering
* 2022-05-04 : fix bug qrnone not redirect after payment success and add option stock reduce in admin config
* 2022-04-18 : add log data for investigated and update payment api
* 2022-02-20 : fix bug wordpress 5.9 not auto enqueue style
* 2022-01-13 : fix bug action hook not triggered
* 2021-12-19 : fix bug create card payment with buyer pay fee and add description of status after pay 
* 2021-11-21 : fix bug payment form not compatible themes
* 2021-10-17 : fix bug render html text
* 2021-10-09 : fix bug installment channel
* 2021-08-09 : fix bug remove some data on post meta
* 2021-08-04 : fix bug some Wordpress version can't working
* 2021-07-02 : fix bug credit card and installment with option buyer pay fees
* 2021-06-28 : verify credit card payment form
* 2021-06-23 : add shortcut credit card on place order page
* 2021-05-12 : Fixed QR auto kill transaction id on server and add Time countdown on qr pay page.
* 2021-03-11 : Fixed bugs the order status update system.
* 2021-03-09 : Added the buyer system, responsible for the fee in the installment payment system.
* 2021-02-23 : Fixed payment bugs and product details.
* 2021-02-10 : Fixed stock reduction bugs and updated QR code expiration time settings.
* 2021-01-18 : Added a setting to be able to select the expiration time of the QR Code.
* 2021-01-15 : Added buyer fee system and plugin update system.
* 2020-12-28 : Updated security system UI type 1.
* 2020-12-19 : Updated settings to set order status when payment is complete ( QR Code and installment )
* 2020-11-18 : Updated redirect to the order received page upon successful payment.
* 2020-11-15 : Updated redirect to the order detail page upon successful payment and bugs fix.
* 2020-09-07 : Updated setting (Enter the buyer information in the transaction id)
* 2020-07-06 : Updated payment methods to light box and fixed bugs.
* 2020-04-09 : Updated QR promptpay (Redirect when payment completed)
* 2020-03-04 : Updated QR promptpay and added installment payments
* 2019-12-24 : Fixed bugs
* 2019-11-30 : Added stock setting
* 2019-09-13 : Added special instructions to merchant
* 2019-09-02 : Updated settings
* 2019-08-20 : Updated QR promptpay
* 2019-04-22 : Fixed payment errors
* 2019-02-11 : Added your domain and webhook
* 2019-01-26 : Added

