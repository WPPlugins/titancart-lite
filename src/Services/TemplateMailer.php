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
 * Since B79 (S543, core 0.2.64) every ORDER mail goes through here too —
 * Orders\Mailer builds the token map (order_tokens()) and names the keys
 * that carry HTML (the $raw list) so the items table and address blocks
 * arrive as markup while every plain token stays escaped.
 *
 * Since B80 (S544, core 0.2.65) the shipment, return, gift-card and
 * account-updated mails render here as well, the branded wrapper tokens
 * (site_logo / company_footer / accent_color) are in the common set so every
 * template can use the same wrapper, and the From address follows the event's
 * department (Settings → General Settings → Company → Department E-mail
 * Addresses): orders department by default, users department for the Account
 * events, site administrator for System mails. A support-department address,
 * when set, becomes the Reply-To of every customer mail.
 *
 * @package TitanCart\Services
 */

namespace TitanCart\Services;

use TitanCart\Modules\Orders\Mailer;
use TitanCart\REST\Settings\NotificationsController;

defined( 'ABSPATH' ) || exit;

class TemplateMailer {

    /**
     * Common-set token keys that are trusted HTML in every template (the wrapper
     * header and footer Orders\Mailer builds). Always substituted unescaped. [B80]
     */
    public const COMMON_RAW = [ 'site_logo', 'company_footer' ];

