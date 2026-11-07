<?php
/**
 * CustomerLoginGate — refuses sign-in for disabled / banned customers.
 *
 * tc_customers.status is one of 'active', 'disabled', 'banned':
 *
 *   Disabled — pending approval (General Settings → "Administrator must
 *              activate new user accounts" starts every new customer here)
 *              or deactivated by the merchant on the Customers page.
 *   Banned   — suspended by the merchant.
 *
 * Both are refused at EVERY sign-in path — wp-login.php, the My Account
 * login form, the shortcode login form, social sign-in and Application
 * Passwords — because they all run (or, for social sign-in, explicitly call)
 * the same check. When a merchant moves an account to Disabled or Banned,
 * every open session of that customer is ended immediately, so the status
 * change is not deferred until the next sign-in.
 *
 * Administrators (`manage_options`) are exempt: a merchant can never lock
 * themselves out of their own store through a tc_customers row.
 *
 * Before B88 (S555) only the My Account login form read 'disabled' — after
 * wp_signon() had already minted the cookie — and nothing read 'banned'.
 *
 * @package TitanCart\Modules\Accounts
 */

namespace TitanCart\Modules\Accounts;

defined( 'ABSPATH' ) || exit;

final class CustomerLoginGate {

    /**
     * Wire the gate. Called once from the plugin boot.
     *
     * Priority 40 on `authenticate`: after WordPress' own credential checks
     * (20, which also covers Application Passwords) and the IP lockouts at
     * 30, so a wrong password or a locked-out IP is reported first and the
     * status lookup only runs for a user who would otherwise be let in.
     */
    public static function init(): void {
        add_filter( 'authenticate', [ self::class, 'gate_authenticate' ], 40, 1 );
        add_action( 'titancart_customer_status_changed', [ self::class, 'on_status_changed' ], 10, 3 );
    }

    /**
     * Why this WordPress user may not sign in, or null when they may.
     *
     * Used by the `authenticate` filter and called directly by the social
     * sign-in handler, which mints its cookie without `authenticate`.
     *
     * @param  int $wp_user_id
     * @return \WP_Error|null  Code 'tc_account_disabled' or 'tc_account_banned'.
     */
    public static function blocked_reason( int $wp_user_id ): ?\WP_Error {
        if ( $wp_user_id <= 0 || user_can( $wp_user_id, 'manage_options' ) ) {
            return null;
        }

        // B88 (S555): no tc_customers row (pre-TitanCart WP user) = not blocked;
        // the row is created 'active' on first login.
        $customer = ( new CustomerRepository() )->find_by_wp_user( $wp_user_id );
        $status   = (string) ( $customer['status'] ?? '' );

        if ( $status === 'disabled' ) {
            return new \WP_Error(
                'tc_account_disabled',
                __( 'Your account is pending approval or has been deactivated.', 'titancart-lite' )
            );
        }
        if ( $status === 'banned' ) {
            return new \WP_Error(
                'tc_account_banned',
                __( 'Your account has been suspended.', 'titancart-lite' )
            );
        }
        return null;
    }

    /**
     * `authenticate` filter: replace an authenticated user with the refusal.
     *
     * @param  \WP_User|\WP_Error|null $user
     * @return \WP_User|\WP_Error|null
     */
    public static function gate_authenticate( $user ) {
        if ( $user instanceof \WP_User ) {
            return self::blocked_reason( (int) $user->ID ) ?? $user;
        }
        return $user;
    }

    /**
     * `titancart_customer_status_changed`: end every open session of a
     * customer who was just disabled or banned.
     *
     * @param int    $customer_id tc_customers.id
     * @param string $old
     * @param string $new
     */
    public static function on_status_changed( int $customer_id, string $old, string $new ): void {
        if ( $new !== 'disabled' && $new !== 'banned' ) {
            return;
        }

        $customer   = ( new CustomerRepository() )->find( $customer_id );
        $wp_user_id = (int) ( $customer['wp_user_id'] ?? 0 );

        if ( $wp_user_id <= 0 || user_can( $wp_user_id, 'manage_options' ) ) {
            return;
        }

        // B88 (S555): destroys every session token (all devices); the cookie
        // the customer still holds no longer validates on the next request.
        \WP_Session_Tokens::get_instance( $wp_user_id )->destroy_all();
    }
}
