<?php
/**
 * TitanCart Notifications REST Controller
 *
 * Manages notification event toggles per receiver (customer/admin)
 * and email template CRUD.
 *
 * @package TitanCart\REST\Settings
 */

namespace TitanCart\REST\Settings;

defined( 'ABSPATH' ) || exit;

class NotificationsController {

    private $db;
    private $namespace = 'titancart/v1';

    public function __construct() {
        $this->db = titancart_db();
    }

    public function register_routes(): void {
        // Notification event toggles
        register_rest_route( $this->namespace, '/notifications/events', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_events' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);
        register_rest_route( $this->namespace, '/notifications/settings', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_settings' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);
        register_rest_route( $this->namespace, '/notifications/settings', [
            'methods'             => 'PUT',
            'callback'            => [ $this, 'update_settings' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);

        // Email templates
        register_rest_route( $this->namespace, '/email/templates', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_templates' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);
        register_rest_route( $this->namespace, '/email/templates/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_template' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);
        register_rest_route( $this->namespace, '/email/templates/(?P<id>\d+)', [
            'methods'             => 'PUT',
            'callback'            => [ $this, 'update_template' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);
        register_rest_route( $this->namespace, '/email/templates/(?P<id>\d+)/status', [
            'methods'             => 'PUT',
            'callback'            => [ $this, 'toggle_template_status' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);

        // Documents (stub list)
        register_rest_route( $this->namespace, '/notifications/documents', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_documents' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);

        // Test email sender
        register_rest_route( $this->namespace, '/email/test', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'send_test_email' ],
            'permission_callback' => [ $this, 'check_admin' ],
        ]);
    }

    public function check_admin(): bool {
        return current_user_can( 'manage_options' );
    }

    /* ────────────────────────────────────────────────────────────────────
     * Helper: prefixed table name
     * ──────────────────────────────────────────────────────────────────── */
    private function t( string $name ): string {
        return $this->db->table( $name );
    }

    /* ────────────────────────────────────────────────────────────────────
     * Event schema — defines all notification events grouped by category
     * ──────────────────────────────────────────────────────────────────── */
    private function event_schema(): array {
        // Fetch dynamic order statuses from tc_order_statuses + translations
        $os_tbl  = $this->t('order_statuses');
        $ost_tbl = $this->t('order_status_translations');
        $statuses = $this->db->getArray(
            "SELECT os.handle, COALESCE(ost.name, os.handle) AS name
             FROM {$os_tbl} os
             LEFT JOIN {$ost_tbl} ost ON ost.status_id = os.id AND ost.language_code = 'en'
             WHERE os.type = 'order'
             ORDER BY os.position ASC"
        );
        if ( empty( $statuses ) ) {
            $statuses = [
                [ 'handle' => 'pending',    'name' => 'Pending' ],
                [ 'handle' => 'processing', 'name' => 'Processing' ],
                [ 'handle' => 'on_hold',    'name' => 'On Hold' ],
                [ 'handle' => 'completed',  'name' => 'Completed' ],
                [ 'handle' => 'cancelled',  'name' => 'Cancelled' ],
                [ 'handle' => 'refunded',   'name' => 'Refunded' ],
                [ 'handle' => 'failed',     'name' => 'Failed' ],
            ];
        }

        // Build order status events dynamically.
        //
        // B77 slice 1 (S539): this list is now TRUTHFUL — every event here has a
        // sender that consults its toggle (TemplateMailer::should_send), and the
        // events that had no sender anywhere (order.updated, order.shipped,
        // account.group_*, account.password_recovery — WordPress core's own
        // mail —, customer.group_requested, giftcard.status_pending/disabled/
        // used, giftcard.updated, review.reply_added, system.shipping_error)
        // are gone from the page until a feature exists to send them. Their
        // template rows stay in the table, hidden by get_templates().
        //
        // 'default' => 0 marks an OPT-IN event: with no row saved it is OFF
        // (TemplateMailer::event_enabled reads this; the SPA's isEnabled() does
        // too). Used for every ADMIN receiver that is NEW in this release, so an
        // upgrade never starts mailing an inbox that did not get that mail before.
        // 'layout' => 'builtin' marked a mail still rendered from a PHP layout.
        // Since B79 (S543) every ORDER mail and since B80 (S544) every OTHER mail
        // renders its template row, so no event carries it any more (the SPA's
        // badge code stays, inert). 'from' => 'orders' | 'users' | 'admin' names
        // the department whose address is the From (TemplateMailer::headers_for,
        // B80): the order department unless an event says otherwise.
        $order_events = [
            [ 'id' => 'order.placed', 'name' => 'Order was placed', 'receivers' => ['customer','admin'],
              'hint' => 'Customer: the "Order Confirmation" template, or "Order Received" / "Payment Under Review" while a card payment is only authorised. Admin: the "New Order Notification" template.' ],
        ];
        foreach ( $statuses as $s ) {
            $handle = is_array($s) ? $s['handle'] : $s->handle;
            $name   = is_array($s) ? $s['name']   : $s->name;
            $order_events[] = [
                'id'        => 'order.status_' . $handle,
                'name'      => 'Order status changed to ' . $name,
                'receivers' => ['customer','admin'],
                'default'   => [ 'customer' => 1, 'admin' => 0 ],
                'hint'      => 'Customer: sent when the status also has "Notify customer" ticked under Settings → Order Statuses. Admin: off until you switch it on. A status without a template of its own uses "Order status changed: other statuses".',
            ];
        }
        $order_events[] = [ 'id' => 'order.downloads_ready', 'name' => 'Download links are ready', 'receivers' => ['customer'],
            'hint' => 'Sent when download links are issued after the confirmation already went out. A resend from the order page uses the "Download links resent" template and ignores this switch.' ];
        // B80 (S544): the shipment mail — sent only when the administrator ticks the
        // box on the Fulfillment form, so default ON starts nothing by itself.
        $order_events[] = [ 'id' => 'order.shipped', 'name' => 'Shipment sent (with tracking)', 'receivers' => ['customer'],
            'hint' => 'Sent when you tick "E-mail the customer about this shipment" on Sales → Fulfillment. A new shipment uses the "Order Shipped" template; changing the tracking number of an existing shipment with the box ticked uses "Tracking information updated".' ];

        $groups = [
            [
                'group' => 'Orders',
                'events' => $order_events,
            ],
            [
                'group' => 'Products',
                'events' => [
                    [ 'id' => 'product.back_in_stock',  'name' => 'Product is back in stock',      'receivers' => ['customer'] ],
                    [ 'id' => 'product.low_stock',       'name' => 'Product low stock alert',       'receivers' => ['admin'] ],
                ],
            ],
            [
                'group' => 'Account',
                'events' => [
                    [ 'id' => 'account.created',     'name' => 'Account was created',     'receivers' => ['customer','admin'], 'default' => [ 'customer' => 1, 'admin' => 0 ], 'from' => 'users' ],
                    [ 'id' => 'account.activated',   'name' => 'Account was activated',   'receivers' => ['customer','admin'], 'default' => [ 'customer' => 1, 'admin' => 0 ], 'from' => 'users', 'hint' => 'Sent when an administrator sets a customer\'s status to Active.' ],
                    [ 'id' => 'account.deactivated', 'name' => 'Account was deactivated', 'receivers' => ['customer','admin'], 'default' => [ 'customer' => 1, 'admin' => 0 ], 'from' => 'users', 'hint' => 'Sent when an administrator sets a customer\'s status to Disabled or Banned.' ],
                    // B80 (S544): the customer's OWN change under My Account; an administrator's edit sends nothing. Opt-in both ways.
                    [ 'id' => 'account.updated',     'name' => 'Account details were updated', 'receivers' => ['customer','admin'], 'default' => [ 'customer' => 0, 'admin' => 0 ], 'from' => 'users', 'hint' => 'Sent when a customer changes their own details under My Account (not when you edit the account). Off until you switch it on.' ],
                    // F49 (S556): customer groups you apply for — approved / declined by an administrator (Customers → Customer Groups → Requests, or the customer's editor).
                    [ 'id' => 'account.group_approved', 'name' => 'Customer group membership activated', 'receivers' => ['customer'], 'default' => [ 'customer' => 1 ], 'from' => 'users', 'hint' => 'Sent when you approve a customer\'s application to a customer group, or add them to one.' ],
                    [ 'id' => 'account.group_declined', 'name' => 'Customer group application declined', 'receivers' => ['customer'], 'default' => [ 'customer' => 1 ], 'from' => 'users', 'hint' => 'Sent when you decline a customer\'s application to a customer group.' ],
                ],
            ],
            [
                'group' => 'Customers',
                'events' => [
                    [ 'id' => 'customer.requires_activation', 'name' => 'Account requires activation', 'receivers' => ['admin'], 'default' => [ 'admin' => 0 ], 'from' => 'users' ],
                    // F49 (S556): opt-in like its siblings — the Requests tab shows the pending count either way.
                    [ 'id' => 'customer.group_requested', 'name' => 'Customer group application received', 'receivers' => ['admin'], 'default' => [ 'admin' => 0 ], 'from' => 'users', 'hint' => 'Sent when a customer applies to join a customer group under My Account. Off until you switch it on; pending applications are listed under Customers → Customer Groups → Requests.' ],
                ],
            ],
        ];
        if ( class_exists( \TitanCart\Modules\GiftCards\GiftCardsModule::class ) ) {
            $groups[] = [
                'group' => 'Gift Cards',
                'events' => [
                    [ 'id' => 'giftcard.status_active', 'name' => 'Gift card delivered (card active)', 'receivers' => ['customer'],
                      'hint' => 'Sent to the recipient when a digital gift card is created active, bought in the store, or re-sent from Growth → Gift Cards; the "Gift Card" template.' ],
                ],
            ];
        }
        // B167 (S570): the double opt-in mail Email Campaigns always promised. The
        // subscriber manager's send_confirmation_email() sends it when no list
        // autoresponder that went out carried %ACTIVATION_LINK. Only where the
        // module ships (not Lite).
        if ( class_exists( \TitanCart\Modules\Newsletters\NewslettersModule::class ) ) {
            $groups[] = [
                'group' => 'Email Campaigns',
                'events' => [
                    [ 'id' => 'newsletter.confirm', 'name' => 'Subscription confirmation (double opt-in)', 'receivers' => ['customer'], 'default' => [ 'customer' => 1 ],
                      'hint' => 'Sent to a new subscriber when none of their lists has an autoresponder carrying the %ACTIVATION_LINK tag. The link confirms the address; no campaign reaches it until then. A list autoresponder with the tag is used instead and is never doubled. Off: those sign-ups stay unconfirmed and receive nothing.' ],
                ],
            ];
        }
        if ( class_exists( \TitanCart\Modules\Rma\RmaModule::class ) ) {
            $groups[] = [
                'group' => 'Returns',
                'events' => [
                    [ 'id' => 'return.requested',        'name' => 'Return was requested',              'receivers' => ['customer','admin'], 'hint' => 'Admin: goes to the site-administrator address and also needs "Email admin on new return request" under Extensions → RMA.' ],
                    [ 'id' => 'return.status_approved',  'name' => 'Return status changed to Approved',  'receivers' => ['customer'] ],
                    [ 'id' => 'return.status_declined',  'name' => 'Return status changed to Declined',  'receivers' => ['customer'] ],
                    [ 'id' => 'return.status_completed', 'name' => 'Return status changed to Completed', 'receivers' => ['customer'] ],
                ],
            ];
        }
        $groups[] = [
            'group' => 'Reviews',
            'events' => [
                [ 'id' => 'review.new_posted', 'name' => 'New review posted', 'receivers' => ['admin'], 'default' => [ 'admin' => 0 ] ],
            ],
        ];
        // B80 (S544): System — only where live carrier rates exist (the carrier
        // classes are a Pro file set), sent FROM and TO the site administrator.
        if ( class_exists( \TitanCart\Modules\Shipping\Carriers\CarrierBase::class ) ) {
            $groups[] = [
                'group' => 'System',
                'events' => [
                    [ 'id' => 'system.shipping_error', 'name' => 'Live shipping rates failed', 'receivers' => ['admin'], 'default' => [ 'admin' => 0 ], 'from' => 'admin',
                      'hint' => 'Sent when a carrier (USPS, UPS, FedEx) rejects a live-rate request — wrong credentials, an API outage. At most one e-mail per carrier per hour; every failure is also listed under Settings → System Logs. Off until you switch it on.' ],
                ],
            ];
        }

        return $groups;
    }

    /* ────────────────────────────────────────────────────────────────────
     * GET /notifications/events — schema of all events with groups
     * ──────────────────────────────────────────────────────────────────── */
    public function get_events( $request ): \WP_REST_Response {
        return new \WP_REST_Response( $this->event_schema(), 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * GET /notifications/settings — current toggle values
     * ──────────────────────────────────────────────────────────────────── */
    public function get_settings( $request ): \WP_REST_Response {
        $tbl = $this->t('notification_settings');
        $rows = $this->db->getArray(
            "SELECT event_id, receiver, transport, enabled FROM {$tbl}"
        );
        // Key by event_id|receiver|transport
        $map = [];
        foreach ( $rows as $r ) {
            // S527 find 1: getArray() returns ARRAY_A rows — the object reads here
            // collapsed every saved toggle into one "||" key, so the SPA never
            // showed a switched-off event (and logged three E_WARNINGs per row).
            $key = $r['event_id'] . '|' . $r['receiver'] . '|' . $r['transport'];
            $map[ $key ] = (int) $r['enabled'];
        }
        return new \WP_REST_Response( $map, 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * PUT /notifications/settings — bulk upsert toggles
     * Body: { "order.shipped|customer|email": 1, "order.shipped|admin|email": 0, ... }
     * ──────────────────────────────────────────────────────────────────── */
    public function update_settings( $request ): \WP_REST_Response {
        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            return new \WP_REST_Response( [ 'error' => 'Invalid body' ], 400 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'tc_notification_settings';

        foreach ( $body as $key => $enabled ) {
            $parts = explode( '|', $key );
            if ( count( $parts ) !== 3 ) continue;

            $event_id  = sanitize_text_field( $parts[0] );
            $receiver  = in_array( $parts[1], ['customer','admin'], true ) ? $parts[1] : 'customer';
            $transport = sanitize_text_field( $parts[2] );
            $enabled   = $enabled ? 1 : 0;

            $wpdb->query( $wpdb->prepare(
                "INSERT INTO {$table} (event_id, receiver, transport, enabled)
                 VALUES (%s, %s, %s, %d)
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)",
                $event_id, $receiver, $transport, $enabled
            ));
        }

        return new \WP_REST_Response( [ 'saved' => true ], 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * GET /email/templates — list all templates
     * ──────────────────────────────────────────────────────────────────── */
    public function get_templates( $request ): \WP_REST_Response {
        $tbl      = $this->t('email_templates');
        $receiver = sanitize_text_field( $request->get_param('receiver') ?? '' );

        if ( in_array( $receiver, ['customer','admin'], true ) ) {
            $rows = $this->db->getArray(
                "SELECT id, slug, receiver, name, subject, status, created_at, updated_at FROM {$tbl} WHERE receiver = ?s ORDER BY name ASC",
                $receiver
            );
        } else {
            $rows = $this->db->getArray(
                "SELECT id, slug, receiver, name, subject, status, created_at, updated_at FROM {$tbl} ORDER BY receiver ASC, name ASC"
            );
        }

        // If table is empty, seed defaults
        if ( empty( $rows ) ) {
            $this->seed_default_templates();
            $rows = $this->db->getArray(
                "SELECT id, slug, receiver, name, subject, status, created_at, updated_at FROM {$tbl} ORDER BY receiver ASC, name ASC"
            );
        }

        // B77 slice 1 (S539): every row carries its event (event_id / event_name) and
        // layout ('template' = the body is what gets sent; 'builtin' = still the PHP
        // layout — Disabled suppresses it, the body editor does not change it yet).
        // Rows whose slug has no sender anywhere are hidden (the DB row stays).
        $out = [];
        foreach ( $rows as $row ) {
            $dec = $this->decorate_template_row( (array) $row );
            if ( $dec !== null ) {
                $out[] = $dec;
            }
        }
        return new \WP_REST_Response( $out, 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * GET /email/templates/{id} — single template with body
     * ──────────────────────────────────────────────────────────────────── */
    public function get_template( $request ): \WP_REST_Response {
        $id  = (int) $request['id'];
        $tbl = $this->t('email_templates');
        $row = $this->db->getRow( "SELECT * FROM {$tbl} WHERE id = ?i", $id );
        if ( ! $row ) {
            return new \WP_REST_Response( [ 'error' => 'Template not found' ], 404 );
        }
        return new \WP_REST_Response( $row, 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * PUT /email/templates/{id} — update template subject + body
     * ──────────────────────────────────────────────────────────────────── */
    public function update_template( $request ): \WP_REST_Response {
        $id   = (int) $request['id'];
        $body = $request->get_json_params();

        $update = [];
        if ( isset( $body['subject'] ) )   $update['subject']   = sanitize_text_field( $body['subject'] );
        if ( isset( $body['body_html'] ) ) $update['body_html'] = self::clean_body_html( (string) $body['body_html'] ); // B77 (S539): keeps the <html>/<head>/<body> wrapper; B79 (S543): and the DOCTYPE
        if ( isset( $body['name'] ) )      $update['name']      = sanitize_text_field( $body['name'] );
        if ( isset( $body['status'] ) )    $update['status']    = in_array( $body['status'], ['active','disabled'], true ) ? $body['status'] : 'active';

        if ( empty( $update ) ) {
            return new \WP_REST_Response( [ 'error' => 'Nothing to update' ], 400 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';
        $wpdb->update( $table, $update, [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'saved' => true ], 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * PUT /email/templates/{id}/status — quick toggle Active/Disabled
     * ──────────────────────────────────────────────────────────────────── */
    public function toggle_template_status( $request ): \WP_REST_Response {
        $id   = (int) $request['id'];
        $body = $request->get_json_params();
        $status = ( isset( $body['status'] ) && $body['status'] === 'disabled' ) ? 'disabled' : 'active';

        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';
        $wpdb->update( $table, [ 'status' => $status ], [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'status' => $status ], 200 );
    }

    /* ────────────────────────────────────────────────────────────────────
     * GET /notifications/documents — static list of document types
     * ──────────────────────────────────────────────────────────────────── */
    public function get_documents( $request ): \WP_REST_Response {
        $docs = [
            [ 'name' => 'Invoice',            'code' => 'order.invoice',               'description' => 'Branded printable invoice — opened from each order, the customer account, and a link in order confirmation emails.' ],
            [ 'name' => 'Order Summary',      'code' => 'order.summary',               'description' => 'Brief order summary for confirmation emails.' ],
            [ 'name' => 'Packing Slip',       'code' => 'packing_slip.default',        'description' => 'Packing slip for warehouse fulfillment.' ],
            [ 'name' => 'Gift Card Voucher',  'code' => 'gift_card.default',           'description' => 'Printable gift card voucher.' ],
        ];
        return new \WP_REST_Response( $docs, 200 );
    }

    /**
     * Send a test email using the active transport (php_mail / SMTP / sendmail).
     *
     * POST /titancart/v1/email/test
     * Body: { "type": "order_confirmation|new_order_admin|order_status_update", "to": "email@example.com" }
     */
    public function send_test_email( $request ): \WP_REST_Response {
        $body = $request->get_json_params();
        $type = sanitize_key( $body['type'] ?? '' );
        $to   = sanitize_email( $body['to'] ?? '' );
        $template_id = (int) ( $body['template_id'] ?? 0 ); // B77 (S539): test of an edited template

        if ( ! $type && ! $template_id ) {
            return new \WP_REST_Response( [ 'success' => false, 'message' => 'Missing "type" parameter.' ], 400 );
        }
        if ( ! is_email( $to ) ) {
            return new \WP_REST_Response( [ 'success' => false, 'message' => 'Invalid email address.' ], 400 );
        }

        $mailer = new \TitanCart\Modules\Orders\Mailer();
        if ( $template_id > 0 ) {
            // B77 slice 1 (S539): a test of a TEMPLATE sends that template's current
            // subject + body with sample tokens — before, every test sent one of the
            // three PHP layouts whatever the merchant had edited.
            $row = $this->db->getRow( "SELECT slug, receiver FROM {$this->t('email_templates')} WHERE id = ?i", $template_id );
            if ( ! $row ) {
                return new \WP_REST_Response( [ 'success' => false, 'message' => 'Template not found.' ], 404 );
            }
            // B79 (S543): the order tokens carry HTML (items table, addresses …) — pass the raw keys.
            $rendered = \TitanCart\Services\TemplateMailer::render( (string) $row['slug'], (string) $row['receiver'], self::sample_tokens( $to ), self::sample_raw_keys(), [ 'payment_instructions', 'downloads', 'extension_blocks' ] );
            if ( ! $rendered ) {
                return new \WP_REST_Response( [ 'success' => false, 'message' => 'Template could not be rendered.' ], 500 );
            }
            // B80 (S544): the test goes out with the headers the live mail would carry (department From, support Reply-To).
            $event   = self::template_event( (string) $row['slug'], (string) $row['receiver'] ) ?? 'order.placed';
            $headers = \TitanCart\Services\TemplateMailer::headers_for( $event === 'order.status_*' ? 'order.placed' : $event, (string) $row['receiver'] );
            $sent    = wp_mail( $to, '[Test] ' . $rendered['subject'], $rendered['html'], $headers );
            return new \WP_REST_Response( [ 'success' => (bool) $sent, 'message' => $sent ? 'Test e-mail sent to ' . $to . '.' : 'wp_mail() returned false. Check the server mail log.' ], $sent ? 200 : 500 );
        }
        $result = $mailer->send_test( $type, $to );

        return new \WP_REST_Response( $result, $result['success'] ? 200 : 500 );
    }

    /**
     * Sanitise a saved template body. wp_kses() with the e-mail allow-list keeps
     * the <html>/<head>/<body> wrapper (B77) but drops `<!DOCTYPE html>` — an
     * unknown "tag" to kses — so a body that still starts with <html> gets the
     * DOCTYPE back (B79, S543; the S539 residual). A DOCTYPE kses turned into
     * text is removed first so it is not doubled.
     */
    public static function clean_body_html( string $html ): string {
        // kses runs every style="" through safecss_filter_attr(), which drops any
        // declaration whose value still contains one of `( & = }` after its url() /
        // gradient / calc() passes — so `background:{accent_color}` (the order seeds'
        // header and button) and `color:{accent_color}` vanished on the first save,
        // leaving white text on white (§S543 item 9 find). Allow a declaration whose
        // value is exactly one `{token}` (a hex at send time). The same rule is why the
        // seeds use a hex box-shadow, not rgba(): a parenthesis would drop it.
        $allow_token = static function ( bool $allow, string $css ): bool {
            return $allow || (bool) preg_match( '/^\s*[a-z-]+\s*:\s*\{[a-z_]+\}\s*$/i', $css );
        };
        add_filter( 'safecss_filter_attr_allow_css', $allow_token, 10, 2 );
        $clean = wp_kses( $html, self::email_allowed_html() );
        remove_filter( 'safecss_filter_attr_allow_css', $allow_token, 10 );
        $clean = (string) preg_replace( '/^\s*&lt;!DOCTYPE[^&]*&gt;\s*/i', '', $clean );
        if ( preg_match( '/^\s*<html[\s>]/i', $clean ) ) {
            $clean = '<!DOCTYPE html>' . ltrim( $clean );
        }
        return $clean;
    }

    /* ────────────────────────────────────────────────────────────────────
     * Email layout wrapper — responsive, clean, works in all clients
     * (the wrapper the non-order seeds use; kept byte-for-byte because
     * Migration 77 compares stored order rows against the OLD seeds)
     * ──────────────────────────────────────────────────────────────────── */
    private function email_wrap( string $body ): string {
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>{site_name}</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f7;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#1c2430;font-size:15px;line-height:1.6;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;"><tr><td align="center" style="padding:32px 16px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,0.06);">'
            /* Header */
            . '<tr><td style="background:#171717;padding:24px 32px;text-align:center;">'
            . '<span style="color:#ffffff;font-size:20px;font-weight:700;letter-spacing:-0.3px;">{site_name}</span>'
            . '</td></tr>'
            /* Body */
            . '<tr><td style="padding:32px;">' . $body . '</td></tr>'
            /* Footer */
            . '<tr><td style="padding:20px 32px;background:#f9fafb;border-top:1px solid #e5e7eb;text-align:center;font-size:12px;color:#6b7280;">'
            . '<p style="margin:0 0 4px;">This email was sent by <strong>{site_name}</strong></p>'
            . '<p style="margin:0;"><a href="{site_url}" style="color:#2563eb;text-decoration:none;">{site_url}</a></p>'
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /* ── Reusable fragments ── */
    private function btn( string $url, string $label, string $bg = '#171717' ): string {
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0;"><tr>'
            . '<td style="background:'.$bg.';border-radius:6px;padding:12px 28px;text-align:center;">'
            . '<a href="'.$url.'" style="color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;">'.$label.'</a>'
            . '</td></tr></table>';
    }

    private function order_details_block(): string {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:20px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
            . '<tr style="background:#f9fafb;"><td style="padding:10px 16px;font-size:13px;font-weight:600;color:#6b7280;">Order Details</td></tr>'
            . '<tr><td style="padding:16px;">{order_items}</td></tr>'
            . '<tr><td style="padding:12px 16px;border-top:1px solid #e5e7eb;text-align:right;font-weight:700;font-size:16px;">Total: {order_total}</td></tr>'
            . '</table>';
    }

    private function address_block(): string {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;">'
            . '<tr><td width="50%" valign="top" style="padding-right:12px;">'
            . '<p style="margin:0 0 4px;font-size:12px;font-weight:600;color:#6b7280;text-transform:uppercase;">Billing Address</p>'
            . '<p style="margin:0;font-size:13px;">{billing_address}</p></td>'
            . '<td width="50%" valign="top" style="padding-left:12px;">'
            . '<p style="margin:0 0 4px;font-size:12px;font-weight:600;color:#6b7280;text-transform:uppercase;">Shipping Address</p>'
            . '<p style="margin:0;font-size:13px;">{shipping_address}</p></td>'
            . '</tr></table>';
    }

    /* ────────────────────────────────────────────────────────────────────
     * B79 (S543) — the wrapper and fragments the ORDER seeds use. Mirrors what
     * templates/emails/base.php rendered for the PHP-layout mails: the accent
     * colour on the header, the logo (or the site name) via {site_logo}, the
     * © / address / phone footer via {company_footer}. All three are tokens
     * Orders\Mailer::order_tokens() fills, so the look follows the store's
     * settings instead of being baked into the row.
     * ──────────────────────────────────────────────────────────────────── */
    private function order_wrap( string $body, string $footer_sentence ): string {
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>{site_name}</title></head>'
            . '<body style="margin:0;padding:0;background:#F6F8FB;font-family:\'Segoe UI\',Arial,sans-serif;color:#1C2430;font-size:14px;line-height:1.65;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6F8FB;"><tr><td align="center" style="padding:40px 20px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 1px 4px #E1E5EA;">'
            /* Header */
            . '<tr><td style="background:{accent_color};padding:28px 40px;text-align:center;"><a href="{site_url}" style="text-decoration:none;">{site_logo}</a></td></tr>'
            /* Body */
            . '<tr><td style="padding:40px;">' . $body . '</td></tr>'
            /* Footer */
            . '<tr><td style="padding:24px 40px;background:#F6F8FB;border-top:1px solid #E1E5EA;text-align:center;font-size:12px;color:#5A6270;line-height:1.6;">'
            . '{company_footer}'
            . '<p style="margin:8px 0 0;">' . $footer_sentence . '</p>'
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    private function order_btn( string $url, string $label ): string {
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 28px;"><tr>'
            . '<td style="background:{accent_color};border-radius:8px;padding:12px 28px;text-align:center;">'
            . '<a href="' . $url . '" style="color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;letter-spacing:.2px;">' . $label . '</a>'
            . '</td></tr></table>';
    }

    private function order_h1( string $text ): string {
        return '<h1 style="margin:0 0 4px;font-size:22px;font-weight:700;color:#0E2B53;">' . $text . '</h1>';
    }

    private function order_h2( string $text ): string {
        return '<h2 style="margin:0 0 12px;font-size:18px;font-weight:700;color:#0E2B53;">' . $text . '</h2>';
    }

    private function order_lead( string $text ): string {
        return '<p style="margin:0 0 8px;color:#5A6270;font-size:13px;">' . $text . '</p>';
    }

    private function order_divider(): string {
        return '<hr style="border:none;border-top:1px solid #E1E5EA;margin:28px 0;">';
    }

    /** Items table + totals rows, under a heading. */
    private function order_items_card( string $heading ): string {
        return $this->order_divider()
            . $this->order_h2( $heading )
            . '{order_items}'
            . '<div style="margin-top:12px;">{order_totals}</div>';
    }

    /** Billing + shipping side by side. */
    private function order_addresses(): string {
        $cell = 'width="50%" valign="top" style="background:#F6F8FB;border-radius:8px;padding:16px;font-size:13px;line-height:1.7;"';
        return $this->order_divider()
            . $this->order_h2( 'Addresses' )
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td ' . $cell . '><strong>Billing</strong><br>{billing_address}</td>'
            . '<td style="width:16px;"></td>'
            . '<td ' . $cell . '><strong>Shipping</strong><br>{shipping_address}</td>'
            . '</tr></table>';
    }

    private function order_meta_line( string $label, string $token ): string {
        return '<strong>' . $label . '</strong> ' . $token . '<br>';
    }

    private function order_footer_note( string $text ): string {
        return $this->order_divider()
            . '<p style="margin:0;color:#5A6270;font-size:12px;text-align:center;">' . $text . '</p>';
    }

    /**
     * The sentence each order status mail opens with, per TitanCart handle.
     * A status without one (a merchant-added status) gets the generic row.
     *
     * @return array<string, array{name:string, customer:string, admin:string}>
     */
    /**
     * The customer "Order status changed" body around one sentence — the seed
     * for every `order_status_<handle>` customer row (0.2.64+). A method, not a
     * closure, so Migration 80 can rebuild the PREVIOUS seed from the previous
     * sentence and recognise an untouched row.
     */
    private function status_customer_body( string $sentence ): string {
        $cust_footer = 'You received this email because you placed an order with us.';
        $questions   = $this->order_footer_note( 'Questions? Reply to this email or contact {company_email}.' );
        return $this->order_wrap(
            $this->order_h1( 'Order Update' )
            . $this->order_lead( 'There is an update on your order <strong>{order_number}</strong>.' )
            . '<div style="background:#F6F8FB;border-radius:10px;padding:20px 24px;margin:16px 0 24px;text-align:center;">'
            . '<div style="font-size:12px;color:#5A6270;margin-bottom:6px;">Order Status</div>'
            . '<div style="display:inline-block;font-size:14px;font-weight:600;padding:6px 16px;border-radius:12px;background:#E8F0FD;color:{accent_color};">{order_status}</div>'
            . '</div>'
            . '<p style="margin:0 0 24px;">' . $sentence . '</p>'
            . $this->order_btn( '{order_url}', 'View Order' )
            . $this->order_divider()
            . $this->order_h2( 'Order Summary' )
            . '<p style="margin:0 0 16px;font-size:13px;">'
            . $this->order_meta_line( 'Order:', '{order_number}' )
            . $this->order_meta_line( 'Placed:', '{order_date}' )
            . $this->order_meta_line( 'Total:', '{order_total}' )
            . '</p>'
            . '<div style="background:#F6F8FB;border-radius:8px;padding:16px;font-size:13px;line-height:1.7;"><strong>Shipping to:</strong><br>{shipping_address}</div>'
            . $questions,
            $cust_footer
        );
    }

    /**
     * Sentences a status seed carried BEFORE the current one — keyed by handle.
     * Migration 80 rebuilds each previous body with status_customer_body() and
     * replaces a stored row only when it still equals one of them (an untouched
     * seed); a merchant's edit is kept. Add a line here whenever a sentence in
     * status_sentences() changes.
     */
    private const PREVIOUS_STATUS_SENTENCES = [
        // 0.2.64 – 0.2.68: promised a refund that Cancel Order never makes (B85).
        'cancelled' => [ 'Your order has been cancelled. If a payment was made, the refund will reach you within 5–10 business days.' ],
    ];

    /**
     * Migration 80 (0.2.69, B85): refresh customer status rows whose body is an
     * untouched PREVIOUS seed to the current seed. Returns replaced / kept counts.
     *
     * @return array{replaced:int, kept:int}
     */
    public function migrate_status_sentences(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';
        $out   = [ 'replaced' => 0, 'kept' => 0 ];
        $normalise = static fn( string $html ): string => trim( (string) preg_replace( '/\s+/', ' ', $html ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        foreach ( self::PREVIOUS_STATUS_SENTENCES as $handle => $old_sentences ) {
            $current = self::status_sentences()[ $handle ]['customer'] ?? null;
            if ( $current === null ) {
                continue;
            }
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, body_html FROM {$table} WHERE slug = %s AND receiver = 'customer' LIMIT 1", 'order_status_' . $handle ), ARRAY_A );
            if ( ! $row ) {
                continue; // the lazy seeder / insert_missing_templates() owns missing rows
            }
            $stored    = $normalise( (string) $row['body_html'] );
            $untouched = false;
            foreach ( $old_sentences as $old ) {
                $old_body = $this->status_customer_body( $old );
                if ( $stored === $normalise( $old_body ) || $stored === $normalise( wp_kses_post( $old_body ) ) ) {
                    $untouched = true;
                    break;
                }
            }
            if ( $untouched ) {
                $wpdb->update( $table, [ 'body_html' => $this->status_customer_body( $current ) ], [ 'id' => (int) $row['id'] ] );
                $out['replaced']++;
            } else {
                $out['kept']++;
            }
        }
        // phpcs:enable

        return $out;
    }

    private static function status_sentences(): array {
        return [
            'pending'    => [ 'name' => 'Pending',    'customer' => 'Your order is awaiting payment. Please complete your payment to proceed.', 'admin' => 'The order is awaiting payment.' ],
            'processing' => [ 'name' => 'Processing', 'customer' => 'We have received your payment and your order is now being prepared.', 'admin' => 'Payment has been received and the order is being prepared.' ],
            'on_hold'    => [ 'name' => 'On Hold',    'customer' => 'Your order is on hold while we check a detail. We will be in touch if we need anything from you.', 'admin' => 'The order has been placed on hold.' ],
            'completed'  => [ 'name' => 'Completed',  'customer' => 'Your order is complete. We hope you enjoy your purchase!', 'admin' => 'The order has been marked as completed.' ],
            'cancelled'  => [ 'name' => 'Cancelled',  'customer' => 'Your order has been cancelled. If you have already paid, we will be in touch about your refund.', 'admin' => 'The order has been cancelled.' ],
            'refunded'   => [ 'name' => 'Refunded',   'customer' => 'Your order has been refunded. Depending on your bank, the money can take 5–10 business days to appear.', 'admin' => 'The order has been refunded.' ],
            'failed'     => [ 'name' => 'Failed',     'customer' => 'Unfortunately the payment for your order could not be processed. Please try again or use a different payment method.', 'admin' => 'Payment has failed for the order.' ],
        ];
    }

    /**
     * The ORDER template seeds (B79, S543): every mail Orders\Mailer sends.
     * Returned as the same row shape the seeder inserts.
     *
     * @return array<int, array{slug:string, receiver:string, name:string, subject:string, body:string}>
     */
    public function order_template_seeds(): array {
        $cust_footer  = 'You received this email because you placed an order with us.';
        $admin_footer = 'Sent by {site_name} to the store administrator.';
        $questions    = $this->order_footer_note( 'Questions? Reply to this email or contact {company_email}.' );

        $rows = [];

        /* ── Order was placed — customer ── */
        $rows[] = [ 'slug' => 'order_placed', 'receiver' => 'customer',
            'name'    => 'Order Confirmation',
            'subject' => 'Your order {order_number} is confirmed — {site_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Thank you, {customer_first_name}!' )
                . $this->order_lead( 'Your order has been received and is being processed.' )
                . '<p style="margin:0 0 28px;">'
                . $this->order_meta_line( 'Order Number:', '{order_number}' )
                . $this->order_meta_line( 'Date:', '{order_date}' )
                . $this->order_meta_line( 'Status:', '{order_status}' )
                . $this->order_meta_line( 'Payment:', '{payment_method}' )
                . $this->order_meta_line( 'Shipping:', '{shipping_method}' )
                . '</p>'
                . $this->order_btn( '{order_url}', 'View Your Order' )
                . '<p style="margin:-16px 0 24px;font-size:13px;"><a href="{invoice_url}" style="color:{accent_color};text-decoration:none;">View or print your invoice &rarr;</a></p>'
                . $this->order_items_card( 'Your Order' )
                . '{payment_instructions}'
                . '{downloads}'
                . '{extension_blocks}'
                . $this->order_addresses()
                . '{customer_note}'
                . $questions,
                $cust_footer
            ),
        ];

        /* ── Order received — card authorised / payment under review (customer) ── */
        $payment_card = static fn( string $inner ): string =>
            '<div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:20px 24px;margin:0 0 28px;">'
            . '<div style="font-size:12px;color:#9A3412;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Payment</div>' . $inner . '</div>';

        $rows[] = [ 'slug' => 'order_authorized', 'receiver' => 'customer',
            'name'    => 'Order Received (card authorised)',
            'subject' => 'Order received: {order_number} — {site_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Thank you, {customer_first_name}!' )
                . $this->order_lead( 'We have received your order.' )
                . '<p style="margin:0 0 28px;">'
                . $this->order_meta_line( 'Order Number:', '{order_number}' )
                . $this->order_meta_line( 'Date:', '{order_date}' )
                . $this->order_meta_line( 'Total:', '{order_total}' )
                . '</p>'
                . $payment_card(
                    '<p style="margin:0 0 6px;font-size:14px;font-weight:600;color:#1F2933;">Your card has been authorised for {authorized_amount}.</p>'
                    . '<p style="margin:0;font-size:13px;color:#5A6270;">The amount is reserved on your card but not yet charged. It will be charged when your order is processed, and we will email your order confirmation at that point. {capture_notice}</p>'
                )
                . $this->order_btn( '{orders_url}', 'View Your Orders' )
                . $this->order_items_card( 'Order Summary' )
                . $this->order_addresses()
                . $questions,
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'order_payment_review', 'receiver' => 'customer',
            'name'    => 'Order Received (payment under review)',
            'subject' => 'Order received: {order_number} — {site_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Thank you, {customer_first_name}!' )
                . $this->order_lead( 'We have received your order.' )
                . '<p style="margin:0 0 28px;">'
                . $this->order_meta_line( 'Order Number:', '{order_number}' )
                . $this->order_meta_line( 'Date:', '{order_date}' )
                . $this->order_meta_line( 'Total:', '{order_total}' )
                . '</p>'
                . $payment_card(
                    '<p style="margin:0 0 6px;font-size:14px;font-weight:600;color:#1F2933;">Your payment is being reviewed.</p>'
                    . '<p style="margin:0;font-size:13px;color:#5A6270;">Your card has not been charged yet. We will email your order confirmation as soon as the review is complete — this usually takes less than a day. If the payment cannot be approved, your order will be cancelled and nothing will be charged.</p>'
                )
                . $this->order_btn( '{orders_url}', 'View Your Orders' )
                . $this->order_items_card( 'Order Summary' )
                . $this->order_addresses()
                . $questions,
                $cust_footer
            ),
        ];

        /* ── Order was placed — admin ── */
        $rows[] = [ 'slug' => 'order_placed', 'receiver' => 'admin',
            'name'    => 'New Order Notification',
            'subject' => 'New order {order_number} on {site_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'New Order Received' )
                . $this->order_lead( 'A new order has been placed on your store. Order <strong>{order_number}</strong> is awaiting your review.' )
                . '<p style="margin:0 0 28px;">'
                . $this->order_meta_line( 'Date:', '{order_date}' )
                . $this->order_meta_line( 'Status:', '{order_status}' )
                . $this->order_meta_line( 'Payment:', '{payment_method}' )
                . $this->order_meta_line( 'Shipping:', '{shipping_method}' )
                . '</p>'
                . $this->order_btn( '{order_admin_url}', 'View Order in Admin' )
                . $this->order_items_card( 'Order Summary' )
                . $this->order_divider()
                . $this->order_h2( 'Customer Details' )
                . '<p style="margin:0 0 16px;">'
                . $this->order_meta_line( 'Name:', '{customer_name}' )
                . $this->order_meta_line( 'Email:', '<a href="mailto:{customer_email}" style="color:{accent_color};">{customer_email}</a>' )
                . $this->order_meta_line( 'Phone:', '{customer_phone}' )
                . $this->order_meta_line( 'IP:', '{ip_address}' )
                . '</p>'
                . $this->order_addresses()
                . '{customer_note}',
                $admin_footer
            ),
        ];

        /* ── Order status changed — one row per TitanCart status, both receivers, plus the generic pair ── */
        $status_customer = fn( string $sentence ): string => $this->status_customer_body( $sentence );
        $status_admin = function ( string $sentence ) use ( $admin_footer ): string {
            return $this->order_wrap(
                $this->order_h1( 'Order Status Changed' )
                . $this->order_lead( 'Order <strong>{order_number}</strong> moved from {old_status} to <strong>{order_status}</strong>.' )
                . '<p style="margin:0 0 24px;">' . $sentence . '</p>'
                . '<p style="margin:0 0 24px;font-size:13px;">'
                . $this->order_meta_line( 'Customer:', '{customer_name} ({customer_email})' )
                . $this->order_meta_line( 'Placed:', '{order_date}' )
                . $this->order_meta_line( 'Total:', '{order_total}' )
                . '</p>'
                . $this->order_btn( '{order_admin_url}', 'View Order in Admin' )
                . $this->order_items_card( 'Order Summary' ),
                $admin_footer
            );
        };

        foreach ( self::status_sentences() as $handle => $s ) {
            $rows[] = [ 'slug' => 'order_status_' . $handle, 'receiver' => 'customer',
                'name' => 'Order status changed: ' . $s['name'], 'subject' => 'Order {order_number} — {order_status}',
                'body' => $status_customer( $s['customer'] ) ];
            // B80 (S544): the admin subject differs from the customer's — both land in
            // one inbox on a one-person store and Gmail threaded them (S543 §F.2).
            $rows[] = [ 'slug' => 'order_status_' . $handle, 'receiver' => 'admin',
                'name' => 'Order status changed: ' . $s['name'], 'subject' => self::ADMIN_STATUS_SUBJECT,
                'body' => $status_admin( $s['admin'] ) ];
        }
        $rows[] = [ 'slug' => \TitanCart\Modules\Orders\Mailer::GENERIC_STATUS_SLUG, 'receiver' => 'customer',
            'name' => 'Order status changed: other statuses', 'subject' => 'Order {order_number} — {order_status}',
            'body' => $status_customer( 'The status of your order is now <strong>{order_status}</strong>.' ) ];
        $rows[] = [ 'slug' => \TitanCart\Modules\Orders\Mailer::GENERIC_STATUS_SLUG, 'receiver' => 'admin',
            'name' => 'Order status changed: other statuses', 'subject' => self::ADMIN_STATUS_SUBJECT,
            'body' => $status_admin( 'The order status is now <strong>{order_status}</strong>.' ) ];

        /* ── Download links ── */
        $downloads = function ( string $heading, string $lead ) use ( $cust_footer, $questions ): string {
            return $this->order_wrap(
                $this->order_h1( $heading )
                . $this->order_lead( $lead )
                . '<div style="background:#F6F8FB;border-radius:8px;padding:14px 18px;margin:16px 0 8px;font-size:13px;"><strong>Order:</strong> {order_number} &nbsp;&middot;&nbsp; <strong>Placed:</strong> {order_date}</div>'
                . '{downloads}'
                . '{extension_blocks}'
                . '<div style="margin-top:24px;">' . $this->order_btn( '{orders_url}', 'View Your Orders' ) . '</div>'
                . $questions,
                $cust_footer
            );
        };
        $rows[] = [ 'slug' => 'order_downloads_ready', 'receiver' => 'customer',
            'name' => 'Download links are ready', 'subject' => 'Your downloads for order {order_number} are ready',
            'body' => $downloads( 'Hi {customer_first_name} — your downloads are ready', 'Your payment has cleared and your download links are now active.' ) ];
        $rows[] = [ 'slug' => 'order_downloads_resent', 'receiver' => 'customer',
            'name' => 'Download links resent', 'subject' => 'New download links for order {order_number}',
            'body' => $downloads( 'Hi {customer_first_name} — here are your fresh download links', 'We have generated a new set of download links for your order. The previous links from earlier emails will no longer work — please use the ones below.' ) ];

        return $rows;
    }

    /**
     * The order rows exactly as the seeder wrote them BEFORE B79 (S105 → 0.2.63),
     * keyed "slug|receiver". Migration 77 compares a stored row against this to
     * tell an untouched seed (replace) from a merchant's edit (keep).
     *
     * @return array<string, string>  body_html per "slug|receiver"
     */
    public function legacy_order_seed_bodies(): array {
        $btn = function( $url, $label, $bg = '#171717' ) { return $this->btn( $url, $label, $bg ); };
        $od  = $this->order_details_block();
        $ad  = $this->address_block();

        $cust_order_body = function( $status_msg ) use ( $btn, $od, $ad ) {
            return $this->email_wrap(
                '<p style="margin:0 0 16px;">Dear {customer_name},</p>'
                . '<p style="margin:0 0 16px;">' . $status_msg . '</p>'
                . '<p style="margin:0 0 8px;font-size:13px;color:#6b7280;">Order: <strong style="color:#1c2430;">#{order_id}</strong></p>'
                . $od . $ad
                . $btn( '{order_url}', 'View Your Order' )
                . '<p style="margin:0;font-size:13px;color:#6b7280;">If you have any questions, simply reply to this email.</p>'
            );
        };
        $admin_order_body = function( $status_msg ) use ( $od ) {
            return $this->email_wrap(
                '<p style="margin:0 0 16px;">' . $status_msg . '</p>'
                . '<p style="margin:0 0 8px;font-size:13px;color:#6b7280;">Order: <strong style="color:#1c2430;">#{order_id}</strong> &mdash; Customer: {customer_name} ({customer_email})</p>'
                . $od
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Total: <strong style="color:#1c2430;">{order_total}</strong></p>'
            );
        };

        return [
            'order_placed|customer' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Dear {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Thank you for your order! We\'ve received your order and it\'s now being processed. Here\'s a summary of what you ordered:</p>'
                . '<p style="margin:0 0 8px;font-size:13px;color:#6b7280;">Order Number: <strong style="color:#1c2430;">#{order_id}</strong></p>'
                . $od . $ad
                . $btn( '{order_url}', 'View Your Order' )
                . '<p style="margin:0;font-size:13px;color:#6b7280;">We\'ll send you another email when your order ships. If you have any questions, simply reply to this email.</p>'
            ),
            'order_placed|admin' => $this->email_wrap(
                '<p style="margin:0 0 16px;">A new order has been placed on <strong>{site_name}</strong>.</p>'
                . '<p style="margin:0 0 8px;font-size:13px;color:#6b7280;">Order: <strong style="color:#1c2430;">#{order_id}</strong> &mdash; Customer: {customer_name} ({customer_email})</p>'
                . $od . $ad
                . $btn( '{order_admin_url}', 'View in Admin' )
            ),
            'order_status_paid|customer'        => $cust_order_body( 'Great news! We\'ve received your payment for the order below. Your order is now being prepared.' ),
            'order_status_complete|customer'    => $cust_order_body( 'Your order has been marked as complete. We hope you enjoy your purchase!' ),
            'order_status_open|customer'        => $cust_order_body( 'Your order is currently awaiting payment. Please complete your payment to proceed.' ),
            'order_status_failed|customer'      => $cust_order_body( 'Unfortunately, the payment for your order could not be processed. Please try again or use a different payment method.' ),
            'order_status_cancelled|customer'   => $cust_order_body( 'Your order has been cancelled. If a payment was made, a refund will be processed within 5–10 business days.' ),
            'order_status_paid|admin'           => $admin_order_body( 'Payment has been received for the following order.' ),
            'order_status_complete|admin'       => $admin_order_body( 'The following order has been marked as complete.' ),
            'order_status_open|admin'           => $admin_order_body( 'The following order status has changed to Open (awaiting payment).' ),
            'order_status_failed|admin'         => $admin_order_body( 'Payment has failed for the following order. The customer has been notified.' ),
            'order_status_cancelled|admin'      => $admin_order_body( 'The following order has been cancelled.' ),
        ];
    }

    /**
     * Migration 77 (B79, S543): bring an upgraded store's order template rows to
     * the per-status set without losing a merchant's edits.
     *
     *   1. RENAME the five rows that were named after CS-Cart statuses to their
     *      TitanCart handle (paid → processing, complete → completed, open →
     *      pending; failed / cancelled keep their slug). Skipped when the target
     *      slug already exists. The row keeps its id, status and body.
     *   2. For every order row whose body is still the OLD seed — exactly, or as
     *      wp_kses_post() left it after a pre-0.2.60 save, whitespace-normalised —
     *      write the NEW seed (name, subject, body). A customised body is left
     *      alone: the sender appends the payment-instructions / downloads blocks
     *      when the body lacks the token (TemplateMailer::send $append).
     *   3. INSERT every order row that does not exist yet.
     *
     * An empty table is left alone — the lazy seeder writes the new set whole.
     * Re-entry safe. Returns counters for the migration log.
     *
     * @return array{renamed:int, replaced:int, inserted:int, kept:int}
     */
    public function migrate_order_templates(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';
        $out   = [ 'renamed' => 0, 'replaced' => 0, 'inserted' => 0, 'kept' => 0 ];

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + a constant
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        if ( $count === 0 ) {
            return $out;
        }

        $legacy    = $this->legacy_order_seed_bodies();
        $normalise = static fn( string $html ): string => trim( (string) preg_replace( '/\s+/', ' ', $html ) );

        // 1. Renames (old slug → new slug), both receivers. Remember the old slug
        //    per new row so step 2 compares against the right legacy body.
        $renames = [ 'order_status_paid' => 'order_status_processing', 'order_status_complete' => 'order_status_completed', 'order_status_open' => 'order_status_pending' ];
        $origin  = []; // "new_slug|receiver" => "old_slug|receiver"
        foreach ( [ 'customer', 'admin' ] as $receiver ) {
            foreach ( $renames as $old => $new ) {
                $old_row = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND receiver = %s LIMIT 1", $old, $receiver ), ARRAY_A );
                if ( ! $old_row ) {
                    continue;
                }
                $new_exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND receiver = %s LIMIT 1", $new, $receiver ) );
                if ( $new_exists ) {
                    continue; // both present — the new row wins, the old one stays an orphan (hidden)
                }
                $wpdb->update( $table, [ 'slug' => $new ], [ 'id' => (int) $old_row['id'] ] );
                $origin[ $new . '|' . $receiver ] = $old . '|' . $receiver;
                $out['renamed']++;
            }
        }

        // 2 + 3. Replace untouched seeds, insert missing rows.
        foreach ( $this->order_template_seeds() as $seed ) {
            $key = $seed['slug'] . '|' . $seed['receiver'];
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, body_html FROM {$table} WHERE slug = %s AND receiver = %s LIMIT 1", $seed['slug'], $seed['receiver'] ), ARRAY_A );

            if ( ! $row ) {
                $wpdb->insert( $table, [
                    'slug'      => $seed['slug'],
                    'receiver'  => $seed['receiver'],
                    'name'      => $seed['name'],
                    'subject'   => $seed['subject'],
                    'body_html' => $seed['body'],
                    'status'    => 'active',
                ] );
                $out['inserted']++;
                continue;
            }

            $legacy_key  = $origin[ $key ] ?? $key;
            $legacy_body = $legacy[ $legacy_key ] ?? null;
            if ( $legacy_body === null ) {
                $out['kept']++; // a row this store made itself — never ours to rewrite
                continue;
            }
            $stored    = $normalise( (string) $row['body_html'] );
            $untouched = $stored === $normalise( $legacy_body )
                || $stored === $normalise( wp_kses_post( $legacy_body ) )
                || $stored === $normalise( (string) preg_replace( '/^\s*<!DOCTYPE[^>]*>/i', '', $legacy_body ) );
            if ( $untouched ) {
                $wpdb->update( $table, [ 'name' => $seed['name'], 'subject' => $seed['subject'], 'body_html' => $seed['body'] ], [ 'id' => (int) $row['id'] ] );
                $out['replaced']++;
            } else {
                $out['kept']++;
            }
        }
        // phpcs:enable

        return $out;
    }

    /* ────────────────────────────────────────────────────────────────────
     * Seed default email templates on first access
     * ──────────────────────────────────────────────────────────────────── */
    /**
     * Seed the default templates when the table has never been populated.
     * The seeder is lazy by design (Installer leaves the table empty), so a
     * sender that needs a row before anyone has opened the Templates tab
     * calls this first (Services\TemplateMailer, S527 B58). No-op otherwise.
     */
    public function ensure_default_templates(): void {
        $count = (int) $this->db->getField( "SELECT COUNT(*) FROM {$this->t('email_templates')}" );
        if ( $count === 0 ) {
            $this->seed_default_templates();
        }
    }

    /**
     * The non-order rows exactly as the seeder wrote them from S105 to 0.2.64
     * (the generic black wrapper), as the row array. Kept byte-for-byte: Migration
     * 78 compares a stored row against these to tell an untouched seed from a
     * merchant's edit (#961), and the orphan rows (no sender anywhere, hidden in
     * the tab) are still seeded from here so a fresh install matches an old one.
     *
     * @return array<int, array{slug:string, receiver:string, name:string, subject:string, body:string}>
     */
    private function legacy_default_rows(): array {
        $btn = function( $url, $label, $bg = '#171717' ) { return $this->btn( $url, $label, $bg ); };
        $od  = $this->order_details_block();

        return [
            /* ═══════════════════════════════════════════════════════════
             * CUSTOMER TEMPLATES
             * ═══════════════════════════════════════════════════════════ */
            [ 'slug' => 'order_shipped', 'receiver' => 'customer',
              'name' => 'Order Shipped',
              'subject' => 'Order #{order_id} has been shipped',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Dear {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Your order <strong>#{order_id}</strong> has been shipped! Here are the details:</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;"><strong>Tracking Number:</strong> {tracking_number}</td></tr>'
                . '<tr><td style="padding:12px 16px;border-top:1px solid #e5e7eb;font-size:13px;"><strong>Carrier:</strong> {shipping_method}</td></tr>'
                . '</table>'
                . $btn( '{tracking_url}', 'Track Your Package', '#2563eb' )
                . $od
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Delivery times may vary depending on your location and the shipping method selected.</p>'
              ),
            ],
            [ 'slug' => 'order_tracking', 'receiver' => 'customer',
              'name' => 'Order Tracking',
              'subject' => 'Tracking information for order #{order_id}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Dear {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Tracking information has been updated for your order <strong>#{order_id}</strong>.</p>'
                . '<p style="margin:0 0 8px;font-size:13px;"><strong>Tracking Number:</strong> {tracking_number}</p>'
                . $btn( '{tracking_url}', 'Track Your Package', '#2563eb' )
              ),
            ],
            [ 'slug' => 'back_in_stock', 'receiver' => 'customer',
              'name' => 'Back in Stock Notification',
              'subject' => '{product_name} is back in stock!',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Good news! <strong>{product_name}</strong> is back in stock and available for purchase. Don\'t miss out — popular items can sell out fast!</p>'
                . $btn( '{product_url}', 'Shop Now', '#2563eb' )
                . '<p style="margin:0;font-size:13px;color:#6b7280;">You received this email because you signed up for a back-in-stock notification.</p>'
              ),
            ],
            [ 'slug' => 'gift_card', 'receiver' => 'customer',
              'name' => 'Gift Card',
              'subject' => 'You received a gift card!',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Congratulations!</p>'
                . '<p style="margin:0 0 16px;">You\'ve received a <strong>{gift_card_amount}</strong> gift card for <strong>{site_name}</strong>.</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:20px 0;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;text-align:center;">'
                . '<tr><td style="padding:24px;"><p style="margin:0 0 8px;font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:1px;">Your Gift Card Code</p>'
                . '<p style="margin:0;font-size:24px;font-weight:700;letter-spacing:2px;color:#171717;">{gift_card_code}</p></td></tr></table>'
                . '<p style="margin:0 0 16px;font-size:13px;">Enter this code at checkout to apply the balance to your order.</p>'
                . $btn( '{site_url}', 'Start Shopping' )
              ),
            ],
            [ 'slug' => 'account_welcome', 'receiver' => 'customer',
              'name' => 'Account Welcome',
              'subject' => 'Welcome to {site_name}!',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Welcome to <strong>{site_name}</strong>! Your account has been created successfully. Here\'s what you can do:</p>'
                . '<ul style="margin:0 0 16px;padding-left:20px;font-size:14px;color:#374151;">'
                . '<li style="margin-bottom:8px;">Track your orders in real-time</li>'
                . '<li style="margin-bottom:8px;">Save your favorite products to your wishlist</li>'
                . '<li style="margin-bottom:8px;">Speed through checkout with saved addresses</li>'
                . '<li style="margin-bottom:8px;">Earn loyalty rewards on every purchase</li>'
                . '</ul>'
                . $btn( '{site_url}', 'Start Shopping' )
              ),
            ],
            [ 'slug' => 'account_activation', 'receiver' => 'customer',
              'name' => 'Account Activation',
              'subject' => 'Your account has been activated',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Your account at <strong>{site_name}</strong> has been activated. You can now log in and start shopping.</p>'
                . $btn( '{site_url}', 'Visit Store' )
              ),
            ],
            [ 'slug' => 'account_deactivation', 'receiver' => 'customer',
              'name' => 'Account Deactivation',
              'subject' => 'Your account has been deactivated',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Your account at <strong>{site_name}</strong> has been deactivated. If you believe this is an error, please contact our support team.</p>'
              ),
            ],
            [ 'slug' => 'password_recovery', 'receiver' => 'customer',
              'name' => 'Password Recovery',
              'subject' => 'Password reset for {site_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">We received a request to reset the password for your <strong>{site_name}</strong> account. Click the button below to set a new password:</p>'
                . $btn( '{reset_url}', 'Reset Your Password', '#2563eb' )
                . '<p style="margin:0 0 8px;font-size:13px;color:#6b7280;">This link will expire in 24 hours.</p>'
                . '<p style="margin:0;font-size:13px;color:#6b7280;">If you didn\'t request this, you can safely ignore this email. Your password will remain unchanged.</p>'
              ),
            ],
            [ 'slug' => 'group_activation', 'receiver' => 'customer',
              'name' => 'Customer Group Activation',
              'subject' => 'Your group membership has been activated',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Your membership in the <strong>{group_name}</strong> customer group at <strong>{site_name}</strong> has been activated. You may now have access to special pricing and promotions.</p>'
                . $btn( '{site_url}', 'Visit Store' )
              ),
            ],
            [ 'slug' => 'group_deactivation', 'receiver' => 'customer',
              'name' => 'Customer Group Deactivation',
              'subject' => 'Your group membership has been deactivated',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Your membership in the <strong>{group_name}</strong> customer group at <strong>{site_name}</strong> has been deactivated. If you have questions, please contact our support team.</p>'
              ),
            ],
            [ 'slug' => 'review_reply', 'receiver' => 'customer',
              'name' => 'Review Reply Notification',
              'subject' => 'New reply to your review on {site_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">Someone has replied to your review on <strong>{product_name}</strong>:</p>'
                . '<div style="margin:16px 0;padding:16px;background:#f9fafb;border-left:3px solid #2563eb;border-radius:0 6px 6px 0;font-size:14px;color:#374151;">{reply_text}</div>'
                . $btn( '{product_url}', 'View Review', '#2563eb' )
              ),
            ],
            [ 'slug' => 'promo_coupon', 'receiver' => 'customer',
              'name' => 'Promotions: Coupon',
              'subject' => 'Special offer from {site_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">We have a special offer just for you! Use the coupon code below to get <strong>{discount_amount}</strong> off your next order:</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:20px 0;background:#f9fafb;border:2px dashed #2563eb;border-radius:6px;text-align:center;">'
                . '<tr><td style="padding:20px;"><p style="margin:0;font-size:22px;font-weight:700;letter-spacing:3px;color:#2563eb;">{coupon_code}</p></td></tr></table>'
                . $btn( '{site_url}', 'Shop Now', '#2563eb' )
              ),
            ],
            [ 'slug' => 'loyalty_points', 'receiver' => 'customer',
              'name' => 'Loyalty Rewards Points',
              'subject' => 'You earned loyalty points at {site_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Hi {customer_name},</p>'
                . '<p style="margin:0 0 16px;">You\'ve earned <strong>{points_earned} loyalty points</strong> from your recent activity at <strong>{site_name}</strong>.</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;">Points Earned:</td><td style="padding:12px 16px;font-size:13px;font-weight:600;text-align:right;">+{points_earned}</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Current Balance:</td><td style="padding:12px 16px;font-size:16px;font-weight:700;text-align:right;color:#2563eb;border-top:1px solid #e5e7eb;">{points_balance}</td></tr>'
                . '</table>'
                . $btn( '{site_url}', 'Use Your Points' )
              ),
            ],

            /* ═══════════════════════════════════════════════════════════
             * ADMIN TEMPLATES
             * ═══════════════════════════════════════════════════════════ */
            [ 'slug' => 'password_recovery', 'receiver' => 'admin',
              'name' => 'Password Recovery',
              'subject' => 'Admin password reset for {site_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">A password reset has been requested for your administrator account at <strong>{site_name}</strong>.</p>'
                . '<p style="margin:0 0 16px;">Click the button below to set a new password:</p>'
                . $btn( '{reset_url}', 'Reset Password', '#2563eb' )
                . '<p style="margin:0;font-size:13px;color:#6b7280;">This link will expire in 24 hours. If you didn\'t request this, please secure your account immediately.</p>'
              ),
            ],
            [ 'slug' => 'low_stock', 'receiver' => 'admin',
              'name' => 'Product Low Stock Notification',
              'subject' => 'Low stock alert: {product_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;font-size:16px;font-weight:600;color:#d97706;">&#9888; Low Stock Alert</p>'
                . '<p style="margin:0 0 16px;">The following product is running low on stock:</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;">Product:</td><td style="padding:12px 16px;font-size:13px;font-weight:600;">{product_name}</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Product Code:</td><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">{product_code}</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Current Stock:</td><td style="padding:12px 16px;font-size:13px;font-weight:700;color:#dc2626;border-top:1px solid #e5e7eb;">{stock_amount}</td></tr>'
                . '</table>'
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Please restock this item to avoid losing sales.</p>'
              ),
            ],
            [ 'slug' => 'new_review', 'receiver' => 'admin',
              'name' => 'New Review Posted',
              'subject' => 'New product review on {site_name}',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">A new product review has been submitted on <strong>{site_name}</strong>.</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;">Product:</td><td style="padding:12px 16px;font-size:13px;font-weight:600;">{product_name}</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Rating:</td><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">{review_rating} / 5</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">By:</td><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">{reviewer_name}</td></tr>'
                . '</table>'
                . '<div style="margin:16px 0;padding:16px;background:#f9fafb;border-radius:6px;font-size:14px;color:#374151;">{review_text}</div>'
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Review this submission in your admin panel to approve or reject it.</p>'
              ),
            ],
            [ 'slug' => 'shipping_error', 'receiver' => 'admin',
              'name' => 'Shipping Request Error',
              'subject' => 'Shipping rate request error',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;font-size:16px;font-weight:600;color:#dc2626;">&#9888; Shipping Rate Error</p>'
                . '<p style="margin:0 0 16px;">An error occurred when requesting realtime shipping rates:</p>'
                . '<div style="margin:16px 0;padding:16px;background:#fef2f2;border:1px solid #fecaca;border-radius:6px;font-size:13px;font-family:monospace;color:#991b1b;">{error_message}</div>'
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Check your shipping carrier API credentials and settings.</p>'
              ),
            ],
            [ 'slug' => 'account_created', 'receiver' => 'admin',
              'name' => 'User Account Creation',
              'subject' => 'New customer account created',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">A new customer account has been created on <strong>{site_name}</strong>.</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;">Name:</td><td style="padding:12px 16px;font-size:13px;font-weight:600;">{customer_name}</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Email:</td><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">{customer_email}</td></tr>'
                . '</table>'
              ),
            ],
            [ 'slug' => 'account_activation', 'receiver' => 'admin',
              'name' => 'User Account Activation',
              'subject' => 'Customer account activated',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Customer account has been activated on <strong>{site_name}</strong>.</p>'
                . '<p style="margin:0;font-size:13px;">Customer: <strong>{customer_name}</strong> ({customer_email})</p>'
              ),
            ],
            [ 'slug' => 'account_deactivation', 'receiver' => 'admin',
              'name' => 'User Account Deactivation',
              'subject' => 'Customer account deactivated',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">Customer account has been deactivated on <strong>{site_name}</strong>.</p>'
                . '<p style="margin:0;font-size:13px;">Customer: <strong>{customer_name}</strong> ({customer_email})</p>'
              ),
            ],
            [ 'slug' => 'group_request', 'receiver' => 'admin',
              'name' => 'Customer Group Request',
              'subject' => 'Customer group membership requested',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">A customer has requested membership in a customer group.</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;">Customer:</td><td style="padding:12px 16px;font-size:13px;font-weight:600;">{customer_name} ({customer_email})</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Requested Group:</td><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">{group_name}</td></tr>'
                . '</table>'
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Review and approve this request in the Customers section of your admin panel.</p>'
              ),
            ],
            [ 'slug' => 'requires_activation', 'receiver' => 'admin',
              'name' => 'Account Requires Activation',
              'subject' => 'Customer account requires activation',
              'body' => $this->email_wrap(
                '<p style="margin:0 0 16px;">A new customer account requires manual activation on <strong>{site_name}</strong>.</p>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
                . '<tr><td style="padding:12px 16px;font-size:13px;">Name:</td><td style="padding:12px 16px;font-size:13px;font-weight:600;">{customer_name}</td></tr>'
                . '<tr><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">Email:</td><td style="padding:12px 16px;font-size:13px;border-top:1px solid #e5e7eb;">{customer_email}</td></tr>'
                . '</table>'
                . '<p style="margin:0;font-size:13px;color:#6b7280;">Go to Customers in your admin panel to activate this account.</p>'
              ),
            ],
        ];
    }

