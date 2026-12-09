<?php
/**
 * WishlistModule — bootstrapper for Module 10: Wishlists.
 *
 * Registers:
 *   - [titancart_wishlist]  Wishlist page shortcode
 *   - "Add to Wishlist" output injected into product card template
 *   - REST routes via WishlistController
 *   - wp_localize_script for wishlist state (in_wishlist flags)
 *   - Guest lists (B158, 0.2.83): merge into the account at login, follow the
 *     cart session rotation after a guest order, daily prune of stale rows
 *
 * @package TitanCart\Modules\Wishlist
 */

namespace TitanCart\Modules\Wishlist;

use TitanCart\Storefront\TemplateLoader;
use TitanCart\Modules\Accounts\AccountManager;
use TitanCart\REST\Wishlist\WishlistController;
use TitanCart\REST\Extensions\ExtensionsController;
use TitanCart\Services\SettingsService;

defined( 'ABSPATH' ) || exit;

class WishlistModule {

    /** Daily cron that removes guest lists untouched for WishlistManager::GUEST_PRUNE_DAYS. */
    public const PRUNE_HOOK = 'titancart_wishlist_guest_prune';

    private static WishlistManager $manager;

    public static function init(): void {
        // B116 (0.2.77): with Wish List off a placed [titancart_wishlist] printed
        // as raw text — register an empty handler; the real one replaces it below.
        add_shortcode( 'titancart_wishlist', '__return_empty_string' );

        // Skip all wishlist functionality if the extension is disabled.
        if ( ! ExtensionsController::is_active( 'wishlist' ) ) {
            // B158: the guest-prune event has no handler while the extension is
            // off — drop it rather than leave a daily no-op in the cron table.
            if ( wp_next_scheduled( self::PRUNE_HOOK ) ) {
                wp_clear_scheduled_hook( self::PRUNE_HOOK );
            }
            return;
        }

        $instance      = new self();
        self::$manager = new WishlistManager();

        // Shortcode.
        add_shortcode( 'titancart_wishlist', [ $instance, 'render_wishlist' ] );

        // Inject heart button into product card output.
        add_filter( 'titancart_product_card_actions', [ $instance, 'inject_wishlist_button' ], 10, 2 );

        // Enqueue frontend script.
        add_action( 'wp_enqueue_scripts', [ $instance, 'enqueue_scripts' ] );

        // REST routes.
        add_action( 'rest_api_init', [ $instance, 'register_routes' ] );

        // B171 (0.2.86): "Remove purchased items" — on the COMMITTED signal (the
        // order is paid; titancart_order_placed fires before payment, KI-03/04),
        // after Bestsellers (10) and Gift Cards (15).
        add_action( 'titancart_order_committed', [ $instance, 'remove_purchased_items' ], 20, 3 );

        // ── Guest lists (B158, 0.2.83) ────────────────────────────────────
        // Merge at login AFTER AccountsModule::on_wp_login (10) created the
        // customer row and beside CartManager::merge_on_login (10).
        add_action( 'wp_login', [ $instance, 'on_login' ], 11, 2 );
        // A guest order rotates tc_session (CartManager::destroy_after_order);
        // the guest list follows the new key.
        add_action( 'titancart_cart_session_regenerated', [ $instance, 'on_session_regenerated' ], 10, 2 );
        // Stale guest rows (cookie dead after 30 days) — daily, like the GDPR tick.
        if ( ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
            wp_schedule_event( time() + ( 3 * HOUR_IN_SECONDS ), 'daily', self::PRUNE_HOOK );
        }
        add_action( self::PRUNE_HOOK, [ $instance, 'prune_guest_lists' ] );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // GUEST LIFECYCLE (B158)
    // ══════════════════════════════════════════════════════════════════════════

    /** wp_login @11 — fold the session's guest list into the customer's. */
    public function on_login( string $user_login, $user ): void {
        if ( ! $user instanceof \WP_User ) {
            return;
        }
        $moved = self::$manager->merge_on_login( (int) $user->ID );
        if ( $moved > 0 ) {
            titancart_log( sprintf( '[TitanCart] Wishlist: %d guest item(s) merged into the account of user #%d at login (B158).', $moved, (int) $user->ID ) );
        }
    }

    /** titancart_cart_session_regenerated — keep the guest list reachable after a guest order. */
    public function on_session_regenerated( string $old_key, string $new_key ): void {
        self::$manager->rekey_guest_session( $old_key, $new_key );
    }

    /** Daily cron handler. */
    public function prune_guest_lists(): void {
        $removed = self::$manager->prune_guest_lists();
        if ( $removed > 0 ) {
            titancart_log( sprintf( '[TitanCart] Wishlist: %d stale guest list(s) pruned (B158).', $removed ) );
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SHORTCODE: [titancart_wishlist]
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Render the wishlist page.
     *
     * @param  array $atts  Shortcode attributes.
     * @return string
     */
    public function render_wishlist( array $atts = [] ): string {
        \TitanCart\Storefront\StorefrontModule::ensure_assets(); // B157 (0.2.81): builder-meta pages
        ob_start();

        // Shared wishlist via ?tc_wishlist=<key>
        $share_key = sanitize_key( $_GET['tc_wishlist'] ?? '' );
        if ( $share_key ) {
            $wishlist = self::$manager->find_by_share_key( $share_key );
            if ( $wishlist ) {
                $db    = titancart_db();
                $owner = $db->getRow(
                    "SELECT first_name, last_name FROM {$db->table('customers')} WHERE id = ?i LIMIT 1",
                    (int) $wishlist['customer_id']
                );
                // B177 (0.2.87): the KEYED row's items, not the owner's oldest list.
                $result = self::$manager->get_items_by_list( (int) $wishlist['id'], 1, 50 );
                TemplateLoader::get( 'wishlist/wishlist.php', [
                    'items'    => $result['items'],
                    'total'    => $result['total'],
                    'owner'    => $owner,
                    'readonly' => true,
                ] );
                return (string) ob_get_clean();
            }
            // B177 (0.2.87): an unknown or withdrawn key used to fall through
            // silently to the viewer's own list; say so, then show that list.
            echo '<p class="tc-notice tc-notice--info">' . esc_html__( 'This wish list is private or no longer exists.', 'titancart-lite' ) . '</p>';
        }

        if ( ! is_user_logged_in() ) {
            $login_url = titancart_login_url();

            // B158 (0.2.83): a guest's own list while "Allow guest wish lists" is on.
            if ( WishlistManager::guests_allowed() ) {
                $page   = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state (pagination).
                $result = self::$manager->get_items( 0, $page, 20 );
                echo '<p class="tc-notice tc-notice--info">' . wp_kses_post(
                    sprintf(
                        /* translators: %s: login page URL. */
                        __( 'Your wishlist is saved in this browser for 30 days. <a href="%s">Log in or create an account</a> to keep it on every device.', 'titancart-lite' ),
                        esc_url( $login_url )
                    )
                ) . '</p>';
                TemplateLoader::get( 'wishlist/wishlist.php', [
                    'items'        => $result['items'],
                    'total'        => $result['total'],
                    'total_pages'  => $result['pages'],
                    'current_page' => $page,
                    'customer'     => null,
                    'share_url'    => '',
                    'readonly'     => false,
                ] );
                return (string) ob_get_clean();
            }

            echo '<p class="tc-notice">' . wp_kses_post(
                sprintf(
                    /* translators: %s: login page URL. */
                    __( 'Please <a href="%s">log in</a> to view your wishlist.', 'titancart-lite' ),
                    esc_url( $login_url )
                )
            ) . '</p>';
            return (string) ob_get_clean();
        }

        $acc_manager = new AccountManager();
        $customer    = $acc_manager->get_or_create_current_customer();
        if ( ! $customer ) {
            return (string) ob_get_clean();
        }

        $page   = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state (pagination), see reviewer notes §6.
        $result = self::$manager->get_items( (int) $customer['id'], $page, 20 );
        // B184 (0.2.87): viewing no longer publishes the list — sharing is the
        // Share button's opt-in (POST /wishlist/share); the box reads the state.
        $share  = self::$manager->get_share_state( (int) $customer['id'] );

        TemplateLoader::get( 'wishlist/wishlist.php', [
            'items'        => $result['items'],
            'total'        => $result['total'],
            'total_pages'  => $result['pages'],
            'current_page' => $page,
            'customer'     => $customer,
            'share_url'    => $share['share_url'],
            'is_public'    => $share['is_public'],
            'readonly'     => false,
        ] );

        return (string) ob_get_clean();
    }

    // ══════════════════════════════════════════════════════════════════════════
    // PRODUCT CARD INTEGRATION
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Append an "Add to Wishlist" heart button to product card actions output.
     *
     * This filter is applied inside templates/product/card.php via:
     *   echo apply_filters('titancart_product_card_actions', '', $product);
     *
     * @param  string $html      Existing actions HTML.
     * @param  array  $product   Product row.
     * @return string
     */
    public function inject_wishlist_button( string $html, array $product ): string {
        $product_id  = (int) ( $product['id'] ?? 0 );
        if ( ! $product_id ) {
            return $html;
        }

        // null = the current viewer: the signed-in customer, else the guest
        // session while the toggle is on (B158). A read — never creates a row.
        $in_list = self::$manager->is_in_wishlist( null, $product_id );

        $label_add    = esc_attr__( 'Add to Wishlist', 'titancart-lite' );
        $label_remove = esc_attr__( 'Remove from Wishlist', 'titancart-lite' );
        $active_class = $in_list ? ' tc-wishlist-toggle--active' : '';

        $button = sprintf(
            '<button class="tc-wishlist-toggle%s"
                     data-product-id="%d"
                     data-in-list="%s"
                     aria-label="%s"
                     title="%s">
                 <svg width="18" height="18" viewBox="0 0 18 18" fill="%s" stroke="currentColor"
                      stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                     <path d="M9 15.5S2 11 2 6a4 4 0 0 1 7-2.7A4 4 0 0 1 16 6c0 5-7 9.5-7 9.5z"/>
                 </svg>
             </button>',
            esc_attr( $active_class ),
            $product_id,
            $in_list ? 'true' : 'false',
            $in_list ? $label_remove : $label_add,
            $in_list ? $label_remove : $label_add,
            $in_list ? 'currentColor' : 'none'
        );

        return $html . $button;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SCRIPTS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Enqueue the wishlist AJAX script on storefront pages.
     */
    public function enqueue_scripts(): void {
        if ( is_admin() ) {
            return;
        }

        $wl_file = TITANCART_PATH . 'assets/js/wishlist.js';
        wp_enqueue_script(
            'titancart-wishlist',
            TITANCART_ASSETS_URL . 'js/wishlist.js',
            [],
            file_exists( $wl_file ) ? filemtime( $wl_file ) : TITANCART_VERSION,
            true
        );

        $customer_id = 0;
        if ( is_user_logged_in() ) {
            $acc_manager = new AccountManager();
            $customer    = $acc_manager->get_current_customer();
            $customer_id = $customer ? (int) $customer['id'] : 0;
        }

        wp_localize_script( 'titancart-wishlist', 'titancartWishlist', [
            'restUrl'    => esc_url_raw( rest_url( 'titancart/v1/wishlist' ) ),
            'nonce'      => wp_create_nonce( 'wp_rest' ),
            'customerId' => $customer_id,
            'loginUrl'   => titancart_login_url(),
            'isLoggedIn' => is_user_logged_in(),
            'allowGuest' => WishlistManager::guests_allowed(), // B158 (0.2.83)
            'i18n'       => [
                'addToWishlist'      => __( 'Add to Wishlist', 'titancart-lite' ),
                'removeFromWishlist' => __( 'Remove from Wishlist', 'titancart-lite' ),
                'loginRequired'      => __( 'Please log in to save items to your wishlist.', 'titancart-lite' ),
            ],
        ] );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // REST ROUTES
    // ══════════════════════════════════════════════════════════════════════════

    public function register_routes(): void {
        ( new WishlistController() )->register_routes();
    }

    // ══════════════════════════════════════════════════════════════════════════
    // HOOK: titancart_order_committed — remove purchased items from wishlist
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Once an order is paid, remove its products from the customer's wish list
     * so they don't linger as "already bought" items. Behind Wish List →
     * "Remove purchased items" (default off — B171, 0.2.86; the method existed
     * since the module shipped but nothing ever called it).
     *
     * Reads the order's line items from tc_order_items: the committed signal's
     * deferred path (Stripe requires_action, PayPal) passes an empty $totals.
     *
     * @param int   $order_id   The paid order ID.
     * @param array $order_data Order metadata (customer_id …) — may be partial.
     * @param array $totals     Cart totals — EMPTY on the deferred path; unused.
     */
    public function remove_purchased_items( int $order_id, array $order_data, array $totals ): void {
        if ( ! SettingsService::bool( 'wishlist', 'remove_purchased_items', false ) ) {
            return;
        }
        $db          = titancart_db();
        $customer_id = (int) ( $order_data['customer_id'] ?? 0 );
        if ( ! $customer_id ) {
            $customer_id = (int) $db->getField(
                "SELECT customer_id FROM {$db->table('orders')} WHERE id = ?i LIMIT 1",
                $order_id
            );
        }
        if ( ! $customer_id ) {
            return; // Guest — no persistent wishlist to clean.
        }

        $product_ids = $db->getColumn(
            "SELECT DISTINCT product_id FROM {$db->table('order_items')} WHERE order_id = ?i AND product_id > 0",
            $order_id
        );
        foreach ( $product_ids as $pid ) {
            $pid = (int) $pid;
            if ( $pid && self::$manager->is_in_wishlist( $customer_id, $pid ) ) {
                self::$manager->remove_item( $customer_id, $pid );
            }
        }
    }
}
