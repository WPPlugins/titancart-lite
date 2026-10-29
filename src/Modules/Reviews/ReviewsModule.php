<?php
/**
 * ReviewsModule — bootstrapper for Module 11: Product Reviews.
 *
 * Registers:
 *   - [titancart_reviews] shortcode rendered below a product (or standalone)
 *   - "Write a Review" form shortcode [titancart_review_form]
 *   - REST routes via ReviewController
 *   - Frontend script (reviews.js) + inline settings object
 *   - titancart_product_single_after hook to auto-append reviews to product pages
 *
 * @package TitanCart\Modules\Reviews
 */

namespace TitanCart\Modules\Reviews;

use TitanCart\Storefront\TemplateLoader;
use TitanCart\Modules\Accounts\AccountManager;
use TitanCart\REST\Reviews\ReviewController;
use TitanCart\REST\Extensions\ExtensionsController;

defined( 'ABSPATH' ) || exit;

class ReviewsModule {

    private static ReviewManager $manager;

    public static function init(): void {
        // Extension guard — skip module if "reviews" extension is disabled.
        if ( ! ExtensionsController::is_active( 'reviews' ) ) {
            return;
        }

        $instance      = new self();
        self::$manager = new ReviewManager();

        // Shortcodes.
        add_shortcode( 'titancart_reviews',     [ $instance, 'render_reviews' ] );
        add_shortcode( 'titancart_review_form', [ $instance, 'render_review_form' ] );

        // Auto-inject below the product detail on single product pages.
        add_action( 'titancart_product_single_after', [ $instance, 'inject_reviews' ], 20 );

        // Enqueue frontend script.
        add_action( 'wp_enqueue_scripts', [ $instance, 'enqueue_scripts' ] );

        // REST routes.
        add_action( 'rest_api_init', [ $instance, 'register_routes' ] );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // STOREFRONT SWITCHES (B66 / B69, 0.2.52)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Are reviews shown on the storefront at all?
     *
     * Two switches mean "reviews on" to a merchant: the Customer Product
     * Reviews extension toggle and its "Enable product reviews" setting.
     * Before 0.2.52 only ReviewManager::create() read the setting, so an
     * "off" store still rendered the Reviews tab, the list and a form that
     * failed on submit; and with the extension inactive the product page
     * printed the literal [titancart_review_form] text because no shortcode
     * was registered. Every storefront surface now asks this one question:
     * the tab resolver (StorefrontModule), the product-page panel and
     * header rating row (single.php) and both shortcodes.
     *
     * Admin surfaces (moderation queue, Products → Product Reviews) are
     * deliberately NOT gated on the setting — existing reviews stay
     * manageable while the storefront hides them.
     *
     * @return bool
     */
    public static function storefront_enabled(): bool {
        return ExtensionsController::is_active( 'reviews' )
            && \TitanCart\Services\SettingsService::bool( 'reviews', 'reviews_enabled', true );
    }

    /**
     * "Reviews per page" (Customer Product Reviews settings), clamped to the
     * same 1–50 band ReviewManager::get_reviews() enforces. Read by the
     * product-page panel, the [titancart_reviews] default and the public
     * GET /products/{id}/reviews default so page, shortcode and API agree.
     *
     * @return int
     */
    public static function per_page(): int {
        $n = \TitanCart\Services\SettingsService::int( 'reviews', 'reviews_per_page', 10 );
        return max( 1, min( 50, $n ?: 10 ) );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SHORTCODES
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * [titancart_reviews product_id="42" per_page="10" sort="newest" show_heading="1"]
     *
     * Renders the paginated review list with rating summary bar. A
     * ?reviews_sort= URL parameter (set by the list's own sort select,
     * reviews.js) overrides the sort attribute — before 0.2.54 the select
     * reloaded the page and nothing changed (B68). show_heading="0" drops
     * the list's own "Customer Reviews (N)" heading for hosts that already
     * print one (the product page tab).
     *
     * @param  array $atts  Shortcode attributes.
     * @return string
     */
    public function render_reviews( array $atts = [] ): string {
        if ( ! self::storefront_enabled() ) {
            return '';
        }
        $atts = shortcode_atts(
            [
                'product_id'   => 0,
                'per_page'     => self::per_page(),
                'sort'         => 'newest',
                'show_heading' => '1',
            ],
            $atts,
            'titancart_reviews'
        );

        $product_id = (int) ( $atts['product_id'] ?: get_query_var( 'tc_product_id', 0 ) );
        if ( ! $product_id ) {
            return '';
        }

        ob_start();
        $page   = max( 1, absint( wp_unslash( $_GET['reviews_page'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state (pagination), see reviewer notes §6.
        $sorts  = [ 'newest', 'oldest', 'highest', 'lowest', 'helpful' ];
        $sort   = in_array( $atts['sort'], $sorts, true ) ? $atts['sort'] : 'newest';
        $qs     = sanitize_key( (string) wp_unslash( $_GET['reviews_sort'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idempotent GET view-state (sort order), same contract as reviews_page above.
        if ( $qs !== '' && in_array( $qs, $sorts, true ) ) {
            $sort = $qs;
        }

        $result = self::$manager->get_reviews( $product_id, $page, (int) $atts['per_page'], $sort );
        $stats  = self::$manager->get_review_stats( $product_id );

        TemplateLoader::get( 'product/reviews.php', [
            'product_id'   => $product_id,
            'reviews'      => $result['reviews'],
            'total'        => $result['total'],
            'total_pages'  => $result['pages'],
            'current_page' => $page,
            'stats'        => $stats,
            'sort'         => $sort,
            'show_heading' => ! in_array( (string) $atts['show_heading'], [ '0', '', 'false', 'no' ], true ),
        ] );

        return (string) ob_get_clean();
    }

    /**
     * [titancart_review_form product_id="42"]
     *
     * Renders the star-picker review submission form.
     *
     * @param  array $atts
     * @return string
     */
    public function render_review_form( array $atts = [] ): string {
        if ( ! self::storefront_enabled() ) {
            return '';
        }
        $atts = shortcode_atts(
            [ 'product_id' => 0 ],
            $atts,
            'titancart_review_form'
        );

        $product_id = (int) ( $atts['product_id'] ?: get_query_var( 'tc_product_id', 0 ) );
        if ( ! $product_id ) {
            return '';
        }

        ob_start();

        $accounts    = new AccountManager();
        $customer    = $accounts->get_current_customer();
        $customer_id = $customer ? (int) $customer['id'] : null;
        $ip          = titancart_client_ip(); // WP.org R1 🅱2: validated capture (was sanitize_text_field, which is not IP validation).

        // B81 (0.2.62): the status of the reviewer's own review (pending /
        // approved / rejected / spam) or null — the template words the
        // "already reviewed" notice from it instead of a bare boolean, so a
        // shopper who just posted reads "awaiting approval" on the next
        // visit, not "you have already submitted a review".
        $own_review_status = self::$manager->get_own_review_status( $product_id, $customer_id, $ip );
        $can_review        = ( $own_review_status === null );

        // B81 ride-along: "Only buyers can review" used to show the form to a
        // signed-in non-buyer and refuse at submit (403 purchase_required);
        // the template now shows the buyer-only notice up front instead.
        $require_purchase = \TitanCart\Services\SettingsService::bool( 'reviews', 'reviews_require_purchase', false );
        $has_purchased    = ( $require_purchase && $customer_id )
            ? self::$manager->has_purchased( $product_id, $customer_id )
            : true;

        // B67 (0.2.53): the template decides between form / guest form /
        // sign-in notice from these two settings — before, it gated on login
        // alone and "Allow guest reviews" never reached the page.
        TemplateLoader::get( 'product/review-form.php', [
            'product_id'        => $product_id,
            'customer_id'       => $customer_id,
            'can_review'        => $can_review,
            'own_review_status' => $own_review_status,
            'has_purchased'     => $has_purchased,
            'is_logged_in'      => is_user_logged_in(),
            'allow_guest'       => \TitanCart\Services\SettingsService::bool( 'reviews', 'reviews_allow_guest', true ),
            'require_purchase'  => $require_purchase,
        ] );

        return (string) ob_get_clean();
    }

    /**
     * Auto-inject reviews section after the product single template.
     *
     * Hooked on 'titancart_product_single_after' with priority 20.
     * The product template fires this action and passes the product_id.
     *
     * @param  int $product_id
     * @return void
     */
    public function inject_reviews( int $product_id ): void {
        // WP.org R2 item 6: real kses at echo. The shortcodes render markup
        // only (reviews JS moved to enqueued handles in the R1 sweep), so the
        // post-content allowlist extended with form controls + the star SVGs
        // covers the full output without stripping anything.
        $common  = [ 'id' => true, 'class' => true, 'style' => true, 'data-*' => true, 'aria-hidden' => true, 'aria-label' => true, 'role' => true ];
        $allowed = wp_kses_allowed_html( 'post' );
        $allowed['form']     = $common + [ 'action' => true, 'method' => true, 'novalidate' => true ];
        $allowed['input']    = $common + [ 'type' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'required' => true, 'checked' => true, 'readonly' => true, 'disabled' => true, 'maxlength' => true, 'min' => true, 'max' => true, 'step' => true, 'autocomplete' => true ];
        $allowed['textarea'] = $common + [ 'name' => true, 'rows' => true, 'cols' => true, 'placeholder' => true, 'required' => true, 'maxlength' => true ];
        $allowed['select']   = $common + [ 'name' => true, 'required' => true, 'disabled' => true ];
        $allowed['option']   = $common + [ 'value' => true, 'selected' => true, 'disabled' => true ];
        $allowed['button']   = $common + [ 'type' => true, 'name' => true, 'value' => true, 'disabled' => true ];
        $allowed['label']    = $common + [ 'for' => true ];
        $allowed['fieldset'] = $common;
        $allowed['legend']   = $common;
        $allowed['svg']      = [ 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'xmlns' => true, 'class' => true, 'aria-hidden' => true ];
        $allowed['path']     = [ 'd' => true, 'fill' => true ];

        echo wp_kses( do_shortcode( '[titancart_reviews product_id="' . (int) $product_id . '"]' ), $allowed );
        echo wp_kses( do_shortcode( '[titancart_review_form product_id="' . (int) $product_id . '"]' ), $allowed );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SCRIPTS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Enqueue reviews.js on any storefront page.
     *
     * Only the JS is loaded — CSS is expected to come from the active
     * TitanCart theme or the site's stylesheet. The localized object
     * 'titancartReviews' exposes REST endpoints, the nonce, and translated strings.
     */
    public function enqueue_scripts(): void {
        if ( is_admin() ) {
            return;
        }

        wp_enqueue_script(
            'titancart-reviews',
            TITANCART_ASSETS_URL . 'js/reviews.js',
            [],
            TITANCART_VERSION,
            true
        );

        $accounts    = new AccountManager();
        $customer    = $accounts->get_current_customer();
        $customer_id = $customer ? (int) $customer['id'] : 0;

        wp_localize_script( 'titancart-reviews', 'titancartReviews', [
            'restBase'   => esc_url_raw( rest_url( 'titancart/v1' ) ),
            'nonce'      => wp_create_nonce( 'wp_rest' ),
            'customerId' => $customer_id,
            'isLoggedIn' => is_user_logged_in(),
            'loginUrl'   => titancart_login_url(),
            // B67 (0.2.53): reviews.js redirects a signed-out submitter to the
            // login page only when guests are NOT allowed; otherwise the guest
            // form's name / e-mail fields ride in the payload.
            'allowGuest' => \TitanCart\Services\SettingsService::bool( 'reviews', 'reviews_allow_guest', true ),
            // Mirror the server-side reviews_auto_approve setting so reviews.js
            // can pick the right success message ("Thank you" vs "Awaiting
            // moderation") after a successful submission. Default false matches
            // ReviewManager::create()'s default — reviews go to pending unless
            // an admin enables auto-approve in Settings → Reviews.
            'autoApprove' => \TitanCart\Services\SettingsService::bool( 'reviews', 'reviews_auto_approve', false ),
            'recaptcha'  => \TitanCart\Extensions\RecaptchaExtension::client_config( 'review' ),
            'i18n'       => [
                'submitting'       => __( 'Submitting…',                        'titancart-lite' ),
                'submitted'        => __( 'Thank you for your review!',          'titancart-lite' ),
                // B81 (0.2.62): the same sentence review-form.php prints on the
                // next visit while the review is pending — flash and page agree.
                'pendingNote'      => __( 'Thanks for your review. It is awaiting approval and will appear here once published.', 'titancart-lite' ),
                'errorGeneric'     => __( 'Something went wrong. Please try again.', 'titancart-lite' ),
                'recaptcha'        => __( 'Please complete the reCAPTCHA.',          'titancart-lite' ),
                'loginRequired'    => __( 'Please log in to leave a review.',    'titancart-lite' ),
                'alreadyVoted'     => __( 'You have already voted on this review.', 'titancart-lite' ),
                'voteRecorded'     => __( 'Thanks for your feedback!',           'titancart-lite' ),
                'selectRating'     => __( 'Please select a star rating.',        'titancart-lite' ),
                'writeReview'      => __( 'Please write your review.',           'titancart-lite' ),
                'enterName'        => __( 'Please enter your name.',             'titancart-lite' ),
                'stars'            => [
                    1 => __( 'Poor',      'titancart-lite' ),
                    2 => __( 'Fair',      'titancart-lite' ),
                    3 => __( 'Average',   'titancart-lite' ),
                    4 => __( 'Good',      'titancart-lite' ),
                    5 => __( 'Excellent', 'titancart-lite' ),
                ],
            ],
        ] );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // REST ROUTES
    // ══════════════════════════════════════════════════════════════════════════

    public function register_routes(): void {
        ( new ReviewController() )->register_routes();
    }
}
