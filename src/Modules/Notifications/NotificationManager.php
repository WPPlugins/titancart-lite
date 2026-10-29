<?php
/**
 * TitanCart Notification Manager
 *
 * Self-contained admin-notification model + event source. Notifications are
 * generated from TitanCart's own `tc_*` / marketplace `tcmp_*` action hooks
 * (the thin WordPress event layer the engine already fires) and persisted to
 * the `tc_notifications` table via the TitanCart ORM. No WordPress post types,
 * taxonomies, or meta — Rule 4 clean. The admin SPA bell consumes this through
 * the `/notifications` REST endpoints.
 *
 * v1 sources (S304, KI-26):
 *   - titancart_order_committed → "New order …"            (genuine paid commit,
 *                              fired once per order — NOT titancart_order_placed,
 *                              which fires before payment is known / on declined
 *                              orders: the codebase's KI-03/04 convention)
 *   - tcmp_vendor_created    → "New vendor application" (marketplace platform only;
 *                              the action simply never fires where the marketplace
 *                              extension is inactive, so the listener self-disables)
 *
 *   - titancart_product_low_stock → admin e-mail (S527, B58 — the `low_stock`
 *                              template via Services\TemplateMailer; no bell row)
 *
 * The source set is intentionally an extensible registry: add a listener +
 * a record_* helper to surface RMA requests, payout requests, etc.
 *
 * @package TitanCart\Modules\Notifications
 */

namespace TitanCart\Modules\Notifications;

defined( 'ABSPATH' ) || exit;

class NotificationManager {

	/** @var \TitanCart\DB\Database */
	private $db;

	public function __construct() {
		$this->db = titancart_db();
	}

	// ── Event listeners (registered by NotificationsModule::init) ──────────────

