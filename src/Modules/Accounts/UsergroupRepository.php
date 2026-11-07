<?php
/**
 * UsergroupRepository — the one place that reads and writes customer-group
 * membership (tc_usergroups / tc_customer_usergroups).
 *
 * F49 / B33 (S556, 0.2.75). Before this class the junction had six writers
 * (registration, the Marketplace vendor sync, the Subscriptions plan grant,
 * two sign-up dropdown queries, the admin delete cleanup) and no admin
 * control at all. Membership rows carry a status — active / pending /
 * declined — and groups carry a sign-up mode:
 *
 *   open    offered on the registration form, joined at once
 *   apply   listed under My Account → Customer Groups; Apply → pending →
 *           an administrator approves (active) or declines
 *   closed  granted by an administrator (or by TitanCart itself: Guest is
 *           never a row; Vendors is the Marketplace's)
 *
 * The link table's primary key is (customer_id, group_id) — one row per
 * pair, so re-applying after a decline is an UPDATE of that row, never a
 * second INSERT. Only ACTIVE rows on ACTIVE groups confer membership
 * (CartManager, CatalogPromotionService, RewardPointsManager and the product
 * page all join on both since 0.2.74).
 *
 * @package TitanCart\Modules\Accounts
 */

namespace TitanCart\Modules\Accounts;

defined( 'ABSPATH' ) || exit;

use TitanCart\DB\Database;

class UsergroupRepository {

	/** Groups TitanCart itself manages: never an Apply target, read-only in the editor. */
	public const MANAGED_HANDLES = [ 'guest', 'vendors' ];

	public const LINK_STATUSES = [ 'active', 'pending', 'declined' ];
	public const SIGNUP_MODES  = [ 'open', 'apply', 'closed' ];

	private Database $db;

	public function __construct() {
		$this->db = titancart_db();
	}

	// ══════════════════════════════════════════════════════════════════════
	// GROUPS
	// ══════════════════════════════════════════════════════════════════════

	/**
	 * Every group with its English name and sign-up mode.
	 *
	 * @return array<int, array{id:int, handle:string, status:string, signup:string, name:string}>
	 */
	public function all(): array {
		$rows = $this->db->getArray(
			"SELECT g.id, g.handle, g.status, g.signup, COALESCE( gt.name, g.handle ) AS name
			 FROM {$this->db->table('usergroups')} g
			 LEFT JOIN {$this->db->table('usergroup_translations')} gt ON gt.group_id = g.id AND gt.language_code = 'en'
			 ORDER BY g.id ASC"
		) ?: [];
		return array_map( [ $this, 'cast_group' ], $rows );
	}

	public function find( int $group_id ): ?array {
		$row = $this->db->getRow(
			"SELECT g.id, g.handle, g.status, g.signup, COALESCE( gt.name, g.handle ) AS name
			 FROM {$this->db->table('usergroups')} g
			 LEFT JOIN {$this->db->table('usergroup_translations')} gt ON gt.group_id = g.id AND gt.language_code = 'en'
			 WHERE g.id = ?i LIMIT 1",
			$group_id
		);
		return $row ? $this->cast_group( $row ) : null;
	}

	public function id_by_handle( string $handle ): int {
		return (int) $this->db->getField(
			"SELECT id FROM {$this->db->table('usergroups')} WHERE handle = ?s LIMIT 1",
			$handle
		);
	}

	/**
	 * Groups a NEW customer may pick on the registration form: active, sign-up
	 * mode 'open', never Guest or a Marketplace-managed group, and never a group
	 * a subscription plan grants (that membership is bought, not chosen).
	 * Used by both register templates AND AccountManager::register() so the
	 * form and the server agree (#819 — one query, not three copies).
	 */
	public function signup_groups(): array {
		return array_values( array_filter( $this->all(), function ( array $g ) {
			return $g['status'] === 'active'
				&& $g['signup'] === 'open'
				&& ! in_array( $g['handle'], self::MANAGED_HANDLES, true )
				&& ! in_array( $g['id'], $this->plan_gated_ids(), true );
		} ) );
	}

	/**
	 * Groups a signed-in customer may apply for (sign-up mode 'apply').
	 */
	public function applicable_groups(): array {
		return array_values( array_filter( $this->all(), function ( array $g ) {
			return $g['status'] === 'active'
				&& $g['signup'] === 'apply'
				&& ! in_array( $g['handle'], self::MANAGED_HANDLES, true )
				&& ! in_array( $g['id'], $this->plan_gated_ids(), true );
		} ) );
	}

	/**
	 * Group ids a subscription plan grants. The Subscriptions extension defines
	 * TCS_VERSION; without it the table does not exist and nothing is gated.
	 *
	 * @return int[]
	 */
	public function plan_gated_ids(): array {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		$cache = [];
		if ( defined( 'TCS_VERSION' ) ) {
			$ids = $this->db->getColumn(
				"SELECT DISTINCT usergroup_id FROM {$this->db->table('subscription_plans')}
				 WHERE usergroup_id IS NOT NULL AND usergroup_id > 0 AND status = 'active'"
			) ?: [];
			$cache = array_map( 'intval', $ids );
		}
		return $cache;
	}

