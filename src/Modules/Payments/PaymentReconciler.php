<?php
/**
 * Payment reconciler — the gateway-independent commit backstop (S504, B26).
 *
 * WHY A CRON AND NOT JUST A WEBHOOK CALL
 * --------------------------------------
 * Adding the commit to the Stripe webhook closes the hole for stores that
 * configured a signing secret. It closes nothing for stores that did not:
 * `StripeGateway::handle_webhook()` is fail-closed and rejects every unsigned
 * event with a 401, so on those stores the webhook never runs at all. The
 * shopper's card is charged client-side, the browser is then the ONLY thing
 * that can commit the order, and if it never returns the order sits forever
 * with money taken and nothing done — until the orphan sweep cancels it.
 *
 * This cron is the path that does not care whether a browser came back or a
 * webhook was configured. It re-reads the payment from the gateway and commits
 * when the gateway says the money is real.
 *
 * WHAT IT PICKS UP
 * ----------------
 *   - `committed_at IS NULL` (Migration 70) — the durable "not committed" fact,
 *     trusted ONLY for orders placed after the install floor (FLOOR_OPTION).
 *   - `stock_state = 'none'` — the independent second proof that nothing has
 *     been taken for this order yet (S504 fix, after TC-20260821-0002).
 *   - Any non-terminal status, `processing` included. B26's orders read
 *     `processing`, which is exactly why the orphan sweep cannot see them.
 *   - Latest charge/authorize transaction is `completed` or `pending`:
 *       * `completed` — the gateway already told us it settled. Looked back
 *         `reconcile_lookback_days` (default 30) but NEVER past the install
 *         floor. There is no backlog sweep: an order stranded before this
 *         code was installed stays a support case, by design (S504 §J2,
 *         patterns #775/#776) — a missed stranded order is a ticket, a
 *         re-committed one is duplicate stock and gift cards on live data.
 *       * `pending`  — still possibly in flight. Looked back only
 *         `reconcile_inflight_hours` (default 26, just past the orphan
 *         sweep's 24h default) so an abandoned checkout is not re-queried
 *         against the gateway every hour for a month.
 *
 * WHAT IT WILL NOT DO
 * -------------------
 *   - Commit a cancelled, refunded or failed order. Committing there would
 *     take stock for an order the merchant has already closed. Those are
 *     logged instead, by order number, for a human to look at.
 *   - Decide anything itself. Every candidate goes through
 *     `PaymentCommit::finalize()` → `CheckoutManager::finalize_order()`, whose
 *     security gate re-reads the payment from the gateway. A store whose
 *     gateway says "not settled" commits nothing.
 *   - Cost an API call on sync gateways. Only Stripe and PayPal override
 *     `verify_async_payment()`; every other gateway returns false without
 *     leaving the server.
 *
 * Safe to call manually for testing:
 *   wp cron event run tc_payments_reconcile
 *
 * @package TitanCart\Modules\Payments
 */

namespace TitanCart\Modules\Payments;

use TitanCart\Core\LogService;
use TitanCart\Services\SettingsService;

defined( 'ABSPATH' ) || exit;

class PaymentReconciler {

	/** Cron hook name. Scheduled in Installer::schedule_cron(). */
	const CRON_HOOK = 'tc_payments_reconcile';

	/**
	 * Option holding the earliest order this reconciler may ever touch (S504 fix).
	 *
	 * ⚠ THE REASON THIS EXISTS — read before removing it.
	 * `committed_at` only became truthful at Migration 70 (S502), and that
	 * migration backfilled **PayPal-gateway orders only**, because that was all
	 * KI-149 needed. Every pre-Migration-70 Stripe / Square / Authorize.net /
	 * Venmo / COD / offline order therefore has `committed_at IS NULL` while
	 * having been fully committed months ago. Without this floor the first cron
	 * run on any store with history re-commits those orders: stock decremented a
	 * second time, coupons re-burned, gift cards re-issued, points re-awarded.
	 * That happened for real on demoxpert (order TC-20260821-0002, placed
	 * 21 Aug, status completed, stock already reduced — re-committed at 09:07).
	 *
	 * So: `committed_at IS NULL` means "never committed" ONLY for orders placed
	 * after this code was installed. The floor is stamped the first time init()
	 * runs and never moves.
	 */
	const FLOOR_OPTION = 'tc_payments_reconcile_floor';

