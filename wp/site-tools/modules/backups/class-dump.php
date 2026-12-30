<?php
/**
 * Database export.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Copies whole tables, which no WordPress function does. Names come from the database and pass Sql::name(), values pass Sql::literal().

/**
 * Writes tables as SQL in small chunks, ordered by primary key.
 */
final class Dump {

	/** Size at which a database file is closed. */
	public const FILE = 8 * MB_IN_BYTES;

	/** Size at which a new INSERT starts. */
	private const STATEMENT = 512 * KB_IN_BYTES;

	/** Characters or bytes of a large value that are read at once. */
	private const PIECE = 250000;

	/** Data read by one query. */
	private const CHUNK = 2 * MB_IN_BYTES;

	/**
	 * Table details of this request.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $details = array();

	/**
	 * Name prefix of this installation. On a network it covers every site.
	 *
	 * @return string
	 */
	public static function prefix(): string {
		global $wpdb;
		return is_multisite() ? $wpdb->base_prefix : $wpdb->prefix;
	}

	/**
	 * Lists tables and views to export.
	 *
	 * @param bool                 $all   Whether to include tables without this site's prefix.
	 * @param array<string, mixed> $notes Notes, updated in place.
	 * @return array{tables: array<int, array{name: string, bytes: int}>, views: string[]}
	 */
	public static function tables( bool $all, array &$notes ): array {
		$prefix = self::prefix();
		$names  = array();
		$views  = array();
		foreach ( Session::rows( 'SHOW FULL TABLES' ) as $row ) {
			list( $name, $type ) = array_values( $row );
			if ( 'BASE TABLE' === $type ) {
				$names[] = (string) $name;
			} elseif ( 'VIEW' === $type && str_starts_with( $name, $prefix ) ) {
				$views[] = (string) $name;
			}
		}
		$others = $all ? array() : self::other_prefixes( $names, $prefix );
		$sizes  = array_column( Session::rows( 'SHOW TABLE STATUS' ), 'Data_length', 'Name' );
		$tables = array();
		foreach ( $names as $name ) {
			if ( preg_match( '/^lfst[ro]_[0-9a-f]{6}_\d+$/D', $name ) || ( ! $all && ! str_starts_with( $name, $prefix ) ) ) {
				continue;
			}
			foreach ( $others as $other ) {
				if ( str_starts_with( $name, $other ) ) {
					Notes::add( $notes, 'other_site', $name );
					continue 2;
				}
			}
			$tables[] = array(
				'name'  => $name,
				'bytes' => (int) ( $sizes[ $name ] ?? 0 ),
			);
		}
		foreach ( Session::rows( 'SHOW TRIGGERS' ) as $row ) {
			if ( in_array( $row['Table'], array_column( $tables, 'name' ), true ) ) {
				Notes::add( $notes, 'triggers', $row['Table'] );
			}
		}
		return compact( 'tables', 'views' );
	}

	/**
	 * Prefixes of other WordPress sites whose names start with this site's prefix, such as wp_ and wp_shop_.
	 *
	 * @param string[] $names  Table names.
	 * @param string   $prefix Prefix of this site.
	 * @return string[]
	 */
	private static function other_prefixes( array $names, string $prefix ): array {
		$found = array();
		foreach ( $names as $name ) {
			$other = str_ends_with( $name, 'options' ) ? substr( $name, 0, -7 ) : '';
			if ( $other !== $prefix && str_starts_with( $other, $prefix ) && in_array( "{$other}posts", $names, true ) && in_array( "{$other}users", $names, true ) ) {
				$found[] = $other;
			}
		}
		return $found;
	}

	/**
	 * Starting position.
	 *
	 * @param array<int, array{name: string, bytes: int}> $tables Tables.
	 * @return array<string, mixed>
	 */
	public static function start( array $tables ): array {
		return array(
			'tables'   => $tables,
			'at'       => 0,
			'open'     => false,
			'cursor'   => null,
			'rows'     => 0,
			'pieces'   => array(),
			'file'     => 1,
			'size'     => 0,
			'finished' => array(),
		);
	}

