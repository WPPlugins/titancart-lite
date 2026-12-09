<?php
namespace TitanCart\Services;

defined( 'ABSPATH' ) || exit;

/**
 * PrivateStorage — one directory for files that must never be served by URL
 * (KI-154 / KI-155, core 0.2.94).
 *
 * Until 0.2.93 every private artefact (Site Backup's SQL dumps, and in the
 * extensions PluginPress's paid ZIPs and the helpdesk's ticket attachments)
 * lived under wp-content/uploads behind an .htaccess. Apache honours that
 * file; nginx — Plesk's "serve static files directly", most managed hosts,
 * every pure-nginx stack — never reads it and serves the file to anyone who
 * knows the name. Backup names were a timestamp, so the name was guessable.
 *
 * This service resolves ONE directory, once, and remembers it in the option
 * `titancart_private_dir`:
 *
 *   1. `TITANCART_PRIVATE_DIR` — a constant in wp-config.php wins when it is
 *      set and the directory can be created and written. Hosts with a known
 *      private area (Plesk's /var/www/vhosts/<domain>/private, a cPanel
 *      home) point it there.
 *   2. Above the web root — `dirname(ABSPATH)/titancart-private/<hash>/` (one
 *      sub-folder per install, a short hash of ABSPATH) when that
 *      parent is writable AND not itself inside the document root (a
 *      WordPress installed in a sub-folder of the site has the site's own
 *      root as its parent, which is public). On Plesk the parent of
 *      httpdocs is the subscription's own home, writable by the site user.
 *   3. Inside uploads with a secret name — `uploads/titancart-private-<32
 *      random hex>/` with an index.php and an .htaccess in both Apache
 *      syntaxes. The name is the protection on nginx: it is never printed
 *      in a URL and directory listing is silenced. Weaker than 1 and 2,
 *      hence last, and the only case the reachability self-test can flag.
 *
 * The resolved path is re-validated on every call (exists + writable); a
 * path that stopped working is resolved again from the top.
 *
 * Self-test (`web_reachable()`): writes a probe file and fetches it over
 * HTTP at the URL the directory would have if it is under uploads. A 200
 * means the host serves the folder regardless of the .htaccess — the Site
 * Backup page shows a warning and names the folder to fence. Cached a day.
 * Outside uploads there is no URL to try; the answer is null (not tested)
 * and the page says where the files live instead.
 *
 * Rule 4: the only WordPress calls are wp_upload_dir(), wp_mkdir_p(),
 * wp_is_writable(), the option API, transients and wp_remote_get() for the
 * probe — all thin-layer. No hooks are registered here.
 */
class PrivateStorage {

    const OPTION        = 'titancart_private_dir';
    const PROBE_CACHE   = 'titancart_private_dir_probe';
    const PROBE_TTL     = DAY_IN_SECONDS;
    const SUBDIR_ABOVE  = 'titancart-private';
    const SUBDIR_UPLOAD = 'titancart-private-';

    /** @var string|null Resolved directory for this request (trailing slash). */
    private static ?string $dir = null;

    /**
     * Absolute path of the private directory, trailing slash, created and
     * protected. Empty string only when no candidate could be written, which
     * callers treat as "storage unavailable".
     */
    public static function dir(): string {
        if ( self::$dir !== null ) {
            return self::$dir;
        }

        $stored = (string) get_option( self::OPTION, '' );
        if ( $stored !== '' && self::usable( $stored ) ) {
            self::protect( $stored );
            self::$dir = trailingslashit( $stored );
            return self::$dir;
        }

        $resolved = self::resolve();
        if ( $resolved !== '' ) {
            update_option( self::OPTION, untrailingslashit( $resolved ), false );
            delete_transient( self::PROBE_CACHE );
        }
        self::$dir = $resolved;
        return self::$dir;
    }

    /**
     * Where the directory is: 'constant' (TITANCART_PRIVATE_DIR), 'above'
     * (outside the web root), 'uploads' (secret-named folder under uploads)
     * or 'none' (nothing writable).
     */
    public static function location(): string {
        $dir = self::dir();
        if ( $dir === '' ) {
            return 'none';
        }
        if ( defined( 'TITANCART_PRIVATE_DIR' ) && TITANCART_PRIVATE_DIR !== '' && self::same_path( $dir, (string) TITANCART_PRIVATE_DIR ) ) {
            return 'constant';
        }
        if ( self::inside( $dir, self::uploads_base() ) ) {
            return 'uploads';
        }
        return 'above';
    }

