<?php
/**
 * Authorised-payment service — authorise now, capture later (B27 / F11, S524).
 *
 * WHY THIS EXISTS
 * ---------------
 * Two card gateways can leave an order with money reserved on the card but
 * not taken: a delayed-capture / authorise-only payment, or one the gateway's
 * own fraud review is holding. Before S524 both committed the order at
 * placement as if it were paid — stock, cart, coupons, gift cards, points,
 * emails — and nothing ever captured. Now such a payment is logged as an
 * `authorize`/`pending` transaction carrying a `tc_authorization` marker, the
 * order waits in On Hold with its stock reserved and its cart cleared, and
 * this class is the one place that settles it:
 *
 *   capture()  — the merchant's Capture button, or the reconciler once the
 *                gateway reports the money captured (a capture made in the
 *                gateway's own dashboard lands here too).
 *   void()     — the merchant's Void button, or the status guard when an
 *                order with an open authorisation is cancelled.
 *   settle()   — runs the real commit through PaymentCommit::finalize()
 *                (its security gate re-reads the gateway), flips the row to a
 *                completed charge so refunds keep working, fires the
 *                gateway's own "captured" action (subscriptions vault their
 *                token here, not at authorisation), moves the order to
 *                Processing, and fires `titancart_authorization_captured` so
 *                the confirmation email goes out now.
 *   fail()     — the gateway says declined / voided / expired: row closed,
 *                order Cancelled with a customer note; the cancelled status's
 *                restore listener returns the reserved stock.
 *
 * Ordering inside settle() is deliberate: commit first, flip the row second.
 * If the commit is refused nothing has changed, the order stays On Hold with
 * its open authorisation, and a second Capture click (or the next reconciler
 * pass) finds the gateway already reporting "paid" and settles without
 * calling capture again.
 *
 * Lite builds carry this file but ship no gateway that authorises, so every
 * entry point answers "nothing to do" there.
 *
 * @package TitanCart\Modules\Payments
 */

namespace TitanCart\Modules\Payments;

use TitanCart\Core\LogService;
use TitanCart\Modules\Orders\OrderManager;

defined( 'ABSPATH' ) || exit;

class AuthorizationService {

	const STATE_PAID       = 'paid';
	const STATE_AUTHORIZED = 'authorized';
	const STATE_HELD       = 'held';
	const STATE_FAILED     = 'failed';
	const STATE_UNKNOWN    = 'unknown';

	// ══════════════════════════════════════════════════════════════════════════
	// READ
	// ══════════════════════════════════════════════════════════════════════════

	/**
	 * The order's open authorisation, or null.
	 *
	 * Reads the LATEST charge/authorize row (the one the reconciler and
	 * finalize_order() read) and returns it only when it is an
	 * `authorize`/`pending` row that carries the `tc_authorization` marker.
	 * The marker matters: a vault-only SetupIntent (S279) is also logged as
	 * `authorize`/`pending` and must not look like money awaiting capture.
	 *
	 * The returned row has `gateway_response` decoded and two convenience
	 * keys: `tc_authorization` ('authorized' | 'held') and `tc_capture_by`
	 * (ISO-8601 UTC or '').
	 *
	 * @param  int $order_id
	 * @return array|null
	 */
	public static function pending_authorization( int $order_id ): ?array {
		if ( $order_id <= 0 ) {
			return null;
		}

		$db  = titancart_db();
		$row = $db->getRow(
			"SELECT * FROM {$db->table('payment_transactions')}
			 WHERE order_id = ?i AND type IN ('charge','authorize')
			 ORDER BY id DESC LIMIT 1",
			$order_id
		);

		if ( ! $row || ( $row['type'] ?? '' ) !== 'authorize' || ( $row['status'] ?? '' ) !== 'pending' ) {
			return null;
		}

		$response = self::decode_response( $row );
		if ( empty( $response['tc_authorization'] ) ) {
			return null;
		}

		$row['gateway_response'] = $response;
		$row['tc_authorization'] = (string) $response['tc_authorization'];
		$row['tc_capture_by']    = (string) ( $response['tc_capture_by'] ?? '' );

		return $row;
	}

