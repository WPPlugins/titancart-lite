<?php
/**
 * TitanCart shop archive — ShopNest offcanvas filter layout.
 *
 * Override: {theme}/titancart/shop/archive.php
 *
 * @var array  $products      Product rows from the DB
 * @var array  $params        Pagination info
 * @var object $category      Current category (null on shop index)
 * @var int    $category_id   Current category ID (0 = all)
 * @var object $tag           Tag row (tag archive only)
 * @var object $brand         Brand row from BrandRepository (brand archive only, 0.2.44):
 *                            id, name, slug, url, logo_url, website_url, description, product_count
 * @var bool   $is_shortcode  True when via [titancart_shop]
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$products     = $products     ?? [];
$params       = $params       ?? [ 'page' => 1, 'total_items' => 0, 'total_pages' => 1 ];
$category     = $category     ?? null;
$category_id  = $category_id  ?? 0;
$tag          = ( isset( $tag ) && is_object( $tag ) && ! empty( $tag->name ) ) ? $tag : null; // hard guard against WP template-loader.php's foreach `$tag` leak (S123)
$brand        = ( isset( $brand ) && is_object( $brand ) && ! empty( $brand->name ) ) ? $brand : null; // brand archive (0.2.44)
$is_shortcode = $is_shortcode ?? false;
$filter_mode  = $filter_mode  ?? sanitize_key( $_GET['filter'] ?? '' );
$currency     = apply_filters( 'titancart_currency_symbol', '$' );

// ── Build sort options from Settings → Appearance ─────────────────────
$_ss = \TitanCart\Services\SettingsService::class;
$sort_map = [
    'sort_bestselling'   => [ 'value' => 'sales-desc',   'label' => __( 'Best Selling', 'titancart-lite' ) ],
    'sort_newest'        => [ 'value' => 'date-desc',    'label' => __( 'New Arrivals', 'titancart-lite' ) ],
    'sort_oldest'        => [ 'value' => 'date-asc',     'label' => __( 'Oldest First', 'titancart-lite' ) ],
    'sort_popularity'    => [ 'value' => 'rating-desc',  'label' => __( 'Top Rated', 'titancart-lite' ) ],
    'sort_price_low'     => [ 'value' => 'price-asc',    'label' => __( 'Price: Low to High', 'titancart-lite' ) ],
    'sort_price_high'    => [ 'value' => 'price-desc',   'label' => __( 'Price: High to Low', 'titancart-lite' ) ],
    'sort_alpha_az'      => [ 'value' => 'name-asc',     'label' => __( 'Name: A–Z', 'titancart-lite' ) ],
    'sort_alpha_za'      => [ 'value' => 'name-desc',    'label' => __( 'Name: Z–A', 'titancart-lite' ) ],
    'sort_discount_high' => [ 'value' => 'discount-desc', 'label' => __( 'Biggest Discount', 'titancart-lite' ) ],
    'sort_discount_low'  => [ 'value' => 'discount-asc',  'label' => __( 'Smallest Discount', 'titancart-lite' ) ],
];
$sort_options  = [];
foreach ( $sort_map as $setting_key => $opt ) {
    if ( $_ss::bool( 'appearance', $setting_key, in_array( $setting_key, [ 'sort_newest', 'sort_alpha_az', 'sort_price_low', 'sort_price_high', 'sort_popularity', 'sort_bestselling' ], true ) ) ) {
        $sort_options[] = $opt;
    }
}
// Fallback — always show at least New Arrivals.
if ( empty( $sort_options ) ) {
    $sort_options[] = [ 'value' => 'date-desc', 'label' => __( 'New Arrivals', 'titancart-lite' ) ];
}
// Default sort from settings — the same map the server-side lists use (B120, 0.2.78).
$default_sort_pair = \TitanCart\Storefront\StorefrontModule::default_sort();
$default_sort      = $default_sort_pair[0] . '-' . $default_sort_pair[1];
$grid_columns     = $_ss::int( 'appearance', 'columns_in_product_list', 4, 1, 6 ); // B136: feeds CSS repeat() — 0 collapsed the grid to one column.
$pag_type         = $_ss::get( 'appearance', 'pagination_type', 'numbers' );

// ── View mode settings (S520: one copy in titancart_view_mode_context(),
// shared with templates/shop/view-toggle.php and the search results page) ──
$_tc_vm        = titancart_view_mode_context();
$view_grid     = $_tc_vm['grid'];
$view_list     = $_tc_vm['list'];
$view_compact  = $_tc_vm['compact'];
$enabled_views = $_tc_vm['enabled_views'];
$default_view  = $_tc_vm['default_view'];
// The visitor's remembered view is per category when the setting says so
// (was titancartConfig.viewPerCategory in shop.js before S520).
$view_key      = ( $_ss::bool( 'appearance', 'view_selected_per_category', true ) && (int) ( $category_id ?? 0 ) )
    ? 'tc_view_mode_' . (int) $category_id
    : 'tc_view_mode';
$allow_compare = $_ss::bool( 'general', 'catalog_allow_compare', true );

// Filter-mode page titles & descriptions
$filter_meta = [
    'hidden-treasures' => [
        'title' => __( 'Hidden Treasures', 'titancart-lite' ),
        'desc'  => __( 'These products have secret cart discounts — add to cart to reveal your savings!', 'titancart-lite' ),
        'icon'  => 'bi-gift',
        'color' => '#d97706',
    ],
    'biggest-deals' => [
        'title' => __( 'Biggest Deals', 'titancart-lite' ),
        'desc'  => __( 'Our largest markdowns, sorted by biggest discount first.', 'titancart-lite' ),
        'icon'  => 'bi-tag',
        'color' => '#16a34a',
    ],
    'member-deals' => [
        'title' => __( 'Member Exclusive Deals', 'titancart-lite' ),
        'desc'  => __( 'Coming soon — join our membership for special pricing!', 'titancart-lite' ),
        'icon'  => 'bi-gem',
        'color' => '#2563eb',
    ],
];
$active_filter = $filter_meta[ $filter_mode ] ?? null;
// Page title precedence: filter-mode landing > brand archive > tag archive > category > shop default.
if ( $active_filter ) {
    $page_title = $active_filter['title'];
} elseif ( $brand ) {
    $page_title = $brand->name;
} elseif ( $tag ) {
    /* translators: %s = tag name */
    $page_title = sprintf( __( 'Products tagged "%s"', 'titancart-lite' ), $tag->name );
} elseif ( $category ) {
    $page_title = $category->name;
} else {
    $page_title = __( 'Shop', 'titancart-lite' );
}

