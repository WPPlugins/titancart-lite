<?php
/**
 * WaitlistNotifier — e-mails a product's waiting subscribers that it is back in stock.
 *
 * F22 (S545). The body of WaitlistController::notify_subscribers() (S527, B59),
 * extracted so the Waitlist tab's "Notify All" button and the automatic send on a
 * restock (NotificationManager::on_product_back_in_stock) share one sender (#819:
 * extract, never copy). Renders the customer "Back in Stock Notification" template
 * (`back_in_stock`) through Services\TemplateMailer, which applies the Settings →
 * Notifications toggle (`product.back_in_stock|customer|email`) and the template's
 * Active/Disabled status. Oldest sign-ups first; a limit leaves the rest `waiting`
 * for the next restock or the button.
 *
 * @package TitanCart\Modules\Products
 */

namespace TitanCart\Modules\Products;

use TitanCart\Services\TemplateMailer;
use TitanCart\Services\SeoService;
use TitanCart\Services\SettingsService;
use TitanCart\Core\I18n;

defined( 'ABSPATH' ) || exit;

final class WaitlistNotifier {

    /** Setting values for `catalog_waitlist_notify_cap` (a number is also accepted). */
    public const CAP_RESTOCKED = 'restocked';
    public const CAP_ALL       = 'all';

    /** "Match the quantity restocked" never mails fewer than this many. */
    public const CAP_FLOOR = 10;

    /** Settings → General Settings → Catalog → "Notify the waitlist automatically" (default on). */
    public static function auto_notify_enabled(): bool {
        return SettingsService::bool( 'general', 'catalog_waitlist_auto_notify', true );
    }

    /**
     * How many subscribers an automatic send may mail for this restock.
     *
     * @return int|null Null = everyone waiting.
     */
    public static function auto_limit( int $restocked_qty ): ?int {
        $cap = trim( SettingsService::get( 'general', 'catalog_waitlist_notify_cap', self::CAP_RESTOCKED ) );
        if ( $cap === self::CAP_ALL ) {
            return null;
        }
        if ( ctype_digit( $cap ) && (int) $cap > 0 ) {
            return (int) $cap;
        }
        return max( self::CAP_FLOOR, $restocked_qty );
    }

    /**
     * Mail the product's waiting subscribers, oldest first.
     *
     * @param  int      $product_id
     * @param  int|null $limit  Null = everyone waiting.
     * @return array{notified:int,total:int,message:string} `message` says why nothing
     *         (or not everything) went out, for the Waitlist tab; '' when all is well.
     */
    public static function notify( int $product_id, ?int $limit = null ): array {
        $db = \titancart_db();

        $waiting = $db->getArray(
            "SELECT * FROM {$db->table( 'product_waitlist' )}
             WHERE product_id = ?i AND status = 'waiting'
             ORDER BY created_at ASC, id ASC",
            $product_id
        );
        $total = count( $waiting );

        if ( ! TemplateMailer::event_enabled( 'product.back_in_stock', 'customer' ) ) {
            return [
                'notified' => 0,
                'total'    => $total,
                'message'  => 'Nothing sent: "Product is back in stock" is switched off under Settings → Notifications.',
            ];
        }

        $tpl_status = $db->getField(
            "SELECT status FROM {$db->table( 'email_templates' )} WHERE slug = ?s AND receiver = ?s LIMIT 1",
            'back_in_stock', 'customer'
        );
        if ( $tpl_status === 'disabled' ) {
            return [
                'notified' => 0,
                'total'    => $total,
                'message'  => 'Nothing sent: the "Back in Stock Notification" template is disabled under Settings → Notifications → Templates.',
            ];
        }

        if ( $total === 0 ) {
            return [ 'notified' => 0, 'total' => 0, 'message' => '' ];
        }

        $capped = $limit !== null && $limit > 0 && $limit < $total;
        if ( $capped ) {
            $waiting = array_slice( $waiting, 0, $limit );
        }

        // Product name + link in the store's default language ('en', then "Product #id" as fallbacks).
        $lang         = class_exists( I18n::class ) ? I18n::get_default_language() : 'en';
        $product_row  = $db->getRow( "SELECT sku FROM {$db->table( 'products' )} WHERE id = ?i", $product_id );
        $product_name = (string) $db->getField(
            "SELECT name FROM {$db->table( 'product_translations' )} WHERE product_id = ?i AND language_code = ?s LIMIT 1",
            $product_id, $lang
        );
        if ( $product_name === '' && $lang !== 'en' ) {
            $product_name = (string) $db->getField(
                "SELECT name FROM {$db->table( 'product_translations' )} WHERE product_id = ?i AND language_code = ?s LIMIT 1",
                $product_id, 'en'
            );
        }
        if ( $product_name === '' ) {
            $product_name = 'Product #' . $product_id;
        }
        $product_url = SeoService::get_product_url( $product_id, $lang );

        $notified = 0;
        foreach ( $waiting as $sub ) {
            // The seed greets with {customer_first_name}; older bodies used
            // {customer_name}. Both resolve (S545 harness find: the sender passed
            // customer_name only, so the greeting printed the raw placeholder).
            $name  = trim( (string) $sub['name'] );
            $first = $name !== '' ? (string) preg_split( '/\s+/', $name )[0] : 'there';
            $sent  = TemplateMailer::send(
                'product.back_in_stock',
                'back_in_stock',
                'customer',
                (string) $sub['email'],
                [
                    'customer_name'       => $name !== '' ? $name : 'there',
                    'customer_first_name' => $first,
                    'product_name'        => $product_name,
                    'product_url'         => $product_url,
                    'product_code'        => (string) ( $product_row['sku'] ?? '' ),
                ]
            );

            if ( $sent ) {
                $db->update( 'product_waitlist', [
                    'status'      => 'notified',
                    'notified_at' => current_time( 'mysql' ),
                ], [ 'id' => $sub['id'] ] );
                $notified++;
            }
        }

        $message = '';
        if ( $capped ) {
            $message = sprintf(
                'Notified %d of %d — the rest stay on the waitlist for the next restock (Settings → General Settings → Catalog → "Back-in-stock e-mails per restock").',
                $notified, $total
            );
        }

        return [ 'notified' => $notified, 'total' => $total, 'message' => $message ];
    }
}
