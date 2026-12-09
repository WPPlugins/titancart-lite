<?php
/**
 * TitanCart — export download tickets (B107, 0.2.78).
 *
 * Until 0.2.77 every CSV export (Import / Export tab, the two Categories
 * exports, Revenue Reports) was written to uploads/titancart/exports/ and the
 * SPA downloaded the public URL: anyone holding the link could read customer
 * and order data for 24 hours with no login, and on hosts whose web server
 * serves static files itself (nginx in front of Apache) no .htaccess rule
 * could have stopped that. Now NOTHING is written to disk: the POST that used
 * to build the file issues a short-lived ticket (a transient keyed by a random
 * token, bound to the issuing user) and returns an admin-only REST URL; the
 * GET on that URL re-checks the capability + nonce, generates the CSV straight
 * to the response and streams it. The old directory stays only so the hourly
 * sweep can delete files earlier versions left there.
 *
 * @package TitanCart\Modules\ImportExport
 */

namespace TitanCart\Modules\ImportExport;

defined( 'ABSPATH' ) || exit;

final class ExportDownload {

	/** How long a download link stays valid. */
	const TTL = 15 * MINUTE_IN_SECONDS;

	const ROUTE = 'titancart/v1/export/download/';

	/**
	 * Issue a download ticket and return the result shape the SPA download
	 * sites already consume ({ url, filename, rows }).
	 *
	 * @param string   $source   'ie' (Import / Export + Categories) or 'reports' (Revenue Reports).
	 * @param string   $type     Entity / report type the generator understands.
	 * @param array    $filters  Sanitised filters, as the controller validated them.
	 * @param string[] $columns  Column keys (empty = all).
	 * @param string   $filename Suggested file name for the browser.
	 * @return array{ url: string, filename: string, rows: null, expires_in: int }
	 */
	public static function issue( string $source, string $type, array $filters, array $columns, string $filename ): array {
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::key( $token ), [
			'source'   => $source,
			'type'     => $type,
			'filters'  => $filters,
			'columns'  => array_values( $columns ),
			'filename' => sanitize_file_name( $filename ),
			'user'     => get_current_user_id(),
		], self::TTL );

		$url = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( self::ROUTE . $token ) );

		return [
			'url'        => $url,
			'filename'   => sanitize_file_name( $filename ),
			'rows'       => null, // known only once the CSV is generated, on download
			'expires_in' => self::TTL,
		];
	}

	/**
	 * Look a ticket up. Reusable until it expires (a browser may retry the GET).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function lookup( string $token ): ?array {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}
		$ticket = get_transient( self::key( $token ) );
		return is_array( $ticket ) ? $ticket : null;
	}

	/**
	 * Send the CSV download headers. Clears WordPress's output buffers first so
	 * the bytes that follow are the file and nothing else.
	 */
	public static function send_headers( string $filename ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( [ '"', "\r", "\n" ], '', sanitize_file_name( $filename ) ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * Issue a ticket for a FILE that already exists on disk (S565): the same
	 * 15-minute, user-bound, admin-only download URL as a generated export, for
	 * an archive another admin surface wrote under uploads/titancart/. Nothing
	 * is copied; the GET streams the file from where it is.
	 *
	 * @param  string $abs_path Absolute path of the file to serve.
	 * @param  string $filename Suggested file name for the browser.
	 * @return array{ url: string, filename: string, rows: null, expires_in: int }
	 */
	public static function issue_file( string $abs_path, string $filename ): array {
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::key( $token ), [
			'source'   => 'file',
			'path'     => $abs_path,
			'filename' => sanitize_file_name( $filename ),
			'user'     => get_current_user_id(),
		], self::TTL );

		$url = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( self::ROUTE . $token ) );

		return [
			'url'        => $url,
			'filename'   => sanitize_file_name( $filename ),
			'rows'       => null,
			'expires_in' => self::TTL,
		];
	}

	/**
	 * Stream the file a `source: 'file'` ticket names and exit. The path must
	 * resolve inside uploads/titancart/ or the PrivateStorage directory
	 * (0.2.94 — backups live there now) by realpath — no traversal, no
	 * symlink out; anything else is a 404, never a disclosure of why.
	 *
	 * @return \WP_REST_Response Only when the file cannot be served.
	 */
	public static function stream_file( array $ticket ) {
		$path = (string) ( $ticket['path'] ?? '' );
		$real = $path !== '' ? realpath( $path ) : false;
		$root    = realpath( trailingslashit( wp_upload_dir()['basedir'] ) . 'titancart' );
		$in_root = $real && $root && strpos( $real, trailingslashit( $root ) ) === 0;
		if ( ! $real || ! is_file( $real ) || ( ! $in_root && ! \TitanCart\Services\PrivateStorage::contains( $real ) ) ) {
			return new \WP_REST_Response( [ 'error' => 'This file is no longer available.' ], 404 );
		}

		$filename = (string) ( $ticket['filename'] ?? basename( $real ) );
		$ext      = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
		$types    = [ 'zip' => 'application/zip', 'sql' => 'application/sql', 'csv' => 'text/csv; charset=UTF-8', 'json' => 'application/json' ];
		$mime     = $types[ $ext ] ?? 'application/octet-stream';

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . (string) filesize( $real ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( [ '"', "\r", "\n" ], '', sanitize_file_name( $filename ) ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$fh = fopen( $real, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a self-owned file to the response.
		if ( $fh ) {
			while ( ! feof( $fh ) ) {
				echo fread( $fh, 1024 * 1024 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions.file_system_operations_fread -- binary file body.
				flush();
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		exit;
	}

	private static function key( string $token ): string {
		return 'tc_export_' . $token;
	}
}
