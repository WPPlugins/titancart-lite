<?php
/**
 * Email template: Order Received — payment authorised / under review (customer).
 *
 * Sent at placement when the card gateway has authorised the payment but not
 * yet taken it (delayed capture / authorise-only), or is holding it for its
 * own fraud review. The regular "Order Confirmed" email follows once the
 * payment is captured. (B27 / F11, S524)
 *
 * Available variables (via Mailer::render()):
 *   $order       — Full order row
 *   $items       — Order line items
 *   $mode        — 'authorized' | 'held'
 *   $capture_by  — Formatted date the authorisation lapses, or '' when unknown
 *   $site_name   — Blog name
 *   $site_url    — Home URL
 *   $mailer      — Mailer instance
 *
 * @package TitanCart
 */
defined( 'ABSPATH' ) || exit;

$currency      = $order['currency'] ?? 'USD';
$my_orders_url = apply_filters( 'titancart_my_orders_url', home_url( '/my-orders/' ) );
$is_held       = ( $mode === 'held' );
?>

<h1 style="margin-bottom:4px;">
    <?php
    printf(
        /* translators: %s: customer first name */
        esc_html__( 'Thank you, %s!', 'titancart-lite' ),
        esc_html( $order['billing_first_name'] )
    );
    ?>
</h1>
<p style="color:#5A6270;font-size:13px;margin-bottom:8px;">
    <?php esc_html_e( 'We have received your order.', 'titancart-lite' ); ?>
</p>
<p style="margin-bottom:28px;">
    <strong><?php esc_html_e( 'Order Number:', 'titancart-lite' ); ?></strong>
    <?php echo esc_html( $order['order_number'] ); ?><br>
    <strong><?php esc_html_e( 'Date:', 'titancart-lite' ); ?></strong>
    <?php echo esc_html( titancart_format_date( $order['created_at'] ) ); ?><br>
    <strong><?php esc_html_e( 'Total:', 'titancart-lite' ); ?></strong>
    <?php echo esc_html( $mailer->format_money( $order['total'], $currency ) ); ?>
</p>

<!-- Payment status card -->
<div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:20px 24px;margin-bottom:28px;">
    <div style="font-size:12px;color:#9A3412;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">
        <?php esc_html_e( 'Payment', 'titancart-lite' ); ?>
    </div>
    <?php if ( $is_held ) : ?>
        <p style="margin:0 0 6px;font-size:14px;font-weight:600;color:#1F2933;">
            <?php esc_html_e( 'Your payment is being reviewed.', 'titancart-lite' ); ?>
        </p>
        <p style="margin:0;font-size:13px;color:#5A6270;">
            <?php esc_html_e( 'Your card has not been charged yet. We will email your order confirmation as soon as the review is complete — this usually takes less than a day. If the payment cannot be approved, your order will be cancelled and nothing will be charged.', 'titancart-lite' ); ?>
        </p>
    <?php else : ?>
        <p style="margin:0 0 6px;font-size:14px;font-weight:600;color:#1F2933;">
            <?php
            printf(
                /* translators: %s: amount authorised */
                esc_html__( 'Your card has been authorised for %s.', 'titancart-lite' ),
                esc_html( $mailer->format_money( $order['total'], $currency ) )
            );
            ?>
        </p>
        <p style="margin:0;font-size:13px;color:#5A6270;">
            <?php esc_html_e( 'The amount is reserved on your card but not yet charged. It will be charged when your order is processed, and we will email your order confirmation at that point.', 'titancart-lite' ); ?>
            <?php if ( $capture_by !== '' ) : ?>
                <?php
                printf(
                    /* translators: %s: date the authorisation lapses */
                    esc_html__( 'If the order is not processed by %s, the authorisation lapses and nothing is charged.', 'titancart-lite' ),
                    esc_html( $capture_by )
                );
                ?>
            <?php endif; ?>
        </p>
    <?php endif; ?>
</div>

<!-- CTA -->
<p style="margin-bottom:28px;">
    <a href="<?php echo esc_url( $my_orders_url ); ?>" class="btn">
        <?php esc_html_e( 'View Your Orders', 'titancart-lite' ); ?>
    </a>
</p>

<hr class="divider">

<!-- Items -->
<h2><?php esc_html_e( 'Order Summary', 'titancart-lite' ); ?></h2>
<table class="items" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-bottom:16px;">
    <?php foreach ( (array) $items as $item ) : ?>
        <tr>
            <td style="padding:8px 0;border-bottom:1px solid #E1E5EA;font-size:13px;">
                <?php echo esc_html( $item['name'] ?? '' ); ?>
                <?php if ( ! empty( $item['options_display'] ) ) : ?>
                    <br><span style="color:#5A6270;font-size:12px;"><?php echo esc_html( $item['options_display'] ); ?></span>
                <?php endif; ?>
            </td>
            <td style="padding:8px 0;border-bottom:1px solid #E1E5EA;font-size:13px;text-align:center;white-space:nowrap;">
                × <?php echo (int) ( $item['quantity'] ?? 1 ); ?>
            </td>
            <td style="padding:8px 0;border-bottom:1px solid #E1E5EA;font-size:13px;text-align:right;white-space:nowrap;">
                <?php echo esc_html( $mailer->format_money( $item['total'] ?? $item['line_total'] ?? 0, $currency ) ); ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td colspan="2" style="padding:10px 0;font-size:13px;font-weight:600;text-align:right;"><?php esc_html_e( 'Total', 'titancart-lite' ); ?></td>
        <td style="padding:10px 0;font-size:13px;font-weight:600;text-align:right;white-space:nowrap;"><?php echo esc_html( $mailer->format_money( $order['total'], $currency ) ); ?></td>
    </tr>
</table>

<!-- Shipping address -->
<?php if ( ! empty( $order['shipping_address_1'] ) || ! empty( $order['shipping_city'] ) ) : ?>
<div class="address-block" style="margin-bottom:16px;">
    <strong><?php esc_html_e( 'Shipping to:', 'titancart-lite' ); ?></strong><br>
    <?php echo nl2br( esc_html( titancart_format_address( $order, 'shipping' ) ) ); ?>
</div>
<?php endif; ?>

<hr class="divider">
<p style="color:#5A6270;font-size:12px;text-align:center;">
    <?php
    printf(
        /* translators: %s: site name */
        esc_html__( 'Questions? Contact %s support.', 'titancart-lite' ),
        esc_html( $site_name )
    );
    ?>
</p>