	/**
	 * Compact description for the order page and the emails.
	 *
	 * @param  int $order_id
	 * @return array|null  { mode, amount, currency, transaction_id, capture_by, gateway } or null.
	 */
	public static function summary( int $order_id ): ?array {
		$txn = self::pending_authorization( $order_id );
		if ( ! $txn ) {
			return null;
		}

		return [
			'mode'           => $txn['tc_authorization'],
			'amount'         => (float) $txn['amount'],
			'currency'       => (string) $txn['currency'],
			'transaction_id' => (string) $txn['transaction_id'],
			'capture_by'     => $txn['tc_capture_by'],
			'gateway'        => (string) $txn['gateway'],
		];
	}

	/**
	 * Decode a row's gateway_response JSON (some drivers hand back an array).
	 *
	 * @param  array $row
	 * @return array
	 */
	public static function decode_response( array $row ): array {
		$raw = $row['gateway_response'] ?? null;
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( is_string( $raw ) && $raw !== '' ) {
			$decoded = json_decode( $raw, true );
			return is_array( $decoded ) ? $decoded : [];
		}
		return [];
	}

	// ══════════════════════════════════════════════════════════════════════════
	// ACTIONS
	// ══════════════════════════════════════════════════════════════════════════

	// ══════════════════════════════════════════════════════════════════════════
	// PER-ORDER LOCK (S525 find 1)
	// ══════════════════════════════════════════════════════════════════════════
	//
	// Three callers can act on the same open authorisation within the same
	// second: the admin's Capture / Void click, the hourly reconciler, and —
	// since 0.2.46 — a gateway webhook, which Authorize.net delivers as two
	// events at once (void.created + fraud.declined, S525 proof item 4). Each
	// caller reads the row as `pending` before the other has flipped it, so
	// without a lock both would run fail() (harmless twice) or settle()
	// (PaymentCommit::finalize() twice — not harmless). A MySQL named lock per
	// order serialises them; the second caller then sees the row already
	// closed and gets 'skipped'. GET_LOCK is connection-scoped and released on
	// disconnect, so a fatal mid-step cannot wedge an order.

	const LOCK_TIMEOUT = 10;

	/** @return bool true when the lock is held (or the server has no GET_LOCK — proceed as before). */
	private static function lock( int $order_id ): bool {
		$got = titancart_db()->getField( 'SELECT GET_LOCK(?s, ?i)', 'tc_auth_' . $order_id, self::LOCK_TIMEOUT );
		if ( $got === null || $got === '' ) {
			return true; // NULL = the server could not take a lock at all; do not block the merchant.
		}
		return (int) $got === 1;
	}

	private static function unlock( int $order_id ): void {
		titancart_db()->getField( 'SELECT RELEASE_LOCK(?s)', 'tc_auth_' . $order_id );
	}

	private static function busy(): array {
		return [ 'success' => false, 'message' => __( 'Another update of this payment is in progress. Try again in a moment.', 'titancart-lite' ) ];
	}

	/** Locked entry: capture the open authorisation (or settle what the gateway already took). */
	public static function capture( int $order_id, string $context = 'admin' ): array {
		if ( ! self::lock( $order_id ) ) {
			return self::busy();
		}
		try {
			return self::capture_unlocked( $order_id, $context );
		} finally {
			self::unlock( $order_id );
		}
	}

	/** Locked entry: void the open authorisation and cancel the order. */
	public static function void( int $order_id, string $context = 'admin', string $reason = '' ): array {
		if ( ! self::lock( $order_id ) ) {
			return self::busy();
		}
		try {
			return self::void_unlocked( $order_id, $context, $reason );
		} finally {
			self::unlock( $order_id );
		}
	}

	/** Locked entry: one reconciler / webhook step. 'busy' when another caller holds the order. */
	public static function reconcile( int $order_id, string $context = 'reconciler' ): string {
		if ( ! self::lock( $order_id ) ) {
			return 'busy';
		}
		try {
			return self::reconcile_unlocked( $order_id, $context );
		} finally {
			self::unlock( $order_id );
		}
	}