    /**
     * Slugs of the legacy rows that have NO sender anywhere (hidden in the tab,
     * the row stays). Still seeded on a fresh install so an old and a new store
     * hold the same catalogue; everything else in legacy_default_rows() moved to
     * misc_template_seeds() in B80 (branded wrapper, real tokens).
     */
    private const ORPHAN_SLUGS = [ 'password_recovery', 'group_deactivation', 'review_reply', 'promo_coupon', 'loyalty_points' ]; // F49 (S556): group_activation + group_request revived (branded seeds below)

    /**
     * Seed the whole catalogue: the order rows (B79), the rest of the mails
     * (B80) and the legacy orphan rows. Only runs on an empty table.
     */
    private function seed_default_templates(): void {
        $defaults = array_merge( $this->order_template_seeds(), $this->misc_template_seeds() );
        foreach ( $this->legacy_default_rows() as $row ) {
            if ( in_array( $row['slug'], self::ORPHAN_SLUGS, true ) ) {
                $defaults[] = $row;
            }
        }

        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';
        foreach ( $defaults as $d ) {
            $wpdb->insert( $table, [
                'slug'      => $d['slug'],
                'receiver'  => $d['receiver'],
                'name'      => $d['name'],
                'subject'   => $d['subject'],
                'body_html' => $d['body'],
                'status'    => 'active',
            ]);
        }
    }

