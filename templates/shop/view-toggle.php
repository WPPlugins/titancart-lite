<?php
/**
 * Toolbar — view mode toggle (grid / list / compact).
 *
 * S520: one partial for the shop archive AND the search results page; the
 * buttons are driven by assets/js/view-mode.js (handle titancart-view-mode).
 * Printed even when a single view is enabled (hidden by CSS) so the script
 * can still apply the store default to the grid.
 *
 * @var string $grid_id  id of the product grid this toggle controls.
 * @var string $view_key localStorage key for the visitor's remembered choice.
 */

defined( 'ABSPATH' ) || exit;

$tc_vm    = titancart_view_mode_context();
$grid_id  = isset( $grid_id ) && $grid_id !== '' ? (string) $grid_id : 'tc-product-grid';
$view_key = isset( $view_key ) && $view_key !== '' ? (string) $view_key : 'tc_view_mode';
$tc_multi = count( $tc_vm['enabled_views'] ) > 1;
?>
<div class="tc-shop__view-toggle<?php echo $tc_multi ? '' : ' tc-shop__view-toggle--single'; ?>" id="tc-view-toggle"
     data-tc-view-grid="<?php echo esc_attr( $grid_id ); ?>"
     data-views="<?php echo esc_attr( implode( ',', $tc_vm['enabled_views'] ) ); ?>"
     data-default-view="<?php echo esc_attr( $tc_vm['default_view'] ); ?>"
     data-key="<?php echo esc_attr( $view_key ); ?>">
  <?php if ( $tc_multi ) : ?>
    <?php if ( $tc_vm['grid'] ) : ?>
    <button type="button" class="tc-shop__view-btn" data-view="grid" title="<?php esc_attr_e( 'Grid view', 'titancart-lite' ); ?>">
      <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="1" y="1" width="6" height="6" rx="1"/><rect x="9" y="1" width="6" height="6" rx="1"/><rect x="1" y="9" width="6" height="6" rx="1"/><rect x="9" y="9" width="6" height="6" rx="1"/></svg>
    </button>
    <?php endif; ?>
    <?php if ( $tc_vm['list'] ) : ?>
    <button type="button" class="tc-shop__view-btn" data-view="list" title="<?php esc_attr_e( 'List view', 'titancart-lite' ); ?>">
      <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="1" y="1.5" width="4" height="4" rx="1"/><line x1="7" y1="3.5" x2="15" y2="3.5"/><rect x="1" y="7.5" width="4" height="4" rx="1"/><line x1="7" y1="9.5" x2="15" y2="9.5"/></svg>
    </button>
    <?php endif; ?>
    <?php if ( $tc_vm['compact'] ) : ?>
    <button type="button" class="tc-shop__view-btn" data-view="compact" title="<?php esc_attr_e( 'Compact list', 'titancart-lite' ); ?>">
      <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><line x1="1" y1="2.5" x2="15" y2="2.5"/><line x1="1" y1="6" x2="15" y2="6"/><line x1="1" y1="9.5" x2="15" y2="9.5"/><line x1="1" y1="13" x2="15" y2="13"/></svg>
    </button>
    <?php endif; ?>
  <?php endif; ?>
</div>
