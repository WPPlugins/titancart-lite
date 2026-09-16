<?php
/**
 * Payment commit helper — the browser-independent commit entry point.
 *
 * WHY THIS CLASS EXISTS (S504, B26)
 * ---------------------------------
 * `CheckoutManager::place_order()` defers the commit for every gateway whose
 * success at placement means "started", not "paid" (`requires_action`). The
 * commit therefore happens in `finalize_order()`, and until S504 the only
 * things that called it were:
 *
 *   - the browser, via `POST /checkout/finalize` (Stripe + the Venmo JS), and
 *   - the two PayPal-family capture legs (S502, KI-149).
 *
 * That left Stripe depending entirely on the shopper's tab surviving 3DS: the
 * webhook marked the transaction completed, advanced the order to `processing`
 * and emailed the confirmation, but nothing on that path committed. Money
 * moved, the order read Processing, and stock, the cart and every
 * `titancart_order_committed` consumer were untouched.
 *
 * S502's `PaymentsModule::finalize_after_capture()` was the right shape but
 * the wrong home: it lived inside the `paypal-capture-methods` Lite strip
 * region, and Stripe ships in Lite. Calling it from the Stripe path would have
 * produced a Lite build that passes `php -l` and fatals on the first webhook.
 * The helper is promoted here, outside every strip region, so one
 * implementation serves all three callers:
 *
 *   1. `PaymentsModule::handle_paypal_return()`   — PayPal/Venmo redirect leg
 *   2. `PaymentsModule::paypal_capture_rest()`    — PayPal/Venmo JS leg
 *   3. `StripeGateway::on_payment_intent_succeeded()` — Stripe webhook
 *   4. `PaymentReconciler::run()`                 — the no-webhook backstop
 *
 * SAFETY
 * ------
 * Additive, never a second commit path. `finalize_order()` runs its own
 * security gate (`verify_async_payment()` re-reads the payment from the
 * gateway) and its own idempotency guard (`tc_orders.committed_at`,
 * Migration 70), so a later browser finalize on the same order is a harmless
 * `already_finalized` no-op. Never throws: by the time we are here the money
 * has moved and the customer may be mid-redirect — a finalize hiccup is a log
 * line for the merchant, not a 500 for the shopper or a webhook retry storm.
 *
 * @package TitanCart\Modules\Payments
 */

namespace TitanCart\Modules\Payments;

use TitanCart\Modules\Checkout\CheckoutManager;
use TitanCart\Core\LogService;

defined( 'ABSPATH' ) || exit;

class PaymentCommit {

	/**
	 * Commit an order whose payment has been verified as settled.
	 *
	 * @param  int    $order_id     Order primary key.
	 * @param  string $context      Short caller label for the log line
	 *                              (e.g. 'stripe-webhook', 'paypal-capture').
	 * @param  bool   $log_refusal  Whether a refusal deserves a warning. True for
	 *                              every gateway caller — they only call after the
	 *                              gateway confirmed settlement, so a refusal is
	 *                              anomalous. The reconciler passes false when it
	 *                              is speculatively re-checking an order whose
	 *                              transaction is still pending, where "not
	 *                              settled yet" is the ordinary answer and an
	 *                              hourly warning would be noise.
	 * @return bool   True when the order is committed (now or already).
	 */
	public static function finalize( int $order_id, string $context = 'gateway', bool $log_refusal = true ): bool {
		if ( $order_id <= 0 ) {
			return false;
		}

		try {
			$manager = new CheckoutManager();
			$result  = $manager->finalize_order( $order_id );

			if ( ! empty( $result['success'] ) ) {
				return true;
			}

			if ( ! $log_refusal ) {
				return false;
			}

			// The gateway said settled and finalize disagreed. That is worth the
			// merchant's attention — it is the shape where money has moved and
			// the order's side effects have not run.
			LogService::warning(
				'payments',
				'commit_refused',
				sprintf(
					'Commit refused for order %s (%s) — %s',
					self::order_label( $order_id ),
					$context,
					(string) ( $result['message'] ?? 'unknown' )
				),
				[
					'object_type' => 'order',
					'object_id'   => $order_id,
					'context'     => $context,
				]
			);
		} catch ( \Throwable $e ) {
			LogService::error(
				'payments',
				'commit_threw',
				sprintf(
					'Commit threw for order %s (%s) — %s',
					self::order_label( $order_id ),
					$context,
					$e->getMessage()
				),
				[
					'object_type' => 'order',
					'object_id'   => $order_id,
					'context'     => $context,
				]
			);
		}

		return false;
	}

	/**
	 * Resolve an order id to its order NUMBER for logging (#754 — name it,
	 * never number it). Falls back to the id only when the row is unreadable.
	 *
	 * @param  int $order_id
	 * @return string
	 */
	private static function order_label( int $order_id ): string {
		try {
			$db     = titancart_db();
			$table  = $db->table( 'orders' );
			$number = $db->getField(
				"SELECT order_number FROM {$table} WHERE id = ?i LIMIT 1",
				$order_id
			);

			if ( $number ) {
				return (string) $number;
			}
		} catch ( \Throwable $e ) {
			// Fall through to the id form.
		}

		return 'id ' . $order_id;
	}
}
