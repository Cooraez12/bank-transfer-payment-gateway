=== RT Bank Transfer Checkout ===
Contributors: rtapp
Tags: woocommerce, payment gateway, ach, bank transfer, checkout
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
WC requires at least: 6.5.4
WC tested up to: 11.3
Stable tag: 1.0.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept ACH bank transfer payments in WooCommerce through RT's hosted payment page.

== Description ==

RT Bank Transfer Checkout adds a "Pay by bank transfer (ACH)" option to your WooCommerce checkout. The customer is taken to RT's secure payment page (app.rt.app), connects their US bank account and authorises the debit. The customer is told the payment is received as soon as the bank accepts it. The order is placed on hold while the transfer clears (1 to 5 business days) and marked paid only when RT confirms the funds have settled. If the bank later returns the payment, the order is moved to "Payment returned" and you are notified by e-mail.

Supports the classic and block checkouts, WooCommerce High-Performance Order Storage, several RT business accounts with priority routing, and a sandbox mode for testing.

You need an RT business account to use this plugin. Press Connect with RT in the plugin settings, or copy your API keys from your RT dashboard under Developers > API keys.

== External Services ==

This plugin connects to RT's payment service, operated by RT.app at https://app.rt.app, to create payment sessions, check payment status and check that your RT business account is active. Nothing is sent until you press Connect with RT or save your API keys in the plugin settings.

What is sent, and when:

* `https://app.rt.app/payment-api/request-payment` - when a customer places an order with this gateway. Sends the order number, order total and currency, the customer's name, e-mail address, phone number and billing address, the customer's IP address, the WooCommerce customer ID (0 for guests), the return URL of your shop, your account's public API key and the plugin version. The request is signed with your secret API key; the secret itself is not sent.
* `https://app.rt.app/payment-api/dailylimit` - when the checkout page is shown and when an order is placed, to check that the order total is within your account's daily limit. Sends the amount and your public API key, signed with the secret key.
* `https://app.rt.app/payment-api/payment-requests/public/{payment id}/status` - when the customer returns from the payment page, while the checkout page is waiting for the payment, when you open an order in the admin, and every two hours for orders still awaiting payment. Sends the payment ID and your public API key, signed with the secret key.
* `https://app.rt.app/payment-api/cancel-order-link` - when an order with an unstarted payment is cancelled in WooCommerce. Sends the order number and payment ID, signed with the secret key.
* `https://app.rt.app/payment-api/sync-account-status` - every two hours and when you press "Check with RT" in the settings, to check that your API keys are valid. Sends each account's public key with a signature made with its secret key.
* Connect with RT (optional): when you press Connect with RT in the settings, your browser opens https://app.rt.app/connect-store with your store's address, the page to come back to and a random check value. After you approve in your RT account, RT sends you back with a one-time code. Your server then sends that code, the secret half of the check value and your store's address to https://app.rt.app/payment-api/plugin-connect/exchange, and RT sends back this store's API keys.
* `https://app.rt.app/payment-api/plugin/check/plugin` - only if you turn on "Share plugin status with RT" in the settings (off by default): when the plugin is deactivated, when its settings are saved, and after each account sync. Nothing is sent when the plugin is activated. Sends your account titles and public keys, your shop's domain name, and the plugin, WordPress and WooCommerce versions.

RT sends payment status updates back to your shop at `/wp-json/rt-bank-transfer/v1/data`, signed with your secret API key. Updates without a valid signature are rejected.

Your secret API keys are stored in your WordPress database and are only ever used to sign requests; they are never transmitted to RT or shown in the browser. Customer bank account details are entered on RT's payment page and never pass through your shop.

* Terms of Service: https://rt.app/terms/
* Privacy Policy: https://rt.app/privacy/
* All RT legal terms: https://rt.app/legal/

== Installation ==

1. In WordPress go to Plugins > Add New, search for "RT Bank Transfer Checkout" and press Install Now. (Or upload the plugin ZIP under Plugins > Add New > Upload Plugin.)
2. Activate the plugin. WooCommerce must be active.
3. Go to WooCommerce > Settings > Payments > RT Bank Transfer and press Connect with RT. Approve in your RT account. Your keys are set up for you.
4. Turn the payment method on.

