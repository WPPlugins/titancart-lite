<?php
/**
 * WishlistManager — wishlist operations for customers AND guests.
 *
 * Handles the tc_wishlists + tc_wishlist_items tables.
 *
 * Owner model (B158, 0.2.83). Every public method takes `?int $customer_id`:
 *   > 0   — that customer's default list (one per customer, auto-created on
 *           the first WRITE).
 *   0     — the current visitor's GUEST list: a tc_wishlists row with
 *           customer_id = 0 keyed on the cart session cookie (tc_session,
 *           CartSession — the same key the guest cart uses, never re-set
 *           here). Only while Wish List → "Allow guest wish lists" is on.
 *   null  — "the current viewer": the logged-in customer when there is one,
 *           else the guest session. Prism's `tct_wishlist_count()` calls
 *           `get_count()` with no argument and lands here.
 *
 * READ paths (`is_in_wishlist`, `get_count`, `get_items`) never create a row
 * (`find()`); only writes call `get_or_create()`. Customer lookups always add
 * `customer_id > 0` so a `customer_id = 0` query can never match guest rows.
 *
 * Sharing is customer-only: a guest list has no share key and `enable_sharing`
 * returns '' for it.
 *
 * @package TitanCart\Modules\Wishlist
 */

namespace TitanCart\Modules\Wishlist;

use TitanCart\Modules\Accounts\AccountManager;
use TitanCart\Modules\Accounts\CustomerRepository;
use TitanCart\Modules\Cart\CartManager;
use TitanCart\Modules\Cart\CartSession;
use TitanCart\Services\SeoService;
use TitanCart\Services\SettingsService;

defined( 'ABSPATH' ) || exit;

class WishlistManager {

    /** Days a guest list may sit untouched before the daily prune removes it (= the cookie lifetime). */
    public const GUEST_PRUNE_DAYS = 30;

    /**
     * Per-request memo of find() results, keyed "customer_id:session_key".
     * An archive asks is_in_wishlist() once per card; without this a guest
     * costs two queries per card. Flushed by every write in this class.
     *
     * @var array<string, array|null>
     */
    private static array $find_cache = [];

    /** Per-request memo of a list's product ids: wishlist_id => [product_id => true]. */
    private static array $ids_cache = [];

    private static function flush_cache(): void {
        self::$find_cache = [];
        self::$ids_cache  = [];
    }

    // ══════════════════════════════════════════════════════════════════════════
    // OWNER RESOLUTION
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Wish List card → "Allow guest wish lists" (default ON since the card shipped).
     */
    public static function guests_allowed(): bool {
        /**
         * Whether a visitor who is not signed in may keep a core wish list.
         * Default = the Wish List card's "Allow guest wish lists". An
         * extension that owns guest lists itself (Wishlist+ keeps them in its
         * own table behind its own toggle and intercepts the heart) answers
         * false here so core does not show a second, empty guest list.
         *
         * @since 0.2.83 (B158)
         * @param bool $allowed
         */
        return (bool) apply_filters(
            'titancart_wishlist_guests_allowed',
            SettingsService::bool( 'wishlist', 'allow_guest_wishlist', true )
        );
    }

    /**
     * Resolve who owns the list a call is about.
     *
     * @param  int|null $customer_id  > 0 customer · 0 guest session · null current viewer.
     * @return array{customer_id:int, session_key:string}|null  null = no list can exist for this caller.
     */
    private function resolve_owner( ?int $customer_id ): ?array {
        if ( $customer_id !== null && $customer_id > 0 ) {
            return [ 'customer_id' => $customer_id, 'session_key' => '' ];
        }

        if ( $customer_id === null && is_user_logged_in() ) {
            // Read-only resolution: never create a tc_customers row from a
            // wishlist read (the REST layer resolves/creates customers itself).
            $customer = ( new AccountManager() )->get_current_customer();
            return $customer ? [ 'customer_id' => (int) $customer['id'], 'session_key' => '' ] : null;
        }

        // Guest session — explicit 0, or null while logged out.
        if ( ! self::guests_allowed() ) {
            return null;
        }
        $key = CartSession::get();
        if ( $key === '' ) {
            return null;
        }
        return [ 'customer_id' => 0, 'session_key' => $key ];
    }

