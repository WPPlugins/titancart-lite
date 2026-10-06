<?php
/**
 * Product page — specifications (the Attributes tab's read-only list).
 *
 * B50 (S519): one block per attribute group, side by side. Attributes outside
 * any group come first under no heading; each group follows under its name.
 * With no groups in play this is the single table the tab always drew.
 *
 * @var array $blocks     From titancart_pdp_spec_blocks().
 * @var array $extra_rows Rows the page adds to the first block (weight,
 *                        dimensions): [ [ 'name' => '', 'value' => '' ], … ].
 */

defined( 'ABSPATH' ) || exit;

$blocks     = isset( $blocks ) && is_array( $blocks ) ? $blocks : [];
$extra_rows = isset( $extra_rows ) && is_array( $extra_rows ) ? $extra_rows : [];

// Weight / dimensions belong with the ungrouped rows.
if ( $extra_rows ) {
    if ( ! $blocks || (int) $blocks[0]['group_id'] !== 0 ) {
        array_unshift( $blocks, [ 'group_id' => 0, 'name' => '', 'description' => '', 'rows' => [] ] );
    }
    foreach ( $extra_rows as $tc_extra ) {
        $blocks[0]['rows'][] = [ 'name' => (string) $tc_extra['name'], 'values' => [ (string) $tc_extra['value'] ] ];
    }
}
if ( ! $blocks ) {
    return;
}
$tc_grouped = count( $blocks ) > 1 || (int) $blocks[0]['group_id'] !== 0;
?>
<div class="tc-specs<?php echo $tc_grouped ? ' tc-specs--grouped' : ''; ?>">
  <?php foreach ( $blocks as $tc_block ) : ?>
    <div class="tc-specs__block">
      <?php if ( $tc_block['name'] !== '' ) : ?>
        <h4 class="tc-specs__heading"><?php echo esc_html( $tc_block['name'] ); ?></h4>
      <?php endif; ?>
      <?php if ( $tc_block['description'] !== '' ) : ?>
        <p class="tc-specs__desc"><?php echo esc_html( $tc_block['description'] ); ?></p>
      <?php endif; ?>
      <table class="tc-features-table">
        <tbody>
          <?php foreach ( $tc_block['rows'] as $tc_row ) : ?>
            <tr><th><?php echo esc_html( $tc_row['name'] ); ?></th><td><?php echo esc_html( implode( ', ', $tc_row['values'] ) ); ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endforeach; ?>
</div>