	/**
	 * Capture an order's open authorisation and commit the order.
	 *
	 * Asks the gateway where the authorisation stands first: already captured
	 * (in the gateway's dashboard, or by an earlier Capture whose commit was
	 * refused) means settle without a second capture call; failed means the
	 * order is closed instead and the merchant is told why.
	 *
	 * @param  int    $order_id
	 * @param  string $context   Short caller label for logs ('admin', 'reconciler').
	 * @return array{success: bool, message: string}
	 */
	private static function capture_unlocked( int $order_id, string $context = 'admin' ): array {
		$resolved = self::resolve( $order_id );
		if ( ! empty( $resolved['error'] ) ) {
			return [ 'success' => false, 'message' => $resolved['error'] ];
		}

		/** @var AbstractGateway $gateway */
		$gateway  = $resolved['gateway'];
		$settings = $resolved['settings'];
		$txn      = $resolved['txn'];
		$txn_id   = (string) $txn['transaction_id'];

		$state = $gateway->inspect_authorization( $txn_id, $settings );
		$raw   = $state['raw'] ?? [];

		switch ( $state['state'] ?? self::STATE_UNKNOWN ) {
			case self::STATE_PAID:
				// Nothing to capture — settle what the gateway already took.
				break;

			case self::STATE_FAILED:
				self::fail( $order_id, $txn, 'failed', $context, self::failure_note( $state ) );
				return [
					'success' => false,
					'message' => sprintf(
						/* translators: %s: the gateway's own description of the failure */
						__( 'The gateway reports this authorisation is no longer capturable (%s). The order has been cancelled and its stock returned.', 'titancart-lite' ),
						(string) ( $state['detail'] ?: __( 'declined, voided or expired', 'titancart-lite' ) )
					),
				];

			default:
				$result = $gateway->capture_authorization( $order_id, $txn_id, (float) $txn['amount'], (string) $txn['currency'], $settings );
				if ( empty( $result['success'] ) ) {
					LogService::warning(
						'payments',
						'capture_failed',
						sprintf( 'Capture of order %s failed at the gateway — %s', self::order_label( $order_id ), (string) ( $result['message'] ?? 'no detail' ) ),
						[ 'object_type' => 'order', 'object_id' => $order_id, 'context' => $context ]
					);
					return [ 'success' => false, 'message' => (string) ( $result['message'] ?: __( 'The gateway refused the capture.', 'titancart-lite' ) ) ];
				}
				$raw = $result['raw'] ?? [];
		}

		$ok = self::settle( $order_id, $txn, $gateway, $raw, $context );

		return [
			'success' => $ok,
			'message' => $ok
				? __( 'Payment captured. The order is now Processing and the customer has been sent their confirmation.', 'titancart-lite' )
				: __( 'The gateway captured the payment but the order could not be completed — see System Logs. Click Capture again to retry the completion.', 'titancart-lite' ),
		];
	}

	/**
	 * Void an order's open authorisation and cancel the order.
	 *
	 * @param  int    $order_id
	 * @param  string $context
	 * @param  string $reason    Staff-visible note; also the customer-facing reason on the order.
	 * @return array{success: bool, message: string}
	 */
	private static function void_unlocked( int $order_id, string $context = 'admin', string $reason = '' ): array {
		$resolved = self::resolve( $order_id );
		if ( ! empty( $resolved['error'] ) ) {
			return [ 'success' => false, 'message' => $resolved['error'] ];
		}

		/** @var AbstractGateway $gateway */
		$gateway  = $resolved['gateway'];
		$settings = $resolved['settings'];
		$txn      = $resolved['txn'];
		$txn_id   = (string) $txn['transaction_id'];

		$state = $gateway->inspect_authorization( $txn_id, $settings );

		if ( ( $state['state'] ?? '' ) === self::STATE_PAID ) {
			return [
				'success' => false,
				'message' => __( 'This payment has already been captured at the gateway, so it cannot be voided. Click Capture to complete the order, then refund it if needed.', 'titancart-lite' ),
			];
		}

		$note = $reason !== '' ? $reason : __( 'Payment authorisation voided by the store; the card was not charged.', 'titancart-lite' );

		if ( ( $state['state'] ?? '' ) === self::STATE_FAILED ) {
			// Already closed on the gateway's side — nothing left to void.
			self::fail( $order_id, $txn, 'voided', $context, $note );
			return [ 'success' => true, 'message' => __( 'The authorisation was already closed at the gateway. The order is now Cancelled.', 'titancart-lite' ) ];
		}

		$result = $gateway->void_authorization( $order_id, $txn_id, $settings );
		if ( empty( $result['success'] ) ) {
			LogService::warning(
				'payments',
				'void_failed',
				sprintf( 'Void of order %s failed at the gateway — %s', self::order_label( $order_id ), (string) ( $result['message'] ?? 'no detail' ) ),
				[ 'object_type' => 'order', 'object_id' => $order_id, 'context' => $context ]
			);
			return [ 'success' => false, 'message' => (string) ( $result['message'] ?: __( 'The gateway refused the void.', 'titancart-lite' ) ) ];
		}

		self::fail( $order_id, $txn, 'voided', $context, $note, $result['raw'] ?? [] );

		return [ 'success' => true, 'message' => __( 'Authorisation voided — the card will not be charged. The order is now Cancelled.', 'titancart-lite' ) ];
	}

