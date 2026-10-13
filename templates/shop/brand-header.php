<?php
/**
 * TitanCart brand header — logo, description and website link at the top of
 * a brand's page (/brands/{slug}/), printed by shop/archive.php between the
 * page-header banner and the product grid. 0.2.44.
 *
 * Override: {theme}/titancart/shop/brand-header.php
 *
 * @var object $brand  BrandRepository row: name, slug, url, logo_url,
 *                     website_url, description, product_count
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$brand = ( isset( $brand ) && is_object( $brand ) ) ? $brand : null;
if ( ! $brand ) {
    return;
}

$brand_logo = (string) ( $brand->logo_url ?? '' );
$brand_desc = trim( (string) ( $brand->description ?? '' ) );
$brand_site = (string) ( $brand->website_url ?? '' );
$brand_host = $brand_site !== '' ? (string) wp_parse_url( $brand_site, PHP_URL_HOST ) : '';

// Nothing to say beyond the banner title? Print nothing.
if ( $brand_logo === '' && $brand_desc === '' && $brand_site === '' ) {
    return;
}
?>
<section class="tc-brand-header<?php echo $brand_logo !== '' ? ' tc-brand-header--has-logo' : ''; ?>">
  <?php if ( $brand_logo !== '' ) : ?>
    <div class="tc-brand-header__logo">
      <img src="<?php echo esc_url( $brand_logo ); ?>" alt="<?php echo esc_attr( $brand->name ); ?>" loading="lazy" />
    </div>
  <?php endif; ?>
  <div class="tc-brand-header__body">
    <?php if ( $brand_desc !== '' ) : ?>
      <div class="tc-brand-header__desc"><?php echo wp_kses_post( wpautop( $brand_desc ) ); ?></div>
    <?php endif; ?>
    <?php if ( $brand_site !== '' ) : ?>
      <a class="tc-brand-header__site" href="<?php echo esc_url( $brand_site ); ?>" target="_blank" rel="noopener nofollow">
        <i class="bi bi-box-arrow-up-right"></i>
        <?php echo esc_html( $brand_host !== '' ? preg_replace( '/^www\./', '', $brand_host ) : $brand_site ); ?>
      </a>
    <?php endif; ?>
  </div>
</section>
