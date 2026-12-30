<?php
/**
 * Storage.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect table and the small index that lets most requests skip the database.
 *
 * The index is one autoloaded option. It holds a Bloom filter of the lookup keys: a compact bit list that can say
 * "certainly not here" without a query. About 1.5 KB is needed per 1,000 redirects.
 */
final class Store {

	public const MAX_RULES = 10000;

	private const DB_VERSION   = '1';
	private const DB_OPTION    = 'lfst_redirects_db';
	private const INDEX_OPTION = 'lfst_redirects_index';
	private const BITS         = 12;
	private const PROBES       = 8;
	private const FORMATS      = array(
		'kind'         => '%s',
		'source'       => '%s',
		'target'       => '%s',
		'post_id'      => '%d',
		'status'       => '%d',
		'query_mode'   => '%s',
		'ignore_slash' => '%d',
		'ignore_case'  => '%d',
		'enabled'      => '%d',
		'origin'       => '%s',
		'lookup_key'   => '%s',
		'source_hash'  => '%s',
	);

	/**
	 * Redirect table on the current site.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_redirects';
	}

	/**
	 * Whether the tables exist. They are created on activation or when first needed.
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Creates or updates the tables.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::installed() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$missing = Missing_Log::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(10) NOT NULL DEFAULT 'exact',
			source varchar(1000) NOT NULL,
			target varchar(2000) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status smallint(5) unsigned NOT NULL DEFAULT 301,
			query_mode varchar(10) NOT NULL DEFAULT 'ignore',
			ignore_slash tinyint(1) NOT NULL DEFAULT 1,
			ignore_case tinyint(1) NOT NULL DEFAULT 1,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			origin varchar(10) NOT NULL DEFAULT 'manual',
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			last_used datetime DEFAULT NULL,
			lookup_key char(32) NOT NULL,
			source_hash char(32) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_hash (source_hash),
			KEY lookup_key (lookup_key),
			KEY post_id (post_id)
			) {$collate};
			CREATE TABLE {$missing} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(32) NOT NULL,
			path varchar(500) NOT NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 1,
			first_seen datetime NOT NULL,
			last_seen datetime NOT NULL,
			referrer varchar(255) NOT NULL DEFAULT '',
			referrer_external tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash),
			KEY last_seen (last_seen)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Every redirect.
	 *
	 * @return Rule[]
	 */
	public static function all(): array {
		return self::rows( '1 = 1', array() );
	}

	/**
	 * One redirect.
	 *
	 * @param int $id Identifier.
	 * @return Rule|null
	 */
	public static function get( int $id ): ?Rule {
		return self::rows( 'id = %d', array( $id ) )[0] ?? null;
	}

	/**
	 * The redirect with the same old address, if any.
	 *
	 * @param Rule $rule Redirect to compare.
	 * @return Rule|null
	 */
	public static function same_source( Rule $rule ): ?Rule {
		return self::rows( 'source_hash = %s AND id <> %d', array( $rule->hash(), $rule->id ) )[0] ?? null;
	}

	/**
	 * Active redirects with one of the given lookup keys.
	 *
	 * @param string[] $keys Lookup keys.
	 * @return Rule[]
	 */
	public static function by_keys( array $keys ): array {
		return $keys ? self::rows( 'enabled = 1 AND lookup_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', array_values( $keys ) ) : array();
	}