	/**
	 * Exports the next chunk.
	 *
	 * @param array<string, mixed> $state     Position, updated in place.
	 * @param string               $directory Directory for database files.
	 * @param array<string, mixed> $notes     Notes, updated in place.
	 * @param int                  $tries     Earlier attempts at this chunk that never came back.
	 * @return bool Whether every table is done.
	 */
	public static function chunk( array &$state, string $directory, array &$notes, int $tries ): bool {
		$table = $state['tables'][ $state['at'] ] ?? null;
		if ( ! $table ) {
			return true;
		}
		$sql = '';
		if ( 0 === $state['size'] ) {
			$sql .= "-- Database backup made by Liteforge.\n-- To import it by hand, first run: SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', foreign_key_checks = 0, time_zone = '+00:00'\n";
		}
		if ( ! $state['open'] ) {
			$create = self::definition( $table['name'], $notes );
			if ( '' === $create ) {
				++$state['at'];
				return false;
			}
			$sql .= $create . ";\n";
			$state['open']   = true;
			$state['cursor'] = null;
			$state['rows']   = 0;
		} elseif ( $state['pieces'] ) {
			$sql .= self::piece( $state, $table['name'] );
		} else {
			$rows = self::rows( $state, $table['name'], $notes, $tries );
			$sql .= $rows;
			if ( '' === $rows ) {
				$state['finished'][] = array(
					'name' => $table['name'],
					'rows' => $state['rows'],
				);
				$state['open']       = false;
				++$state['at'];
			}
		}
		$state['size'] = Lines::write( self::file( $directory, $state['file'] ), $state['size'], $sql );
		return ! isset( $state['tables'][ $state['at'] ] );
	}

	/**
	 * Path of a database file.
	 *
	 * @param string $directory Directory.
	 * @param int    $number    Number.
	 * @return string
	 */
	public static function file( string $directory, int $number ): string {
		return sprintf( '%s/%04d.sql', $directory, $number );
	}

	/**
	 * Definition of a table in the form that Reader accepts.
	 *
	 * @param string               $table Table.
	 * @param array<string, mixed> $notes Notes, updated in place.
	 * @return string Empty when the table is gone or cannot be stored.
	 */
	private static function definition( string $table, array &$notes ): string {
		$partitioned = false;
		try {
			$row    = Session::rows( 'SHOW CREATE TABLE ' . Sql::name( $table ) )[0] ?? array();
			$create = Ddl::export( (string) ( $row['Create Table'] ?? '' ), $partitioned );
			if ( $partitioned ) {
				Notes::add( $notes, 'partitions', $table );
			}
			if ( ! self::details( $table )['key'] ) {
				Notes::add( $notes, 'no_key', $table );
			}
			return $create;
		} catch ( Problem $problem ) {
			Notes::add( $notes, 'tables', $table );
			return '';
		}
	}

	/**
	 * Columns and key of a table.
	 *
	 * @param string $table Table.
	 * @return array{columns: array<string, array{kind: string, select: string, long: string}>, key: string[], average: int}
	 */
	private static function details( string $table ): array {
		if ( isset( self::$details[ $table ] ) ) {
			return self::$details[ $table ];
		}
		$columns = array();
		$usable  = array();
		foreach ( Session::rows( 'SHOW FULL COLUMNS FROM ' . Sql::name( $table ) ) as $row ) {
			$name = $row['Field'];
			$type = strtolower( preg_replace( '/[^A-Za-z0-9].*$/s', '', $row['Type'] ) );
			$sql  = Sql::name( $name );
			$kind = 'text';
			$long = '';
			if ( preg_match( '/^(?:(?:tiny|small|medium|big)?int|integer|decimal|numeric|double|real|year)$/', $type ) ) {
				$kind = 'number';
			} elseif ( 'float' === $type ) {
				// Without this, the server rounds to six digits.
				$kind = 'number';
				$sql  = "( {$sql} + 0E0 )";
			} elseif ( 'bit' === $type ) {
				$kind = 'number';
				$sql  = "CAST( {$sql} AS UNSIGNED )";
			} elseif ( preg_match( '/^(?:binary|varbinary|(?:tiny|medium|long)?blob|geometry|point|linestring|polygon|multi(?:point|linestring|polygon)|geom(?:etry)?collection|vector)$/', $type ) ) {
				$kind = 'binary';
				$long = in_array( $type, array( 'mediumblob', 'longblob' ), true ) ? 'LENGTH' : '';
			} elseif ( in_array( $type, array( 'mediumtext', 'longtext' ), true ) ) {
				$long = 'CHAR_LENGTH';
			}
			if ( ! in_array( $type, array( 'float', 'double', 'real', 'bit', 'enum', 'set' ), true ) && 'NO' === $row['Null'] ) {
				$usable[] = $name;
			}
			// The server works these out itself. "DEFAULT_GENERATED" is something else.
			if ( ! preg_match( '/\b(?:VIRTUAL|STORED|PERSISTENT)\b/i', $row['Extra'] ) ) {
				$columns[ $name ] = array(
					'kind'   => $kind,
					'select' => $sql,
					'long'   => $long,
				);
			}
		}
		$keys = array();
		foreach ( Session::rows( 'SHOW KEYS FROM ' . Sql::name( $table ) ) as $row ) {
			if ( '0' === (string) $row['Non_unique'] ) {
				// A key over part of a column, or over an expression, does not identify a row.
				$is_plain                    = null === $row['Sub_part'] && in_array( $row['Column_name'], $usable, true ) && isset( $columns[ $row['Column_name'] ] );
				$keys[ $row['Key_name'] ][] = $is_plain ? $row['Column_name'] : null;
			}
		}
		$keys = array_filter( $keys, static fn( array $key ): bool => ! in_array( null, $key, true ) );
		$key  = $keys['PRIMARY'] ?? ( $keys ? reset( $keys ) : array() );
		$size = Session::rows( 'SHOW TABLE STATUS WHERE Name = ' . Sql::literal( $table, 'text' ) )[0]['Avg_row_length'] ?? 0;
		if ( ! $key ) {
			// Pieces are added by key, so without one a value is written in one go.
			foreach ( $columns as &$column ) {
				$column['long'] = '';
			}
			unset( $column );
		}
		self::$details[ $table ] = array(
			'columns' => $columns,
			'key'     => $key,
			'average' => max( 1, (int) $size ),
		);
		return self::$details[ $table ];
	}

