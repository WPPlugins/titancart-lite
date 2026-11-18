<?php
/**
 * CustomersController — Admin REST API for customer management.
 *
 * Routes:
 *   GET    /customers          List with search, pagination, filtering
 *   GET    /customers/{id}     Single customer with addresses
 *   POST   /customers          Create customer (+ optional WP user)
 *   PUT    /customers/{id}     Update customer profile
 *   DELETE /customers/{id}     Soft-delete customer
 *   GET    /customer-groups              List groups
 *   GET    /customer-groups/{id}         Single group
 *   POST   /customer-groups              Create group
 *   PUT    /customer-groups/{id}         Update group
 *   DELETE /customer-groups/{id}         Delete group
 *
 * @package TitanCart\REST
 */

namespace TitanCart\REST;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;
use TitanCart\Modules\Accounts\CustomerRepository;
use TitanCart\Modules\Accounts\UsergroupRepository;
use TitanCart\Core\LogService;

class CustomersController {

    private const NS = 'titancart/v1';

    public function register_routes(): void {

        // ── Customers ────────────────────────────────────────────────────────
        \register_rest_route( self::NS, '/customers', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_customers' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        \register_rest_route( self::NS, '/customers/(?P<id>[\d]+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_customer' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => 'PUT, PATCH',
                'callback'            => [ $this, 'update_customer' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'delete_customer' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        \register_rest_route( self::NS, '/customers', [
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_customer' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        // ── Customer Groups ──────────────────────────────────────────────────
        \register_rest_route( self::NS, '/customer-groups', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_groups' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_group' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        \register_rest_route( self::NS, '/customer-groups/(?P<id>[\d]+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_group' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => 'PUT, PATCH',
                'callback'            => [ $this, 'update_group' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'delete_group' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        // B33 / F49 (S556): membership is administered here — a Members list
        // per group, pending applications across groups.
        \register_rest_route( self::NS, '/customer-groups/requests', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_group_requests' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );
        \register_rest_route( self::NS, '/customer-groups/(?P<id>[\d]+)/members', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_group_members' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'add_group_member' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );
        \register_rest_route( self::NS, '/customer-groups/(?P<id>[\d]+)/members/(?P<customer_id>[\d]+)', [
            [
                'methods'             => 'PUT, PATCH',
                'callback'            => [ $this, 'update_group_member' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'remove_group_member' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        // ── Administrators ───────────────────────────────────────────────────
        \register_rest_route( self::NS, '/administrators', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_admins' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_admin' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );

        \register_rest_route( self::NS, '/administrators/(?P<id>[\d]+)', [
            [
                'methods'             => 'PUT, PATCH',
                'callback'            => [ $this, 'update_admin' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'delete_admin' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ],
        ] );
    }

    public function can_manage(): bool {
        return current_user_can( 'manage_options' );
    }

    /**
     * B96 (S556): the admin password paths had no length rule at all while the
     * storefront enforced Settings → Security → Minimum password length.
     * Returns the 422 to send, or null when the password is long enough.
     */
    private function password_too_short( string $password ): ?WP_REST_Response {
        $min = max( 6, \TitanCart\Services\SettingsService::int( 'security', 'min_password_length', 6 ) );
        if ( strlen( $password ) < $min ) {
            return new WP_REST_Response( [ 'error' => sprintf( 'Password must be at least %d characters.', $min ) ], 422 );
        }
        return null;
    }

    /**
     * B87 (S555): customer-group handles TitanCart looks up by name. `guest`
     * (guest pricing + excluded from sign-up), `customer` (the sign-up default,
     * F49), `wholesale` (Bulk Buys editor map) and `vendors` (Marketplace).
     * Delete is refused; rename changes only the display name.
     */
    public const PROTECTED_GROUP_HANDLES = [ 'guest', 'customer', 'wholesale', 'vendors' ];

    // ═════════════════════════════════════════════════════════════════════════
    // CUSTOMERS
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * GET /customers — paginated, searchable list.
     */
    public function list_customers( WP_REST_Request $request ): WP_REST_Response {
        $repo = new CustomerRepository();
        $result = $repo->get_list( [
            'search'   => sanitize_text_field( $request->get_param( 'search' ) ?? '' ),
            // B88 (S555): the Search card's three boxes used to be joined into one
            // phrase; Phone never matched and two boxes together matched nothing.
            'phone'    => sanitize_text_field( $request->get_param( 'phone' ) ?? '' ),
            'email'    => sanitize_text_field( $request->get_param( 'email' ) ?? '' ),
            'status'   => sanitize_key( $request->get_param( 'status' ) ?? '' ),
            'sort'     => sanitize_key( $request->get_param( 'sort' ) ?? 'created_at' ),
            'order'    => sanitize_key( $request->get_param( 'order' ) ?? 'DESC' ),
            'page'     => max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) ),
            'per_page' => min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 25 ) ) ),
        ] );

        return new WP_REST_Response( [
            'customers'   => $result['items'],
            'total'       => $result['total'],
            'total_pages' => $result['pages'],
        ] );
    }

    /**
     * GET /customers/{id} — single customer with addresses.
     */
    public function get_customer( WP_REST_Request $request ): WP_REST_Response {
        $repo     = new CustomerRepository();
        $customer = $repo->find( (int) $request->get_param( 'id' ) );

        if ( ! $customer ) {
            return new WP_REST_Response( [ 'error' => 'Customer not found' ], 404 );
        }

        $customer['addresses'] = $repo->get_addresses( (int) $customer['id'] );

        // Attach custom field definitions + per-customer values for the contact section.
        // Storefront-side surfacing is contact-only for now (S127.C-1); admin edit mirrors it.
        // Returns the visible-and-non-native rows from tc_customer_fields with each definition's
        // current value for this customer (empty string when no row exists yet in
        // tc_customer_field_values).
        $cf_mgr = new \TitanCart\Modules\Accounts\CustomerFieldsManager();
        $customer['custom_fields'] = $cf_mgr->fields_with_values( 'contact', (int) $customer['id'] );

        // Attach order history summary.
        // Joins tc_order_statuses to surface the status handle (canonical machine-readable slug
        // like "processing" / "complete" / "cancelled") under the legacy `status` field name,
        // which is what the admin SPA's CustomerEditor consumes at o.status
        // (titancart-admin.js:11834). tc_orders no longer carries a flat `status` column — it's
        // a status_id FK to tc_order_statuses; query previously selected the non-existent column
        // and silently emitted a wpdb error that corrupted the JSON response, surfacing as
        // "Failed to load customer" in the SPA.
        $db     = titancart_db();
        $orders = $db->getArray(
            "SELECT o.id, o.order_number, os.handle AS status, o.total, o.currency, o.created_at
             FROM {$db->table('orders')} o
             LEFT JOIN {$db->table('order_statuses')} os ON os.id = o.status_id
             WHERE o.customer_id = ?i AND o.deleted_at IS NULL
             ORDER BY o.created_at DESC
             LIMIT 10",
            (int) $customer['id']
        ) ?: [];
        $customer['recent_orders'] = $orders;

        // B33 (S556): every link row (active / pending / declined) with the
        // group's name; `managed` marks the rows TitanCart itself owns.
        $customer['groups'] = ( new UsergroupRepository() )->groups_for_customer( (int) $customer['id'] );

        return new WP_REST_Response( $customer );
    }

    /**
     * POST /customers — create new customer (+ optional WP user).
     */
    public function create_customer( WP_REST_Request $request ): WP_REST_Response {
        $body = $request->get_json_params();

        $email = sanitize_email( $body['email'] ?? '' );
        if ( ! is_email( $email ) ) {
            return new WP_REST_Response( [ 'error' => 'Valid email is required.' ], 400 );
        }

        $repo = new CustomerRepository();

        // Check for duplicate email
        if ( $repo->find_by_email( $email ) ) {
            return new WP_REST_Response( [ 'error' => 'A customer with this email already exists.' ], 409 );
        }

        // Date of birth (S276, #5 / KI-13). Shared validation with the storefront
        // profile editor; '' → null (no DOB), invalid → 400.
        $dob = \TitanCart\Modules\Accounts\AccountManager::sanitize_dob( $body['date_of_birth'] ?? '' );
        if ( $dob === false ) {
            return new WP_REST_Response( [ 'error' => 'Please enter a valid date of birth.' ], 400 );
        }

        $data = [
            'email'      => strtolower( $email ),
            'first_name' => sanitize_text_field( $body['first_name'] ?? '' ),
            'last_name'  => sanitize_text_field( $body['last_name'] ?? '' ),
            'phone'      => sanitize_text_field( $body['phone'] ?? '' ),
            'company'    => sanitize_text_field( $body['company'] ?? '' ), // B117 (0.2.78)
            'date_of_birth' => $dob,
            'status'     => in_array( $body['status'] ?? '', [ 'active', 'disabled', 'banned' ], true )
                ? $body['status'] : 'active',
            'language'   => sanitize_text_field( $body['language'] ?? 'en' ),
            'currency'   => sanitize_text_field( $body['currency'] ?? 'USD' ),
            'notes'      => sanitize_textarea_field( $body['notes'] ?? '' ),
            'created_at' => current_time( 'mysql' ),
        ];

        // A customer added here always gets a WordPress login (B118, 0.2.77).
        // The form has always required a password; the route did not, and a
        // password-less call made a record with no login — in no customer
        // group (guest-shaped rows never hold one), yet announced by the
        // welcome mail, the loyalty sign-up handler and the customer-created
        // webhook as if someone could sign in.
        $wp_user_id = 0;
        $password   = (string) ( $body['password'] ?? '' );
        if ( $password === '' ) {
            return new WP_REST_Response( [ 'error' => 'Password is required for new customers.' ], 422 );
        }
        if ( $password !== '' ) { // always true here; a truthiness test let the password "0" skip the login.
            if ( $too_short = $this->password_too_short( (string) $password ) ) {
                return $too_short;
            }
            if ( username_exists( $email ) || email_exists( $email ) ) {
                return new WP_REST_Response( [ 'error' => 'A WordPress user with this email already exists.' ], 409 );
            }
            $wp_user_id = wp_insert_user( [
                'user_login' => $email,
                'user_email' => $email,
                'user_pass'  => $password,
                'first_name' => $data['first_name'],
                'last_name'  => $data['last_name'],
                'role'       => 'subscriber',
            ] );
            if ( is_wp_error( $wp_user_id ) ) {
                return new WP_REST_Response( [ 'error' => $wp_user_id->get_error_message() ], 400 );
            }
            $data['wp_user_id'] = $wp_user_id;
            update_user_meta( $wp_user_id, 'tc_password_changed_at', time() );
        }

        $customer_id = $repo->create( $data );

        // Save address if provided
        $address = $body['address'] ?? null;
        if ( $address && ! empty( $address['address_1'] ) ) {
            $addr_data = [
                'customer_id' => $customer_id,
                'type'        => sanitize_key( $address['type'] ?? 'shipping' ),
                'is_default'  => 1,
                'first_name'  => sanitize_text_field( $address['first_name'] ?? $data['first_name'] ),
                'last_name'   => sanitize_text_field( $address['last_name'] ?? $data['last_name'] ),
                'company'     => sanitize_text_field( $address['company'] ?? '' ),
                'address_1'   => sanitize_text_field( $address['address_1'] ?? '' ),
                'address_2'   => sanitize_text_field( $address['address_2'] ?? '' ),
                'city'        => sanitize_text_field( $address['city'] ?? '' ),
                'state'       => sanitize_text_field( $address['state'] ?? '' ),
                'postcode'    => sanitize_text_field( $address['postcode'] ?? '' ),
                'country'     => sanitize_text_field( $address['country'] ?? '' ),
                'phone'       => sanitize_text_field( $address['phone'] ?? $data['phone'] ),
            ];
            $repo->create_address( $addr_data );
        }

        // Fire the same lifecycle action the storefront register path fires, so
        // back-office customer creation also drives webhooks (customer.created) and
        // any other registered listeners. Admin-created customers are active, so no
        // activation step. onCustomerCreated reads the tc_customers row, so the
        // payload is complete whether or not a WP user was created (wp_user_id may be 0).
        do_action( 'titancart_customer_registered', $customer_id, (int) $wp_user_id, $data, false );

        return new WP_REST_Response( [ 'id' => $customer_id ], 201 );
    }

    /**
     * PUT /customers/{id} — update customer profile.
     */
    public function update_customer( WP_REST_Request $request ): WP_REST_Response {
        $id   = (int) $request->get_param( 'id' );
        $body = $request->get_json_params();
        $repo = new CustomerRepository();

        $customer = $repo->find( $id );
        if ( ! $customer ) {
            return new WP_REST_Response( [ 'error' => 'Customer not found' ], 404 );
        }

        // B96 (S556): refuse BEFORE any field is written, so a too-short password
        // does not leave the rest of the edit half-saved.
        if ( ! empty( $body['password'] ) && ( $too_short = $this->password_too_short( (string) $body['password'] ) ) ) {
            return $too_short;
        }

        $allowed = [ 'first_name', 'last_name', 'phone', 'company', 'status', 'language', 'currency', 'notes' ]; // B117 (0.2.78): company
        $data    = [];
        $mutated = false;
        foreach ( $allowed as $key ) {
            if ( isset( $body[ $key ] ) ) {
                // B88 (S555): notes keep their line breaks (create already did).
                $data[ $key ] = $key === 'notes'
                    ? sanitize_textarea_field( $body[ $key ] )
                    : sanitize_text_field( $body[ $key ] );
            }
        }

        // Email change — check uniqueness
        if ( isset( $body['email'] ) ) {
            $new_email = sanitize_email( $body['email'] );
            if ( $new_email && $new_email !== $customer['email'] ) {
                $dup = $repo->find_by_email( $new_email );
                if ( $dup ) {
                    return new WP_REST_Response( [ 'error' => 'Email already in use.' ], 409 );
                }
                // B88 (S555): the WordPress login e-mail follows (it used to
                // diverge, so the customer kept signing in with the old address).
                // The username cannot change — WordPress does not allow it.
                $wp_uid = (int) ( $customer['wp_user_id'] ?? 0 );
                if ( $wp_uid > 0 ) {
                    $other = email_exists( $new_email );
                    if ( $other && (int) $other !== $wp_uid ) {
                        return new WP_REST_Response( [ 'error' => 'Email already in use by another WordPress user.' ], 409 );
                    }
                    $wp_res = wp_update_user( [ 'ID' => $wp_uid, 'user_email' => strtolower( $new_email ) ] );
                    if ( is_wp_error( $wp_res ) ) {
                        return new WP_REST_Response( [ 'error' => $wp_res->get_error_message() ], 400 );
                    }
                }
                $data['email'] = strtolower( $new_email );
            }
        }

        // Date of birth (S276, #5 / KI-13). Dedicated block (not the text_field
        // loop) so it gets date validation and can be cleared to NULL.
        if ( isset( $body['date_of_birth'] ) ) {
            $dob = \TitanCart\Modules\Accounts\AccountManager::sanitize_dob( $body['date_of_birth'] );
            if ( $dob === false ) {
                return new WP_REST_Response( [ 'error' => 'Please enter a valid date of birth.' ], 400 );
            }
            $data['date_of_birth'] = $dob; // string YYYY-MM-DD or null (clear)
        }

        // TODO: Tax exempt requires adding tax_exempt column to tc_customers.
        // Uncomment once schema is updated:
        // if ( isset( $body['tax_exempt'] ) ) {
        //     $data['tax_exempt'] = $body['tax_exempt'] ? 1 : 0;
        // }

        if ( ! empty( $data ) ) {
            $repo->update( $id, $data );
            $mutated = true;

            // B77 slice 1 (S539): an administrator changing the account status is
            // the "Account was activated / deactivated" event (Settings →
            // Notifications). Fired only on a real change.
            $tc_old_status = (string) ( $customer['status'] ?? '' );
            $tc_new_status = (string) ( $data['status'] ?? $tc_old_status );
            if ( isset( $data['status'] ) && $tc_new_status !== $tc_old_status ) {
                do_action( 'titancart_customer_status_changed', $id, $tc_old_status, $tc_new_status );
            }
        }

        // B33 (S556): customer groups. Body shape: groups: [ { id, status }, … ]
        // = the FULL set the editor shows ticked — a group missing from the
        // array is removed. Managed groups (Guest, the Marketplace's Vendors)
        // are skipped both ways: the editor shows them read-only and the
        // Marketplace reconciles Vendors itself.
        if ( isset( $body['groups'] ) && is_array( $body['groups'] ) ) {
            $wanted = [];
            foreach ( $body['groups'] as $g ) {
                $gid = (int) ( is_array( $g ) ? ( $g['id'] ?? 0 ) : $g );
                if ( $gid > 0 ) {
                    $st = is_array( $g ) ? (string) ( $g['status'] ?? 'active' ) : 'active';
                    $wanted[ $gid ] = in_array( $st, UsergroupRepository::LINK_STATUSES, true ) ? $st : 'active';
                }
            }
            $groups_repo = new UsergroupRepository();
            $by_id       = [];
            foreach ( $groups_repo->all() as $grp ) {
                $by_id[ (int) $grp['id'] ] = $grp;
            }
            $current = [];
            foreach ( $groups_repo->groups_for_customer( $id ) as $row ) {
                $current[ (int) $row['id'] ] = (string) $row['status'];
            }
            foreach ( $wanted as $gid => $st ) {
                $handle = (string) ( $by_id[ $gid ]['handle'] ?? '' );
                if ( ! isset( $by_id[ $gid ] ) || UsergroupRepository::is_managed( $handle ) ) {
                    continue;
                }
                if ( ( $current[ $gid ] ?? null ) !== $st ) {
                    $this->change_link( $id, $gid, $st );
                    $mutated = true;
                }
            }
            foreach ( $current as $gid => $st ) {
                $handle = (string) ( $by_id[ $gid ]['handle'] ?? '' );
                if ( isset( $wanted[ $gid ] ) || UsergroupRepository::is_managed( $handle ) ) {
                    continue;
                }
                $this->change_link( $id, $gid, null );
                $mutated = true;
            }
        }

        // Persist custom field values (contact section only — matches storefront-side surfacing).
        // Body shape: { ..., custom_fields: { "<field_id>": "<value>", ... } }
        // Empty-string values still UPSERT (admins can clear a previously-set Tax ID).
        if ( isset( $body['custom_fields'] ) && is_array( $body['custom_fields'] ) ) {
            $cf_mgr = new \TitanCart\Modules\Accounts\CustomerFieldsManager();
            $map    = [];
            foreach ( $body['custom_fields'] as $fid => $val ) {
                $fid_int = (int) $fid;
                if ( $fid_int > 0 ) {
                    $map[ $fid_int ] = is_scalar( $val ) ? (string) $val : '';
                }
            }
            if ( ! empty( $map ) ) {
                $cf_mgr->persist_section_values( $id, 'contact', $map );
                $mutated = true;
            }
        }

        // Update password if provided
        if ( ! empty( $body['password'] ) && ! empty( $customer['wp_user_id'] ) ) {
            wp_set_password( $body['password'], (int) $customer['wp_user_id'] );
            $mutated = true;
        }

        // Update address if provided
        $address = $body['address'] ?? null;
        if ( $address ) {
            $addr_fields = [ 'type', 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ];
            $addr_data   = [];
            foreach ( $addr_fields as $f ) {
                if ( isset( $address[ $f ] ) ) {
                    $addr_data[ $f ] = sanitize_text_field( $address[ $f ] );
                }
            }
            // B88 (S555): type is an ENUM — anything else used to fail the insert silently.
            if ( isset( $addr_data['type'] ) && ! in_array( $addr_data['type'], [ 'billing', 'shipping' ], true ) ) {
                $addr_data['type'] = 'shipping';
            }

            if ( ! empty( $address['id'] ) ) {
                // Update existing address
                $repo->update_address( (int) $address['id'], $id, $addr_data );
                $mutated = true;
            } elseif ( ! empty( $addr_data['address_1'] ) ) {
                // Create new address as the default of its type. B88 (S555): the
                // previous default of that type is cleared first (two defaults
                // used to coexist and checkout picked whichever came first).
                $addr_type = $addr_data['type'] ?? 'shipping';
                $db_addr   = titancart_db();
                $db_addr->query(
                    "UPDATE {$db_addr->table('customer_addresses')} SET is_default = 0 WHERE customer_id = ?i AND type = ?s",
                    $id, $addr_type
                );
                $addr_data['type']        = $addr_type;
                $addr_data['customer_id'] = $id;
                $addr_data['is_default']  = 1;
                $repo->create_address( $addr_data );
                $mutated = true;
            }
        }

        // Mirror the storefront profile-update action so admin edits also drive
        // webhooks (customer.updated) and other listeners. $data carries the core
        // fields that changed (it feeds the webhook's changed[] surfacing); fire only
        // when something actually changed so a no-op PUT stays silent.
        if ( $mutated ) {
            // B80 (S544): 'admin' = an administrator's edit; the "Account details
            // updated" mail (NotificationManager) fires only for source 'customer'.
            do_action( 'titancart_customer_profile_updated', $id, $data, 'admin' );
        }

        return new WP_REST_Response( [ 'success' => true ] );
    }

    /**
     * DELETE /customers/{id} — full account removal.
     *
     * Mirrors the storefront's AccountController::delete_account flow so the
     * admin path produces identical end state. Without this:
     *
     *   - Only tc_customers got soft-deleted; tc_customer_addresses,
     *     tc_customer_field_values, wishlists, and carts kept dangling.
     *   - The wp_users row was never removed, so wp_users.user_email kept
     *     holding the email and `wp_create_user()` would refuse to let the
     *     same email be re-registered (`email_exists()` blocks it before
     *     anything else fires).
     *
     * Self-deletion is blocked: an admin can't delete the customer record
     * tied to their own WP user via this endpoint — they'd be locked out
     * of their own dashboard mid-request.
     */
    public function delete_customer( WP_REST_Request $request ): WP_REST_Response {
        $customer_id = (int) $request->get_param( 'id' );
        if ( $customer_id <= 0 ) {
            return new WP_REST_Response( [ 'success' => false, 'error' => __( 'Invalid customer id.', 'titancart-lite' ) ], 400 );
        }

        $db       = titancart_db();
        $customer = $db->getRow(
            "SELECT id, wp_user_id FROM {$db->table('customers')} WHERE id = ?i LIMIT 1",
            $customer_id
        );
        if ( ! $customer ) {
            return new WP_REST_Response( [ 'success' => false, 'error' => __( 'Customer not found.', 'titancart-lite' ) ], 404 );
        }

        $wp_user_id = (int) ( $customer['wp_user_id'] ?? 0 );

        // Don't let an admin delete their own customer record from this
        // endpoint — they'd lock themselves out mid-request and the
        // cascade below would yank their session out from under them.
        if ( $wp_user_id > 0 && $wp_user_id === get_current_user_id() ) {
            return new WP_REST_Response(
                [ 'success' => false, 'error' => __( 'You cannot delete your own customer record.', 'titancart-lite' ) ],
                403
            );
        }

        // 1. Soft-delete + anonymize tc_customers (atomic via repo helper).
        $repo = new CustomerRepository();
        $repo->soft_delete( $customer_id );

        // B88 (S555): the Delete card promises "order history is preserved with
        // anonymized references" — only the storefront self-delete did that.
        // Same retention window as the storefront path (GDPR settings).
        if ( class_exists( \TitanCart\Extensions\GdprExtension::class ) ) {
            \TitanCart\Extensions\GdprExtension::schedule_order_pii_erasure( $customer_id );
        }

        // 2. Cascade-delete dependent rows that hold PII or stale references.
        //    Addresses + custom field values + wishlist + carts. Mirrors the
        //    storefront delete flow exactly.
        $db->query(
            "DELETE FROM {$db->table('customer_addresses')} WHERE customer_id = ?i",
            $customer_id
        );
        $db->query(
            "DELETE FROM {$db->table('customer_field_values')} WHERE customer_id = ?i",
            $customer_id
        );
        $db->query(
            "DELETE wi FROM {$db->table('wishlist_items')} wi
             INNER JOIN {$db->table('wishlists')} w ON w.id = wi.wishlist_id
             WHERE w.customer_id = ?i",
            $customer_id
        );
        $db->query(
            "DELETE FROM {$db->table('wishlists')} WHERE customer_id = ?i",
            $customer_id
        );
        $db->query(
            "DELETE ci FROM {$db->table('cart_items')} ci
             INNER JOIN {$db->table('carts')} c ON c.id = ci.cart_id
             WHERE c.customer_id = ?i",
            $customer_id
        );
        $db->query(
            "DELETE FROM {$db->table('carts')} WHERE customer_id = ?i",
            $customer_id
        );
        // B87 (S555): group memberships used to survive the customer.
        $db->query(
            "DELETE FROM {$db->table('customer_usergroups')} WHERE customer_id = ?i",
            $customer_id
        );

        // 3. Hard-delete the WordPress user so user_email frees up for re-use.
        //    Reassign any authored content to user 1 (admin). We deliberately
        //    skip this step if the wp_users row is the admin (id=1) or
        //    another administrator — wp_delete_user happily nukes admins
        //    too and that's never what we want from this endpoint.
        if ( $wp_user_id > 0 && ! user_can( $wp_user_id, 'manage_options' ) ) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user( $wp_user_id, 1 );
        }

        // B88 (S555): one signal for extensions (webhooks, Marketplace) — none fired before.
        do_action( 'titancart_customer_deleted', $customer_id, $wp_user_id );

        return new WP_REST_Response( [ 'deleted' => true ] );
    }

    // ═════════════════════════════════════════════════════════════════════════
    // CUSTOMER GROUPS
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * GET /customer-groups — list all groups.
     */
    public function list_groups( WP_REST_Request $request ): WP_REST_Response {
        $repo   = new UsergroupRepository();
        $rows   = $repo->all();
        // B87 (S555): active members per group in one pass (pending / declined
        // F49 applications are not members yet). F49 (S556): pending count too.
        $counts = $repo->counts();
        foreach ( $rows as &$row ) {
            $row = $this->decorate_group( $row, $counts );
        }
        unset( $row );

        return new WP_REST_Response( $rows );
    }

    /**
     * GET /customer-groups/{id}
     */
    public function get_group( WP_REST_Request $request ): WP_REST_Response {
        $repo = new UsergroupRepository();
        $row  = $repo->find( (int) $request->get_param( 'id' ) );

        if ( ! $row ) {
            return new WP_REST_Response( [ 'error' => 'Group not found' ], 404 );
        }

        return new WP_REST_Response( $this->decorate_group( $row, $repo->counts() ) );
    }

    /** member_count / pending_count / protected / managed on a group row. */
    private function decorate_group( array $row, array $counts ): array {
        $id = (int) $row['id'];
        $row['member_count']  = $counts[ $id ]['members'] ?? 0;
        $row['pending_count'] = $counts[ $id ]['pending'] ?? 0;
        $row['protected']     = in_array( (string) $row['handle'], self::PROTECTED_GROUP_HANDLES, true );
        $row['managed']       = UsergroupRepository::is_managed( (string) $row['handle'] );
        return $row;
    }

    /**
     * Write one link change and fire the status hook. $status null = remove.
     */
    private function change_link( int $customer_id, int $group_id, ?string $status ): void {
        $repo = new UsergroupRepository();
        $old  = $repo->link_status( $customer_id, $group_id );
        if ( $status === null ) {
            if ( $old === null ) {
                return;
            }
            $repo->remove_link( $customer_id, $group_id );
        } else {
            if ( $old === $status ) {
                return;
            }
            $repo->set_link( $customer_id, $group_id, $status );
        }
        /**
         * A customer's membership of a group changed in the admin (B33 / F49).
         *
         * @param int         $customer_id
         * @param int         $group_id
         * @param string|null $old   Previous link status, null when there was no row.
         * @param string|null $new   New link status, null when the row was removed.
         */
        do_action( 'titancart_customer_group_status_changed', $customer_id, $group_id, $old, $status );
    }

    /**
     * GET /customer-groups/requests — pending applications across every group (F49).
     */
    public function list_group_requests( WP_REST_Request $request ): WP_REST_Response {
        $repo   = new UsergroupRepository();
        $result = $repo->requests(
            max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) ),
            min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 50 ) ) )
        );
        return new WP_REST_Response( [
            'requests'    => $result['items'],
            'total'       => $result['total'],
            'total_pages' => $result['pages'],
        ] );
    }

    /**
     * GET /customer-groups/{id}/members?status=&search=&page=&per_page=
     */
    public function list_group_members( WP_REST_Request $request ): WP_REST_Response {
        $repo  = new UsergroupRepository();
        $group = $repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $group ) {
            return new WP_REST_Response( [ 'error' => 'Group not found' ], 404 );
        }
        $result = $repo->members( (int) $group['id'], [
            'status'   => sanitize_key( $request->get_param( 'status' ) ?? '' ),
            'search'   => sanitize_text_field( $request->get_param( 'search' ) ?? '' ),
            'page'     => (int) ( $request->get_param( 'page' ) ?? 1 ),
            'per_page' => (int) ( $request->get_param( 'per_page' ) ?? 50 ),
        ] );
        return new WP_REST_Response( [
            'group'       => $this->decorate_group( $group, $repo->counts() ),
            'members'     => $result['items'],
            'total'       => $result['total'],
            'total_pages' => $result['pages'],
        ] );
    }

    /**
     * POST /customer-groups/{id}/members { customer_id, status? } — add (or
     * re-status) one customer. Managed groups refuse.
     */
    public function add_group_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $repo  = new UsergroupRepository();
        $group = $repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $group ) {
            return new WP_REST_Response( [ 'error' => 'Group not found' ], 404 );
        }
        if ( UsergroupRepository::is_managed( (string) $group['handle'] ) ) {
            return new WP_Error( 'tc_managed', __( 'TitanCart manages this group itself — its members cannot be edited here.', 'titancart-lite' ), [ 'status' => 422 ] );
        }
        $body        = $request->get_json_params();
        $customer_id = (int) ( $body['customer_id'] ?? 0 );
        $status      = (string) ( $body['status'] ?? 'active' );
        if ( ! in_array( $status, UsergroupRepository::LINK_STATUSES, true ) ) {
            $status = 'active';
        }
        if ( $customer_id <= 0 || ! ( new CustomerRepository() )->find( $customer_id ) ) {
            return new WP_REST_Response( [ 'error' => 'Customer not found' ], 404 );
        }
        $this->change_link( $customer_id, (int) $group['id'], $status );
        return new WP_REST_Response( [ 'customer_id' => $customer_id, 'group_id' => (int) $group['id'], 'status' => $status ], 201 );
    }

    /**
     * PUT /customer-groups/{id}/members/{customer_id} { status } — approve /
     * decline / re-activate one link row.
     */
    public function update_group_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $repo  = new UsergroupRepository();
        $group = $repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $group ) {
            return new WP_REST_Response( [ 'error' => 'Group not found' ], 404 );
        }
        if ( UsergroupRepository::is_managed( (string) $group['handle'] ) ) {
            return new WP_Error( 'tc_managed', __( 'TitanCart manages this group itself — its members cannot be edited here.', 'titancart-lite' ), [ 'status' => 422 ] );
        }
        $customer_id = (int) $request->get_param( 'customer_id' );
        $body        = $request->get_json_params();
        $status      = (string) ( $body['status'] ?? '' );
        if ( ! in_array( $status, UsergroupRepository::LINK_STATUSES, true ) ) {
            return new WP_REST_Response( [ 'error' => 'Status must be active, pending or declined.' ], 400 );
        }
        if ( $repo->link_status( $customer_id, (int) $group['id'] ) === null ) {
            return new WP_REST_Response( [ 'error' => 'This customer holds no row in the group.' ], 404 );
        }
        $this->change_link( $customer_id, (int) $group['id'], $status );
        return new WP_REST_Response( [ 'customer_id' => $customer_id, 'group_id' => (int) $group['id'], 'status' => $status ] );
    }

    /**
     * DELETE /customer-groups/{id}/members/{customer_id}
     */
    public function remove_group_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $repo  = new UsergroupRepository();
        $group = $repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $group ) {
            return new WP_REST_Response( [ 'error' => 'Group not found' ], 404 );
        }
        if ( UsergroupRepository::is_managed( (string) $group['handle'] ) ) {
            return new WP_Error( 'tc_managed', __( 'TitanCart manages this group itself — its members cannot be edited here.', 'titancart-lite' ), [ 'status' => 422 ] );
        }
        $customer_id = (int) $request->get_param( 'customer_id' );
        $this->change_link( $customer_id, (int) $group['id'], null );
        return new WP_REST_Response( [ 'removed' => true, 'customer_id' => $customer_id, 'group_id' => (int) $group['id'] ] );
    }

    /**
     * POST /customer-groups — create.
     */
    public function create_group( WP_REST_Request $request ): WP_REST_Response {
        $body   = $request->get_json_params();
        $name   = sanitize_text_field( $body['name'] ?? '' );
        $status = in_array( $body['status'] ?? '', [ 'active', 'disabled' ], true )
            ? $body['status'] : 'active';

        if ( ! $name ) {
            return new WP_REST_Response( [ 'error' => 'Group name is required.' ], 400 );
        }

        $handle = sanitize_title( $name );
        if ( $handle === '' ) {
            return new WP_REST_Response( [ 'code' => 'tc_invalid', 'message' => 'Group name must contain letters or numbers.' ], 400 );
        }

        $db = titancart_db();
        // B87 (S555): the handle is UNIQUE; Database::insert() returns 0 on the
        // collision and the page used to get 201 {"id":0} plus an orphan
        // translation row. Refuse up front and surface it.
        $taken = $db->getField(
            "SELECT id FROM {$db->table('usergroups')} WHERE handle = ?s LIMIT 1",
            $handle
        );
        if ( $taken ) {
            return new WP_REST_Response( [ 'code' => 'tc_duplicate', 'message' => sprintf( 'A customer group named "%s" already exists.', $name ) ], 409 );
        }
        // F49 (S556): sign-up mode — open (on the registration form), apply
        // (My Account → Apply, an administrator approves) or closed.
        $signup = in_array( $body['signup'] ?? '', UsergroupRepository::SIGNUP_MODES, true ) ? $body['signup'] : 'closed';
        $db->insert( 'usergroups', [
            'handle' => $handle,
            'status' => $status,
            'signup' => $signup,
        ] );
        $group_id = (int) $db->lastInsertId();
        if ( $group_id === 0 ) {
            return new WP_REST_Response( [ 'code' => 'tc_db_error', 'message' => 'The customer group could not be saved.' ], 500 );
        }

        $db->insert( 'usergroup_translations', [
            'group_id'      => $group_id,
            'language_code' => 'en',
            'name'          => $name,
        ] );

        return new WP_REST_Response( [ 'id' => $group_id ], 201 );
    }

    /**
     * PUT /customer-groups/{id} — update.
     */
    public function update_group( WP_REST_Request $request ): WP_REST_Response {
        $id   = (int) $request->get_param( 'id' );
        $body = $request->get_json_params();
        $db   = titancart_db();

        if ( isset( $body['status'] ) ) {
            $db->update( 'usergroups', [
                'status' => in_array( $body['status'], [ 'active', 'disabled' ], true ) ? $body['status'] : 'active',
            ], [ 'id' => $id ] );
        }

        // F49 (S556): sign-up mode. Guest and the Marketplace's Vendors stay
        // closed whatever is sent — guests never hold a row, vendors are granted
        // by the Marketplace when a vendor is approved.
        if ( isset( $body['signup'] ) && in_array( $body['signup'], UsergroupRepository::SIGNUP_MODES, true ) ) {
            $handle = (string) $db->getField( "SELECT handle FROM {$db->table('usergroups')} WHERE id = ?i", $id );
            $db->update( 'usergroups', [
                'signup' => UsergroupRepository::is_managed( $handle ) ? 'closed' : $body['signup'],
            ], [ 'id' => $id ] );
        }

        if ( isset( $body['name'] ) ) {
            $name = sanitize_text_field( $body['name'] );
            $existing = $db->getField(
                "SELECT id FROM {$db->table('usergroup_translations')} WHERE group_id = ?i AND language_code = 'en'",
                $id
            );
            if ( $existing ) {
                $db->update( 'usergroup_translations', [ 'name' => $name ], [ 'group_id' => $id, 'language_code' => 'en' ] );
            } else {
                $db->insert( 'usergroup_translations', [ 'group_id' => $id, 'language_code' => 'en', 'name' => $name ] );
            }
            // B87 (S555): the handle is immutable — guest / vendors / customer /
            // wholesale are looked up by handle, so a rename only changes the name.
        }

        return new WP_REST_Response( [ 'success' => true ] );
    }

    /**
     * DELETE /customer-groups/{id}
     */
    public function delete_group( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $id  = (int) $request->get_param( 'id' );
        $db  = titancart_db();
        $row = $db->getRow(
            "SELECT g.id, g.handle, COALESCE( gt.name, g.handle ) AS name
             FROM {$db->table('usergroups')} g
             LEFT JOIN {$db->table('usergroup_translations')} gt ON gt.group_id = g.id AND gt.language_code = 'en'
             WHERE g.id = ?i LIMIT 1",
            $id
        );
        if ( ! $row ) {
            return new WP_Error( 'tc_not_found', __( 'Customer group not found.', 'titancart-lite' ), [ 'status' => 404 ] );
        }

        // B87 (S555): the seeded handles are special-cased by TitanCart (guest
        // pricing, the sign-up default, Bulk Buys, the Marketplace vendor group).
        if ( in_array( (string) $row['handle'], self::PROTECTED_GROUP_HANDLES, true ) ) {
            return new WP_Error( 'tc_forbidden', __( 'This built-in customer group is used by TitanCart itself and cannot be deleted. Rename or disable it instead.', 'titancart-lite' ), [ 'status' => 422 ] );
        }

        // Refuse while anything still points at the group — deleting used to
        // orphan memberships, Bulk Buys tiers, loyalty rates and plan links,
        // which kept paying out for a group that no longer existed.
        $in_use = [];
        // F49 (S556): only ACTIVE rows are members (the Members column counts
        // the same); pending / declined applications go with the group.
        // B101 (0.2.76): the same join the Members column uses — rows of
        // soft-deleted customers must not refuse the delete.
        $n = (int) $db->getField(
            "SELECT COUNT(*) FROM {$db->table('customer_usergroups')} cu
             INNER JOIN {$db->table('customers')} c ON c.id = cu.customer_id AND c.deleted_at IS NULL
             WHERE cu.group_id = ?i AND cu.status = 'active'",
            $id
        );
        if ( $n ) { $in_use[] = sprintf( _n( '%d member', '%d members', $n, 'titancart-lite' ), $n ); }
        $n = (int) $db->getField( "SELECT COUNT(*) FROM {$db->table('product_prices')} WHERE usergroup_id = ?i", $id );
        if ( $n ) { $in_use[] = sprintf( _n( '%d Bulk Buys price tier', '%d Bulk Buys price tiers', $n, 'titancart-lite' ), $n ); }
        $n = (int) $db->getField( "SELECT COUNT(*) FROM {$db->table('reward_point_rules')} WHERE usergroup_id = ?i", $id );
        if ( $n ) { $in_use[] = sprintf( _n( '%d Loyalty Rewards bonus rule', '%d Loyalty Rewards bonus rules', $n, 'titancart-lite' ), $n ); }
        $n = (int) $db->getField(
            "SELECT COUNT(*) FROM {$db->table('settings')} WHERE section = 'rewards' AND `key` = ?s",
            'earn_rate_group_' . $id
        );
        if ( $n ) { $in_use[] = __( 'a Loyalty Rewards earn rate', 'titancart-lite' ); }
        if ( defined( 'TCS_VERSION' ) ) {
            $n = (int) $db->getField( "SELECT COUNT(*) FROM {$db->table('subscription_plans')} WHERE usergroup_id = ?i", $id );
            if ( $n ) { $in_use[] = sprintf( _n( '%d subscription plan', '%d subscription plans', $n, 'titancart-lite' ), $n ); }
        }
        if ( $in_use ) {
            return new WP_Error( 'tc_in_use', sprintf(
                /* translators: 1: group name, 2: comma-separated list of what still uses it. */
                __( 'Cannot delete "%1$s" — still used by %2$s. Remove those first, or disable the group.', 'titancart-lite' ),
                $row['name'],
                implode( ', ', $in_use )
            ), [ 'status' => 422 ] );
        }

        $db->delete( 'customer_usergroups', [ 'group_id' => $id ] ); // F49 (S556): pending / declined rows go with the group
        $db->delete( 'usergroup_translations', [ 'group_id' => $id ] );
        $db->delete( 'usergroups', [ 'id' => $id ] );

        LogService::info( 'general', 'delete', 'Customer group deleted: ' . $row['name'] . ' (#' . $id . ')', [
            'object_type' => 'usergroup',
            'object_id'   => $id,
            'handle'      => $row['handle'],
        ] );

        return new WP_REST_Response( [ 'deleted' => true, 'id' => $id ] );
    }

    // ═════════════════════════════════════════════════════════════════════════
    // ADMINISTRATORS (WordPress users with admin/editor roles)
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * GET /administrators — list WordPress admin/editor users.
     */
    public function list_admins( WP_REST_Request $request ): WP_REST_Response {
        $search = sanitize_text_field( $request->get_param( 'search' ) ?? '' );

        $args = [
            'role__in' => [ 'administrator', 'editor' ],
            'orderby'  => 'display_name',
            'order'    => 'ASC',
            'number'   => 50,
        ];

        if ( $search ) {
            $args['search']         = '*' . $search . '*';
            $args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
        }

        $query = new \WP_User_Query( $args );
        $users = $query->get_results();

        $rows = array_map( function( $u ) {
            return [
                'id'           => $u->ID,
                'email'        => $u->user_email,
                'display_name' => $u->display_name,
                'first_name'   => get_user_meta( $u->ID, 'first_name', true ),
                'last_name'    => get_user_meta( $u->ID, 'last_name', true ),
                'role'         => implode( ', ', $u->roles ),
                'registered'   => $u->user_registered,
                'last_login'   => get_user_meta( $u->ID, 'last_login', true ) ?: '',
            ];
        }, $users ?: [] );

        return new WP_REST_Response( [
            'administrators' => $rows,
            'total'          => $query->get_total(),
        ] );
    }

    /**
     * POST /administrators — create new WP admin user.
     */
    public function create_admin( WP_REST_Request $request ): WP_REST_Response {
        $body = $request->get_json_params();

        $email    = sanitize_email( $body['email'] ?? '' );
        $password = $body['password'] ?? '';

        if ( ! is_email( $email ) ) {
            return new WP_REST_Response( [ 'error' => 'Valid email is required.' ], 400 );
        }
        if ( ! $password ) {
            return new WP_REST_Response( [ 'error' => 'Password is required.' ], 400 );
        }
        if ( $too_short = $this->password_too_short( (string) $password ) ) {
            return $too_short;
        }
        if ( email_exists( $email ) ) {
            return new WP_REST_Response( [ 'error' => 'A user with this email already exists.' ], 409 );
        }

        $role = in_array( $body['role'] ?? '', [ 'administrator', 'editor' ], true )
            ? $body['role'] : 'administrator';

        $user_id = wp_insert_user( [
            'user_login'   => $email,
            'user_email'   => $email,
            'user_pass'    => $password,
            'first_name'   => sanitize_text_field( $body['first_name'] ?? '' ),
            'last_name'    => sanitize_text_field( $body['last_name'] ?? '' ),
            'display_name' => trim( ( $body['first_name'] ?? '' ) . ' ' . ( $body['last_name'] ?? '' ) ) ?: $email,
            'role'         => $role,
        ] );

        if ( is_wp_error( $user_id ) ) {
            return new WP_REST_Response( [ 'error' => $user_id->get_error_message() ], 400 );
        }

        if ( ! empty( $body['phone'] ) ) {
            update_user_meta( $user_id, 'phone', sanitize_text_field( $body['phone'] ) );
        }

        // Stamp password age and force-change flag for security settings.
        update_user_meta( $user_id, 'tc_password_changed_at', time() );
        if ( \TitanCart\Services\SettingsService::bool( 'security', 'force_admin_password_change', false ) ) {
            update_user_meta( $user_id, 'tc_must_change_password', '1' );
        }

        return new WP_REST_Response( [ 'id' => $user_id ], 201 );
    }

    /**
     * PUT /administrators/{id} — update admin user.
     */
    public function update_admin( WP_REST_Request $request ): WP_REST_Response {
        $id   = (int) $request->get_param( 'id' );
        $body = $request->get_json_params();
        $user = get_userdata( $id );

        if ( ! $user ) {
            return new WP_REST_Response( [ 'error' => 'User not found.' ], 404 );
        }

        $update = [ 'ID' => $id ];
        if ( isset( $body['first_name'] ) )  $update['first_name'] = sanitize_text_field( $body['first_name'] );
        if ( isset( $body['last_name'] ) )   $update['last_name']  = sanitize_text_field( $body['last_name'] );
        if ( isset( $body['display_name'] ) ) $update['display_name'] = sanitize_text_field( $body['display_name'] );
        if ( ! empty( $body['password'] ) ) {
            if ( $too_short = $this->password_too_short( (string) $body['password'] ) ) {
                return $too_short;
            }
            $update['user_pass'] = $body['password'];
        }

        if ( isset( $body['email'] ) ) {
            $new_email = sanitize_email( $body['email'] );
            if ( $new_email && $new_email !== $user->user_email ) {
                if ( email_exists( $new_email ) ) {
                    return new WP_REST_Response( [ 'error' => 'Email already in use.' ], 409 );
                }
                $update['user_email'] = $new_email;
            }
        }

        $result = wp_update_user( $update );
        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response( [ 'error' => $result->get_error_message() ], 400 );
        }

        if ( isset( $body['phone'] ) ) {
            update_user_meta( $id, 'phone', sanitize_text_field( $body['phone'] ) );
        }

        // Role change
        if ( isset( $body['role'] ) && in_array( $body['role'], [ 'administrator', 'editor' ], true ) ) {
            $user->set_role( $body['role'] );
        }

        // Status — disable by setting role to subscriber (effectively removing admin access)
        if ( isset( $body['status'] ) && $body['status'] === 'disabled' && $id !== get_current_user_id() ) {
            $user->set_role( 'subscriber' );
        }

        return new WP_REST_Response( [ 'success' => true ] );
    }

    /**
     * DELETE /administrators/{id} — remove admin (demote to subscriber).
     * Cannot delete yourself.
     */
    public function delete_admin( WP_REST_Request $request ): WP_REST_Response {
        $id = (int) $request->get_param( 'id' );

        if ( $id === get_current_user_id() ) {
            return new WP_REST_Response( [ 'error' => 'You cannot delete your own account.' ], 403 );
        }

        $user = get_userdata( $id );
        if ( ! $user ) {
            return new WP_REST_Response( [ 'error' => 'User not found.' ], 404 );
        }

        // Demote to subscriber instead of hard-deleting
        $user->set_role( 'subscriber' );

        return new WP_REST_Response( [ 'deleted' => true ] );
    }
}