    /**
     * Whether the directory answers over HTTP. true = the host serves it (the
     * .htaccess is being ignored — fence the folder); false = a request for
     * the probe was refused; null = no URL to test (outside uploads) or the
     * probe could not be made. Cached for a day; pass $force to re-test.
     *
     * @return array{reachable: bool|null, url: string, checked_at: int}
     */
    public static function web_reachable( bool $force = false ): array {
        $dir = self::dir();
        if ( $dir === '' || ! self::inside( $dir, self::uploads_base() ) ) {
            return [ 'reachable' => null, 'url' => '', 'checked_at' => time() ];
        }

        if ( ! $force ) {
            $cached = get_transient( self::PROBE_CACHE );
            if ( is_array( $cached ) && array_key_exists( 'reachable', $cached ) ) {
                return $cached;
            }
        }

        $uploads = wp_upload_dir();
        $rel     = ltrim( str_replace( '\\', '/', substr( untrailingslashit( $dir ), strlen( untrailingslashit( (string) $uploads['basedir'] ) ) ) ), '/' );
        $probe   = 'probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
        $token   = bin2hex( random_bytes( 16 ) );
        $written = @file_put_contents( $dir . $probe, $token ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny self-owned probe file.

        $result = [ 'reachable' => null, 'url' => '', 'checked_at' => time() ];
        if ( $written !== false ) {
            $url            = trailingslashit( (string) $uploads['baseurl'] ) . ( $rel !== '' ? trailingslashit( $rel ) : '' ) . $probe;
            $result['url']  = dirname( $url ) . '/';
            $response       = wp_remote_get( $url, [ 'timeout' => 8, 'redirection' => 0, 'sslverify' => false ] );
            if ( ! is_wp_error( $response ) ) {
                $code = (int) wp_remote_retrieve_response_code( $response );
                $body = (string) wp_remote_retrieve_body( $response );
                $result['reachable'] = ( $code === 200 && strpos( $body, $token ) !== false );
            }
            @unlink( $dir . $probe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removing the probe just written.
        }

        set_transient( self::PROBE_CACHE, $result, self::PROBE_TTL );
        return $result;
    }

    /**
     * True when $path (file or directory) lies inside the private directory.
     * Used by streamers to allow the private root alongside uploads/titancart.
     */
    public static function contains( string $path ): bool {
        $dir = self::dir();
        return $dir !== '' && self::inside( $path, $dir );
    }

    // ── resolution ────────────────────────────────────────────────────────

    private static function resolve(): string {
        // 1. Constant.
        if ( defined( 'TITANCART_PRIVATE_DIR' ) && is_string( TITANCART_PRIVATE_DIR ) && TITANCART_PRIVATE_DIR !== '' ) {
            $c = untrailingslashit( (string) TITANCART_PRIVATE_DIR );
            if ( self::make( $c ) ) {
                self::protect( $c );
                return trailingslashit( $c );
            }
        }

        // 2. Above the web root. One sub-folder per install (short hash of
        //    ABSPATH): two WordPress sites under one home — Plesk's httpdocs
        //    and a nested sub-domain, say — must not share a folder.
        $parent = dirname( untrailingslashit( ABSPATH ) );
        if ( $parent !== '' && $parent !== '/' && $parent !== '.' && is_dir( $parent ) && wp_is_writable( $parent ) && ! self::under_document_root( $parent ) ) {
            $a = $parent . DIRECTORY_SEPARATOR . self::SUBDIR_ABOVE . DIRECTORY_SEPARATOR . substr( md5( untrailingslashit( ABSPATH ) ), 0, 12 );
            if ( self::make( $a ) ) {
                self::protect( dirname( $a ) );
                self::protect( $a );
                return trailingslashit( $a );
            }
        }

        // 3. Secret-named folder under uploads.
        $base = self::uploads_base();
        if ( $base !== '' ) {
            $u = untrailingslashit( $base ) . DIRECTORY_SEPARATOR . self::SUBDIR_UPLOAD . bin2hex( random_bytes( 16 ) );
            if ( self::make( $u ) ) {
                self::protect( $u );
                return trailingslashit( $u );
            }
        }

        return '';
    }

    private static function make( string $dir ): bool {
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        return is_dir( $dir ) && wp_is_writable( $dir );
    }

    private static function usable( string $dir ): bool {
        return $dir !== '' && is_dir( $dir ) && wp_is_writable( $dir );
    }

    /**
     * index.php (listing silencer) + .htaccess in both Apache syntaxes.
     * Idempotent; rewrites an .htaccess that lacks the 2.4 form (S565 lesson:
     * "Deny from all" alone is a no-op on Apache 2.4 without
     * mod_access_compat).
     */
    private static function protect( string $dir ): void {
        $dir = trailingslashit( $dir );
        if ( ! is_dir( $dir ) ) {
            return;
        }
        if ( ! file_exists( $dir . 'index.php' ) ) {
            @file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny self-owned listing silencer.
        }
        $htaccess = $dir . '.htaccess';
        if ( ! file_exists( $htaccess ) || strpos( (string) @file_get_contents( $htaccess ), 'Require' ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- self-owned tiny file.
            @file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny self-owned deny-all.
        }
    }

    private static function uploads_base(): string {
        $u = wp_upload_dir( null, false );
        return isset( $u['basedir'] ) ? untrailingslashit( (string) $u['basedir'] ) : '';
    }

    /** $dir is inside the web server's document root (as PHP reports it). */
    private static function under_document_root( string $dir ): bool {
        $root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) $_SERVER['DOCUMENT_ROOT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- path compared, never output.
        if ( $root === '' ) {
            // CLI / cron: no document root to compare against. Treat the
            // parent of ABSPATH as public unless it is clearly a Plesk /
            // cPanel-style home (its child is the web root itself).
            return ! in_array( basename( untrailingslashit( ABSPATH ) ), [ 'httpdocs', 'public_html', 'public', 'www', 'htdocs', 'web' ], true );
        }
        return self::inside( $dir, $root ) || self::same_path( $dir, $root );
    }

    private static function inside( string $path, string $root ): bool {
        $p = realpath( $path );
        $r = realpath( $root );
        if ( $p === false || $r === false ) {
            // One side does not exist yet: compare the raw, normalised paths.
            $p = rtrim( str_replace( '\\', '/', $path ), '/' );
            $r = rtrim( str_replace( '\\', '/', $root ), '/' );
        }
        return $r !== '' && strpos( trailingslashit( $p ), trailingslashit( $r ) ) === 0 && trailingslashit( $p ) !== trailingslashit( $r );
    }

    private static function same_path( string $a, string $b ): bool {
        $ra = realpath( $a );
        $rb = realpath( $b );
        if ( $ra !== false && $rb !== false ) {
            return $ra === $rb;
        }
        return untrailingslashit( str_replace( '\\', '/', $a ) ) === untrailingslashit( str_replace( '\\', '/', $b ) );
    }
}