	/** Grace period before an uncommitted order is considered (minutes). */
	const DEFAULT_DELAY_MINUTES = 15;

	/** How far back to sweep orders with a COMPLETED transaction (days). */
	const DEFAULT_LOOKBACK_DAYS = 30;

	/** How far back to re-check orders still showing a PENDING transaction (hours). */
	const DEFAULT_INFLIGHT_HOURS = 26;

	/** Cap on orders processed per run, so one run cannot stall cron. */
	const BATCH_LIMIT = 50;

	/**
	 * How long an authorised-but-uncaptured card payment is re-checked (days).
	 * Covers Square's 7-day and Authorize.net's 30-day authorisation lifetimes,
	 * so the gateway's own expiry is what closes the order — there is no
	 * second clock here (B27 / F11, S524).
	 */
	const DEFAULT_AUTHORIZED_DAYS = 31;

	/**
	 * Register the WP-Cron action handler. Called from PaymentsModule::init().
	 * Idempotent — add_action dedupes identical callbacks.
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, [ self::class, 'run' ] );

		// Stamp the floor the first time this code ever loads on a store. Must
		// happen BEFORE the first cron run, which is why it lives here and not
		// in the activation hook — an upgrading store never runs activation.
		if ( ! get_option( self::FLOOR_OPTION ) ) {
			add_option( self::FLOOR_OPTION, gmdate( 'Y-m-d H:i:s' ), '', false );
		}

		// Re-arm for stores that UPGRADE into this version. Installer::schedule_cron()
		// only runs on activation, so without this an existing store would carry
		// the code and never run it. Same self-arming pattern LicenseManager uses.
		// Cheap: an autoloaded option read, and a no-op once scheduled.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + ( 10 * MINUTE_IN_SECONDS ), 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Cron handler — hourly.
	 */
	public static function run(): void {
		if ( ! SettingsService::bool( 'orders', 'reconcile_enabled', true ) ) {
			return;
		}

		// ⚠ Hard floor — see FLOOR_OPTION. No floor stamped yet means this code
		// has not completed an init(); refuse rather than sweep all of history.
		$floor = (string) get_option( self::FLOOR_OPTION, '' );
		if ( $floor === '' ) {
			return;
		}

		$delay_minutes  = self::setting_int( 'reconcile_delay_minutes',  self::DEFAULT_DELAY_MINUTES,  1 );
		$lookback_days  = self::setting_int( 'reconcile_lookback_days',  self::DEFAULT_LOOKBACK_DAYS,  1 );
		$inflight_hours = self::setting_int( 'reconcile_inflight_hours', self::DEFAULT_INFLIGHT_HOURS, 1 );

		$now           = time();
		$delay_cutoff  = gmdate( 'Y-m-d H:i:s', $now - ( $delay_minutes * MINUTE_IN_SECONDS ) );
		$settled_floor = gmdate( 'Y-m-d H:i:s', $now - ( $lookback_days * DAY_IN_SECONDS ) );
		$flight_floor  = gmdate( 'Y-m-d H:i:s', $now - ( $inflight_hours * HOUR_IN_SECONDS ) );

		// Never look further back than the install floor, whatever the settings say.
		if ( $settled_floor < $floor ) {
			$settled_floor = $floor;
		}
		if ( $flight_floor < $floor ) {
			$flight_floor = $floor;
		}

		// Authorised-but-uncaptured payments (B27 / F11, S524) get their own
		// pass: their orders already hold stock (stock_state = reduced), so the
		// query below never sees them, and their window is days, not hours.
		self::reconcile_authorizations( $floor, $delay_cutoff );

		$db             = titancart_db();
		$orders_table   = $db->table( 'orders' );
		$statuses_table = $db->table( 'order_statuses' );
		$txns_table     = $db->table( 'payment_transactions' );

		// The INNER JOIN resolves the LATEST charge/authorize row per order, so
		// the status test below reads the transaction that actually matters
		// rather than any historical retry.
		$candidates = $db->getArray(
			"SELECT o.id, o.order_number, os.handle AS status_handle, t.status AS txn_status
			 FROM {$orders_table} o
			 INNER JOIN {$statuses_table} os ON os.id = o.status_id
			 INNER JOIN {$txns_table} t ON t.id = (
			   SELECT t2.id FROM {$txns_table} t2
			   WHERE t2.order_id = o.id AND t2.type IN ('charge','authorize')
			   ORDER BY t2.id DESC LIMIT 1
			 )
			 WHERE o.committed_at IS NULL
			   AND o.deleted_at IS NULL
			   AND o.created_at >= ?s
			   AND o.stock_state = 'none'
			   AND o.created_at < ?s
			   AND (
			     ( t.status = 'completed' AND o.created_at >= ?s )
			     OR
			     ( t.status = 'pending'   AND o.created_at >= ?s )
			   )
			 ORDER BY o.id ASC
			 LIMIT ?i",
			$floor,
			$delay_cutoff,
			$settled_floor,
			$flight_floor,
			self::BATCH_LIMIT
		);

		if ( empty( $candidates ) ) {
			return;
		}

		$committed = 0;
		$stranded  = 0;

		foreach ( $candidates as $row ) {
			$order_id = (int) $row['id'];
			$number   = (string) ( $row['order_number'] ?? '' );
			$label    = $number !== '' ? $number : 'id ' . $order_id;
			$handle   = (string) ( $row['status_handle'] ?? '' );

			// A closed order that never committed is a merchant decision, not a
			// cron decision — committing would take stock for an order nobody
			// is going to ship. Say so, by name, and move on.
			if ( in_array( $handle, [ 'cancelled', 'refunded', 'failed' ], true ) ) {
				if ( (string) ( $row['txn_status'] ?? '' ) === 'completed' ) {
					$stranded++;
					LogService::warning(
						'payments',
						'settled_but_closed',
						sprintf(
							'Order %s has a completed payment but is %s and was never committed — needs review.',
							$label,
							$handle
						),
						[
							'object_type' => 'order',
							'object_id'   => $order_id,
							'cron'        => self::CRON_HOOK,
						]
					);
				}
				continue;
			}

			// A still-pending transaction refusing to commit is the ordinary
			// abandoned-checkout case, so it is not worth a warning; a COMPLETED
			// one refusing to commit is not ordinary and PaymentCommit logs it.
			$before = (string) ( $row['txn_status'] ?? '' );

			if ( PaymentCommit::finalize( $order_id, 'reconciler', $before === 'completed' ) ) {
				$committed++;
				LogService::info(
					'payments',
					'reconciled',
					sprintf( 'Committed order %s from the reconciler — the gateway confirmed payment.', $label ),
					[
						'object_type' => 'order',
						'object_id'   => $order_id,
						'txn_status'  => $before,
						'cron'        => self::CRON_HOOK,
					]
				);
			}
		}

		if ( $committed > 0 || $stranded > 0 ) {
			LogService::info(
				'payments',
				'reconcile_summary',
				sprintf(
					'Payment reconciliation ran — %d order(s) committed, %d needing review.',
					$committed,
					$stranded
				),
				[
					'cron'      => self::CRON_HOOK,
					'committed' => $committed,
					'stranded'  => $stranded,
				]
			);
		}
	}