	/**
	 * Condition and order that continue after the last row.
	 *
	 * @param string[]      $key    Key columns.
	 * @param string[]|null $cursor Literals of the last row, or null at the start.
	 * @return string
	 */
	private static function after( array $key, ?array $cursor ): string {
		if ( ! $key ) {
			return '';
		}
		$names = array_map( array( Sql::class, 'name' ), $key );
		$where = array();
		foreach ( $cursor ?? array() as $i => $literal ) {
			$same = array();
			for ( $j = 0; $j < $i; $j++ ) {
				$same[] = "{$names[ $j ]} = {$cursor[ $j ]}";
			}
			$where[] = '( ' . implode( ' AND ', array( ...$same, "{$names[ $i ]} > {$literal}" ) ) . ' )';
		}
		return ( $where ? ' WHERE ' . implode( ' OR ', $where ) : '' ) . ' ORDER BY ' . implode( ', ', $names );
	}

	/**
	 * Number of rows that fit in one chunk.
	 *
	 * @param array<string, mixed> $details Table details.
	 * @param string               $from    Rest of the query.
	 * @param int                  $offset  Rows to skip in a table without a key.
	 * @param int                  $tries   Earlier attempts that never came back.
	 * @return int
	 */
	private static function fitting( array $details, string $from, int $offset, int $tries ): int {
		$chunk = self::CHUNK >> min( 6, 2 * $tries );
		$sizes = array();
		foreach ( $details['columns'] as $name => $column ) {
			if ( $column['long'] || 'number' !== $column['kind'] ) {
				$size    = 'COALESCE( LENGTH( ' . Sql::name( $name ) . ' ), 0 )';
				$sizes[] = $column['long'] ? 'LEAST( ' . $size . ', ' . self::PIECE . ' )' : $size;
			}
		}
		if ( $details['average'] < 1024 || ! $sizes ) {
			$most = max( 1, min( 2000, intdiv( $chunk, 4 * $details['average'] ) ) );
		} else {
			$most = 500;
		}
		if ( ! $sizes ) {
			return $most;
		}
		$total = 0;
		$count = 0;
		foreach ( Session::rows( 'SELECT ' . implode( ' + ', $sizes ) . " AS size {$from} LIMIT {$most} OFFSET {$offset}" ) as $row ) {
			$total += (int) $row['size'];
			if ( $count && $total > $chunk ) {
				break;
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Exports the next rows.
	 *
	 * @param array<string, mixed> $state Position, updated in place.
	 * @param string               $table Table.
	 * @param array<string, mixed> $notes Notes, updated in place.
	 * @param int                  $tries Earlier attempts that never came back.
	 * @return string SQL, or an empty string when no rows are left.
	 */
	private static function rows( array &$state, string $table, array &$notes, int $tries ): string {
		$details = self::details( $table );
		$columns = $details['columns'];
		$key     = $details['key'];
		$offset  = $key ? 0 : $state['rows'];
		$from    = 'FROM ' . Sql::name( $table ) . self::after( $key, $state['cursor'] );
		$limit   = self::fitting( $details, $from, $offset, $tries );
		if ( ! $limit ) {
			return '';
		}
		$fields = array();
		$names  = array_keys( $columns );
		foreach ( $names as $i => $name ) {
			$column   = $columns[ $name ];
			$plain    = Sql::name( $name );
			$fields[] = ( $column['long'] ? "IF( {$column['long']}( {$plain} ) > " . self::PIECE . ", '', {$plain} )" : $column['select'] ) . " AS c{$i}";
			if ( $column['long'] ) {
				$fields[] = "{$column['long']}( {$plain} ) AS l{$i}";
			}
		}
		$rows = Session::rows( 'SELECT ' . implode( ', ', $fields ) . " {$from} LIMIT {$limit} OFFSET {$offset}" );
		$head = 'INSERT INTO ' . Sql::name( $table ) . ' (' . implode( ', ', array_map( array( Sql::class, 'name' ), $names ) ) . ') VALUES ';
		$sql  = '';
		$line = '';
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $names as $i => $name ) {
				$values[ $name ] = Sql::literal( $row[ "c{$i}" ], $columns[ $name ]['kind'] );
			}
			$identity = array_map( static fn( string $name ): string => $values[ $name ], $key );
			foreach ( $names as $i => $name ) {
				if ( (int) ( $row[ "l{$i}" ] ?? 0 ) > self::PIECE ) {
					$state['pieces'][] = array(
						'column' => $name,
						'key'    => $identity,
						'at'     => 0,
					);
				}
			}
			$state['cursor'] = $key ? $identity : null;
			++$state['rows'];
			$line .= ( '' === $line ? $head : ', ' ) . '(' . implode( ', ', $values ) . ')';
			if ( strlen( $line ) > self::STATEMENT ) {
				$sql .= $line . ";\n";
				$line = '';
			}
		}
		return $sql . ( '' === $line ? '' : $line . ";\n" );
	}

	/**
	 * Exports the next piece of a large value.
	 *
	 * @param array<string, mixed> $state Position, updated in place.
	 * @param string               $table Table.
	 * @return string SQL, or an empty string when the value is complete.
	 */
	private static function piece( array &$state, string $table ): string {
		$details = self::details( $table );
		$piece   = $state['pieces'][0];
		$column  = Sql::name( $piece['column'] );
		$where   = array();
		foreach ( $details['key'] as $i => $name ) {
			$where[] = Sql::name( $name ) . " = {$piece['key'][ $i ]}";
		}
		$where = ' WHERE ' . implode( ' AND ', $where );
		$value = Session::rows( "SELECT SUBSTRING( {$column}, " . ( $piece['at'] + 1 ) . ', ' . self::PIECE . ' ) AS piece FROM ' . Sql::name( $table ) . $where )[0]['piece'] ?? '';
		if ( '' === (string) $value ) {
			array_shift( $state['pieces'] );
			return '';
		}
		$state['pieces'][0]['at'] += self::PIECE;
		return 'UPDATE ' . Sql::name( $table ) . " SET {$column} = CONCAT({$column}, " . Sql::literal( $value, $details['columns'][ $piece['column'] ]['kind'] ) . "){$where};\n";
	}

	/**
	 * Reads the query of each view, without the account and database names that only fit this server.
	 *
	 * @param string[]             $names Views.
	 * @param array<string, mixed> $notes Notes, updated in place.
	 * @return array<int, array{name: string, sql: string}>
	 */
	public static function views( array $names, array &$notes ): array {
		$views = array();
		foreach ( $names as $name ) {
			try {
				$create = (string) ( Session::rows( 'SHOW CREATE VIEW ' . Sql::name( $name ) )[0]['Create View'] ?? '' );
			} catch ( Problem $problem ) {
				$create = '';
			}
			$parts = explode( ' VIEW ' . Sql::name( $name ) . ' AS ', $create, 2 );
			if ( 2 !== count( $parts ) || ! preg_match( '/^(?:select|\(select|with)\b/i', $parts[1] ) || ! preg_match( '//u', $parts[1] ) ) {
				Notes::add( $notes, 'views', $name );
				continue;
			}
			$database = Sql::name( DB_NAME ) . '.';
			$views[]  = array(
				'name' => $name,
				'sql'  => preg_replace_callback(
					"/'(?:[^'\\\\]|\\\\.|'')*+'|`(?:[^`]|``)*+`\.?/s",
					static fn( array $found ): string => 0 === strcasecmp( $found[0], $database ) ? '' : $found[0],
					$parts[1]
				),
			);
		}
		return $views;
	}
}
