<?php
/**
 * Plugin Name:          Fapshi Payments for WooCommerce
 * Plugin URI:           https://github.com/Fapshi/Plugins
 * Description:          Accept MTN Mobile Money and Orange Money payments in Cameroon on your WooCommerce store with Fapshi.
 * Version:              1.2.0
 * Author:               Fapshi
 * Author URI:           https://fapshi.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          fapshi-payments-for-woocommerce
 * Domain Path:          /languages
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * WC tested up to:      11.3
 *
 * @package Fapshi\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'FAPSHI_WC_VERSION', '1.2.0' );
define( 'FAPSHI_WC_FILE', __FILE__ );
define( 'FAPSHI_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'FAPSHI_WC_URL', plugin_dir_url( __FILE__ ) );

/*
 * PSR-4 autoloader for the Fapshi\WooCommerce namespace (src/).
 * No Composer install or build step is needed to run the plugin.
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Fapshi\\WooCommerce\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = FAPSHI_WC_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Unschedule the cron job when the plugin is deactivated.
register_deactivation_hook( __FILE__, array( \Fapshi\WooCommerce\Cron\PendingReconciler::class, 'unschedule' ) );

// Declare compatibility with High-Performance Order Storage and the block-based checkout.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) || ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '8.2', '<' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . wp_kses_post(
						sprintf(
							/* translators: %s: minimum required WooCommerce version */
							__( '<strong>Fapshi Payments for WooCommerce</strong> requires WooCommerce %s or higher. Please install or update WooCommerce.', 'fapshi-payments-for-woocommerce' ),
							'8.2'
						)
					) . '</p></div>';
				}
			);
			return;
		}

		( new \Fapshi\WooCommerce\Plugin() )->boot();
	}
);