	/**
	 * Commit an order whose authorisation the gateway now reports as captured.
	 *
	 * @param  int             $order_id
	 * @param  array           $txn       The open authorisation row (from pending_authorization()).
	 * @param  AbstractGateway $gateway
	 * @param  array           $raw       The gateway's capture / inspect payload.
	 * @param  string          $context
	 * @return bool  True when the order is committed.
	 */
	public static function settle( int $order_id, array $txn, AbstractGateway $gateway, array $raw, string $context ): bool {
		// 1. The real commit. finalize_order() re-reads the gateway through
		//    verify_async_payment() and skips the stock step because the
		//    authorised order already holds its stock (stock_state = reduced).
		$committed = PaymentCommit::finalize( $order_id, 'authorization-' . $context, true );
		if ( ! $committed ) {
			return false;
		}

		// 2. Flip the row to a completed charge. Refunds, the RMA module and the
		//    full-refund marker all look for type = charge AND status = completed.
		$db       = titancart_db();
		$response = self::decode_response( $txn );
		$response['tc_capture'] = [
			'context'  => $context,
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'response' => $raw,
		];
		$db->update(
			'payment_transactions',
			[ 'type' => 'charge', 'status' => 'completed', 'gateway_response' => wp_json_encode( $response ) ],
			[ 'id' => (int) $txn['id'] ]
		);

		$txn_row = [
			'id'                => (int) $txn['id'],
			'transaction_id'    => (string) $txn['transaction_id'],
			'amount'            => (float) $txn['amount'],
			'currency'          => (string) $txn['currency'],
			'payment_method_id' => (int) ( $txn['payment_method_id'] ?? 0 ),
			'gateway_response'  => $response,
		];

		// 3. The gateway's own "captured" action — extensions that vault a
		//    renewal token react here, at capture, not at authorisation.
		$gateway->on_authorization_captured( $raw, $txn_row, $order_id );

		// 4. Processing. The confirmation email goes out from step 5, so the
		//    status-update mail for this single transition is suppressed —
		//    the same rule OrdersModule applies to pending → processing.
		add_filter( 'titancart_send_status_update_email', '__return_false', 99 );
		( new OrderManager() )->update_status(
			$order_id,
			OrderManager::STATUS_PROCESSING,
			sprintf(
				/* translators: 1: gateway transaction id, 2: who captured (admin / reconciler) */
				__( 'Payment %1$s captured (%2$s).', 'titancart-lite' ),
				(string) $txn['transaction_id'],
				$context
			),
			false
		);
		remove_filter( 'titancart_send_status_update_email', '__return_false', 99 );

		/**
		 * Fires once an authorised payment has been captured and the order
		 * committed. OrdersModule sends the customer confirmation here.
		 *
		 * @param array $raw       The gateway's capture / inspect payload.
		 * @param array $txn_row   The transaction row (id, transaction_id, amount, currency, payment_method_id, gateway_response).
		 * @param int   $order_id
		 */
		do_action( 'titancart_authorization_captured', $raw, $txn_row, $order_id );

		LogService::info(
			'payments',
			'authorization_captured',
			sprintf( 'Order %s — authorised payment captured and the order committed (%s).', self::order_label( $order_id ), $context ),
			[ 'object_type' => 'order', 'object_id' => $order_id, 'context' => $context ]
		);

		return true;
	}

