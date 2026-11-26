# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.2.0] - 2026-11-26

### Added

- **Payment mode** setting: **Initiate pay** (default, as in 1.0.x) redirects to Fapshi's hosted payment page and back to the order confirmation page
- **Direct pay** mode: customer enters their phone number at checkout and receives a USSD push prompt; no redirect required
- Automatic fallback from direct pay to initiate pay when direct pay is not activated on the merchant's live Fapshi account, with an admin notice and a "Retry direct pay" button in settings
- Block-based Checkout support (`FapshiBlocksSupport`, `blocks-checkout.js`)
- High-Performance Order Storage (HPOS) and block checkout compatibility declarations
- Payment-pending overlay at checkout (`payment-overlay.js`) for both the classic and block checkout, polling every 4 seconds until the payment resolves
- Status polling on the order confirmation page (`pending-status.js`) as a fallback, with a "Try again" link to the order payment page on failure
- Status REST endpoint (`/wp-json/fapshi-wc/v1/status/{orderId}`) protected by the order key
- Background cron job (`PendingReconciler`) on a 5-minute schedule to reconcile pending orders; force-fails after 24 hours
- `FapshiClient` — all HTTP calls to the Fapshi API (`/direct-pay`, `/initiate-pay`, `/payment-status`, `/balance`) with proper timeouts and error handling
- Optional webhook secret, checked against Fapshi's `x-wh-secret` header
- Settings: payment mode selector, polling timeout, read-only webhook URL with copy button, test connection button; API keys are never echoed back into the page
- Cameroonian phone number normalisation and validation, with MTN / Orange operator logo detection
- Plugin headers and `readme.txt` with WordPress, PHP and WooCommerce version requirements

### Changed

- Orders stay **pending** until Fapshi confirms the payment (previously set to processing before payment). On confirmation `payment_complete()` sets the correct status and reduces stock once
- Webhook always re-fetches the payment status from Fapshi and checks the order ID and amount before updating an order; webhook bodies are never trusted directly
- Webhook only calls the Fapshi API for a transaction ID that was issued for the order (requests for orders with no stored transaction ID are ignored), at most once every 5 seconds per order, so unauthenticated requests cannot flood the merchant's API quota or spam order notes
- The payment method is only offered when the store currency is XAF and credentials exist for the current mode
- Gateway initialised once WooCommerce has loaded instead of checking the `active_plugins` option
- Text domain is now `fapshi-payments-for-woocommerce`; all strings are translatable and output is escaped
- Checkout icon shows the MTN MoMo and Orange Money logos

### Removed

- Card payments and the "Accept just card payments" setting (`cardOnly`)
- USD support and conversion through the Fapshi rates API (Fapshi collects in XAF)
- Deprecated `reduce_order_stock()` and `new WC_Order()` calls, and the `empty_cart()` call in the webhook

### Fixed

- SSL certificate verification was disabled for Fapshi API calls
- The settings warning asked for test keys but checked for live keys
- Failed currency-rate or payment API calls were not handled

## [1.0.0]

### Added

- Initial release of Fapshi Payments for WooCommerce

[Unreleased]: https://github.com/Fapshi/Plugins/compare/v1.2.0...HEAD
[1.2.0]: https://github.com/Fapshi/Plugins/releases/tag/v1.2.0
[1.0.0]: https://github.com/Fapshi/Plugins/releases/tag/v1.0.0
