<?php
/**
 * AddressService — country / state catalog lookups for the storefront.
 *
 * Serves `titancart_get_countries()` / `titancart_get_states()` (titancart.php),
 * the checkout country selects and the Marketplace vendor profile.
 *
 * B146 (S566): the address-book half this class once carried (get_user_addresses,
 * get_address, save_address, delete_address, set_default, validate_address,
 * format_address) targeted a `tc_user_addresses` table Schema.php never created
 * and had no caller — removed. The live address book is AccountManager over
 * `tc_customer_addresses`; display formatting is `titancart_format_address()`.
 * The surviving lookups now go through titancart_db() (architecture rule: no
 * raw $wpdb in business logic). Row shape unchanged: objects with ->code / ->name.
 *
 * @package TitanCart\Services
 */

namespace TitanCart\Services;

defined( 'ABSPATH' ) || exit;

class AddressService {

    /**
     * Get all active countries.
     *
     * @return object[]  Rows with ->code, ->name (ordered by name).
     */
    public static function get_countries(): array {
        $db   = titancart_db();
        $rows = $db->getArray(
            "SELECT code, name FROM {$db->table('countries')} WHERE status = 'active' ORDER BY name ASC"
        );
        return array_map( static fn( array $r ): object => (object) $r, $rows );
    }

    /**
     * Get states/provinces for a country.
     *
     * @param  string $country_code ISO 3166-1 alpha-2
     * @return object[]  Rows with ->state_id, ->code, ->name (ordered by name).
     */
    public static function get_states( string $country_code ): array {
        $db   = titancart_db();
        $rows = $db->getArray(
            "SELECT id AS state_id, code, name FROM {$db->table('states')} WHERE country_code = ?s ORDER BY name ASC",
            strtoupper( $country_code )
        );
        return array_map( static fn( array $r ): object => (object) $r, $rows );
    }

    /**
     * True when a country exists (and is active) in tc_countries.
     */
    public static function country_exists( string $country_code ): bool {
        $db = titancart_db();
        return (bool) $db->getField(
            "SELECT code FROM {$db->table('countries')} WHERE code = ?s AND status = 'active' LIMIT 1",
            strtoupper( $country_code )
        );
    }

    /**
     * True when a country has state records in tc_states.
     */
    public static function country_has_states( string $country_code ): bool {
        $db = titancart_db();
        return (int) $db->getField(
            "SELECT COUNT(*) FROM {$db->table('states')} WHERE country_code = ?s",
            strtoupper( $country_code )
        ) > 0;
    }
}
