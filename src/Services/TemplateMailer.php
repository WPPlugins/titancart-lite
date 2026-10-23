<?php
/**
 * TitanCart Template Mailer
 *
 * Sends ONE e-mail from a row of `tc_email_templates` (the editable templates
 * under Settings → Notifications → Templates), honouring the per-event toggle
 * in `tc_notification_settings` and the template's own Active / Disabled
 * status. Until S527 (B58) nothing read either table — every transactional
 * mail rendered a PHP file and the Settings → Notifications page was
 * decorative. This is the primitive that makes it real, one event at a time.
 *
 * Contract (mirrors the admin SPA's isEnabled()):
 *   - toggle row absent  → enabled (column default is 1)
 *   - template row absent → seed the defaults, then re-read
 *   - template status 'disabled' → nothing is sent, returns false
 *   - `{token}` placeholders in subject + body are replaced from $tokens
 *     (HTML-escaped in the body, raw in the subject) plus the common set
 *     site_name / site_url / company_name / company_email.
 *
 * Sends synchronously with wp_mail() — the same transport every other
 * TitanCart e-mail uses (Mailer::send()). Pure TitanCart otherwise: ORM
 * queries only, no WordPress calls beyond the mail transport and two site reads.
 *
 * First callers: product.low_stock (B58, S527), product.back_in_stock (B59).
 *
 * @package TitanCart\Services
 */

namespace TitanCart\Services;

use TitanCart\Modules\Orders\Mailer;
use TitanCart\REST\Settings\NotificationsController;

defined( 'ABSPATH' ) || exit;

class TemplateMailer {

    /**
     * Send a templated e-mail.
     *
     * @param  string $event_id  Event id as the Settings → Notifications toggle knows it, e.g. 'product.low_stock'.
     * @param  string $slug      Template slug in tc_email_templates, e.g. 'low_stock'.
     * @param  string $receiver  'admin' | 'customer' (both tables key on it).
     * @param  string $to        Recipient address.
     * @param  array  $tokens    token => value (without braces).
     * @return bool   True when wp_mail() accepted the message; false when suppressed (toggle off,
     *                template disabled, bad address, no template) or when the transport failed.
     */
    public static function send( string $event_id, string $slug, string $receiver, string $to, array $tokens = [] ): bool {
        $receiver = $receiver === 'admin' ? 'admin' : 'customer';

        if ( ! is_email( $to ) ) {
            titancart_log( sprintf( '[TitanCart TemplateMailer] %s: invalid recipient "%s"', $event_id, $to ) );
            return false;
        }

        if ( ! self::event_enabled( $event_id, $receiver ) ) {
            return false;
        }

        $tpl = self::load_template( $slug, $receiver );
        if ( ! $tpl ) {
            titancart_log( sprintf( '[TitanCart TemplateMailer] %s: no "%s" template for receiver %s', $event_id, $slug, $receiver ) );
            return false;
        }
        if ( ( $tpl['status'] ?? 'active' ) === 'disabled' ) {
            return false;
        }

        /**
         * Filter the token map before substitution.
         *
         * @param array  $tokens
         * @param string $event_id
         * @param string $receiver
         */
        $tokens = (array) apply_filters( 'titancart_template_email_tokens', self::common_tokens() + $tokens, $event_id, $receiver );

        $subject = self::substitute( (string) $tpl['subject'], $tokens, false );
        $html    = self::substitute( (string) $tpl['body_html'], $tokens, true );

        /**
         * Filter the recipient of a templated e-mail.
         *
         * @param string $to
         * @param string $event_id
         * @param array  $tokens
         */
        $to = (string) apply_filters( 'titancart_template_email_recipient', $to, $event_id, $tokens );
        if ( ! is_email( $to ) ) {
            return false;
        }

        $mailer  = new Mailer();
        $headers = $mailer->header_lines();

        $sent = wp_mail( $to, $subject, $html, $headers );
        if ( ! $sent ) {
            titancart_log( sprintf( '[TitanCart TemplateMailer] %s: wp_mail() failed for %s — Subject: %s', $event_id, $to, $subject ) );
        }

        return (bool) $sent;
    }

