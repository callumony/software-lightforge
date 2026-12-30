<?php
/**
 * Request counts.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Counts requests and tokens for each person and month. Texts and answers are never stored.
 */
final class Usage {

	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_ai_db';

	/** Months that are kept, including the current one. */
	private const MONTHS = 13;

	/**
	 * Table on the current site.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_ai_usage';
	}

	/**
	 * Whether the table exists. It is created with the first request.
	 *
	 * @return bool
	 */
	private static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Creates the table.
	 *
	 * @return void
	 */
	private static function install(): void {
		global $wpdb;
		if ( self::installed() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			month char(7) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			requests int(10) unsigned NOT NULL DEFAULT 0,
			input_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			output_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (month,user_id)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Current month in the time zone of the site.
	 *
	 * @return string Year and month, such as 2026-12.
	 */
	private static function month(): string {
		return wp_date( 'Y-m' );
	}

	/**
	 * Counts a request before it is sent, so that several at the same time cannot pass the limit together.
	 *
	 * @return bool False when the monthly limit has been reached. Nothing is counted then.
	 */
	public static function reserve(): bool {
		global $wpdb;
		self::install();
		$rows = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i ( month, user_id, requests ) VALUES ( %s, %d, 1 ) ON DUPLICATE KEY UPDATE requests = requests + 1', self::table(), self::month(), get_current_user_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		if ( ! $rows ) {
			// Without a count the limit cannot be kept.
			return false;
		}
		if ( 1 === $rows ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE month < %s', self::table(), wp_date( 'Y-m', strtotime( 'first day of -' . ( self::MONTHS - 1 ) . ' months' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		}
		if ( self::this_month() > Ai::settings()['monthly_limit'] ) {
			self::release();
			return false;
		}
		return true;
	}

	/**
	 * Takes back a counted request that was never sent.
	 *
	 * @return void
	 */
	public static function release(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET requests = requests - 1 WHERE month = %s AND user_id = %d AND requests > 0', self::table(), self::month(), get_current_user_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}

	/**
	 * Adds the tokens the provider reported.
	 *
	 * @param int $input  Tokens that were sent.
	 * @param int $output Tokens of the answer, including thinking.
	 * @return void
	 */
	public static function add_tokens( int $input, int $output ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET input_tokens = input_tokens + %d, output_tokens = output_tokens + %d WHERE month = %s AND user_id = %d', self::table(), $input, $output, self::month(), get_current_user_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}

	/**
	 * Requests of everyone in the current month.
	 *
	 * @return int
	 */
	public static function this_month(): int {
		global $wpdb;
		return self::installed() ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM( requests ) FROM %i WHERE month = %s', self::table(), self::month() ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}

	/**
	 * Counts for the settings screen, newest month first.
	 *
	 * @return array<int, array{month: string, name: string, requests: int, input: int, output: int}>
	 */
	public static function report(): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE requests > 0 ORDER BY month DESC, requests DESC LIMIT 500', self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		cache_users( array_map( 'intval', array_column( $rows, 'user_id' ) ) );
		return array_map(
			static function ( array $row ): array {
				$user = get_userdata( (int) $row['user_id'] );
				return array(
					'month'    => wp_date( 'F Y', strtotime( $row['month'] . '-15' ) ),
					'name'     => $user ? $user->display_name : __( 'Scheduled tasks and deleted users', 'liteforge-site-tools' ),
					'requests' => (int) $row['requests'],
					'input'    => (int) $row['input_tokens'],
					'output'   => (int) $row['output_tokens'],
				);
			},
			$rows
		);
	}

	/**
	 * Removes the link to a deleted user. The numbers stay, because the monthly limit depends on them.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	public static function forget_user( $user_id ): void {
		global $wpdb;
		if ( ! $user_id || ! self::installed() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i ( month, user_id, requests, input_tokens, output_tokens ) SELECT month, 0, requests, input_tokens, output_tokens FROM %i AS old WHERE old.user_id = %d ON DUPLICATE KEY UPDATE requests = %i.requests + old.requests, input_tokens = %i.input_tokens + old.input_tokens, output_tokens = %i.output_tokens + old.output_tokens', self::table(), self::table(), $user_id, self::table(), self::table(), self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->delete( self::table(), array( 'user_id' => $user_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}
}
