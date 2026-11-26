=== Fapshi Payments for WooCommerce ===
Contributors: fapshi, sureadsman
Tags: woocommerce, payments, mobile-money, cameroon, fapshi
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 8.2
WC tested up to: 11.3
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept MTN Mobile Money and Orange Money payments in Cameroon on WooCommerce using the Fapshi payment gateway.

== Description ==

Fapshi Payments for WooCommerce adds a Mobile Money payment gateway to your WooCommerce checkout. Customers in Cameroon can pay with MTN MoMo or Orange Money. By default (initiate pay) they are redirected to Fapshi's secure payment page; with direct pay they enter their phone number, receive a USSD prompt on their phone, and approve with their PIN without leaving your store.

= Requirements =

* WordPress 6.5+
* WooCommerce 8.2+
* PHP 7.4+
* An [activated Fapshi account](https://docs.fapshi.com/en/guides/getting-started/activate-account) and a [collection service](https://docs.fapshi.com/en/api-reference/create-a-service)
* Store currency set to XAF (CFA Franc)

= Features =

* Initiate pay (default): redirect to Fapshi's hosted page, return after payment.
* Direct pay: customer stays on your store, USSD push sent to their phone.
* Supports both the classic checkout and the block-based Checkout for WooCommerce.
* Compatible with High-Performance Order Storage (HPOS).
* Webhook handling, real-time status polling, background reconciliation of pending orders.
* Orders stay pending until Fapshi confirms the payment.

= External Service =

This plugin connects to the [Fapshi](https://fapshi.com) payment gateway to process Mobile Money payments. The order amount, order ID, customer name, email and phone number are sent to Fapshi's servers to create the payment and trigger the USSD payment prompt. An activated Fapshi account with a collection service is required. Before enabling this gateway, please review:

* [Fapshi Terms and Conditions](https://www.fapshi.com/en/terms-and-conditions)
* [Fapshi Privacy Policy](https://fapshi.com/en/privacy-policy)

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu.
3. Go to **WooCommerce → Settings → Payments → Fapshi** and enter your API credentials.
4. Paste the webhook URL shown in the settings into your Fapshi dashboard.
5. Enable the payment method and save.

== Frequently Asked Questions ==

= Where do I get API credentials? =
Log in to your [Fapshi dashboard](https://dashboard.fapshi.com), [create a service](https://docs.fapshi.com/en/api-reference/create-a-service) and copy your [API user and API key](https://docs.fapshi.com/en/api-reference/preliminary-knowledge/api-credentials) (test with Sandbox details and collect real money with the Live credentials)

= Why don't I see the payment method at checkout? =
The payment method is only shown when the store currency is XAF and API credentials are saved for the current mode (sandbox or live).

= Does this support subscriptions? =
No. Mobile money has no saved credential to charge on a schedule, so recurring payments are out of scope. One-time payments only.

= How do refunds work? =
Refunds must be processed manually from your Fapshi dashboard.

== Screenshots ==

1. Direct pay phone field at checkout.
2. Fapshi settings page inside WooCommerce.
3. Payment status overlay.

== Changelog ==

= 1.2.0 =
* Added direct pay (USSD push) mode alongside initiate pay, with automatic fallback when direct pay is not activated on live.
* Added block-based Checkout support and HPOS compatibility.
* Orders now stay pending until Fapshi confirms the payment; webhook status is always verified with Fapshi.
* Removed card payments; MTN Mobile Money and Orange Money only. XAF only.
* Security and reliability fixes. See CHANGELOG.md for details.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.0 =
MTN MoMo and Orange Money only, XAF only. Adds direct pay, block checkout and HPOS support, and fixes orders being marked processing before payment. Existing credentials and webhook URL are kept.
