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

	private static function key( string $token ): string {
		return 'tc_export_' . $token;
	}
}
