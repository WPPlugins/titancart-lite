<?php
/**
 * Gateway Registry.
 *
 * Singleton store that maps gateway slugs to their PHP class names.
 * Gateways register themselves on the `titancart_register_gateways` action
 * which fires during PaymentsModule::init().
 *
 * Usage (third-party gateway):
 *
 *   add_action( 'titancart_register_gateways', function ( $registry ) {
 *       $registry->register( 'mygateway', \MyPlugin\MyGateway::class );
 *   } );
 *
 * Usage (retrieve + instantiate):
 *
 *   $gateway = GatewayRegistry::instance()->make( 'stripe' );
 *
 * @package TitanCart\Modules\Payments
 */

namespace TitanCart\Modules\Payments;

defined( 'ABSPATH' ) || exit;

class GatewayRegistry {

    /** @var GatewayRegistry|null */
    private static ?GatewayRegistry $instance = null;

    /** @var array<string, class-string<PaymentGatewayInterface>> slug → FQCN */
    private array $gateways = [];

    private function __construct() {}

    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Register a gateway class against a slug.
     *
     * @param  string $slug   Unique key (e.g. 'stripe', 'paypal', 'cod').
     * @param  string $class  Fully-qualified class name implementing PaymentGatewayInterface.
     * @throws \InvalidArgumentException If the class does not implement the interface.
     */
    public function register( string $slug, string $class ): void {
        if ( ! is_a( $class, PaymentGatewayInterface::class, true ) ) {
            throw new \InvalidArgumentException(
                esc_html( "TitanCart GatewayRegistry: '{$class}' must implement PaymentGatewayInterface." )
            );
        }
        $this->gateways[ $slug ] = $class;
    }

    /**
     * Check if a gateway slug is registered.
     *
     * @param  string $slug
     * @return bool
     */
    public function has( string $slug ): bool {
        return isset( $this->gateways[ $slug ] );
    }

    /**
     * Instantiate and return the gateway for a given slug.
     *
     * @param  string $slug
     * @return PaymentGatewayInterface|null  Null if slug not registered.
     */
    public function make( string $slug ): ?PaymentGatewayInterface {
        if ( ! $this->has( $slug ) ) {
            return null;
        }
        $class = $this->gateways[ $slug ];
        return new $class();
    }

    /**
     * Return all registered gateway slugs.
     *
     * @return string[]
     */
    public function slugs(): array {
        return array_keys( $this->gateways );
    }

    /**
     * Return the full registry map (slug → class name).
     *
     * @return array<string, string>
     */
    public function all(): array {
        return $this->gateways;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // CREDENTIAL AUDIT (S506 — B21/B25)
    // ══════════════════════════════════════════════════════════════════════════
    //
    // One list of "what a row of gateway X cannot transact without", read by
    // BOTH the admin (the Needs Setup badge in PaymentsController) and the
    // storefront (CheckoutManager drops rows that fail it from the picker).
    // Before S506 the map lived only in the admin controller, so the badge
    // knew a row was broken while the checkout kept offering it.

    /**
     * Settings keys a gateway row must have non-empty before it can take a
     * payment. Keys are the `key` values from the gateway's get_settings_fields().
     * sandbox_mode only swaps endpoints — one credential set per row either way.
     *
     * Offline methods (cod, bank_transfer, check) have nothing to miss and are
     * absent from the map on purpose. Third-party gateways declare theirs via
     * the `titancart_gateway_required_credentials` filter.
     *
     * @param  string $slug
     * @return string[]
     */
    public static function required_credentials( string $slug ): array {
        $map = apply_filters( 'titancart_gateway_required_credentials', [
            'stripe'        => [ 'publishable_key', 'secret_key' ],
            'paypal'        => [ 'client_id', 'client_secret' ],
            'venmo'         => [ 'client_id', 'client_secret' ],
            'square'        => [ 'application_id', 'access_token', 'location_id' ],
            'authorize_net' => [ 'api_login_id', 'transaction_key', 'public_client_key' ],
        ] );
        return isset( $map[ $slug ] ) && is_array( $map[ $slug ] ) ? $map[ $slug ] : [];
    }

    /**
     * True when every required credential for the row's gateway is present.
     *
     * @param  string $slug      Gateway slug.
     * @param  array  $settings  Decoded payment_methods.settings for the row.
     * @return bool
     */
    public static function has_required_credentials( string $slug, array $settings ): bool {
        foreach ( self::required_credentials( $slug ) as $key ) {
            if ( empty( $settings[ $key ] ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Gateways whose checkout UI the template mounts ONCE — an inline card form
     * (Stripe, Square, Authorize.net) or a single SDK button (Venmo). A second
     * active row of one of these can be selected but never paid with, because
     * the form is bound to one row. Redirect gateways (PayPal) and offline
     * methods are not listed: any number of rows of those work.
     *
     * @return string[]
     */
    public static function single_row_gateways(): array {
        $slugs = apply_filters( 'titancart_single_row_gateways', [ 'stripe', 'square', 'authorize_net', 'venmo' ] );
        return is_array( $slugs ) ? array_values( array_map( 'strval', $slugs ) ) : [];
    }

    /**
     * Keep only the payment-method rows a shopper can actually pay with.
     *
     * S506 (B21/B25). Two silent failures lived in every public picker: (1) an
     * active row missing a required credential was still offered — the card
     * form never mounted, or the gateway refused on submit — and nothing told
     * the shopper why; (2) a second active row of an inline-form gateway was
     * offered although the checkout template mounts ONE form / ONE button per
     * gateway, bound to the first row it finds, so the second row could be
     * selected but never paid with.
     *
     * Rows arrive ORDER BY position, so "first complete row wins" is the
     * merchant's own ordering. The audit list is the one the admin's Needs
     * Setup badge reads, so what the badge flags is what checkout hides.
     *
     * Two callers, one implementation: CheckoutManager::get_checkout_data()
     * (the rendered page) and PaymentsController::get_checkout_methods()
     * (the public GET /checkout/payment-methods list). Courtesy layer only —
     * every gateway's process_payment() fails closed on missing credentials
     * and place_order() re-reads the chosen row by id.
     *
     * @param  array $methods  Decoded rows from PaymentMethodRepository, in position order.
     * @return array
     */
    public static function filter_payable( array $methods ): array {
        $single_row = self::single_row_gateways();
        $seen       = [];
        $kept       = [];

        foreach ( $methods as $method ) {
            $slug     = (string) ( $method['gateway'] ?? '' );
            $settings = $method['settings'] ?? [];
            if ( ! is_array( $settings ) ) {
                $settings = [];
            }

            if ( ! self::has_required_credentials( $slug, $settings ) ) {
                continue; // Needs Setup in the admin ⇒ not offered here.
            }

            if ( in_array( $slug, $single_row, true ) ) {
                if ( isset( $seen[ $slug ] ) ) {
                    continue; // The template can only mount one of these.
                }
                $seen[ $slug ] = true;
            }

            $kept[] = $method;
        }

        return $kept;
    }
}