/**
 * Filter the shop archive banner heading.
 *
 * Lets a theme or preset retitle the page-header banner — e.g. a marketplace
 * preset replacing the default "Shop" with custom copy — without overriding the
 * dynamic category / tag / filter titles unless it chooses to. The $ctx array
 * lets callbacks target only the bare shop index.
 *
 * @param string $page_title Resolved heading.
 * @param array  $ctx        Context: is_index (bool), category, tag, brand, filter_mode.
 */
$page_title = (string) apply_filters( 'titancart_shop_banner_title', $page_title, [
    'is_index'    => ( ! $active_filter && ! $tag && ! $brand && ! $category ),
    'category'    => $category,
    'tag'         => $tag,
    'brand'       => $brand,
    'filter_mode' => $filter_mode,
] );

if ( ! $is_shortcode ) { get_header(); }

// ── Page header (0.2.36) ─────────────────────────────────────────────────
// ONE renderer for every storefront page: Storefront\PageHeader, driven by
// Settings → General → Page Header (hero / compact, per-page + per-category
// images, legacy titancart-theme Customizer mods as the last fallback).
// render() returns false only for style "auto" on a non-TitanCart theme —
// then the compact in-container strip below is printed, exactly as before.
$_ph_crumbs = [ [ 'label' => __( 'Home', 'titancart-lite' ), 'url' => home_url( '/' ) ] ];
if ( $category ) {
    $_ph_crumbs[] = [ 'label' => __( 'Shop', 'titancart-lite' ), 'url' => titancart_shop_url() ];
    $_ph_crumbs[] = [ 'label' => $category->name ];
} elseif ( $brand ) {
    // Home › Brands › Name (0.2.44) — the list page is the brand's parent.
    $_ph_crumbs[] = [ 'label' => __( 'Brands', 'titancart-lite' ), 'url' => titancart_brands_url() ];
    $_ph_crumbs[] = [ 'label' => $brand->name ];
} elseif ( $tag ) {
    $_ph_crumbs[] = [ 'label' => __( 'Shop', 'titancart-lite' ), 'url' => titancart_shop_url() ];
    $_ph_crumbs[] = [ 'label' => sprintf( /* translators: %s = tag name */ __( 'Tag: %s', 'titancart-lite' ), $tag->name ) ];
} elseif ( $active_filter ) {
    $_ph_crumbs[] = [ 'label' => __( 'Shop', 'titancart-lite' ), 'url' => titancart_shop_url() ];
    $_ph_crumbs[] = [ 'label' => $active_filter['title'] ];
} else {
    $_ph_crumbs[] = [ 'label' => __( 'Shop', 'titancart-lite' ) ];
}
$_ph_rendered = \TitanCart\Storefront\PageHeader::render( [
    'page'        => $brand ? 'brands' : 'shop',   // Settings → Page Header has its own "Brands" row (0.2.44)
    'title'       => $page_title,
    'crumbs'      => $_ph_crumbs,
    'category_id' => (int) $category_id,
] );
?>

