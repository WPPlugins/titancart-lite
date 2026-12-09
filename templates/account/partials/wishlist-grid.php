<?php
/**
 * Partial: account/partials/wishlist-grid.php — the wish-list product grid
 * (or its empty state) used by the customer's My Account → Wishlist section
 * AND, since 0.2.83 (B158), by the guest view of the same route. One partial,
 * never a copy (#819).
 *
 * @var array  $wl_items  Hydrated rows from WishlistManager::get_items()['items'].
 * @var string $symbol    Primary currency symbol.
 * @var bool   $readonly  B177 (0.2.87): a SHARED list seen by someone else — no
 *                        Remove button; Add to Cart stays (that is what the link is for).
 */
defined( 'ABSPATH' ) || exit;

$wl_items = $wl_items ?? [];
$symbol   = $symbol   ?? \TitanCart\Services\CurrencyService::primary_symbol();
$readonly = ! empty( $readonly );
?>
            <?php if ( ! empty( $wl_items ) ) : ?>
            <div class="tc-wishlist__grid">
                <?php foreach ( $wl_items as $wi ) :
                    $price      = (float) ( $wi['price'] ?? 0 );
                    $list_price = (float) ( $wi['list_price'] ?? 0 );
                    $has_sale   = $list_price > 0 && $list_price > $price;
                    $pname      = $wi['product_name'] ?? '';
                    $purl       = $wi['product_url'] ?? '#';
                    $thumb      = $wi['thumbnail_url'] ?? '';
                    $pid        = (int) ( $wi['product_id'] ?? 0 );
                    $status     = $wi['status'] ?? 'active';
                    $stock_st   = $wi['stock_status'] ?? 'in_stock';
                    $out        = ( $status !== 'active' || $stock_st === 'out_of_stock' );
                    $discount   = ( $has_sale && $list_price > 0 ) ? round( ( ( $list_price - $price ) / $list_price ) * 100 ) : 0;
                ?>
                <div class="product-card tc-wl-card" data-product-id="<?php echo (int) $pid; ?>">
                    <div class="product-card__image-wrap">
                        <a href="<?php echo esc_url( $purl ); ?>">
                            <?php if ( $thumb ) : ?>
                                <img src="<?php echo esc_url( $thumb ); ?>" alt="<?php echo esc_attr( $pname ); ?>" class="product-img" loading="lazy">
                            <?php else : ?>
                                <div class="product-img-placeholder"><i class="bi bi-image" style="font-size:2.5rem;color:#d4d4d4"></i></div>
                            <?php endif; ?>
                        </a>
                        <?php if ( $has_sale ) : ?>
                            <span class="product-card__badge">Sale</span>
                        <?php endif; ?>
                        <?php if ( ! $readonly ) : ?>
                        <button type="button" class="tc-wl-card__remove" data-product-id="<?php echo (int) $pid; ?>" title="Remove from wishlist">
                            <i class="bi bi-trash"></i>
                        </button>
                        <?php endif; ?>
                        <?php if ( ! $out ) : ?>
                        <div class="product-card__cart-overlay">
                            <button type="button" class="product-card__cart-btn tc-wl-add-cart" data-product-id="<?php echo (int) $pid; ?>">Add to Cart</button>
                        </div>
                        <?php else : ?>
                        <div class="product-card__cart-overlay product-card__cart-overlay--notify">
                            <span class="product-card__cart-btn" style="opacity:.7;cursor:default">Unavailable</span>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="product-card__body">
                        <a href="<?php echo esc_url( $purl ); ?>" class="product-title"><?php echo esc_html( $pname ); ?></a>
                        <div class="product-card__price-grid">
                            <?php if ( $has_sale ) : ?>
                                <span class="product-card__old-price"><?php echo esc_html( $symbol . number_format( $list_price, 2 ) ); ?></span>
                            <?php endif; ?>
                            <span class="product-card__current-price"><?php echo esc_html( $symbol . number_format( $price, 2 ) ); ?></span>
                            <?php if ( $discount > 0 ) : ?>
                                <span class="product-card__discount">-<?php echo esc_html( $discount ); ?>%</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else : ?>
            <div class="tc-dash__empty">
                <i class="bi bi-heart"></i>
                <p><?php echo $readonly ? esc_html__( 'This wish list is empty.', 'titancart-lite' ) : esc_html__( 'Your wishlist is empty.', 'titancart-lite' ); ?></p>
                <a href="<?php echo esc_url( titancart_shop_url() ); ?>" class="tc-btn tc-btn--primary">Browse Products</a>
            </div>
            <?php endif; ?>
