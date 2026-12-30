<?php
/**
 * Storage of the activity log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * One row per event. No IP address, browser or content is stored.
 */
final class Log {

	public const MAX_ROWS = 50000;

	private const DB_OPTION  = 'lfst_activity_db';
	private const DB_VERSION = '1';

	/**
	 * Table on the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_activity';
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
			time int(10) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event varchar(40) NOT NULL,
			object varchar(191) NOT NULL DEFAULT '',
			label text NOT NULL,
			PRIMARY KEY  (id),
			KEY time (time),
			KEY event (event),
			KEY user_id (user_id)
			) {$wpdb->get_charset_collate()};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Adds an event.
	 *
	 * @param string   $event  Identifier from Recorder::events().
	 * @param string   $label  What it was about.
	 * @param string   $target Identifier of the thing, such as "post:12".
	 * @param int|null $user   Person, or null for the current one.
	 * @return void
	 */
	public static function add( string $event, string $label = '', string $target = '', ?int $user = null ): void {
		global $wpdb;
		self::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->insert(
			self::table(),
			array(
				'time'    => time(),
				'user_id' => $user ?? get_current_user_id(),
				'event'   => $event,
				'object'  => substr( $target, 0, 191 ),
				'label'   => mb_substr( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' ), 0, 500 ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Finds events, the newest first.
	 *
	 * @param array{event?: string, user?: int, search?: string, after?: int} $filter Limits.
	 * @param int                                                             $limit  Largest number of rows.
	 * @param int                                                             $offset Rows to skip.
	 * @return array{rows: array<int, array<string, string>>, total: int}
	 */
	public static function find( array $filter, int $limit, int $offset ): array {
		global $wpdb;
		self::install();
		$args  = array( self::table() );
		$where = 'FROM %i WHERE 1 = 1';
		// Only the limits in use are added, so that the database can use its indexes.
		foreach (
			array(
				' AND event = %s'    => (string) ( $filter['event'] ?? '' ),
				' AND user_id = %d'  => (int) ( $filter['user'] ?? 0 ),
				' AND time >= %d'    => (int) ( $filter['after'] ?? 0 ),
				' AND label LIKE %s' => empty( $filter['search'] ) ? '' : '%' . $wpdb->esc_like( (string) $filter['search'] ) . '%',
			) as $test => $value
		) {
			if ( $value ) {
				$where .= $test;
				$args[] = $value;
			}
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Fixed text; every value is prepared.
		return array(
			'rows'  => (array) $wpdb->get_results( $wpdb->prepare( "SELECT * {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, array( $limit, $offset ) ) ), ARRAY_A ),
			'total' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$where}", $args ) ),
		);
		// phpcs:enable
	}

	/**
	 * Deletes events older than a number of days, and the oldest ones beyond the largest number of rows.
	 *
	 * @param int $days Days to keep.
	 * @return void
	 */
	public static function cleanup( int $days ): void {
		global $wpdb;
		self::install();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table.
		$last = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', self::table(), self::MAX_ROWS ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE time < %d OR id <= %d', self::table(), time() - $days * DAY_IN_SECONDS, $last ) );
		// phpcs:enable
	}

	/**
	 * Removes the link between a person and their events.
	 *
	 * @param int $user Person.
	 * @return int Number of events.
	 */
	public static function forget( int $user ): int {
		global $wpdb;
		self::install();
		return (int) $wpdb->update( self::table(), array( 'user_id' => 0 ), array( 'user_id' => $user ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}
}
