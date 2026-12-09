<?php
/**
 * Partial: account/partials/wishlist-shared.php — someone ELSE's shared wish
 * list, opened from its share link (/my-account/wishlist/?tc_wishlist=KEY) by
 * any viewer, logged in or not (B177, 0.2.87).
 *
 * Included by core templates/account/dashboard.php and by the Marketplace
 * extension's account/dashboard.php before their login cards (#819 — one
 * partial, never a copy). Full-width, the same white panel as the guest wish
 * list; the grid is read-only (no Remove) and Add to Cart works for the viewer.
 * The `tc-wishlist--shared` class tells Wishlist+ (1.0.5) not to replace this
 * panel with the viewer's own list.
 *
 * @var array  $shared_wishlist  { owner_name: string, items: array } from StorefrontModule::build_template_data().
 * @var string $symbol           Primary currency symbol.
 * @since 0.2.87
 */
defined( 'ABSPATH' ) || exit;

$_tc_sw = is_array( $shared_wishlist ?? null ) ? $shared_wishlist : null;
if ( ! $_tc_sw ) {
    return;
}
$_tc_sw_items   = $_tc_sw['items'] ?? [];
$_tc_sw_owner   = (string) ( $_tc_sw['owner_name'] ?? '' );
/* translators: %s: list owner's first name */
$_tc_sw_heading = $_tc_sw_owner !== '' ? sprintf( __( "%s's Wishlist", 'titancart-lite' ), $_tc_sw_owner ) : __( 'Shared Wishlist', 'titancart-lite' );
$symbol         = $symbol ?? \TitanCart\Services\CurrencyService::primary_symbol();
?>
<div class="tc-account__guest-wishlist tc-account__shared-wishlist" style="max-width:1200px;margin:0 auto;padding:24px 16px 48px;">
    <div class="tc-wishlist tc-wishlist--shared">
        <div class="tc-wishlist__head">
            <h2><?php echo esc_html( $_tc_sw_heading ); ?></h2>
            <?php if ( ! empty( $_tc_sw_items ) ) : ?>
                <span class="tc-wishlist__count"><?php echo count( $_tc_sw_items ); ?> <?php echo count( $_tc_sw_items ) === 1 ? 'item' : 'items'; ?></span>
            <?php endif; ?>
        </div>
        <?php \TitanCart\Storefront\TemplateLoader::get_template( 'account/partials/wishlist-grid.php', [ 'wl_items' => $_tc_sw_items, 'symbol' => $symbol, 'readonly' => true ] ); ?>
    </div>
</div>
