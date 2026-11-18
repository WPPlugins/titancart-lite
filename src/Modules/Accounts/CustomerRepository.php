<?php
/**
 * CustomerRepository — persistence layer for tc_customers.
 *
 * Responsible for all reads and writes to the tc_customers table.
 * The AccountManager coordinates this repository with WP user
 * operations and business-logic validation.
 *
 * Table columns (from Schema::customers()):
 *   id, wp_user_id, email, first_name, last_name, phone,
 *   language, currency, total_orders, total_spent, last_ordered_at,
 *   status, notes, created_at, updated_at, deleted_at
 *
 * @package TitanCart\Modules\Accounts
 */

namespace TitanCart\Modules\Accounts;

defined( 'ABSPATH' ) || exit;

class CustomerRepository {

    // ══════════════════════════════════════════════════════════════════════════
    // FINDERS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Find a customer record by primary key.
     *
     * @param  int $id  tc_customers.id
     * @return array|null
     */
    public function find( int $id ): ?array {
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT * FROM {$db->table('customers')} WHERE id = ?i AND deleted_at IS NULL LIMIT 1",
            $id
        );
        return $row ?: null;
    }

    /**
     * Find by WordPress user ID.
     *
     * @param  int $wp_user_id
     * @return array|null
     */
    public function find_by_wp_user( int $wp_user_id ): ?array {
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT * FROM {$db->table('customers')} WHERE wp_user_id = ?i AND deleted_at IS NULL LIMIT 1",
            $wp_user_id
        );
        return $row ?: null;
    }

    /**
     * Find by email address.
     *
     * @param  string $email
     * @return array|null
     */
    public function find_by_email( string $email ): ?array {
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT * FROM {$db->table('customers')} WHERE email = ?s AND deleted_at IS NULL LIMIT 1",
            strtolower( trim( $email ) )
        );
        return $row ?: null;
    }

    /**
     * List customers with optional filters.
     *
     * @param  array $args {
     *   @type string $search     Search email / name.
     *   @type string $status     'active'|'disabled'|'banned'
     *   @type string $sort       Column name, default 'created_at'.
     *   @type string $order      'ASC'|'DESC', default 'DESC'.
     *   @type int    $page       1-based page number.
     *   @type int    $per_page   Rows per page, default 20.
     * }
     * @return array{ items: array, total: int, pages: int }
     */
    public function get_list( array $args = [] ): array {
        $db       = titancart_db();
        $table    = $db->table( 'customers' );
        $per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
        $page     = max( 1, (int) ( $args['page']     ?? 1  ) );
        $offset   = ( $page - 1 ) * $per_page;

        $where  = 'WHERE deleted_at IS NULL';
        $params = [];

        if ( ! empty( $args['status'] ) ) {
            $where   .= ' AND status = ?s';
            $params[] = $args['status'];
        }

        if ( ! empty( $args['search'] ) ) {
            // Database::escape() is private; escape_like() is the public API for LIKE escaping.
            // Calling $db->escape() here used to fatal on every customer search.
            // S505: the placeholder was `?p` (RAW, unquoted — "trusted SQL fragments only"),
            // so the clause rendered as `email LIKE %sean%` and MySQL rejected the whole
            // query; every admin Customers search returned nothing, silently. `?s` escapes
            // and quotes, which is what every other LIKE search in the tree uses.
            $like     = '%' . $db->escape_like( $args['search'] ) . '%';
            $where   .= " AND (email LIKE ?s OR first_name LIKE ?s OR last_name LIKE ?s)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        // B88 (S555): the admin Search card's Phone and E-mail boxes are their own
        // filters (ANDed with the name search) instead of words in one phrase.
        if ( ! empty( $args['phone'] ) ) {
            $where   .= ' AND phone LIKE ?s';
            $params[] = '%' . $db->escape_like( preg_replace( '/[^0-9+]/', '', (string) $args['phone'] ) ?: $args['phone'] ) . '%';
        }
        if ( ! empty( $args['email'] ) ) {
            $where   .= ' AND email LIKE ?s';
            $params[] = '%' . $db->escape_like( $args['email'] ) . '%';
        }

        $allowed_sort = [ 'created_at', 'email', 'first_name', 'last_name', 'total_orders', 'total_spent' ];
        $sort         = in_array( $args['sort'] ?? '', $allowed_sort, true ) ? $args['sort'] : 'created_at';
        $order        = strtoupper( $args['order'] ?? 'DESC' ) === 'ASC' ? 'ASC' : 'DESC';

        $total = (int) $db->getField(
            "SELECT COUNT(*) FROM {$table} {$where}",
            ...$params
        );

        $items = $db->getArray(
            "SELECT * FROM {$table} {$where} ORDER BY {$sort} {$order} LIMIT ?i OFFSET ?i",
            ...array_merge( $params, [ $per_page, $offset ] )
        );

        return [
            'items' => $items ?: [],
            'total' => $total,
            'pages' => $total > 0 ? (int) ceil( $total / $per_page ) : 1,
        ];
    }

    // ══════════════════════════════════════════════════════════════════════════
    // WRITES
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Insert a new customer record.
     *
     * Before inserting, this method auto-anonymizes any *soft-deleted* row
     * still holding the same email. The UNIQUE(email) constraint on
     * tc_customers does not respect soft deletes, so a stale row with
     * deleted_at IS NOT NULL but the original email intact will silently
     * block any subsequent INSERT for that email — $wpdb->insert returns
     * false, $wpdb->insert_id stays at 0, and callers walk away with a
     * customer_id of 0 (a broken account state). Active rows (deleted_at
     * IS NULL) are NOT anonymised here — that's a real conflict that should
     * be surfaced to the caller via insert_id=0 — with ONE exception: a live
     * GUEST row (wp_user_id NULL) is adopted when the caller supplies a
     * wp_user_id (KI-164, see the body).
     *
     * Stale rows arrive in this state from two paths:
     *
     *   1. Admin deletion via wp-admin → Users → Delete fires the
     *      `delete_user` action, AccountsModule::on_user_deleted handles it,
     *      and (since the soft_delete fix) anonymization now runs there too.
     *      But pre-fix data may still carry the original email.
     *
     *   2. Any historical code path that set deleted_at directly without
     *      going through CustomerRepository::soft_delete().
     *
     * @param  array $data  Map of column => value.
     * @return int   Newly inserted ID, or 0 if INSERT failed.
     */
    public function create( array $data ): int {
        global $wpdb;

        $email = isset( $data['email'] ) ? (string) $data['email'] : '';
        if ( $email !== '' ) {
            $db = titancart_db();

            // KI-164 (0.2.70): a guest who placed an order earlier already owns a
            // LIVE row for this e-mail (wp_user_id NULL — created by
            // CheckoutManager::resolve_customer_id at order placement). When the
            // caller is attaching a WordPress user (registration, the
            // order-received "Save your details" card, first login, the admin
            // Add Customer form), adopt that row instead of inserting a second
            // one that UNIQUE(email) would reject with insert_id 0. The guest's
            // orders, addresses and counters stay with the new account.
            $wp_user_id = (int) ( $data['wp_user_id'] ?? 0 );

            // KI-169 (0.2.76): wp_insert_user() fires `user_register` →
            // AccountsModule::on_user_register() → create() BEFORE the caller's
            // own create() runs, so a live row carrying this wp_user_id may
            // already exist (admin Add Customer, social sign-up, any future
            // caller — #1039). Inserting again hit UNIQUE(email), returned 0,
            // and the caller's status / phone / notes / address were lost while
            // the SPA stayed on the form. Adopt that row: the caller's non-empty
            // values win, empty ones keep what the hook wrote. Status: the hook
            // writes 'active' — unless it adopted a guest row an admin had
            // disabled or banned (KI-164 branch below keeps that), so the
            // caller's status is written only over an 'active' row.
            if ( $wp_user_id > 0 ) {
                $own = $this->find_by_wp_user( $wp_user_id );
                if ( $own ) {
                    $update = [];
                    foreach ( $data as $col => $val ) {
                        if ( in_array( $col, [ 'id', 'email', 'wp_user_id', 'created_at', 'total_orders', 'total_spent', 'last_ordered_at', 'deleted_at', 'erasure_scheduled_at' ], true ) ) {
                            continue;
                        }
                        if ( in_array( $col, [ 'first_name', 'last_name', 'phone', 'company' ], true ) && (string) $val === '' ) {
                            continue;
                        }
                        if ( $col === 'status' && ( $own['status'] ?? 'active' ) !== 'active' ) {
                            continue;
                        }
                        $update[ $col ] = $val;
                    }
                    $update['updated_at'] = current_time( 'mysql' );
                    $db->update( 'customers', $update, [ 'id' => (int) $own['id'] ] );
                    ( new UsergroupRepository() )->ensure_customer_group( (int) $own['id'] );
                    return (int) $own['id'];
                }
            }

            if ( $wp_user_id > 0 ) {
                $guest = $db->getRow(
                    "SELECT id, first_name, last_name, phone, company, status
                     FROM {$db->table('customers')}
                     WHERE email = ?s AND wp_user_id IS NULL AND deleted_at IS NULL
                     LIMIT 1",
                    $email
                );
                if ( $guest ) {
                    $adopt = [ 'wp_user_id' => $wp_user_id ];
                    foreach ( $data as $col => $val ) {
                        if ( in_array( $col, [ 'id', 'email', 'wp_user_id', 'created_at', 'total_orders', 'total_spent', 'last_ordered_at', 'deleted_at', 'erasure_scheduled_at' ], true ) ) {
                            continue;
                        }
                        // Names and phone: keep what the guest typed at checkout
                        // unless the caller actually has a value and the row is empty.
                        if ( in_array( $col, [ 'first_name', 'last_name', 'phone', 'company' ], true ) ) {
                            if ( (string) ( $guest[ $col ] ?? '' ) === '' && (string) $val !== '' ) {
                                $adopt[ $col ] = $val;
                            }
                            continue;
                        }
                        // Status: an admin who disabled or banned the guest row keeps that.
                        if ( $col === 'status' && ( $guest['status'] ?? 'active' ) !== 'active' ) {
                            continue;
                        }
                        $adopt[ $col ] = $val;
                    }
                    $adopt['updated_at'] = current_time( 'mysql' );
                    $db->update( 'customers', $adopt, [ 'id' => (int) $guest['id'] ] );
                    // F49 (S556): a row that gains a WordPress user is a registered
                    // customer — every registered customer is in the Customer group.
                    ( new UsergroupRepository() )->ensure_customer_group( (int) $guest['id'] );
                    return (int) $guest['id'];
                }
            }

            $stale = $db->getRow(
                "SELECT id FROM {$db->table('customers')}
                 WHERE email = ?s AND deleted_at IS NOT NULL
                 LIMIT 1",
                $email
            );
            if ( $stale ) {
                $now = current_time( 'mysql', true );
                $db->query(
                    "UPDATE {$db->table('customers')}
                     SET email      = CONCAT('deleted_', id, '@removed.invalid'),
                         first_name = 'Deleted',
                         last_name  = 'User',
                         phone      = NULL,
                         status     = 'disabled',
                         updated_at = ?s
                     WHERE id = ?i",
                    $now,
                    (int) $stale['id']
                );
            }
        }

        $wpdb->insert( $wpdb->prefix . 'tc_customers', $data );
        $new_id = (int) $wpdb->insert_id;
        // F49 (S556): registered (a WordPress user) → Customer group. Guest rows
        // (wp_user_id NULL, created at checkout) never hold a group row.
        if ( $new_id > 0 && (int) ( $data['wp_user_id'] ?? 0 ) > 0 ) {
            ( new UsergroupRepository() )->ensure_customer_group( $new_id );
        }
        return $new_id;
    }

    /**
     * Update a customer record.
     *
     * @param  int   $id
     * @param  array $data  Map of column => value.
     * @return bool
     */
    public function update( int $id, array $data ): bool {
        global $wpdb;
        $result = $wpdb->update(
            $wpdb->prefix . 'tc_customers',
            $data,
            [ 'id' => $id ]
        );
        return $result !== false;
    }

    /**
     * Soft-delete a customer (sets deleted_at) AND anonymize PII fields.
     *
     * Anonymization is intentionally performed here rather than only inside
     * the storefront's Delete-My-Account flow. Reasons:
     *
     *   1. The `delete_user` WP action fires whenever an admin deletes a WP
     *      user via wp-admin → Users → Delete. AccountsModule listens for
     *      that and calls this method. If we *only* set deleted_at, the
     *      tc_customers row keeps its original email, the UNIQUE(email)
     *      constraint then blocks anyone (including the same person)
     *      registering with that email later — INSERT fails silently and
     *      the new account ends up with no tc_customers row at all.
     *
     *   2. GDPR-style "right to be forgotten" expectations are uniform
     *      regardless of which UI triggered the delete.
     *
     * The anonymization shape mirrors AccountController::delete_account so
     * both paths converge on identical row state. The CONCAT in SQL
     * guarantees per-row uniqueness for the placeholder email.
     *
     * Idempotent — running twice on the same row produces the same result
     * (first_name/last_name stay 'Deleted'/'User', email already starts
     * with 'deleted_<id>@removed.invalid' but the CONCAT regenerates the
     * same string).
     *
     * @param  int $id  tc_customers.id
     * @return bool     True on success.
     */
    public function soft_delete( int $id ): bool {
        $db  = titancart_db();
        $now = current_time( 'mysql', true );
        $result = $db->query(
            "UPDATE {$db->table('customers')}
             SET deleted_at  = ?s,
                 email       = CONCAT('deleted_', id, '@removed.invalid'),
                 first_name  = 'Deleted',
                 last_name   = 'User',
                 phone       = NULL,
                 status      = 'disabled',
                 updated_at  = ?s
             WHERE id = ?i",
            $now,
            $now,
            $id
        );
        return $result !== false;
    }

    /**
     * Increment order stats after a new order is placed.
     *
     * @param  int   $customer_id
     * @param  float $order_total
     * @return void
     */
    public function increment_order_stats( int $customer_id, float $order_total ): void {
        $db = titancart_db();
        $db->query(
            "UPDATE {$db->table('customers')}
             SET total_orders = total_orders + 1,
                 total_spent  = total_spent + ?s,
                 last_ordered_at = ?s
             WHERE id = ?i",
            (string) $order_total,
            titancart_now_utc(), // KI-24: UTC, not MySQL-tz NOW()
            $customer_id
        );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // ADDRESSES
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Get all saved addresses for a customer.
     *
     * @param  int         $customer_id
     * @param  string|null $type  'billing'|'shipping'|null (all)
     * @return array
     */
    public function get_addresses( int $customer_id, ?string $type = null ): array {
        $db    = titancart_db();
        $where = 'WHERE customer_id = ?i';
        $args  = [ $customer_id ];

        if ( $type && in_array( $type, [ 'billing', 'shipping' ], true ) ) {
            $where  .= ' AND type = ?s';
            $args[]  = $type;
        }

        return $db->getArray(
            "SELECT * FROM {$db->table('customer_addresses')} {$where} ORDER BY is_default DESC, id ASC",
            ...$args
        ) ?: [];
    }

    /**
     * The customer's default address OF ONE TYPE (B132, S565).
     *
     * `is_default` is per type — a customer may hold a default billing AND a
     * default shipping address — so a reader that wants "the" default must say
     * which. Falls back to the oldest row of that type when none is flagged,
     * and, for billing only, to the shipping default (an account whose only
     * saved address is a shipping one still gets its checkout pre-filled).
     *
     * @param  int    $customer_id
     * @param  string $type  'billing'|'shipping'
     * @return array|null
     */
    public function get_default_address( int $customer_id, string $type ): ?array {
        if ( ! in_array( $type, [ 'billing', 'shipping' ], true ) ) {
            return null;
        }
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT * FROM {$db->table('customer_addresses')}
             WHERE customer_id = ?i AND type = ?s
             ORDER BY is_default DESC, id ASC LIMIT 1",
            $customer_id,
            $type
        );
        if ( ! $row && $type === 'billing' ) {
            $row = $db->getRow(
                "SELECT * FROM {$db->table('customer_addresses')}
                 WHERE customer_id = ?i AND type = 'shipping'
                 ORDER BY is_default DESC, id ASC LIMIT 1",
                $customer_id
            );
        }
        return $row ?: null;
    }

    /**
     * Get a single address, ensuring it belongs to the customer.
     *
     * @param  int $address_id
     * @param  int $customer_id
     * @return array|null
     */
    public function get_address( int $address_id, int $customer_id ): ?array {
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT * FROM {$db->table('customer_addresses')} WHERE id = ?i AND customer_id = ?i LIMIT 1",
            $address_id,
            $customer_id
        );
        return $row ?: null;
    }

    /**
     * Insert an address row. Returns new address ID.
     *
     * @param  array $data
     * @return int
     */
    public function create_address( array $data ): int {
        global $wpdb;
        $wpdb->insert( $wpdb->prefix . 'tc_customer_addresses', $data );
        return (int) $wpdb->insert_id;
    }

    /**
     * Update an address row.
     *
     * @param  int   $address_id
     * @param  int   $customer_id  Ownership check.
     * @param  array $data
     * @return bool
     */
    public function update_address( int $address_id, int $customer_id, array $data ): bool {
        global $wpdb;
        $result = $wpdb->update(
            $wpdb->prefix . 'tc_customer_addresses',
            $data,
            [ 'id' => $address_id, 'customer_id' => $customer_id ]
        );
        return $result !== false;
    }

    /**
     * Delete an address.
     *
     * @param  int $address_id
     * @param  int $customer_id
     * @return bool
     */
    public function delete_address( int $address_id, int $customer_id ): bool {
        global $wpdb;
        $result = $wpdb->delete(
            $wpdb->prefix . 'tc_customer_addresses',
            [ 'id' => $address_id, 'customer_id' => $customer_id ]
        );
        return (bool) $result;
    }

    /**
     * Make one address the default OF ITS TYPE: clear is_default on the
     * customer's other addresses of that type, then set it.
     *
     * B132 (S565): this used to clear the customer's defaults of BOTH types, so
     * marking a billing address default silently un-defaulted the shipping one
     * (My Account "Set Default", the auto-default on a first address, and the
     * promotion after a delete all run through here). The Customers editor
     * already cleared per type; now every writer agrees.
     *
     * @param  int $customer_id
     * @param  int $address_id
     * @return void
     */
    public function set_default_address( int $customer_id, int $address_id ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'tc_customer_addresses';
        $type  = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT type FROM {$table} WHERE id = %d AND customer_id = %d LIMIT 1",
            $address_id, $customer_id
        ) );
        if ( $type === '' ) {
            return; // Not this customer's address.
        }
        $wpdb->update( $table, [ 'is_default' => 0 ], [ 'customer_id' => $customer_id, 'type' => $type ] );
        $wpdb->update( $table, [ 'is_default' => 1 ], [ 'id' => $address_id, 'customer_id' => $customer_id ] );
    }
}