	/**
	 * Close an authorisation that will never be captured: voided by the store,
	 * declined on review, expired or cancelled at the gateway.
	 *
	 * @param int    $order_id
	 * @param array  $txn         The open authorisation row.
	 * @param string $row_status  'voided' | 'failed'.
	 * @param string $context
	 * @param string $note        Staff + customer note on the cancellation.
	 * @param array  $raw         Optional gateway payload to keep with the row.
	 */
	public static function fail( int $order_id, array $txn, string $row_status, string $context, string $note, array $raw = [] ): void {
		$db       = titancart_db();
		$response = self::decode_response( $txn );
		$response['tc_closed'] = [
			'context'  => $context,
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'status'   => $row_status,
			'response' => $raw,
		];
		$db->update(
			'payment_transactions',
			[ 'status' => in_array( $row_status, [ 'voided', 'failed' ], true ) ? $row_status : 'failed', 'gateway_response' => wp_json_encode( $response ) ],
			[ 'id' => (int) $txn['id'] ]
		);

		// Cancelled notifies the customer (seeded notify_customer = 1) and its
		// restore listener returns the reserved stock exactly once.
		( new OrderManager() )->update_status( $order_id, OrderManager::STATUS_CANCELLED, $note, true );

		LogService::info(
			'payments',
			'authorization_closed',
			sprintf( 'Order %s — authorisation %s (%s): %s', self::order_label( $order_id ), $row_status, $context, $note ),
			[ 'object_type' => 'order', 'object_id' => $order_id, 'context' => $context ]
		);
	}

	/**
	 * One reconciler step for an order: ask the gateway, then settle, close or
	 * wait. Never calls capture — the merchant decides that; this only reacts
	 * to what the gateway already did.
	 *
	 * @param  int    $order_id
	 * @param  string $context
	 * @return string 'committed' | 'cancelled' | 'waiting' | 'skipped'
	 */
	private static function reconcile_unlocked( int $order_id, string $context = 'reconciler' ): string {
		$resolved = self::resolve( $order_id );
		if ( ! empty( $resolved['error'] ) ) {
			return 'skipped';
		}

		/** @var AbstractGateway $gateway */
		$gateway  = $resolved['gateway'];
		$settings = $resolved['settings'];
		$txn      = $resolved['txn'];

		$state = $gateway->inspect_authorization( (string) $txn['transaction_id'], $settings );

		switch ( $state['state'] ?? self::STATE_UNKNOWN ) {
			case self::STATE_PAID:
				return self::settle( $order_id, $txn, $gateway, $state['raw'] ?? [], $context ) ? 'committed' : 'waiting';

			case self::STATE_FAILED:
				self::fail( $order_id, $txn, 'failed', $context, self::failure_note( $state ), $state['raw'] ?? [] );
				return 'cancelled';

			case self::STATE_AUTHORIZED:
				// A held payment the reviewer approved on an authorise-only
				// transaction: nothing was captured, so it is now an ordinary
				// open authorisation. Flip the marker so the order page stops
				// saying "held" and offers Capture (S524 proof find 2).
				if ( ( $txn['tc_authorization'] ?? '' ) === self::STATE_HELD ) {
					self::mark_authorized( $order_id, $txn, $state, $context );
					return 'approved';
				}
				return 'waiting';

			default:
				return 'waiting';
		}
	}

