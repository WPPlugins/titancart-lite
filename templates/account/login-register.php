<?php
/**
 * Template: account/login-register.php
 *
 * Shown when a guest visits the [titancart_account] shortcode page.
 * Two panels: Login (left) and Register (right).
 *
 * Available variables:
 *   $redirect — URL to return to after login/registration
 *
 * Override: copy to your-theme/titancart/account/login-register.php
 *
 * @package TitanCart
 */
defined( 'ABSPATH' ) || exit;

// B96 (S556): the password forms read Settings → Security → Minimum password length (floor 6) instead of a hard-coded 6.
$_tc_min_pw = max( 6, \TitanCart\Services\SettingsService::int( 'security', 'min_password_length', 6 ) );

// Resolve redirect target. Caller (AccountsModule::render_account) normally
// passes a validated $redirect; if this template is loaded by some other
// surface, fall back to the same query-string contract before settling on
// /my-account/. NEVER use get_permalink() — global $post may be stale.
if ( ! empty( $redirect ) ) {
    $redirect_url = esc_url( (string) $redirect );
} else {
    $requested = isset( $_GET['redirect_to'] )
        ? esc_url_raw( wp_unslash( (string) $_GET['redirect_to'] ) )
        : '';
    $fallback  = home_url( '/my-account/' );
    $resolved  = $requested
        ? wp_validate_redirect( $requested, $fallback )
        : $fallback;
    $redirect_url = esc_url( $resolved );
}

// Handle registration form submission.
$reg_error   = '';
$reg_success = '';

// Registration form settings.
$_quick_reg     = \TitanCart\Services\SettingsService::bool( 'general', 'customers_quick_registration', true );
// Default TRUE — the schema seeds the setting on, and dashboard.php reads it the
// same way; a different default here hid the dropdown until first save (KI-163).
$_allow_group   = \TitanCart\Services\SettingsService::bool( 'general', 'customers_allow_group_signup', true );
$_signup_groups = [];
if ( $_allow_group ) {
    // F49 (S556): one query for both register forms AND AccountManager::register()
    // — active groups whose sign-up mode is 'open', never Guest / Vendors, never a
    // group a paid subscription plan grants. Apply-for groups live under
    // My Account → Customer Groups once the customer is signed in.
    $_signup_groups = ( new \TitanCart\Modules\Accounts\UsergroupRepository() )->signup_groups();
}

