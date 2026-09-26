<?php
/**
 * TitanCart variation-group selector (separate-product model, KI-21).
 *
 * One row per variation attribute (Color, Size, ...). Every choice is its own
 * product: picking one loads that member's page. The wrapper's data-current
 * holds the loaded member's {feature_id: variant_id}; the add-to-cart request
 * must send that object as `variation_combo` so CartManager can confirm a
 * deliberate selection. On core's product page assets/js/cart.js does that.
 * Any other product page that includes this partial has to send it itself.
 *
 * Shared by templates/product/single.php and by extension product pages
 * (S510 — moved out of single.php unchanged, so there is one selector to
 * maintain). Renders nothing when the product is not in a variation group.
 *
 * Override: {theme}/titancart/product/variation-group.php
 *
 * @var array      $product Product array from StorefrontModule::build_template_data().
 * @var array|null $sizing  Optional sizing chart. When set, the Size row links to the Size Guide tab.
 *
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$product = ( isset( $product ) && is_array( $product ) ) ? $product : [];
$sizing  = $sizing ?? null;
$vg      = $product['variation_group'] ?? null;

if ( ! $vg || empty( $vg['axes'] ) ) {
    return;
}

$product_id    = (int) ( $product['id'] ?? 0 );
$current_combo = $vg['current_combo'] ?? [];
?>
<div class="tc-pdp__variations" id="tc-variations"
     data-members="<?php echo esc_attr( wp_json_encode( $vg['members'] ) ); ?>"
     data-current="<?php echo esc_attr( wp_json_encode( $current_combo ) ); ?>">
  <?php foreach ( $vg['axes'] as $axis ) :
    $fid      = $axis['feature_id'];
    $atype    = $axis['type']; // E=Color Swatches, I=Image tiles, T=Size Pills, S=Dropdown
    $selected = isset( $current_combo[ $fid ] ) ? (int) $current_combo[ $fid ] : 0;
  ?>
    <div class="tc-pdp__var-axis" data-feature="<?php echo esc_attr( $fid ); ?>">
      <p class="tc-pdp__var-label">
        <?php
        /* translators: %s: variation attribute name, e.g. Color */
        echo esc_html( sprintf( __( 'Select %s', 'titancart-lite' ), $axis['name'] ) );
        ?>
        <?php if ( $sizing && strtolower( $axis['name'] ) === 'size' ) : ?>
          <a href="#" class="tc-pdp__size-guide-link" onclick="document.querySelector('[data-tab=sizing]').click();return false;"><?php esc_html_e( 'Size Guide', 'titancart-lite' ); ?></a>
        <?php endif; ?>
      </p>

      <?php if ( $atype === 'E' ) : ?>
        <div class="tc-pdp__var-swatches">
          <?php foreach ( $axis['variants'] as $v ) :
            $active = (int) $v['id'] === $selected ? ' tc-pdp__var-swatch--active' : '';
            $hex    = $v['color_hex'] ?: '';
          ?>
            <button type="button" class="tc-pdp__var-swatch<?php echo esc_attr( $active ); ?>"
                    data-feature="<?php echo esc_attr( $fid ); ?>"
                    data-variant="<?php echo esc_attr( $v['id'] ); ?>"
                    data-hex="<?php echo esc_attr( $hex ); ?>"
                    title="<?php echo esc_attr( $v['name'] ); ?>">
              <span class="tc-pdp__var-swatch-circle" style="background:<?php echo esc_attr( titancart_card_swatch_hex( $v['name'], $hex ) ); ?>"></span>
            </button>
          <?php endforeach; ?>
        </div>

      <?php elseif ( $atype === 'I' ) : ?>
        <?php
        // Build variant_id → member image lookup for this axis
        $var_images = [];
        foreach ( $vg['members'] as $_m ) {
            $combo = $_m['combination'] ?? [];
            if ( isset( $combo[ $fid ] ) && ! empty( $_m['image'] ) ) {
                $var_images[ (int) $combo[ $fid ] ] = $_m['image'];
            }
        }
        ?>
        <div class="tc-pdp__var-images">
          <?php foreach ( $axis['variants'] as $v ) :
            $active   = (int) $v['id'] === $selected ? ' tc-pdp__var-img--active' : '';
            $img_url  = $var_images[ (int) $v['id'] ] ?? '';
          ?>
            <button type="button" class="tc-pdp__var-img<?php echo esc_attr( $active ); ?>"
                    data-feature="<?php echo esc_attr( $fid ); ?>"
                    data-variant="<?php echo esc_attr( $v['id'] ); ?>"
                    title="<?php echo esc_attr( $v['name'] ); ?>">
              <?php if ( $img_url ) : ?>
                <img src="<?php echo esc_url( $img_url ); ?>" alt="<?php echo esc_attr( $v['name'] ); ?>" loading="lazy" />
              <?php else : ?>
                <span class="tc-pdp__var-img-placeholder"><b><?php echo esc_html( titancart_variant_initials( $v['name'] ) ); ?></b><small><?php echo esc_html( $v['name'] ); ?></small></span>
              <?php endif; ?>
            </button>
          <?php endforeach; ?>
        </div>

      <?php elseif ( $atype === 'S' ) : ?>
        <select class="tc-select tc-pdp__var-select" data-feature="<?php echo esc_attr( $fid ); ?>" aria-label="<?php echo esc_attr( $axis['name'] ); ?>">
          <option value="">
            <?php
            /* translators: %s: variation attribute name, e.g. Size */
            echo esc_html( sprintf( __( 'Choose %s', 'titancart-lite' ), $axis['name'] ) );
            ?>
          </option>
          <?php foreach ( $axis['variants'] as $v ) : ?>
            <option value="<?php echo esc_attr( $v['id'] ); ?>" <?php selected( (int) $v['id'], $selected ); ?>>
              <?php echo esc_html( $v['name'] ); ?>
            </option>
          <?php endforeach; ?>
        </select>

      <?php else : /* T = Size Pills, or any other type */ ?>
        <div class="tc-pdp__var-pills">
          <?php foreach ( $axis['variants'] as $v ) :
            $active = (int) $v['id'] === $selected ? ' tc-pdp__var-pill--active' : '';
          ?>
            <button type="button" class="tc-pdp__var-pill<?php echo esc_attr( $active ); ?>"
                    data-feature="<?php echo esc_attr( $fid ); ?>"
                    data-variant="<?php echo esc_attr( $v['id'] ); ?>">
              <?php echo esc_html( $v['name'] ); ?>
            </button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php
