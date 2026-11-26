<?php

namespace Fapshi\WooCommerce\Status;

defined( 'ABSPATH' ) || exit;

use Fapshi\WooCommerce\Gateway\FapshiGateway;
use Fapshi\WooCommerce\Plugin;
use WC_Order;

/**
 * REST route polled by pending-status.js on the order confirmation page.
 *
 * GET /wp-json/fapshi-wc/v1/status/{orderId}?key=wc_order_…
 *
 * Requires the order key (the same secret that is in the order-received URL),
 * compared with hash_equals, so order statuses cannot be enumerated by ID.
 * Calls reconcile() at most once every 4 s per order (transient lock).
 * Never returns customer details — only { status: "pending"|"complete"|"failed" }.
 */
class StatusEndpoint {

	public const NAMESPACE = 'fapshi-wc/v1';
	public const ROUTE     = '/status/(?P<id>\d+)';

	public function register(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle' ),
				// Public access is intentional: guest customers see the confirmation page too.
				// Security is enforced inside handle() via the order key.
				'permission_callback' => '__return_true',
				'args'                => array(
					'id'  => array(
						'validate_callback' => function ( $v ) {
							return is_numeric( $v ) && (int) $v > 0;
						},
						'sanitize_callback' => 'absint',
						'required'          => true,
					),
					'key' => array(
						'sanitize_callback' => 'sanitize_text_field',
						'required'          => false,
						'default'           => '',
					),
				),
			)
		);
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id = (int) $request->get_param( 'id' );
		$key      = (string) ( $request->get_param( 'key' ) ?? '' );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || FapshiGateway::ID !== $order->get_payment_method() ) {
			return new \WP_REST_Response( array( 'status' => 'failed' ), 200 );
		}

		if ( '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return new \WP_REST_Response( array( 'status' => 'failed' ), 403 );
		}

		self::maybeReconcile( $order );

		if ( $order->is_paid() ) {
			return new \WP_REST_Response(
				array(
					'status'   => 'complete',
					'operator' => self::operatorFromMedium( (string) $order->get_meta( FapshiGateway::META_MEDIUM ) ),
				),
				200
			);
		}

		if ( $order->has_status( 'pending' ) ) {
			return new \WP_REST_Response( array( 'status' => 'pending' ), 200 );
		}

		return new \WP_REST_Response( array( 'status' => 'failed' ), 200 );
	}

	/** Rate-limits reconcile() to once per 4 s per order (matches the client poll interval). */
	public static function maybeReconcile( WC_Order $order ): void {
		if ( $order->is_paid() ) {
			return;
		}
		$lock_key = 'fapshi_wc_status_lock_' . $order->get_id();
		if ( false !== get_transient( $lock_key ) ) {
			return;
		}
		set_transient( $lock_key, 1, 4 );

		$gateway = Plugin::gateway();
		if ( $gateway ) {
			$gateway->reconcile( $order );
		}
	}

	/** Fapshi returns 'mobile money' for MTN Mobile Money and 'orange money' for Orange Money. */
	public static function operatorFromMedium( string $medium ): string {
		$medium = strtolower( $medium );
		if ( 'mobile money' === $medium ) {
			return 'mtn';
		}
		return 'orange money' === $medium ? 'orange' : '';
	}
}
