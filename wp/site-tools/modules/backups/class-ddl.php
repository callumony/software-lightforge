<?php
/**
 * Table definitions.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reads the server's collations; messages are escaped where they are shown.

/**
 * Splits CREATE TABLE into tokens, accepts only known words in known places, and writes it again from the tokens.
 *
 * Anything that could read other data or files, call unknown functions or run a second statement is refused, because an
 * uploaded backup can hold anything.
 */
final class Ddl {

	/** Words allowed inside the brackets: types, keywords and the functions that defaults and generated columns use. */
	private const WORDS = 'tinyint smallint mediumint int integer bigint decimal numeric float double real precision bit bool boolean serial
		char varchar binary varbinary tinytext text mediumtext longtext tinyblob blob mediumblob longblob enum set json date datetime timestamp
		time year uuid inet4 inet6 geometry point linestring polygon multipoint multilinestring multipolygon geometrycollection geomcollection vector
		unsigned signed zerofill not null default auto_increment primary unique key index fulltext spatial foreign references on delete update
		cascade restrict no action check comment collate character charset generated always as virtual stored persistent invisible visible
		using btree hash rtree with parser ngram srid enforced match full partial simple asc desc and or xor is true false in between like
		regexp rlike escape case when then else end interval div mod second minute hour day week month quarter year
		concat concat_ws lower lcase upper ucase trim ltrim rtrim substr substring substring_index left right replace reverse repeat lpad rpad
		length char_length character_length octet_length locate instr position coalesce ifnull nullif if greatest least cast convert
		abs ceil ceiling floor round truncate sign sqrt pow power md5 sha sha1 sha2 crc32 hex unhex to_base64 from_base64 inet_aton inet_ntoa
		inet6_aton inet6_ntoa uuid_to_bin bin_to_uuid is_uuid current_timestamp now localtime localtimestamp curdate current_date curtime current_time
		utc_timestamp utc_date unix_timestamp from_unixtime dayofmonth dayofweek dayofyear weekday to_days date_format date_add
		date_sub str_to_date last_day json_valid json_extract json_value json_unquote json_quote json_object json_array json_contains
		json_contains_path json_length json_type json_keys json_exists json_compact st_geomfromtext st_x st_y st_srid soundex elt field find_in_set';

	/** Words and forms of the options after the brackets. */
	private const OPTIONS = 'default charset character set collate comment auto_increment row_format key_block_size checksum page_checksum delay_key_write pack_keys max_rows min_rows avg_row_length stats_persistent stats_auto_recalc stats_sample_pages transactional';

	private const ENGINES = array( 'innodb', 'myisam', 'aria', 'memory', 'archive', 'rocksdb', 'ndbcluster', 'ndb' );

	/**
	 * Splits a statement into tokens.
	 *
	 * @param string $sql      Statement without its closing semicolon.
	 * @param bool   $comments Whether to accept the comments that SHOW CREATE TABLE writes.
	 * @return array<int, array{0: string, 1: string}> Type ("name", "text", "number", "word" or "mark") and text.
	 * @throws Problem When something is not recognised.
	 */
	public static function tokens( string $sql, bool $comments = false ): array {
		$tokens = array();
		$at     = 0;
		$end    = strlen( $sql );
		while ( $at < $end ) {
			$at += strspn( $sql, " \t\r\n", $at );
			if ( $at >= $end ) {
				break;
			}
			if ( '`' === $sql[ $at ] && preg_match( '/`((?:[^`\x00-\x1f]|``){1,128})`/A', $sql, $found, 0, $at ) ) {
				$tokens[] = array( 'name', str_replace( '``', '`', $found[1] ) );
			} elseif ( "'" === $sql[ $at ] ) {
				$found    = array( self::quoted( $sql, $at ) );
				$tokens[] = array( 'text', $found[0] );
			} elseif ( preg_match( "/0x[0-9a-fA-F]+|[bB]'[01]*'|[xX]'[0-9a-fA-F]*'|\\d+(?:\\.\\d+)?(?![A-Za-z_])/A", $sql, $found, 0, $at ) ) {
				$tokens[] = array( 'number', $found[0] );
			} elseif ( preg_match( '/[A-Za-z_][A-Za-z0-9_]*/A', $sql, $found, 0, $at ) ) {
				$tokens[] = array( 'word', $found[0] );
			} elseif ( $comments && preg_match( '~/\*(.*?)\*/~As', $sql, $found, 0, $at ) ) {
				// Newer features are wrapped in version comments. Only these change how a table behaves.
				if ( preg_match( '/^M?!\d+\s+(NOT ENFORCED|INVISIBLE)\s*$/', $found[1], $inner ) ) {
					foreach ( explode( ' ', $inner[1] ) as $word ) {
						$tokens[] = array( 'word', $word );
					}
				}
			} elseif ( ! str_starts_with( substr( $sql, $at, 2 ), '--' ) && ! str_starts_with( substr( $sql, $at, 2 ), '/*' ) && preg_match( '~->>|->|<=>|<=|>=|<>|!=|<<|>>|\|\||&&|[(),=+\-*/%<>!|&^\~]~A', $sql, $found, 0, $at ) ) {
				$tokens[] = array( 'mark', $found[0] );
			} else {
				throw self::refuse( substr( $sql, $at, 20 ) );
			}
			$at += strlen( $found[0] );
		}
		return $tokens;
	}

