<?php
/**
 * Records of deleted items that WordPress has no trash for.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table; the name comes from table().

/**
 * Table of terms, plugins, themes and other modules' records.
 *
 * A row is "ready" while it waits in the bin. Any other state means a change was in progress, so an interrupted request
 * can be found and undone or finished by recover().
 */
final class Store {

	/**
	 * Seconds after which an unfinished change is treated as interrupted.
	 */
	public const STALE = 15 * MINUTE_IN_SECONDS;

	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_trash_db';

	/**
	 * Table name on the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_trash';
	}

	/**
	 * Creates the table when it is missing.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::DB_VERSION === get_option( self::DB_OPTION ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(20) NOT NULL,
			type varchar(64) NOT NULL,
			object_id varchar(191) NOT NULL,
			label text NOT NULL,
			data longtext NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			deleted int(10) unsigned NOT NULL,
			changed int(10) unsigned NOT NULL,
			size bigint(20) unsigned DEFAULT NULL,
			state varchar(20) NOT NULL,
			PRIMARY KEY  (id),
			KEY kind_type (kind,type),
			KEY deleted (deleted)
			) {$wpdb->get_charset_collate()};"
		);
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( self::DB_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Adds a record.
	 *
	 * @param string               $kind      One of term, package or module.
	 * @param string               $type      Taxonomy, plugin, theme or a module's own type.
	 * @param string               $object_id Original identifier.
	 * @param string               $label     Name shown to people. HTML is removed.
	 * @param array<string, mixed> $data      Everything needed to restore it. Scalars, null and arrays only.
	 * @param string               $state     Starting state.
	 * @param int|null             $size      Bytes on disk, or null when it has no files.
	 * @return int Record identifier, or 0 when it could not be stored exactly.
	 */
	public static function add( string $kind, string $type, string $object_id, string $label, array $data, string $state = 'ready', ?int $size = null ): int {
		global $wpdb;
		self::install();
		$json = self::encode( $data );
		if ( null === $json ) {
			return 0;
		}
		$row     = array(
			'kind'      => $kind,
			'type'      => $type,
			'object_id' => $object_id,
			'label'     => mb_substr( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' ), 0, 1000 ),
			'data'      => $json,
			'user_id'   => Bin::actor(),
			'deleted'   => time(),
			'changed'   => time(),
			'state'     => $state,
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' );
		if ( null !== $size ) {
			$row['size'] = $size;
			$formats[]   = '%d';
		}
		// The formats matter: without them wpdb treats every column called object_id as a number.
		return $wpdb->insert( self::table(), $row, $formats ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Encodes data, refusing anything that would not come back identical.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return string|null
	 */
	private static function encode( array $data ): ?string {
		$json = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- wp_json_encode() silently changes invalid text.
		return is_string( $json ) && json_decode( $json, true ) === $data ? $json : null;
	}

	/**
	 * Reads a record.
	 *
	 * @param int $id Record identifier.
	 * @return object|null Row with decoded data.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ) );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Converts a database row to native types.
	 *
	 * @param object $row Row.
	 * @return object
	 */
	private static function decode( object $row ): object {
		$data         = json_decode( $row->data, true );
		$row->data    = is_array( $data ) ? $data : array();
		$row->id      = (int) $row->id;
		$row->user_id = (int) $row->user_id;
		$row->deleted = (int) $row->deleted;
		$row->size    = null === $row->size ? null : (int) $row->size;
		return $row;
	}

	/**
	 * Changes the stored data of a record.
	 *
	 * @param int                  $id   Record identifier.
	 * @param array<string, mixed> $data New data.
	 * @return bool
	 */
	public static function set_data( int $id, array $data ): bool {
		global $wpdb;
		$json = self::encode( $data );
		return null !== $json && false !== $wpdb->update( self::table(), array( 'data' => $json ), array( 'id' => $id ) );
	}

	/**
	 * Moves a record from one state to another. Only one request can win, which stops two people acting on it at once.
	 *
	 * @param int    $id   Record identifier.
	 * @param string $from Expected state.
	 * @param string $to   New state.
	 * @return bool Whether this request made the change.
	 */
	public static function claim( int $id, string $from, string $to ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, changed = %d WHERE id = %d AND state = %s', self::table(), $to, time(), $id, $from ) );
	}

	/**
	 * Removes a record.
	 *
	 * @param int $id Record identifier.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Records of a kind and type whose data contains some text.
	 *
	 * @param string $kind   Kind.
	 * @param string $type   Type.
	 * @param string $needle Text to look for in the stored JSON.
	 * @return object[]
	 */
	public static function containing( string $kind, string $type, string $needle ): array {
		global $wpdb;
		self::install();
		return array_map(
			array( self::class, 'decode' ),
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s AND type = %s AND data LIKE %s ORDER BY id DESC', self::table(), $kind, $type, '%' . $wpdb->esc_like( $needle ) . '%' ) )
		);
	}

	/**
	 * Records left part-way through a change by a request that has died.
	 *
	 * @return object[]
	 */
	public static function interrupted(): array {
		global $wpdb;
		self::install();
		return array_map(
			array( self::class, 'decode' ),
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE state <> 'ready' AND changed <= %d ORDER BY id LIMIT 50", self::table(), time() - self::STALE ) )
		);
	}
}