<div class="tc-shop" id="tc-shop-app"
     data-api="<?php echo esc_url( rest_url( 'titancart/v1/store' ) ); ?>"
     data-category="<?php echo esc_attr( $category_id ); ?>"
     data-tag-slug="<?php echo esc_attr( $tag->slug ?? '' ); ?>"
     data-brand-slug="<?php echo esc_attr( $brand->slug ?? '' ); ?>"
     data-symbol="<?php echo esc_attr( $currency ); ?>"
     data-filter="<?php echo esc_attr( $filter_mode ); ?>"
     data-enable-qv="<?php echo \TitanCart\Services\SettingsService::bool( 'appearance', 'enable_quick_view', true ) ? '1' : '0'; ?>"
     data-default-sort="<?php echo esc_attr( $default_sort ); ?>"
     data-grid-cols="<?php echo esc_attr( $grid_columns ); ?>"
     data-default-view="<?php echo esc_attr( $default_view ); ?>"
     data-views="<?php echo esc_attr( implode( ',', $enabled_views ) ); ?>"
     data-allow-compare="<?php echo $allow_compare ? '1' : '0'; ?>"
data-wishlist-on="<?php echo \TitanCart\REST\Extensions\ExtensionsController::is_active( 'wishlist' ) ? '1' : '0'; ?>"
     data-total-pages="<?php echo (int) $params['total_pages']; ?>"
     data-page="<?php echo (int) ( $params['page'] ?? 1 ); // B125 (0.2.78): the page the server rendered — Load more / infinite scroll / the pager continue from it. ?>"
     data-front-page="<?php echo is_front_page() ? '1' : '0'; // B125: a shop hosted on the front page keeps the address bar unchanged (its pager hrefs are "#"). ?>"
     data-per-page="<?php echo (int) ( $params['per_page'] ?? $params['items_per_page'] ?? 0 ); // B103 (0.2.77): shop.js forwards it so AJAX pages match the rendered page size. Routes pass per_page; the shortcode passes the product list's own items_per_page. ?>"
     style="--tc-grid-cols: <?php echo (int) $grid_columns; ?>">

  <?php if ( ! $_ph_rendered ) : ?>
  <!-- ═══ Page Header Banner (Plugin — inside container; style "auto" on a non-TitanCart theme) ═══ -->
  <section class="tc-shop__banner">
    <div class="tc-shop__banner-inner">
      <h2 class="tc-shop__banner-title"><?php echo esc_html( $page_title ); ?></h2>
      <nav class="tc-breadcrumb tc-breadcrumb--centered" aria-label="Breadcrumb">
        <a href="<?php echo esc_url( home_url( '/' ) ); ?>">Home</a>
        <i class="bi bi-chevron-right"></i>
        <?php if ( $category ) : ?>
          <a href="<?php echo esc_url( titancart_shop_url() ); ?>">Shop</a>
          <i class="bi bi-chevron-right"></i>
          <span class="tc-breadcrumb__current"><?php echo esc_html( $category->name ); ?></span>
        <?php elseif ( $brand ) : ?>
          <a href="<?php echo esc_url( titancart_brands_url() ); ?>"><?php esc_html_e( 'Brands', 'titancart-lite' ); ?></a>
          <i class="bi bi-chevron-right"></i>
          <span class="tc-breadcrumb__current"><?php echo esc_html( $brand->name ); ?></span>
        <?php elseif ( $tag ) : ?>
          <a href="<?php echo esc_url( titancart_shop_url() ); ?>">Shop</a>
          <i class="bi bi-chevron-right"></i>
          <span class="tc-breadcrumb__current"><?php echo esc_html( sprintf( /* translators: %s = tag name */ __( 'Tag: %s', 'titancart-lite' ), $tag->name ) ); ?></span>
        <?php elseif ( $active_filter ) : ?>
          <a href="<?php echo esc_url( titancart_shop_url() ); ?>">Shop</a>
          <i class="bi bi-chevron-right"></i>
          <span class="tc-breadcrumb__current"><?php echo esc_html( $active_filter['title'] ); ?></span>
        <?php else : ?>
          <span class="tc-breadcrumb__current">Shop</span>
        <?php endif; ?>
      </nav>
    </div>
  </section>
  <?php endif; ?>

  <?php if ( $active_filter ) : ?>
  <!-- ═══ Filter Mode Banner ═══ -->
  <div class="tc-filter-banner" style="background:<?php echo esc_attr( $active_filter['color'] ); ?>10; border-left:4px solid <?php echo esc_attr( $active_filter['color'] ); ?>; padding:16px 24px; border-radius:8px; margin:20px 0 0; display:flex; align-items:center; gap:14px;">
    <i class="bi <?php echo esc_attr( $active_filter['icon'] ); ?>" style="font-size:24px; color:<?php echo esc_attr( $active_filter['color'] ); ?>;"></i>
    <div>
      <p style="margin:0; font-size:14px; color:#333; font-weight:500;"><?php echo esc_html( $active_filter['desc'] ); ?></p>
    </div>
  </div>
  <?php endif; ?>

  <?php if ( $brand ) : ?>
    <?php \TitanCart\Storefront\TemplateLoader::get( 'shop/brand-header.php', [ 'brand' => $brand ] ); // logo · description · website (0.2.44) ?>
  <?php endif; ?>

  <!-- ═══ Shop Content ═══ -->
  <section class="tc-shop__content">

    <!-- Filter toggle (fixed left edge, rotated — ShopNest style) -->
    <button class="tc-shop__filter-toggle" id="tc-filter-toggle" type="button">
      <i class="bi bi-funnel"></i>
      <span>Filter</span>
    </button>

    <!-- ═══ Offcanvas Filter Panel ═══ -->
    <div class="tc-offcanvas-overlay" id="tc-filter-overlay" hidden></div>
    <aside class="tc-offcanvas" id="tc-filter-panel" aria-label="Filters">
      <div class="tc-offcanvas__header">
        <h5 class="tc-offcanvas__title">Filter</h5>
        <button class="tc-offcanvas__close" id="tc-filter-close" type="button" aria-label="Close">
          <i class="bi bi-x-lg"></i>
        </button>
      </div>
      <div class="tc-offcanvas__body" id="tc-filter-body">
        <!-- Active filter chips card -->
        <div class="tc-filter-card" id="tc-active-card" hidden>
          <div class="tc-filter-card__header">
            <h6>Filter</h6>
            <a href="#" class="tc-filter-card__clear" id="tc-active-clear">Clear all</a>
          </div>
          <div class="tc-filter-card__chips" id="tc-active-filters"></div>
        </div>

        <!-- JS populates filter section cards here from /store/filters API -->
        <div class="tc-offcanvas__loading" id="tc-filter-loading">
          <div class="tc-spinner"></div>
          <span>Loading filters…</span>
        </div>
      </div>
      <div class="tc-offcanvas__footer">
        <button class="tc-btn tc-btn--outline tc-btn--sm" id="tc-filter-clear" type="button">Clear All</button>
        <button class="tc-btn tc-btn--primary tc-btn--sm" id="tc-filter-apply" type="button">Apply Filters</button>
      </div>
    </aside>

    <!-- ═══ Products Area ═══ -->
    <div class="tc-shop__products">

      <!-- Toolbar -->
      <div class="tc-shop__toolbar">
        <p class="tc-shop__found">Found <strong id="tc-product-count"><?php echo (int) $params['total_items']; ?></strong> items</p>
        <div class="tc-shop__sort">
          <span class="tc-shop__sort-label">Sort by:</span>
          <div class="tc-shop__sort-dropdown">
            <select class="tc-shop__sort-select" id="tc-sort">
              <?php foreach ( $sort_options as $opt ) : ?>
                <option value="<?php echo esc_attr( $opt['value'] ); ?>"<?php echo $opt['value'] === $default_sort ? ' selected' : ''; ?>><?php echo esc_html( $opt['label'] ); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <?php // S520: shared toggle partial (also on the search results page); view-mode.js drives it.
        \TitanCart\Storefront\TemplateLoader::get_template( 'shop/view-toggle.php', [ 'grid_id' => 'tc-product-grid', 'view_key' => $view_key ] ); ?>
      </div>

      <?php
      // B103 (0.2.77): pager links carry a real ?tc_page=N so they work before /
      // without shop.js (which still intercepts the click via data-page). A shop
      // hosted on the front page keeps "#": WordPress would resolve the extra
      // query var there to the blog index. A closure, not a named function —
      // a shortcode can include this template twice in one request.
      $tc_pager_front = is_front_page();
      $tc_pager_href  = static function ( int $n ) use ( $tc_pager_front ): string {
          if ( $tc_pager_front ) {
              return '#';
          }
          return $n > 1 ? add_query_arg( 'tc_page', $n ) : remove_query_arg( 'tc_page' );
      };

      // Top pagination — only for numbered pages mode.
      $pagination_on_top = \TitanCart\Services\SettingsService::bool( 'appearance', 'pagination_on_top', false );
      if ( $pagination_on_top && $pag_type === 'numbers' && (int) $params['total_pages'] > 1 ) :
          $current = (int) $params['page'];
          $total   = (int) $params['total_pages'];
      ?>
      <nav class="tc-pagination tc-pagination--top" id="tc-pagination-top" style="margin-bottom:16px">
        <a href="<?php echo esc_url( $tc_pager_href( max( 1, $current - 1 ) ) ); ?>" class="tc-pagination__item" data-page="<?php echo (int) max( 1, $current - 1 ); ?>"><i class="bi bi-chevron-double-left"></i></a>
        <?php foreach ( titancart_pager_window( $current, $total ) as $i ) : // B155 (0.2.81): first, last, current ±2 — shop.js redraws the same window ?>
            <?php if ( $i === 'gap' ) : ?>
            <span class="tc-pagination__gap" aria-hidden="true">&hellip;</span>
            <?php elseif ( $i === $current ) : ?>
            <span class="tc-pagination__item tc-pagination__item--active" aria-current="page"><?php echo (int) $i; ?></span>
            <?php else : ?>
            <a href="<?php echo esc_url( $tc_pager_href( $i ) ); ?>" class="tc-pagination__item" data-page="<?php echo (int) $i; ?>"><?php echo (int) $i; ?></a>
            <?php endif; ?>
        <?php endforeach; ?>
        <a href="<?php echo esc_url( $tc_pager_href( min( $total, $current + 1 ) ) ); ?>" class="tc-pagination__item" data-page="<?php echo (int) min( $total, $current + 1 ); ?>"><i class="bi bi-chevron-double-right"></i></a>
      </nav>
      <?php endif; ?>

      <!-- Product Grid -->
      <div class="tc-product-grid" id="tc-product-grid">
        <?php if ( ! empty( $products ) ) : ?>
          <?php foreach ( $products as $product ) :
            \TitanCart\Storefront\TemplateLoader::get_template( 'product/card.php', compact( 'product' ) );
          endforeach; ?>
        <?php else : ?>
          <div class="tc-shop__empty" id="tc-empty-state">
            <i class="bi bi-box-seam" style="font-size:48px;color:#d4d4d4"></i>
            <p><?php esc_html_e( 'No products found.', 'titancart-lite' ); ?></p>
            <p class="tc-muted"><?php esc_html_e( 'Try adjusting your filters or browse all products.', 'titancart-lite' ); ?></p>
          </div>
        <?php endif; ?>
      </div>

      <!-- Pagination -->
      <?php if ( (int) $params['total_pages'] > 1 ) : ?>
        <?php if ( $pag_type === 'load_more' ) : ?>
          <nav class="tc-pagination" id="tc-pagination">
            <button type="button" class="tc-pagination__load-more" id="tc-load-more">Load more products</button>
          </nav>
        <?php elseif ( $pag_type === 'infinite_scroll' ) : ?>
          <nav class="tc-pagination" id="tc-pagination">
            <div class="tc-pagination__scroll-sentinel" id="tc-scroll-sentinel"><div class="tc-spinner tc-spinner--sm"></div></div>
          </nav>
        <?php else : ?>
          <nav class="tc-pagination" id="tc-pagination">
            <?php
            $current = (int) $params['page'];
            $total   = (int) $params['total_pages'];
            ?>
            <a href="<?php echo esc_url( $tc_pager_href( max( 1, $current - 1 ) ) ); ?>" class="tc-pagination__item" data-page="<?php echo (int) max( 1, $current - 1 ); ?>"><i class="bi bi-chevron-double-left"></i></a>
            <?php foreach ( titancart_pager_window( $current, $total ) as $i ) : // B155 (0.2.81): first, last, current ±2 — shop.js redraws the same window ?>
              <?php if ( $i === 'gap' ) : ?>
              <span class="tc-pagination__gap" aria-hidden="true">&hellip;</span>
              <?php elseif ( $i === $current ) : ?>
              <span class="tc-pagination__item tc-pagination__item--active" aria-current="page"><?php echo (int) $i; ?></span>
              <?php else : ?>
              <a href="<?php echo esc_url( $tc_pager_href( $i ) ); ?>" class="tc-pagination__item" data-page="<?php echo (int) $i; ?>"><?php echo (int) $i; ?></a>
              <?php endif; ?>
            <?php endforeach; ?>
            <a href="<?php echo esc_url( $tc_pager_href( min( $total, $current + 1 ) ) ); ?>" class="tc-pagination__item" data-page="<?php echo (int) min( $total, $current + 1 ); ?>"><i class="bi bi-chevron-double-right"></i></a>
          </nav>
        <?php endif; ?>
      <?php endif; ?>

    </div><!-- .tc-shop__products -->

  </section>

  <!-- Loading overlay -->
  <div class="tc-shop__loading" id="tc-loading" hidden>
    <div class="tc-spinner tc-spinner--lg"></div>
  </div>

</div>

<?php if ( ! $is_shortcode ) { get_footer(); }