// Custom contact-section fields configured via Customer Fields admin page
// (S127.C-1). The manager loads visible non-system fields and renders them
// dynamically below. Submitted values are extracted from $_POST so they
// survive a validation-failure re-render.
$_fields_manager   = new \TitanCart\Modules\Accounts\CustomerFieldsManager();
$_submitted_fields = $_fields_manager->extract_submitted( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only sticky-form extraction (sanitized per element inside the seam, #631); the only write path below is gated by check_admin_referer('tc_register').

// Referral code capture (S277, #5 / KI-13). Pre-fill from a validation re-render
// ($_POST) or a shared ?ref= deep-link. The field is shown when the store runs an
// active referral rule, OR whenever a code is already in hand (so a shared link
// always surfaces it even if the program is paused). Attribution is captured
// server-side in AccountManager::register() regardless of whether the field shows.
$_ref_prefill = '';
if ( isset( $_POST['reg_referral_code'] ) ) {
    $_ref_prefill = sanitize_text_field( wp_unslash( $_POST['reg_referral_code'] ) );
} elseif ( isset( $_GET['ref'] ) ) {
    $_ref_prefill = sanitize_text_field( wp_unslash( $_GET['ref'] ) );
}
$_show_referral = ( $_ref_prefill !== '' );
if ( ! $_show_referral && \TitanCart\REST\Extensions\ExtensionsController::is_active( 'rewards' ) ) {
    $_ref_db        = titancart_db();
    $_show_referral = (int) $_ref_db->getField(
        "SELECT COUNT(*) FROM {$_ref_db->table('reward_point_rules')} WHERE event = 'referral' AND status = 'active'"
    ) > 0;
}

$tc_lr_reg_ok = ! empty( $_POST['tc_register'] ) && check_admin_referer( 'tc_register' );
if ( $tc_lr_reg_ok && ! \TitanCart\Extensions\RecaptchaExtension::passes( 'register' ) ) {
    $reg_error = __( 'Verification failed. Please try again.', 'titancart-lite' ); // B131: provider-neutral
    $tc_lr_reg_ok = false;
}
if ( $tc_lr_reg_ok ) {
    $manager = new \TitanCart\Modules\Accounts\AccountManager();
    $reg_data = [
        'email'         => sanitize_email( wp_unslash( $_POST['reg_email']      ?? '' ) ),
        'password'      => wp_unslash( $_POST['reg_password'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords must not be sanitized; hashed by AccountManager::register().
        'first_name'    => sanitize_text_field( wp_unslash( $_POST['reg_first_name'] ?? '' ) ),
        'last_name'     => sanitize_text_field( wp_unslash( $_POST['reg_last_name']  ?? '' ) ),
        'referral_code' => sanitize_text_field( wp_unslash( $_POST['reg_referral_code'] ?? '' ) ),
        'custom_fields' => $_submitted_fields,
    ];
    if ( ! $_quick_reg ) {
        $reg_data['phone']   = sanitize_text_field( wp_unslash( $_POST['reg_phone']   ?? '' ) );
        $reg_data['company'] = sanitize_text_field( wp_unslash( $_POST['reg_company'] ?? '' ) );
    }
    if ( $_allow_group && ! empty( $_POST['reg_usergroup'] ) ) {
        $reg_data['usergroup_id'] = absint( $_POST['reg_usergroup'] );
    }
    $result = $manager->register( $reg_data );

    if ( is_wp_error( $result ) ) {
        $reg_error = wp_strip_all_tags( $result->get_error_message() ); // B99 (S556): WP core wraps "Error:" in <strong>
    } else {
        // Auto-login and redirect.
        $user       = get_user_by( 'email', sanitize_email( wp_unslash( $_POST['reg_email'] ?? '' ) ) );
        $tc_blocked = $user ? \TitanCart\Modules\Accounts\CustomerLoginGate::blocked_reason( (int) $user->ID ) : null;
        if ( $user && ! $tc_blocked ) {
            wp_set_current_user( $user->ID );
            wp_set_auth_cookie( $user->ID );
            wp_safe_redirect( $redirect_url );
            exit;
        }
        // B88 (S555): no auto-login for a customer awaiting approval — this path
        // mints the cookie directly and never runs the `authenticate` filter.
        if ( $tc_blocked && $tc_blocked->get_error_code() === 'tc_account_disabled' ) {
            $reg_success = __( 'Your account has been created and is awaiting approval.', 'titancart-lite' );
        } elseif ( $tc_blocked ) {
            $reg_error = wp_strip_all_tags( $tc_blocked->get_error_message() ); // B99 (S556)
        } else {
            $reg_success = __( 'Account created! You can now log in.', 'titancart-lite' );
        }
    }
}
?>

<div class="tc-account-auth">

    <!-- ── Login ──────────────────────────────────────────────────────────── -->
    <div class="tc-auth-panel tc-auth-panel--login">
        <h2 class="tc-auth-panel__title"><?php esc_html_e( 'Sign In', 'titancart-lite' ); ?></h2>

        <?php
        // B138 (S565): this form posts to wp-login.php; a failed login used to
        // strand the visitor on WordPress's login screen. AccountsModule now
        // bounces every failure back here with ?tc_login_error=<code>; the code
        // is mapped to a fixed sentence — never echoed.
        if ( ! empty( $_GET['tc_login_error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $_tc_login_code = sanitize_key( wp_unslash( (string) $_GET['tc_login_error'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ( $_tc_login_code === 'tc_recaptcha_failed' ) {
                $_tc_login_msg = __( 'Verification failed. Please try again.', 'titancart-lite' ); // B131: provider-neutral
            } elseif ( in_array( $_tc_login_code, [ 'tc_login_locked', 'tc_ip_blocked' ], true ) ) {
                $_tc_login_msg = __( 'Too many failed attempts. Please wait a few minutes and try again.', 'titancart-lite' );
            } else {
                $_tc_login_msg = __( 'Incorrect email or password.', 'titancart-lite' );
            }
        ?>
            <div class="tc-notice tc-notice--error">
                <?php echo esc_html( $_tc_login_msg ); ?>
            </div>
        <?php endif; ?>

        <form class="tc-form" method="post" action="<?php echo esc_url( wp_login_url( $redirect_url ) ); ?>">
            <div class="tc-form__row">
                <label for="tc-login-email"><?php esc_html_e( 'Email Address', 'titancart-lite' ); ?></label>
                <input id="tc-login-email"
                       type="email"
                       name="log" required
                       autocomplete="username email"
                       class="tc-input"
                       required />
            </div>

            <div class="tc-form__row">
                <label for="tc-login-password"><?php esc_html_e( 'Password', 'titancart-lite' ); ?></label>
                <input id="tc-login-password"
                       type="password"
                       name="pwd" required
                       autocomplete="current-password"
                       class="tc-input"
                       required />
            </div>

            <div class="tc-form__row tc-form__row--checkbox">
                <label>
                    <input type="checkbox" name="rememberme" value="forever" />
                    <?php esc_html_e( 'Remember me', 'titancart-lite' ); ?>
                </label>
            </div>

            <input type="hidden" name="redirect_to" value="<?php echo esc_attr( $redirect_url ); ?>" />
            <?php wp_nonce_field( 'log-in' ); ?>
            <input type="hidden" name="tc_rc_login" value="1" />
            <?php
            // B138: where a failed login comes back to — this page, minus any earlier
            // error flag. Built from the request itself (host + path), not home_url():
            // REQUEST_URI already carries a subdirectory install's path. Validated
            // against this site again when the bounce reads it (wp_validate_redirect).
            $_tc_rc_host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
            $_tc_rc_return = set_url_scheme( 'http://' . $_tc_rc_host . remove_query_arg( 'tc_login_error' ) );
            ?>
            <input type="hidden" name="tc_rc_return" value="<?php echo esc_url( $_tc_rc_return ); ?>" />
            <?php do_action( 'titancart_recaptcha_field', 'login' ); ?>

            <button type="submit" class="tc-btn tc-btn--primary tc-btn--full">
                <?php esc_html_e( 'Sign In', 'titancart-lite' ); ?>
            </button>

            <p class="tc-auth-panel__forgot">
                <a href="<?php echo esc_url( wp_lostpassword_url() ); ?>">
                    <?php esc_html_e( 'Forgot your password?', 'titancart-lite' ); ?>
                </a>
            </p>
        </form>
    </div>

    <!-- ── Register ───────────────────────────────────────────────────────── -->
    <div class="tc-auth-panel tc-auth-panel--register">
        <h2 class="tc-auth-panel__title"><?php esc_html_e( 'Create Account', 'titancart-lite' ); ?></h2>

        <?php if ( $reg_error ) : ?>
            <div class="tc-notice tc-notice--error"><?php echo esc_html( $reg_error ); ?></div>
        <?php endif; ?>

        <?php if ( $reg_success ) : ?>
            <div class="tc-notice tc-notice--success"><?php echo esc_html( $reg_success ); ?></div>
        <?php endif; ?>

        <form class="tc-form" method="post">
            <?php wp_nonce_field( 'tc_register' ); ?>
            <input type="hidden" name="tc_register" value="1" />

            <div class="tc-form__row tc-form__row--split">
                <div>
                    <label for="tc-reg-first"><?php esc_html_e( 'First Name', 'titancart-lite' ); ?></label>
                    <input id="tc-reg-first"
                           type="text"
                           name="reg_first_name"
                           class="tc-input"
                           value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_POST['reg_first_name'] ?? '' ) ) ); ?>" />
                </div>
                <div>
                    <label for="tc-reg-last"><?php esc_html_e( 'Last Name', 'titancart-lite' ); ?></label>
                    <input id="tc-reg-last"
                           type="text"
                           name="reg_last_name"
                           class="tc-input"
                           value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_POST['reg_last_name'] ?? '' ) ) ); ?>" />
                </div>
            </div>

            <div class="tc-form__row">
                <label for="tc-reg-email"><?php esc_html_e( 'Email Address', 'titancart-lite' ); ?></label>
                <input id="tc-reg-email"
                       type="email"
                       name="reg_email"
                       autocomplete="email"
                       class="tc-input"
                       required
                       value="<?php echo esc_attr( sanitize_email( wp_unslash( $_POST['reg_email'] ?? '' ) ) ); ?>" />
            </div>

            <div class="tc-form__row">
                <label for="tc-reg-password"><?php esc_html_e( 'Password', 'titancart-lite' ); ?></label>
                <input id="tc-reg-password"
                       type="password"
                       name="reg_password"
                       autocomplete="new-password"
                       class="tc-input"
                       minlength="<?php echo (int) ( $_tc_min_pw ?? 6 ); ?>"
                       required />
                <span class="tc-field-hint"><?php printf( esc_html__( 'At least %d characters', 'titancart-lite' ), (int) ( $_tc_min_pw ?? 6 ) ); ?></span>
            </div>

            <?php if ( ! $_quick_reg ) : ?>
            <div class="tc-form__row">
                <label for="tc-reg-phone"><?php esc_html_e( 'Phone', 'titancart-lite' ); ?></label>
                <input id="tc-reg-phone"
                       type="tel"
                       name="reg_phone"
                       class="tc-input"
                       value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_POST['reg_phone'] ?? '' ) ) ); ?>" />
            </div>

            <div class="tc-form__row">
                <label for="tc-reg-company"><?php esc_html_e( 'Company', 'titancart-lite' ); ?></label>
                <input id="tc-reg-company"
                       type="text"
                       name="reg_company"
                       class="tc-input"
                       value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_POST['reg_company'] ?? '' ) ) ); ?>" />
            </div>
            <?php endif; ?>

            <?php
            // Custom contact-section fields. Renders only if the admin has
            // marked any non-system fields visible. Submitted values survive
            // a validation-failure re-render via $_submitted_fields overrides.
            // (S127.C-1)
            echo wp_kses( $_fields_manager->render_section_html( 'contact', 0, 'tc-reg-cf-', $_submitted_fields ), \TitanCart\Modules\Accounts\CustomerFieldsManager::form_kses_allowed() );
            ?>

            <?php if ( $_allow_group && ! empty( $_signup_groups ) ) : ?>
            <div class="tc-form__row">
                <label for="tc-reg-group"><?php esc_html_e( 'Customer Group', 'titancart-lite' ); ?></label>
                <select id="tc-reg-group" name="reg_usergroup" class="tc-input">
                    <option value=""><?php esc_html_e( '— Select —', 'titancart-lite' ); ?></option>
                    <?php foreach ( $_signup_groups as $g ) : ?>
                    <option value="<?php echo (int) $g['id']; ?>" <?php selected( absint( wp_unslash( $_POST['reg_usergroup'] ?? 0 ) ), (int) $g['id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sticky-form re-render only; the registration write at the top of this template is nonce-gated by check_admin_referer('tc_register'). ?>>
                        <?php echo esc_html( $g['name'] ); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <?php if ( $_show_referral ) : ?>
            <div class="tc-form__row">
                <label for="tc-reg-referral"><?php esc_html_e( 'Referral code', 'titancart-lite' ); ?> <span class="tc-field-hint">(<?php esc_html_e( 'optional', 'titancart-lite' ); ?>)</span></label>
                <input id="tc-reg-referral"
                       type="text"
                       name="reg_referral_code"
                       class="tc-input"
                       autocomplete="off"
                       value="<?php echo esc_attr( $_ref_prefill ); ?>" />
                <span class="tc-field-hint"><?php esc_html_e( 'Got a code from a friend? Enter it to earn rewards.', 'titancart-lite' ); ?></span>
            </div>
            <?php endif; ?>

            <?php do_action( 'titancart_recaptcha_field', 'register' ); ?>
            <button type="submit" class="tc-btn tc-btn--secondary tc-btn--full">
                <?php esc_html_e( 'Create Account', 'titancart-lite' ); ?>
            </button>
        </form>
    </div>

</div><!-- .tc-account-auth -->