	/**
	 * Turn a held row into an ordinary open authorisation after the gateway's
	 * reviewer approved it without capturing (authorise-only transactions).
	 *
	 * @param int    $order_id
	 * @param array  $txn      The open authorisation row (marker 'held').
	 * @param array  $state    inspect_authorization() result (state 'authorized').
	 * @param string $context
	 */
	private static function mark_authorized( int $order_id, array $txn, array $state, string $context ): void {
		$db       = titancart_db();
		$response = self::decode_response( $txn );
		$response['tc_authorization'] = self::STATE_AUTHORIZED;
		if ( ! empty( $state['expires_at'] ) ) {
			$response['tc_capture_by'] = (string) $state['expires_at'];
		}
		$response['tc_review'] = [
			'context'  => $context,
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'detail'   => (string) ( $state['detail'] ?? '' ),
			'response' => $state['raw'] ?? [],
		];
		$db->update(
			'payment_transactions',
			[ 'gateway_response' => wp_json_encode( $response ) ],
			[ 'id' => (int) $txn['id'] ]
		);

		( new OrderManager() )->add_note(
			$order_id,
			sprintf(
				/* translators: %s: gateway transaction id */
				__( 'The gateway\'s review approved payment %s. The authorisation is open — capture or void it from the Payment panel.', 'titancart-lite' ),
				(string) $txn['transaction_id']
			),
			'system'
		);

		LogService::info(
			'payments',
			'authorization_review_approved',
			sprintf( 'Order %s — the gateway\'s review approved the held payment; now awaiting capture (%s).', self::order_label( $order_id ), $context ),
			[ 'object_type' => 'order', 'object_id' => $order_id, 'context' => $context ]
		);
	}

	// ══════════════════════════════════════════════════════════════════════════
	// HELPERS
	// ══════════════════════════════════════════════════════════════════════════

	/**
	 * Load the open authorisation, its gateway and settings for an order.
	 *
	 * @param  int $order_id
	 * @return array{txn?: array, gateway?: AbstractGateway, settings?: array, error?: string}
	 */
	private static function resolve( int $order_id ): array {
		$txn = self::pending_authorization( $order_id );
		if ( ! $txn ) {
			return [ 'error' => __( 'This order has no payment awaiting capture.', 'titancart-lite' ) ];
		}

		$registry = GatewayRegistry::instance();
		$slug     = (string) ( $txn['gateway'] ?? '' );
		if ( ! $registry->has( $slug ) ) {
			return [ 'error' => __( 'The payment gateway for this order is not available on this site.', 'titancart-lite' ) ];
		}

		$gateway = $registry->make( $slug );
		if ( ! $gateway instanceof AbstractGateway ) {
			return [ 'error' => __( 'The payment gateway for this order cannot capture authorised payments.', 'titancart-lite' ) ];
		}

		$method_id = (int) ( $txn['payment_method_id'] ?? 0 );
		if ( $method_id <= 0 ) {
			$db        = titancart_db();
			$method_id = (int) $db->getField( "SELECT payment_method_id FROM {$db->table('orders')} WHERE id = ?i LIMIT 1", $order_id );
		}
		if ( $method_id <= 0 ) {
			return [ 'error' => __( 'The order has no payment method to settle against.', 'titancart-lite' ) ];
		}

		$settings = ( new PaymentMethodRepository() )->get_settings( $method_id );

		return [ 'txn' => $txn, 'gateway' => $gateway, 'settings' => is_array( $settings ) ? $settings : [] ];
	}

	/**
	 * Customer-facing reason for a gateway-side failure.
	 *
	 * @param  array $state  inspect_authorization() result.
	 * @return string
	 */
	public static function failure_note( array $state ): string {
		$detail = (string) ( $state['detail'] ?? '' );
		return $detail !== ''
			? sprintf(
				/* translators: %s: the gateway's own description (e.g. "declined on review", "expired") */
				__( 'The payment authorisation could not be completed (%s); the card was not charged.', 'titancart-lite' ),
				$detail
			)
			: __( 'The payment authorisation could not be completed; the card was not charged.', 'titancart-lite' );
	}

	/**
	 * Order NUMBER for log lines (#754 — name it, never number it).
	 *
	 * @param  int $order_id
	 * @return string
	 */
	private static function order_label( int $order_id ): string {
		$db     = titancart_db();
		$number = (string) $db->getField( "SELECT order_number FROM {$db->table('orders')} WHERE id = ?i LIMIT 1", $order_id );
		return $number !== '' ? $number : 'id ' . $order_id;
	}
}