	public static function is_managed( string $handle ): bool {
		return in_array( $handle, self::MANAGED_HANDLES, true );
	}

	// ══════════════════════════════════════════════════════════════════════
	// MEMBERSHIP (one customer)
	// ══════════════════════════════════════════════════════════════════════

	/**
	 * Every link row a customer holds, with the group's name and whether the
	 * row is TitanCart-managed (read-only in the admin editor).
	 *
	 * @return array<int, array{id:int, handle:string, name:string, group_status:string, signup:string, status:string, joined_at:string, managed:bool}>
	 */
	public function groups_for_customer( int $customer_id ): array {
		$rows = $this->db->getArray(
			"SELECT g.id, g.handle, g.status AS group_status, g.signup, COALESCE( gt.name, g.handle ) AS name,
			        cu.status, cu.joined_at
			 FROM {$this->db->table('customer_usergroups')} cu
			 INNER JOIN {$this->db->table('usergroups')} g ON g.id = cu.group_id
			 LEFT JOIN {$this->db->table('usergroup_translations')} gt ON gt.group_id = g.id AND gt.language_code = 'en'
			 WHERE cu.customer_id = ?i
			 ORDER BY g.id ASC",
			$customer_id
		) ?: [];
		foreach ( $rows as &$r ) {
			$r['id']      = (int) $r['id'];
			$r['managed'] = self::is_managed( (string) $r['handle'] );
		}
		unset( $r );
		return $rows;
	}

	/** The link row's status for one pair, or null when there is none. */
	public function link_status( int $customer_id, int $group_id ): ?string {
		$s = $this->db->getField(
			"SELECT status FROM {$this->db->table('customer_usergroups')} WHERE customer_id = ?i AND group_id = ?i LIMIT 1",
			$customer_id, $group_id
		);
		return $s === null || $s === false ? null : (string) $s;
	}

	/**
	 * Create or re-status one link row. Returns the previous status (null when
	 * the row is new) so the caller can fire a change hook only on a real change.
	 */
	public function set_link( int $customer_id, int $group_id, string $status ): ?string {
		if ( ! in_array( $status, self::LINK_STATUSES, true ) ) {
			$status = 'active';
		}
		$old = $this->link_status( $customer_id, $group_id );
		if ( $old === $status ) {
			return $old;
		}
		// (customer_id, group_id) is the primary key: a re-apply after a decline
		// or an admin re-status is an UPDATE of the same row.
		$now = titancart_now_utc(); // KI-24: UTC, not MySQL-tz NOW()
		$this->db->query(
			"INSERT INTO {$this->db->table('customer_usergroups')} (customer_id, group_id, status, joined_at)
			 VALUES (?i, ?i, ?s, ?s)
			 ON DUPLICATE KEY UPDATE status = ?s, joined_at = ?s",
			$customer_id, $group_id, $status, $now, $status, $now
		);
		return $old;
	}

	public function remove_link( int $customer_id, int $group_id ): bool {
		return (bool) $this->db->delete( 'customer_usergroups', [ 'customer_id' => $customer_id, 'group_id' => $group_id ] );
	}

	/**
	 * Every registered customer is in the Customer group (F49). Called from the
	 * one place a tc_customers row gains a WordPress user
	 * (CustomerRepository::create) and by Migration 83 for existing rows. A
	 * row in ANY status is left alone — an administrator's decline or removal
	 * must not be undone by the next login.
	 */
	public function ensure_customer_group( int $customer_id ): void {
		if ( $customer_id <= 0 ) {
			return;
		}
		$group_id = $this->id_by_handle( 'customer' );
		if ( $group_id <= 0 ) {
			return;
		}
		$this->db->query(
			"INSERT IGNORE INTO {$this->db->table('customer_usergroups')} (customer_id, group_id, status, joined_at)
			 VALUES (?i, ?i, 'active', ?s)",
			$customer_id, $group_id, titancart_now_utc()
		);
	}

	/**
	 * The storefront's view of one customer's groups (My Account → Customer
	 * Groups, GET /account/groups): held rows on active groups first, then the
	 * apply-for groups without a row (status 'none'). Guest / Vendors and
	 * subscription-plan groups appear only when already held (read-only).
	 *
	 * @return array<int, array{id:int, name:string, status:string, signup:string, managed:bool, joined_at:?string}>
	 */
	public function storefront_rows( int $customer_id ): array {
		$out  = [];
		$seen = [];
		foreach ( $this->groups_for_customer( $customer_id ) as $row ) {
			if ( ( $row['group_status'] ?? 'active' ) !== 'active' ) {
				continue;
			}
			$seen[] = (int) $row['id'];
			$out[]  = [
				'id'        => (int) $row['id'],
				'name'      => (string) $row['name'],
				'status'    => (string) $row['status'],
				'signup'    => (string) $row['signup'],
				'managed'   => (bool) $row['managed'],
				'joined_at' => $row['joined_at'] ?? null,
			];
		}
		foreach ( $this->applicable_groups() as $g ) {
			if ( in_array( (int) $g['id'], $seen, true ) ) {
				continue;
			}
			$out[] = [
				'id'        => (int) $g['id'],
				'name'      => (string) $g['name'],
				'status'    => 'none',
				'signup'    => 'apply',
				'managed'   => false,
				'joined_at' => null,
			];
		}
		return $out;
	}

