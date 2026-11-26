<?php

namespace Fapshi\WooCommerce\Blocks;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Fapshi\WooCommerce\Gateway\FapshiGateway;
use Fapshi\WooCommerce\Plugin;

/**
 * Makes the Fapshi gateway available in WooCommerce's block-based checkout.
 * The front-end part lives in assets/js/blocks-checkout.js.
 */
final class FapshiBlocksSupport extends AbstractPaymentMethodType {

	/** @var string Must match the gateway ID. */
	protected $name = FapshiGateway::ID;

	public function initialize() {
		$this->settings = get_option( 'woocommerce_' . FapshiGateway::ID . '_settings', array() );
	}

	public function is_active() {
		$gateway = Plugin::gateway();
		return $gateway ? $gateway->is_available() : false;
	}

	public function get_payment_method_script_handles() {
		Plugin::registerOverlayScript();
		wp_register_script(
			'fapshi-wc-blocks-checkout',
			FAPSHI_WC_URL . 'assets/js/blocks-checkout.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', Plugin::OVERLAY_HANDLE ),
			FAPSHI_WC_VERSION,
			true
		);
		wp_enqueue_style(
			'fapshi-wc-checkout',
			FAPSHI_WC_URL . 'assets/css/checkout.css',
			array(),
			FAPSHI_WC_VERSION
		);
		return array( 'fapshi-wc-blocks-checkout' );
	}

	/** Exposed to the script as wc.wcSettings.getSetting( 'fapshi_data' ). */
	public function get_payment_method_data() {
		$gateway = Plugin::gateway();

		return array(
			'title'       => $gateway ? $gateway->title : __( 'Mobile Money (MTN / Orange)', 'fapshi-payments-for-woocommerce' ),
			'description' => $gateway ? $gateway->description : '',
			'paymentMode' => $gateway ? $gateway->getEffectivePaymentMode() : 'initiate',
			'supports'    => $gateway ? array_values( $gateway->supports ) : array( 'products' ),
			'images'      => array(
				'momo' => esc_url( FAPSHI_WC_URL . 'assets/images/momo.png' ),
				'om'   => esc_url( FAPSHI_WC_URL . 'assets/images/om.png' ),
			),
			'strings'     => array(
				'mtn'              => __( 'MTN MoMo', 'fapshi-payments-for-woocommerce' ),
				'orange'           => __( 'Orange Money', 'fapshi-payments-for-woocommerce' ),
				'phoneLabel'       => __( 'Mobile Money Phone Number', 'fapshi-payments-for-woocommerce' ),
				'phonePlaceholder' => __( 'e.g. 677 12 34 56', 'fapshi-payments-for-woocommerce' ),
				'phoneDesc'        => __( 'Enter the phone number registered with MTN Mobile Money or Orange Money.', 'fapshi-payments-for-woocommerce' ),
				'phoneError'       => __( 'Enter a Cameroonian mobile number, e.g. 677 12 34 56.', 'fapshi-payments-for-woocommerce' ),
				'redirectNotice'   => __( 'You will be redirected to Fapshi\'s secure page to complete your payment via Mobile Money.', 'fapshi-payments-for-woocommerce' ),
			),
		);
	}
}