// Selection behaviour. WP.org R2: NOWDOC + strtr() slots, attached to a footer
// stub handle. Guarded so a second include on the same page binds nothing twice.
if ( ! wp_script_is( 'titancart-variation-group-inline', 'enqueued' ) ) {
    $titancart_vg_sym = wp_json_encode( apply_filters( 'titancart_currency_symbol', '$' ) );
    $titancart_vg_js  = <<<'JS'
(function() {
  'use strict';
  var varWrap = document.getElementById('tc-variations');
  if (!varWrap) return;

  var members = JSON.parse(varWrap.dataset.members||'[]');
  var currentSel = JSON.parse(varWrap.dataset.current||'{}');
  var SYM = %%SYM%%;

  var CMAP = {'red':'#EF4444','blue':'#3B82F6','green':'#22C55E','yellow':'#EAB308','orange':'#F97316','purple':'#A855F7','pink':'#EC4899','black':'#171717','white':'#FAFAFA','gray':'#6B7280','navy':'#1E3A5F','beige':'#D4B896','gold':'#D4AF37','silver':'#C0C0C0','teal':'#14B8A6','coral':'#F87171','indigo':'#6366F1','brown':'#92400E','cream':'#FFFDD0'};
  varWrap.querySelectorAll('.tc-pdp__var-swatch').forEach(function(btn) {
    var c = btn.querySelector('.tc-pdp__var-swatch-circle');
    if (c && !btn.dataset.hex) { var l = (btn.title||'').toLowerCase(); if (CMAP[l]) c.style.background = CMAP[l]; }
  });

  function onSelect(fid, vid) {
    currentSel[fid] = parseInt(vid);
    var m = findMember(currentSel);
    if (m) applyVariation(m);
  }

  varWrap.querySelectorAll('.tc-pdp__var-swatch, .tc-pdp__var-pill, .tc-pdp__var-img').forEach(function(btn) {
    btn.addEventListener('click', function() {
      var axis = btn.closest('.tc-pdp__var-axis');
      if (axis) axis.querySelectorAll('.tc-pdp__var-swatch, .tc-pdp__var-pill, .tc-pdp__var-img').forEach(function(b) {
        b.classList.remove('tc-pdp__var-swatch--active','tc-pdp__var-pill--active','tc-pdp__var-img--active');
      });
      var cls = btn.classList.contains('tc-pdp__var-swatch') ? 'tc-pdp__var-swatch--active'
              : btn.classList.contains('tc-pdp__var-img') ? 'tc-pdp__var-img--active'
              : 'tc-pdp__var-pill--active';
      btn.classList.add(cls);
      onSelect(btn.dataset.feature, btn.dataset.variant);
    });
  });

  varWrap.querySelectorAll('.tc-pdp__var-select').forEach(function(sel) {
    sel.addEventListener('change', function() {
      if (sel.value) onSelect(sel.dataset.feature, sel.value);
    });
  });

  function findMember(sel) {
    for (var i=0;i<members.length;i++) { var m=members[i],c=m.combination||{},ok=true;
      for (var f in sel) { if (String(c[f])!==String(sel[f])) { ok=false; break; } }
      if (ok) return m; } return null;
  }

  function applyVariation(m) {
    // Each variation is a separate product — navigate to its page
    if (m.url && m.product_id !== %%PID%%) {
      window.location.href = m.url;
      return;
    }
    // Same product (shouldn't normally happen) — update inline. Every lookup
    // is null-checked: these elements exist on core's product page only.
    var pe = document.getElementById('tc-pdp-price');
    if (pe) pe.textContent = SYM + parseFloat(m.price).toFixed(2);
    var we = document.querySelector('.tc-pdp__price-was');
    var de = document.querySelector('.tc-pdp__price-discount');
    if (m.list_price > m.price && m.list_price > 0) {
      var d = Math.round(((m.list_price-m.price)/m.list_price)*100);
      if (we) { we.textContent = SYM+parseFloat(m.list_price).toFixed(2); we.style.display=''; }
      if (de) { de.textContent = '-'+d+'%'; de.style.display=''; }
    } else { if (we) we.style.display='none'; if (de) de.style.display='none'; }
    if (m.image) { var mi=document.getElementById('tc-pdp-main-img'); if(mi) mi.src=m.image; }
    var cb = document.querySelector('.tc-pdp__add-btn');
    if (cb) { cb.dataset.productId=m.product_id; cb.disabled=m.stock_status!=='in_stock'; }
  }
})();
JS;
    $titancart_vg_js = strtr( $titancart_vg_js, [ '%%SYM%%' => $titancart_vg_sym, '%%PID%%' => (string) $product_id ] );
    wp_register_script( 'titancart-variation-group-inline', false, array(), TITANCART_VERSION, true );
    wp_enqueue_script( 'titancart-variation-group-inline' );
    wp_add_inline_script( 'titancart-variation-group-inline', $titancart_vg_js );
}
