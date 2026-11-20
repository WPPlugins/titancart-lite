<?php
/**
 * Checkout Module bootstrapper.
 *
 * @package TitanCart\Modules\Checkout
 */

namespace TitanCart\Modules\Checkout;

use TitanCart\REST\Checkout\CheckoutController;

defined( 'ABSPATH' ) || exit;

class CheckoutModule {

    public function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
        // NOTE: order-received rewrite handled by StorefrontModule (tc_order_received).
        //       Do NOT register a competing rewrite here.
        add_shortcode( 'titancart_checkout', [ $this, 'checkout_shortcode' ] );
    }

    public function register_routes(): void {
        ( new CheckoutController() )->register_routes();
    }

    /** [titancart_checkout] */
    public function checkout_shortcode(): string {
        \TitanCart\Storefront\StorefrontModule::ensure_assets( 'checkout' ); // B157 (0.2.81): builder-meta pages
        $manager = new CheckoutManager();
        $data    = $manager->get_checkout_data();
        // B92-1b (S555): is_shortcode → the template skips get_header()/get_footer().
        return \TitanCart\Storefront\TemplateLoader::get_template(
            'checkout/checkout.php',
            [ 'data' => $data, 'is_shortcode' => true ],
            true
        );
    }

    public static function init(): void {
        new self();
    }
}
