<?php
/**
 * TitanCart product-page Options (add-on services) — every option of the product.
 *
 * Loops product/option.php once per option. Each option renders a
 * [data-option-id] wrapper that assets/js/cart.js collects on add
 * (window.titancartCollectSelection()); conditional options are driven by
 * assets/js/sequential-options.js.
 *
 * Shared by templates/product/single.php and by extension product pages
 * (B41 step 4, S512 — moved out of single.php unchanged). The caller decides
 * whether the product can be added right now; this partial only renders.
 *
 * Override: {theme}/titancart/product/options.php
 *
 * @var array $product Product array from StorefrontModule::build_template_data().
 *
 * @package TitanCart
 */

defined( 'ABSPATH' ) || exit;

$product    = ( isset( $product ) && is_array( $product ) ) ? $product : [];
$product_id = (int) ( $product['id'] ?? 0 );
$options    = $product['options'] ?? [];

if ( empty( $options ) || ! is_array( $options ) ) {
    return;
}

$show_option_modifiers = \TitanCart\Services\SettingsService::bool( 'general', 'catalog_display_option_modifiers', true );

foreach ( $options as $option ) :
    // B65 (S529) — a "File upload" option has no collection path yet (cart.js
    // never posts it, the cart never stores it), so the picker is not shown:
    // a control that silently discards the shopper's file is worse than none.
    // A required one never blocks the add (CartManager::check_required_options).
    if ( ( $option['type'] ?? 'S' ) === 'F' ) {
        continue;
    }
    \TitanCart\Storefront\TemplateLoader::get_template( 'product/option.php', compact( 'option', 'product_id', 'show_option_modifiers' ) );
endforeach;

// S513 — the price preview counts the chosen Options (titancart.php).
titancart_enqueue_pdp_price_preview();