	/**
	 * Reads quoted text, including its quotes.
	 *
	 * @param string $sql Statement.
	 * @param int    $at  Position of the opening quote.
	 * @return string
	 * @throws Problem When the closing quote is missing.
	 */
	private static function quoted( string $sql, int $at ): string {
		$end = $at + 1;
		while ( true ) {
			$end += strcspn( $sql, "'\\", $end );
			$mark = substr( $sql, $end, 2 );
			if ( '' === $mark || '\\' === $mark ) {
				throw self::refuse( substr( $sql, $at, 20 ) );
			}
			if ( "'" === $mark[0] && "''" !== $mark ) {
				return substr( $sql, $at, $end + 1 - $at );
			}
			$end += 2;
		}
	}

	/**
	 * The failure for a definition that is not accepted.
	 *
	 * @param string $what Part that is not accepted.
	 * @return Problem
	 */
	private static function refuse( string $what ): Problem {
		/* translators: %s: part of a table definition. */
		return new Problem( sprintf( __( 'A table definition holds something that is not accepted: %s', 'liteforge-site-tools' ), mb_substr( wp_check_invalid_utf8( $what, true ), 0, 40 ) ), 'lfst_backup_refused' );
	}

	/**
	 * Turns the result of SHOW CREATE TABLE into one line that parse() accepts.
	 *
	 * @param string $sql         Result of SHOW CREATE TABLE.
	 * @param bool   $partitioned Set to true when partitions were left out.
	 * @return string
	 * @throws Problem When the table uses something that cannot be stored.
	 */
	public static function export( string $sql, bool &$partitioned = false ): string {
		$partitioned = (bool) preg_match( '/\n\s*(?:\/\*!\d+\s+)?PARTITION BY /', $sql );
		if ( $partitioned ) {
			$sql = preg_replace( '/\n\s*(?:\/\*!\d+\s+)?PARTITION BY .*$/s', '', $sql );
		}
		$tokens = self::tokens( $sql, true );
		self::check( $tokens );
		return self::write( $tokens );
	}

	/**
	 * Reads a definition from a backup.
	 *
	 * @param string $sql Statement without its closing semicolon.
	 * @return array{name: string, tokens: array<int, array{0: string, 1: string}>}
	 * @throws Problem When it is not a plain CREATE TABLE.
	 */
	public static function parse( string $sql ): array {
		$tokens = self::tokens( $sql );
		self::check( $tokens );
		return array(
			'name'   => $tokens[2][1],
			'tokens' => $tokens,
		);
	}

