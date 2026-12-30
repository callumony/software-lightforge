<?php
/**
 * Mail log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Follows each message and, when the owner wants it, records what became of it. The text of a message is never read.
 */
final class Log {

	public const CRON     = 'lfst_mail_cleanup';
	public const MAX_ROWS = 5000;

	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_mail_db';
	private const BATCH      = 1000;
	private const BATCHES    = 5;

	/**
	 * Messages being sent, the innermost last. A plugin can send one message while another is on its way.
	 *
	 * @var int[] Row identifiers, 0 when the log is off.
	 */
	private static array $open = array();

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'wp_mail', array( self::class, 'begin' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', array( self::class, 'taken_over' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( self::class, 'succeeded' ), 0 );
		add_action( 'wp_mail_failed', array( self::class, 'failed' ), 0 );
	}

	/**
	 * Log table on the current site.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_mail_log';
	}

	/**
	 * Whether the table exists. It is created with the first entry.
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
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			sent_at datetime NOT NULL,
			recipient varchar(255) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			source varchar(191) NOT NULL DEFAULT '',
			caller varchar(191) NOT NULL DEFAULT '',
			result varchar(10) NOT NULL DEFAULT 'open',
			error text NOT NULL,
			PRIMARY KEY  (id),
			KEY sent_at (sent_at),
			KEY result (result)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Shortens an email address so it cannot be used, but can still be recognised by someone who knows it.
	 *
	 * @param string $address Address, with or without a name.
	 * @return string Such as j•••@example.com.
	 */
	public static function mask( string $address ): string {
		$address = trim( preg_match( '/<([^<>]+)>\s*$/', $address, $match ) ? $match[1] : $address );
		$at      = strrpos( $address, '@' );
		if ( ! $at ) {
			return '•••';
		}
		return ( $at > 1 ? mb_substr( $address, 0, 1 ) : '' ) . '•••' . substr( $address, $at );
	}

	/**
	 * Shortens every email address in a text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_all( string $text ): string {
		return (string) preg_replace_callback( '/[^\s<>"\'(),:;=@\[\]]+@[^\s<>"\'(),:;=@\[\]]+/u', static fn( array $found ): string => self::mask( $found[0] ), $text );
	}

	/**
	 * Notes that a message is about to be sent. The entry is written now, so a message that never gets an answer, for
	 * example because PHP stopped, still shows up.
	 *
	 * @param mixed $message Arguments of wp_mail().
	 * @return mixed The same arguments.
	 */
	public static function begin( $message ) {
		$row = 0;
		if ( Mail::settings()['log'] && is_array( $message ) ) {
			global $wpdb;
			self::install();
			$to                    = $message['to'] ?? '';
			$to                    = array_values( array_filter( array_map( 'trim', is_array( $to ) ? array_map( 'strval', $to ) : explode( ',', (string) $to ) ) ) );
			$recipient             = implode( ', ', array_map( array( self::class, 'mask' ), array_slice( $to, 0, 3 ) ) ) . ( count( $to ) > 3 ? ' +' . ( count( $to ) - 3 ) : '' );
			$subject               = self::mask_all( sanitize_text_field( wp_scrub_utf8( (string) ( $message['subject'] ?? '' ) ) ) );
			list( $source, $caller ) = Source::caller();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				self::table(),
				array(
					'sent_at'   => current_time( 'mysql', true ),
					'recipient' => mb_substr( $recipient, 0, 255 ),
					'subject'   => mb_substr( $subject, 0, 255 ),
					'source'    => mb_substr( $source, 0, 191 ),
					'caller'    => mb_substr( $caller, 0, 191 ),
					'error'     => '',
				)
			);
			$row = (int) $wpdb->insert_id;
			// Keeps the table small on sites where scheduled tasks do not run.
			if ( 0 === $row % 100 ) {
				self::cleanup();
			}
		}
		self::$open[] = $row;
		return $message;
	}

	/**
	 * Writes the result of the innermost message.
	 *
	 * @param string $result Result: sent, handed (to another plugin) or failed.
	 * @param string $error  Explanation of a failure.
	 * @return void
	 */
	private static function finish( string $result, string $error = '' ): void {
		// Some mail plugins report the same failure twice.
		if ( ! self::$open ) {
			return;
		}
		$row = array_pop( self::$open );
		if ( $row ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				self::table(),
				array(
					'result' => $result,
					'error'  => $error,
				),
				array( 'id' => $row )
			);
		}
		if ( 'failed' === $result ) {
			Failures::add( $error );
		}
	}

	/**
	 * Records a message that another plugin handles by itself.
	 *
	 * @param mixed $result Null, or the result when a plugin has taken the message.
	 * @return mixed The same result.
	 */
	public static function taken_over( $result ) {
		if ( null !== $result ) {
			self::finish( $result ? 'handed' : 'failed', $result ? '' : __( 'Another plugin took this message over and reported that it was not sent. Check the settings of that plugin.', 'liteforge-site-tools' ) );
		}
		return $result;
	}

	/**
	 * Records a message that was accepted.
	 *
	 * @return void
	 */
	public static function succeeded(): void {
		self::finish( 'sent' );
	}

	/**
	 * Records a message that failed.
	 *
	 * @param mixed $error Error with the reason.
	 * @return void
	 */
	public static function failed( $error ): void {
		$why = Explain::error( $error instanceof \WP_Error ? $error : new \WP_Error( 'unknown', '' ), Mail::settings() );
		self::finish( 'failed', $why['text'] . ( '' === $why['reply'] ? '' : "\n" . $why['reply'] ) );
	}

	/**
	 * Earliest time that is kept.
	 *
	 * @return string UTC date and time.
	 */
	private static function cutoff(): string {
		return gmdate( 'Y-m-d H:i:s', time() - Mail::settings()['log_days'] * DAY_IN_SECONDS );
	}

	/**
	 * Reads entries within the retention period, newest first.
	 *
	 * @param string $result Result to look for, or an empty string for all.
	 * @param int    $limit  Largest number of rows.
	 * @param int    $offset Rows to skip.
	 * @return array{rows: array<int, array<string, string>>, total: int}
	 */
	public static function find( string $result, int $limit, int $offset ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		return array(
			'rows'  => (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE sent_at >= %s AND ( '' = %s OR result = %s ) ORDER BY id DESC LIMIT %d OFFSET %d", self::table(), self::cutoff(), $result, $result, $limit, $offset ), ARRAY_A ),
			'total' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE sent_at >= %s AND ( '' = %s OR result = %s )", self::table(), self::cutoff(), $result, $result ) ),
		);
		// phpcs:enable
	}

	/**
	 * Deletes every entry.
	 *
	 * @return void
	 */
	public static function clear(): void {
		global $wpdb;
		if ( self::installed() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Deletes old entries in limited steps, and comes back soon when there is more to do.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$last = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', self::table(), self::MAX_ROWS ) );
		for ( $i = 0; $i < self::BATCHES; $i++ ) {
			$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE sent_at < %s OR id <= %d ORDER BY id LIMIT %d', self::table(), self::cutoff(), $last, self::BATCH ) );
			if ( $deleted < self::BATCH ) {
				return;
			}
		}
		// phpcs:enable
		wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CRON );
	}

	/**
	 * Schedules the daily clean-up as long as there is something to clean up.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( self::installed() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}
}
