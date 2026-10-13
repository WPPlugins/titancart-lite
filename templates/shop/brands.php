<?php
/**
 * TitanCart brands page — every brand that has products (/brands/). 0.2.44.
 *
 * A brand is a choice of a Brand-purpose attribute; the list is in the
 * attribute's own choice order (attributes by position), each tile linking to
 * the brand's page. A brand with no logo shows its name; the count is the
 * number of active products carrying it.
 *
 * Override: {theme}/titancart/shop/brands.php
 *
 * @var array  $brands  BrandRepository::get_list() rows
 * @var string $lang
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$brands = $brands ?? [];

get_header();

$_ph_crumbs = [
    [ 'label' => __( 'Home', 'titancart-lite' ), 'url' => home_url( '/' ) ],
    [ 'label' => __( 'Brands', 'titancart-lite' ) ],
];
$_ph_rendered = \TitanCart\Storefront\PageHeader::render( [
    'page'   => 'brands',
    'title'  => __( 'Brands', 'titancart-lite' ),
    'crumbs' => $_ph_crumbs,
] );
?>

<div class="tc-shop tc-brands" id="tc-brands-page">

  <?php if ( ! $_ph_rendered ) : ?>
  <section class="tc-shop__banner">
    <div class="tc-shop__banner-inner">
      <h2 class="tc-shop__banner-title"><?php esc_html_e( 'Brands', 'titancart-lite' ); ?></h2>
      <nav class="tc-breadcrumb tc-breadcrumb--centered" aria-label="Breadcrumb">
        <a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Home', 'titancart-lite' ); ?></a>
        <i class="bi bi-chevron-right"></i>
        <span class="tc-breadcrumb__current"><?php esc_html_e( 'Brands', 'titancart-lite' ); ?></span>
      </nav>
    </div>
  </section>
  <?php endif; ?>

  <section class="tc-brands__content">
    <?php if ( empty( $brands ) ) : ?>
      <div class="tc-shop__empty tc-brands__empty">
        <i class="bi bi-tags"></i>
        <p><?php esc_html_e( 'No brands yet.', 'titancart-lite' ); ?></p>
      </div>
    <?php else : ?>
      <ul class="tc-brands__grid">
        <?php foreach ( $brands as $b ) :
            $b_name  = (string) ( $b['name'] ?? '' );
            $b_url   = (string) ( $b['url'] ?? '' );
            $b_logo  = (string) ( $b['logo_url'] ?? '' );
            $b_count = (int) ( $b['product_count'] ?? 0 );
            if ( $b_name === '' || $b_url === '' ) {
                continue;
            }
        ?>
          <li class="tc-brands__item<?php echo $b_logo !== '' ? ' tc-brands__item--has-logo' : ''; ?>">
            <a class="tc-brands__link" href="<?php echo esc_url( $b_url ); ?>">
              <span class="tc-brands__logo">
                <?php if ( $b_logo !== '' ) : ?>
                  <img src="<?php echo esc_url( $b_logo ); ?>" alt="<?php echo esc_attr( $b_name ); ?>" loading="lazy" />
                <?php else : ?>
                  <span class="tc-brands__initial" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( $b_name, 0, 1 ) ) ); ?></span>
                <?php endif; ?>
              </span>
              <span class="tc-brands__name"><?php echo esc_html( $b_name ); ?></span>
              <span class="tc-brands__count">
                <?php
                /* translators: %s: number of products */
                echo esc_html( sprintf( _n( '%s product', '%s products', $b_count, 'titancart-lite' ), number_format_i18n( $b_count ) ) );
                ?>
              </span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

</div>

<?php get_footer();
