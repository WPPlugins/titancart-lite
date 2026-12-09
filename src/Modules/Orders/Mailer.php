<?php
/**
 * TitanCart Mailer — Transactional Email Engine (orders).
 *
 * Sends every order-related e-mail:
 *   1. New Order Admin Notification   — `titancart_payment_processed` (success) / `titancart_order_authorized`
 *   2. Order Confirmation (customer)  — `titancart_payment_processed` (success) / async capture
 *   3. Order Received — authorised / payment under review (customer)
 *   4. Status Update (customer + admin) — `titancart_order_status_changed`
 *   5. Downloads Ready / Resent (customer) — `titancart_downloadable_keys_issued`
 *
 * HOW TEMPLATES WORK (since B79, S543, core 0.2.64)
 * -------------------------------------------------
 * Every order mail is rendered from its row in `tc_email_templates` — the
 * editable templates under Settings → Notifications → Templates — through
 * Services\TemplateMailer, which also honours the per-event toggle and the
 * template's Active / Disabled switch. This class builds the TOKEN MAP for
 * an order (order_tokens()): plain values are HTML-escaped on substitution;
 * the keys it lists as raw (the items table, the totals rows, the address
 * blocks, payment instructions, the downloads block, the wrapper's logo and
 * footer) are trusted markup built here.
 *
 * Until 0.2.63 these mails rendered PHP files under templates/emails/ and the
 * Templates tab's edits were saved but never read ("Built-in layout" rows).
 * Those five layouts are gone; templates/emails/base.php and
 * parts/downloads-block.php stay (the block is what {downloads} renders).
 *
 * @package TitanCart\Modules\Orders
 */

namespace TitanCart\Modules\Orders;

use TitanCart\Storefront\TemplateLoader;
use TitanCart\Services\SettingsService;
use TitanCart\Services\TemplateMailer;
use TitanCart\Modules\Downloadables\DownloadableRepository;

defined( 'ABSPATH' ) || exit;

class Mailer {

    /** @var string Site name used in email subjects / footer. */
    private string $site_name;

    /** @var string From name for outgoing emails. */
    private string $from_name;

    /** @var string From address for outgoing emails. */
    private string $from_email;

    /** @var string Company address / phone for footer. */
    private string $company_address;
    private string $company_phone;
    private string $company_phone_2;
    private string $company_website;
    private string $company_year;

    /**
     * Generic per-status template, used for a status without a row of its
     * own (a merchant-added status, or a default one whose row was deleted).
     */
    public const GENERIC_STATUS_SLUG = 'order_status_changed';

    /**
     * Token keys whose values are trusted HTML. Mirrors what order_tokens()
     * builds; the SPA's token palette labels them "(HTML)".
     */
    public const RAW_TOKENS = [
        'order_items', 'order_totals', 'billing_address', 'shipping_address', 'customer_note',
        'payment_instructions', 'downloads', 'site_logo', 'company_footer', 'capture_notice',
        // B139 (S565): a slot extensions fill through `titancart_template_email_tokens`
        // (licence keys, tickets…) instead of riding `downloads`; appended as its
        // own card when the template has no {extension_blocks} placeholder.
        'extension_blocks',
        // B80 (S544): the shipment mail's blocks (send_shipment()).
        'shipment_items', 'tracking_button', 'shipment_note',
    ];

    /**
     * Carrier code → display name for the shipment mail's {carrier} token. The
     * codes are the ones the Fulfillment form offers (ShipmentManager::get_carriers()).
     */
    private const CARRIER_NAMES = [ 'usps' => 'USPS', 'ups' => 'UPS', 'fedex' => 'FedEx', 'dhl' => 'DHL', 'other' => 'Other' ];

    /**
     * In-request stash of just-issued download keys, keyed by order_id.
     *
     * Populated by the `titancart_downloadable_keys_issued` listener in the
     * sync-gateway flow (where `set_order_status('processing')` fires the
     * issuance hook BEFORE `titancart_payment_processed` fires the email).
     * Consumed by send_order_confirmation() — once consumed, the entry is
     * unset so a subsequent call doesn't re-embed the same block.
     *
     * Static (not instance) because the Mailer is instantiated by both the
     * OrdersModule (for normal email flow) and PaymentsModule's listener
     * registration. Static keeps a single shared stash per request.
     *
     * @var array<int, array<int, array{token:string, key_id:int, file_id:int, order_item_id:int}>>
     */
    private static array $pending_downloads = [];

    /**
     * Transient TTL (in seconds) for the "confirmation already sent" marker.
     * Used by the keys-issued listener to disambiguate sync (in-request) vs
     * async (later-request) gateway flows. 24 hours is comfortably longer
     * than any realistic async capture window — PayPal redirects and Stripe
     * webhooks settle in seconds to minutes; a 24h ceiling means we never
     * confuse a fresh order with a re-issuance.
     */
    private const CONFIRM_SENT_TTL = 24 * HOUR_IN_SECONDS;

