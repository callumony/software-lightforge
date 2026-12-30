<?php
/**
 * Database import into temporary tables.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Copies whole tables, which no WordPress function does. Names pass Sql::name(), values pass Sql::literal().

/**
 * Fills new tables beside the live ones, which are not touched. Swap puts them in place.
 */
final class Loader {

	/** Size at which a new INSERT starts. */
	private const STATEMENT = 512 * KB_IN_BYTES;

	/**
	 * Starting position.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param bool                 $is_ours  Whether this site made the backup.
	 * @param array<string, mixed> $notes    Notes, updated in place.
	 * @return array<string, mixed>
	 * @throws Problem When a table name is not usable here.
	 */
	public static function start( array $manifest, bool $is_ours, array &$notes ): array {
		$key    = bin2hex( random_bytes( 3 ) );
		$old    = $manifest['site']['prefix'];
		$new    = Dump::prefix();
		$tables = array();
		foreach ( $manifest['tables'] as $i => $table ) {
			$name = $table['name'];
			if ( str_starts_with( $name, $old ) ) {
				$name = $new . substr( $name, strlen( $old ) );
			} elseif ( ! $is_ours ) {
				Notes::add( $notes, 'foreign', $name );
				continue;
			}
			if ( strlen( $name ) > 64 || isset( $tables[ $table['name'] ] ) || in_array( strtolower( $name ), array_map( 'strtolower', array_column( $tables, 'live' ) ), true ) ) {
				/* translators: %s: table name. */
				throw new Problem( sprintf( __( 'The table %s cannot be restored here, because its name is too long or used twice.', 'liteforge-site-tools' ), $table['name'] ), 'lfst_backup_refused' );
			}
			$tables[ $table['name'] ] = array(
				'live' => $name,
				'temp' => "lfstr_{$key}_{$i}",
				'old'  => "lfsto_{$key}_{$i}",
				'rows' => $table['rows'],
			);
		}
		return array(
			'tables' => $tables,
			'files'  => array(),
			'file'   => 0,
			'offset' => 0,
			'table'  => '',
			'from'   => array( 0, 0 ),
			'long'   => array(),
			'done'   => 0,
			'total'  => max( 1, array_sum( array_column( $manifest['tables'], 'rows' ) ) ),
		);
	}

	/**
	 * Imports until the clock runs out.
	 *
	 * @param array<string, mixed> $state    Position, updated in place.
	 * @param array<string, mixed> $record   Record.
	 * @param Replacer             $replacer Address changes.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @param int                  $tries    Earlier attempts that never came back.
	 * @param array<string, mixed> $notes    Notes, updated in place.
	 * @return bool Whether every row is in place.
	 * @throws Problem When the import does not match the backup.
	 */
	public static function tick( array &$state, array $record, Replacer $replacer, Clock $clock, string $password, int $tries, array &$notes ): bool {
		if ( $tries && '' !== $state['table'] ) {
			// Some rows may have been added after the position was saved, so this table starts again.
			list( $state['file'], $state['offset'] ) = $state['from'];
			$state['table'] = '';
			$state['long']  = array_values( array_filter( $state['long'], static fn( array $long ): bool => $long['from'] !== $state['from'] ) );
		} elseif ( $tries && $state['long'] && ! isset( $state['files'][ $state['file'] ] ) ) {
			// A large value may be half rewritten, so everything is imported again.
			$state = array(
				'file'   => 0,
				'offset' => 0,
				'long'   => array(),
				'done'   => 0,
			) + $state;
		}
		while ( isset( $state['files'][ $state['file'] ] ) ) {
			$line = $state['files'][ $state['file'] ];
			$copy = Records::folder( $record['id'] ) . '/work/load-' . $state['file'] . '.sql';
			if ( ! is_file( $copy ) || filesize( $copy ) !== $line['s'] ) {
				Archive::extract( Records::volume( $record, $line['v'] ), Manifest::entry( $line ), $line['s'], $line['h'], $password, $copy );
				Archive::release();
			}
			$reader = new Reader( $copy, $state['offset'] );
			while ( true ) {
				$start     = $reader->offset();
				$statement = $reader->next();
				if ( ! $statement ) {
					break;
				}
				self::run( $state, $statement, $replacer, array( $state['file'], $start ) );
				$state['offset'] = $reader->offset();
				if ( $clock->over() ) {
					return false;
				}
			}
			unset( $reader );
			Files::remove( $copy );
			++$state['file'];
			$state['offset'] = 0;
		}
		return self::finish( $state, $replacer, $clock, $notes );
	}

