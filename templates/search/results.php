<?php
/**
 * Template: search/results.php
 *
 * Product search results page.
 * Reuses the same product card component as the shop grid.
 *
 * Available variables:
 *   $query    — sanitized search string
 *   $products — array of product rows
 *   $params   — pagination info (page, total_items, total_pages)
 *   $lang     — current language code
 *
 * Override: {theme}/titancart/search/results.php
 *
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$query    = $query    ?? '';
$products = $products ?? [];
$params   = $params   ?? [ 'page' => 1, 'total_items' => 0, 'total_pages' => 1 ];
$currency = apply_filters( 'titancart_currency_symbol', '$' );

get_header();
?>

<?php
$_tc_is_theme = defined( 'TITANCART_THEME_ACTIVE' );
$_banner_title = $query
    /* translators: %s: search query entered by the visitor. */
    ? sprintf( __( 'Search results for "%s"', 'titancart-lite' ), $query )
    : __( 'Search Products', 'titancart-lite' );
?>

<?php
// ── Page header (0.2.36: Storefront\PageHeader — Settings → General → Page Header).
// Returns false only for style "auto" on a non-TitanCart theme; then the
// in-container strip below prints, exactly as before.
$_ph_rendered = \TitanCart\Storefront\PageHeader::render( [
    'page'   => 'search',
    'title'  => $_banner_title,
    'crumbs' => [
        [ 'label' => __( 'Home', 'titancart-lite' ),   'url' => home_url( '/' ) ],
        [ 'label' => __( 'Shop', 'titancart-lite' ),   'url' => titancart_shop_url() ],
        [ 'label' => __( 'Search', 'titancart-lite' ) ],
    ],
] );
?>

