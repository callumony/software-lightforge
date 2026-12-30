<?php
/**
 * Export of the audit log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the log as a CSV file.
 */
final class Csv {

	/** Entries read from the database at a time. */
	private const BATCH = 200;

	/**
	 * Sends the file. Runs on admin-post.php.
	 *
	 * @return void
	 */
	public static function export(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'lfst_checklist_export' ) ) {
			wp_die( esc_html__( 'You are not allowed to export the audit log.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		$filter = array();
		foreach ( Api::log_filter() as $name => $schema ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked against the schema on the next line.
			$value           = isset( $_GET[ $name ] ) ? wp_unslash( $_GET[ $name ] ) : '';
			$filter[ $name ] = '' !== $value && true === rest_validate_value_from_schema( $value, $schema, $name ) ? rest_sanitize_value_from_schema( $value, $schema, $name ) : $schema['default'];
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="audit-log-' . wp_date( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// Spreadsheets need this mark to recognise UTF-8.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::row( $out, array( __( 'Date (UTC)', 'liteforge-site-tools' ), __( 'Person', 'liteforge-site-tools' ), __( 'Content', 'liteforge-site-tools' ), __( 'Content number', 'liteforge-site-tools' ), __( 'Content type', 'liteforge-site-tools' ), __( 'Action', 'liteforge-site-tools' ), __( 'Way of publishing', 'liteforge-site-tools' ), __( 'Result', 'liteforge-site-tools' ), __( 'Must-haves missing', 'liteforge-site-tools' ), __( 'Nice-to-haves missing', 'liteforge-site-tools' ), __( 'Reason', 'liteforge-site-tools' ), __( 'Checks', 'liteforge-site-tools' ) ) );
		$before = 0;
		do {
			$entries = Log::find( $filter, self::BATCH, $before );
			$found   = count( $entries );
			foreach ( $entries as $entry ) {
				$before = $entry['id'];
				self::row(
					$out,
					array(
						$entry['created'],
						Log::person( $entry['user_id'] ),
						$entry['post_title'],
						(string) $entry['post_id'],
						$entry['post_type'],
						Log::events()[ $entry['event'] ] ?? $entry['event'],
						Log::routes()[ $entry['route'] ] ?? $entry['route'],
						Log::outcomes()[ $entry['outcome'] ] ?? $entry['outcome'],
						(string) $entry['failed'],
						(string) $entry['warnings'],
						$entry['reason'],
						self::checks( $entry['checks'] ),
					)
				);
			}
			flush();
		} while ( self::BATCH === $found );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Describes the results in one cell, one check per line.
	 *
	 * @param array[] $checks Results.
	 * @return string
	 */
	private static function checks( array $checks ): string {
		$words = self::statuses();
		$lines = array();
		foreach ( $checks as $check ) {
			$details = array_filter( array_column( $check['issues'] ?? array(), 'message' ) );
			$lines[] = $check['title'] . ': ' . ( $words[ $check['status'] ] ?? $check['status'] )
				. ( 'fail' === $check['status'] ? ' (' . ( 'must' === $check['level'] ? __( 'must have', 'liteforge-site-tools' ) : __( 'nice to have', 'liteforge-site-tools' ) ) . ')' : '' )
				. ( '' !== $check['message'] ? '. ' . $check['message'] : '' )
				. ( $details ? ' [' . implode( '; ', $details ) . ']' : '' );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Names of the results of a check.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			'pass'  => __( 'Passed', 'liteforge-site-tools' ),
			'fail'  => __( 'Not done', 'liteforge-site-tools' ),
			'skip'  => __( 'Does not apply', 'liteforge-site-tools' ),
			'error' => __( 'Could not run', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Writes a row.
	 *
	 * @param resource $out   Stream.
	 * @param string[] $cells Values.
	 * @return void
	 */
	private static function row( $out, array $cells ): void {
		fputcsv( $out, array_map( array( self::class, 'safe_cell' ), $cells ), ',', '"', '' );
	}

	/**
	 * Stops a spreadsheet from running a cell as a formula.
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	public static function safe_cell( string $value ): string {
		return preg_match( '/^[\s\x00-\x1F\'"]*[=+\-@|%\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $value ) ? "'" . $value : $value;
	}
}