    /**
     * The legacy bodies Migration 78 compares against, keyed "slug|receiver":
     * every legacy row that misc_template_seeds() now provides.
     *
     * @return array<string, string>
     */
    public function legacy_misc_seed_bodies(): array {
        $out = [];
        foreach ( $this->legacy_default_rows() as $row ) {
            if ( ! in_array( $row['slug'], self::ORPHAN_SLUGS, true ) ) {
                $out[ $row['slug'] . '|' . $row['receiver'] ] = $row['body'];
            }
        }
        return $out;
    }

    /** A status pill (the order status mails' look) around a token. */
    private function pill( string $label, string $token ): string {
        return '<div style="background:#F6F8FB;border-radius:10px;padding:20px 24px;margin:16px 0 24px;text-align:center;">'
            . '<div style="font-size:12px;color:#5A6270;margin-bottom:6px;">' . $label . '</div>'
            . '<div style="display:inline-block;font-size:14px;font-weight:600;padding:6px 16px;border-radius:12px;background:#E8F0FD;color:{accent_color};">' . $token . '</div>'
            . '</div>';
    }

    /** A two-column label / value table for a handful of facts. */
    private function facts_table( array $rows ): string {
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border:1px solid #E1E5EA;border-radius:8px;overflow:hidden;">';
        $i    = 0;
        foreach ( $rows as $label => $value ) {
            $top   = $i++ === 0 ? '' : 'border-top:1px solid #E1E5EA;';
            $html .= '<tr><td style="padding:10px 16px;font-size:13px;color:#5A6270;' . $top . '">' . $label . '</td>'
                . '<td style="padding:10px 16px;font-size:13px;font-weight:600;text-align:right;' . $top . '">' . $value . '</td></tr>';
        }
        return $html . '</table>';
    }

