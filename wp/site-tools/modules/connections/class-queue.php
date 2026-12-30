<?php
/**
 * Background delivery.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps messages for other services until they are delivered, so a slow or broken service never delays a visitor.
 *
 * Waiting messages are encrypted and are removed when they are delivered, refused or out of attempts.
 */
final class Queue {

	public const CRON = 'lfst_connections_run';

	private const VERSION    = '1';
	private const OPTION     = 'lfst_connections_db';
	private const LOG        = 'lfst_connections_log';
	private const LAST       = 'lfst_connections_last';
	private const LOG_SIZE   = 50;
	private const MAX_JOBS   = 500;
	private const RUN_TIME   = 20;
	private const CLAIM_TIME = 120;
	private const MAX_AGE    = 2 * DAY_IN_SECONDS;

	/**
	 * Seconds to wait after each failed attempt. The message is given up after the last one.
	 */
	private const DELAYS = array( 60, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS );

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_connection_jobs';
	}

	/**
	 * Creates the table when it is missing.
	 *
	 * @return void
	 */
	private static function install(): void {
		global $wpdb;
		if ( self::VERSION === get_option( self::OPTION ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			service varchar(32) NOT NULL,
			payload longtext NOT NULL,
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			due bigint(20) unsigned NOT NULL,
			created bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			KEY due (due)
			) {$wpdb->get_charset_collate()};"
		);
		update_option( self::OPTION, self::VERSION, false );
	}

	/**
	 * Adds a message.
	 *
	 * @param string               $service Service identifier.
	 * @param array<string, mixed> $payload Data for the service.
	 * @return void
	 */
	public static function add( string $service, array $payload ): void {
		global $wpdb;
		self::install();
		$table = self::table();
		// phpcs:disable WordPress.DB
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) >= self::MAX_JOBS ) {
			self::log( $service, 'full' );
			return;
		}
		$saved = $wpdb->insert(
			$table,
			array(
				'service' => $service,
				'payload' => Vault::seal( (string) wp_json_encode( $payload ), "job:{$service}" ),
				'due'     => time(),
				'created' => time(),
			),
			array( '%s', '%s', '%d', '%d' )
		);
		// phpcs:enable
		if ( ! $saved ) {
			self::log( $service, 'storage' );
			return;
		}
		self::schedule( time() );
	}

	/**
	 * Makes sure the next run is planned.
	 *
	 * @param int $when Time of the run.
	 * @return void
	 */
	private static function schedule( int $when ): void {
		$next = wp_next_scheduled( self::CRON );
		if ( $next && $next <= $when ) {
			return;
		}
		wp_clear_scheduled_hook( self::CRON );
		wp_schedule_single_event( $when, self::CRON );
	}

	/**
	 * Plans a run when messages are waiting without one, for example after the feature was off for a while.
	 *
	 * @return void
	 */
	public static function resume(): void {
		global $wpdb;
		if ( self::VERSION !== get_option( self::OPTION ) ) {
			return;
		}
		$due = $wpdb->get_var( 'SELECT MIN(due) FROM ' . self::table() ); // phpcs:ignore WordPress.DB
		if ( null !== $due ) {
			self::schedule( max( time(), (int) $due ) );
		}
	}

	/**
	 * Delivers waiting messages.
	 *
	 * @return void
	 */
	public static function run(): void {
		global $wpdb;
		if ( self::VERSION !== get_option( self::OPTION ) ) {
			return;
		}
		$table = self::table();
		$end   = time() + self::RUN_TIME;
		// phpcs:disable WordPress.DB
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, service FROM {$table} WHERE created < %d", time() - self::MAX_AGE ) ) as $old ) {
			$wpdb->delete( $table, array( 'id' => $old->id ) );
			self::log( $old->service, 'expired' );
		}
		while ( time() < $end ) {
			$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE due <= %d ORDER BY due, id LIMIT 1", time() ) );
			if ( ! $job ) {
				break;
			}
			// Counting the attempt first keeps the number of attempts bounded even when PHP stops half way.
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET due = %d, attempts = attempts + 1 WHERE id = %d AND due = %d AND attempts = %d", time() + self::CLAIM_TIME, $job->id, $job->due, $job->attempts ) );
			if ( $claimed ) {
				self::attempt( $job, (int) $job->attempts + 1 );
			}
		}
		// phpcs:enable
		self::resume();
	}

	/**
	 * Tries to deliver one claimed message.
	 *
	 * @param object $job     Row.
	 * @param int    $attempt Number of this attempt, from 1.
	 * @return void
	 */
	private static function attempt( object $job, int $attempt ): void {
		global $wpdb;
		$payload = json_decode( (string) Vault::open( $job->payload, "job:{$job->service}" ), true );
		if ( $attempt > count( self::DELAYS ) + 1 ) {
			$result = array( 'code' => 'interrupted' );
		} elseif ( ! is_array( $payload ) ) {
			$result = array( 'code' => 'unreadable' );
		} else {
			try {
				$result = Services::send( $job->service, $payload );
			} catch ( \Throwable $error ) {
				$result = array( 'code' => 'internal' );
			}
		}
		// phpcs:disable WordPress.DB
		if ( true === $result ) {
			$wpdb->delete( self::table(), array( 'id' => $job->id ) );
			$last                  = (array) get_option( self::LAST, array() );
			$last[ $job->service ] = time();
			update_option( self::LAST, $last, false );
			return;
		}
		$again = ! empty( $result['retry'] ) && $attempt <= count( self::DELAYS );
		self::log( $job->service, $result['code'], $result['status'] ?? 0, $result['detail'] ?? '', $again );
		if ( $again ) {
			$wpdb->update( self::table(), array( 'due' => time() + max( self::DELAYS[ $attempt - 1 ], $result['retry_after'] ?? 0 ) ), array( 'id' => $job->id ) );
		} else {
			$wpdb->delete( self::table(), array( 'id' => $job->id ) );
		}
		// phpcs:enable
	}

	/**
	 * Deletes everything waiting for a service and the time of its last delivery.
	 *
	 * @param string $service Service identifier.
	 * @return void
	 */
	public static function forget( string $service ): void {
		global $wpdb;
		if ( self::VERSION === get_option( self::OPTION ) ) {
			$wpdb->delete( self::table(), array( 'service' => $service ) ); // phpcs:ignore WordPress.DB
		}
		update_option( self::LAST, array_diff_key( (array) get_option( self::LAST, array() ), array( $service => 0 ) ), false );
	}

	/**
	 * Records a problem. Callers pass codes only, never text from a visitor or from a service's reply.
	 *
	 * @param string $service Service identifier.
	 * @param string $code    Outcome code, see Status::problem().
	 * @param int    $status  HTTP status, or 0.
	 * @param string $detail  Extra code, such as the reason named by the service.
	 * @param bool   $again   Whether another attempt follows.
	 * @return void
	 */
	public static function log( string $service, string $code, int $status = 0, string $detail = '', bool $again = false ): void {
		$log = self::entries();
		array_unshift( $log, compact( 'service', 'code', 'status', 'detail', 'again' ) + array( 'time' => time() ) );
		update_option( self::LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	/**
	 * Recorded problems, newest first.
	 *
	 * @return array<int, array{service: string, code: string, status: int, detail: string, again: bool, time: int}>
	 */
	public static function entries(): array {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Empties the log.
	 *
	 * @return void
	 */
	public static function clear_log(): void {
		delete_option( self::LOG );
	}

	/**
	 * Waiting messages and the time of the last delivery, per service.
	 *
	 * @return array<string, array{waiting: int, last: int}>
	 */
	public static function summary(): array {
		global $wpdb;
		$result = array();
		foreach ( (array) get_option( self::LAST, array() ) as $service => $time ) {
			$result[ $service ] = array(
				'waiting' => 0,
				'last'    => (int) $time,
			);
		}
		if ( self::VERSION === get_option( self::OPTION ) ) {
			foreach ( $wpdb->get_results( 'SELECT service, COUNT(*) AS total FROM ' . self::table() . ' GROUP BY service' ) as $row ) { // phpcs:ignore WordPress.DB
				$result[ $row->service ] = array(
					'waiting' => (int) $row->total,
					'last'    => $result[ $row->service ]['last'] ?? 0,
				);
			}
		}
		return $result;
	}
}
