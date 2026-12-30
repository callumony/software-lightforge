<?php
/**
 * Audit log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Stores what was checked, by whom, with which result and what happened next. Only administrators can read it.
 */
final class Log {

	/** Daily clean-up event. */
	public const CRON = 'lfst_checklist_cleanup';

	/** What can happen after an audit. */
	public const OUTCOMES = array( 'passed', 'recorded', 'overridden', 'held', 'stopped', 'missing' );

	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_checklist_db';

	/**
	 * Log table on the current site.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_checklist_log';
	}

	/**
	 * Whether the table exists. It is created on activation or when first needed.
	 *
	 * @return bool
	 */
	private static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Creates or updates the table.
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
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			post_type varchar(20) NOT NULL DEFAULT '',
			post_title text NOT NULL,
			event varchar(10) NOT NULL DEFAULT '',
			route varchar(10) NOT NULL DEFAULT '',
			outcome varchar(10) NOT NULL DEFAULT '',
			failed smallint(5) unsigned NOT NULL DEFAULT 0,
			warnings smallint(5) unsigned NOT NULL DEFAULT 0,
			reason text NOT NULL,
			results longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY created (created),
			KEY user_id (user_id),
			KEY post_id (post_id),
			KEY outcome (outcome)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Adds an entry and tells other code about it.
	 *
	 * @param \WP_Post                                                                          $post  Content that was checked.
	 * @param array                                                                             $audit Result of Auditor::run().
	 * @param array{event: string, route: string, outcome: string, reason?: string, user?: int} $about What happened.
	 * @return int Entry identifier, or 0 when it could not be saved.
	 */
	public static function add( \WP_Post $post, array $audit, array $about ): int {
		global $wpdb;
		self::install();
		$row   = array(
			'created'    => current_time( 'mysql', true ),
			'user_id'    => $about['user'] ?? get_current_user_id(),
			'post_id'    => $post->ID,
			'post_type'  => $post->post_type,
			'post_title' => Result::brief( Markup::tidy( html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 500 ),
			'event'      => $about['event'],
			'route'      => $about['route'],
			'outcome'    => $about['outcome'],
			'failed'     => $audit['failed'],
			'warnings'   => $audit['warnings'],
			'reason'     => $about['reason'] ?? '',
			'results'    => (string) wp_json_encode( $audit['checks'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ),
		);
		$saved = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id    = $saved ? (int) $wpdb->insert_id : 0;
		$entry = array( 'id' => $id ) + $row;
		unset( $entry['results'] );
		$entry['checks'] = $audit['checks'];
		/**
		 * Fires after content was audited, whether or not it was published.
		 *
		 * @param array $audit id: log entry, 0 when it could not be saved. created: UTC date and time. user_id: person,
		 *                     or 0 for an automatic change. post_id, post_type and post_title: content. event: publish,
		 *                     schedule, update or scan. route: editor, api, classic, quick, bulk, scheduled, xmlrpc,
		 *                     cli, other or scan. outcome: passed, recorded (went ahead with missing must-haves),
		 *                     overridden (published anyway by a person), held (kept as draft), stopped (the author went
		 *                     back to the editor) or missing (scan of published content). failed: must-haves missing.
		 *                     warnings: nice-to-haves missing. reason: text given for publishing anyway. checks: list
		 *                     with id, title, kind, level, status (pass, fail, skip or error), message and issues.
		 */
		do_action( 'lfst_content_audited', $entry );
		return $id;
	}

	/**
	 * Builds the conditions of a search.
	 *
	 * @param array{search?: string, outcome?: string, route?: string, user?: int, post?: int, from?: string, to?: string} $filter Filter. Dates are days in the site's time zone. user -1 means automatic changes.
	 * @return string Prepared SQL.
	 */
	private static function where( array $filter ): string {
		global $wpdb;
		$parts = array( '1 = 1' );
		if ( '' !== ( $filter['search'] ?? '' ) ) {
			$like    = '%' . $wpdb->esc_like( $filter['search'] ) . '%';
			$parts[] = $wpdb->prepare( '( post_title LIKE %s OR reason LIKE %s )', $like, $like );
		}
		foreach ( array( 'outcome', 'route' ) as $name ) {
			if ( '' !== ( $filter[ $name ] ?? '' ) ) {
				$parts[] = $wpdb->prepare( '%i = %s', $name, $filter[ $name ] );
			}
		}
		if ( ! empty( $filter['user'] ) ) {
			$parts[] = $wpdb->prepare( 'user_id = %d', max( 0, (int) $filter['user'] ) );
		}
		if ( ! empty( $filter['post'] ) ) {
			$parts[] = $wpdb->prepare( 'post_id = %d', $filter['post'] );
		}
		if ( ! empty( $filter['from'] ) ) {
			$parts[] = $wpdb->prepare( 'created >= %s', get_gmt_from_date( $filter['from'] . ' 00:00:00' ) );
		}
		if ( ! empty( $filter['to'] ) ) {
			$parts[] = $wpdb->prepare( 'created <= %s', get_gmt_from_date( $filter['to'] . ' 23:59:59' ) );
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * Lists entries, newest first.
	 *
	 * @param array $filter See where().
	 * @param int   $limit  Largest number.
	 * @param int   $before Return only entries with a lower identifier. 0 for all.
	 * @param int   $offset Entries to skip.
	 * @return array<int, array<string, mixed>>
	 */
	public static function find( array $filter, int $limit, int $before = 0, int $offset = 0 ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE ', self::table() ) . self::where( $filter ) . $wpdb->prepare( ' AND ( %d = 0 OR id < %d ) ORDER BY id DESC LIMIT %d OFFSET %d', $before, $before, $limit, $offset );
		return array_map( array( self::class, 'read' ), (array) $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Counts entries.
	 *
	 * @param array $filter See where().
	 * @return int
	 */
	public static function count( array $filter ): int {
		global $wpdb;
		return self::installed() ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ', self::table() ) . self::where( $filter ) ) : 0; // phpcs:ignore WordPress.DB
	}

	/**
	 * Reads one entry.
	 *
	 * @param int $id Entry.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = self::installed() ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_array( $row ) ? self::read( $row ) : null;
	}

	/**
	 * Converts a database row.
	 *
	 * @param array<string, string> $row Row.
	 * @return array<string, mixed>
	 */
	private static function read( array $row ): array {
		foreach ( array( 'id', 'user_id', 'post_id', 'failed', 'warnings' ) as $name ) {
			$row[ $name ] = (int) $row[ $name ];
		}
		$checks = json_decode( $row['results'], true );
		unset( $row['results'] );
		$row['checks'] = is_array( $checks ) ? $checks : array();
		return $row;
	}

	/**
	 * People who appear in the log.
	 *
	 * @return int[]
	 */
	public static function users(): array {
		global $wpdb;
		return self::installed() ? array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i LIMIT 500', self::table() ) ) ) : array(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Removes a person from the log. What was checked, and when, stays.
	 *
	 * @param int $user_id Person.
	 * @return int Number of entries changed.
	 */
	public static function forget( int $user_id ): int {
		global $wpdb;
		return self::installed() && $user_id ? (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET user_id = 0, reason = '' WHERE user_id = %d", self::table(), $user_id ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Deletes entries older than the retention period.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		global $wpdb;
		if ( self::installed() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - (int) Checklist::settings()['log_days'] * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Schedules the daily clean-up.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Names of outcomes.
	 *
	 * @return array<string, string>
	 */
	public static function outcomes(): array {
		return array(
			'passed'     => __( 'Passed', 'liteforge-site-tools' ),
			'recorded'   => __( 'Went ahead, must-haves missing', 'liteforge-site-tools' ),
			'overridden' => __( 'Published anyway', 'liteforge-site-tools' ),
			'held'       => __( 'Kept as draft', 'liteforge-site-tools' ),
			'stopped'    => __( 'Stopped, author was asked', 'liteforge-site-tools' ),
			'missing'    => __( 'Must-haves missing', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Names of ways to publish.
	 *
	 * @return array<string, string>
	 */
	public static function routes(): array {
		return array(
			'editor'    => __( 'Block editor', 'liteforge-site-tools' ),
			'classic'   => __( 'Classic editor', 'liteforge-site-tools' ),
			'quick'     => __( 'Quick Edit', 'liteforge-site-tools' ),
			'bulk'      => __( 'Bulk edit', 'liteforge-site-tools' ),
			'scheduled' => __( 'Scheduled content going live', 'liteforge-site-tools' ),
			'api'       => __( 'Apps and services (REST API)', 'liteforge-site-tools' ),
			'xmlrpc'    => __( 'Older apps (XML-RPC)', 'liteforge-site-tools' ),
			'cli'       => __( 'Command line (WP-CLI)', 'liteforge-site-tools' ),
			'other'     => __( 'Plugins and theme setup', 'liteforge-site-tools' ),
			'scan'      => __( 'Check of published content', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Names of events.
	 *
	 * @return array<string, string>
	 */
	public static function events(): array {
		return array(
			'publish'  => __( 'Publish', 'liteforge-site-tools' ),
			'schedule' => __( 'Schedule', 'liteforge-site-tools' ),
			'update'   => __( 'Update', 'liteforge-site-tools' ),
			'scan'     => __( 'Check', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Name of a person in the log.
	 *
	 * @param int $user_id Person.
	 * @return string
	 */
	public static function person( int $user_id ): string {
		if ( ! $user_id ) {
			return __( 'Automatic or removed', 'liteforge-site-tools' );
		}
		$user = get_userdata( $user_id );
		/* translators: %d: number of a user account. */
		return $user ? $user->display_name : sprintf( __( 'Deleted user %d', 'liteforge-site-tools' ), $user_id );
	}
}
