<?php
/**
 * Runs scans in short steps.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Starts, continues and finishes scans, from the admin screen or from WP-Cron.
 */
final class Scanner {

	public const DAILY = 'lfst_security_daily';
	public const STEP  = 'lfst_security_step';

	private const RESULTS = 'lfst_security_findings';
	private const IGNORED = 'lfst_security_ignored';
	private const LOCK    = 'lfst_security_lock';
	private const SECONDS = 6.0;
	private const GIVE_UP = 5;

	/**
	 * Checks in order, with their share of the progress bar.
	 *
	 * @var array<string, array{class-string, int}>
	 */
	private const PHASES = array(
		'core'      => array( Check_Core::class, 25 ),
		'theme'     => array( Check_Theme::class, 5 ),
		'code'      => array( Check_Code::class, 50 ),
		'content'   => array( Check_Content::class, 5 ),
		'data'      => array( Check_Data::class, 5 ),
		'config'    => array( Check_Config::class, 5 ),
		'leftovers' => array( Check_Leftovers::class, 5 ),
	);

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::DAILY, array( self::class, 'daily' ) );
		add_action( self::STEP, array( self::class, 'continue_in_background' ) );
		add_action( 'init', array( self::class, 'schedule' ), 20 );
	}

	/**
	 * Keeps the daily event in line with the setting.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::DAILY );
		$want = Security::settings()['scan_daily'];
		if ( $want && ! $next ) {
			// Spread sites on one server over the day.
			wp_schedule_event( time() + wp_rand( HOUR_IN_SECONDS, DAY_IN_SECONDS ), 'daily', self::DAILY );
		} elseif ( ! $want && $next ) {
			wp_clear_scheduled_hook( self::DAILY );
		}
	}

	/**
	 * Removes both events.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::DAILY );
		wp_clear_scheduled_hook( self::STEP );
	}

	/**
	 * Starts the daily scan.
	 *
	 * @return void
	 */
	public static function daily(): void {
		self::start( 'schedule' );
		self::step();
	}

	/**
	 * Continues a scan when the admin screen is closed.
	 *
	 * @return void
	 */
	public static function continue_in_background(): void {
		self::step();
	}

	/**
	 * Starts a scan, unless one is running.
	 *
	 * @param string $trigger manual or schedule.
	 * @return void
	 */
	public static function start( string $trigger ): void {
		$scan = Scan::load();
		if ( $scan && 'running' === $scan->state['status'] && $scan->state['updated'] > time() - HOUR_IN_SECONDS ) {
			return;
		}
		$scan        = Scan::create( $trigger );
		$scan->notes = array( 'names' => Check_Leftovers::candidates() );
		$scan->save();
		self::schedule_step();
	}

	/**
	 * Stops the running scan. The results of the last finished scan stay.
	 *
	 * @return void
	 */
	public static function stop(): void {
		$scan = Scan::load();
		if ( $scan && 'running' === $scan->state['status'] ) {
			self::finish( $scan, 'stopped' );
		}
	}

	/**
	 * Plans the next background step.
	 *
	 * @return void
	 */
	private static function schedule_step(): void {
		if ( ! wp_next_scheduled( self::STEP ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP );
		}
	}

	/**
	 * Does a few seconds of work.
	 *
	 * @return void
	 */
	public static function step(): void {
		if ( ! self::lock() ) {
			return;
		}
		$scan = Scan::load();
		if ( ! $scan || 'running' !== $scan->state['status'] ) {
			self::unlock();
			return;
		}
		if ( ++$scan->state['tries'] > self::GIVE_UP ) {
			self::finish( $scan, 'failed' );
			self::unlock();
			return;
		}
		$scan->save();
		self::schedule_step();
		$scan->busy = true;
		register_shutdown_function(
			static function () use ( $scan ) {
				if ( $scan->busy ) {
					self::after_crash( $scan );
				}
			}
		);
		self::run( $scan, new Clock( self::SECONDS ) );
		$scan->busy = false;
		self::unlock();
	}

	/**
	 * Runs checks until the time is up.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return void
	 */
	private static function run( Scan $scan, Clock $clock ): void {
		$ids = array_keys( self::PHASES );
		do {
			$id    = $ids[ $scan->state['phase'] ];
			$check = self::PHASES[ $id ][0];
			$ended = $check::run( $scan, $clock );
			if ( $ended ) {
				++$scan->state['phase'];
				$scan->cursor = array();
			}
			$scan->state['progress'] = max( $scan->state['progress'], self::progress( $scan, $ids ) );
		} while ( isset( $ids[ $scan->state['phase'] ] ) && ! $clock->over() );
		$scan->state['tries'] = 0;
		if ( isset( $ids[ $scan->state['phase'] ] ) ) {
			// Someone may have pressed Stop while this step was running.
			wp_cache_delete( 'lfst_security_scan', 'options' );
			$stored = Scan::load();
			if ( $stored && $stored->state['id'] === $scan->state['id'] && 'running' === $stored->state['status'] ) {
				$scan->save();
			}
			return;
		}
		self::finish( $scan, 'done' );
	}

	/**
	 * Progress in percent.
	 *
	 * @param Scan     $scan Scan.
	 * @param string[] $ids  Check identifiers.
	 * @return float
	 */
	private static function progress( Scan $scan, array $ids ): float {
		$total = 0.0;
		foreach ( $ids as $i => $id ) {
			$share = self::PHASES[ $id ][1];
			if ( $i < $scan->state['phase'] ) {
				$total += $share;
			} elseif ( $i === $scan->state['phase'] && isset( $scan->cursor['walk'] ) ) {
				$total += $share * Files::progress( $scan->cursor['walk'] );
			}
		}
		return round( $total, 1 );
	}

	/**
	 * Notes the file that stopped PHP so that the next step passes over it.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function after_crash( Scan $scan ): void {
		if ( '' !== $scan->current ) {
			$scan->state['skip'][] = $scan->current;
			$scan->state['tries']  = 0;
		}
		$scan->save();
		self::unlock();
	}

	/**
	 * Ends a scan. Only a complete scan replaces the earlier results.
	 *
	 * @param Scan   $scan   Scan.
	 * @param string $status done, stopped or failed.
	 * @return void
	 */
	private static function finish( Scan $scan, string $status ): void {
		wp_clear_scheduled_hook( self::STEP );
		$scan->state['status']   = $status;
		$scan->state['finished'] = time();
		$before                  = self::results();
		$scan->save();
		if ( 'done' !== $status ) {
			return;
		}
		$found = array();
		foreach ( $scan->found as $id => $finding ) {
			$finding['first'] = $before['found'][ $id ]['first'] ?? time();
			$found[ $id ]     = $finding;
		}
		update_option(
			self::RESULTS,
			array(
				'finished' => time(),
				'started'  => $scan->state['started'],
				'trigger'  => $scan->state['trigger'],
				'checks'   => $scan->state['checks'],
				'skipped'  => count( $scan->state['skip'] ),
				'more'     => array_filter( array_map( static fn( $m ) => $m['left'] ?? 0, $scan->state['more'] ) ),
				'found'    => $found,
			),
			false
		);
		$ignored = self::ignored();
		foreach ( array_diff_key( $found, $before['found'], $ignored ) as $id => $finding ) {
			/**
			 * Fires once for each new finding, after a scan has finished. Ignored findings are left out.
			 *
			 * @param array<string, mixed> $finding Identifier, code, group, severity, confidence, title and place.
			 */
			do_action( 'lfst_security_finding', Messages::summary( $id, $finding ) );
		}
	}

	/**
	 * Results of the last complete scan.
	 *
	 * @return array{finished: int, started: int, trigger: string, checks: array, skipped: int, more: array<string, int>, found: array<string, array<string, mixed>>}
	 */
	public static function results(): array {
		$stored = get_option( self::RESULTS );
		return array_merge(
			array(
				'finished' => 0,
				'started'  => 0,
				'trigger'  => '',
				'checks'   => array(),
				'skipped'  => 0,
				'more'     => array(),
				'found'    => array(),
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Ignored findings by identifier.
	 *
	 * @return array<string, array{reason: string, user: int, time: int}>
	 */
	public static function ignored(): array {
		$stored = get_option( self::IGNORED );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Hides a finding and remembers why.
	 *
	 * @param string $id     Finding identifier.
	 * @param string $reason Reason given by the administrator.
	 * @return bool False when there is no such finding.
	 */
	public static function ignore( string $id, string $reason ): bool {
		if ( ! isset( self::results()['found'][ $id ] ) ) {
			return false;
		}
		$ignored        = self::ignored();
		$ignored[ $id ] = array(
			'reason' => $reason,
			'user'   => get_current_user_id(),
			'time'   => time(),
		);
		update_option( self::IGNORED, $ignored, false );
		return true;
	}

	/**
	 * Shows an ignored finding again.
	 *
	 * @param string $id Finding identifier.
	 * @return bool False when it was not ignored.
	 */
	public static function unignore( string $id ): bool {
		$ignored = self::ignored();
		if ( ! isset( $ignored[ $id ] ) ) {
			return false;
		}
		unset( $ignored[ $id ] );
		update_option( self::IGNORED, $ignored, false );
		return true;
	}

	/**
	 * Makes sure only one step runs at a time. A lock left by a crash expires.
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One statement decides who gets the lock.
		$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'off')", self::LOCK, $now ) );
		if ( ! $won ) {
			$won = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $now, self::LOCK, $now - 5 * MINUTE_IN_SECONDS ) );
		}
		// phpcs:enable
		return (bool) $won;
	}

	/**
	 * Releases the lock.
	 *
	 * @return void
	 */
	private static function unlock(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