	/**
	 * Applies one statement to a temporary table.
	 *
	 * @param array<string, mixed>  $state     Position, updated in place.
	 * @param array<string, mixed>  $statement Statement from Reader.
	 * @param Replacer              $replacer  Address changes.
	 * @param array{0: int, 1: int} $from     Position of the statement.
	 * @return void
	 * @throws Problem When it belongs to no known table.
	 */
	private static function run( array &$state, array $statement, Replacer $replacer, array $from ): void {
		$name  = $statement['name'] ?? $statement['table'];
		$table = $state['tables'][ $name ] ?? null;
		if ( ! $table ) {
			return;
		}
		if ( 'create' === $statement['do'] ) {
			$state['table'] = $name;
			$state['from']  = $from;
			Session::run( 'DROP TABLE IF EXISTS ' . Sql::name( $table['temp'] ) );
			Session::run( Ddl::build( $statement['tokens'], $table['temp'], array_map( static fn( array $other ): string => $other['temp'], $state['tables'] ) ) );
			return;
		}
		if ( $name !== $state['table'] ) {
			throw new Problem( __( 'The database file adds rows to a table that it did not create, so it was refused.', 'liteforge-site-tools' ), 'lfst_backup_refused' );
		}
		$target = Sql::name( $table['temp'] );
		if ( 'append' === $statement['do'] ) {
			$column = Sql::name( $statement['column'] );
			$where  = self::where( $statement['key'] );
			Session::run( "UPDATE {$target} SET {$column} = CONCAT( {$column}, " . Sql::literal( $statement['value'][1], $statement['value'][0] ) . " ) WHERE {$where}" );
			$long = array(
				'table'  => $name,
				'column' => $statement['column'],
				'where'  => $where,
				'from'   => $state['from'],
			);
			if ( 'text' === $statement['value'][0] && $replacer->is_active() && end( $state['long'] ) !== $long ) {
				$state['long'][] = $long;
			}
			return;
		}
		$head = "INSERT INTO {$target} (" . implode( ', ', array_map( array( Sql::class, 'name' ), $statement['columns'] ) ) . ') VALUES ';
		// WordPress never changes the identifier of a feed item, even when the address of the site changes.
		$keep = str_ends_with( $table['live'], 'posts' ) ? array_search( 'guid', $statement['columns'], true ) : false;
		$sql  = '';
		foreach ( $statement['rows'] as $row ) {
			$values = array();
			foreach ( $row as $i => list( $kind, $value ) ) {
				$values[] = Sql::literal( 'text' === $kind && $i !== $keep ? $replacer->value( $value ) : $value, $kind );
			}
			$sql .= ( '' === $sql ? $head : ', ' ) . '(' . implode( ', ', $values ) . ')';
			if ( strlen( $sql ) > self::STATEMENT ) {
				Session::run( $sql );
				$sql = '';
			}
		}
		if ( '' !== $sql ) {
			Session::run( $sql );
		}
		$state['done'] += count( $statement['rows'] );
	}

	/**
	 * Condition for one row.
	 *
	 * @param array<string, array{0: string, 1: string|null}> $key Key columns with their values.
	 * @return string
	 */
	private static function where( array $key ): string {
		$where = array();
		foreach ( $key as $name => list( $kind, $value ) ) {
			$where[] = Sql::name( $name ) . ' = ' . Sql::literal( $value, $kind );
		}
		return implode( ' AND ', $where );
	}

	/**
	 * Changes addresses in very large values and checks the number of rows.
	 *
	 * @param array<string, mixed> $state    Position, updated in place.
	 * @param Replacer             $replacer Address changes.
	 * @param Clock                $clock    Budget.
	 * @param array<string, mixed> $notes    Notes, updated in place.
	 * @return bool Whether everything is done.
	 * @throws Problem When rows are missing.
	 */
	private static function finish( array &$state, Replacer $replacer, Clock $clock, array &$notes ): bool {
		$state['table'] = '';
		while ( $state['long'] ) {
			$long   = $state['long'][0];
			$target = Sql::name( $state['tables'][ $long['table'] ]['temp'] );
			$column = Sql::name( $long['column'] );
			$size   = (int) ( Session::rows( "SELECT LENGTH( {$column} ) AS size FROM {$target} WHERE {$long['where']}" )[0]['size'] ?? 0 );
			$limit  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
			if ( $limit > 0 && $size * 6 > $limit - memory_get_usage() ) {
				Notes::add( $notes, 'long', $state['tables'][ $long['table'] ]['live'] );
			} else {
				$value = (string) ( Session::rows( "SELECT {$column} AS value FROM {$target} WHERE {$long['where']}" )[0]['value'] ?? '' );
				$new   = $replacer->value( $value );
				if ( $new !== $value ) {
					unset( $value );
					foreach ( mb_str_split( $new, 250000, 'UTF-8' ) as $i => $piece ) {
						$literal = Sql::literal( $piece, 'text' );
						Session::run( "UPDATE {$target} SET {$column} = " . ( $i ? "CONCAT( {$column}, {$literal} )" : $literal ) . " WHERE {$long['where']}" );
					}
				}
			}
			array_shift( $state['long'] );
			if ( $clock->over() ) {
				return false;
			}
		}
		foreach ( $state['tables'] as $name => $table ) {
			$count = (int) ( Session::rows( 'SELECT COUNT(*) AS total FROM ' . Sql::name( $table['temp'] ) )[0]['total'] ?? -1 );
			if ( $count !== $table['rows'] ) {
				/* translators: %s: table name. */
				throw new Problem( sprintf( __( 'The table %s did not arrive complete, so nothing was changed.', 'liteforge-site-tools' ), $name ), 'lfst_backup_database' );
			}
		}
		return true;
	}

	/**
	 * Drops the temporary and the replaced tables.
	 *
	 * @param array<string, mixed> $state Position.
	 * @return void
	 */
	public static function drop( array $state ): void {
		foreach ( $state['tables'] ?? array() as $table ) {
			Session::run( 'DROP TABLE IF EXISTS ' . Sql::name( $table['temp'] ) . ', ' . Sql::name( $table['old'] ) );
		}
	}
}