    /**
     * WHERE fragment + binds selecting the owner's list row.
     *
     * @return array{0:string, 1:array}
     */
    private function owner_where( array $owner ): array {
        if ( $owner['customer_id'] > 0 ) {
            return [ 'customer_id = ?i AND customer_id > 0', [ $owner['customer_id'] ] ];
        }
        return [ 'customer_id = 0 AND session_key = ?s', [ $owner['session_key'] ] ];
    }

    // ══════════════════════════════════════════════════════════════════════════
    // WISHLIST RECORD
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Find the owner's default list WITHOUT creating one (read paths).
     *
     * @param  int|null $customer_id
     * @return array|null
     */
    public function find( ?int $customer_id = null ): ?array {
        $owner = $this->resolve_owner( $customer_id );
        if ( ! $owner ) {
            return null;
        }
        $cache_key = $owner['customer_id'] . ':' . $owner['session_key'];
        if ( array_key_exists( $cache_key, self::$find_cache ) ) {
            return self::$find_cache[ $cache_key ];
        }
        $db = titancart_db();
        [ $where, $binds ] = $this->owner_where( $owner );
        $row = $db->getRow(
            "SELECT * FROM {$db->table('wishlists')} WHERE {$where} ORDER BY id ASC LIMIT 1",
            ...$binds
        );
        self::$find_cache[ $cache_key ] = $row ?: null;
        return $row ?: null;
    }