	/**
	 * Accepts only CREATE TABLE `name` ( columns and keys ) options.
	 *
	 * @param array<int, array{0: string, 1: string}> $tokens Tokens.
	 * @return void
	 * @throws Problem When anything else is found.
	 */
	private static function check( array $tokens ): void {
		static $words = null, $options = null;
		$words ??= array_flip( preg_split( '/\s+/', self::WORDS ) );
		$options ??= array_flip( explode( ' ', self::OPTIONS ) );
		$text      = static fn( int $i ): string => strtolower( $tokens[ $i ][1] ?? '' );
		$type      = static fn( int $i ): string => $tokens[ $i ][0] ?? '';
		if ( 'create' !== $text( 0 ) || 'table' !== $text( 1 ) || 'name' !== $type( 2 ) || '(' !== $text( 3 ) || 'mark' !== $type( 3 ) ) {
			throw self::refuse( implode( ' ', array_column( array_slice( $tokens, 0, 4 ), 1 ) ) );
		}
		// Each open bracket is remembered as holding key columns or something else.
		$open  = array( 'body' );
		$count = count( $tokens );
		for ( $i = 4; $i < $count && $open; $i++ ) {
			$before = $text( $i - 1 );
			if ( 'mark' === $type( $i ) && '(' === $text( $i ) ) {
				$is_key = 'key' === $before || ( 'name' === $type( $i - 1 ) && 'word' === $type( $i - 2 ) && in_array( $text( $i - 2 ), array( 'key', 'index', 'references' ), true ) );
				if ( 'name' === $type( $i - 1 ) && ! $is_key && ! ( 'key' === end( $open ) && 'number' === $type( $i + 1 ) && ')' === $text( $i + 2 ) ) ) {
					// A name before a bracket would call a stored function.
					throw self::refuse( $tokens[ $i - 1 ][1] . '(' );
				}
				$open[] = $is_key ? 'key' : 'other';
			} elseif ( 'mark' === $type( $i ) && ')' === $text( $i ) ) {
				array_pop( $open );
			} elseif ( 'word' === $type( $i ) && ! isset( $words[ $text( $i ) ] ) && 'constraint' !== $text( $i ) ) {
				$is_charset = in_array( $before, array( 'collate', 'charset' ), true ) || ( 'set' === $before && 'character' === $text( $i - 2 ) ) || preg_match( '/^_(?:utf8|utf8mb3|utf8mb4|latin1|ascii|binary|ucs2|utf16|utf32)$/', $text( $i ) );
				// MariaDB writes the character set of a converted value as "using utf8mb4".
				if ( ! $is_charset && 'using' !== $before ) {
					throw self::refuse( $tokens[ $i ][1] );
				}
			}
		}
		if ( $open ) {
			throw self::refuse( '(' );
		}
		for ( ; $i < $count; $i++ ) {
			$before = '=' === $text( $i - 1 ) ? $text( $i - 2 ) : $text( $i - 1 );
			$known  = 'mark' === $type( $i ) ? in_array( $text( $i ), array( '=', ',' ), true ) : in_array( $type( $i ), array( 'text', 'number' ), true );
			if ( 'word' === $type( $i ) ) {
				$known = 'engine' === $text( $i ) || isset( $options[ $text( $i ) ] )
					|| ( 'engine' === $before && in_array( $text( $i ), self::ENGINES, true ) )
					|| in_array( $before, array( 'charset', 'collate', 'set', 'row_format', 'pack_keys', 'stats_persistent', 'stats_auto_recalc' ), true );
			}
			if ( ! $known ) {
				throw self::refuse( $tokens[ $i ][1] );
			}
		}
	}

	/**
	 * Writes tokens as one line of SQL.
	 *
	 * @param array<int, array{0: string, 1: string}> $tokens Tokens.
	 * @return string
	 */
	private static function write( array $tokens ): string {
		$sql  = '';
		$last = '';
		foreach ( $tokens as list( $type, $text ) ) {
			$text = 'name' === $type ? Sql::name( $text ) : str_replace( array( "\r", "\n" ), array( '\\r', '\\n' ), $text );
			// A function name must touch its bracket. Everything else is kept apart, so no two marks can form a comment.
			$sql .= ( '' === $sql || ( '(' === $text && 'word' === $last ) ? '' : ' ' ) . $text;
			$last = $type;
		}
		return $sql;
	}

	/**
	 * Builds the statement for a new table.
	 *
	 * @param array<int, array{0: string, 1: string}> $tokens Tokens from parse().
	 * @param string                                  $name   Name of the new table.
	 * @param array<string, string>                   $tables New names of other tables, for foreign keys.
	 * @return string
	 */
	public static function build( array $tokens, string $name, array $tables ): string {
		$known        = self::collations();
		$out          = array();
		$tokens[2][1] = $name;
		foreach ( $tokens as $i => $token ) {
			$before = $tokens[ $i - 1 ] ?? array( '', '' );
			// Constraint names are unique in a whole database, so the server has to choose new ones.
			if ( 'word' === $token[0] && 'constraint' === strtolower( $token[1] ) ) {
				continue;
			}
			if ( 'name' === $token[0] && 'word' === $before[0] && 'constraint' === strtolower( $before[1] ) ) {
				continue;
			}
			if ( 'name' === $token[0] && 'word' === $before[0] && 'references' === strtolower( $before[1] ) ) {
				$token[1] = $tables[ $token[1] ] ?? $token[1];
			}
			$previous = '=' === $before[1] ? ( $tokens[ $i - 2 ] ?? array( '', '' ) ) : $before;
			if ( 'word' === $token[0] && 'collate' === strtolower( $previous[1] ) && $known && ! isset( $known[ strtolower( $token[1] ) ] ) && ! isset( $known[ preg_replace( '/^[a-z0-9]+_/', '', strtolower( $token[1] ) ) ] ) ) {
				// MySQL and MariaDB each have collations that the other lacks.
				$token[1] = str_starts_with( strtolower( $token[1] ), 'utf8mb3' ) || str_starts_with( strtolower( $token[1] ), 'utf8_' ) ? 'utf8mb3_unicode_ci' : 'utf8mb4_unicode_520_ci';
			}
			$out[] = $token;
		}
		return self::write( $out );
	}

	/**
	 * Collations this server knows.
	 *
	 * @return array<string, bool>
	 */
	private static function collations(): array {
		static $known = null;
		if ( null === $known ) {
			$known = array();
			foreach ( Session::rows( 'SHOW COLLATION' ) as $row ) {
				$known[ strtolower( (string) reset( $row ) ) ] = true;
			}
		}
		return $known;
	}
}