	/**
	 * The authorisation pass (B27 / F11, S524).
	 *
	 * Picks every uncommitted, open order whose latest charge/authorize
	 * transaction is an `authorize`/`pending` row, within
	 * `reconcile_authorized_days` of the install floor, and asks the gateway
	 * where it stands through AuthorizationService::reconcile():
	 *
	 *   paid    → captured in the gateway's own dashboard, or approved by its
	 *             reviewer on an auth-capture: settle (commit, Processing,
	 *             confirmation email).
	 *   failed  → declined on review, voided, expired or cancelled there:
	 *             close the row, cancel the order, customer told, stock back.
	 *   held / authorized / unknown → wait for the next hour.
	 *
	 * Own cap, so long-lived authorisations cannot starve the main pass (B39).
	 * A vault-only SetupIntent row (S279) is also `authorize`/`pending` but
	 * carries no `tc_authorization` marker; reconcile() returns 'skipped' for
	 * it and the main pass keeps handling it as before.
	 *
	 * @param string $floor         Install floor (FLOOR_OPTION).
	 * @param string $delay_cutoff  Orders younger than this are not looked at yet.
	 */
	private static function reconcile_authorizations( string $floor, string $delay_cutoff ): void {
		$days       = self::setting_int( 'reconcile_authorized_days', self::DEFAULT_AUTHORIZED_DAYS, 1 );
		$auth_floor = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		if ( $auth_floor < $floor ) {
			$auth_floor = $floor;
		}

		$db             = titancart_db();
		$orders_table   = $db->table( 'orders' );
		$statuses_table = $db->table( 'order_statuses' );
		$txns_table     = $db->table( 'payment_transactions' );

		$candidates = $db->getArray(
			"SELECT o.id, o.order_number
			 FROM {$orders_table} o
			 INNER JOIN {$statuses_table} os ON os.id = o.status_id
			 INNER JOIN {$txns_table} t ON t.id = (
			   SELECT t2.id FROM {$txns_table} t2
			   WHERE t2.order_id = o.id AND t2.type IN ('charge','authorize')
			   ORDER BY t2.id DESC LIMIT 1
			 )
			 WHERE o.committed_at IS NULL
			   AND o.deleted_at IS NULL
			   AND o.created_at >= ?s
			   AND o.created_at < ?s
			   AND t.type = 'authorize'
			   AND t.status = 'pending'
			   AND os.handle NOT IN ('cancelled','refunded','failed')
			 ORDER BY o.id ASC
			 LIMIT ?i",
			$auth_floor,
			$delay_cutoff,
			self::BATCH_LIMIT
		);

		if ( empty( $candidates ) ) {
			return;
		}

		$committed = 0;
		$cancelled = 0;
		$approved  = 0;

		foreach ( $candidates as $row ) {
			$outcome = AuthorizationService::reconcile( (int) $row['id'], 'reconciler' );
			if ( $outcome === 'committed' ) {
				$committed++;
			} elseif ( $outcome === 'cancelled' ) {
				$cancelled++;
			} elseif ( $outcome === 'approved' ) {
				$approved++;
			}
		}

		if ( $committed > 0 || $cancelled > 0 || $approved > 0 ) {
			LogService::info(
				'payments',
				'reconcile_authorizations_summary',
				sprintf(
					'Authorised-payment check ran — %d order(s) captured and completed, %d cancelled because the gateway closed the authorisation, %d cleared review and now await capture.',
					$committed,
					$cancelled,
					$approved
				),
				[
					'cron'      => self::CRON_HOOK,
					'committed' => $committed,
					'cancelled' => $cancelled,
					'approved'  => $approved,
				]
			);
		}
	}

	/**
	 * Read a positive integer setting from the `orders` section. Editable at
	 * Settings → General Settings → Order Automation since B32 (S508), except
	 * `reconcile_delay_minutes`, which is deliberately not on the card — it is
	 * the margin that keeps this pass clear of the browser's and the webhook's
	 * own commit, so it stays SQL-only.
	 *
	 * @param  string $key
	 * @param  int    $default
	 * @param  int    $min
	 * @return int
	 */
	private static function setting_int( string $key, int $default, int $min ): int {
		$value = (int) SettingsService::get( 'orders', $key, (string) $default );
		return $value < $min ? $default : $value;
	}
}