    /**
     * Get or create the owner's default wishlist (write paths).
     *
     * @param  int|null $customer_id
     * @return array  Wishlist row, or [] when no list can exist for this caller
     *                (guest with the toggle off, logged-in user without a customer row).
     */
    public function get_or_create( ?int $customer_id = null ): array {
        $owner = $this->resolve_owner( $customer_id );
        if ( ! $owner ) {
            return [];
        }

        $existing = $this->find( $customer_id );
        if ( $existing ) {
            return $existing;
        }

        // B172 (0.2.86): the old read-then-insert raced on a customer's first two
        // writes (two heart clicks, add + login merge) and left two rows, the
        // second unreachable through find(). One statement: insert only when no
        // row for this owner exists; then read whichever row won.
        $db    = titancart_db();
        $table = $db->table( 'wishlists' );
        $name  = __( 'My Wishlist', 'titancart-lite' );
        if ( (int) $owner['customer_id'] > 0 ) {
            $db->query(
                "INSERT INTO {$table} (customer_id, session_key, name, is_public, share_key)
                 SELECT ?i, NULL, ?s, 0, NULL FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM {$table} WHERE customer_id = ?i AND customer_id > 0)",
                (int) $owner['customer_id'],
                $name,
                (int) $owner['customer_id']
            );
        } else {
            $db->query(
                "INSERT INTO {$table} (customer_id, session_key, name, is_public, share_key)
                 SELECT 0, ?s, ?s, 0, NULL FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM {$table} WHERE customer_id = 0 AND session_key = ?s)",
                (string) $owner['session_key'],
                $name,
                (string) $owner['session_key']
            );
        }
        self::flush_cache();

        return $this->find( $customer_id ) ?: [];
    }

    /**
     * Find a wishlist by its public share key.
     *
     * @param  string $share_key
     * @return array|null
     */
    public function find_by_share_key( string $share_key ): ?array {
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT * FROM {$db->table('wishlists')} WHERE share_key = ?s AND is_public = 1 LIMIT 1",
            $share_key
        );
        return $row ?: null;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // ITEM OPERATIONS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Add a product to the owner's wishlist.
     * Silently succeeds if the product is already in the list.
     *
     * @param  int|null $customer_id
     * @param  int      $product_id
     * @param  int|null $variation_id
     * @return true|\WP_Error
     */
    public function add_item( ?int $customer_id, int $product_id, ?int $variation_id = null ) {
        $db       = titancart_db();
        $wishlist = $this->get_or_create( $customer_id );
        if ( empty( $wishlist ) ) {
            return new \WP_Error(
                'tc_wishlist_unavailable',
                is_user_logged_in()
                    ? __( 'Your wishlist is not available right now. Please try again.', 'titancart-lite' )
                    : __( 'Please log in to save items to your wishlist.', 'titancart-lite' )
            );
        }
        $wid = (int) $wishlist['id'];

        // Already in list?
        $exists = $db->getField(
            "SELECT id FROM {$db->table('wishlist_items')}
             WHERE wishlist_id = ?i AND product_id = ?i LIMIT 1",
            $wid,
            $product_id
        );

        if ( $exists ) {
            return true; // idempotent
        }

        // S566 (0.2.80): the Wishlist card's "Maximum items per wish list"
        // (0 = unlimited) was advertised since the card shipped and never read.
        $max_items = SettingsService::int( 'wishlist', 'max_wishlist_items', 50, 0 );
        if ( $max_items > 0 && $this->count_items( $wid ) >= $max_items ) {
            return new \WP_Error(
                'tc_wishlist_full',
                sprintf(
                    /* translators: %d: the merchant's maximum number of wish list items */
                    __( 'Your wish list is full (%d items). Remove something to add more.', 'titancart-lite' ),
                    $max_items
                )
            );
        }

        // Verify product exists and is active.
        $product = $db->getRow(
            "SELECT id, status FROM {$db->table('products')} WHERE id = ?i LIMIT 1",
            $product_id
        );
        if ( ! $product || $product['status'] !== 'active' ) {
            return new \WP_Error( 'invalid_product', __( 'Product not available.', 'titancart-lite' ) );
        }

        // added_at takes the column default (CURRENT_TIMESTAMP on the UTC
        // session, KI-24) — no PHP stamp.
        $db->insert( 'wishlist_items', [
            'wishlist_id'  => $wid,
            'product_id'   => $product_id,
            'variation_id' => $variation_id,
        ] );
        self::flush_cache();

        /**
         * Fires after an item is added to a wishlist.
         *
         * @param int      $product_id
         * @param int      $customer_id  0 for a guest list.
         * @param int      $wishlist_id
         */
        do_action( 'titancart_wishlist_item_added', $product_id, (int) $wishlist['customer_id'], $wid );

        return true;
    }

    /**
     * Remove a product from the owner's wishlist.
     *
     * @param  int|null $customer_id
     * @param  int      $product_id
     * @return void
     */
    public function remove_item( ?int $customer_id, int $product_id ): void {
        $wishlist = $this->find( $customer_id );
        if ( ! $wishlist ) {
            return; // Nothing to remove from.
        }
        $wid = (int) $wishlist['id'];

        titancart_db()->delete( 'wishlist_items', [
            'wishlist_id' => $wid,
            'product_id'  => $product_id,
        ] );
        self::flush_cache();

        do_action( 'titancart_wishlist_item_removed', $product_id, (int) $wishlist['customer_id'], $wid );
    }

    /**
     * Get paginated wishlist items with product data hydrated.
     *
     * @param  int|null $customer_id
     * @param  int      $page
     * @param  int      $per_page
     * @return array{ items: array, total: int, pages: int }
     */
    public function get_items( ?int $customer_id = null, int $page = 1, int $per_page = 20 ): array {
        $wishlist = $this->find( $customer_id );
        if ( ! $wishlist ) {
            return [ 'items' => [], 'total' => 0, 'pages' => 1 ];
        }
        return $this->get_items_by_list( (int) $wishlist['id'], $page, $per_page );
    }

    /**
     * Paginated, hydrated items of ONE wish list by its row id (B177, 0.2.87).
     *
     * The shared view reads the KEYED row through this — `get_items()` resolves
     * the owner's oldest row, which is a different list when Wishlist+ has
     * created named lists for that customer.
     *
     * @return array{ items: array, total: int, pages: int }
     */
    public function get_items_by_list( int $wishlist_id, int $page = 1, int $per_page = 20 ): array {
        $db       = titancart_db();
        $wid      = $wishlist_id;
        if ( $wid <= 0 ) {
            return [ 'items' => [], 'total' => 0, 'pages' => 1 ];
        }
        $per_page = max( 1, $per_page );
        $page     = max( 1, $page );
        $offset   = ( $page - 1 ) * $per_page;

        $total = $this->count_items( $wid );

        $items = $db->getArray(
            "SELECT wi.id AS item_id, wi.product_id, wi.variation_id, wi.added_at,
                    p.status, p.price, p.list_price, p.slug, p.stock_quantity, p.stock_status,
                    COALESCE(pt.name, '') AS product_name
             FROM {$db->table('wishlist_items')} wi
             JOIN {$db->table('products')} p ON p.id = wi.product_id
             LEFT JOIN {$db->table('product_translations')} pt
               ON pt.product_id = p.id AND pt.language_code = 'en'
             WHERE wi.wishlist_id = ?i
             ORDER BY wi.added_at DESC
             LIMIT ?i OFFSET ?i",
            $wid,
            $per_page,
            $offset
        );

        // Attach thumbnail URL + catalog-effective price to each item.
        if ( ! empty( $items ) ) {
            // Catalog Promotions price-rewrite (#4 / KI-08, S271): decorate
            // price/list_price so the wishlist matches the shelf / PDP / cart.
            // Contract mirrors the card/PDP/StorefrontApiController (S270):
            //   price      ← effective (lowest of list-price sale, Bulk-Buys
            //                tier, matching catalog promo)
            //   list_price ← on_sale ? compare_at (regular/struck) : original
            // Behaviour-preserving when no catalog promo applies. Resolved at
            // quantity 1 for the viewing shopper; the row's own price/list_price
            // are the ?row fast-path so no extra SELECT per item. Gated on
            // class_exists so the wishlist degrades to raw prices if Promotions
            // is ever unavailable; the service is resolved once for the batch.
            $catalog_svc = class_exists( '\TitanCart\Modules\Promotions\CatalogPromotionService' )
                ? \TitanCart\Modules\Promotions\CatalogPromotionService::instance()
                : null;

            foreach ( $items as &$item ) {
                $att_id = $db->getField(
                    "SELECT wp_attachment_id
                     FROM {$db->table('product_images')}
                     WHERE product_id = ?i AND is_main = 1 LIMIT 1",
                    (int) $item['product_id']
                );
                $item['thumbnail_url'] = $att_id
                    ? ( wp_get_attachment_image_url( (int) $att_id, 'medium' ) ?: '' )
                    : '';
                $item['product_url']   = ! empty( $item['slug'] )
                    ? SeoService::product_url( $item['slug'] )
                    : '';

                if ( $catalog_svc ) {
                    $base_list = (float) ( $item['list_price'] ?? 0 );
                    $eff       = $catalog_svc->effective_price_for_viewer(
                        (int) $item['product_id'],
                        1,
                        [
                            'price'      => (float) ( $item['price'] ?? 0 ),
                            'list_price' => $base_list,
                        ]
                    );
                    $item['price']      = (float) $eff['price'];
                    $item['list_price'] = ( ! empty( $eff['on_sale'] ) && $eff['compare_at'] !== null )
                        ? (float) $eff['compare_at']
                        : $base_list;
                }
            }
            unset( $item );
        }

        return [
            'items' => $items ?: [],
            'total' => $total,
            'pages' => $total > 0 ? (int) ceil( $total / $per_page ) : 1,
        ];
    }

    /**
     * Check whether a product is in the owner's wishlist.
     *
     * @param  int|null $customer_id
     * @param  int      $product_id
     * @return bool
     */
    public function is_in_wishlist( ?int $customer_id, int $product_id ): bool {
        return isset( $this->ids_map( $customer_id )[ $product_id ] );
    }

    /**
     * Every product id on the owner's list, one query, memoised per request.
     * Feeds `is_in_wishlist()` and the `GET /wishlist/ids` bootstrap the storefront
     * hearts use (B178, S573 — the paged items call lit only the 20 newest saves).
     *
     * @return int[]
     */
    public function get_product_ids( ?int $customer_id ): array {
        return array_keys( $this->ids_map( $customer_id ) );
    }

    /** @return array<int,true> product_id => true */
    private function ids_map( ?int $customer_id ): array {
        $wishlist = $this->find( $customer_id );
        if ( ! $wishlist ) {
            return [];
        }
        $wid = (int) $wishlist['id'];
        if ( ! isset( self::$ids_cache[ $wid ] ) ) {
            $db  = titancart_db();
            $ids = $db->getColumn(
                "SELECT product_id FROM {$db->table('wishlist_items')} WHERE wishlist_id = ?i",
                $wid
            );
            self::$ids_cache[ $wid ] = array_fill_keys( array_map( 'intval', $ids ), true );
        }
        return self::$ids_cache[ $wid ];
    }

    /**
     * Get the total item count for the owner's wishlist.
     *
     * @param  int|null $customer_id  null = the current viewer (Prism's header count calls it bare).
     * @return int
     */
    public function get_count( ?int $customer_id = null ): int {
        $wishlist = $this->find( $customer_id );
        return $wishlist ? $this->count_items( (int) $wishlist['id'] ) : 0;
    }

    /**
     * Add a wishlist item to the cart (item stays in the wishlist).
     *
     * @param  int|null $customer_id
     * @param  int      $product_id
     * @return true|\WP_Error
     */
    public function move_to_cart( ?int $customer_id, int $product_id ) {
        $cart_manager = new CartManager();
        $result       = $cart_manager->add_item( $product_id, 1 );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        do_action( 'titancart_wishlist_added_to_cart', $product_id, (int) ( $customer_id ?? 0 ) );

        return true;
    }

    private function count_items( int $wishlist_id ): int {
        $db = titancart_db();
        return (int) $db->getField(
            "SELECT COUNT(*) FROM {$db->table('wishlist_items')} WHERE wishlist_id = ?i",
            $wishlist_id
        );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // GUEST LIFECYCLE (B158, 0.2.83)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Fold the current session's guest list into the customer's list at login.
     *
     * Hooked by WishlistModule on `wp_login` at priority 11 — AFTER
     * AccountsModule::on_wp_login (10) has created a missing tc_customers row
     * and beside CartManager::merge_on_login (10). The customer is resolved
     * from the WP user id, never from get_current_user_id() (not set yet).
     * Items the customer already has are skipped; the rest are appended in
     * the order the guest saved them until "Maximum items per wish list" is
     * reached. The guest row and its items are deleted afterwards. A customer
     * that cannot be resolved leaves the guest list intact for a later login.
     *
     * @param  int $wp_user_id
     * @return int  Items moved.
     */
    public function merge_on_login( int $wp_user_id ): int {
        $key = CartSession::get();
        if ( $key === '' ) {
            return 0;
        }
        $db    = titancart_db();
        $guest = $db->getRow(
            "SELECT * FROM {$db->table('wishlists')} WHERE customer_id = 0 AND session_key = ?s ORDER BY id ASC LIMIT 1",
            $key
        );
        if ( ! $guest ) {
            return 0;
        }

        $customer = ( new CustomerRepository() )->find_by_wp_user( $wp_user_id );
        if ( ! $customer ) {
            return 0;
        }
        $target = $this->get_or_create( (int) $customer['id'] );
        if ( empty( $target ) ) {
            return 0;
        }
        $gid = (int) $guest['id'];
        $tid = (int) $target['id'];

        $guest_items = $db->getArray(
            "SELECT product_id, variation_id, added_at FROM {$db->table('wishlist_items')} WHERE wishlist_id = ?i ORDER BY added_at ASC, id ASC",
            $gid
        );
        $have = array_map( 'intval', $db->getColumn(
            "SELECT product_id FROM {$db->table('wishlist_items')} WHERE wishlist_id = ?i",
            $tid
        ) );
        $max   = SettingsService::int( 'wishlist', 'max_wishlist_items', 50, 0 );
        $count = count( $have );
        $moved = 0;

        foreach ( $guest_items as $gi ) {
            $pid = (int) $gi['product_id'];
            if ( in_array( $pid, $have, true ) ) {
                continue;
            }
            if ( $max > 0 && $count >= $max ) {
                break;
            }
            $db->insert( 'wishlist_items', [
                'wishlist_id'  => $tid,
                'product_id'   => $pid,
                'variation_id' => $gi['variation_id'] !== null ? (int) $gi['variation_id'] : null,
                'added_at'     => (string) $gi['added_at'],
            ] );
            $have[] = $pid;
            $count++;
            $moved++;
            // Same event an interactive add fires, so listeners (Wishlist+
            // price / stock alerts) treat a merged item like a saved one.
            do_action( 'titancart_wishlist_item_added', $pid, (int) $customer['id'], $tid );
        }

        $db->delete( 'wishlist_items', [ 'wishlist_id' => $gid ] );
        $db->delete( 'wishlists', [ 'id' => $gid ] );
        self::flush_cache();

        /**
         * Fires after a guest wish list was merged into a customer's list at login.
         *
         * @param int $customer_id
         * @param int $moved        Items appended to the customer's list.
         */
        do_action( 'titancart_wishlist_merged', (int) $customer['id'], $moved );

        return $moved;
    }

    /**
     * The shopper's session key was rotated after an order (CartSession::regenerate
     * via CartManager::destroy_after_order) — move their guest list to the new key
     * so it survives a guest checkout.
     */
    public function rekey_guest_session( string $old_key, string $new_key ): void {
        if ( $old_key === '' || $new_key === '' || $old_key === $new_key ) {
            return;
        }
        titancart_db()->update(
            'wishlists',
            [ 'session_key' => $new_key ],
            [ 'customer_id' => 0, 'session_key' => $old_key ]
        );
        self::flush_cache();
    }

    /**
     * Delete guest lists with no activity for $days (daily cron). Activity =
     * the newest item's added_at, or the list's created_at when it is empty.
     * The cookie that keys them lives 30 days, so older rows are unreachable.
     *
     * @return int  Lists removed.
     */
    public function prune_guest_lists( int $days = self::GUEST_PRUNE_DAYS ): int {
        $db     = titancart_db();
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
        $ids    = array_map( 'intval', $db->getColumn(
            "SELECT w.id
               FROM {$db->table('wishlists')} w
          LEFT JOIN {$db->table('wishlist_items')} i ON i.wishlist_id = w.id
              WHERE w.customer_id = 0
           GROUP BY w.id, w.created_at
             HAVING COALESCE( MAX(i.added_at), w.created_at ) < ?s
              LIMIT 500",
            $cutoff
        ) );
        if ( empty( $ids ) ) {
            return 0;
        }
        $db->query( "DELETE FROM {$db->table('wishlist_items')} WHERE wishlist_id IN (?a)", $ids );
        $db->query( "DELETE FROM {$db->table('wishlists')} WHERE id IN (?a) AND customer_id = 0", $ids );
        self::flush_cache();
        return count( $ids );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SHARING (customers only)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Enable public sharing for a customer's wishlist and return the share URL.
     *
     * @param  int|null $customer_id
     * @return string  Public URL, or '' for a guest list (sharing needs an account).
     */
    public function enable_sharing( ?int $customer_id ): string {
        $wishlist = $this->get_or_create( $customer_id );
        if ( empty( $wishlist ) || (int) $wishlist['customer_id'] <= 0 ) {
            return '';
        }

        $key = $wishlist['share_key'] ?? null;
        if ( ! $key ) {
            // B177 (0.2.87): minted lower-case — every reader runs the key through
            // sanitize_key(), which lower-cases it; older mixed-case keys still match
            // under the table's case-insensitive collation.
            $key = strtolower( wp_generate_password( 12, false ) );
            titancart_db()->update(
                'wishlists',
                [ 'is_public' => 1, 'share_key' => $key ],
                [ 'id' => (int) $wishlist['id'] ]
            );
            self::flush_cache();
        } elseif ( (int) ( $wishlist['is_public'] ?? 0 ) !== 1 ) {
            titancart_db()->update( 'wishlists', [ 'is_public' => 1 ], [ 'id' => (int) $wishlist['id'] ] );
            self::flush_cache();
        }

        return self::share_url( (string) $key );
    }

    /**
     * The public URL for a share key (B177, 0.2.87): the My Account wish list
     * route, which exists on every store — core never creates a `/wishlist/`
     * page, so the old `home_url( '/wishlist/' )` link 404'd on core-only stores.
     */
    public static function share_url( string $share_key ): string {
        return add_query_arg( 'tc_wishlist', $share_key, home_url( '/my-account/wishlist/' ) );
    }

    /**
     * Sharing state of the owner's list for the Share / Stop sharing box (B184,
     * 0.2.87). Reads only — viewing a list no longer makes it public.
     *
     * @return array{ is_public: bool, share_url: string }
     */
    public function get_share_state( ?int $customer_id ): array {
        $wishlist = $this->find( $customer_id );
        if ( ! $wishlist || (int) $wishlist['customer_id'] <= 0 ) {
            return [ 'is_public' => false, 'share_url' => '' ];
        }
        $public = (int) ( $wishlist['is_public'] ?? 0 ) === 1 && ! empty( $wishlist['share_key'] );
        return [
            'is_public' => $public,
            'share_url' => $public ? self::share_url( (string) $wishlist['share_key'] ) : '',
        ];
    }

    /**
     * Disable public sharing for a customer's wishlist.
     *
     * @param  int|null $customer_id
     * @return void
     */
    public function disable_sharing( ?int $customer_id ): void {
        $wishlist = $this->find( $customer_id );
        if ( ! $wishlist || (int) $wishlist['customer_id'] <= 0 ) {
            return;
        }
        titancart_db()->update(
            'wishlists',
            [ 'is_public' => 0, 'share_key' => null ],
            [ 'id' => (int) $wishlist['id'] ]
        );
        self::flush_cache();
    }
}