    /**
     * Send a templated e-mail.
     *
     * @param  string $event_id  Event id as the Settings → Notifications toggle knows it, e.g. 'product.low_stock'.
     * @param  string $slug      Template slug in tc_email_templates, e.g. 'low_stock'.
     * @param  string $receiver  'admin' | 'customer' (both tables key on it).
     * @param  string $to        Recipient address.
     * @param  array  $tokens    token => value (without braces).
     * @param  array  $raw       Token KEYS whose value is trusted HTML and is substituted unescaped
     *                           (B79, S543 — the items table, the address blocks, the payment /
     *                           downloads blocks, the wrapper's logo + footer). Every other key stays esc_html.
     * @param  array  $append    Token KEYS of blocks that must reach the mail even when the saved body
     *                           lacks the placeholder: when the body has no `{key}` and the value is not
     *                           empty, a card holding the block is inserted before </body>. Covers a body a
     *                           merchant customised before the token existed (B79 — payment instructions,
     *                           download links). Keys listed here are raw too.
     * @return bool   True when wp_mail() accepted the message; false when suppressed (toggle off,
     *                template disabled, bad address, no template) or when the transport failed.
     */
    public static function send( string $event_id, string $slug, string $receiver, string $to, array $tokens = [], array $raw = [], array $append = [] ): bool {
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
        $raw    = array_merge( $raw, $append, self::COMMON_RAW );

        $subject = self::substitute( (string) $tpl['subject'], $tokens, false );
        $body    = self::append_missing_blocks( (string) $tpl['body_html'], $tokens, $append );
        $html    = self::substitute( $body, $tokens, true, $raw );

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

        $headers = self::headers_for( $event_id, $receiver );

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
     * @param  array  $raw      Raw-HTML token keys (see send()).
     * @param  array  $append   Append-when-missing block keys (see send()).
     * @param  string $event_id When non-empty, the `titancart_template_email_tokens`
     *                          filter runs exactly as in send() — a real mail
     *                          rendered this way (the admin "Resend downloads
     *                          email") keeps every extension block. The Templates
     *                          tab "Send test" passes none: sample tokens, no
     *                          order to resolve. (B182, S573)
     * @return array{subject:string,html:string}|null  null when no such row.
     */
    public static function render( string $slug, string $receiver, array $tokens = [], array $raw = [], array $append = [], string $event_id = '' ): ?array {
        $tpl = self::load_template( $slug, $receiver === 'admin' ? 'admin' : 'customer' );
        if ( ! $tpl ) {
            return null;
        }
        $tokens = self::common_tokens() + $tokens;
        if ( $event_id !== '' ) {
            $tokens = (array) apply_filters( 'titancart_template_email_tokens', $tokens, $event_id, $receiver );
        }
        $raw    = array_merge( $raw, $append, self::COMMON_RAW );
        $body   = self::append_missing_blocks( (string) $tpl['body_html'], $tokens, $append );
        return [
            'subject' => self::substitute( (string) $tpl['subject'], $tokens, false ),
            'html'    => self::substitute( $body, $tokens, true, $raw ),
        ];
    }

    /**
     * Does a template row exist for this slug + receiver? Does NOT seed. Lets a
     * sender pick a per-status row and fall back to a generic one (B79, S543).
     */
    public static function template_exists( string $slug, string $receiver ): bool {
        $db = titancart_db();
        $id = $db->getField(
            'SELECT id FROM ' . $db->table( 'email_templates' ) . ' WHERE slug = ?s AND receiver = ?s LIMIT 1',
            $slug,
            $receiver === 'admin' ? 'admin' : 'customer'
        );
        return ! empty( $id );
    }

    /**
     * For every key in $append: when the body carries no `{key}` and the token
     * value is non-empty, insert a card holding the placeholder before </body>
     * (or at the end when the body has no </body>). Substitution then fills it.
     * Keeps a customised order-confirmation body from dropping the payment
     * instructions or the download links it never had a token for (B79, S543).
     *
     * The `extension_blocks` slot (licence keys, tickets — filled by extensions
     * through `titancart_template_email_tokens`) is the exception: a body that
     * carries `{downloads}` (else `{payment_instructions}`) gets the placeholder
     * inserted RIGHT AFTER that token, inside the branded card under the items
     * table, instead of a stray card below the footer (B182, S573). Bodies with
     * neither token fall back to the footer card like every other key.
     */
    private static function append_missing_blocks( string $body, array $tokens, array $append ): string {
        foreach ( $append as $key ) {
            $value = $tokens[ $key ] ?? '';
            if ( ! is_string( $value ) || trim( $value ) === '' || str_contains( $body, '{' . $key . '}' ) ) {
                continue;
            }
            if ( $key === 'extension_blocks' ) {
                $anchored = false;
                foreach ( [ '{downloads}', '{payment_instructions}' ] as $anchor ) {
                    $at = strpos( $body, $anchor );
                    if ( $at !== false ) {
                        $body     = substr_replace( $body, $anchor . '{extension_blocks}', $at, strlen( $anchor ) );
                        $anchored = true;
                        break;
                    }
                }
                if ( $anchored ) {
                    continue;
                }
            }
            $card = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;"><tr><td align="center" style="padding:0 16px 32px;">'
                . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 1px 4px #E1E5EA;">'
                . '<tr><td style="padding:24px 32px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#1c2430;font-size:14px;line-height:1.6;">{' . $key . '}</td></tr>'
                . '</table></td></tr></table>';
            $pos = stripos( $body, '</body>' );
            $body = $pos === false ? $body . $card : substr( $body, 0, $pos ) . $card . substr( $body, $pos );
        }
        return $body;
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

    /**
     * Tokens every template can use. Since B80 the branded wrapper's three
     * (`site_logo`, `company_footer`, `accent_color` — built by Orders\Mailer,
     * the same values the order mails get) and `support_email` are here too, so
     * a return / gift-card / account mail renders the same header and footer as
     * an order mail. A sender's own value for a key wins over the common one.
     */
    private static function common_tokens(): array {
        $site_name = (string) get_bloginfo( 'name' );
        $company   = SettingsService::get( 'company', 'company_name', '' );
        $order_dpt = self::department_address( 'orders' );

        return [
            'site_name'     => $site_name,
            'site_url'      => (string) home_url(),
            'company_name'  => $company !== '' ? $company : $site_name,
            'company_email' => $order_dpt,
            'support_email' => self::department_address( 'support' ),
        ] + Mailer::wrapper_tokens();
    }

    /**
     * A department address from Settings → General Settings → Company, with the
     * fallback every TitanCart mail has always used: the order department, then
     * the WordPress admin e-mail. `users` = account mails (CS-Cart's users
     * department), `admin` = the site-administrator address, `support` = the
     * help / support department, `newsletter` = the campaign Reply-To. [B80]
     */
    public static function department_address( string $department ): string {
        $keys = [
            'users'      => 'email_user_dept',
            'admin'      => 'email_site_admin',
            'support'    => 'email_support_dept',
            'newsletter' => 'email_newsletter_reply',
            'orders'     => 'email_order_dept',
        ];
        $key = $keys[ $department ] ?? 'email_order_dept';
        $val = trim( (string) SettingsService::get( 'company', $key, '' ) );
        if ( $val !== '' && is_email( $val ) ) {
            return $val;
        }
        $order = trim( (string) SettingsService::get( 'company', 'email_order_dept', '' ) );
        if ( $order !== '' && is_email( $order ) ) {
            return $order;
        }
        return (string) get_option( 'admin_email' );
    }

    /**
     * Mail headers for a templated send: From = the event's department (the
     * schema's `from` — `orders` unless an event says otherwise), plus a Reply-To
     * of the support department on CUSTOMER mails when one is set. The From name
     * is the company name (or the site name), as Orders\Mailer has always sent.
     *
     * EmailTransport (phpmailer_init) keeps a From a TitanCart mail set itself and
     * only replaces WordPress's own `wordpress@` default — before B80 it forced the
     * order department on every mail, which would have silently undone this.
     */
    public static function headers_for( string $event_id, string $receiver ): array {
        $site_name  = (string) get_bloginfo( 'name' );
        $company    = (string) SettingsService::get( 'company', 'company_name', '' );
        $from_name  = $company !== '' ? $company : $site_name;
        $department = class_exists( NotificationsController::class ) ? NotificationsController::event_from( $event_id ) : 'orders';
        $from_email = self::department_address( $department );

        $headers = [
            sprintf( 'From: %s <%s>', $from_name, $from_email ),
            'Content-Type: text/html; charset=UTF-8',
        ];
        if ( $receiver === 'customer' ) {
            $support = trim( (string) SettingsService::get( 'company', 'email_support_dept', '' ) );
            if ( $support !== '' && is_email( $support ) && strcasecmp( $support, $from_email ) !== 0 ) {
                $headers[] = 'Reply-To: ' . $support;
            }
        }
        return $headers;
    }

    /**
     * Replace `{token}` placeholders. Unknown tokens are left in place so a
     * merchant sees a typo in the template rather than a silent blank.
     *
     * @param array $raw  Keys substituted unescaped (trusted HTML built by the sender).
     */
    private static function substitute( string $text, array $tokens, bool $escape, array $raw = [] ): string {
        $search  = [];
        $replace = [];
        $raw     = array_fill_keys( $raw, true );
        foreach ( $tokens as $key => $value ) {
            if ( ! is_scalar( $value ) && $value !== null ) {
                continue;
            }
            $search[]  = '{' . $key . '}';
            $replace[] = ( $escape && ! isset( $raw[ $key ] ) ) ? esc_html( (string) $value ) : (string) $value;
        }

        return str_replace( $search, $replace, $text );
    }
}