    /**
     * The non-order template seeds — B80 (S544): shipment, gift card, shipping
     * error, returns, account-updated, and the account / product / review rows
     * re-wrapped in the branded wrapper (same tokens as before, same sentences).
     * Same row shape as order_template_seeds().
     *
     * @return array<int, array{slug:string, receiver:string, name:string, subject:string, body:string}>
     */
    public function misc_template_seeds(): array {
        $cust_footer  = 'You received this email because you have an account or an order with us.';
        $admin_footer = 'Sent by {site_name} to the store administrator.';
        $questions    = $this->order_footer_note( 'Questions? Reply to this email or contact {support_email}.' );
        $ship_to      = '<div style="background:#F6F8FB;border-radius:8px;padding:16px;font-size:13px;line-height:1.7;"><strong>Shipping to:</strong><br>{shipping_address}</div>';

        $rows = [];

        /* ── Shipments (customer) ── */
        $tracking_box = '<div style="background:#F6F8FB;border-radius:10px;padding:20px 24px;margin:16px 0 24px;">'
            . '<p style="margin:0;font-size:13px;line-height:1.9;">'
            . $this->order_meta_line( 'Carrier:', '{carrier}' )
            . $this->order_meta_line( 'Tracking number:', '{tracking_number}' )
            . $this->order_meta_line( 'Shipped:', '{shipped_at}' )
            . $this->order_meta_line( 'Shipping method:', '{shipping_method}' )
            . '</p></div>';
        $shipment_body = function ( string $h1, string $lead ) use ( $tracking_box, $questions, $ship_to, $cust_footer ): string {
            return $this->order_wrap(
                $this->order_h1( $h1 )
                . $this->order_lead( $lead )
                . $tracking_box
                . '{tracking_button}'
                . '{shipment_note}'
                . $this->order_divider()
                . $this->order_h2( 'Items in this shipment' )
                . '{shipment_items}'
                . '<div style="margin:24px 0 0;">' . $this->order_btn( '{order_url}', 'View Your Order' ) . '</div>'
                . $ship_to
                . $this->order_footer_note( 'Delivery times vary by destination and shipping method. Questions? Reply to this email or contact {support_email}.' ),
                'You received this email because you placed an order with us.'
            );
        };
        $rows[] = [ 'slug' => 'order_shipped', 'receiver' => 'customer',
            'name' => 'Order Shipped', 'subject' => 'Your order {order_number} has shipped — {site_name}',
            'body' => $shipment_body( 'Your order is on its way, {customer_first_name}!', 'Order <strong>{order_number}</strong> has shipped. Here are the details:' ) ];
        $rows[] = [ 'slug' => 'order_tracking', 'receiver' => 'customer',
            'name' => 'Tracking information updated', 'subject' => 'Tracking update for order {order_number} — {site_name}',
            'body' => $shipment_body( 'Tracking update', 'The tracking information for order <strong>{order_number}</strong> has changed. Here are the new details:' ) ];

        /* ── Gift card (customer) ── */
        $rows[] = [ 'slug' => 'gift_card', 'receiver' => 'customer',
            'name'    => 'Gift Card',
            'subject' => '{gift_card_sender} sent you a {gift_card_amount} gift card from {site_name}',
            'body'    => $this->order_wrap(
                '<h1 style="margin:0 0 6px;font-size:24px;font-weight:700;color:#0E2B53;text-align:center;">&#127873; You received a {gift_card_amount} gift card!</h1>'
                . '<p style="margin:0 0 28px;color:#5A6270;font-size:14px;text-align:center;">From <strong>{gift_card_sender}</strong></p>'
                . '{gift_card_message}'
                . '<div style="background:{accent_color};border-radius:12px;padding:32px;text-align:center;margin:0 0 28px;">'
                . '<p style="margin:0 0 8px;color:#ffffff;font-size:12px;text-transform:uppercase;letter-spacing:1px;">Your gift card code</p>'
                . '<p style="margin:0;color:#ffffff;font-size:28px;font-weight:700;letter-spacing:3px;font-family:\'Courier New\',monospace;">{gift_card_code}</p>'
                . '<p style="margin:16px 0 0;color:#ffffff;font-size:18px;font-weight:700;">Value: {gift_card_amount}</p>'
                . '</div>'
                . '<p style="margin:0 0 20px;text-align:center;font-size:13px;color:#5A6270;">Enter this code at checkout to apply your gift card balance.</p>'
                . '<table role="presentation" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto 28px;"><tr>'
                . '<td style="background:{accent_color};border-radius:8px;padding:12px 28px;text-align:center;">'
                . '<a href="{shop_url}" style="color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;letter-spacing:.2px;">Start Shopping</a>'
                . '</td></tr></table>'
                . '{gift_card_expiry_note}',
                'You received this email because someone sent you a gift card from {site_name}.'
            ),
        ];

        /* ── Returns ── */
        $return_footer = 'You received this email because you requested a return on {site_name}.';
        $rows[] = [ 'slug' => 'return_requested', 'receiver' => 'customer',
            'name'    => 'Return Requested',
            'subject' => 'Return request #{return_id} received — order {order_number}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Return request received' )
                . $this->order_lead( 'Your return request <strong>#{return_id}</strong> for order <strong>{order_number}</strong> has been submitted and is awaiting review.' )
                . $this->pill( 'Return status', '{return_status}' )
                . $this->facts_table( [ 'Requested action' => '{return_action}', 'Reason' => '{return_reason}', 'Refund value' => '{refund_amount}' ] )
                . $this->order_h2( 'Items' )
                . '{return_items}'
                . '<div style="margin:24px 0 0;">{customer_comment}</div>'
                . $this->order_btn( '{return_url}', 'View Return' )
                . '<p style="margin:0;font-size:13px;color:#5A6270;">We will review your request and get back to you shortly.</p>'
                . $questions,
                $return_footer
            ),
        ];
        $rows[] = [ 'slug' => 'return_requested', 'receiver' => 'admin',
            'name'    => 'New Return Request',
            'subject' => '[{site_name}] New return request #{return_id} for order {order_number}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'New Return Request' )
                . $this->order_lead( 'A customer submitted a return request that needs your review.' )
                . $this->facts_table( [
                    'Return'           => '#{return_id}',
                    'Order'            => '{order_number}',
                    'Customer'         => '{customer_name}<br><a href="mailto:{customer_email}" style="color:{accent_color};font-weight:400;">{customer_email}</a>',
                    'Requested action' => '{return_action}',
                    'Reason'           => '{return_reason}',
                    'Refund value'     => '{refund_amount}',
                ] )
                . $this->order_btn( '{return_admin_url}', 'Review Return in Admin' )
                . $this->order_h2( 'Items' )
                . '{return_items}'
                . '<div style="margin:24px 0 0;">{customer_comment}</div>',
                $admin_footer
            ),
        ];
        $rows[] = [ 'slug' => 'return_approved', 'receiver' => 'customer',
            'name'    => 'Return Approved',
            'subject' => 'Return #{return_id} approved — order {order_number}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Your return is approved' )
                . $this->order_lead( 'Good news — your return request <strong>#{return_id}</strong> for order <strong>{order_number}</strong> has been approved.' )
                . $this->pill( 'Return status', '{return_status}' )
                . '{admin_note}'
                . $this->order_h2( 'Items approved for return' )
                . '{return_items}'
                . '<p style="margin:16px 0 24px;font-size:14px;text-align:right;"><strong>Refund value: {refund_amount}</strong></p>'
                . $this->order_h2( 'Next steps' )
                . '{next_steps}'
                . $this->order_btn( '{return_url}', 'View Return Details' )
                . $questions,
                $return_footer
            ),
        ];
        $rows[] = [ 'slug' => 'return_declined', 'receiver' => 'customer',
            'name'    => 'Return Declined',
            'subject' => 'Update on return #{return_id} — order {order_number}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Return request update' )
                . $this->order_lead( 'We have reviewed your return request <strong>#{return_id}</strong> for order <strong>{order_number}</strong>.' )
                . $this->pill( 'Return status', '{return_status}' )
                . '{admin_note}'
                . '<p style="margin:0 0 24px;font-size:13px;line-height:1.7;">Unfortunately we are unable to accept this return. If you believe this is an error or have questions, write to <a href="mailto:{support_email}" style="color:{accent_color};">{support_email}</a>.</p>'
                . $this->order_btn( '{return_url}', 'View Return Details' ),
                $return_footer
            ),
        ];
        $rows[] = [ 'slug' => 'return_completed', 'receiver' => 'customer',
            'name'    => 'Return Completed',
            'subject' => 'Return #{return_id} completed — order {order_number}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Your return is complete' )
                . $this->order_lead( 'Your return request <strong>#{return_id}</strong> for order <strong>{order_number}</strong> has been completed.' )
                . $this->pill( 'Return status', '{return_status}' )
                . '<div style="background:#F0FDF4;border:1px solid #BBF7D0;border-radius:10px;padding:20px 24px;margin:0 0 28px;text-align:center;">'
                . '<div style="font-size:12px;color:#5A6270;margin-bottom:4px;">Your {return_action}</div>'
                . '<div style="font-size:24px;font-weight:700;color:#15803D;">{refund_amount}</div>'
                . '</div>'
                . '{next_steps}'
                . '{admin_note}'
                . $this->order_btn( '{return_url}', 'View Return Details' )
                . $questions,
                $return_footer
            ),
        ];

        /* ── Shipping rate error (admin, System) ── */
        $rows[] = [ 'slug' => 'shipping_error', 'receiver' => 'admin',
            'name'    => 'Shipping Request Error',
            'subject' => '[{site_name}] Live shipping rates failed: {carrier}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Live shipping rates failed' )
                . $this->order_lead( '<strong>{carrier}</strong> rejected a rate request for the shipping method <strong>{shipping_method}</strong> at {error_time}. Shoppers saw the checkout without this carrier\'s live rates.' )
                . '<div style="margin:16px 0 24px;padding:16px;background:#FEF2F2;border:1px solid #FECACA;border-radius:8px;font-size:13px;font-family:monospace;color:#991B1B;word-break:break-word;">{error_message}</div>'
                . '<p style="margin:0 0 24px;font-size:13px;line-height:1.7;">Check the carrier\'s credentials and settings under Shipping. You get at most one of these e-mails per carrier per hour; every failure is listed under System Logs.</p>'
                . $this->order_btn( '{shipping_admin_url}', 'Open Shipping Settings' )
                . '<p style="margin:-16px 0 0;font-size:13px;"><a href="{logs_admin_url}" style="color:{accent_color};text-decoration:none;">Open System Logs &rarr;</a></p>',
                $admin_footer
            ),
        ];

        /* ── Account details updated ── */
        $rows[] = [ 'slug' => 'account_updated', 'receiver' => 'customer',
            'name'    => 'Account Details Updated',
            'subject' => 'Your {site_name} account details were updated',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Your account details were updated' )
                . $this->order_lead( 'Hi {customer_first_name}, the following details of your account were changed on {updated_at}:' )
                . '<div style="background:#F6F8FB;border-radius:10px;padding:16px 20px;margin:16px 0 24px;font-size:14px;"><strong>{changed_fields}</strong></div>'
                . '<p style="margin:0 0 24px;font-size:13px;line-height:1.7;">If you made this change, no action is needed. If you did not, change your password now and write to <a href="mailto:{support_email}" style="color:{accent_color};">{support_email}</a>.</p>'
                . $this->order_btn( '{account_url}', 'Open My Account' ),
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'account_updated', 'receiver' => 'admin',
            'name'    => 'Customer Account Updated',
            'subject' => '[{site_name}] {customer_name} updated their account details',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Customer account updated' )
                . $this->order_lead( 'A customer changed their own account details under My Account.' )
                . $this->facts_table( [
                    'Customer' => '{customer_name}',
                    'E-mail'   => '<a href="mailto:{customer_email}" style="color:{accent_color};">{customer_email}</a>',
                    'Changed'  => '{changed_fields}',
                    'When'     => '{updated_at}',
                ] )
                . $this->order_btn( '{customer_admin_url}', 'Open Customer' ),
                $admin_footer
            ),
        ];

        /* ── Re-wrapped account / product / review rows (same tokens and sentences as before) ── */
        $rows[] = [ 'slug' => 'account_welcome', 'receiver' => 'customer',
            'name'    => 'Account Welcome',
            'subject' => 'Welcome to {site_name}!',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Welcome, {customer_first_name}!' )
                . $this->order_lead( 'Your account at <strong>{site_name}</strong> has been created. Here is what you can do:' )
                . '<ul style="margin:16px 0 24px;padding-left:20px;font-size:14px;line-height:1.8;">'
                . '<li>Track your orders</li>'
                . '<li>Save your favourite products to your wishlist</li>'
                . '<li>Speed through checkout with saved addresses</li>'
                . '</ul>'
                . $this->order_btn( '{site_url}', 'Start Shopping' )
                . $questions,
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'account_activation', 'receiver' => 'customer',
            'name'    => 'Account Activation',
            'subject' => 'Your account has been activated',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Your account is active' )
                . $this->order_lead( 'Hi {customer_first_name}, your account at <strong>{site_name}</strong> has been activated. You can now sign in and start shopping.' )
                . '<div style="margin:24px 0 0;">' . $this->order_btn( '{account_url}', 'Sign In' ) . '</div>'
                . $questions,
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'account_deactivation', 'receiver' => 'customer',
            'name'    => 'Account Deactivation',
            'subject' => 'Your account has been deactivated',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Your account has been deactivated' )
                . $this->order_lead( 'Hi {customer_first_name}, your account at <strong>{site_name}</strong> has been deactivated.' )
                . '<p style="margin:16px 0 0;font-size:13px;line-height:1.7;">If you believe this is an error, write to <a href="mailto:{support_email}" style="color:{accent_color};">{support_email}</a>.</p>',
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'back_in_stock', 'receiver' => 'customer',
            'name'    => 'Back in Stock Notification',
            'subject' => '{product_name} is back in stock!',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Good news, {customer_first_name}!' )
                . $this->order_lead( '<strong>{product_name}</strong> is back in stock and available for purchase. Popular items can sell out fast.' )
                . '<div style="margin:24px 0 0;">' . $this->order_btn( '{product_url}', 'Shop Now' ) . '</div>'
                . $this->order_footer_note( 'You received this email because you asked to be told when this product is back in stock.' ),
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'low_stock', 'receiver' => 'admin',
            'name'    => 'Product Low Stock Notification',
            'subject' => 'Low stock alert: {product_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Low stock alert' )
                . $this->order_lead( 'The following product is running low on stock:' )
                . $this->facts_table( [ 'Product' => '{product_name}', 'Product Code' => '{product_code}', 'Current stock' => '<span style="color:#DC2626;">{stock_amount}</span>' ] )
                . '<p style="margin:0;font-size:13px;color:#5A6270;">Restock this item to avoid losing sales.</p>',
                $admin_footer
            ),
        ];
        // F34 (S545): several products entered the band in ONE request (a stock
        // import, a bulk edit) — one mail instead of one per product. Same event
        // and toggle as the single-product alert.
        $rows[] = [ 'slug' => 'low_stock_digest', 'receiver' => 'admin',
            'name'    => 'Low Stock Digest',
            'subject' => 'Low stock alert: {count} products on {site_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Low stock alert: {count} products' )
                . $this->order_lead( 'These products dropped to or below your low-stock threshold of <strong>{threshold}</strong> in one update &mdash; a stock import, a bulk edit or an order with several lines:' )
                . '{products_table}'
                . $this->order_btn( '{products_admin_url}', 'Open Products' )
                . '<p style="margin:0;font-size:13px;color:#5A6270;">Restock these items to avoid losing sales. When a single product runs low you receive the "Product Low Stock Notification" instead.</p>',
                $admin_footer
            ),
        ];
        $rows[] = [ 'slug' => 'new_review', 'receiver' => 'admin',
            'name'    => 'New Review Posted',
            'subject' => 'New product review on {site_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'New product review' )
                . $this->order_lead( 'A review has been submitted on <strong>{site_name}</strong>.' )
                . $this->facts_table( [ 'Product' => '{product_name}', 'Rating' => '{review_rating} / 5', 'By' => '{reviewer_name}' ] )
                . '<div style="margin:0 0 24px;padding:16px 20px;background:#F6F8FB;border-radius:8px;font-size:14px;line-height:1.7;">{review_text}</div>'
                . '<p style="margin:0;font-size:13px;color:#5A6270;">Review this submission under Products &rarr; Product Reviews to approve or reject it.</p>',
                $admin_footer
            ),
        ];
        $rows[] = [ 'slug' => 'account_created', 'receiver' => 'admin',
            'name'    => 'User Account Creation',
            'subject' => 'New customer account created',
            'body'    => $this->order_wrap(
                $this->order_h1( 'New customer account' )
                . $this->order_lead( 'A new customer account has been created on <strong>{site_name}</strong>.' )
                . $this->facts_table( [ 'Name' => '{customer_name}', 'E-mail' => '<a href="mailto:{customer_email}" style="color:{accent_color};">{customer_email}</a>' ] )
                . $this->order_btn( '{customer_admin_url}', 'Open Customer' ),
                $admin_footer
            ),
        ];
        $rows[] = [ 'slug' => 'account_activation', 'receiver' => 'admin',
            'name'    => 'User Account Activation',
            'subject' => 'Customer account activated',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Customer account activated' )
                . $this->order_lead( 'A customer account has been activated on <strong>{site_name}</strong>.' )
                . $this->facts_table( [ 'Customer' => '{customer_name}', 'E-mail' => '{customer_email}' ] ),
                $admin_footer
            ),
        ];
        $rows[] = [ 'slug' => 'account_deactivation', 'receiver' => 'admin',
            'name'    => 'User Account Deactivation',
            'subject' => 'Customer account deactivated',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Customer account deactivated' )
                . $this->order_lead( 'A customer account has been deactivated on <strong>{site_name}</strong>.' )
                . $this->facts_table( [ 'Customer' => '{customer_name}', 'E-mail' => '{customer_email}' ] ),
                $admin_footer
            ),
        ];
        /* ── Customer groups you apply for (F49, S556) ── */
        $rows[] = [ 'slug' => 'group_activation', 'receiver' => 'customer',
            'name'    => 'Customer Group Activation',
            'subject' => 'You are now in the {group_name} group',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Welcome to {group_name}' )
                . $this->order_lead( 'Hi {customer_first_name}, your membership of the <strong>{group_name}</strong> customer group at <strong>{site_name}</strong> is active. Any pricing or offers for this group apply from your next visit.' )
                . $this->order_btn( '{account_url}', 'Go to My Account' )
                . $questions,
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'group_declined', 'receiver' => 'customer',
            'name'    => 'Customer Group Application Declined',
            'subject' => 'Your application to the {group_name} group',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Application not approved' )
                . $this->order_lead( 'Hi {customer_first_name}, we were not able to approve your application to join the <strong>{group_name}</strong> customer group at <strong>{site_name}</strong> at this time.' )
                . '<p style="margin:0 0 16px;font-size:14px;line-height:1.7;">You can apply again from My Account, or reply to this e-mail if you think this is a mistake.</p>'
                . $this->order_btn( '{account_url}', 'Go to My Account' )
                . $questions,
                $cust_footer
            ),
        ];
        $rows[] = [ 'slug' => 'group_request', 'receiver' => 'admin',
            'name'    => 'Customer Group Request',
            'subject' => 'Customer group application: {group_name}',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Customer group application' )
                . $this->order_lead( 'A customer has applied to join the <strong>{group_name}</strong> customer group on <strong>{site_name}</strong>.' )
                . $this->facts_table( [ 'Customer' => '{customer_name}', 'E-mail' => '<a href="mailto:{customer_email}" style="color:{accent_color};">{customer_email}</a>', 'Group' => '{group_name}' ] )
                . $this->order_btn( '{group_admin_url}', 'Review Requests' )
                . '<p style="margin:0;font-size:13px;color:#5A6270;">Approve or decline under Customers → Customer Groups → Requests.</p>',
                $admin_footer
            ),
        ];
        $rows[] = [ 'slug' => 'requires_activation', 'receiver' => 'admin',
            'name'    => 'Account Requires Activation',
            'subject' => 'Customer account requires activation',
            'body'    => $this->order_wrap(
                $this->order_h1( 'Account awaiting activation' )
                . $this->order_lead( 'A new customer account requires manual activation on <strong>{site_name}</strong>.' )
                . $this->facts_table( [ 'Name' => '{customer_name}', 'E-mail' => '<a href="mailto:{customer_email}" style="color:{accent_color};">{customer_email}</a>' ] )
                . $this->order_btn( '{customer_admin_url}', 'Open Customer' )
                . '<p style="margin:0;font-size:13px;color:#5A6270;">Set the account to Active under Customers to let them sign in.</p>',
                $admin_footer
            ),
        ];

        /* ── Email Campaigns (customer) — B167 (S570): the built-in double opt-in mail.
         * Seeded only where the module ships; insert_missing_templates() adds it to
         * existing stores (Migration 90). ── */
        if ( class_exists( \TitanCart\Modules\Newsletters\NewslettersModule::class ) ) {
            $rows[] = [ 'slug' => 'newsletter_confirm', 'receiver' => 'customer',
                'name'    => 'Subscription confirmation',
                'subject' => 'Please confirm your subscription to {site_name}',
                'body'    => $this->order_wrap(
                    $this->order_h1( 'One more step' )
                    . $this->order_lead( 'Hi {first_name}, click the button below to confirm you want to receive our e-mails at <strong>{subscriber_email}</strong>.' )
                    . '<div style="margin:24px 0 0;">' . $this->order_btn( '{activation_url}', 'Confirm subscription' ) . '</div>'
                    . $this->order_footer_note( 'If you didn\'t sign up, ignore this e-mail — nothing is sent to you until you confirm.' ),
                    'You received this email because this address was entered on our newsletter sign-up form.'
                ),
            ];
        }

        return $rows;
    }

    /** The admin status rows' subject before B80 (Migration 78 step 3 compares against it). */
    public const LEGACY_ADMIN_STATUS_SUBJECT = 'Order {order_number} — {order_status}';

    /** The admin status rows' subject since B80 — distinct from the customer's so Gmail does not thread them. */
    public const ADMIN_STATUS_SUBJECT = '[{site_name}] Order {order_number} moved to {order_status}';

    /**
     * Migration 78 (B80, S544): bring an upgraded store's remaining template rows
     * to the 0.2.65 catalogue without losing a merchant's edits.
     *
     *   1. For every row misc_template_seeds() provides that is still the OLD seed
     *      — exactly, as wp_kses_post() left it after a pre-0.2.60 save, or without
     *      its DOCTYPE, whitespace-normalised — write the NEW seed (name, subject,
     *      body). A customised body is left alone: the senders append the blocks a
     *      body lacks (admin note, customer comment, gift-card message).
     *   2. INSERT every row that does not exist yet (the five return rows, the two
     *      account-updated rows on an upgraded store).
     *   3. The ADMIN order-status rows whose subject is still the pre-B80 one AND
     *      whose body is the untouched seed get the new, distinct subject (Gmail
     *      threaded the admin copy under the customer's mail — S543 §F.2).
     *
     * An empty table is left alone — the lazy seeder writes the new set whole.
     * Re-entry safe. Returns counters for the migration log.
     *
     * @return array{replaced:int, inserted:int, kept:int, resubjected:int}
     */
    public function migrate_misc_templates(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';
        $out   = [ 'replaced' => 0, 'inserted' => 0, 'kept' => 0, 'resubjected' => 0 ];

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + a constant
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        if ( $count === 0 ) {
            return $out;
        }

        $legacy    = $this->legacy_misc_seed_bodies();
        $normalise = static fn( string $html ): string => trim( (string) preg_replace( '/\s+/', ' ', $html ) );
        // The 0.2.64 FIRST build's seeds carried `rgba(0,0,0,0.06)` on the card
        // shadow; the third build (what shipped) uses the hex `#E1E5EA` because
        // kses drops an rgba() value on save (#958). A store whose Migration 77 ran
        // on the first build (demoxpert, Lite — S543) holds the rgba variant: still
        // an untouched seed, so it is recognised and refreshed to the hex one.
        $variant   = static fn( string $html ): string => str_replace( 'rgba(0,0,0,0.06)', '#E1E5EA', $html );
        $untouched = static function ( string $stored, string $seed ) use ( $normalise, $variant ): bool {
            $stored = $normalise( $stored );
            return $stored === $normalise( $seed )
                || $variant( $stored ) === $normalise( $seed )
                || $stored === $normalise( wp_kses_post( $seed ) )
                || $stored === $normalise( (string) preg_replace( '/^\s*<!DOCTYPE[^>]*>/i', '', $seed ) );
        };

        // 1 + 2. Replace untouched seeds, insert missing rows.
        foreach ( $this->misc_template_seeds() as $seed ) {
            $key = $seed['slug'] . '|' . $seed['receiver'];
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, body_html FROM {$table} WHERE slug = %s AND receiver = %s LIMIT 1", $seed['slug'], $seed['receiver'] ), ARRAY_A );

            if ( ! $row ) {
                $wpdb->insert( $table, [
                    'slug'      => $seed['slug'],
                    'receiver'  => $seed['receiver'],
                    'name'      => $seed['name'],
                    'subject'   => $seed['subject'],
                    'body_html' => $seed['body'],
                    'status'    => 'active',
                ] );
                $out['inserted']++;
                continue;
            }

            $legacy_body = $legacy[ $key ] ?? null;
            if ( $legacy_body !== null && $untouched( (string) $row['body_html'], $legacy_body ) ) {
                $wpdb->update( $table, [ 'name' => $seed['name'], 'subject' => $seed['subject'], 'body_html' => $seed['body'] ], [ 'id' => (int) $row['id'] ] );
                $out['replaced']++;
            } else {
                $out['kept']++;
            }
        }

        // 3. Order rows: an untouched seed in the first-build (rgba) variant is
        //    refreshed to the shipped seed body (so a later save keeps its shadow);
        //    an untouched ADMIN status row gets the new, distinct subject.
        foreach ( $this->order_template_seeds() as $seed ) {
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, subject, body_html FROM {$table} WHERE slug = %s AND receiver = %s LIMIT 1", $seed['slug'], $seed['receiver'] ), ARRAY_A );
            if ( ! $row || ! $untouched( (string) $row['body_html'], $seed['body'] ) ) {
                continue;
            }
            $update = [];
            if ( $normalise( (string) $row['body_html'] ) !== $normalise( $seed['body'] ) ) {
                $update['body_html'] = $seed['body'];
                $out['replaced']++;
            }
            if ( $seed['receiver'] === 'admin' && str_starts_with( $seed['slug'], 'order_status_' ) && (string) $row['subject'] === self::LEGACY_ADMIN_STATUS_SUBJECT ) {
                $update['subject'] = $seed['subject'];
                $out['resubjected']++;
            }
            if ( $update ) {
                $wpdb->update( $table, $update, [ 'id' => (int) $row['id'] ] );
            }
        }
        // phpcs:enable

        return $out;
    }

    /**
     * Migration 79 (0.2.66, F22 + F34): insert the template rows that are new in
     * this version and missing on the store (today: `low_stock_digest`). Nothing
     * existing is touched; an empty table is left to the lazy seeder. Re-entry safe.
     *
     * @return int Rows inserted.
     */
    public function insert_missing_templates(): int {
        global $wpdb;
        $table = $wpdb->prefix . 'tc_email_templates';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + a constant
        if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) === 0 ) {
            return 0;
        }
        $inserted = 0;
        foreach ( $this->misc_template_seeds() as $seed ) {
            $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND receiver = %s LIMIT 1", $seed['slug'], $seed['receiver'] ) );
            if ( $exists ) {
                continue;
            }
            $wpdb->insert( $table, [
                'slug'      => $seed['slug'],
                'receiver'  => $seed['receiver'],
                'name'      => $seed['name'],
                'subject'   => $seed['subject'],
                'body_html' => $seed['body'],
                'status'    => 'active',
            ] );
            $inserted++;
        }
        // phpcs:enable
        return $inserted;
    }

    /* ──────────────────────────────────────────────────────────────────────
     * B77 slice 1 (S539) — the event schema as the single source of truth for
     * defaults and layouts, and the slug → event map that makes the Templates
     * tab truthful.
     * ────────────────────────────────────────────────────────────────────── */

    /** Flattened schema: event_id => [ receivers, default per receiver, layout per receiver ]. Cached per request. */
    private static ?array $event_index = null;

    private static function event_index(): array {
        if ( self::$event_index === null ) {
            $index = [];
            foreach ( ( new self() )->event_schema() as $group ) {
                foreach ( $group['events'] ?? [] as $ev ) {
                    $receivers = (array) ( $ev['receivers'] ?? [] );
                    $defaults  = [];
                    $layouts   = [];
                    foreach ( $receivers as $r ) {
                        $d = $ev['default'] ?? 1;
                        $defaults[ $r ] = is_array( $d ) ? (int) ( $d[ $r ] ?? 1 ) : (int) $d;
                        $l = $ev['layout'] ?? 'template';
                        $layouts[ $r ]  = is_array( $l ) ? (string) ( $l[ $r ] ?? 'template' ) : (string) $l;
                    }
                    $index[ (string) $ev['id'] ] = [ 'receivers' => $receivers, 'default' => $defaults, 'layout' => $layouts, 'name' => (string) ( $ev['name'] ?? $ev['id'] ), 'from' => (string) ( $ev['from'] ?? 'orders' ) ];
                }
            }
            self::$event_index = $index;
        }
        return self::$event_index;
    }

    /**
     * The department whose address is the From of an event's mails (B80, S544):
     * 'orders' (default), 'users' (the Account / Customers groups), 'admin' (System).
     * The pseudo-event `order.status_*` and unknown events are 'orders'.
     */
    public static function event_from( string $event_id ): string {
        $ev   = self::event_index()[ $event_id ] ?? null;
        $from = (string) ( $ev['from'] ?? 'orders' );
        return in_array( $from, [ 'orders', 'users', 'admin' ], true ) ? $from : 'orders';
    }

    /** Raw-HTML token keys across every family, for the Templates tab's "Send test" (render()). */
    private static function sample_raw_keys(): array {
        $raw = \TitanCart\Modules\Orders\Mailer::RAW_TOKENS;
        if ( class_exists( '\TitanCart\Modules\Rma\RmaMailer' ) ) {
            $raw = array_merge( $raw, \TitanCart\Modules\Rma\RmaMailer::RAW_TOKENS );
        }
        if ( class_exists( '\TitanCart\Modules\GiftCards\GiftCardManager' ) ) {
            $raw = array_merge( $raw, \TitanCart\Modules\GiftCards\GiftCardManager::RAW_TOKENS );
        }
        $raw[] = 'products_table'; // F34 (S545): the low-stock digest's rows
        return array_values( array_unique( $raw ) );
    }

    /**
     * Default toggle value when no row is saved: 1 unless the schema marks the
     * event/receiver opt-in (0). Unknown events default to 1 (the pre-S539 rule).
     */
    public static function event_default( string $event_id, string $receiver ): int {
        $ev = self::event_index()[ $event_id ] ?? null;
        if ( ! $ev ) {
            return 1;
        }
        return (int) ( $ev['default'][ $receiver ] ?? 1 );
    }

    /**
     * Template slug + receiver → the event it belongs to. A slug missing here is an
     * ORPHAN (no sender anywhere) and is hidden from the Templates tab; the row stays.
     * `null` entries are explicit orphans kept for documentation.
     */
    public static function template_event( string $slug, string $receiver ): ?string {
        // B79 (S543): `order_status_<handle>` rows are keyed by the TitanCart status
        // handle, so the event follows the slug — a row for a status this store does
        // not have (the legacy paid / open / complete / declined / backordered names,
        // or a status that was deleted) resolves to no event and stays hidden. The
        // generic `order_status_changed` row serves every status without its own row.
        if ( $slug === \TitanCart\Modules\Orders\Mailer::GENERIC_STATUS_SLUG ) {
            return 'order.status_*';
        }
        if ( str_starts_with( $slug, 'order_status_' ) ) {
            $event = 'order.status_' . substr( $slug, strlen( 'order_status_' ) );
            $ev    = self::event_index()[ $event ] ?? null;
            return ( $ev && in_array( $receiver, $ev['receivers'], true ) ) ? $event : null;
        }
        $map = [
            'order_placed'             => 'order.placed',
            'order_authorized'         => 'order.placed',          // customer only (B79)
            'order_payment_review'     => 'order.placed',          // customer only (B79)
            'order_downloads_ready'    => 'order.downloads_ready', // B79
            'order_downloads_resent'   => 'order.downloads_ready', // B79
            'order_shipped'            => 'order.shipped',          // B80: a new shipment with the box ticked
            'order_tracking'           => 'order.shipped',          // B80: a changed tracking number with the box ticked
            'back_in_stock'            => 'product.back_in_stock',
            'low_stock'                => 'product.low_stock',
            'low_stock_digest'         => 'product.low_stock',      // F34 (S545): several products in one request
            'gift_card'                => 'giftcard.status_active',
            'account_welcome'          => 'account.created',
            'account_created'          => 'account.created',
            'account_activation'       => 'account.activated',
            'account_deactivation'     => 'account.deactivated',
            'account_updated'          => 'account.updated',        // B80
            'requires_activation'      => 'customer.requires_activation',
            'new_review'               => 'review.new_posted',
            'return_requested'         => 'return.requested',       // B80 (customer + admin)
            'return_approved'          => 'return.status_approved', // B80
            'return_declined'          => 'return.status_declined', // B80
            'return_completed'         => 'return.status_completed',// B80
            'shipping_error'           => 'system.shipping_error',  // B80 (Pro — the event exists only with the carrier classes)
            'password_recovery'        => null, // WordPress core sends its own
            'group_activation'         => 'account.group_approved',   // F49 (S556): revived
            'group_declined'           => 'account.group_declined',   // F49 (S556): new
            'newsletter_confirm'       => 'newsletter.confirm',       // B167 (S570): built-in double opt-in mail
            'group_deactivation'       => null,
            'group_request'            => 'customer.group_requested', // F49 (S556): revived
            'review_reply'             => null,
            'promo_coupon'             => null,
            'loyalty_points'           => null,
        ];
        $event = $map[ $slug ] ?? null;
        if ( $event === null ) {
            return null;
        }
        if ( in_array( $slug, [ 'order_authorized', 'order_payment_review' ], true ) && $receiver !== 'customer' ) {
            return null; // the authorised variants exist for the customer only
        }
        $ev = self::event_index()[ $event ] ?? null;
        if ( ! $ev || ! in_array( $receiver, $ev['receivers'], true ) ) {
            return null; // event not offered to this receiver (or module absent on this edition)
        }
        return $event;
    }

    /** Decorate a template row with event_id / event_name / layout; null when orphan. */
    private function decorate_template_row( array $row ): ?array {
        $event = self::template_event( (string) $row['slug'], (string) $row['receiver'] );
        if ( $event === null ) {
            return null;
        }
        if ( $event === 'order.status_*' ) {
            // The generic status row (B79): used by every status without a row of its own.
            $row['event_id']   = $event;
            $row['event_name'] = 'Order status changed — statuses without their own template';
            $row['layout']     = 'template';
            return $row;
        }
        $ev = self::event_index()[ $event ];
        $row['event_id']   = $event;
        $row['event_name'] = $ev['name'];
        $row['layout']     = $ev['layout'][ (string) $row['receiver'] ] ?? 'template';
        return $row;
    }

    /**
     * HTML allowed in a saved template body: everything a post may carry PLUS the
     * document wrapper the seeds use (<!DOCTYPE> survives as text; html / head /
     * meta / title / style / body). Before S539 wp_kses_post() stripped the wrapper
     * the first time a template was saved from the SPA (B77 find b).
     */
    private static function email_allowed_html(): array {
        $allowed = wp_kses_allowed_html( 'post' );
        $allowed['html']   = [ 'lang' => true, 'xmlns' => true ];
        $allowed['head']   = [];
        $allowed['meta']   = [ 'charset' => true, 'name' => true, 'content' => true, 'http-equiv' => true ];
        $allowed['title']  = [];
        $allowed['style']  = [ 'type' => true ];
        $allowed['body']   = [ 'style' => true, 'class' => true, 'bgcolor' => true ];
        $allowed['center'] = [];
        foreach ( [ 'table', 'tr', 'td', 'th', 'tbody', 'thead' ] as $t ) {
            $allowed[ $t ] = ( $allowed[ $t ] ?? [] ) + [ 'role' => true, 'cellpadding' => true, 'cellspacing' => true, 'border' => true, 'bgcolor' => true, 'valign' => true, 'align' => true, 'width' => true, 'style' => true ];
        }
        return $allowed;
    }

    /**
     * Sample token values for "Send test". The order tokens come from the same
     * sample order + builder the live order mails use (Orders\Mailer::order_tokens,
     * B79) so a test of an order template shows a real items table; the rest are
     * flat samples (mirrors the SPA's placeholder preview).
     */
    private static function sample_tokens( string $to = '' ): array {
        $mailer   = new \TitanCart\Modules\Orders\Mailer();
        $order    = $mailer->sample_order_tokens( $to )['tokens'];
        $shipment = $mailer->sample_shipment_tokens(); // B80: carrier / tracking / shipment_items / tracking_button / shipment_note
        $return   = class_exists( '\TitanCart\Modules\Rma\RmaMailer' ) ? \TitanCart\Modules\Rma\RmaMailer::sample( $to ) : [];
        $gift     = class_exists( '\TitanCart\Modules\GiftCards\GiftCardManager' ) ? \TitanCart\Modules\GiftCards\GiftCardManager::sample( $to ) : [];

        // Left wins in `+`: the shipment's tracking tokens over the order's "latest
        // shipment" ones, the order's customer tokens over the return's / gift card's.
        return $shipment + $order + $return + $gift + [
            'reset_url' => home_url( '/' ), 'product_name' => 'Wireless Headphones Pro', 'product_url' => home_url( '/shop/' ),
            'product_code' => 'WHP-001', 'stock_amount' => '3', 'group_name' => 'Wholesale',
            // product.low_stock digest (F34, S545)
            'count' => '3', 'threshold' => '5', 'products_admin_url' => admin_url( 'admin.php?page=titancart#/products' ),
            'products_table' => \TitanCart\Modules\Notifications\NotificationManager::low_stock_table_html( [
                [ 'product_id' => 101, 'name' => 'Wireless Headphones Pro', 'sku' => 'WHP-001', 'stock_quantity' => 3 ],
                [ 'product_id' => 102, 'name' => 'Riverton Shawl Cardigan', 'sku' => 'RSC-M-GRY', 'stock_quantity' => 2 ],
                [ 'product_id' => 103, 'name' => 'Test Canvas Tote', 'sku' => 'TOTE-01', 'stock_quantity' => 5 ],
            ] ),
            'review_rating' => '5', 'reviewer_name' => 'James Cooper', 'review_text' => 'Absolutely love these headphones!',
            'reply_text' => 'Thank you for your kind review!', 'discount_amount' => '15%', 'coupon_code' => 'SAVE15NOW',
            'points_earned' => '142', 'points_balance' => '1,350',
            // system.shipping_error (B80)
            'carrier' => $shipment['carrier'] ?? 'UPS', 'error_message' => 'USPS Priority Mail rate request: cURL error 28: Operation timed out after 15001 milliseconds',
            'error_time' => titancart_format_datetime( gmdate( 'Y-m-d H:i:s' ) ),
            'shipping_admin_url' => admin_url( 'admin.php?page=titancart#/shipping' ), 'logs_admin_url' => admin_url( 'admin.php?page=titancart#/logs' ),
            // account.updated (B80)
            'changed_fields' => 'E-mail address, Phone', 'updated_at' => titancart_format_datetime( gmdate( 'Y-m-d H:i:s' ) ),
            'customer_admin_url' => admin_url( 'admin.php?page=titancart#/customers' ), 'account_url' => home_url( '/my-account/' ),
            // newsletter.confirm (B167, S570)
            'activation_url' => home_url( '/' ), 'subscriber_email' => $to !== '' ? $to : 'subscriber@example.com', 'first_name' => 'Sarah', 'last_name' => 'Mitchell',
        ];
    }
}