    /**
     * Per-event toggle. Absent row = enabled, exactly as the SPA renders it.
     */
    public static function event_enabled( string $event_id, string $receiver ): bool {
        $db  = titancart_db();
        $val = $db->getField(
            'SELECT enabled FROM ' . $db->table( 'notification_settings' ) . '
             WHERE event_id = ?s AND receiver = ?s AND transport = ?s LIMIT 1',
            $event_id,
            $receiver,
            'email'
        );

        if ( $val === null || $val === false ) {
            // No row saved: the event schema's default decides. 1 for every event
            // that was mailing before S539; 0 for the admin receivers that are
            // NEW in 0.2.60 (opt-in, so an upgrade starts no new mail). [B77]
            return NotificationsController::event_default( $event_id, $receiver ) === 1;
        }
        return (int) $val === 1;
    }

    /**
     * The template's own Active / Disabled switch, as a kill switch for mails
     * that are still rendered from the PHP layout (layout 'builtin'). A missing
     * row means "not disabled" — the built-in mail keeps sending. [B77, S539]
     */
    public static function template_enabled( string $slug, string $receiver ): bool {
        $db     = titancart_db();
        $status = $db->getField(
            'SELECT status FROM ' . $db->table( 'email_templates' ) . ' WHERE slug = ?s AND receiver = ?s LIMIT 1',
            $slug,
            $receiver === 'admin' ? 'admin' : 'customer'
        );
        return ! ( is_string( $status ) && $status === 'disabled' );
    }

    /**
     * Gate for a mail the caller renders itself (the PHP-layout senders —
     * Orders Mailer, RmaMailer, GiftCardManager): the Settings → Notifications
     * toggle AND, when a template row exists for it, that row's status.
     *
     * @param  string      $event_id  e.g. 'order.placed'
     * @param  string      $receiver  'customer' | 'admin'
     * @param  string|null $slug      Template slug whose Disabled status also suppresses; null = toggle only.
     */
    public static function should_send( string $event_id, string $receiver, ?string $slug = null ): bool {
        if ( ! self::event_enabled( $event_id, $receiver ) ) {
            return false;
        }
        return $slug === null || self::template_enabled( $slug, $receiver );
    }

    /**
     * Render a template row with tokens — subject + body — without sending.
     * Used by the Templates tab's "Send test" so a test shows the EDITED body
     * (before S539 every test sent one of the three PHP layouts). [B77]
     *
     * @return array{subject:string,html:string}|null  null when no such row.
     */
    public static function render( string $slug, string $receiver, array $tokens = [] ): ?array {
        $tpl = self::load_template( $slug, $receiver === 'admin' ? 'admin' : 'customer' );
        if ( ! $tpl ) {
            return null;
        }
        $tokens = self::common_tokens() + $tokens;
        return [
            'subject' => self::substitute( (string) $tpl['subject'], $tokens, false ),
            'html'    => self::substitute( (string) $tpl['body_html'], $tokens, true ),
        ];
    }

    /**
     * Template row (subject, body_html, status); seeds the defaults when the
     * table has never been populated (the seeder is lazy — see Installer).
     *
     * @return array|null
     */
    private static function load_template( string $slug, string $receiver ): ?array {
        $db   = titancart_db();
        $sql  = 'SELECT subject, body_html, status FROM ' . $db->table( 'email_templates' ) . '
                 WHERE slug = ?s AND receiver = ?s LIMIT 1';
        $row  = $db->getRow( $sql, $slug, $receiver );

        if ( ! $row ) {
            ( new NotificationsController() )->ensure_default_templates();
            $row = $db->getRow( $sql, $slug, $receiver );
        }

        return $row ?: null;
    }

    private static function common_tokens(): array {
        $site_name = (string) get_bloginfo( 'name' );
        $company   = SettingsService::get( 'company', 'company_name', '' );
        $order_dpt = SettingsService::get( 'company', 'email_order_dept', '' );

        return [
            'site_name'     => $site_name,
            'site_url'      => (string) home_url(),
            'company_name'  => $company !== '' ? $company : $site_name,
            'company_email' => ( $order_dpt !== '' && is_email( $order_dpt ) ) ? $order_dpt : (string) get_option( 'admin_email' ),
        ];
    }

    /**
     * Replace `{token}` placeholders. Unknown tokens are left in place so a
     * merchant sees a typo in the template rather than a silent blank.
     */
    private static function substitute( string $text, array $tokens, bool $escape ): string {
        $search  = [];
        $replace = [];
        foreach ( $tokens as $key => $value ) {
            if ( ! is_scalar( $value ) && $value !== null ) {
                continue;
            }
            $search[]  = '{' . $key . '}';
            $replace[] = $escape ? esc_html( (string) $value ) : (string) $value;
        }

        return str_replace( $search, $replace, $text );
    }
}
