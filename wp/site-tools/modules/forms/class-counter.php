<?php
/**
 * Atomic expiring counters.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Counts events in the options table, using the layout of a transient so WordPress deletes expired rows.
 *
 * The transient functions read and then write, which lets parallel requests slip past a limit. One SQL statement
 * does not. Callers put the period in the key, so an expired row is never read again.
 */
final class Counter {

	/**
	 * Adds one to a counter.
	 *
	 * @param string $key Unique key.
	 * @param int    $ttl Seconds after which the row may be deleted.
	 * @return int New count.
	 */
	public static function hit( string $key, int $ttl ): int {
		global $wpdb;
		$name = self::name( $key );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(option_value + 1)", '_transient_' . $name ) );
		$count = 1 === $wpdb->rows_affected ? 1 : (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		if ( 1 === $count ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'off')", '_transient_timeout_' . $name, time() + $ttl ) );
		}
		// phpcs:enable
		return $count;
	}

	/**
	 * Resets a counter.
	 *
	 * @param string $key Unique key.
	 * @return void
	 */
	public static function clear( string $key ): void {
		global $wpdb;
		$name = self::name( $key );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", '_transient_' . $name, '_transient_timeout_' . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Row name for a key. The keyed hash keeps network addresses out of the database.
	 *
	 * @param string $key Unique key.
	 * @return string
	 */
	private static function name( string $key ): string {
		return 'lfst_form_' . substr( hash_hmac( 'sha256', $key, wp_salt( 'nonce' ) ), 0, 40 );
	}
}
