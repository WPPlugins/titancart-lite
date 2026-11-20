<?php
/**
 * Partial: checkout/partials/payment-restriction.php — the "why is a payment
 * method missing?" notice above the payment-method picker.
 *
 * Rendered when CheckoutManager::get_checkout_data() removed methods from the
 * picker and says why: a subscription cart (S491 / KI-79 — methods that cannot
 * be charged automatically on renewal) or a pre-order cart (B154, 0.2.82 —
 * methods that cannot save a card without a charge). Data-driven: the
 * sentence is `$payment_restriction['message']`, built in core, so the Prism
 * theme and the Marketplace checkout show the same words.
 *
 * Included by core templates/checkout/checkout.php and by the Marketplace
 * extension's checkout/partials/section-payment.php (#819 — one partial,
 * never a copy).
 *
 * @var array|null $payment_restriction  null, or { reason, hidden:[names], message }
 * @since 0.2.82 (extracted from checkout.php, S491 block)
 */
defined( 'ABSPATH' ) || exit;

$_tc_pay_restriction = is_array( $payment_restriction ?? null ) ? $payment_restriction : null;
if ( ! $_tc_pay_restriction || empty( $_tc_pay_restriction['message'] ) ) {
    return;
}
?>
<div class="tc-checkout__payment-notice" role="note"
     style="display:flex;gap:10px;align-items:flex-start;padding:12px 14px;margin-bottom:14px;border:1px solid #F59E0B;border-radius:8px;background:#FFFBEB;color:#92400E;font-size:13px;line-height:1.5;">
    <span aria-hidden="true">🔁</span>
    <span><?php echo esc_html( $_tc_pay_restriction['message'] ); ?></span>
</div>
