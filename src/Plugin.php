<?php

namespace Fapshi\WooCommerce;

defined( 'ABSPATH' ) || exit;

use Fapshi\WooCommerce\Api\FapshiClient;
use Fapshi\WooCommerce\Api\FapshiException;
use Fapshi\WooCommerce\Blocks\FapshiBlocksSupport;
use Fapshi\WooCommerce\Cron\PendingReconciler;
use Fapshi\WooCommerce\Gateway\FapshiGateway;
use Fapshi\WooCommerce\Status\StatusEndpoint;
use WC_Order;

/**
 * Wires all plugin hooks together. Boot once from the main plugin file.
 */
class Plugin {

	public const OVERLAY_HANDLE = 'fapshi-wc-payment-overlay';

	public function boot(): void {
		load_plugin_textdomain( 'fapshi-payments-for-woocommerce', false, dirname( plugin_basename( FAPSHI_WC_FILE ) ) . '/languages' );

		add_filter( 'woocommerce_payment_gateways', array( $this, 'registerGateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'registerBlocksSupport' ) );

		// Webhook: ?wc-api=wc_fapshi_gateway (same URL as 1.0.x).
		add_action( 'woocommerce_api_wc_fapshi_gateway', array( $this, 'handleWebhook' ) );

		add_action( 'rest_api_init', array( new StatusEndpoint(), 'register' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueueCheckoutAssets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueueConfirmationAssets' ) );

		add_action( 'admin_notices', array( $this, 'maybeShowAdminNotices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAdminAssets' ) );
		add_action( 'wp_ajax_fapshi_wc_test_connection', array( $this, 'handleTestConnection' ) );
		add_action( 'wp_ajax_fapshi_wc_retry_direct_pay', array( $this, 'handleRetryDirectPay' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( FAPSHI_WC_FILE ), array( $this, 'addPluginActionLinks' ) );
		add_filter( 'plugin_row_meta', array( $this, 'addPluginRowMeta' ), 10, 2 );

		( new PendingReconciler() )->register();
	}

	/**
	 * Returns the gateway instance WooCommerce created, or null if unavailable.
	 */
	public static function gateway(): ?FapshiGateway {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ FapshiGateway::ID ] ?? null;
		return $gateway instanceof FapshiGateway ? $gateway : null;
	}

	/**
	 * @param array<int, string|object> $gateways
	 * @return array<int, string|object>
	 */
	public function registerGateway( array $gateways ): array {
		$gateways[] = FapshiGateway::class;
		return $gateways;
	}

	/** @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry */
	public function registerBlocksSupport( $registry ): void {
		if ( class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			$registry->register( new FapshiBlocksSupport() );
		}
	}

	public function handleWebhook(): void {
		$gateway = self::gateway();
		if ( ! $gateway ) {
			wp_send_json( array( 'error' => 'Gateway unavailable' ), 503 );
		}
		$gateway->handleWebhook();
	}

	// -------------------------------------------------------------------------
	// Front-end assets
	// -------------------------------------------------------------------------

	/**
	 * Registers the payment-pending overlay shared by the classic and block checkouts.
	 * Safe to call more than once.
	 */
	public static function registerOverlayScript(): void {
		if ( wp_script_is( self::OVERLAY_HANDLE, 'registered' ) ) {
			return;
		}

		$gateway = self::gateway();

		wp_register_script( self::OVERLAY_HANDLE, FAPSHI_WC_URL . 'assets/js/payment-overlay.js', array(), FAPSHI_WC_VERSION, true );
		wp_localize_script(
			self::OVERLAY_HANDLE,
			'fapshiOverlayData',
			array(
				'restBase' => esc_url_raw( rest_url( StatusEndpoint::NAMESPACE ) ),
				'maxMs'    => ( $gateway ? $gateway->getPendingTimeout() : 3 ) * 60 * 1000,
				'images'   => array(
					'momo' => esc_url( FAPSHI_WC_URL . 'assets/images/momo.png' ),
					'om'   => esc_url( FAPSHI_WC_URL . 'assets/images/om.png' ),
				),
				'strings'  => array(
					'pending'    => __( 'Check your phone and enter your PIN to approve the payment.', 'fapshi-payments-for-woocommerce' ),
					'mtnUssd'    => __( 'If you don\'t receive the pop-up, dial *126# to confirm.', 'fapshi-payments-for-woocommerce' ),
					'orangeUssd' => __( 'If you don\'t receive the pop-up, dial #150*50# to confirm.', 'fapshi-payments-for-woocommerce' ),
					'success'    => __( 'Your payment has been received. Thank you!', 'fapshi-payments-for-woocommerce' ),
					'failed'     => __( 'Either you cancelled the transaction, don\'t have enough funds or there\'s a network issue. Try again.', 'fapshi-payments-for-woocommerce' ),
					'retry'      => __( 'Return', 'fapshi-payments-for-woocommerce' ),
					'mtn'        => __( 'MTN MoMo', 'fapshi-payments-for-woocommerce' ),
					'orange'     => __( 'Orange Money', 'fapshi-payments-for-woocommerce' ),
				),
			)
		);
	}

	/** Classic checkout and "Pay for order" page: operator logo next to the phone field. */
	public function enqueueCheckoutAssets(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}

		self::registerOverlayScript();
		wp_enqueue_style( 'fapshi-wc-checkout', FAPSHI_WC_URL . 'assets/css/checkout.css', array(), FAPSHI_WC_VERSION );
		wp_enqueue_script( 'fapshi-wc-checkout', FAPSHI_WC_URL . 'assets/js/checkout.js', array( 'jquery', self::OVERLAY_HANDLE ), FAPSHI_WC_VERSION, true );
		wp_localize_script(
			'fapshi-wc-checkout',
			'fapshiCheckoutData',
			array(
				'images'  => array(
					'momo' => esc_url( FAPSHI_WC_URL . 'assets/images/momo.png' ),
					'om'   => esc_url( FAPSHI_WC_URL . 'assets/images/om.png' ),
				),
				'strings' => array(
					'mtn'    => __( 'MTN MoMo', 'fapshi-payments-for-woocommerce' ),
					'orange' => __( 'Orange Money', 'fapshi-payments-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Enqueues the polling UI on the order-received page for Fapshi orders that are still pending.
	 * Works for both the classic and the block-theme order confirmation page.
	 */
	public function enqueueConfirmationAssets(): void {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}

		$order_id = absint( get_query_var( 'order-received' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the access check.
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order instanceof WC_Order || FapshiGateway::ID !== $order->get_payment_method() ) {
			return;
		}
		if ( '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return;
		}

		// Customer just returned from Fapshi or was sent here after the USSD push: check once now.
		StatusEndpoint::maybeReconcile( $order );

		if ( $order->is_paid() || ! $order->has_status( 'pending' ) ) {
			return;
		}

		$gateway = self::gateway();

		wp_enqueue_style( 'fapshi-wc-pending-status', FAPSHI_WC_URL . 'assets/css/pending-status.css', array(), FAPSHI_WC_VERSION );
		wp_enqueue_script( 'fapshi-wc-pending-status', FAPSHI_WC_URL . 'assets/js/pending-status.js', array(), FAPSHI_WC_VERSION, true );
		wp_localize_script(
			'fapshi-wc-pending-status',
			'fapshiPendingData',
			array(
				'restUrl'  => esc_url_raw( rest_url( StatusEndpoint::NAMESPACE ) ),
				'orderId'  => $order->get_id(),
				'key'      => $order->get_order_key(),
				'mode'     => (string) $order->get_meta( FapshiGateway::META_PAYMENT_MODE ),
				'operator' => (string) $order->get_meta( FapshiGateway::META_OPERATOR_HINT ),
				'maxMs'    => ( $gateway ? $gateway->getPendingTimeout() : 3 ) * 60 * 1000,
				'payUrl'   => esc_url_raw( $order->get_checkout_payment_url() ),
				'images'   => array(
					'momo' => esc_url( FAPSHI_WC_URL . 'assets/images/momo.png' ),
					'om'   => esc_url( FAPSHI_WC_URL . 'assets/images/om.png' ),
				),
				'strings'  => array(
					'pending'    => __( 'Check your phone and enter your PIN to approve the payment.', 'fapshi-payments-for-woocommerce' ),
					'confirming' => __( 'Confirming your payment with Fapshi…', 'fapshi-payments-for-woocommerce' ),
					'mtnUssd'    => __( 'If you don\'t receive the pop-up, dial *126# to confirm.', 'fapshi-payments-for-woocommerce' ),
					'orangeUssd' => __( 'If you don\'t receive the pop-up, dial #150*50# to confirm.', 'fapshi-payments-for-woocommerce' ),
					'success'    => __( 'Your payment has been received. Thank you!', 'fapshi-payments-for-woocommerce' ),
					'failed'     => __( 'Either you cancelled the transaction, don\'t have enough funds or there\'s a network issue.', 'fapshi-payments-for-woocommerce' ),
					'retry'      => __( 'Try again', 'fapshi-payments-for-woocommerce' ),
					'mtn'        => __( 'MTN MoMo', 'fapshi-payments-for-woocommerce' ),
					'orange'     => __( 'Orange Money', 'fapshi-payments-for-woocommerce' ),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Admin
	// -------------------------------------------------------------------------

	/**
	 * Warns about missing credentials, an unsupported store currency, or Direct Pay not
	 * yet activated on the live account.
	 */
	public function maybeShowAdminNotices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$gateway = self::gateway();
		if ( ! $gateway || 'yes' !== $gateway->enabled ) {
			return;
		}

		$settings_url = self::settingsUrl();
		$link_tags    = array(
			'a'      => array(
				'href'   => array(),
				'target' => array(),
				'rel'    => array(),
			),
			'strong' => array(),
		);

		if ( ! $gateway->hasCredentials() ) {
			$message = $gateway->isTestMode()
				/* translators: %s: URL of the Fapshi settings page */
				? __( '<strong>Fapshi:</strong> add your sandbox API user and API key <a href="%s">in the settings</a>, or enable live mode and add your live credentials.', 'fapshi-payments-for-woocommerce' )
				/* translators: %s: URL of the Fapshi settings page */
				: __( '<strong>Fapshi:</strong> live mode is enabled but your live API user or API key is missing. Add them <a href="%s">in the settings</a>.', 'fapshi-payments-for-woocommerce' );
			printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses( sprintf( $message, esc_url( $settings_url ) ), $link_tags ) );
		}

		if ( ! FapshiGateway::isCurrencySupported() ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				wp_kses(
					sprintf(
						/* translators: %s: URL of the WooCommerce general settings page */
						__( '<strong>Fapshi:</strong> Mobile Money payments are only offered when the store currency is XAF (CFA Franc). <a href="%s">Change the store currency</a>.', 'fapshi-payments-for-woocommerce' ),
						esc_url( admin_url( 'admin.php?page=wc-settings&tab=general' ) )
					),
					$link_tags
				)
			);
		}

		if ( FapshiGateway::isDirectPayUnavailable() && ! $gateway->isTestMode() && 'direct' === $gateway->getPaymentMode() ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				wp_kses(
					sprintf(
						/* translators: %s: URL of the Direct Pay activation guide */
						__( '<strong>Fapshi:</strong> Direct Pay is not yet activated on your live account, so customers are redirected to Fapshi\'s payment page instead. <a href="%s" target="_blank" rel="noopener noreferrer">Follow this guide</a> to activate it, then click "Retry Direct Pay" in the Fapshi settings.', 'fapshi-payments-for-woocommerce' ),
						esc_url( FapshiGateway::DIRECT_PAY_GUIDE )
					),
					$link_tags
				)
			);
		}
	}

	/** Enqueues the settings-page stylesheet and script — only on the Fapshi settings section. */
	public function enqueueAdminAssets(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only page detection.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'wc-settings' !== $page || FapshiGateway::ID !== $section ) {
			return;
		}

		wp_enqueue_style( 'fapshi-wc-settings', FAPSHI_WC_URL . 'assets/css/fapshi-settings.css', array(), FAPSHI_WC_VERSION );
		wp_enqueue_script( 'fapshi-wc-settings', FAPSHI_WC_URL . 'assets/js/admin-settings.js', array( 'jquery' ), FAPSHI_WC_VERSION, true );
		wp_localize_script(
			'fapshi-wc-settings',
			'fapshiAdminData',
			array(
				'strings' => array(
					'copied'            => __( 'Copied!', 'fapshi-payments-for-woocommerce' ),
					'copy'              => __( 'Copy', 'fapshi-payments-for-woocommerce' ),
					'requestFailed'     => __( 'Request failed.', 'fapshi-payments-for-woocommerce' ),
					'retrying'          => __( 'Retrying…', 'fapshi-payments-for-woocommerce' ),
					'activateDirectPay' => __( 'Activate Direct Pay →', 'fapshi-payments-for-woocommerce' ),
					'testing'           => __( 'Testing…', 'fapshi-payments-for-woocommerce' ),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Admin-ajax: test connection / retry direct pay
	// -------------------------------------------------------------------------

	public function handleTestConnection(): void {
		$gateway = $this->authorizeAjax( 'fapshi_wc_test_connection' );

		// Test the values currently on screen (possibly unsaved); blank fields fall back to
		// the saved option, since password inputs are never pre-filled.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorizeAjax().
		$is_test = isset( $_POST['go_live'] )
			? 'yes' !== sanitize_key( wp_unslash( $_POST['go_live'] ) )
			: $gateway->isTestMode();
		$prefix  = $is_test ? 'test_' : 'live_';
		$posted  = static function ( string $field ): string {
			return isset( $_POST[ $field ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) : '';
		};
		$api_user     = '' !== $posted( 'api_user' ) ? $posted( 'api_user' ) : (string) $gateway->get_option( $prefix . 'api_user', '' );
		$api_key      = '' !== $posted( 'api_key' ) ? $posted( 'api_key' ) : (string) $gateway->get_option( $prefix . 'api_key', '' );
		$payment_mode = '' !== $posted( 'payment_mode' ) ? $posted( 'payment_mode' ) : $gateway->getPaymentMode();
		// phpcs:enable

		if ( '' === $api_user || '' === $api_key ) {
			wp_send_json_error(
				array(
					'message' => $is_test
						? __( 'Enter your sandbox API user and API key first.', 'fapshi-payments-for-woocommerce' )
						: __( 'Enter your live API user and API key first.', 'fapshi-payments-for-woocommerce' ),
				)
			);
		}

		$client = new FapshiClient( $api_user, $api_key, $is_test );

		try {
			$client->balance();
		} catch ( FapshiException $e ) {
			wp_send_json_error( array( 'message' => sanitize_text_field( $e->getMessage() ) ) );
		}

		// In live mode with direct pay selected, check whether direct pay is activated.
		if ( ! $is_test && 'direct' === $payment_mode ) {
			if ( ! $this->probeDirectPay( $client ) ) {
				update_option( FapshiGateway::OPT_DIRECT_PAY_UNAVAILABLE, '1' );
				wp_send_json_success(
					array(
						'message'          => __( 'Credentials valid, but Direct Pay is not yet activated for your live account.', 'fapshi-payments-for-woocommerce' ),
						'directPayWarning' => true,
						'guide'            => FapshiGateway::DIRECT_PAY_GUIDE,
					)
				);
			}
			delete_option( FapshiGateway::OPT_DIRECT_PAY_UNAVAILABLE );
		}

		wp_send_json_success(
			array(
				'message' => $is_test
					? __( 'Connection successful (sandbox).', 'fapshi-payments-for-woocommerce' )
					: __( 'Connection successful (live).', 'fapshi-payments-for-woocommerce' ),
			)
		);
	}

	public function handleRetryDirectPay(): void {
		$gateway = $this->authorizeAjax( 'fapshi_wc_retry_direct_pay' );

		// In sandbox mode direct pay is always available; just clear the flag.
		if ( $gateway->isTestMode() ) {
			delete_option( FapshiGateway::OPT_DIRECT_PAY_UNAVAILABLE );
			wp_send_json_success( array( 'message' => __( 'Direct Pay re-enabled.', 'fapshi-payments-for-woocommerce' ) ) );
		}

		$client = new FapshiClient( $gateway->getApiUser(), $gateway->getApiKey(), false );

		if ( ! $this->probeDirectPay( $client ) ) {
			update_option( FapshiGateway::OPT_DIRECT_PAY_UNAVAILABLE, '1' );
			wp_send_json_error(
				array(
					'message' => __( 'Direct Pay is still not activated on your live account.', 'fapshi-payments-for-woocommerce' ),
					'guide'   => FapshiGateway::DIRECT_PAY_GUIDE,
				)
			);
		}

		delete_option( FapshiGateway::OPT_DIRECT_PAY_UNAVAILABLE );
		wp_send_json_success( array( 'message' => __( 'Direct Pay is now active. The next order will use Direct Pay.', 'fapshi-payments-for-woocommerce' ) ) );
	}

	/**
	 * Probes the live direct-pay endpoint with an amount below Fapshi's minimum, so no
	 * payment prompt can be sent. A 403 means direct pay is not activated; any other
	 * response (e.g. 400 for the invalid amount) means the permission check passed.
	 */
	private function probeDirectPay( FapshiClient $client ): bool {
		try {
			$client->directPay(
				array(
					'amount'     => 1,
					'phone'      => '670000000',
					'externalId' => 'test-' . substr( md5( (string) time() ), 0, 8 ),
					'message'    => 'Connectivity test',
				)
			);
		} catch ( FapshiException $e ) {
			return 403 !== $e->getHttpCode();
		}
		return true;
	}

	/** Checks capability and nonce for the settings-page AJAX actions; returns the gateway. */
	private function authorizeAjax( string $action ): FapshiGateway {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'fapshi-payments-for-woocommerce' ) ), 403 );
		}
		if ( ! check_ajax_referer( $action, '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'fapshi-payments-for-woocommerce' ) ), 403 );
		}
		$gateway = self::gateway();
		if ( ! $gateway ) {
			wp_send_json_error( array( 'message' => __( 'The Fapshi gateway is not loaded.', 'fapshi-payments-for-woocommerce' ) ) );
		}
		return $gateway;
	}

	// -------------------------------------------------------------------------
	// Plugins list links
	// -------------------------------------------------------------------------

	public static function settingsUrl(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . FapshiGateway::ID );
	}

	/**
	 * Prepends a "Settings" link to the plugin's action links (left column, plugins list).
	 *
	 * @param array<int, string> $links
	 * @return array<int, string>
	 */
	public function addPluginActionLinks( array $links ): array {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::settingsUrl() ), esc_html__( 'Settings', 'fapshi-payments-for-woocommerce' ) )
		);
		return $links;
	}

	/**
	 * Adds "API Docs" and "Support" links to the plugin row meta.
	 *
	 * @param array<int, string> $links
	 * @param string             $file
	 * @return array<int, string>
	 */
	public function addPluginRowMeta( array $links, string $file ): array {
		if ( plugin_basename( FAPSHI_WC_FILE ) !== $file ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( 'https://docs.fapshi.com/en/api-reference' ),
			esc_html__( 'API Docs', 'fapshi-payments-for-woocommerce' )
		);

		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( 'mailto:support@fapshi.com' ),
			esc_html__( 'Support', 'fapshi-payments-for-woocommerce' )
		);

		return $links;
	}
}
