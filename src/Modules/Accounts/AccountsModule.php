<?php
/**
 * AccountsModule — bootstrapper for Module 10: Customer Accounts.
 *
 * Registers:
 *   - [titancart_account]     My Account shortcode (login + sub-pages)
 *   - WP hooks for customer sync (user_register, wp_login)
 *   - tc_account_page query var (rewrite rules live in StorefrontModule)
 *   - REST routes via AccountController
 *
 * @package TitanCart\Modules\Accounts
 */

namespace TitanCart\Modules\Accounts;

use TitanCart\Storefront\TemplateLoader;
use TitanCart\Storefront\StorefrontModule;
use TitanCart\REST\Accounts\AccountController;

defined( 'ABSPATH' ) || exit;

class AccountsModule {

    private static AccountManager $manager;

    public static function init(): void {
        $instance       = new self();
        self::$manager  = new AccountManager();

        // Shortcode.
        add_shortcode( 'titancart_account', [ $instance, 'render_account' ] );

        // WP user sync hooks.
        add_action( 'user_register',     [ $instance, 'on_user_register' ], 10, 1 );
        add_action( 'wp_login',          [ $instance, 'on_wp_login' ],      10, 2 );
        add_action( 'delete_user',       [ $instance, 'on_user_deleted' ],  10, 1 );

        // B148 (S566): a [titancart_account] host page runs the login / register
        // POST before the theme sends output (see process_auth_post()).
        add_action( 'template_redirect', [ $instance, 'maybe_handle_shortcode_auth_post' ] );

        // tc_account_page query var (the /my-account/ rewrite rules live in
        // StorefrontModule::register_extra_rewrite_rules — B92-3, S555).
        add_filter( 'query_vars',        [ $instance, 'add_query_vars' ] );

        // Order stats — keep customer aggregate counters in sync. On COMMIT, not
        // placement (KI-04): a declined order must not inflate a customer's order
        // count / total spent. Exactly-once is guaranteed by the commit transient.
        add_action( 'titancart_order_committed', [ $instance, 'on_order_committed' ], 10, 3 );

        // REST routes.
        add_action( 'rest_api_init', [ $instance, 'register_routes' ] );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SHORTCODE: [titancart_account]
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * B148 (S566): the My Account login + register POST handlers, moved out of
     * account/dashboard.php so a [titancart_account] host page can run them at
     * `template_redirect` — before the theme sends any output. Inside the_content
     * a wp_safe_redirect() or the auth cookie lands after the headers and is
     * lost. The /my-account/ route calls this from its template, which runs
     * before get_header(). Memoised per request: the shortcode path has already
     * run it by the time the template renders and must not run it twice (a
     * second wp_signon() failure would count against the lockout again).
     *
     * @param  string $base The account page URL (success fallback target).
     * @return array{login_error:string,register_error:string,register_success:string,login_target:string}
     */
    public static function process_auth_post( string $base ): array {
        static $result = null;
        if ( $result !== null ) {
            return $result;
        }
        $login_error      = '';
        $register_error   = '';
        $register_success = '';

        // B148 (S566): every "Log in" link in the store (titancart_login_url()) arrives
        // with ?redirect_to=<where the customer was>. The route form never honoured it
        // (only the retired shortcode template did) — validated against this site.
        $tc_login_target = $base;
        if ( isset( $_GET['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated by wp_validate_redirect()
            $tc_login_target = wp_validate_redirect( esc_url_raw( wp_unslash( (string) $_GET['redirect_to'] ) ), $base );
        }

        // ── Login POST handler ──────────────────────────────────────────────────
        $tc_login_ok = ! empty( $_POST['tc_login_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tc_login_nonce'] ) ), 'tc_login' ); // WP.org R1 🅱2: sanitize nonce input.
        if ( $tc_login_ok && ! \TitanCart\Extensions\RecaptchaExtension::passes( 'login' ) ) {
            $login_error = __( 'Verification failed. Please try again.', 'titancart-lite' ); // B131: provider-neutral
            $tc_login_ok = false;
        }
        if ( $tc_login_ok ) {
            $creds = [
                'user_login'    => sanitize_text_field( wp_unslash( $_POST['tc_email'] ?? '' ) ),
                'user_password' => wp_unslash( $_POST['tc_password'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords must not be sanitized (would corrupt legitimate characters); consumed only by wp_signon().
                'remember'      => ! empty( $_POST['tc_remember'] ),
            ];
            $login = wp_signon( $creds, is_ssl() );
            if ( ! is_wp_error( $login ) ) {
                // B88 (S555): disabled / banned customers are refused inside wp_signon()
                // by CustomerLoginGate (authenticate filter) — no post-login status check.
                wp_safe_redirect( $tc_login_target );
                exit;
            } else {
                $login_error = wp_strip_all_tags( $login->get_error_message() ); // B99 (S556): WP core wraps "Error:" in <strong>
            }
        }

        // ── Register POST handler ───────────────────────────────────────────────
        //
        // Two distinct nonce paths to defend against the order-received account-squat
        // vector (P1 #4 from security scan):
        //
        //   1. Bound path — order-received form. The form generates its nonce with
        //      action `tc_register_for_<sha256(billing_email)>`. The handler computes
        //      the hash of the SUBMITTED email and verifies the nonce against that
        //      bound action. If an attacker substitutes a different email after the
        //      page renders, the recomputed hash won't match the nonce and verification
        //      fails — they can no longer auto-prefill someone else's email and squat
        //      the account.
        //
        //   2. Generic path — /my-account/ register form. User types their own email,
        //      so the form uses the legacy `tc_register` action. This is the standard
        //      open-registration flow and behaves as before. (Hardening this further
        //      requires sending a confirmation email — out of scope for this triage,
        //      tracked as a follow-up.)
        $tc_reg_token_post = isset( $_POST['tc_reg_email_token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['tc_reg_email_token'] ) ) : ''; // WP.org R1 🅱2: sanitized (sha256 hex — sanitize_text_field is shape-preserving; length+hash_equals gates below).
        $tc_reg_email_post = sanitize_email( wp_unslash( $_POST['tc_reg_email'] ?? '' ) );

        $tc_reg_nonce_ok = false;
        if ( ! empty( $_POST['tc_register_nonce'] ) ) {
            if ( $tc_reg_token_post !== '' ) {
                // Bound path — recompute the hash and verify both that the supplied
                // token matches the submitted email AND that the nonce was issued for
                // that exact bound action. Both gates must pass.
                $tc_reg_expected_token = hash( 'sha256', strtolower( trim( $tc_reg_email_post ) ) );
                $tc_reg_token_match    = ( strlen( $tc_reg_token_post ) === 64
                                          && hash_equals( $tc_reg_expected_token, $tc_reg_token_post ) );
                if ( $tc_reg_token_match
                     && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tc_register_nonce'] ) ), 'tc_register_for_' . $tc_reg_expected_token ) // WP.org R1 🅱2: sanitize nonce input.
                ) {
                    $tc_reg_nonce_ok = true;
                }
            } else {
                // Generic path — legacy open-registration flow.
                if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tc_register_nonce'] ) ), 'tc_register' ) ) { // WP.org R1 🅱2: sanitize nonce input.
                    $tc_reg_nonce_ok = true;
                }
            }
        }

        if ( $tc_reg_nonce_ok && ! \TitanCart\Extensions\RecaptchaExtension::passes( 'register' ) ) {
            $register_error = __( 'Verification failed. Please try again.', 'titancart-lite' ); // B131: provider-neutral
            $tc_reg_nonce_ok = false;
        }

        if ( $tc_reg_nonce_ok ) {
            $reg_data = [
                'email'      => $tc_reg_email_post,
                'password'   => wp_unslash( $_POST['tc_reg_password'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords must not be sanitized; hashed by AccountManager::register().
                'first_name' => sanitize_text_field( wp_unslash( $_POST['tc_reg_first'] ?? '' ) ),
                'last_name'  => sanitize_text_field( wp_unslash( $_POST['tc_reg_last'] ?? '' ) ),
                'phone'      => sanitize_text_field( wp_unslash( $_POST['tc_reg_phone'] ?? '' ) ),
                'company'    => sanitize_text_field( wp_unslash( $_POST['tc_reg_company'] ?? '' ) ),
                'usergroup_id' => absint( $_POST['tc_reg_group'] ?? 0 ),
                'referral_code' => sanitize_text_field( wp_unslash( $_POST['tc_reg_referral'] ?? '' ) ), // B148 (S566)
                // Custom (non-system) contact fields — extracted from any tc_cf_<id>
                // inputs admin has wired via the Customer Fields page (S127.C-1).
                'custom_fields' => ( new \TitanCart\Modules\Accounts\CustomerFieldsManager() )->extract_submitted( $_POST ),
            ];
            if ( wp_unslash( $_POST['tc_reg_password'] ?? '' ) !== wp_unslash( $_POST['tc_reg_confirm'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- equality check only; passwords must not be sanitized.
                $register_error = __( 'Passwords do not match.', 'titancart-lite' );
            } else {
                $mgr    = new \TitanCart\Modules\Accounts\AccountManager();
                $result = $mgr->register( $reg_data );
                if ( is_wp_error( $result ) ) {
                    $register_error = $result->get_error_message();
                } else {
                    // Newsletter opt-in (Phase 5 block B, S241) — enrol the new account into
                    // any "Show on registration" lists they ticked. Validated against active
                    // + show_on_registration lists (anti-spoof), source 'registration', double
                    // opt-in still applies. Best-effort: wrapped so a subscribe hiccup can never
                    // block account creation or the redirect. Fires before BOTH the
                    // admin-activate and the auto-login/redirect branches below.
                    // class_exists: Lite strips the Newsletters module (R1 §🅰) — the
                    // opt-in checkboxes don't render there either; whole block skips.
                    if (
                        class_exists( \TitanCart\Modules\Newsletters\NewsletterManager::class )
                        && \TitanCart\REST\Extensions\ExtensionsController::is_active( 'newsletters' )
                        && \TitanCart\Services\SettingsService::bool( 'newsletters', 'show_subscribe_registration', true )
                    ) {
                        $tc_reg_optin = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['newsletter_optin'] ?? [] ) ); // WP.org R1 🅱2: unslash+sanitize; intval-mapped below.
                        if ( ! is_array( $tc_reg_optin ) ) {
                            $tc_reg_optin = [ $tc_reg_optin ];
                        }
                        $tc_reg_optin = array_values( array_unique( array_filter( array_map( 'intval', $tc_reg_optin ) ) ) );
                        if ( ! empty( $tc_reg_optin ) ) {
                            try {
                                global $wpdb;
                                $tc_reg_eligible = array_map( 'intval', (array) $wpdb->get_col(
                                    "SELECT id FROM {$wpdb->prefix}tc_subscriber_lists
                                     WHERE status = 'active' AND show_on_registration = 1"
                                ) );
                                $tc_reg_target = array_values( array_intersect( $tc_reg_optin, $tc_reg_eligible ) );
                                if ( ! empty( $tc_reg_target ) ) {
                                    ( new \TitanCart\Modules\Newsletters\NewsletterManager() )->create_subscriber( [
                                        'email'      => $tc_reg_email_post,
                                        'first_name' => sanitize_text_field( wp_unslash( $_POST['tc_reg_first'] ?? '' ) ),
                                        'last_name'  => sanitize_text_field( wp_unslash( $_POST['tc_reg_last'] ?? '' ) ),
                                        'status'     => 'active',
                                        'source'     => 'registration',
                                        'ip_address' => titancart_client_ip(), // WP.org R1 🅱2: validated capture.
                                        'list_ids'   => $tc_reg_target,
                                        'consent'    => true, // B170 (S570): the tick re-activates an address that opted out earlier.
                                    ] );
                                }
                            } catch ( \Throwable $e ) {
                                \TitanCart\Core\LogService::warning( 'newsletters', 'registration_optin', 'Registration newsletter opt-in failed: ' . $e->getMessage() );
                            }
                        }
                    }

                    $admin_activate = \TitanCart\Services\SettingsService::bool( 'general', 'customers_admin_activate', false );
                    if ( $admin_activate ) {
                        $register_success = __( 'Your account has been created and is pending admin approval. You will be notified once it is activated.', 'titancart-lite' );
                    } else {
                        $tc_signon = wp_signon( [ 'user_login' => $reg_data['email'], 'user_password' => $reg_data['password'], 'remember' => true ], is_ssl() );
                        // B88 (S555): honour the gate's answer instead of discarding it.
                        if ( is_wp_error( $tc_signon ) && $tc_signon->get_error_code() === 'tc_account_disabled' ) {
                            $register_success = __( 'Your account has been created and is awaiting approval.', 'titancart-lite' );
                        } elseif ( is_wp_error( $tc_signon ) ) {
                            $register_error = wp_strip_all_tags( $tc_signon->get_error_message() ); // B99 (S556)
                        } else {
                            wp_safe_redirect( $tc_login_target );
                            exit;
                        }
                    }
                }
            }
        }

        $result = [
            'login_error'      => (string) $login_error,
            'register_error'   => (string) $register_error,
            'register_success' => (string) $register_success,
            'login_target'     => (string) $tc_login_target,
        ];
        return $result;
    }

    /**
     * B148 (S566): run the auth POST for a shortcode host page before output
     * starts (see process_auth_post()). The route is left to its template
     * (core's and the Marketplace override both call the same method).
     */
    public function maybe_handle_shortcode_auth_post(): void {
        if ( empty( $_POST['tc_login_nonce'] ) && empty( $_POST['tc_register_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check; the handler verifies
            return;
        }
        if ( get_query_var( 'tc_account' ) || ! is_singular() ) {
            return;
        }
        // B157 (0.2.81): no has_shortcode() test — a page builder that keeps its
        // layout in post meta never matches it, and the nonce the form carries is
        // the proof it is ours (process_auth_post() verifies it; a forged POST to
        // any other page does what wp-login.php would: sign in and redirect).
        // B156 (0.2.81): the host page is the base, so a login or registration
        // without ?redirect_to= stays on the merchant's page (was the route).
        $post = get_post();
        $base = $post ? (string) get_permalink( $post ) : '';
        self::process_auth_post( $base !== '' ? $base : home_url( '/my-account/' ) );
    }

    /**
     * B156 (0.2.81): the sections [titancart_account] can serve on a host page
     * (?tc_account_page=<slug>). Every other slug — an extension's section
     * (subscriptions, raffles, licenses, the Marketplace vendor tools) — still
     * lives on the /my-account/<slug>/ route, and the account links keep
     * sending the customer there (templates/account/dashboard.php $acct_url,
     * the Marketplace's tcmp_account_url()). An extension whose section
     * renders through `titancart_account_section` with no route-only assets
     * can add its slug here with the filter and its link stays on the page.
     *
     * @return string[]
     */
    public static function shortcode_sections(): array {
        return (array) apply_filters( 'titancart_account_shortcode_sections', [ 'dashboard', 'orders', 'order-detail', 'addresses', 'profile', 'groups', 'wishlist', 'rewards', 'downloads' ] );
    }

    /**
     * Render the My Account area.
     * Shows login/register for guests; the requested sub-page for users.
     *
     * @param  array $atts  Shortcode attributes (unused).
     * @return string  HTML output.
     */
    public function render_account( array $atts = [] ): string {
        // B148 (S566, KI-172): EVERY branch renders account/dashboard.php — the
        // template the /my-account/ route uses — so the host page gets the
        // #tc-account wrapper that account.css scopes every rule to. Until
        // 0.2.80 the logged-out branch (login-register.php) and the orders /
        // order-detail / addresses / profile sub-pages rendered wrapper-less
        // templates and showed up unstyled; only the dashboard branch had been
        // routed this way (B92-1a, S555). is_shortcode skips get_header() /
        // get_footer() — the host page prints its own.
        StorefrontModule::ensure_assets( 'account' ); // B157 (0.2.81): builder-meta pages
        $sub_page = get_query_var( 'tc_account_page', '' )
            ?: sanitize_key( $_GET['tc_account_page'] ?? 'dashboard' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state

        // F49 (S556): groups. The template serves wishlist / rewards / downloads
        // too and guards each against a disabled extension itself.
        if ( ! in_array( $sub_page, self::shortcode_sections(), true ) ) {
            $sub_page = 'dashboard';
        }

        // order-detail = the orders section with a ?view=<id> (the route's own
        // convention); the pre-0.2.80 ?tc_order=<id> link form still resolves.
        $section = $sub_page === 'order-detail' ? 'orders' : $sub_page;
        $view    = $sub_page === 'order-detail'
            ? absint( $_GET['tc_order'] ?? 0 ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state
            : absint( $_GET['view'] ?? 0 );    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state

        $data = StorefrontModule::build_template_data( 'tc_account', [ 'section' => $section, 'view' => $view ] );

        ob_start();
        TemplateLoader::get( 'account/dashboard.php', array_merge( $data, [
            'section'      => $section,
            'is_shortcode' => true,
        ] ) );
        return (string) ob_get_clean();
    }

    // ══════════════════════════════════════════════════════════════════════════
    // WP USER SYNC HOOKS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * When a WP user registers (via any mechanism), create a tc_customers row.
     *
     * @param  int $wp_user_id
     */
    public function on_user_register( int $wp_user_id ): void {
        // Skip if a record already exists.
        $repo = new CustomerRepository();
        if ( $repo->find_by_wp_user( $wp_user_id ) ) {
            return;
        }

        $user = get_userdata( $wp_user_id );
        if ( ! $user ) {
            return;
        }

        // Note: stale soft-deleted rows holding this email are auto-freed by
        // CustomerRepository::create() before the INSERT runs (see that
        // method's docblock for why). No special handling needed here.
        $repo->create( [
            'wp_user_id' => $wp_user_id,
            'email'      => $user->user_email,
            'first_name' => $user->first_name ?: '',
            'last_name'  => $user->last_name  ?: '',
            'status'     => 'active',
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ] );
    }


    /**
     * On login: ensure tc_customers row exists (handles pre-TitanCart users).
     *
     * @param  string    $username
     * @param  \WP_User  $wp_user
     */
    public function on_wp_login( string $username, \WP_User $wp_user ): void {
        // B88-10b (S555): Administrators list reads this meta (MySQL datetime, site time).
        update_user_meta( $wp_user->ID, 'last_login', current_time( 'mysql' ) );

        $repo = new CustomerRepository();
        if ( ! $repo->find_by_wp_user( $wp_user->ID ) ) {
            $repo->create( [
                'wp_user_id' => $wp_user->ID,
                'email'      => $wp_user->user_email,
                'first_name' => $wp_user->first_name ?: '',
                'last_name'  => $wp_user->last_name  ?: '',
                'status'     => 'active',
                'created_at' => current_time( 'mysql' ),
                'updated_at' => current_time( 'mysql' ),
            ] );
        }
    }

    /**
     * Soft-delete customer record when WP user is deleted.
     *
     * @param  int $wp_user_id
     */
    public function on_user_deleted( int $wp_user_id ): void {
        $repo     = new CustomerRepository();
        $customer = $repo->find_by_wp_user( $wp_user_id );
        if ( $customer ) {
            $repo->soft_delete( (int) $customer['id'] );
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // ORDER PLACED HOOK
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Update customer order stats once an order's payment commits.
     *
     * Reads customer_id + total off the PERSISTED order row by id rather than the
     * event $totals — the async/3DS commit dispatch passes an empty $totals (which
     * would record a $0 spend). Exactly-once per order is guaranteed by the
     * commit transient (see CheckoutManager), so no extra idempotency guard.
     *
     * @param  int   $order_id
     * @param  array $order_data
     * @param  array $totals      Empty on the deferred (Stripe Elements) path.
     */
    public function on_order_committed( int $order_id, array $order_data = [], array $totals = [] ): void {
        if ( $order_id <= 0 ) {
            return;
        }
        $db    = titancart_db();
        $order = $db->getRow(
            "SELECT customer_id, total FROM {$db->table('orders')} WHERE id = ?i LIMIT 1",
            $order_id
        );
        if ( ! $order ) {
            return;
        }
        $customer_id = (int) ( $order['customer_id'] ?? 0 );
        if ( ! $customer_id ) {
            return;
        }
        $repo = new CustomerRepository();
        $repo->increment_order_stats( $customer_id, (float) ( $order['total'] ?? 0 ) );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // REWRITE RULES
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Expose tc_account_page to WP's query var system.
     *
     * @param  array $vars
     * @return array
     */
    public function add_query_vars( array $vars ): array {
        $vars[] = 'tc_account_page';
        return $vars;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // REST ROUTES
    // ══════════════════════════════════════════════════════════════════════════

    public function register_routes(): void {
        ( new AccountController() )->register_routes();
        ( new \TitanCart\REST\CustomersController() )->register_routes();
    }
}
