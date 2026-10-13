<?php
/**
 * TitanCart product-page attribute indicators + shared-variation selectors.
 *
 * Single-value color swatches / size pills for the product's own attributes,
 * and — for a "shared variation" attribute with more than one value — the
 * interactive selector (buttons or a dropdown) whose choice rides the
 * add-to-cart request as `shared_variants` (assets/js/cart.js →
 * window.titancartCollectSelection()). The price preview (shared with Options)
 * is titancart_enqueue_pdp_price_preview() in titancart.php (S513).
 *
 * Shared by templates/product/single.php and by extension product pages
 * (B41 step 4, S512 — moved out of single.php unchanged, as S510 did for
 * product/variation-group.php). Renders nothing when there is nothing to show.
 *
 * Override: {theme}/titancart/product/attributes.php
 *
 * @var array $product Product array from StorefrontModule::build_template_data().
 *
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$product    = ( isset( $product ) && is_array( $product ) ) ? $product : [];
$product_id = (int) ( $product['id'] ?? 0 );
$features   = $product['features'] ?? [];
$images     = $product['images'] ?? [];
$currency   = apply_filters( 'titancart_currency_symbol', '$' );
$vg         = $product['variation_group'] ?? null;

// Color-name-to-hex fallback map (same values as JS CMAP used for variation swatches).
$tc_cmap = [
    'red'=>'#EF4444','blue'=>'#3B82F6','green'=>'#22C55E','yellow'=>'#EAB308',
    'orange'=>'#F97316','purple'=>'#A855F7','pink'=>'#EC4899','black'=>'#171717',
    'white'=>'#FAFAFA','gray'=>'#6B7280','grey'=>'#6B7280','navy'=>'#1E3A5F',
    'beige'=>'#D4B896','gold'=>'#D4AF37','silver'=>'#C0C0C0','teal'=>'#14B8A6',
    'coral'=>'#F87171','indigo'=>'#6366F1','brown'=>'#92400E','cream'=>'#FFFDD0',
    'maroon'=>'#800000','olive'=>'#808000','cyan'=>'#06B6D4','magenta'=>'#D946EF',
    'charcoal'=>'#374151','ivory'=>'#FFFFF0','lavender'=>'#A78BFA','mint'=>'#34D399',
    'peach'=>'#FDBA74','rose'=>'#FB7185','burgundy'=>'#7F1D1D','tan'=>'#D2B48C',
    'turquoise'=>'#2DD4BF','khaki'=>'#BDB76B','salmon'=>'#FA8072','plum'=>'#9333EA',
    'slate'=>'#64748B','wine'=>'#722F37','rust'=>'#B45309','sand'=>'#C2B280',
    'sky blue'=>'#38BDF8','forest green'=>'#166534','hot pink'=>'#EC4899',
    'light blue'=>'#93C5FD','dark blue'=>'#1E40AF','light green'=>'#86EFAC',
    'dark green'=>'#166534','light gray'=>'#D1D5DB','dark gray'=>'#374151',
    'space gray'=>'#4B5563',
];

// Determine which feature IDs are already shown as interactive variation selectors.
$vg_axis_fids = [];
if ( $vg && ! empty( $vg['axes'] ) ) {
    foreach ( $vg['axes'] as $_ax ) {
        $vg_axis_fids[] = (int) $_ax['feature_id'];
    }
}

// Collect features that should render as visual indicators:
// - Must have a variant_id and variant_name (select-type with a chosen value)
// - Type E (color swatch) OR purpose variation_split/variation_shared (size pill)
// - NOT already rendered as an interactive variation axis
// - NOT brand-purpose attributes (brands display as text, not swatches)
// Group by feature_id so multiple values (e.g. two colors) share one label row.
$visual_groups = []; // keyed by feature_id
foreach ( $features as $_f ) {
    $fid     = (int) ( $_f['feature_id'] ?? 0 );
    $ftype   = $_f['feature_type']   ?? '';
    $fpurp   = $_f['feature_purpose'] ?? '';
    $vname   = $_f['variant_name']   ?? '';
    $vid     = (int) ( $_f['variant_id'] ?? 0 );
    $hex     = $_f['color_hex']      ?? '';

    // #5: a feature flagged show_on_pdp = 0 (pure storefront filter, e.g.
    // Color Family) never renders on the PDP, even as a visual swatch.
    // Default 1 (column absent / NULL) preserves every legacy feature.
    if ( isset( $_f['show_on_pdp'] ) && (int) $_f['show_on_pdp'] === 0 ) continue;

    if ( ! $vid || $vname === '' ) continue;
    if ( in_array( $fid, $vg_axis_fids, true ) ) continue;

    // For type E (color — not brand), resolve hex via DB value or CMAP name-based fallback.
    $is_brand = ( $fpurp === 'brand' );
    if ( $ftype === 'E' && ! $is_brand && ! $hex ) {
        $hex = $tc_cmap[ strtolower( trim( $vname ) ) ] ?? '';
    }

    $is_color = ( $ftype === 'E' && ! $is_brand );
    $is_variation_attr = in_array( $fpurp, [ 'variation_split', 'variation_shared' ], true );

    // S31 — brand no longer renders as an attribute row; it's shown as the
    // eyebrow above the product title (mirrors the cards). Only colors +
    // variation attributes remain as visual indicator rows.
    if ( $is_color || $is_variation_attr ) {
        // Brands always render as text, even if feature_type is E.
        $effective_type = $is_brand ? 'brand' : $ftype;
        if ( ! isset( $visual_groups[ $fid ] ) ) {
            $visual_groups[ $fid ] = [
                'feature_id'   => $fid,
                'feature_name' => $_f['feature_name'] ?? '',
                'type'         => $effective_type,
                'purpose'      => $fpurp,
                'values'       => [],
            ];
        }
        $visual_groups[ $fid ]['values'][] = [
            'variant_id'   => $vid,
            'variant_name' => $vname,
            'color_hex'    => $hex,
            'image_url'    => $_f['variant_image_url'] ?? '',
            'image_id'     => (int) ( $_f['image_id'] ?? 0 ),
            // S478: per-variant price modifier of a shared variation — the product's own
            // amount or the attribute's site-wide amount (titancart.php helper decides).
            'modifier'     => ( $fpurp === 'variation_shared' && function_exists( 'titancart_product_shared_variation_prices' ) )
                ? (float) ( titancart_product_shared_variation_prices( $product_id )[ (int) $fid ][ (int) $vid ] ?? 0 )
                : 0.0,
        ];
    }
}

if ( empty( $visual_groups ) ) {
    return;
}
?>
<div class="tc-pdp__attr-indicators">
  <?php foreach ( $visual_groups as $_vg ) :
    $is_shared = ( $_vg['purpose'] === 'variation_shared' && count( $_vg['values'] ) > 1 );
  ?>
    <div class="tc-pdp__attr-indicator<?php echo $is_shared ? ' tc-pdp__shared-variation' : ''; ?>"
         <?php if ( $is_shared ) : ?>data-feature-id="<?php echo esc_attr( $_vg['feature_id'] ); ?>"<?php endif; ?>>
      <p class="tc-pdp__var-label"><?php echo esc_html( $_vg['feature_name'] ); ?>
        <?php if ( $is_shared && $_vg['type'] !== 'S' ) : // the dropdown already shows the choice — no echo beside the label (Sean, S478) ?>
          <span class="tc-pdp__var-selected-label" id="tc-shared-label-<?php echo esc_attr( $_vg['feature_id'] ); ?>"><?php echo esc_html( $_vg['values'][0]['variant_name'] ); ?></span>
        <?php endif; ?>
      </p>
      <?php if ( $is_shared && $_vg['type'] === 'S' ) : ?>
        <?php // S478: display type "Dropdown" for a shared variation — one <select>, first choice pre-selected. ?>
        <select class="tc-select tc-pdp__shared-select" data-feature-id="<?php echo esc_attr( $_vg['feature_id'] ); ?>" aria-label="<?php echo esc_attr( $_vg['feature_name'] ); ?>">
          <?php foreach ( $_vg['values'] as $_vi => $_va ) :
            $_mod       = (float) ( $_va['modifier'] ?? 0 );
            $_mod_label = 0.0 !== $_mod ? ( ( $_mod > 0 ? '+' : '-' ) . $currency . number_format( abs( $_mod ), 2 ) ) : '';
          ?>
            <option value="<?php echo esc_attr( $_va['variant_id'] ); ?>"
                    data-variant-name="<?php echo esc_attr( $_va['variant_name'] ); ?>"
                    data-price-modifier="<?php echo esc_attr( $_mod ); ?>"
                    <?php selected( $_vi, 0 ); ?>><?php echo esc_html( $_va['variant_name'] . ( $_mod_label ? ' (' . $_mod_label . ')' : '' ) ); ?></option>
          <?php endforeach; ?>
        </select>
      <?php else : ?>
      <?php foreach ( $_vg['values'] as $_vi => $_va ) : ?>
        <?php if ( $is_shared ) : ?>
          <?php
          // S478: "+$5.00" / "-$2.00" label for a variant that changes the price.
          $_mod       = (float) ( $_va['modifier'] ?? 0 );
          $_mod_label = 0.0 !== $_mod ? ( ( $_mod > 0 ? '+' : '-' ) . $currency . number_format( abs( $_mod ), 2 ) ) : '';
          ?>
          <?php if ( $_vg['type'] === 'I' ) : ?>
            <?php
            // Use variant's own image if assigned, fall back to product's main image
            $vi_url = ! empty( $_va['image_url'] ) ? $_va['image_url'] : '';
            if ( ! $vi_url ) {
                $vi_url = ! empty( $images[0]['thumbnail'] ) ? $images[0]['thumbnail'] : ( ! empty( $images[0]['thumb'] ) ? $images[0]['thumb'] : ( $images[0]['url'] ?? '' ) );
            }
            // Find matching gallery image index + full-size URL for main image swap
            $vi_gallery_idx = -1;
            $vi_full_url    = '';
            if ( ! empty( $_va['image_id'] ) ) {
                foreach ( $images as $_gi => $_gimg ) {
                    if ( (int) ( $_gimg['image_id'] ?? $_gimg['id'] ?? 0 ) === (int) $_va['image_id'] ) {
                        $vi_gallery_idx = $_gi;
                        $vi_full_url    = $_gimg['url'] ?? '';
                        break;
                    }
                }
            }
            ?>
            <button type="button"
                    class="tc-pdp__var-img tc-pdp__shared-btn<?php echo $_vi === 0 ? ' tc-pdp__shared-btn--active tc-pdp__var-img--active' : ''; ?>"
                    data-variant-id="<?php echo esc_attr( $_va['variant_id'] ); ?>"
                    data-variant-name="<?php echo esc_attr( $_va['variant_name'] ); ?>"
                    data-price-modifier="<?php echo esc_attr( $_mod ); ?>"
                    <?php if ( $vi_gallery_idx >= 0 ) : ?>data-gallery-index="<?php echo esc_attr( $vi_gallery_idx ); ?>"<?php endif; ?>
                    <?php if ( $vi_full_url ) : ?>data-full-url="<?php echo esc_url( $vi_full_url ); ?>"<?php endif; ?>
                    title="<?php echo esc_attr( $_va['variant_name'] . ( $_mod_label ? ' (' . $_mod_label . ')' : '' ) ); ?>">
              <?php if ( $vi_url ) : ?>
                <img src="<?php echo esc_url( $vi_url ); ?>" alt="<?php echo esc_attr( $_va['variant_name'] ); ?>" loading="lazy" />
              <?php else : ?>
                <span class="tc-pdp__var-img-placeholder"><b><?php echo esc_html( titancart_variant_initials( $_va['variant_name'] ) ); ?></b><small><?php echo esc_html( $_va['variant_name'] ); ?></small></span>
              <?php endif; ?>
            </button>
          <?php elseif ( $_vg['type'] === 'E' ) : ?>
            <button type="button"
                    class="tc-pdp__attr-swatch tc-pdp__shared-btn<?php echo $_vi === 0 ? ' tc-pdp__shared-btn--active' : ''; ?>"
                    data-variant-id="<?php echo esc_attr( $_va['variant_id'] ); ?>"
                    data-variant-name="<?php echo esc_attr( $_va['variant_name'] ); ?>"
                    data-price-modifier="<?php echo esc_attr( $_mod ); ?>"
                    title="<?php echo esc_attr( $_va['variant_name'] . ( $_mod_label ? ' (' . $_mod_label . ')' : '' ) ); ?>">
              <span class="tc-pdp__var-swatch-circle" style="background:<?php echo esc_attr( titancart_card_swatch_hex( $_va['variant_name'], $_va['color_hex'] ?? '' ) ); ?>"></span>
            </button>
          <?php else : ?>
            <button type="button"
                    class="tc-pdp__attr-pill tc-pdp__shared-btn<?php echo $_vi === 0 ? ' tc-pdp__shared-btn--active' : ''; ?>"
                    data-variant-id="<?php echo esc_attr( $_va['variant_id'] ); ?>"
                    data-variant-name="<?php echo esc_attr( $_va['variant_name'] ); ?>"
                    data-price-modifier="<?php echo esc_attr( $_mod ); ?>">
              <?php echo esc_html( $_va['variant_name'] ); ?><?php if ( $_mod_label ) : ?> <span class="tc-pdp__pill-mod"><?php echo esc_html( $_mod_label ); ?></span><?php endif; ?>
            </button>
          <?php endif; ?>
        <?php else : ?>
          <?php if ( $_vg['type'] === 'I' ) : ?>
            <?php
            $vi_url = ! empty( $_va['image_url'] ) ? $_va['image_url'] : '';
            if ( ! $vi_url ) {
                $vi_url = ! empty( $images[0]['thumbnail'] ) ? $images[0]['thumbnail'] : ( ! empty( $images[0]['thumb'] ) ? $images[0]['thumb'] : ( $images[0]['url'] ?? '' ) );
            }
            ?>
            <span class="tc-pdp__var-img" title="<?php echo esc_attr( $_va['variant_name'] ); ?>">
              <?php if ( $vi_url ) : ?>
                <img src="<?php echo esc_url( $vi_url ); ?>" alt="<?php echo esc_attr( $_va['variant_name'] ); ?>" loading="lazy" />
              <?php else : ?>
                <span class="tc-pdp__var-img-placeholder"><b><?php echo esc_html( titancart_variant_initials( $_va['variant_name'] ) ); ?></b><small><?php echo esc_html( $_va['variant_name'] ); ?></small></span>
              <?php endif; ?>
            </span>
          <?php elseif ( $_vg['type'] === 'E' ) : ?>
            <span class="tc-pdp__attr-swatch" title="<?php echo esc_attr( $_va['variant_name'] ); ?>">
              <span class="tc-pdp__var-swatch-circle" style="background:<?php echo esc_attr( titancart_card_swatch_hex( $_va['variant_name'], $_va['color_hex'] ?? '' ) ); ?>"></span>
            </span>
          <?php elseif ( $_vg['type'] === 'brand' ) : ?>
            <?php $_brand_href = ! empty( $_va['variant_id'] ) ? ( new \TitanCart\Modules\Products\BrandRepository() )->url_for_variant( (int) $_va['variant_id'] ) : ''; // 0.2.44 ?>
            <?php if ( $_brand_href !== '' ) : ?>
              <a href="<?php echo esc_url( $_brand_href ); ?>" class="tc-pdp__attr-brand tc-pdp__attr-brand--link"><?php echo esc_html( $_va['variant_name'] ); ?></a>
            <?php else : ?>
              <span class="tc-pdp__attr-brand"><?php echo esc_html( $_va['variant_name'] ); ?></span>
            <?php endif; ?>
          <?php else : ?>
            <span class="tc-pdp__attr-pill"><?php echo esc_html( $_va['variant_name'] ); ?></span>
          <?php endif; ?>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php endif; // shared dropdown vs. per-value controls ?>
    </div>
  <?php endforeach; ?>
</div>
<?php
// Shared-variation selection + price preview. Moved from single.php's
// $tc_pdp_js (S512). WP.org R2: NOWDOC on a footer stub handle; guarded so a
// second include on the same page binds nothing twice. Every element lookup is
// null-checked — the gallery ids exist on core's product page only.
if ( ! wp_script_is( 'titancart-attributes-inline', 'enqueued' ) ) {
    $titancart_attr_js = <<<'JS'
(function() {
    var groups = document.querySelectorAll('.tc-pdp__shared-variation');
    if (!groups.length) return;

    // S513: the price preview moved to titancart_enqueue_pdp_price_preview()
    // (titancart.php) — one copy that also counts Options.

    groups.forEach(function(group) {
      var fid = group.dataset.featureId;
      var btns = group.querySelectorAll('.tc-pdp__shared-btn');
      var label = document.getElementById('tc-shared-label-' + fid);

      // S478: display type "Dropdown" — the <select> is the control.
      var sel = group.querySelector('.tc-pdp__shared-select');
      if (sel) {
        sel.addEventListener('change', function() {
          var o = sel.options[sel.selectedIndex];
          if (label) label.textContent = o ? (o.dataset.variantName || o.textContent) : '';
        });
        return;
      }

      btns.forEach(function(btn) {
        btn.addEventListener('click', function() {
          // Update active state
          btns.forEach(function(b) { b.classList.remove('tc-pdp__shared-btn--active', 'tc-pdp__var-img--active'); });
          btn.classList.add('tc-pdp__shared-btn--active');
          if (btn.classList.contains('tc-pdp__var-img')) btn.classList.add('tc-pdp__var-img--active');
          // Update label text
          if (label) label.textContent = btn.dataset.variantName || '';
          // Swap main gallery image to variant's linked image
          var fullUrl = btn.dataset.fullUrl;
          var galIdx  = btn.dataset.galleryIndex;
          if (fullUrl) {
            var main = document.getElementById('tc-pdp-main-img');
            if (main) main.src = fullUrl;
          }
          if (galIdx !== undefined && galIdx !== null) {
            var thumb = document.querySelector('.tc-pdp__thumb[data-index="' + galIdx + '"]');
            if (thumb) {
              document.querySelectorAll('.tc-pdp__thumb').forEach(function(b){ b.classList.remove('tc-pdp__thumb--active'); });
              thumb.classList.add('tc-pdp__thumb--active');
            }
          }
        });
      });
    });
})();
JS;
    wp_register_script( 'titancart-attributes-inline', false, array(), TITANCART_VERSION, true );
    wp_enqueue_script( 'titancart-attributes-inline' );
    wp_add_inline_script( 'titancart-attributes-inline', $titancart_attr_js );
}
titancart_enqueue_pdp_price_preview();
