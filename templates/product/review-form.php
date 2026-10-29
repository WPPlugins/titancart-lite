<?php
/**
 * Template: product/review-form.php
 *
 * Renders the review submission form with an interactive star picker.
 *
 * Available variables:
 *   $product_id   int     tc_products.id
 *   $customer_id  int|null
 *   $can_review   bool    false = this reviewer already has a review on the product
 *   $own_review_status string|null  that review's status — pending|approved|rejected|spam (B81, 0.2.62)
 *   $has_purchased bool   false = "Only buyers can review" is on and this customer has no Completed order with the product (B81)
 *   $is_logged_in bool
 *   $allow_guest  bool    "Allow guest reviews" setting (B67, 0.2.53)
 *   $require_purchase bool "Only buyers can review" setting — guests must sign in
 *
 * Override: copy to your-theme/titancart/product/review-form.php
 *
 * @package TitanCart
 */
defined( 'ABSPATH' ) || exit;

$product_id   = (int) ( $product_id   ?? 0 );
$customer_id  = $customer_id  ?? null;
$can_review   = (bool) ( $can_review  ?? true );
$own_review_status = isset( $own_review_status ) ? (string) $own_review_status : null;
$has_purchased     = (bool) ( $has_purchased ?? true );
$is_logged_in = (bool) ( $is_logged_in ?? is_user_logged_in() );
$allow_guest      = (bool) ( $allow_guest ?? true );
$require_purchase = (bool) ( $require_purchase ?? false );

if ( ! $product_id ) {
    return;
}

// B67 (0.2.53): a signed-out visitor gets the form when guest reviews are on
// and the store does not restrict reviews to buyers (a purchase can only be
// matched to an account — CS-Cart asks for sign-in in the same case).
$is_guest_form = ! $is_logged_in && $allow_guest && ! $require_purchase;
?>