	/**
	 * Reads redirects.
	 *
	 * @param string                 $where Condition with placeholders. Never contains submitted text.
	 * @param array<int, int|string> $args  Placeholder values.
	 * @return Rule[]
	 */
	private static function rows( string $where, array $args ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		return array_map( array( Rule::class, 'from_row' ), (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id", self::table(), ...$args ), ARRAY_A ) );
	}

	/**
	 * Lists redirects for the admin screen, newest first.
	 *
	 * @param array{search: string, kind: string, origin: string, state: string, orderby: string} $filter Filters.
	 * @param int                                                                                 $limit  Largest number of rows.
	 * @param int                                                                                 $offset Rows to skip.
	 * @return array{rules: Rule[], total: int}
	 */
	public static function find( array $filter, int $limit, int $offset ): array {
		global $wpdb;
		$empty = array(
			'rules' => array(),
			'total' => 0,
		);
		if ( ! self::installed() ) {
			return $empty;
		}
		$where = array( '1 = 1' );
		$args  = array( self::table() );
		if ( '' !== $filter['search'] ) {
			$like    = '%' . $wpdb->esc_like( $filter['search'] ) . '%';
			$where[] = "( source LIKE %s OR target LIKE %s OR post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s ) )";
			array_push( $args, $like, $like, $like );
		}
		foreach ( array( 'kind', 'origin' ) as $column ) {
			if ( '' !== $filter[ $column ] ) {
				$where[] = "{$column} = %s";
				$args[]  = $filter[ $column ];
			}
		}
		if ( 'off' === $filter['state'] ) {
			$where[] = 'enabled = 0';
		} elseif ( 'unused' === $filter['state'] ) {
			$where[] = 'hits = 0';
		} elseif ( 'broken' === $filter['state'] ) {
			// Status alone is enough here: private and draft targets are both unreachable for visitors.
			$where[] = "post_id > 0 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = post_id AND p.post_status IN ( 'publish', 'inherit' ) )";
		}
		$where = implode( ' AND ', $where );
		$order = 'hits' === $filter['orderby'] ? 'hits DESC, id DESC' : 'id DESC';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", ...$args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", ...array_merge( $args, array( $limit, $offset ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'rules' => array_map( array( Rule::class, 'from_row' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Number of redirects.
	 *
	 * @param string $kind Only this kind, or an empty string for all.
	 * @return int
	 */
	public static function count( string $kind = '' ): int {
		global $wpdb;
		if ( ! self::installed() ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE %s = '' OR kind = %s", self::table(), $kind, $kind ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Column values with lookup columns, in the order of FORMATS.
	 *
	 * @param Rule $rule Redirect.
	 * @return array<string, int|string>
	 */
	private static function columns( Rule $rule ): array {
		$row = array(
			'lookup_key'  => $rule->key(),
			'source_hash' => $rule->hash(),
		) + $rule->to_row();
		return array_merge( self::FORMATS, array_intersect_key( $row, self::FORMATS ) );
	}

	/**
	 * Adds redirects. One whose old address already exists is left out.
	 *
	 * @param Rule[] $rules Redirects.
	 * @return int Number added.
	 */
	public static function insert( array $rules ): int {
		global $wpdb;
		self::install();
		$added = 0;
		foreach ( array_chunk( $rules, 100 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $rule ) {
				array_push( $values, ...array_values( self::columns( $rule ) ) );
			}
			$row = '(' . implode( ',', self::FORMATS ) . ')';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$added += (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (' . implode( ',', array_keys( self::FORMATS ) ) . ') VALUES ' . implode( ',', array_fill( 0, count( $chunk ), $row ) ), self::table(), ...$values ) );
			if ( 1 === count( $rules ) && $added ) {
				$rules[0]->id = (int) $wpdb->insert_id;
			}
		}
		if ( $added ) {
			self::rebuild();
		}
		return $added;
	}

	/**
	 * Saves changes to redirects that exist.
	 *
	 * @param Rule[] $rules Redirects.
	 * @return bool False when one could not be saved.
	 */
	public static function update( array $rules ): bool {
		global $wpdb;
		$ok       = true;
		$suppress = $wpdb->suppress_errors();
		foreach ( $rules as $rule ) {
			$ok = false !== $wpdb->update( self::table(), self::columns( $rule ), array( 'id' => $rule->id ), array_values( self::FORMATS ), array( '%d' ) ) && $ok; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->suppress_errors( $suppress );
		self::rebuild();
		return $ok;
	}

	/**
	 * Puts a deleted redirect back with its identifier and use count.
	 *
	 * @param Rule $rule Redirect.
	 * @return bool
	 */
	public static function restore( Rule $rule ): bool {
		global $wpdb;
		$old_id   = $rule->id;
		$rule->id = 0;
		if ( 1 !== self::insert( array( $rule ) ) ) {
			return false;
		}
		$free = ! self::get( $old_id );
		$row  = array(
			'hits'      => $rule->hits,
			'last_used' => '' === $rule->last_used ? null : $rule->last_used,
		) + ( $free && $old_id ? array( 'id' => $old_id ) : array() );
		$wpdb->update( self::table(), $row, array( 'id' => $rule->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * Deletes redirects without asking the trash bin. See Redirects::remove() for redirects made by a person.
	 *
	 * @param int[] $ids Identifiers.
	 * @return void
	 */
	public static function delete( array $ids ): void {
		global $wpdb;
		if ( ! $ids || ! self::installed() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', self::table(), ...array_values( $ids ) ) );
		self::rebuild();
	}

	/**
	 * Makes redirects to a typed address follow the page that lived there.
	 *
	 * @param string $path    Old path in stored form.
	 * @param int    $post_id Page.
	 * @return void
	 */
	public static function follow( string $path, int $post_id ): void {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		$path = Path::slashless( $path );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET target = '', post_id = %d WHERE post_id = 0 AND status <> 410 AND target IN ( %s, %s )", self::table(), $post_id, $path, trailingslashit( $path ) ) );
	}

	/**
	 * Counts one use. This is a single write by primary key.
	 *
	 * @param int $id Identifier.
	 * @return void
	 */
	public static function hit( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_used = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rebuilds the index from the table.
	 *
	 * @return void
	 */
	public static function rebuild(): void {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		// Without the lock, an older copy of the list could overwrite a newer one when two people save together.
		$lock = $wpdb->prefix . 'lfst_redirects';
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$keys     = array();
		$lengths  = array();
		$patterns = array();
		$queries  = false;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, kind, source, query_mode, ignore_case, lookup_key FROM %i WHERE enabled = 1 ORDER BY id', self::table() ), ARRAY_A ) as $row ) {
			if ( 'regex' === $row['kind'] ) {
				$patterns[] = array( (int) $row['id'], $row['source'], (bool) $row['ignore_case'] );
				continue;
			}
			$keys[ $row['lookup_key'] ] = true;
			if ( 'wildcard' === $row['kind'] ) {
				$lengths[ strlen( Rule::from_row( $row )->prefix() ) ] = true;
			} elseif ( 'require' === $row['query_mode'] ) {
				$queries = true;
			}
		}
		$index = array(
			'bits'     => base64_encode( self::pack_keys( array_keys( $keys ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Binary data in a text column.
			'lengths'  => array_keys( $lengths ),
			'queries'  => $queries,
			'patterns' => $patterns,
		);
		update_option( self::INDEX_OPTION, $keys || $patterns ? $index : array(), true );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The index, or an empty array when there are no active redirects.
	 *
	 * @return array{}|array{bits: string, lengths: int[], queries: bool, patterns: array<int, array{0: int, 1: string, 2: bool}>}
	 */
	public static function index(): array {
		$index = get_option( self::INDEX_OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	/**
	 * Builds the Bloom filter.
	 *
	 * @param string[] $keys Lookup keys.
	 * @return string
	 */
	private static function pack_keys( array $keys ): string {
		if ( ! $keys ) {
			return '';
		}
		$bytes = array_fill( 0, max( 16, (int) ceil( count( $keys ) * self::BITS / 8 ) ), 0 );
		$size  = count( $bytes ) * 8;
		foreach ( $keys as $key ) {
			foreach ( self::positions( (string) $key, $size ) as $bit ) {
				$bytes[ $bit >> 3 ] |= 1 << ( $bit & 7 );
			}
		}
		return implode( '', array_map( 'chr', $bytes ) );
	}

	/**
	 * Bit positions of a key.
	 *
	 * @param string $key  Lookup key.
	 * @param int    $size Number of bits in the filter.
	 * @return int[]
	 */
	private static function positions( string $key, int $size ): array {
		$first  = hexdec( substr( $key, 0, 7 ) );
		$second = hexdec( substr( $key, 7, 7 ) ) | 1;
		$out    = array();
		for ( $i = 0; $i < self::PROBES; $i++ ) {
			$out[] = (int) ( ( $first + $i * $second ) % $size );
		}
		return $out;
	}

	/**
	 * Keeps only the keys that may exist. Fewer than 1 in 100 unknown keys pass by accident.
	 *
	 * @param string   $bits Bloom filter.
	 * @param string[] $keys Lookup keys.
	 * @return string[]
	 */
	public static function possible( string $bits, array $keys ): array {
		$size = strlen( $bits ) * 8;
		return $size ? array_filter(
			$keys,
			static function ( string $key ) use ( $bits, $size ): bool {
				foreach ( self::positions( $key, $size ) as $bit ) {
					if ( ! ( ord( $bits[ $bit >> 3 ] ) & ( 1 << ( $bit & 7 ) ) ) ) {
						return false;
					}
				}
				return true;
			}
		) : array();
	}
}
