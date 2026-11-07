<?php
/**
 * Tax Module — bootstrapper.
 *
 * Responsibilities:
 *   1. Hook into `titancart_checkout_tax_total` filter so CheckoutManager
 *      receives the real tax amount calculated from classes + zones + rates.
 *   2. Register REST routes (TaxController).
 *   3. Seed a default tax class on first activation.
 *
 * Filter signature (from CheckoutManager.php):
 *   apply_filters('titancart_checkout_tax_total', 0.0, $cart, $shipping_address, $billing_address)
 *   apply_filters('titancart_checkout_tax_breakdown', [], $cart, $shipping_address, $billing_address)
 *     → per-rate lines [{class_id, name, rate, taxable_amount, amount, includes_tax}]
 *       stored on the order (tc_orders.taxes) for Revenue Reports → Tax (B90, S554).
 *
 * @package TitanCart\Modules\Tax
 */

namespace TitanCart\Modules\Tax;

use TitanCart\REST\Tax\TaxController;

defined( 'ABSPATH' ) || exit;

class TaxModule {

    /**
     * Breakdown behind the most recent calculate_tax_total() call, so the
     * breakdown filter can answer without re-running zone/rate resolution.
     * Consumed (and cleared) by provide_tax_breakdown().
     */
    private ?array $last_breakdown = null;

    /**
     * Initialise the Tax module.
     * Called from Plugin::boot() before `titancart_loaded` fires.
     */
    public static function init(): void {
        $instance = new self();

        // 1. Inject the real tax total into checkout totals.
        //    Signature: apply_filters('titancart_checkout_tax_total',
        //                            0.0, $cart, $shipping_address, $billing_address)
        add_filter( 'titancart_checkout_tax_total', [ $instance, 'calculate_tax_total' ], 10, 4 );

        //    B90 (S554): the per-rate lines behind that total, for the order record.
        add_filter( 'titancart_checkout_tax_breakdown', [ $instance, 'provide_tax_breakdown' ], 10, 4 );

        // 2. REST routes.
        add_action( 'rest_api_init', [ $instance, 'register_routes' ] );

        // 3. Seed defaults once on first activation.
        add_action( 'titancart_loaded', [ $instance, 'maybe_seed_defaults' ] );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // CHECKOUT TAX FILTER
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Filter: `titancart_checkout_tax_total`
     *
     * @param  float  $default          Always 0.0.
     * @param  array  $cart             Full cart array from CartManager.
     * @param  array  $shipping_address Shipping address from checkout.
     * @param  array  $billing_address  Billing address from checkout (not used by default —
     *                                  tax is based on shipping destination, which is standard
     *                                  for most jurisdictions; the billing address is passed
     *                                  through in case a third-party filter needs it).
     * @return float
     */
    public function calculate_tax_total(
        float $default,
        array $cart,
        array $shipping_address,
        array $billing_address
    ): float {
        // Determine which address to tax against.
        // The standard (and default) is the shipping destination.
        // Third-party code can override this behaviour by hooking at a higher priority.
        $tax_address = apply_filters(
            'titancart_tax_address',
            $shipping_address,
            $billing_address,
            $cart
        );

        // B90 (S554): resolve the per-class breakdown once and keep it, so the
        // 'titancart_checkout_tax_breakdown' filter (provide_tax_breakdown) hands
        // CheckoutManager the very lines this total was summed from. Same math as
        // TaxManager::calculate_for_cart().
        $manager   = new TaxManager();
        $breakdown = $manager->get_rate_breakdown( $cart, $tax_address );

        $this->last_breakdown = $breakdown;

        $total = 0.0;
        foreach ( $breakdown as $entry ) {
            $total += (float) ( $entry['tax_amount'] ?? 0 );
        }

        return round( $total, 2 );
    }

    /**
     * Filter: `titancart_checkout_tax_breakdown` (B90, S554)
     *
     * Returns the per-rate tax lines for the order record, in the shape the
     * Revenue Reports → Tax report reads from tc_orders.taxes:
     *   [{class_id, name, rate, taxable_amount, amount, includes_tax}]
     *
     * Serves the breakdown captured by calculate_tax_total() in this request;
     * if a higher-priority filter short-circuited that call, it resolves a fresh
     * breakdown against the same taxed address.
     *
     * @param  array $default          Lines added by earlier filters (normally []).
     * @param  array $cart
     * @param  array $shipping_address
     * @param  array $billing_address
     * @return array
     */
    public function provide_tax_breakdown(
        $default,
        array $cart,
        array $shipping_address,
        array $billing_address
    ): array {
        $breakdown = $this->last_breakdown;
        if ( $breakdown === null ) {
            $tax_address = apply_filters( 'titancart_tax_address', $shipping_address, $billing_address, $cart );
            $breakdown   = ( new TaxManager() )->get_rate_breakdown( $cart, $tax_address );
        }
        $this->last_breakdown = null;

        $lines = [];
        foreach ( $breakdown as $entry ) {
            $lines[] = [
                'class_id'       => (int) ( $entry['class_id'] ?? 0 ),
                'name'           => (string) ( $entry['class_name'] ?? 'Tax' ),
                'rate'           => round( (float) ( $entry['rate_percent'] ?? 0 ), 4 ),
                'taxable_amount' => round( (float) ( $entry['taxable_amount'] ?? 0 ), 4 ),
                'amount'         => round( (float) ( $entry['tax_amount'] ?? 0 ), 4 ),
                'includes_tax'   => ! empty( $entry['includes_tax'] ),
            ];
        }

        return array_merge( is_array( $default ) ? $default : [], $lines );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // REST ROUTES
    // ══════════════════════════════════════════════════════════════════════════

    public function register_routes(): void {
        ( new TaxController() )->register_routes();
    }

    // ══════════════════════════════════════════════════════════════════════════
    // DEFAULT SEEDING
    // ══════════════════════════════════════════════════════════════════════════

    public function maybe_seed_defaults(): void {
        ( new TaxManager() )->maybe_seed_defaults();
    }
}