<div class="tc-review-form-wrap" id="tc-review-form-wrap">

    <h3 class="tc-review-form__heading">
        <?php esc_html_e( 'Write a Review', 'titancart-lite' ); ?>
    </h3>

    <?php if ( ! $is_logged_in && ! $is_guest_form ) : ?>
        <p class="tc-notice tc-notice--info">
            <?php
            printf(
                wp_kses(
                    $require_purchase
                        /* translators: %s: login page URL. */
                        ? __( 'Only customers who bought this product can review it — please <a href="%s">log in</a>.', 'titancart-lite' )
                        /* translators: %s: login page URL. */
                        : __( 'Please <a href="%s">log in</a> to submit a review.', 'titancart-lite' ),
                    [ 'a' => [ 'href' => [] ] ]
                ),
                esc_url( titancart_login_url() )
            );
            ?>
        </p>

    <?php elseif ( ! $can_review ) : ?>
        <?php
        // B81 (0.2.62): word the notice from the reviewer's own review status.
        // A shopper who just posted on a moderated store comes back to a page
        // whose list shows approved reviews only — "awaiting approval" tells
        // them what happened; "already submitted" read as a refusal. Rejected
        // / spam (and a guest matched by IP, who may not be the poster) keep
        // the neutral sentence — moderation outcomes are the merchant's.
        if ( $own_review_status === 'pending' ) {
            $tc_blocked_notice = __( 'Thanks for your review. It is awaiting approval and will appear here once published.', 'titancart-lite' );
        } elseif ( $own_review_status === 'approved' ) {
            $tc_blocked_notice = __( 'You have already reviewed this product.', 'titancart-lite' );
        } else {
            $tc_blocked_notice = __( 'You have already submitted a review for this product.', 'titancart-lite' );
        }
        ?>
        <p class="tc-notice tc-notice--info">
            <?php echo esc_html( $tc_blocked_notice ); ?>
        </p>

    <?php elseif ( $require_purchase && ! $has_purchased ) : ?>
        <?php // B81 ride-along: a signed-in non-buyer used to get the form and a 403 on submit. ?>
        <p class="tc-notice tc-notice--info">
            <?php esc_html_e( 'Only customers who bought this product can review it.', 'titancart-lite' ); ?>
        </p>

    <?php else : ?>

        <!-- Review submission notice (hidden until AJAX response) -->
        <div class="tc-notice js-tc-review-notice" role="alert" aria-live="polite" hidden></div>

        <form class="tc-review-form js-tc-review-form"
              data-product-id="<?php echo esc_attr( $product_id ); ?>"
              novalidate>

            <?php if ( $is_guest_form ) : ?>
                <!-- Guest identity (B67): name required, e-mail optional and never shown publicly -->
                <div class="tc-form-row">
                    <label for="tc-review-author-name" class="tc-label tc-label--required">
                        <?php esc_html_e( 'Your Name', 'titancart-lite' ); ?>
                    </label>
                    <input type="text"
                           id="tc-review-author-name"
                           name="author_name"
                           class="tc-input"
                           maxlength="128"
                           required
                           autocomplete="name" />
                </div>

                <div class="tc-form-row">
                    <label for="tc-review-author-email" class="tc-label">
                        <?php esc_html_e( 'E-mail', 'titancart-lite' ); ?>
                        <span class="tc-muted"><?php esc_html_e( '(optional, not shown publicly)', 'titancart-lite' ); ?></span>
                    </label>
                    <input type="email"
                           id="tc-review-author-email"
                           name="author_email"
                           class="tc-input"
                           maxlength="255"
                           autocomplete="email" />
                </div>
            <?php endif; ?>

            <!-- Star picker -->
            <fieldset class="tc-review-form__fieldset">
                <legend class="tc-review-form__legend tc-label tc-label--required">
                    <?php esc_html_e( 'Your Rating', 'titancart-lite' ); ?>
                </legend>

                <div class="tc-star-picker js-tc-star-picker"
                     role="radiogroup"
                     aria-label="<?php esc_attr_e( 'Select a rating', 'titancart-lite' ); ?>">
                    <?php for ( $i = 1; $i <= 5; $i++ ) : ?>
                        <button type="button"
                                class="tc-star-picker__star"
                                data-value="<?php echo esc_attr( $i ); ?>"
                                aria-label="<?php
                                    /* translators: %d: star number */
                                    printf( esc_attr__( '%d star', 'titancart-lite' ), (int) $i );
                                ?>"
                                role="radio"
                                aria-checked="false">
                            <svg width="28" height="28" viewBox="0 0 16 16" fill="#E1E5EA"
                                 xmlns="http://www.w3.org/2000/svg"
                                 class="tc-star-picker__icon">
                                <path d="M8 1l1.8 3.6L14 5.3 11 8.1l.7 3.9L8 10.1l-3.7 1.9.7-3.9L2 5.3l4.2-.7z"/>
                            </svg>
                        </button>
                    <?php endfor; ?>
                </div>

                <input type="hidden"
                       name="rating"
                       id="tc-review-rating"
                       class="js-tc-rating-value"
                       value="0" />

                <p class="tc-star-picker__label js-tc-star-label tc-muted" aria-live="polite">
                    <?php esc_html_e( 'Click a star to rate', 'titancart-lite' ); ?>
                </p>
            </fieldset>

            <!-- Title -->
            <div class="tc-form-row">
                <label for="tc-review-title" class="tc-label">
                    <?php esc_html_e( 'Review Title', 'titancart-lite' ); ?>
                    <span class="tc-muted"><?php esc_html_e( '(optional)', 'titancart-lite' ); ?></span>
                </label>
                <input type="text"
                       id="tc-review-title"
                       name="title"
                       class="tc-input"
                       maxlength="255"
                       placeholder="<?php esc_attr_e( 'Summarise your experience…', 'titancart-lite' ); ?>" />
            </div>

            <!-- Body -->
            <div class="tc-form-row">
                <label for="tc-review-body" class="tc-label tc-label--required">
                    <?php esc_html_e( 'Your Review', 'titancart-lite' ); ?>
                </label>
                <textarea id="tc-review-body"
                          name="body"
                          class="tc-textarea"
                          rows="5"
                          required
                          placeholder="<?php esc_attr_e( 'Share your thoughts about this product…', 'titancart-lite' ); ?>"></textarea>
            </div>

            <?php
            /**
             * Fires inside the review form, after the body textarea and
             * before the submit button. Extensions can render additional
             * optional fields here (e.g. marketplace vendor rating).
             *
             * Listeners that add input elements should give them a `name`
             * attribute matching the REST body key they want to pass
             * through. reviews.js explicitly picks fields by name —
             * any new field needs companion JS to be wired into the
             * submission payload. The marketplace's VendorReviewFormFieldInjector
             * (S201) renders a second star picker and is paired with
             * reviews.js's vendor_rating pickup at the same release.
             *
             * @since S201
             *
             * @param int $product_id The product being reviewed.
             */
            do_action( 'titancart_review_form_extra_fields', (int) $product_id );
            ?>

            <!-- Submit -->
            <div class="tc-form-row tc-form-row--actions">
                <button type="submit"
                        class="tc-btn tc-btn--primary js-tc-review-submit">
                    <?php esc_html_e( 'Submit Review', 'titancart-lite' ); ?>
                </button>
            </div>

        </form><!-- .tc-review-form -->

    <?php endif; ?>

</div><!-- #tc-review-form-wrap -->
