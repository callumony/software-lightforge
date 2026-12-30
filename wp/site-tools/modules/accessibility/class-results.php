<?php
/**
 * Stored results.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the latest result of every page in its own table, so that visitors' requests never load them.
 */
final class Results {

	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_accessibility_db';

	/** Reasons why a page could not be checked. */
	public const TROUBLES = array( 'timeout', 'blocked', 'moved', 'script', 'failed' );

	/**
	 * Results table on the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_accessibility';
	}

	/**
	 * Creates the table when it does not exist yet.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::DB_VERSION === get_option( self::DB_OPTION ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			target bigint(20) unsigned NOT NULL,
			checked bigint(20) unsigned NOT NULL DEFAULT 0,
			tried bigint(20) unsigned NOT NULL DEFAULT 0,
			trouble varchar(20) NOT NULL DEFAULT '',
			page_stamp datetime DEFAULT NULL,
			design_stamp char(32) NOT NULL DEFAULT '',
			problems smallint(5) unsigned NOT NULL DEFAULT 0,
			reviews smallint(5) unsigned NOT NULL DEFAULT 0,
			rules text NOT NULL,
			result longtext NOT NULL,
			PRIMARY KEY  (target)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Stores a finished check and replaces the earlier one.
	 *
	 * @param int                                        $target Post, or 0 for a home page that lists the latest posts.
	 * @param array{page: string, design: string}        $stamps What the page looked like when it was checked.
	 * @param array{problems: array[], reviews: array[]} $found  Findings, already validated.
	 * @return bool Whether it was saved.
	 */
	public static function save( int $target, array $stamps, array $found ): bool {
		global $wpdb;
		self::install();
		$row   = array(
			'target'       => $target,
			'checked'      => time(),
			'tried'        => time(),
			'trouble'      => '',
			'page_stamp'   => '' === $stamps['page'] ? null : $stamps['page'],
			'design_stamp' => $stamps['design'],
			'problems'     => count( $found['problems'] ),
			'reviews'      => count( $found['reviews'] ),
			'rules'        => implode( ',', array_unique( array_column( $found['problems'], 'rule' ) ) ),
			'result'       => (string) wp_json_encode( $found, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ),
		);
		$saved = false !== $wpdb->replace( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		if ( $saved ) {
			/**
			 * Fires after the accessibility checker has stored the result of a page.
			 *
			 * @param int $target   Post, or 0 for a home page that lists the latest posts.
			 * @param int $problems Kinds of problem found on the page.
			 * @param int $reviews  Kinds of finding that a person has to judge.
			 */
			do_action( 'lfst_accessibility_checked', $target, $row['problems'], $row['reviews'] );
		}
		return $saved;
	}

	/**
	 * Records that a page could not be checked. An earlier result stays.
	 *
	 * @param int    $target  Post, or 0 for a home page that lists the latest posts.
	 * @param string $trouble One of TROUBLES.
	 * @return bool Whether it was saved.
	 */
	public static function save_trouble( int $target, string $trouble ): bool {
		global $wpdb;
		self::install();
		$table = self::table();
		// phpcs:ignore WordPress.DB -- Own table, and its name cannot be a placeholder.
		return false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} ( target, tried, trouble, rules, result ) VALUES ( %d, %d, %s, '', '' ) ON DUPLICATE KEY UPDATE tried = VALUES( tried ), trouble = VALUES( trouble )", $target, time(), $trouble ) );
	}

	/**
	 * Findings of one page.
	 *
	 * @param int $target Post, or 0 for a home page that lists the latest posts.
	 * @return array{problems: array[], reviews: array[]}|null Null when the page has not been checked.
	 */
	public static function get( int $target ): ?array {
		global $wpdb;
		self::install();
		$table = self::table();
		// phpcs:ignore WordPress.DB -- Own table, and its name cannot be a placeholder.
		$found = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT result FROM {$table} WHERE target = %d AND checked > 0", $target ) ), true );
		return is_array( $found ) ? array(
			'problems' => (array) ( $found['problems'] ?? array() ),
			'reviews'  => (array) ( $found['reviews'] ?? array() ),
		) : null;
	}

	/**
	 * Removes the result of a page that was deleted.
	 *
	 * @param int $target Post.
	 * @return void
	 */
	public static function forget( $target ): void {
		global $wpdb;
		if ( self::DB_VERSION === get_option( self::DB_OPTION ) ) {
			$wpdb->delete( self::table(), array( 'target' => (int) $target ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		}
	}

	/**
	 * What the stored results say about all published pages.
	 *
	 * @return array{total: int, checked: int, failing: int, reviewing: int, stale: int, troubled: int, first: int, last: int, rules: array<string, int>} Numbers of pages, times of the oldest and newest check, and pages for each rule.
	 */
	public static function summary(): array {
		global $wpdb;
		self::install();
		$from   = Pages::from();
		$design = Pages::design_stamp();
		// phpcs:disable WordPress.DB -- The FROM part is prepared in Pages::from().
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT( * ) AS total, SUM( r.checked > 0 ) AS checked, SUM( r.checked > 0 AND r.problems > 0 ) AS failing, SUM( r.checked > 0 AND r.reviews > 0 ) AS reviewing, SUM( r.checked > 0 AND ( r.page_stamp <> p.post_modified_gmt OR r.design_stamp <> %s ) ) AS stale, SUM( r.trouble <> '' ) AS troubled, MIN( NULLIF( r.checked, 0 ) ) AS first, MAX( r.checked ) AS last {$from}", $design ), ARRAY_A );
		$lists = $wpdb->get_col( "SELECT r.rules {$from} AND r.checked > 0 AND r.problems > 0" );
		// phpcs:enable
		$rules = array_count_values( array_merge( ...array_map( static fn( $names ): array => array_filter( explode( ',', (string) $names ) ), $lists ) ) );
		arsort( $rules );
		return array_map( 'intval', (array) $row ) + array(
			'total'     => 0,
			'checked'   => 0,
			'failing'   => 0,
			'reviewing' => 0,
			'stale'     => 0,
			'troubled'  => 0,
			'first'     => 0,
			'last'      => 0,
			'rules'     => $rules,
		);
	}
}
