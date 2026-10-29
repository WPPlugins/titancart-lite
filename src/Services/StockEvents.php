<?php
/**
 * StockEvents — one collector for stock-level crossings, whatever wrote the stock.
 *
 * F22 + F34 (S545). Before this, only ProductRepository::update_stock() — the delta
 * writer behind sales, order edits, RMA returns and the REST stock adjust — noticed a
 * crossing INTO the low-stock band, and nothing anywhere noticed the crossing back
 * INTO stock. The product editor, Bulk Edit, the group-member inline edit, the
 * variation generator, the WooCommerce import and the CSV import all write
 * stock_quantity directly and were silent.
 *
 * Every writer now calls note() with the quantity before and after. The collector
 * keeps one state per product for the request and flush() fires the events once,
 * on `shutdown` (ProductsModule registers that hook — this service makes no
 * WordPress call of its own beyond do_action, the thin event layer the engine
 * already uses):
 *
 *   titancart_product_low_stock( $product_id, $qty )
 *       one per product that entered the band, at most MAX_LOW_STOCK_EVENTS per
 *       request (webhooks and the admin bell get these as before);
 *   titancart_products_low_stock_digest( array $rows )
 *       once, when MORE THAN ONE product entered the band in the same request (an
 *       import, a bulk edit) — the admin-mail listener sends one digest and skips
 *       the per-product mail while in_digest() is true;
 *   titancart_product_back_in_stock( $product_id, $qty )
 *       one per product that went from out of stock (<= 0) to in stock (> 0) —
 *       the waitlist listener.
 *
 * Untracked products never cross anything. A product noted twice in one request
 * keeps its latest quantity; a later note that undoes a crossing removes it.
 *
 * @package TitanCart\Services
 */

namespace TitanCart\Services;

defined( 'ABSPATH' ) || exit;

final class StockEvents {

    /** Per-product low-stock events fired per request before the digest alone carries the rest. */
    public const MAX_LOW_STOCK_EVENTS = 25;

    /** @var array<int,int> product_id => quantity after the crossing into the band */
    private static array $down = [];

    /** @var array<int,int> product_id => quantity after the crossing back into stock */
    private static array $up = [];

    private static bool $in_digest = false;

    /**
     * Record a direct stock write (ProductRepository::save(), the CSV import).
     *
     * @param int  $product_id
     * @param int  $old_qty    Quantity before the write.
     * @param int  $new_qty    Quantity after the write.
     * @param bool $tracked    The product's track_inventory flag after the write.
     */
    public static function note( int $product_id, int $old_qty, int $new_qty, bool $tracked = true ): void {
        if ( $product_id <= 0 || ! $tracked || $old_qty === $new_qty ) {
            return;
        }

        $threshold = SettingsService::int( 'general', 'catalog_low_stock_threshold', 0 );

        // F34 — into the low-stock band (same rule as update_stock(): prev above
        // the threshold, now 1..threshold). Climbing back out, or selling out,
        // withdraws a crossing noted earlier in this request.
        if ( $threshold > 0 && $old_qty > $threshold && $new_qty > 0 && $new_qty <= $threshold ) {
            self::$down[ $product_id ] = $new_qty;
        } elseif ( isset( self::$down[ $product_id ] ) && ( $new_qty > $threshold || $new_qty <= 0 ) ) {
            unset( self::$down[ $product_id ] );
        }

        self::note_restock( $product_id, $old_qty, $new_qty );
    }

    /**
     * Record the upward crossing only. The delta writer (update_stock()) fires its
     * low-stock event inline as it always has; it reports the restock here.
     */
    public static function note_restock( int $product_id, int $old_qty, int $new_qty ): void {
        if ( $product_id <= 0 ) {
            return;
        }
        if ( $old_qty <= 0 && $new_qty > 0 ) {
            self::$up[ $product_id ] = $new_qty;
        } elseif ( isset( self::$up[ $product_id ] ) ) {
            if ( $new_qty <= 0 ) {
                unset( self::$up[ $product_id ] );
            } else {
                self::$up[ $product_id ] = $new_qty;
            }
        }
    }

    /** True while flush() is firing the per-product events that a digest will summarise. */
    public static function in_digest(): bool {
        return self::$in_digest;
    }

    /** What is waiting to fire (tests, diagnostics). */
    public static function pending(): array {
        return [ 'low_stock' => self::$down, 'back_in_stock' => self::$up ];
    }

    public static function reset(): void {
        self::$down      = [];
        self::$up        = [];
        self::$in_digest = false;
    }

    /**
     * Fire everything collected during the request. Hooked on `shutdown`; safe to
     * call more than once (the second call finds nothing). Never throws.
     */
    public static function flush(): void {
        $down = self::$down;
        $up   = self::$up;
        self::$down = [];
        self::$up   = [];

        try {
            if ( $down ) {
                $rows = [];
                foreach ( $down as $product_id => $qty ) {
                    $rows[] = [ 'product_id' => (int) $product_id, 'stock_quantity' => (int) $qty ];
                }

                self::$in_digest = count( $rows ) > 1;

                // The same System Logs warning update_stock() writes for a sale, so
                // an import or a bulk edit that empties the shelves is on record even
                // when the admin mail is switched off (second build — the first run
                // on demoxpert mailed but left no row).
                $threshold = SettingsService::int( 'general', 'catalog_low_stock_threshold', 0 );
                foreach ( $rows as $row ) {
                    \TitanCart\Core\LogService::warning( 'products', 'low_stock', sprintf(
                        'Product #%d stock is low: %d remaining (threshold: %d)',
                        $row['product_id'], $row['stock_quantity'], $threshold
                    ), [
                        'object_type' => 'product',
                        'object_id'   => $row['product_id'],
                    ] );
                }

                $fired = 0;
                foreach ( $rows as $row ) {
                    if ( $fired++ >= self::MAX_LOW_STOCK_EVENTS ) {
                        break;
                    }
                    do_action( 'titancart_product_low_stock', $row['product_id'], $row['stock_quantity'] );
                }

                if ( self::$in_digest ) {
                    do_action( 'titancart_products_low_stock_digest', $rows );
                }
                self::$in_digest = false;
            }

            foreach ( $up as $product_id => $qty ) {
                do_action( 'titancart_product_back_in_stock', (int) $product_id, (int) $qty );
            }
        } catch ( \Throwable $e ) {
            self::$in_digest = false;
            if ( function_exists( 'titancart_log' ) ) {
                titancart_log( '[TitanCart StockEvents] flush failed: ' . $e->getMessage() );
            }
        }
    }
}