	// ══════════════════════════════════════════════════════════════════════
	// MEMBERS + REQUESTS (admin)
	// ══════════════════════════════════════════════════════════════════════

	/**
	 * Paginated members of one group.
	 *
	 * @param array{status?:string, search?:string, page?:int, per_page?:int} $args
	 * @return array{items:array, total:int, pages:int}
	 */
	public function members( int $group_id, array $args = [] ): array {
		$status   = (string) ( $args['status'] ?? '' );
		$search   = trim( (string) ( $args['search'] ?? '' ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 50 ) ) );

		$where  = 'cu.group_id = ?i AND c.deleted_at IS NULL';
		$params = [ $group_id ];
		if ( in_array( $status, self::LINK_STATUSES, true ) ) {
			$where   .= ' AND cu.status = ?s';
			$params[] = $status;
		}
		if ( $search !== '' ) {
			$like     = '%' . $this->db->escape_like( $search ) . '%';
			$where   .= " AND ( c.email LIKE ?s OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?s )";
			$params[] = $like;
			$params[] = $like;
		}

		$total = (int) $this->db->getField(
			"SELECT COUNT(*) FROM {$this->db->table('customer_usergroups')} cu
			 INNER JOIN {$this->db->table('customers')} c ON c.id = cu.customer_id
			 WHERE {$where}",
			...$params
		);
		$items = $this->db->getArray(
			"SELECT c.id AS customer_id, c.email, c.first_name, c.last_name, c.status AS customer_status,
			        cu.status, cu.joined_at
			 FROM {$this->db->table('customer_usergroups')} cu
			 INNER JOIN {$this->db->table('customers')} c ON c.id = cu.customer_id
			 WHERE {$where}
			 ORDER BY cu.joined_at DESC, c.id DESC
			 LIMIT ?i OFFSET ?i",
			...array_merge( $params, [ $per_page, ( $page - 1 ) * $per_page ] )
		) ?: [];

		return [
			'items' => $items,
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		];
	}

	/**
	 * Pending applications across every group, newest first.
	 */
	public function requests( int $page = 1, int $per_page = 50 ): array {
		$page     = max( 1, $page );
		$per_page = min( 100, max( 1, $per_page ) );
		$total    = (int) $this->db->getField(
			"SELECT COUNT(*) FROM {$this->db->table('customer_usergroups')} cu
			 INNER JOIN {$this->db->table('customers')} c ON c.id = cu.customer_id
			 WHERE cu.status = 'pending' AND c.deleted_at IS NULL"
		);
		$items = $this->db->getArray(
			"SELECT c.id AS customer_id, c.email, c.first_name, c.last_name,
			        g.id AS group_id, g.handle, COALESCE( gt.name, g.handle ) AS group_name,
			        cu.joined_at AS requested_at
			 FROM {$this->db->table('customer_usergroups')} cu
			 INNER JOIN {$this->db->table('customers')} c ON c.id = cu.customer_id
			 INNER JOIN {$this->db->table('usergroups')} g ON g.id = cu.group_id
			 LEFT JOIN {$this->db->table('usergroup_translations')} gt ON gt.group_id = g.id AND gt.language_code = 'en'
			 WHERE cu.status = 'pending' AND c.deleted_at IS NULL
			 ORDER BY cu.joined_at DESC
			 LIMIT ?i OFFSET ?i",
			$per_page, ( $page - 1 ) * $per_page
		) ?: [];
		return [ 'items' => $items, 'total' => $total, 'pages' => (int) ceil( $total / $per_page ) ];
	}

	/**
	 * Per-group counts keyed by group id: active members and pending requests.
	 *
	 * @return array<int, array{members:int, pending:int}>
	 */
	public function counts(): array {
		$rows = $this->db->getArray(
			"SELECT cu.group_id, cu.status, COUNT(*) AS n
			 FROM {$this->db->table('customer_usergroups')} cu
			 INNER JOIN {$this->db->table('customers')} c ON c.id = cu.customer_id AND c.deleted_at IS NULL
			 WHERE cu.status IN ('active','pending')
			 GROUP BY cu.group_id, cu.status"
		) ?: [];
		$out = [];
		foreach ( $rows as $r ) {
			$gid = (int) $r['group_id'];
			$out[ $gid ] ??= [ 'members' => 0, 'pending' => 0 ];
			if ( $r['status'] === 'active' ) {
				$out[ $gid ]['members'] = (int) $r['n'];
			} else {
				$out[ $gid ]['pending'] = (int) $r['n'];
			}
		}
		return $out;
	}

	private function cast_group( array $row ): array {
		$row['id']     = (int) $row['id'];
		$row['signup'] = in_array( $row['signup'] ?? '', self::SIGNUP_MODES, true ) ? $row['signup'] : 'open';
		return $row;
	}
}