    public function __construct() {
        $this->site_name       = get_bloginfo( 'name' );
        $company                = SettingsService::get( 'company', 'company_name', '' );
        $this->from_name       = $company !== '' ? $company : $this->site_name;
        $order_email            = SettingsService::get( 'company', 'email_order_dept', '' );
        $this->from_email      = ( $order_email !== '' && is_email( $order_email ) )
            ? $order_email
            : get_option( 'admin_email' );
        $this->company_address = trim(
            SettingsService::get( 'company', 'company_address', '' ) . ', ' .
            SettingsService::get( 'company', 'company_city', '' ) . ' ' .
            SettingsService::get( 'company', 'company_state', '' ) . ' ' .
            SettingsService::get( 'company', 'company_zip', '' ) . ', ' .
            SettingsService::get( 'company', 'company_country', '' ),
            ', '
        );
        $this->company_phone   = SettingsService::get( 'company', 'company_phone', '' );
        $this->company_phone_2 = SettingsService::get( 'company', 'company_phone_2', '' );
        $this->company_website = SettingsService::get( 'company', 'company_website', '' );
        $this->company_year    = SettingsService::get( 'company', 'company_year', '' );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // PUBLIC SEND METHODS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Send the new-order notification to the store admin.
     *
     * @param array $order  Full order row (including status_handle, status_label).
     * @param array $items  Order line items with their option snapshots.
     */
    public function send_new_order_admin( array $order, array $items ): void {
        /**
         * Filter whether the new-order admin email should be sent.
         *
         * @param bool  $send   Whether to send. Default true.
         * @param array $order  Order data.
         */
        if ( ! apply_filters( 'titancart_send_new_order_admin_email', true, $order ) ) {
            return;
        }
        // B77 slice 1 (S539): Settings → Notifications "Order was placed" (admin)
        // toggle + the "New Order Notification" admin template's Disabled status.
        if ( ! TemplateMailer::should_send( 'order.placed', 'admin', 'order_placed' ) ) {
            return;
        }

        // One admin notice per order. An authorised-but-uncaptured order sends
        // it at placement (OrdersModule::on_order_authorized — there is a
        // payment to capture or a review to watch); the capture, hours or days
        // later, must not send it again. The marker lives in tc_orders.meta so
        // it outlives any transient. (B27 / F11, S524)
        $admin_order_id = (int) ( $order['id'] ?? 0 );
        if ( $admin_order_id > 0 && $this->order_meta_flag( $admin_order_id, 'admin_notified_at' ) !== '' ) {
            return;
        }

        $to = (string) apply_filters( 'titancart_new_order_admin_email', self::get_admin_email() );

        $this->send_templated( 'order.placed', 'order_placed', 'admin', $to, $order, $items );

        if ( $admin_order_id > 0 ) {
            $this->set_order_meta_flag( $admin_order_id, 'admin_notified_at', gmdate( 'Y-m-d H:i:s' ) );
        }
    }

    /**
     * Send the "order received — payment authorised / under review" email.
     *
     * Goes out at placement for an order whose card payment is authorised but
     * not yet captured (B27 / F11, S524). It is NOT the confirmation: that
     * follows from send_order_confirmation() once the payment is captured, so
     * this method deliberately leaves the confirm-sent transient alone.
     *
     * Templates (B79): `order_authorized` (card authorised, amount reserved) or
     * `order_payment_review` (payment held for review). Both sit under the
     * "Order was placed" customer toggle.
     *
     * @param array  $order  Full hydrated order row.
     * @param array  $items  Order line items.
     * @param string $mode   'authorized' | 'held'.
     */
    public function send_order_authorized( array $order, array $items, string $mode ): void {
        /**
         * Filter whether the order-authorised email should be sent.
         *
         * @param bool   $send   Default true.
         * @param array  $order
         * @param string $mode
         */
        if ( ! apply_filters( 'titancart_send_order_authorized_email', true, $order, $mode ) ) {
            return;
        }

        $mode = ( $mode === 'held' ) ? 'held' : 'authorized';
        $slug = $mode === 'held' ? 'order_payment_review' : 'order_authorized';

        // B77 slice 1 (S539): the authorised variant of the confirmation — same switch.
        if ( ! TemplateMailer::should_send( 'order.placed', 'customer', $slug ) ) {
            return;
        }

        $to = sanitize_email( $order['billing_email'] ?? '' );
        if ( ! is_email( $to ) ) {
            return;
        }

        $capture_by = '';
        $summary    = \TitanCart\Modules\Payments\AuthorizationService::summary( (int) ( $order['id'] ?? 0 ) );
        if ( $summary && $summary['capture_by'] !== '' ) {
            $capture_by = titancart_format_date( $summary['capture_by'] );
        }

        $this->send_templated( 'order.placed', $slug, 'customer', $to, $order, $items, [
            'authorized_amount' => $this->format_money( (float) ( $order['total'] ?? 0 ), (string) ( $order['currency'] ?? 'USD' ) ),
            'capture_by'        => $capture_by,
            'capture_notice'    => $this->capture_notice_html( $capture_by ),
        ] );
    }

    /** The "authorisation lapses" sentence as a block — '' when there is no capture-by date. */
    private function capture_notice_html( string $capture_by ): string {
        if ( $capture_by === '' ) {
            return '';
        }
        return sprintf(
            /* translators: %s: date the authorisation lapses */
            esc_html__( 'If the order is not processed by %s, the authorisation lapses and nothing is charged.', 'titancart-lite' ),
            esc_html( $capture_by )
        );
    }

    /**
     * Read one key from tc_orders.meta (JSON).
     *
     * @param  int    $order_id
     * @param  string $key
     * @return string  '' when absent.
     */
    private function order_meta_flag( int $order_id, string $key ): string {
        $db  = titancart_db();
        $raw = $db->getField( "SELECT meta FROM {$db->table('orders')} WHERE id = ?i LIMIT 1", $order_id );
        $meta = is_string( $raw ) && $raw !== '' ? ( json_decode( $raw, true ) ?: [] ) : ( is_array( $raw ) ? $raw : [] );
        return isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
    }

    /**
     * Write one key into tc_orders.meta (JSON), keeping the rest.
     *
     * @param int    $order_id
     * @param string $key
     * @param string $value
     */
    private function set_order_meta_flag( int $order_id, string $key, string $value ): void {
        $db  = titancart_db();
        $raw = $db->getField( "SELECT meta FROM {$db->table('orders')} WHERE id = ?i LIMIT 1", $order_id );
        $meta = is_string( $raw ) && $raw !== '' ? ( json_decode( $raw, true ) ?: [] ) : ( is_array( $raw ) ? $raw : [] );
        $meta[ $key ] = $value;
        $db->update( 'orders', [ 'meta' => wp_json_encode( $meta ) ], [ 'id' => $order_id ] );
    }

    /**
     * Send the order confirmation email to the customer.
     *
     * Template `order_placed` (customer). The payment instructions and the
     * download links (sync-gateway stash) travel as the {payment_instructions}
     * and {downloads} blocks; when a customised body lacks the placeholder,
     * TemplateMailer appends the block so neither is ever lost (B79).
     *
     * @param array $order
     * @param array $items
     */
    public function send_order_confirmation( array $order, array $items ): void {
        /**
         * Filter whether the customer confirmation email should be sent.
         *
         * @param bool  $send   Default true.
         * @param array $order
         */
        if ( ! apply_filters( 'titancart_send_order_confirmation_email', true, $order ) ) {
            return;
        }
        // B77 slice 1 (S539): "Order was placed" (customer) toggle + template status.
        if ( ! TemplateMailer::should_send( 'order.placed', 'customer', 'order_placed' ) ) {
            return;
        }

        // Idempotency guard (KI-05). This method is now reachable from two
        // paths: the sync on_payment_processed path and the async
        // payment-confirmed path (titancart_stripe_payment_intent_succeeded →
        // OrdersModule::on_async_payment_confirmed). The tc_order_confirm_sent
        // transient is set at the end of a successful send below; bail if it is
        // already set so an order can never receive two confirmation emails.
        // Also defends against Stripe's at-least-once webhook redelivery.
        $order_id = (int) ( $order['id'] ?? 0 );
        if ( $order_id > 0 && get_transient( 'titancart_order_confirm_sent_' . $order_id ) ) {
            return;
        }

        $to = sanitize_email( $order['billing_email'] ?? '' );
        if ( ! is_email( $to ) ) {
            return;
        }

        // Phase 4: consume any pending downloads stashed by the keys-issued
        // listener earlier in this same request (sync gateway path). Async
        // gateways (PayPal capture / Stripe webhook) get a separate
        // downloads-ready mail when the keys issue later.
        $download_groups = [];
        if ( $order_id > 0 && isset( self::$pending_downloads[ $order_id ] ) ) {
            $download_groups = $this->hydrate_download_groups( $order_id, self::$pending_downloads[ $order_id ] );
            unset( self::$pending_downloads[ $order_id ] );
        }

        $this->send_templated(
            'order.placed',
            'order_placed',
            'customer',
            $to,
            $order,
            $items,
            [
                'payment_instructions' => $this->payment_instructions_html( $order ),
                'downloads'            => $this->downloads_block_html( $download_groups ),
            ],
            [ 'payment_instructions', 'downloads', 'extension_blocks' ]
        );

        // Mark this order's confirmation as having been sent. The keys-issued
        // listener uses this transient to decide between "stash for inline
        // embed" (transient absent — sync gateway, in-flight place_order) and
        // "send standalone now" (transient present — async gateway capture
        // arrived after confirmation already went out).
        if ( $order_id > 0 ) {
            set_transient( 'titancart_order_confirm_sent_' . $order_id, 1, self::CONFIRM_SENT_TTL );
        }
    }

    /**
     * Send a status-update email to the customer (only when the new status
     * has notify_customer = 1 in the order_statuses table — OrdersModule checks
     * that first).
     *
     * Template `order_status_<handle>` (customer), or the generic
     * `order_status_changed` when the status has no row of its own (B79).
     *
     * @param array  $order          Full order row (status_handle already updated).
     * @param string $old_handle     The previous status handle.
     */
    public function send_status_update( array $order, string $old_handle ): void {
        /**
         * Filter whether the status-update email should be sent.
         *
         * @param bool   $send        Default true.
         * @param array  $order
         * @param string $old_handle
         */
        if ( ! apply_filters( 'titancart_send_status_update_email', true, $order, $old_handle ) ) {
            return;
        }

        $handle = (string) ( $order['status_handle'] ?? '' );
        if ( $handle === '' ) {
            return;
        }
        $slug = self::status_template_slug( $handle, 'customer' );

        // B77 slice 1 (S539): "Order status changed to X" (customer) toggle — on top
        // of the status's own "Notify customer" flag, which OrdersModule checks
        // first — plus the template's Disabled status.
        if ( ! TemplateMailer::should_send( 'order.status_' . $handle, 'customer', $slug ) ) {
            return;
        }

        $to = sanitize_email( $order['billing_email'] ?? '' );
        if ( ! is_email( $to ) ) {
            return;
        }

        $this->send_templated( 'order.status_' . $handle, $slug, 'customer', $to, $order, (array) ( $order['items'] ?? [] ), [
            'old_status' => $this->status_label( $old_handle ),
        ] );
    }

    /**
     * The ADMIN copy of "Order status changed to X" — new in 0.2.60 (B77),
     * OFF by schema default until the merchant switches it on. Since B79 it
     * reaches every status: its own `order_status_<handle>` admin row, or the
     * generic `order_status_changed` admin row.
     *
     * @param array  $order       Full order row (status_handle already updated).
     * @param string $old_handle  The previous status handle.
     */
    public function send_status_update_admin( array $order, string $old_handle ): void {
        $handle = (string) ( $order['status_handle'] ?? '' );
        if ( $handle === '' ) {
            return;
        }
        $slug = self::status_template_slug( $handle, 'admin' );

        // TemplateMailer::send() applies the toggle (default OFF) and the row's
        // Disabled status itself; nothing to pre-check here.
        $this->send_templated( 'order.status_' . $handle, $slug, 'admin', self::get_admin_email(), $order, (array) ( $order['items'] ?? [] ), [
            'old_status' => $this->status_label( $old_handle ),
        ] );
    }

    /**
     * The shipment mail — B80 (S544). Sent when an administrator ticks "E-mail the
     * customer about this shipment" on Sales → Fulfillment: `order_shipped` for a
     * new shipment, `order_tracking` when the tracking number of an existing one
     * is changed. Event `order.shipped` (customer); TemplateMailer applies the
     * toggle and the row's Disabled status. The tokens are the order set plus
     * THIS shipment's carrier / number / date / comments, and `{shipment_items}` —
     * only the lines in this shipment, with the quantity shipped (an order can
     * ship in several parcels). `{tracking_button}` is the Track button, or ''
     * when the carrier has no tracking URL (carrier "Other"), so a template never
     * shows a dead button.
     *
     * @param array  $order     Full order row with items (OrderManager::get_order()).
     * @param array  $shipment  ShipmentManager::get_shipment() row (items included).
     * @param string $slug      'order_shipped' | 'order_tracking'.
     */
    public function send_shipment( array $order, array $shipment, string $slug = 'order_shipped' ): bool {
        $to = sanitize_email( (string) ( $order['billing_email'] ?? '' ) );
        if ( ! is_email( $to ) ) {
            return false;
        }
        $slug = $slug === 'order_tracking' ? 'order_tracking' : 'order_shipped';

        $tracking = trim( (string) ( $shipment['tracking_number'] ?? '' ) );
        $carrier  = strtolower( trim( (string) ( $shipment['carrier'] ?? '' ) ) );
        $url      = '';
        if ( $tracking !== '' && class_exists( '\TitanCart\Modules\Shipping\ShipmentManager' ) ) {
            $url = (string) ( new \TitanCart\Modules\Shipping\ShipmentManager() )->get_tracking_url( $carrier, $tracking );
        }
        $url = (string) apply_filters( 'titancart_shipment_tracking_url', $url, $carrier, $tracking, $shipment );

        $extra = $this->shipment_tokens( $shipment, $url, (string) ( $order['shipping_method'] ?? '' ) );

        return $this->send_templated( 'order.shipped', $slug, 'customer', $to, $order, (array) ( $order['items'] ?? [] ), $extra );
    }

    /**
     * The shipment-specific tokens (added on top of order_tokens()).
     *
     * @param string $url            Tracking URL ('' when the carrier has none).
     * @param string $method_fallback The order's shipping method when the shipment names none.
     * @return array<string,string>
     */
    private function shipment_tokens( array $shipment, string $url, string $method_fallback = '' ): array {
        $tracking = trim( (string) ( $shipment['tracking_number'] ?? '' ) );
        $carrier  = strtolower( trim( (string) ( $shipment['carrier'] ?? '' ) ) );
        $comments = trim( wp_strip_all_tags( (string) ( $shipment['comments'] ?? '' ) ) );
        $when     = ! empty( $shipment['shipped_at'] ) ? (string) $shipment['shipped_at'] : (string) ( $shipment['created_at'] ?? '' );
        return [
            'tracking_number'   => $tracking,
            'tracking_url'      => $url,
            'carrier'           => self::CARRIER_NAMES[ $carrier ] ?? ( $carrier !== '' ? strtoupper( $carrier ) : '' ),
            'shipped_at'        => $when !== '' ? titancart_format_date( $when ) : '',
            'shipment_comments' => $comments,
            'shipping_method'   => (string) ( ( $shipment['shipping_method_name'] ?? '' ) ?: $method_fallback ),
            // raw ↓
            'shipment_items'    => $this->shipment_items_html( (array) ( $shipment['items'] ?? [] ) ),
            'tracking_button'   => $url !== '' ? $this->tracking_button_html( $url ) : '',
            'shipment_note'     => $comments === '' ? '' : '<div style="background:#F6F8FB;border-radius:8px;padding:14px 18px;margin:0 0 24px;font-size:13px;line-height:1.6;"><strong style="display:block;margin-bottom:4px;">' . esc_html__( 'Note from the store:', 'titancart-lite' ) . '</strong>' . nl2br( esc_html( $comments ) ) . '</div>',
        ];
    }

    /**
     * Shipment tokens built from the sample order (Templates tab "Send test" for
     * the "Order Shipped" / "Tracking information updated" rows).
     *
     * @return array<string,string>
     */
    public function sample_shipment_tokens(): array {
        [ , $items ] = self::sample_order();
        $lines = [];
        foreach ( $items as $item ) {
            $lines[] = [ 'product_name' => (string) ( $item['name'] ?? '' ), 'product_code' => (string) ( $item['sku'] ?? '' ), 'quantity' => (int) ( $item['quantity'] ?? 1 ) ];
        }
        $shipment = [
            'tracking_number'      => '1Z999AA10123456784',
            'carrier'              => 'ups',
            'shipped_at'           => current_time( 'mysql' ),
            'comments'             => 'Left with the building reception as requested.',
            'shipping_method_name' => 'UPS Ground',
            'items'                => $lines,
        ];
        return $this->shipment_tokens( $shipment, 'https://www.ups.com/track?tracknum=1Z999AA10123456784', 'UPS Ground' );
    }

    /** The lines of ONE shipment: product, Product Code, quantity shipped. */
    private function shipment_items_html( array $items ): string {
        $th = 'background:#f9fafb;color:#6b7280;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;padding:10px 12px;border-bottom:1px solid #e5e7eb;';
        $td = 'padding:12px;border-bottom:1px solid #f0f2f5;vertical-align:top;font-size:13px;';

        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'
            . '<tr>'
            . '<th align="left" style="' . $th . '">' . esc_html__( 'Product', 'titancart-lite' ) . '</th>'
            . '<th align="center" style="' . $th . 'text-align:center;">' . esc_html__( 'Qty shipped', 'titancart-lite' ) . '</th>'
            . '</tr>';
        foreach ( $items as $item ) {
            $cell = '<strong>' . esc_html( (string) ( $item['product_name'] ?? $item['name'] ?? '' ) ) . '</strong>';
            $code = (string) ( $item['product_code'] ?? $item['sku'] ?? '' );
            if ( $code !== '' ) {
                $cell .= '<br><span style="font-size:11px;color:#6b7280;">' . esc_html__( 'Product Code:', 'titancart-lite' ) . ' ' . esc_html( $code ) . '</span>';
            }
            $html .= '<tr>'
                . '<td style="' . $td . '">' . $cell . '</td>'
                . '<td align="center" style="' . $td . 'text-align:center;white-space:nowrap;">' . (int) ( $item['quantity'] ?? 1 ) . '</td>'
                . '</tr>';
        }
        return $html . '</table>';
    }

    /** The "Track Your Package" button (accent colour), as a raw block. */
    private function tracking_button_html( string $url ): string {
        $accent = (string) apply_filters( 'titancart_email_accent_color', '#1F6AE1' );
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 28px;"><tr>'
            . '<td style="background:' . esc_attr( $accent ) . ';border-radius:8px;padding:12px 28px;text-align:center;">'
            . '<a href="' . esc_url( $url ) . '" style="color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;letter-spacing:.2px;">' . esc_html__( 'Track Your Package', 'titancart-lite' ) . '</a>'
            . '</td></tr></table>';
    }

    /**
     * The branded wrapper's tokens — the header logo (or site name), the © /
     * address / phone footer and the accent colour — for TemplateMailer's common
     * set, so every template (not only the order mails) can use the same wrapper.
     * [B80, S544]
     *
     * @return array{site_logo:string, company_footer:string, accent_color:string}
     */
    public static function wrapper_tokens(): array {
        $self = new self();
        return [
            'site_logo'      => $self->site_logo_html(),
            'company_footer' => $self->company_footer_html(),
            'accent_color'   => (string) apply_filters( 'titancart_email_accent_color', '#1F6AE1' ),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════════
    // DOWNLOADS — Phase 4
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Hook listener: `titancart_downloadable_keys_issued`.
     *
     * Routes the just-issued raw-token payload to one of two destinations:
     *
     *   1. STASH for inline embed (sync gateway, in-flight place_order).
     *      Detected by: $context === 'order_paid' AND no
     *      `titancart_order_confirm_sent_{$order_id}` transient yet. The customer
     *      confirmation email is about to compose later in this same
     *      request — send_order_confirmation() will pick up the stash and
     *      hydrate the Downloads block inline.
     *
     *   2. STANDALONE send (async gateway capture, or admin resend).
     *      Detected by: $context === 'admin_resend', OR
     *      $context === 'order_paid' AND the confirmation transient exists
     *      from an earlier request. Send the dedicated downloads-ready
     *      email immediately.
     *
     * The raw tokens in $issued_map are the only place raw tokens flow —
     * they're hashed to key_hash before storage and never reproduced
     * anywhere else. We must emit them now or never.
     *
     * @param  int    $order_id
     * @param  array  $issued_map  key_id → { token, key_id, file_id, order_item_id }
     * @param  string $context     'order_paid' | 'admin_resend'
     * @return void
     */
    public function on_keys_issued( int $order_id, array $issued_map, string $context = 'order_paid' ): void {
        if ( $order_id <= 0 || empty( $issued_map ) ) {
            return;
        }

        // Admin resend is unambiguous — always standalone.
        if ( $context === 'admin_resend' ) {
            $this->send_downloads_ready( $order_id, $issued_map, true );
            return;
        }

        // 'order_paid' path. If the confirmation has already been sent in an
        // earlier request (async gateway capture), send standalone now. The
        // transient is set inside send_order_confirmation() AFTER the send —
        // so absence here means "confirmation hasn't run yet in this request"
        // OR "confirmation never ran at all" (admin opted to suppress it).
        if ( get_transient( 'titancart_order_confirm_sent_' . $order_id ) ) {
            $this->send_downloads_ready( $order_id, $issued_map, false );
            return;
        }

        // Sync-gateway path — stash for inline embed by send_order_confirmation.
        self::$pending_downloads[ $order_id ] = $issued_map;
    }

    /**
     * Send the standalone "Downloads Ready" email.
     *
     * Used in two scenarios:
     *   - Async gateway capture arrived after the original confirmation email
     *     had already gone out without download links ($is_resend = false) —
     *     template `order_downloads_ready`, behind the "Download links are
     *     ready" toggle.
     *   - Admin clicked "Resend downloads email" on the order detail page
     *     ($is_resend = true) — template `order_downloads_resent`; the toggle
     *     is bypassed on purpose (the admin asked for exactly this mail), the
     *     row's Disabled status is not.
     *
     * Returns true on send success, false otherwise (filtered off, no billing
     * email, hydration empty, wp_mail failure). The admin REST handler
     * propagates this to the JS so the toast can reflect the actual outcome.
     *
     * @param  int    $order_id
     * @param  array  $issued_map  key_id → { token, key_id, file_id, order_item_id }
     * @param  bool   $is_resend   true when triggered by admin resend, false for async first delivery.
     * @return bool
     */
    public function send_downloads_ready( int $order_id, array $issued_map, bool $is_resend = false ): bool {
        if ( $order_id <= 0 || empty( $issued_map ) ) {
            return false;
        }

        // Load the full hydrated order.
        $order_manager = new OrderManager();
        $order         = $order_manager->get_order( $order_id );
        if ( ! $order ) {
            titancart_log( sprintf( 'TitanCart Mailer: send_downloads_ready could not load order #%d', $order_id ) );
            return false;
        }

        /**
         * Filter whether the downloads-ready email should be sent.
         *
         * @param bool  $send       Default true.
         * @param array $order
         * @param bool  $is_resend
         */
        if ( ! apply_filters( 'titancart_send_downloads_ready_email', true, $order, $is_resend ) ) {
            return false;
        }

        $slug = $is_resend ? 'order_downloads_resent' : 'order_downloads_ready';

        // B77 slice 1 (S539): "Download links are ready" (customer) toggle. A manual
        // resend from the admin order page bypasses the toggle on purpose.
        if ( ! $is_resend && ! TemplateMailer::should_send( 'order.downloads_ready', 'customer', $slug ) ) {
            return false;
        }
        if ( $is_resend && ! TemplateMailer::template_enabled( $slug, 'customer' ) ) {
            return false;
        }

        $to = sanitize_email( $order['billing_email'] ?? '' );
        if ( ! is_email( $to ) ) {
            return false;
        }

        $download_groups = $this->hydrate_download_groups( $order_id, $issued_map );
        if ( empty( $download_groups ) ) {
            // No downloadable line items resolved (admin disabled all files
            // between issuance and email-compose, or some other race). Nothing
            // useful to send.
            return false;
        }

        $extra = [ 'downloads' => $this->downloads_block_html( $download_groups ) ];

        if ( ! $is_resend ) {
            return $this->send_templated( 'order.downloads_ready', $slug, 'customer', $to, $order, (array) ( $order['items'] ?? [] ), $extra, [ 'downloads', 'extension_blocks' ] );
        }

        // Resend: render the row directly (no toggle) and send with our headers.
        $built    = $this->order_tokens( $order, (array) ( $order['items'] ?? [] ), $extra );
        // B182 (S573): the event id makes render() run the token filter, so the
        // resent mail carries the extension blocks (licence keys) like the first one.
        $rendered = TemplateMailer::render( $slug, 'customer', $built['tokens'], $built['raw'], [ 'downloads', 'extension_blocks' ], 'order.downloads_ready' );
        if ( ! $rendered ) {
            titancart_log( sprintf( 'TitanCart Mailer: no "%s" template for the downloads resend of order #%d', $slug, $order_id ) );
            return false;
        }
        return $this->send( $to, $rendered['subject'], $rendered['html'] );
    }

    /**
     * Hydrate the issued-keys map into render-ready download groups.
     *
     * The hook payload (`$issued_map`) carries the raw tokens (the only place
     * they flow), but does not carry file metadata, product names, or expiry
     * info — those live in `tc_downloadable_keys` joined to
     * `tc_downloadable_files` and `tc_order_items`. This method bridges the
     * two: queries the DB rows for the keys we just issued, then weaves the
     * raw tokens back in to construct full download URLs.
     *
     * Output shape (matches the contract documented in
     * templates/emails/parts/downloads-block.php):
     *
     *   [
     *     [
     *       'product_name'   => string,
     *       'order_item_id'  => int,
     *       'files'          => [
     *         [
     *           'file_name'     => string,
     *           'file_size'     => int,
     *           'mime'          => string,
     *           'url'           => string,
     *           'expires_at'    => string|null,
     *           'max_downloads' => int|null,
     *           'file_status'   => string,
     *         ],
     *         ...
     *       ],
     *     ],
     *     ...
     *   ]
     *
     * Disabled or expired keys filtered out — the email shouldn't surface
     * dead links. (Active keys that point at a file row whose status is
     * 'disabled' are kept and rendered with a "currently unavailable"
     * notice — see the partial.)
     *
     * @param  int   $order_id
     * @param  array $issued_map  key_id → { token, key_id, file_id, order_item_id }
     * @return array<int, array{product_name:string, order_item_id:int, files:array<int,array>}>
     */
    private function hydrate_download_groups( int $order_id, array $issued_map ): array {
        if ( empty( $issued_map ) ) {
            return [];
        }

        // Pull every key on the order (joined with file + order_item info).
        // We then filter to just the ones in $issued_map.
        $repo = new DownloadableRepository();
        $rows = $repo->get_keys_for_order_admin( $order_id );

        if ( ! $rows ) {
            return [];
        }

        // Index by key_id for O(1) lookup against $issued_map.
        $rows_by_id = [];
        foreach ( $rows as $row ) {
            $rows_by_id[ (int) $row['id'] ] = $row;
        }

        // Group by order_item_id, preserving order_item_id ordering for stable
        // rendering across re-sends.
        $groups = [];
        foreach ( $issued_map as $key_id => $issued_meta ) {
            $key_id = (int) $key_id;
            $row    = $rows_by_id[ $key_id ] ?? null;
            if ( ! $row ) {
                // Issued key vanished from DB between hook fire and now — skip
                // silently. (Only happens if some external process deleted it.)
                continue;
            }

            // Skip non-active keys defensively. Issuance always writes 'active',
            // but a re-issue race could in theory revoke between fire and read.
            if ( ( $row['status'] ?? 'active' ) !== 'active' ) {
                continue;
            }

            $order_item_id = (int) $row['order_item_id'];
            $product_name  = (string) ( $row['product_name'] ?? '' );
            if ( $product_name === '' ) {
                $product_name = sprintf(
                    /* translators: %d: product id */
                    __( 'Product #%d', 'titancart-lite' ),
                    (int) $row['product_id']
                );
            }

            if ( ! isset( $groups[ $order_item_id ] ) ) {
                $groups[ $order_item_id ] = [
                    'product_name'  => $product_name,
                    'order_item_id' => $order_item_id,
                    'files'         => [],
                ];
            }

            $file_name = (string) ( $row['file_original_name'] ?? '' );
            if ( $file_name === '' ) {
                $file_name = sprintf(
                    /* translators: %d: file id */
                    __( 'File #%d', 'titancart-lite' ),
                    (int) $row['file_id']
                );
            }

            $groups[ $order_item_id ]['files'][] = [
                'file_name'     => $file_name,
                'file_size'     => isset( $row['file_size'] ) ? (int) $row['file_size'] : 0,
                'mime'          => (string) ( $row['file_mime'] ?? '' ),
                'url'           => rest_url( 'titancart/v1/downloads/' . rawurlencode( (string) $issued_meta['token'] ) ),
                'expires_at'    => ! empty( $row['expires_at'] ) ? (string) $row['expires_at'] : null,
                'max_downloads' => ( $row['max_downloads'] !== null && $row['max_downloads'] !== '' )
                    ? (int) $row['max_downloads']
                    : null,
                'file_status'   => (string) ( $row['file_status'] ?? 'active' ),
            ];
        }

        // Re-key as a list (templates iterate sequentially).
        return array_values( $groups );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // TOKENS (B79, S543)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Build the token map for an order mail.
     *
     * Plain tokens are HTML-escaped by TemplateMailer on substitution; the
     * keys returned under 'raw' carry markup built here and are substituted
     * as they are. `order_id` keeps carrying the order NUMBER (every seed
     * since S105 prints `#{order_id}`); `order_number` is the clearer alias.
     *
     * @param  array $order  Hydrated order row (OrderManager::get_order()).
     * @param  array $items  Line items with option snapshots.
     * @param  array $extra  Caller tokens (old_status, authorized_amount, capture_by,
     *                       payment_instructions, downloads …) — override the built ones.
     * @param  string $receiver  'customer' | 'admin' — words the customer-note block.
     * @return array{tokens: array<string,string>, raw: string[]}
     */
    public function order_tokens( array $order, array $items, array $extra = [], string $receiver = 'customer' ): array {
        $currency   = (string) ( $order['currency'] ?? 'USD' );
        $order_id   = (int) ( $order['id'] ?? 0 );
        $number     = (string) ( $order['order_number'] ?? '' );
        if ( $number === '' ) {
            $number = '#' . $order_id;
        }
        $first_name = (string) ( $order['billing_first_name'] ?? '' );
        $name       = trim( $first_name . ' ' . (string) ( $order['billing_last_name'] ?? '' ) );

        /**
         * The customer's orders page. Default: the My Account → Orders page
         * (`/my-account/orders/`). Until 0.2.64 the default was `/my-orders/`,
         * a page no installer ever created — every order mail's button was a
         * 404 (B79 find, S543).
         *
         * @param string $url
         */
        $orders_url = (string) apply_filters( 'titancart_my_orders_url', home_url( '/my-account/orders/' ) );
        $order_url  = $order_id > 0 ? add_query_arg( 'view', $order_id, $orders_url ) : $orders_url;

        // A GUEST order (no customer attached) is never listed under My Account —
        // that page would only show the login form. Its mail links point at the
        // keyed order-received page instead (`/order-received/<number>/?key=…`,
        // the same key the invoice link carries), which shows the order without
        // a login. Found during the §S543 proof: Sean's signed-out COD order.
        if ( empty( $order['customer_id'] ) && $order_id > 0 ) {
            $guest_url = $this->guest_order_url( $order );
            if ( $guest_url !== '' ) {
                $order_url  = $guest_url;
                $orders_url = $guest_url;
            }
        }

        $invoice_url = class_exists( '\TitanCart\Storefront\StorefrontModule' )
            ? \TitanCart\Storefront\StorefrontModule::invoice_url( $order, true )
            : '';

        [ $tracking_number, $tracking_url ] = $this->latest_tracking( $order_id );

        $tokens = [
            'order_id'            => $number,
            'order_number'        => $number,
            'order_date'          => ! empty( $order['created_at'] ) ? titancart_format_date( $order['created_at'] ) : '',
            'order_status'        => (string) ( $order['status_label'] ?? $order['status_handle'] ?? '' ),
            'old_status'          => '',
            'order_total'         => $this->format_money( (float) ( $order['total'] ?? 0 ), $currency ),
            'order_subtotal'      => $this->format_money( (float) ( $order['subtotal'] ?? 0 ), $currency ),
            'order_shipping'      => $this->format_money( (float) ( $order['shipping_cost'] ?? 0 ), $currency ),
            'order_tax'           => $this->format_money( (float) ( $order['tax_total'] ?? 0 ), $currency ),
            'order_discount'      => $this->format_money( (float) ( $order['discount'] ?? 0 ), $currency ),
            'customer_name'       => $name !== '' ? $name : (string) ( $order['billing_email'] ?? '' ),
            'customer_first_name' => $first_name !== '' ? $first_name : $name,
            'customer_email'      => (string) ( $order['billing_email'] ?? '' ),
            'customer_phone'      => (string) ( $order['billing_phone'] ?? '' ),
            'shipping_method'     => (string) ( $order['shipping_method'] ?? '' ),
            'payment_method'      => (string) ( $order['payment_method'] ?? '' ),
            'order_url'           => $order_url,
            'orders_url'          => $orders_url,
            'order_admin_url'     => admin_url( 'admin.php?page=titancart#/orders/' . $order_id ),
            'invoice_url'         => $invoice_url,
            'ip_address'          => (string) ( $order['ip_address'] ?? '' ),
            'tracking_number'     => $tracking_number,
            'tracking_url'        => $tracking_url,
            'authorized_amount'   => '',
            'capture_by'          => '',
            'accent_color'        => (string) apply_filters( 'titancart_email_accent_color', '#1F6AE1' ),
            // raw ↓
            'order_items'          => $this->items_table_html( $items, $currency ),
            'order_totals'         => $this->totals_rows_html( $order, $currency ),
            'billing_address'      => $this->address_html( $order, 'billing' ),
            'shipping_address'     => $this->address_html( $order, 'shipping' ),
            'customer_note'        => $this->customer_note_html( (string) ( $order['customer_note'] ?? '' ), $receiver ),
            'payment_instructions' => '',
            'downloads'            => '',
            'extension_blocks'     => '',
            'capture_notice'       => '',
            'site_logo'            => $this->site_logo_html(),
            'company_footer'       => $this->company_footer_html(),
        ];

        foreach ( $extra as $k => $v ) {
            if ( is_scalar( $v ) || $v === null ) {
                $tokens[ $k ] = (string) $v;
            }
        }

        return [ 'tokens' => $tokens, 'raw' => self::RAW_TOKENS ];
    }

    /**
     * Tokens built from the sample order (Send test — the Test Email tab and
     * the editor's own "Send test" for order templates).
     *
     * @return array{tokens: array<string,string>, raw: string[]}
     */
    public function sample_order_tokens( string $to = '' ): array {
        [ $order, $items ] = self::sample_order( $to );
        $capture_by = titancart_format_date( gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ) );
        return $this->order_tokens( $order, $items, [
            'old_status'           => 'Processing',
            'authorized_amount'    => $this->format_money( (float) $order['total'], 'USD' ),
            'capture_by'           => $capture_by,
            'capture_notice'       => $this->capture_notice_html( $capture_by ),
            'payment_instructions' => $this->payment_instructions_html( $order ),
        ] );
    }

    /**
     * Build the token map and send through TemplateMailer (toggle + template
     * status honoured there).
     *
     * @param  string $event     Event id, e.g. 'order.placed'.
     * @param  string $slug      Template slug.
     * @param  string $receiver  'customer' | 'admin'.
     * @param  string $to        Recipient.
     * @param  array  $order
     * @param  array  $items
     * @param  array  $extra     Extra tokens (see order_tokens()).
     * @param  array  $append    Block keys appended when the body lacks them (see TemplateMailer::send()).
     */
    private function send_templated( string $event, string $slug, string $receiver, string $to, array $order, array $items, array $extra = [], array $append = [] ): bool {
        $built = $this->order_tokens( $order, $items, $extra, $receiver );
        return TemplateMailer::send( $event, $slug, $receiver, $to, $built['tokens'], $built['raw'], $append );
    }

    /** The customer's checkout note as a block ('' when none); worded for the receiver. */
    private function customer_note_html( string $note, string $receiver ): string {
        if ( trim( $note ) === '' ) {
            return '';
        }
        $label = $receiver === 'admin' ? __( 'Customer note:', 'titancart-lite' ) : __( 'Your note:', 'titancart-lite' );
        return '<hr style="border:none;border-top:1px solid #E1E5EA;margin:28px 0;">'
            . '<p style="background:#F6F8FB;padding:12px 16px;border-radius:8px;font-size:13px;margin:0;">'
            . '<strong>' . esc_html( $label ) . '</strong><br>' . nl2br( esc_html( $note ) )
            . '</p>';
    }

    /** Items table — product (options, physical-gift-card warning), qty, line total. */
    private function items_table_html( array $items, string $currency ): string {
        $th  = 'background:#f9fafb;color:#6b7280;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;padding:10px 12px;border-bottom:1px solid #e5e7eb;';
        $td  = 'padding:12px;border-bottom:1px solid #f0f2f5;vertical-align:top;font-size:13px;';
        $sub = 'font-size:11px;color:#6b7280;';

        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'
            . '<tr>'
            . '<th align="left" style="' . $th . '">' . esc_html__( 'Product', 'titancart-lite' ) . '</th>'
            . '<th align="center" style="' . $th . 'text-align:center;">' . esc_html__( 'Qty', 'titancart-lite' ) . '</th>'
            . '<th align="right" style="' . $th . 'text-align:right;">' . esc_html__( 'Price', 'titancart-lite' ) . '</th>'
            . '</tr>';

        foreach ( $items as $item ) {
            $line_total = isset( $item['total'] ) ? $item['total'] : ( $item['line_total'] ?? 0 );
            $cell       = '<strong>' . esc_html( (string) ( $item['name'] ?? '' ) ) . '</strong>';

            if ( ! empty( $item['sku'] ) ) {
                $cell .= '<br><span style="' . $sub . '">' . esc_html__( 'Product Code:', 'titancart-lite' ) . ' ' . esc_html( (string) $item['sku'] ) . '</span>';
            }
            if ( ! empty( $item['options'] ) && is_array( $item['options'] ) ) {
                $opts = array_map(
                    static fn( $o ) => (string) ( $o['option_name'] ?? '' ) . ': ' . (string) ( $o['variant_name'] ?? '' ),
                    $item['options']
                );
                $cell .= '<br><span style="' . $sub . '">' . esc_html( implode( ', ', $opts ) ) . '</span>';
            } elseif ( ! empty( $item['options_display'] ) ) {
                $cell .= '<br><span style="' . $sub . '">' . esc_html( (string) $item['options_display'] ) . '</span>';
            }

            // S491 (#23): a physical gift card is in-store only — the warning
            // rides the order mail too, so nobody waits for a code.
            $meta = $item['meta'] ?? null;
            if ( is_string( $meta ) ) {
                $meta = json_decode( $meta, true );
            }
            if ( is_array( $meta ) && ( $meta['item_type'] ?? '' ) === 'gift_card' && ( $meta['gc_type'] ?? 'digital' ) === 'physical' ) {
                $warn = trim( (string) SettingsService::get( 'gift_cards', 'physical_warning', '' ) )
                    ?: __( 'Physical gift cards can only be used in store — they cannot be redeemed on this website.', 'titancart-lite' );
                $cell .= '<br><span style="display:inline-block;margin-top:6px;font-size:11px;line-height:1.4;color:#92400E;background:#FFFBEB;border:1px solid #F59E0B;border-radius:4px;padding:5px 8px;">&#9888;&#65039; ' . esc_html( $warn ) . '</span>';
            }

            $html .= '<tr>'
                . '<td style="' . $td . '">' . $cell . '</td>'
                . '<td align="center" style="' . $td . 'text-align:center;white-space:nowrap;">' . (int) ( $item['quantity'] ?? 1 ) . '</td>'
                . '<td align="right" style="' . $td . 'text-align:right;white-space:nowrap;">' . esc_html( $this->format_money( (float) $line_total, $currency ) ) . '</td>'
                . '</tr>';
        }

        return $html . '</table>';
    }

    /** Totals rows — subtotal, discount, shipping, tax, tip, total. */
    private function totals_rows_html( array $order, string $currency ): string {
        $td   = 'padding:5px 0;font-size:13px;';
        $row  = static fn( string $label, string $value, string $extra = '' ): string =>
            '<tr><td style="' . $td . $extra . '">' . $label . '</td><td align="right" style="' . $td . 'text-align:right;font-weight:600;' . $extra . '">' . $value . '</td></tr>';

        $html = '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:280px;margin-left:auto;">';
        $html .= $row( esc_html__( 'Subtotal', 'titancart-lite' ), esc_html( $this->format_money( (float) ( $order['subtotal'] ?? 0 ), $currency ) ) );
        if ( (float) ( $order['discount'] ?? 0 ) > 0 ) {
            $html .= $row( esc_html__( 'Discount', 'titancart-lite' ), '&minus;' . esc_html( $this->format_money( (float) $order['discount'], $currency ) ) );
        }
        $html .= $row( esc_html__( 'Shipping', 'titancart-lite' ), esc_html( $this->format_money( (float) ( $order['shipping_cost'] ?? 0 ), $currency ) ) );
        if ( (float) ( $order['tax_total'] ?? 0 ) > 0 ) {
            $html .= $row( esc_html__( 'Tax', 'titancart-lite' ), esc_html( $this->format_money( (float) $order['tax_total'], $currency ) ) );
        }
        if ( (float) ( $order['tip_total'] ?? 0 ) > 0 ) {
            $html .= $row( esc_html( (string) apply_filters( 'titancart_tip_line_label', __( 'Tip', 'titancart-lite' ), $order ) ), esc_html( $this->format_money( (float) $order['tip_total'], $currency ) ) );
        }
        $html .= $row(
            '<strong>' . esc_html__( 'Total', 'titancart-lite' ) . '</strong>',
            '<strong>' . esc_html( $this->format_money( (float) ( $order['total'] ?? 0 ), $currency ) ) . '</strong>',
            'font-size:15px;color:#0E2B53;border-top:1px solid #e5e7eb;padding-top:10px;'
        );
        return $html . '</table>';
    }

    /** The keyed order-received URL for a guest order; '' when the row has no number or key (pre-S267 orders). */
    private function guest_order_url( array $order ): string {
        $number = (string) ( $order['order_number'] ?? '' );
        $key    = (string) ( $order['order_key'] ?? '' );
        if ( $number === '' || $key === '' ) {
            return '';
        }
        return add_query_arg( 'key', $key, home_url( '/order-received/' . rawurlencode( $number ) . '/' ) );
    }

    /** One address as line-broken HTML; '' when the order carries none of that type. */
    private function address_html( array $order, string $type ): string {
        $text = function_exists( 'titancart_format_address' ) ? titancart_format_address( $order, $type ) : '';
        return trim( $text ) === '' ? '' : nl2br( esc_html( $text ) );
    }

    /** The method's payment instructions as a self-contained block ('' when the method has none). */
    private function payment_instructions_html( array $order ): string {
        /**
         * The method's payment instructions (General-tab text + the gateway's
         * own block — bank details, cheque address). PaymentsModule answers
         * this; '' when the method has nothing to say. (B55 / F17, S525)
         *
         * @param string $html  Default ''.
         * @param array  $order
         */
        $inner = trim( (string) apply_filters( 'titancart_order_payment_instructions_html', '', $order ) );
        if ( $inner === '' ) {
            return '';
        }
        return '<div style="margin:24px 0 0;">'
            . '<h2 style="margin:0 0 10px;font-size:16px;color:#0E2B53;">' . esc_html__( 'Payment Instructions', 'titancart-lite' ) . '</h2>'
            . '<div style="font-size:13px;line-height:1.55;color:#1F2933;">' . wp_kses_post( $inner ) . '</div>'
            . '</div>';
    }

    /** The downloads block (templates/emails/parts/downloads-block.php); '' when there are no groups. */
    private function downloads_block_html( array $download_groups ): string {
        if ( empty( $download_groups ) ) {
            return '';
        }
        return (string) TemplateLoader::get_template(
            'emails/parts/downloads-block.php',
            [ 'download_groups' => $download_groups ],
            true
        );
    }

    /** Logo image when `titancart_email_logo_url` gives one, else the site name — for the wrapper header. */
    private function site_logo_html(): string {
        $logo = (string) apply_filters( 'titancart_email_logo_url', '' );
        if ( $logo !== '' ) {
            return '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $this->site_name ) . '" style="max-height:44px;width:auto;border:0;">';
        }
        return '<span style="color:#ffffff;font-size:22px;font-weight:700;letter-spacing:-0.3px;">' . esc_html( $this->site_name ) . '</span>';
    }

    /** © line, company address and phones — what templates/emails/base.php printed in its footer. */
    private function company_footer_html(): string {
        $year = $this->company_year !== '' ? $this->company_year . '–' . gmdate( 'Y' ) : gmdate( 'Y' );
        $site = $this->company_website !== '' ? $this->company_website : home_url();
        $p    = 'margin:0 0 4px;';

        $html = '<p style="' . $p . '">&copy; ' . esc_html( $year ) . ' <a href="' . esc_url( $site ) . '" style="color:inherit;text-decoration:none;">' . esc_html( $this->site_name ) . '</a></p>';
        if ( $this->company_address !== '' ) {
            $html .= '<p style="' . $p . '">' . esc_html( $this->company_address ) . '</p>';
        }
        if ( $this->company_phone !== '' || $this->company_phone_2 !== '' ) {
            $phones = array_filter( [ $this->company_phone, $this->company_phone_2 ] );
            $html  .= '<p style="' . $p . '">' . esc_html( implode( ' · ', $phones ) ) . '</p>';
        }
        return $html;
    }

    /** Latest shipment with a tracking number → [ number, url ]; [ '', '' ] when none. */
    private function latest_tracking( int $order_id ): array {
        if ( $order_id <= 0 || ! class_exists( '\TitanCart\Modules\Shipping\ShipmentManager' ) ) {
            return [ '', '' ];
        }
        try {
            $mgr       = new \TitanCart\Modules\Shipping\ShipmentManager();
            $shipments = $mgr->get_by_order( $order_id );
        } catch ( \Throwable $e ) {
            return [ '', '' ];
        }
        $number = '';
        $url    = '';
        foreach ( (array) $shipments as $sh ) {
            $tn = trim( (string) ( $sh['tracking_number'] ?? '' ) );
            if ( $tn !== '' ) {
                $number = $tn;
                $url    = (string) $mgr->get_tracking_url( (string) ( $sh['carrier'] ?? '' ), $tn );
            }
        }
        return [ $number, $url ];
    }

    /** Status label for a handle (English translation row), or the handle itself. */
    private function status_label( string $handle ): string {
        if ( $handle === '' ) {
            return '';
        }
        $db    = titancart_db();
        $label = $db->getField(
            "SELECT COALESCE(ost.name, os.handle) FROM {$db->table('order_statuses')} os
             LEFT JOIN {$db->table('order_status_translations')} ost ON ost.status_id = os.id AND ost.language_code = 'en'
             WHERE os.handle = ?s LIMIT 1",
            $handle
        );
        return is_string( $label ) && $label !== '' ? $label : ucwords( str_replace( '_', ' ', $handle ) );
    }

    // ══════════════════════════════════════════════════════════════════════════
    // TEST EMAILS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * The sample order + items the test mails render (Test Email tab, and the
     * editor's "Send test" for order templates).
     *
     * @return array{0: array, 1: array}  [ order, items ]
     */
    public static function sample_order( string $to = '' ): array {
        $order = [
            'id'             => 0,
            'order_number'   => 'TC-TEST-0000',
            'status'         => 'processing',
            'status_handle'  => 'processing',
            'status_label'   => 'Processing',
            'status_color'   => '#1F6AE1',
            'subtotal'       => '149.98',
            'discount'       => '0.00',
            'shipping_cost'  => '9.99',
            'tax_total'      => '12.00',
            'total'          => '171.97',
            'currency'       => 'USD',
            'created_at'     => current_time( 'mysql' ),
            'billing_first_name'  => 'Jane',
            'billing_last_name'   => 'Smith',
            'billing_email'       => $to !== '' ? $to : 'jane@example.com',
            'billing_phone'       => '(555) 123-4567',
            'billing_address_1'   => '123 Test Street',
            'billing_city'        => 'Demo City',
            'billing_state'       => 'CA',
            'billing_postcode'    => '90210',
            'billing_country'     => 'US',
            'shipping_first_name' => 'Jane',
            'shipping_last_name'  => 'Smith',
            'shipping_address_1'  => '123 Test Street',
            'shipping_city'       => 'Demo City',
            'shipping_state'      => 'CA',
            'shipping_postcode'   => '90210',
            'shipping_country'    => 'US',
            'payment_method'      => 'Credit card (test)',
            'shipping_method'     => 'Standard Shipping',
            'customer_note'       => 'This is a test email — no real order was placed.',
            'ip_address'          => '203.0.113.7',
        ];

        $items = [
            [
                'name'            => 'Wireless Headphones Pro',
                'product_name'    => 'Wireless Headphones Pro',
                'sku'             => 'WHP-001',
                'price'           => '99.99',
                'quantity'        => 1,
                'total'           => '99.99',
                'line_total'      => '99.99',
                'options'         => [ [ 'option_name' => 'Color', 'variant_name' => 'Midnight Black' ] ],
                'options_display' => 'Color: Midnight Black',
            ],
            [
                'name'            => 'USB-C Hub Adapter',
                'product_name'    => 'USB-C Hub Adapter',
                'sku'             => 'HUB-042',
                'price'           => '49.99',
                'quantity'        => 1,
                'total'           => '49.99',
                'line_total'      => '49.99',
                'options'         => [],
                'options_display' => '',
            ],
        ];

        return [ $order, $items ];
    }

    /**
     * Send a test email with sample data for a given template type.
     *
     * Used by admin to verify email transport (php_mail / SMTP / sendmail)
     * and preview what the store sends. Since B79 each type renders the SAME
     * template row the live mail uses, with the sample order's tokens.
     *
     * @param  string $type  One of: order_confirmation, new_order_admin, order_status_update
     * @param  string $to    Recipient email address.
     * @return array{ success:bool, message:string, method:string }
     */
    public function send_test( string $type, string $to ): array {
        $method = SettingsService::get( 'emails', 'email_method', 'php_mail' );

        [ $order, $items ] = self::sample_order( $to );

        $extra  = [ 'payment_instructions' => $this->payment_instructions_html( $order ) ];
        $append = [ 'payment_instructions' ];

        switch ( $type ) {
            case 'order_confirmation':
                $slug     = 'order_placed';
                $receiver = 'customer';
                break;

            case 'new_order_admin':
                $slug     = 'order_placed';
                $receiver = 'admin';
                break;

            case 'order_status_update':
                $order['status_handle'] = 'completed';
                $order['status_label']  = 'Completed';
                $extra['old_status']    = 'Processing';
                $slug     = self::status_template_slug( 'completed', 'customer' );
                $receiver = 'customer';
                break;

            default:
                return [
                    'success' => false,
                    'message' => 'Unknown email type: ' . $type,
                    'method'  => $method,
                ];
        }

        $built    = $this->order_tokens( $order, $items, $extra );
        $rendered = TemplateMailer::render( $slug, $receiver, $built['tokens'], $built['raw'], $append );
        if ( ! $rendered ) {
            return [
                'success' => false,
                'message' => sprintf( 'No "%s" template for receiver %s.', $slug, $receiver ),
                'method'  => $method,
            ];
        }
        $subject = '[TEST] ' . $rendered['subject'];
        $html    = $rendered['html'];

        // Capture PHPMailer errors for better diagnostics.
        $mail_error = '';
        $error_cb = function( $wp_error ) use ( &$mail_error ) {
            if ( is_wp_error( $wp_error ) ) {
                $mail_error = $wp_error->get_error_message();
                $data = $wp_error->get_error_data();
                if ( ! empty( $data['phpmailer_exception_code'] ) ) {
                    $mail_error .= ' (code ' . $data['phpmailer_exception_code'] . ')';
                }
            }
        };
        add_action( 'wp_mail_failed', $error_cb );

        $sent = $this->send( $to, $subject, $html );

        remove_action( 'wp_mail_failed', $error_cb );

        $fail_detail = $mail_error !== ''
            ? $mail_error
            : 'wp_mail() returned false. Check server mail log for details.';

        return [
            'success' => $sent,
            'message' => $sent
                ? sprintf( 'Test email (%s) sent to %s via %s.', $type, $to, $method )
                : sprintf( 'Failed: %s (transport: %s)', $fail_detail, $method ),
            'method'  => $method,
        ];
    }

    // ══════════════════════════════════════════════════════════════════════════
    // INTERNAL HELPERS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Dispatch the email via wp_mail().
     *
     * @param  string $to       Recipient email.
     * @param  string $subject  Email subject.
     * @param  string $html     HTML body.
     * @param  array  $headers  Additional wp_mail headers.
     * @return bool
     */
    private function send( string $to, string $subject, string $html, array $headers = [] ): bool {
        $headers  = array_merge( $this->header_lines(), $headers );

        /**
         * Filter the compiled headers before sending.
         *
         * @param array  $headers
         * @param string $to
         * @param string $subject
         */
        $headers = apply_filters( 'titancart_email_headers', $headers, $to, $subject );

        add_filter( 'wp_mail_content_type', [ $this, 'set_html_content_type' ] );
        $sent = wp_mail( $to, $subject, $html, $headers );
        remove_filter( 'wp_mail_content_type', [ $this, 'set_html_content_type' ] );

        if ( ! $sent ) {
            titancart_log( sprintf( 'TitanCart Mailer: wp_mail() failed for %s — Subject: %s', $to, $subject ) );
        }

        return $sent;
    }

    /**
     * The From + Content-Type header lines every TitanCart e-mail carries.
     * Shared with Services\TemplateMailer (S527, B58) so a templated send
     * leaves with the same sender identity as the PHP-rendered mails.
     *
     * @return string[]
     */
    public function header_lines(): array {
        return [
            sprintf( 'From: %s <%s>', $this->from_name, $this->from_email ),
            'Content-Type: text/html; charset=UTF-8',
        ];
    }

    /**
     * Force wp_mail to use text/html content type during our sends.
     *
     * @return string
     */
    public function set_html_content_type(): string {
        return 'text/html';
    }

    /**
     * Format a money amount for display in emails.
     *
     * @param  string|float $amount
     * @param  string       $currency  3-letter currency code.
     * @return string
     */
    public function format_money( string|float $amount, string $currency = 'USD' ): string {
        return apply_filters(
            'titancart_format_money_email',
            number_format( (float) $amount, 2 ) . ' ' . strtoupper( $currency ),
            $amount,
            $currency
        );
    }

    /**
     * Get the admin email address to send admin notifications to (new order,
     * low stock, …). Public static since S527 (B58) so the Notifications
     * module resolves the address through the same filter.
     *
     * @return string
     */
    public static function get_admin_email(): string {
        // B77 slice 1 (S539): Settings → General Settings → Company → "Site
        // administrator e-mail address" (email_site_admin) is the admin inbox when
        // set; the WordPress admin e-mail stays the fallback. The field was labelled
        // "(coming soon)" since S105 — it is wired now.
        $site_admin = (string) SettingsService::get( 'company', 'email_site_admin', '' );
        $default    = ( $site_admin !== '' && is_email( $site_admin ) ) ? $site_admin : (string) get_option( 'admin_email' );
        return (string) apply_filters(
            'titancart_admin_order_notification_email',
            $default
        );
    }

    /**
     * The template slug for a status mail: `order_status_<handle>` when that
     * row exists for the receiver, else the generic `order_status_changed`
     * (a merchant-added status, or a default row that was deleted). Before
     * B79 the seeds were named after CS-Cart's statuses (paid / complete /
     * open …) and only five handles mapped; Migration 77 renamed those rows.
     *
     * @param string $handle    Status handle, e.g. 'processing'.
     * @param string $receiver  'customer' | 'admin'.
     */
    public static function status_template_slug( string $handle, string $receiver = 'customer' ): string {
        $handle = sanitize_key( $handle );
        $slug   = 'order_status_' . $handle;
        if ( $handle !== '' && TemplateMailer::template_exists( $slug, $receiver ) ) {
            return $slug;
        }
        return self::GENERIC_STATUS_SLUG;
    }
}