	/**
	 * New order committed (genuine paid commit). Fired by core as
	 * do_action( 'titancart_order_committed', $order_id, $order_data, $totals ),
	 * exactly once per order — chosen over titancart_order_placed (which fires
	 * before the payment outcome is known, on declined orders too) so an admin
	 * "New order" notification always represents a real order.
	 *
	 * @param int $order_id
	 */
	public static function on_order_committed( int $order_id ): void {
		if ( $order_id <= 0 ) {
			return;
		}
		try {
			$mgr   = new self();
			$order = $mgr->db->getRow(
				'SELECT order_number, total, currency, billing_first_name, billing_last_name
				 FROM ' . $mgr->db->table( 'orders' ) . ' WHERE id = ?i',
				$order_id
			);
			if ( ! $order ) {
				return;
			}

			$number = $order['order_number'] !== '' ? $order['order_number'] : ( '#' . $order_id );
			$name   = trim( ( $order['billing_first_name'] ?? '' ) . ' ' . ( $order['billing_last_name'] ?? '' ) );
			$amount = class_exists( '\TitanCart\Services\CurrencyService' )
				? \TitanCart\Services\CurrencyService::format( (float) ( $order['total'] ?? 0 ) )
				: ( ( $order['currency'] ?? '' ) . ' ' . number_format( (float) ( $order['total'] ?? 0 ), 2 ) );

			$body = $name !== ''
				? sprintf( '%s · %s', $name, $amount )
				: $amount;

			$mgr->create( [
				'type'        => 'order',
				'title'       => sprintf( 'New order %s', $number ),
				'body'        => $body,
				'link'        => 'orders/' . $order_id,
				'object_type' => 'order',
				'object_id'   => $order_id,
			] );
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_order_created failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Product crossed INTO the low-stock band (S527, B58). Fired by
	 * ProductRepository::update_stock() as
	 * do_action( 'titancart_product_low_stock', $product_id, $new_qty ) — once per
	 * crossing, never on further decrements while already low (#359).
	 *
	 * E-mails the store administrator with the `low_stock` admin template through
	 * Services\TemplateMailer, which applies the Settings → Notifications toggle
	 * (`product.low_stock|admin|email`) and the template's Active/Disabled status.
	 * Runs inside the request that moved the stock (checkout commit, order edit,
	 * stock adjust) — the same place the new-order admin mail goes out — so it
	 * must never throw.
	 *
	 * @param int $product_id
	 * @param int $qty         Stock after the change (> 0, <= threshold).
	 */
	public static function on_product_low_stock( int $product_id, int $qty ): void {
		if ( $product_id <= 0 ) {
			return;
		}
		try {
			$db      = titancart_db();
			$product = $db->getRow(
				'SELECT sku, stock_quantity FROM ' . $db->table( 'products' ) . ' WHERE id = ?i',
				$product_id
			);
			if ( ! $product ) {
				return;
			}

			$lang = class_exists( '\TitanCart\Core\I18n' ) ? \TitanCart\Core\I18n::get_default_language() : 'en';
			$name = (string) $db->getField(
				'SELECT name FROM ' . $db->table( 'product_translations' ) . '
				 WHERE product_id = ?i AND language_code = ?s LIMIT 1',
				$product_id,
				$lang
			);
			if ( $name === '' && $lang !== 'en' ) {
				$name = (string) $db->getField(
					'SELECT name FROM ' . $db->table( 'product_translations' ) . '
					 WHERE product_id = ?i AND language_code = ?s LIMIT 1',
					$product_id,
					'en'
				);
			}
			if ( $name === '' ) {
				$name = 'Product #' . $product_id;
			}

			$threshold = \TitanCart\Services\SettingsService::int( 'general', 'catalog_low_stock_threshold', 0 );

			\TitanCart\Services\TemplateMailer::send(
				'product.low_stock',
				'low_stock',
				'admin',
				\TitanCart\Modules\Orders\Mailer::get_admin_email(),
				[
					'product_name' => $name,
					'product_code' => (string) ( $product['sku'] ?? '' ),
					'product_id'   => $product_id,
					'stock_amount' => $qty,
					'threshold'    => $threshold,
				]
			);
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_product_low_stock failed: ' . $e->getMessage() );
		}
	}

	/**
	 * New vendor row created. Fired by the marketplace extension as
	 * do_action( 'tcmp_vendor_created', $vendor_id, $customer_id, $data ).
	 *
	 * Only the self-signup application path (status = 'pending') is an "attention"
	 * item — admin-initiated creates land at 'new'/'active' and are no-ops, mirroring
	 * VendorOnboardingMailer's own gating.
	 *
	 * @param int   $vendor_id
	 * @param int   $customer_id
	 * @param array $data        Cleaned create payload (carries 'status', 'display_name').
	 */
	public static function on_vendor_created( int $vendor_id, int $customer_id = 0, array $data = [] ): void {
		if ( $vendor_id <= 0 ) {
			return;
		}
		if ( ( $data['status'] ?? '' ) !== 'pending' ) {
			return; // admin-initiated create, not an application — no notification.
		}
		try {
			$mgr  = new self();
			$name = trim( (string) ( $data['display_name'] ?? '' ) );

			$mgr->create( [
				'type'        => 'vendor_application',
				'title'       => 'New vendor application',
				'body'        => $name !== '' ? $name . ' applied to sell' : 'A new vendor application is awaiting review',
				'link'        => 'vendors',
				'object_type' => 'vendor',
				'object_id'   => $vendor_id,
			] );
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_vendor_created failed: ' . $e->getMessage() );
		}
	}

	// ── Model ──────────────────────────────────────────────────────────────────

	/**
	 * Insert a notification. Idempotent on (type, object_type, object_id) when an
	 * object is referenced, so a double-fired hook doesn't create duplicates.
	 *
	 * @param  array $data type,title,body,link,object_type,object_id
	 * @return int New (or existing) notification id, 0 on failure.
	 */
	public function create( array $data ): int {
		$type        = (string) ( $data['type'] ?? 'general' );
		$object_type = (string) ( $data['object_type'] ?? '' );
		$object_id   = (int) ( $data['object_id'] ?? 0 );

		// Dedupe only when this notification points at a concrete record.
		if ( $object_type !== '' && $object_id > 0 ) {
			$existing = (int) $this->db->getField(
				'SELECT id FROM ' . $this->db->table( 'notifications' ) . '
				 WHERE type = ?s AND object_type = ?s AND object_id = ?i LIMIT 1',
				$type, $object_type, $object_id
			);
			if ( $existing > 0 ) {
				return $existing;
			}
		}

		// created_at is auto-stamped UTC by the ORM (KI-24 contract).
		return $this->db->insert( 'notifications', [
			'type'        => $type,
			'title'       => (string) ( $data['title'] ?? '' ),
			'body'        => (string) ( $data['body'] ?? '' ),
			'link'        => (string) ( $data['link'] ?? '' ),
			'object_type' => $object_type,
			'object_id'   => $object_id,
			'is_read'     => 0,
		] );
	}

	/**
	 * Recent notifications, newest first.
	 *
	 * @param  array $params unread_only (bool), limit (int, default 20)
	 * @return array<int, array<string,mixed>>
	 */
	public function get_list( array $params = [] ): array {
		$limit = (int) ( $params['limit'] ?? 20 );
		if ( $limit < 1 )   { $limit = 20; }
		if ( $limit > 100 ) { $limit = 100; }

		$where = '';
		if ( ! empty( $params['unread_only'] ) ) {
			$where = 'WHERE is_read = 0';
		}

		$rows = $this->db->getArray(
			'SELECT id, type, title, body, link, object_type, object_id, is_read, read_at, created_at
			 FROM ' . $this->db->table( 'notifications' ) . "
			 {$where}
			 ORDER BY created_at DESC, id DESC
			 LIMIT ?i",
			$limit
		);

		foreach ( $rows as &$r ) {
			$r['id']        = (int) $r['id'];
			$r['object_id'] = (int) $r['object_id'];
			$r['is_read']   = (int) $r['is_read'];
		}
		unset( $r );

		return $rows;
	}

	/**
	 * Count of unread notifications.
	 */
	public function get_unread_count(): int {
		return (int) $this->db->getField(
			'SELECT COUNT(*) FROM ' . $this->db->table( 'notifications' ) . ' WHERE is_read = 0'
		);
	}

	/**
	 * Convenience payload for the SPA bell's single fetch: unread count + recent list.
	 *
	 * @param  int $limit
	 * @return array{unread:int, items:array}
	 */
	public function summary( int $limit = 20 ): array {
		return [
			'unread' => $this->get_unread_count(),
			'items'  => $this->get_list( [ 'limit' => $limit ] ),
		];
	}

	/**
	 * Mark one notification read.
	 */
	public function mark_read( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		$this->db->update(
			'notifications',
			[ 'is_read' => 1, 'read_at' => titancart_now_utc() ],
			[ 'id' => $id ]
		);
		return true;
	}

	/**
	 * Mark every unread notification read.
	 *
	 * @return int Rows affected.
	 */
	public function mark_all_read(): int {
		$affected = $this->db->query(
			'UPDATE ' . $this->db->table( 'notifications' ) . '
			 SET is_read = 1, read_at = ?s
			 WHERE is_read = 0',
			titancart_now_utc()
		);
		return (int) $affected;
	}

	/* ══════════════════════════════════════════════════════════════════════
	 * B77 slice 1 (S539) — events that had a hook but no sender. Each one goes
	 * through Services\TemplateMailer, so the Settings → Notifications toggle
	 * and the template's status are honoured; the ADMIN receivers default OFF
	 * (event schema 'default' => 0) so an upgrade starts no new mail.
	 * ══════════════════════════════════════════════════════════════════════ */

	/** Name + e-mail of a customer row, for tokens. */
	private static function customer_tokens( int $customer_id ): array {
		$db  = titancart_db();
		$row = $db->getRow(
			'SELECT first_name, last_name, email, status FROM ' . $db->table( 'customers' ) . ' WHERE id = ?i',
			$customer_id
		);
		if ( ! $row ) {
			return [];
		}
		$name  = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
		$first = trim( (string) ( $row['first_name'] ?? '' ) );
		return [
			'customer_name'       => $name !== '' ? $name : (string) ( $row['email'] ?? '' ),
			'customer_first_name' => $first !== '' ? $first : ( $name !== '' ? $name : (string) ( $row['email'] ?? '' ) ),
			'customer_email'     => (string) ( $row['email'] ?? '' ),
			'customer_status'    => (string) ( $row['status'] ?? '' ),
			'customer_admin_url' => admin_url( 'admin.php?page=titancart#/customers/' . $customer_id ),
			'account_url'        => home_url( '/my-account/' ),
		];
	}

	/**
	 * titancart_customer_registered → account.created (customer welcome + admin
	 * notice) and, when the account still needs activation, customer.requires_activation (admin).
	 */
	public static function on_customer_registered( int $customer_id, int $wp_user_id = 0, array $data = [], bool $needs_activation = false ): void {
		try {
			$tokens = self::customer_tokens( $customer_id );
			if ( empty( $tokens['customer_email'] ) ) {
				return;
			}
			$admin = \TitanCart\Modules\Orders\Mailer::get_admin_email();
			\TitanCart\Services\TemplateMailer::send( 'account.created', 'account_welcome', 'customer', $tokens['customer_email'], $tokens );
			\TitanCart\Services\TemplateMailer::send( 'account.created', 'account_created', 'admin', $admin, $tokens );
			if ( $needs_activation ) {
				\TitanCart\Services\TemplateMailer::send( 'customer.requires_activation', 'requires_activation', 'admin', $admin, $tokens );
			}
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_customer_registered failed: ' . $e->getMessage() );
		}
	}

	/**
	 * titancart_customer_status_changed (admin edit) → account.activated when the
	 * status becomes 'active', account.deactivated when it becomes 'disabled' or 'banned'.
	 */
	public static function on_customer_status_changed( int $customer_id, string $old_status, string $new_status ): void {
		try {
			if ( $new_status === 'active' ) {
				$event = 'account.activated';
				$slug  = 'account_activation';
			} elseif ( in_array( $new_status, [ 'disabled', 'banned' ], true ) ) {
				$event = 'account.deactivated';
				$slug  = 'account_deactivation';
			} else {
				return;
			}
			$tokens = self::customer_tokens( $customer_id );
			if ( empty( $tokens['customer_email'] ) ) {
				return;
			}
			\TitanCart\Services\TemplateMailer::send( $event, $slug, 'customer', $tokens['customer_email'], $tokens );
			\TitanCart\Services\TemplateMailer::send( $event, $slug, 'admin', \TitanCart\Modules\Orders\Mailer::get_admin_email(), $tokens );
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_customer_status_changed failed: ' . $e->getMessage() );
		}
	}

	/**
	 * titancart_customer_profile_updated → account.updated (B80, S544): the
	 * customer changed their own details under My Account (source 'customer').
	 * An administrator's edit (source 'admin', CustomersController) is silent —
	 * "your details were changed" would be the wrong sentence, and the admin
	 * copy of the admin's own edit is noise. Both receivers are opt-in (schema
	 * default 0). {changed_fields} lists what changed, in words.
	 *
	 * @param array $data The fields the update carried (keys name the fields).
	 */
	public static function on_customer_profile_updated( int $customer_id, array $data = [], string $source = 'customer' ): void {
		if ( $source !== 'customer' ) {
			return;
		}
		try {
			$tokens = self::customer_tokens( $customer_id );
			if ( empty( $tokens['customer_email'] ) ) {
				return;
			}
			$labels = [
				'first_name'    => __( 'First name', 'titancart-lite' ),
				'last_name'     => __( 'Last name', 'titancart-lite' ),
				'email'         => __( 'E-mail address', 'titancart-lite' ),
				'phone'         => __( 'Phone', 'titancart-lite' ),
				'date_of_birth' => __( 'Date of birth', 'titancart-lite' ),
				'language'      => __( 'Language', 'titancart-lite' ),
				'currency'      => __( 'Currency', 'titancart-lite' ),
				'password'      => __( 'Password', 'titancart-lite' ),
			];
			$changed = [];
			foreach ( $labels as $key => $label ) {
				if ( array_key_exists( $key, $data ) && (string) $data[ $key ] !== '' ) {
					$changed[] = $label;
				}
			}
			$custom = 0;
			if ( ! empty( $data['custom_fields'] ) && is_array( $data['custom_fields'] ) ) {
				$custom = count( $data['custom_fields'] );
			}
			foreach ( array_keys( $data ) as $key ) {
				if ( is_string( $key ) && str_starts_with( $key, 'tc_cf_' ) ) {
					$custom++;
				}
			}
			if ( $custom > 0 ) {
				$changed[] = __( 'Additional profile fields', 'titancart-lite' );
			}
			$tokens['changed_fields'] = $changed ? implode( ', ', $changed ) : __( 'Account details', 'titancart-lite' );
			$tokens['updated_at']     = titancart_format_datetime( gmdate( 'Y-m-d H:i:s' ) );

			\TitanCart\Services\TemplateMailer::send( 'account.updated', 'account_updated', 'customer', $tokens['customer_email'], $tokens );
			\TitanCart\Services\TemplateMailer::send( 'account.updated', 'account_updated', 'admin', \TitanCart\Modules\Orders\Mailer::get_admin_email(), $tokens );
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_customer_profile_updated failed: ' . $e->getMessage() );
		}
	}

	/**
	 * titancart_review_created → review.new_posted (admin). Reviewer name falls
	 * back customer → guest author_name → "Anonymous", like every review reader (S531).
	 *
	 * $customer_id is NULL for a guest review (ReviewManager::create() passes
	 * the caller's ?int straight through). It was typed `int` from 0.2.60 to
	 * 0.2.62, so every guest review threw a TypeError at the call — after the
	 * row was inserted, before the try/catch below could run — and the shopper
	 * got an empty 500 while the admin mail never went out (S542, 0.2.63).
	 */
	public static function on_review_created( int $review_id, int $product_id = 0, ?int $customer_id = null, string $status = '' ): void {
		try {
			$db     = titancart_db();
			$review = $db->getRow(
				'SELECT r.rating, r.title, r.body, r.author_name, r.status, c.first_name, c.last_name
				 FROM ' . $db->table( 'reviews' ) . ' r
				 LEFT JOIN ' . $db->table( 'customers' ) . ' c ON c.id = r.customer_id
				 WHERE r.id = ?i',
				$review_id
			);
			if ( ! $review ) {
				return;
			}
			$lang = class_exists( '\TitanCart\Core\I18n' ) ? \TitanCart\Core\I18n::get_default_language() : 'en';
			$name = (string) $db->getField(
				'SELECT name FROM ' . $db->table( 'product_translations' ) . ' WHERE product_id = ?i AND language_code = ?s LIMIT 1',
				$product_id,
				$lang
			);
			if ( $name === '' ) {
				$name = (string) $db->getField(
					'SELECT name FROM ' . $db->table( 'product_translations' ) . ' WHERE product_id = ?i AND language_code = ?s LIMIT 1',
					$product_id,
					'en'
				);
			}
			$reviewer = trim( (string) ( $review['first_name'] ?? '' ) . ' ' . (string) ( $review['last_name'] ?? '' ) );
			if ( $reviewer === '' ) {
				$reviewer = (string) ( $review['author_name'] ?? '' );
			}
			if ( $reviewer === '' ) {
				$reviewer = 'Anonymous';
			}
			\TitanCart\Services\TemplateMailer::send(
				'review.new_posted',
				'new_review',
				'admin',
				\TitanCart\Modules\Orders\Mailer::get_admin_email(),
				[
					'product_name'     => $name !== '' ? $name : 'Product #' . $product_id,
					'product_url'      => home_url( '/product/' . (string) $db->getField( 'SELECT slug FROM ' . $db->table( 'products' ) . ' WHERE id = ?i', $product_id ) . '/' ),
					'reviewer_name'    => $reviewer,
					'review_rating'    => (string) (int) ( $review['rating'] ?? 0 ),
					'review_title'     => (string) ( $review['title'] ?? '' ),
					'review_text'      => (string) ( $review['body'] ?? '' ),
					'review_status'    => (string) ( $review['status'] ?? $status ),
					'review_admin_url' => admin_url( 'admin.php?page=titancart#/reviews' ),
				]
			);
		} catch ( \Throwable $e ) {
			titancart_log( '[TitanCart Notifications] on_review_created failed: ' . $e->getMessage() );
		}
	}
}
