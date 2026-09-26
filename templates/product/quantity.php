<?php
/**
 * TitanCart product-page quantity control.
 *
 * Dropdown (Settings → number of available quantities > 0) or a number input
 * with optional −/+ buttons; min / step / ceiling from
 * titancart_pdp_quantity_context() (KI-123: the ceiling is what the cart
 * accepts, stock included). assets/js/cart.js reads #tc-pdp-qty on add
 * (window.titancartCollectSelection()).
 *
 * Shared by templates/product/single.php and by extension product pages
 * (B41 step 4, S512 — moved out of single.php unchanged, with its −/+ script).
 * The caller decides whether the product can be added right now.
 *
 * Override: {theme}/titancart/product/quantity.php
 *
 * @var array $product Product array from StorefrontModule::build_template_data().
 *
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$product = ( isset( $product ) && is_array( $product ) ) ? $product : [];
if ( ! function_exists( 'titancart_pdp_quantity_context' ) ) {
    return;
}

$tc_qty_ctx         = titancart_pdp_quantity_context( $product );
$min_qty            = $tc_qty_ctx['min_qty'];
$qty_step           = $tc_qty_ctx['qty_step'];
$qty_ceiling        = $tc_qty_ctx['qty_ceiling'];
$_stock_cap         = $tc_qty_ctx['stock_cap'];
$stock_qty          = $tc_qty_ctx['stock_qty'];
$show_stock         = $tc_qty_ctx['show_stock'];
$qty_changer        = $tc_qty_ctx['qty_changer'];
$qty_dropdown_count = $tc_qty_ctx['qty_dropdown_count'];
?>
<div class="tc-pdp__qty-section">
  <p class="tc-pdp__var-label">Quantity</p>
  <?php if ( $qty_dropdown_count > 0 ) :
    // Build dropdown options from min_qty to max, stepping by qty_step
    $_qty_opts = [];
    $_effective_max = ( $qty_ceiling > 0 ) ? $qty_ceiling : ( $min_qty + ( $qty_dropdown_count - 1 ) * $qty_step );
    for ( $_q = $min_qty; $_q <= $_effective_max && count( $_qty_opts ) < $qty_dropdown_count; $_q += $qty_step ) {
        $_qty_opts[] = $_q;
    }
  ?>
  <select id="tc-pdp-qty" class="tc-pdp__qty-select">
    <?php foreach ( $_qty_opts as $_qv ) : ?>
      <option value="<?php echo esc_attr( $_qv ); ?>"<?php selected( $_qv, $min_qty ); ?>><?php echo esc_html( $_qv ); ?></option>
    <?php endforeach; ?>
  </select>
  <?php else : ?>
  <div class="tc-pdp__qty-ctrl">
    <?php if ( $qty_changer ) : ?>
    <button class="tc-pdp__qty-btn" id="tc-qty-minus" type="button" aria-label="Decrease"><i class="bi bi-dash"></i></button>
    <?php endif; ?>
    <input type="number" id="tc-pdp-qty" class="tc-pdp__qty-input"
           value="<?php echo esc_attr( $min_qty ); ?>" min="<?php echo esc_attr( $min_qty ); ?>"
           <?php if ( $qty_ceiling > 0 ) : ?>max="<?php echo esc_attr( $qty_ceiling ); ?>"<?php endif; ?>
           step="<?php echo esc_attr( $qty_step ); ?>" <?php echo $qty_changer ? 'readonly' : ''; ?> />
    <?php if ( $qty_changer ) : ?>
    <button class="tc-pdp__qty-btn" id="tc-qty-plus" type="button" aria-label="Increase"><i class="bi bi-plus"></i></button>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ( $_stock_cap && $qty_ceiling === $stock_qty && ( $show_stock || $stock_qty < $min_qty + $qty_step ) ) : ?>
    <?php /* KI-123: the ceiling is the stock — say so when the count is shown anyway, or when the customer cannot go past the minimum. */ ?>
    <?php /* translators: %d: units available */ ?>
    <p class="tc-pdp__qty-hint"><?php echo esc_html( sprintf( __( 'Only %d available', 'titancart-lite' ), $stock_qty ) ); ?></p>
  <?php endif; ?>
</div>
<?php
// −/+ buttons. Moved from single.php's $tc_pdp_js (S512). NOWDOC on a footer
// stub handle; guarded so a second include binds nothing twice.
if ( ! wp_script_is( 'titancart-quantity-inline', 'enqueued' ) ) {
    $titancart_qty_js = <<<'JS'
(function() {
  var qtyInput = document.getElementById('tc-pdp-qty');
  var minusBtn = document.getElementById('tc-qty-minus');
  var plusBtn  = document.getElementById('tc-qty-plus');
  if (qtyInput && minusBtn && plusBtn) {
    var step = parseInt(qtyInput.step)||1, mn = parseInt(qtyInput.min)||1, mx = parseInt(qtyInput.max)||9999;
    minusBtn.addEventListener('click', function(){ qtyInput.value = Math.max(mn, (parseInt(qtyInput.value)||mn) - step); });
    plusBtn.addEventListener('click', function(){ qtyInput.value = Math.min(mx, (parseInt(qtyInput.value)||mn) + step); });
  }
})();
JS;
    wp_register_script( 'titancart-quantity-inline', false, array(), TITANCART_VERSION, true );
    wp_enqueue_script( 'titancart-quantity-inline' );
    wp_add_inline_script( 'titancart-quantity-inline', $titancart_qty_js );
}
