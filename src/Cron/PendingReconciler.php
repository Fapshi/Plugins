<?php

namespace Fapshi\WooCommerce\Cron;

defined( 'ABSPATH' ) || exit;

use Fapshi\WooCommerce\Gateway\FapshiGateway;
use Fapshi\WooCommerce\Plugin;
use WC_Order;

/**
 * WP-Cron job (every 5 minutes) that expires / reconciles stale pending Fapshi orders.
 *
 * – Fetches up to 50 Fapshi orders still pending and older than the polling timeout, oldest first.
 * – Calls FapshiGateway::reconcile() on each.
 * – Orders pending > 24 h (the lifetime of a Fapshi payment link) are marked failed with a note.
 * – Unscheduled on plugin deactivation.
 *
 * Uses wc_get_orders(), so it works with both HPOS and legacy post storage.
 */
class PendingReconciler {

	public const HOOK     = 'fapshi_wc_reconcile_pending';
	public const INTERVAL = 'fapshi_wc_five_minutes';
	public const BATCH    = 50;

	/**
	 * Registers the custom cron interval, binds the run() callback, and schedules
	 * the event on the first load after activation (idempotent thereafter).
	 */
	public function register(): void {
		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				if ( ! isset( $schedules[ self::INTERVAL ] ) ) {
					$schedules[ self::INTERVAL ] = array(
						'interval' => 5 * MINUTE_IN_SECONDS,
						'display'  => __( 'Every 5 minutes', 'fapshi-payments-for-woocommerce' ),
					);
				}
				return $schedules;
			}
		);

		add_action( self::HOOK, array( $this, 'run' ) );

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), self::INTERVAL, self::HOOK );
		}
	}

	public function run(): void {
		$gateway = Plugin::gateway();
		if ( ! $gateway || ! $gateway->hasCredentials() ) {
			return;
		}

		$orders = wc_get_orders(
			array(
				'status'         => 'pending',
				'payment_method' => FapshiGateway::ID,
				'date_created'   => '<' . ( time() - $gateway->getPendingTimeout() * MINUTE_IN_SECONDS ),
				'orderby'        => 'date',
				'order'          => 'ASC',
				'limit'          => self::BATCH,
			)
		);

		$cutoff_24h = time() - DAY_IN_SECONDS;

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || '' === (string) $order->get_transaction_id() ) {
				continue;
			}

			$gateway->reconcile( $order );

			$created = $order->get_date_created();
			if ( $order->has_status( 'pending' ) && $created && $created->getTimestamp() < $cutoff_24h ) {
				$order->update_status( 'failed', __( 'Fapshi: no payment confirmation received after 24 hours. Order marked failed.', 'fapshi-payments-for-woocommerce' ) );
				wc_get_logger()->error(
					'Fapshi: order force-failed — no confirmation after 24 h',
					array(
						'source'   => FapshiGateway::LOG_SOURCE,
						'order_id' => $order->get_id(),
					)
				);
			}
		}
	}

	/** Called on plugin deactivation to remove the scheduled event. */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
		}
	}
}