Prefer to add keys by hand? Add an account with your RT keys (sandbox keys are enough to test) and press "Check with RT".

== Frequently Asked Questions ==

= How do I obtain API keys? =

Sign in to your RT dashboard and open Developers > API keys. Sandbox (test) keys and live keys are both there.

= Why is my order "On hold"? =

The customer authorised the bank transfer and the debit is in flight. ACH transfers take 1 to 5 business days to settle. The order moves to Processing (or Completed, as configured) when RT confirms the funds arrived.

= What does "Payment returned" mean? =

The customer's bank returned the settled payment (for example, insufficient funds or an unauthorised-debit claim). The funds are no longer in your account. The order note shows the bank's return code; review the order before fulfilling it.

= Can I test without taking real payments? =

Yes. Turn on sandbox mode and enter the sandbox keys from your RT dashboard. No real money moves. A paid test order is marked Processing (or Completed) like a real one; it carries a TEST label in the orders list and a "TEST payment" note, so it is not shipped by mistake.

== Screenshots ==

1. The "Pay by bank transfer (ACH)" option at checkout.
2. The settings screen with a payment account added.

== Changelog ==

= 1.0.13 =
* The RT logo now shows next to RT Bank Transfer in WooCommerce > Settings > Payments and next to the payment option at checkout (classic and block checkout).

= 1.0.12 =
* Tested with WordPress 7.2.
* The readme now explains Connect with RT, including what it sends to RT.

= 1.0.11 =
* When WooCommerce cancels an order because the customer did not pay in time, RT now shows the payment link as Expired, not Cancelled. An order you cancel yourself still shows Cancelled, and the order note says which one happened.

= 1.0.10 =
* Bank payments no longer have a $5.00 minimum. Any order amount above zero can be paid by bank.

= 1.0.9 =
* Connect with RT: one click sets up your keys. Nothing to copy or paste.

= 1.0.8 =
* As soon as the customer approves the bank transfer and the bank accepts it, the customer sees "Payment received" and goes to the order-received page. The order stays On hold with the note "Payment accepted, clearing" (with the expected date) and is marked paid when the money clears.

= 1.0.7 =
* Tested with WordPress 7.2.
* All stored data and hooks use the plugin's own "rtbtch" prefix. The test-payment filter is now `rtbtch_hold_test_payments`.
* The "needs WooCommerce" notice shows only on the Plugins screen.

= 1.0.6 =
* Cancelling an order in WooCommerce now cancels its payment in your RT account too, also when the customer had already opened RT's payment page.
* If the bank transfer is already on its way when you cancel, RT keeps the payment and the order says so.
* A paid test (sandbox) order is now marked Processing or Completed like a real one, with a "TEST payment" note and the TEST label. Before, it stayed On hold on any site that does not set `WP_ENVIRONMENT_TYPE`.
* The answer from RT to a cancellation is now read: "not cancelled" is no longer logged as a success.

= 1.0.5 =
* All functions, classes, settings, order data, order statuses and scripts now use the plugin's own "rtbtch" prefix. Existing settings, orders and payment links are moved over automatically on update.
* Activation now only creates the plugin's table and settings. It no longer contacts RT.
* The payment-link table is created reliably on all MySQL versions.
* Test-mode and setup notices appear only on the plugin's settings screen and WooCommerce order screens.
* Admin styles are limited to the plugin's own settings screen.

= 1.0.4 =
* New name: RT Bank Transfer Checkout. Prepared for the WordPress.org plugin directory.
* Licence is now GPLv2 or later.

= 1.0.3 =
* Orders stay on hold while the bank transfer settles, and returned payments are flagged.

= 1.0.2 =
* Security improvements: signed requests and webhooks, stricter payment checks, and no secret keys sent over the network.
* Works with the block checkout and High-Performance Order Storage.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.6 =
Cancelled orders now show as cancelled in RT, and paid test orders no longer stay On hold. No settings change.

= 1.0.5 =
Renames the plugin's stored data to its own prefix. Settings and orders are moved automatically. Test stores that point at another RT environment should use the rtbtch_api_base filter.

== Support ==

For help, visit https://rt.app/help/ or e-mail support@rt.app.
