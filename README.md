<p align="center">
  <img src="assets/images/logo.svg" alt="Fapshi Logo" width="140">
</p>

# Fapshi Payments for WooCommerce

Accept MTN Mobile Money and Orange Money payments on your WooCommerce store using Fapshi.

This plugin allows merchants using WooCommerce to securely collect payments through Fapshi's mobile money infrastructure; the leading payment gateway for Cameroon.

## Table of Contents

- [Introduction](#introduction)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Best Practices](#best-practices)
- [Debugging Errors](#debugging-errors)
- [Support](#support)
- [Contribution Guidelines](#contribution-guidelines)
- [License](#license)
- [Changelog](#changelog)

## Introduction

The Fapshi Payments for WooCommerce plugin enables stores using WooCommerce to accept payments directly through the Fapshi payment gateway.

Fapshi provides a secure and reliable mobile money infrastructure built for Cameroon. Customers pay with MTN Mobile Money or Orange Money. In the default mode they are redirected to Fapshi's secure payment page and brought back to your store once they have paid; with direct pay enabled, they enter their phone number at checkout, receive a USSD prompt on their device, and approve with their PIN without leaving your store.

## Features

- **Initiate pay (default):** redirect to Fapshi's hosted payment page, return to the store after payment
- **Direct pay:** customer stays on your store; a USSD push is sent to their phone for approval
- Automatic fallback from direct pay to initiate pay when your Fapshi service does not have direct pay enabled on live
- Supports both the classic checkout and the block-based Checkout (WooCommerce's default)
- Compatible with High-Performance Order Storage (HPOS)
- Real-time payment status overlay at checkout, and status polling on the order confirmation page
- Webhook handling; the order is updated as soon as Fapshi confirms. Webhook bodies are never trusted: the status is always re-fetched from Fapshi
- Optional webhook secret (`x-wh-secret` header) verification
- Background cron job that reconciles pending orders and fails them after 24 hours without confirmation
- Orders stay **pending** until Fapshi confirms the payment; stock is reduced only once paid

## Requirements

Before installing the plugin, ensure the following:

- An activated [Fapshi account](https://docs.fapshi.com/en/guides/getting-started/activate-account)
- A [Fapshi service](https://docs.fapshi.com/en/api-reference/create-a-service) to get the [API Keys](https://docs.fapshi.com/en/api-reference/preliminary-knowledge/api-credentials)
- WordPress 6.5+
- WooCommerce 8.2+ (tested up to 11.3)
- PHP 7.4+
- Store currency set to **XAF** (Central African CFA franc)

## Installation

**From WordPress.org (recommended for production)**

1. In your WordPress admin, go to **Plugins > Add New** and search for "Fapshi Payments for WooCommerce".
2. Click **Install Now**, then **Activate**.

**From GitHub (manual)**

1. Download the latest release zip from the [Releases page](../../releases) — not the "Download ZIP" button on the main page, which includes dev files.
2. In your WordPress admin, go to **Plugins > Add New > Upload Plugin** and upload the zip.
3. Click **Activate Plugin**.

**For contributors / local development**

1. Clone this repository into your WordPress `wp-content/plugins/` directory.
2. Activate the **Fapshi Payments for WooCommerce** plugin from the WordPress admin. The plugin ships its own autoloader, so it works without any extra build step.
3. Make sure [WooCommerce](https://woocommerce.com) 8.2+ is installed and active.

## Configuration

1. Go to **WooCommerce > Settings > Payments** in the WordPress admin dashboard.
2. Click on **Fapshi (MTN MoMo & Orange Money)** and enable it.
3. Enter your live and/or sandbox API user and API key.
4. Choose your preferred payment mode; **Initiate pay** (default) or **Direct pay**.
5. Tick **Enable live mode** when you are ready to collect real money; leave it unticked to use the sandbox.
6. Copy the **Webhook URL** shown in settings and paste it into your Fapshi dashboard. If you set a webhook secret there, enter the same value in **Webhook Secret**.
7. Save, then use the **Test connection** button to verify your credentials before going live.

The payment method is only shown at checkout when the store currency is XAF and credentials are saved for the current mode.

> **Upgrading from 1.0.x:** your credentials, live/sandbox setting and webhook URL are kept. The "Accept just card payments" option was removed; the plugin now supports MTN Mobile Money and Orange Money only.

## Best Practices

- Keep your Fapshi API keys secure and never commit them to source control.
- Use your Fapshi sandbox keys for development and testing.
- Leave live mode off while testing; this routes payments through the sandbox.
- Set up your webhook URL in the Fapshi dashboard as early as possible; use a tunnel tool such as `cloudflared` or `ngrok` for local development.
- Direct pay is disabled by default on live Fapshi accounts. If you choose direct pay, [activate it](https://www.fapshi.com/en/help-and-support/how-to-activate-direct-pay-for-your-fapshi-api) before going live, or customers will be redirected to Fapshi's payment page instead.

## Debugging Errors

Enable WordPress debugging in `wp-config.php`:

```php
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', true);
define('WP_DEBUG_DISPLAY', false);
```

Check `wp-content/debug.log` for errors generated by the plugin. WooCommerce's own log (under **WooCommerce > Status > Logs**, source `fapshi-payments-for-woocommerce`) also records API failures with order ID and transaction ID context. Every payment step is also recorded in the order notes.

## Support

If you run into issues, open an issue in this repository with as much detail as possible: PHP version, WordPress version, WooCommerce version, classic or block checkout, payment mode, and steps to reproduce.

For questions about Fapshi's API or merchant account, contact [Fapshi support](mailto:support@fapshi.com).

## Contribution Guidelines

Contributions are welcome! Because this repository is maintained by the Fapshi team, **direct pushes to this repository are not permitted**. To contribute:

1. **Fork** the repository to your own GitHub account.
2. Create a feature branch from `main` in your fork.
3. Make your changes and add tests for any new behaviour.
4. Submit a **pull request** to this repository with a clear description of what you changed and why.

Please follow [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/).

## License

This project is licensed under the **GPL-2.0-or-later** License. See the [GNU General Public License](https://www.gnu.org/licenses/gpl-2.0.html) for details.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for the full release history.