<div class="tc-search" id="tc-search">

    <?php if ( ! $_ph_rendered ) : ?>
    <!-- Breadcrumb banner (Plugin) -->
    <div class="tc-search__banner">
        <div class="tc-search__banner-inner">
            <h1 class="tc-search__banner-title"><?php echo esc_html( $_banner_title ); ?></h1>
            <nav class="tc-search__breadcrumb">
                <a href="<?php echo esc_url( home_url( '/' ) ); ?>">Home</a>
                <span class="tc-sep">›</span>
                <a href="<?php echo esc_url( titancart_shop_url() ); ?>">Shop</a>
                <span class="tc-sep">›</span>
                <span>Search</span>
            </nav>
        </div>
    </div>
    <?php endif; ?>

    <div class="tc-search__content">

        <!-- Inline search form (SR5/SR14: always present, pre-filled with current query) -->
        <form class="tc-search__inline-form" action="<?php echo esc_url( home_url( '/search/' ) ); ?>" method="get">
            <div class="tc-search__input-wrap">
                <i class="bi bi-search"></i>
                <input type="text" name="q" class="tc-search__input"
                       value="<?php echo esc_attr( $query ); ?>"
                       placeholder="<?php esc_attr_e( 'Search products...', 'titancart-lite' ); ?>"
                       autocomplete="off" autofocus />
                <button type="submit" class="tc-btn tc-btn--primary tc-btn--sm"><?php esc_html_e( 'Search', 'titancart-lite' ); ?></button>
            </div>
        </form>

        <?php if ( $query ) : ?>

            <!-- Results count + view toggle (S520: the shop's grid / list / compact
                 toggle, same partial and script as the shop page) -->
            <div class="tc-shop__toolbar tc-search__toolbar">
                <p class="tc-search__count">
                    <?php
                    $total = (int) $params['total_items'];
                    if ( $total > 0 ) {
                        printf(
                            /* translators: %d: number of products found. */
                            esc_html( _n( '%d product found', '%d products found', $total, 'titancart-lite' ) ),
                            (int) $total
                        );
                    } else {
                        esc_html_e( 'No products found.', 'titancart-lite' );
                    }
                    ?>
                </p>
                <?php if ( ! empty( $products ) ) {
                    \TitanCart\Storefront\TemplateLoader::get_template( 'shop/view-toggle.php', [ 'grid_id' => 'tc-search-grid', 'view_key' => 'tc_view_mode' ] );
                } ?>
            </div>

            <?php if ( ! empty( $products ) ) : ?>

                <!-- Product grid (reuses same card component as shop) -->
                <div class="tc-product-grid" id="tc-search-grid">
                    <?php foreach ( $products as $product ) :
                        \TitanCart\Storefront\TemplateLoader::get_template( 'product/card.php', compact( 'product' ) );
                    endforeach; ?>
                </div>

                <!-- Pagination -->
                <?php if ( (int) $params['total_pages'] > 1 ) :
                    $current = (int) $params['page'];
                    $total_p = (int) $params['total_pages'];
                    $base_url = home_url( '/search/?q=' . urlencode( $query ) );
                ?>
                <nav class="tc-pagination" id="tc-search-pagination">
                    <?php if ( $current > 1 ) : ?>
                        <a href="<?php echo esc_url( $base_url . '&tc_page=' . ( $current - 1 ) ); ?>" class="tc-pagination__item">
                            <i class="bi bi-chevron-left"></i>
                        </a>
                    <?php endif; ?>

                    <?php for ( $i = 1; $i <= $total_p; $i++ ) :
                        if ( $total_p > 7 && $i > 3 && $i < $total_p - 2 && abs( $i - $current ) > 1 ) {
                            if ( $i === 4 || $i === $total_p - 3 ) echo '<span class="tc-pagination__dots">…</span>';
                            continue;
                        }
                        $cls = $i === $current ? 'tc-pagination__item tc-pagination__item--active' : 'tc-pagination__item';
                    ?>
                        <a href="<?php echo esc_url( $base_url . '&tc_page=' . $i ); ?>" class="<?php echo esc_attr( $cls ); ?>"><?php echo (int) $i; ?></a>
                    <?php endfor; ?>

                    <?php if ( $current < $total_p ) : ?>
                        <a href="<?php echo esc_url( $base_url . '&tc_page=' . ( $current + 1 ) ); ?>" class="tc-pagination__item">
                            <i class="bi bi-chevron-right"></i>
                        </a>
                    <?php endif; ?>
                </nav>
                <?php endif; ?>

            <?php else : ?>

                <!-- Empty state -->
                <div class="tc-search__empty">
                    <i class="bi bi-search"></i>
                    <h3><?php esc_html_e( 'No results found', 'titancart-lite' ); ?></h3>
                    <?php /* translators: %s: search query entered by the visitor. */ ?>
                    <p><?php printf( esc_html__( 'We couldn\'t find any products matching "%s". Try a different search term or browse our categories.', 'titancart-lite' ), esc_html( $query ) ); ?></p>
                    <a href="<?php echo esc_url( titancart_shop_url() ); ?>" class="tc-btn tc-btn--primary">Browse All Products</a>
                </div>

            <?php endif; ?>

            <?php
            // Pages matching search (when search_in_pages setting is ON).
            $pages = $pages ?? [];
            if ( ! empty( $pages ) ) : ?>
                <div class="tc-search__pages" style="margin-top:32px">
                    <h3 style="font-size:16px;font-weight:600;margin-bottom:16px;padding-bottom:8px;border-bottom:1px solid #e5e5e5">
                        <?php esc_html_e( 'Pages', 'titancart-lite' ); ?>
                    </h3>
                    <?php foreach ( $pages as $pg ) : ?>
                        <div style="margin-bottom:16px">
                            <a href="<?php echo esc_url( $pg['url'] ); ?>" style="font-size:15px;font-weight:500;color:#2563EB;text-decoration:none">
                                <?php echo esc_html( $pg['title'] ); ?>
                            </a>
                            <?php if ( ! empty( $pg['excerpt'] ) ) : ?>
                                <p style="font-size:13px;color:#737373;margin-top:4px;line-height:1.5"><?php echo esc_html( $pg['excerpt'] ); ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        <?php else : ?>

            <!-- No query yet (SR1) -->
            <div class="tc-search__empty">
                <i class="bi bi-search"></i>
                <h3><?php esc_html_e( 'What are you looking for?', 'titancart-lite' ); ?></h3>
                <p><?php esc_html_e( 'Enter a product name, category, or keyword above to find what you need.', 'titancart-lite' ); ?></p>
            </div>

        <?php endif; ?>

    </div>
</div>

<?php get_footer(); ?>
