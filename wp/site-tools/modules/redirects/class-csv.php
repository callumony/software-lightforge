<?php
/**
 * Import and export.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes redirects as CSV.
 */
final class Csv {

	private const MAX_BYTES = 3 * MB_IN_BYTES;

	/**
	 * Column names accepted in the first row.
	 */
	private const HEADERS = array(
		'source'       => array( 'source', 'from', 'old', 'old address', 'old url', 'source url', 'source path' ),
		'target'       => array( 'target', 'to', 'new', 'new address', 'new url', 'target url', 'destination', 'redirect to' ),
		'status'       => array( 'status', 'code', 'type', 'status code', 'http code', 'redirect type' ),
		'kind'         => array( 'match', 'kind' ),
		'query_mode'   => array( 'query', 'parameters' ),
		'ignore_case'  => array( 'ignore_case', 'ignore case' ),
		'ignore_slash' => array( 'ignore_slash', 'ignore slash' ),
		'enabled'      => array( 'enabled', 'active' ),
		'post_id'      => array( 'post_id' ),
	);

	/**
	 * Splits text into rows with named columns.
	 *
	 * @param string $text CSV.
	 * @return array<int, array<string, string>>|\WP_Error Rows by line number.
	 */
	private static function read( string $text ) {
		$fail = static fn( string $message ): \WP_Error => new \WP_Error( 'lfst_redirects_csv', $message, array( 'status' => 400 ) );
		if ( strlen( $text ) > self::MAX_BYTES ) {
			return $fail( __( 'The file is larger than 3 MB. Split it into smaller files.', 'liteforge-site-tools' ) );
		}
		$text = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		if ( ! preg_match( '//u', $text ) || str_contains( $text, "\0" ) ) {
			return $fail( __( 'The file is not UTF-8 text. In your spreadsheet, save it as “CSV UTF-8”.', 'liteforge-site-tools' ) );
		}
		$first     = (string) strtok( $text, "\r\n" );
		$delimiter = ',';
		foreach ( array( ';', "\t" ) as $other ) {
			$delimiter = substr_count( $first, $other ) > substr_count( $first, $delimiter ) ? $other : $delimiter;
		}
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $stream, str_replace( array( "\r\n", "\r" ), "\n", $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $stream );
		$rows    = array();
		$columns = null;
		$line    = 0;
		while ( true ) {
			$cells = fgetcsv( $stream, null, $delimiter, '"', '' );
			if ( false === $cells ) {
				break;
			}
			++$line;
			$cells = array_map( static fn( $cell ): string => self::plain_cell( trim( (string) $cell ) ), $cells );
			if ( '' === implode( '', $cells ) ) {
				continue;
			}
			if ( null === $columns ) {
				$columns = self::columns( $cells );
				if ( $columns ) {
					continue;
				}
				$columns = array( 'source', 'target', 'status' );
			}
			$rows[ $line ] = array();
			foreach ( $columns as $i => $name ) {
				if ( '' !== $name && isset( $cells[ $i ] ) ) {
					$rows[ $line ][ $name ] = $cells[ $i ];
				}
			}
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $rows ? $rows : $fail( __( 'The file has no rows. Use the columns source, target and status.', 'liteforge-site-tools' ) );
	}

	/**
	 * Maps a header row to field names.
	 *
	 * @param string[] $cells First row.
	 * @return string[] Field per column, or an empty array when the row is not a header.
	 */
	private static function columns( array $cells ): array {
		$columns = array();
		foreach ( $cells as $cell ) {
			$field = '';
			foreach ( self::HEADERS as $name => $aliases ) {
				$field = in_array( strtolower( $cell ), $aliases, true ) && ! in_array( $name, $columns, true ) ? $name : $field;
			}
			$columns[] = $field;
		}
		return in_array( 'source', $columns, true ) ? $columns : array();
	}

	/**
	 * Converts a row to rule input.
	 *
	 * @param array<string, string> $row Row.
	 * @return array<string, mixed>
	 */
	private static function input( array $row ): array {
		$source = $row['source'] ?? '';
		$kind   = strtolower( $row['kind'] ?? '' );
		$input  = array(
			'source'     => $source,
			'target'     => $row['target'] ?? '',
			'status'     => ctype_digit( $row['status'] ?? '' ) ? (int) $row['status'] : ( '' === ( $row['status'] ?? '' ) ? 301 : 0 ),
			'kind'       => '' === $kind ? ( str_contains( $source, '*' ) ? 'wildcard' : 'exact' ) : $kind,
			'query_mode' => strtolower( $row['query_mode'] ?? '' ),
		);
		if ( '' === $input['query_mode'] ) {
			$input['query_mode'] = 'ignore';
		}
		foreach ( array( 'ignore_case', 'ignore_slash', 'enabled' ) as $flag ) {
			$input[ $flag ] = ! in_array( strtolower( $row[ $flag ] ?? '' ), array( '0', 'no', 'false', 'off' ), true );
		}
		// Identifiers differ between sites, so one counts only when it still belongs to the address beside it.
		$post_id = absint( $row['post_id'] ?? 0 );
		if ( $post_id && is_post_publicly_viewable( $post_id ) ) {
			$own   = Path::local( (string) get_permalink( $post_id ) );
			$given = Path::local( str_starts_with( $input['target'], '/' ) ? Path::base() . ( Path::relative( $input['target'] ) ?? $input['target'] ) : $input['target'] );
			if ( $own && $given && Matcher::state( $own['path'], $own['query'] ) === Matcher::state( $given['path'], $given['query'] ) ) {
				$input['post_id'] = $post_id;
			}
		}
		return $input;
	}

	/**
	 * Works out what an import would do, without saving anything.
	 *
	 * @param string $text    CSV.
	 * @param bool   $replace Whether rows replace redirects with the same old address.
	 * @return array{rows: array<int, array<string, mixed>>, create: Rule[], update: Rule[]}|\WP_Error
	 */
	public static function plan( string $text, bool $replace ) {
		$rows = self::read( $text );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$all     = Store::all();
		$by_hash = array();
		foreach ( $all as $rule ) {
			$by_hash[ $rule->hash() ] = $rule;
		}
		$plan     = array();
		$rules    = array();
		$lines    = array();
		$patterns = Store::count( 'regex' );
		$total    = count( $all );
		foreach ( $rows as $line => $row ) {
			$plan[ $line ] = array(
				'line'    => $line,
				'source'  => $row['source'] ?? '',
				'target'  => $row['target'] ?? '',
				'status'  => 0,
				'result'  => 'error',
				'message' => '',
			);
			$rule          = Rule::make( self::input( $row ) );
			if ( is_wp_error( $rule ) ) {
				$plan[ $line ]['message'] = $rule->get_error_message();
				continue;
			}
			$hash = $rule->hash();
			if ( isset( $lines[ $hash ] ) ) {
				/* translators: %d: line number. */
				$plan[ $line ]['message'] = sprintf( __( 'Line %d has the same old address.', 'liteforge-site-tools' ), $lines[ $hash ] );
				continue;
			}
			$lines[ $hash ]          = $line;
			$old                     = $by_hash[ $hash ] ?? null;
			$rule->origin            = 'import';
			$plan[ $line ]['status'] = $rule->status;
			if ( $old ) {
				$rule->id   = $old->id;
				$rule->hits = $old->hits;
				if ( ! $replace || array_diff_key( $rule->to_row(), array_flip( array( 'origin', 'last_used' ) ) ) === array_diff_key( $old->to_row(), array_flip( array( 'origin', 'last_used' ) ) ) ) {
					$plan[ $line ]['result']  = 'skip';
					$plan[ $line ]['message'] = __( 'This old address already has a redirect.', 'liteforge-site-tools' );
					continue;
				}
			} elseif ( ++$total > Store::MAX_RULES ) {
				/* translators: %s: number. */
				$plan[ $line ]['message'] = sprintf( __( 'A site can have at most %s redirects. Use a wildcard to combine similar ones.', 'liteforge-site-tools' ), number_format_i18n( Store::MAX_RULES ) );
				continue;
			}
			if ( 'regex' === $rule->kind && ( ! $old || 'regex' !== $old->kind ) && ++$patterns > Pattern::MAX_RULES ) {
				/* translators: %d: number. */
				$plan[ $line ]['message'] = sprintf( __( 'A site can have at most %d patterns.', 'liteforge-site-tools' ), Pattern::MAX_RULES );
				continue;
			}
			$rules[ $line ]          = $rule;
			$plan[ $line ]['result'] = $old ? 'update' : 'create';
		}
		$changed = array_flip( array_filter( array_map( static fn( Rule $rule ): int => $rule->id, $rules ) ) );
		$after   = array_merge( array_filter( $all, static fn( Rule $rule ): bool => ! isset( $changed[ $rule->id ] ) ), array_values( $rules ) );
		_prime_post_caches( array_filter( array_map( static fn( Rule $rule ): int => $rule->post_id, $after ) ), false, false );
		$source = new Memory_Source( $after );
		foreach ( $rules as $line => $rule ) {
			$issue = Checker::path_issue( $rule, $source, false );
			if ( $issue && 'error' === $issue['level'] ) {
				$plan[ $line ]['result']  = 'error';
				$plan[ $line ]['message'] = $issue['message'];
				unset( $rules[ $line ] );
				continue;
			}
			$notes = $issue ? array( $issue['message'] ) : array();
			$live  = 'exact' === $rule->kind && '' === $rule->query() ? Live::map()[ Path::fold( Path::slashless( $rule->path() ) ) ] ?? 0 : 0;
			if ( $live ) {
				/* translators: %s: page title. */
				$notes[] = sprintf( __( 'Hides this page: %s.', 'liteforge-site-tools' ), wp_strip_all_tags( get_the_title( $live ) ) );
			}
			if ( preg_match( '#^https?://([^/]+)#', $rule->target, $m ) ) {
				/* translators: %s: site name. */
				$notes[] = sprintf( __( 'Sends visitors to another site: %s.', 'liteforge-site-tools' ), $m[1] );
			}
			$plan[ $line ]['message'] = implode( ' ', $notes );
		}
		return array(
			'rows'   => array_values( $plan ),
			'create' => array_values( array_filter( $rules, static fn( Rule $rule ): bool => ! $rule->id ) ),
			'update' => array_values( array_filter( $rules, static fn( Rule $rule ): bool => (bool) $rule->id ) ),
		);
	}

	/**
	 * Sends all redirects as a file.
	 *
	 * @return void
	 */
	public static function export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export redirects.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'lfst_redirects_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="redirects-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// Excel needs the byte order mark to read UTF-8.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// Column names are fixed, so a file from a site in one language can be imported in another.
		fputcsv( $out, array( 'source', 'target', 'status', 'match', 'query', 'ignore_case', 'ignore_slash', 'enabled', 'post_id', 'hits', 'last_used_utc' ), ',', '"', '' );
		$rules = Store::all();
		_prime_post_caches( array_filter( array_map( static fn( Rule $rule ): int => $rule->post_id, $rules ) ), false, false );
		foreach ( $rules as $rule ) {
			$local = $rule->post_id ? Path::local( (string) get_permalink( $rule->post_id ) ) : null;
			$cells = array(
				$rule->shown_source(),
				$local ? Path::shown( $local['path'] . ( '' === $local['query'] ? '' : '?' . $local['query'] ) ) : $rule->shown_target(),
				(string) $rule->status,
				$rule->kind,
				$rule->query_mode,
				$rule->ignore_case ? 'yes' : 'no',
				$rule->ignore_slash ? 'yes' : 'no',
				$rule->enabled ? 'yes' : 'no',
				$rule->post_id ? (string) $rule->post_id : '',
				(string) $rule->hits,
				$rule->last_used,
			);
			fputcsv( $out, array_map( array( self::class, 'safe_cell' ), $cells ), ',', '"', '' );
		}
		exit;
	}

	/**
	 * Stops a spreadsheet from running a cell as a formula.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	public static function safe_cell( string $value ): string {
		return preg_match( '/^[\s\x00-\x1F\'"]*[=+\-@|%\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $value ) ? "'" . $value : $value;
	}

	/**
	 * Undoes safe_cell().
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private static function plain_cell( string $value ): string {
		return str_starts_with( $value, "'" ) && self::safe_cell( substr( $value, 1 ) ) !== substr( $value, 1 ) ? substr( $value, 1 ) : $value;
	}
}
