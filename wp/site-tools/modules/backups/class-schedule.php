<?php
/**
 * Scheduled backups.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Plans the next backup in the site's own time zone, and continues work when nobody is watching.
 */
final class Schedule {

	/** Starts a scheduled backup. */
	public const RUN = 'lfst_backups_run';

	/** Continues a job. */
	public const WORK = 'lfst_backups_work';

	/** Deletes expired backups and leftovers. */
	public const CLEAN = 'lfst_backups_clean';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::RUN, array( self::class, 'run' ) );
		add_action( self::WORK, array( Job::class, 'work' ) );
		add_action( self::CLEAN, array( self::class, 'clean' ) );
		add_action( 'init', array( self::class, 'arrange' ), 20 );
		add_action( 'lfst_settings_saved', array( self::class, 'on_settings' ) );
		add_action( 'update_option_timezone_string', array( self::class, 'again' ) );
		add_action( 'update_option_gmt_offset', array( self::class, 'again' ) );
	}

	/**
	 * Time of the next backup.
	 *
	 * @param array<string, mixed> $settings Module settings.
	 * @param \DateTimeImmutable   $now      Current time in the site's time zone.
	 * @return int Timestamp, or 0 when backups are not scheduled.
	 */
	public static function next( array $settings, \DateTimeImmutable $now ): int {
		if ( 'off' === $settings['schedule'] ) {
			return 0;
		}
		list( $hour, $minute ) = array_map( 'intval', explode( ':', $settings['time'] ) );
		if ( 'monthly' === $settings['schedule'] ) {
			$month = $now->modify( 'first day of this month' );
			for ( $i = 0; $i < 2; $i++ ) {
				// In a short month, the last day stands in for days it does not have.
				$day  = min( $settings['monthday'], (int) $month->format( 't' ) );
				$next = $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )->setTime( $hour, $minute );
				if ( $next > $now ) {
					break;
				}
				$month = $month->modify( 'first day of next month' );
			}
			return $next->getTimestamp();
		}
		$next = $now->setTime( $hour, $minute );
		while ( $next <= $now || ( 'weekly' === $settings['schedule'] && (int) $next->format( 'w' ) !== (int) $settings['weekday'] ) ) {
			$next = $next->modify( '+1 day' )->setTime( $hour, $minute );
		}
		return $next->getTimestamp();
	}

	/**
	 * Makes sure the next backup and the daily cleanup are planned.
	 *
	 * @return void
	 */
	public static function arrange(): void {
		$next = self::next( Backups::settings(), current_datetime() );
		$plan = wp_next_scheduled( self::RUN );
		if ( $next && ! $plan ) {
			wp_schedule_single_event( $next, self::RUN );
		} elseif ( ! $next && $plan ) {
			wp_clear_scheduled_hook( self::RUN );
		}
		if ( ! wp_next_scheduled( self::CLEAN ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEAN );
		}
	}

	/**
	 * Plans again after the settings of this module changed.
	 *
	 * @param string $id Module.
	 * @return void
	 */
	public static function on_settings( string $id ): void {
		if ( 'backups' === $id ) {
			self::again();
		}
	}

	/**
	 * Plans the next backup again.
	 *
	 * @return void
	 */
	public static function again(): void {
		wp_clear_scheduled_hook( self::RUN );
		self::arrange();
	}

	/**
	 * Removes every planned event.
	 *
	 * @return void
	 */
	public static function clear(): void {
		foreach ( array( self::RUN, self::WORK, self::CLEAN ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Starts a scheduled backup.
	 *
	 * @return void
	 * @throws Problem Never leaves this method. A failure is announced instead.
	 */
	public static function run(): void {
		self::arrange();
		$settings = Backups::settings();
		if ( 'off' === $settings['schedule'] ) {
			return;
		}
		try {
			$job = Job::get();
			if ( $job && 'running' === $job['state'] ) {
				// Something else is running. Try again soon instead of skipping this one.
				wp_clear_scheduled_hook( self::RUN );
				wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, self::RUN );
				return;
			}
			$password = $settings['encrypt'] ? Secrets::get( 'password' ) : '';
			if ( $settings['encrypt'] && '' === $password ) {
				throw new Problem( __( 'The password for scheduled backups is missing or can no longer be read. Enter it again on the Backups screen.', 'liteforge-site-tools' ) );
			}
			Job::start_backup( 'scheduled', $settings['parts'], $password, true );
		} catch ( \Throwable $error ) {
			self::failed( $error->getMessage() );
			return;
		}
		Job::work();
	}

	/**
	 * Deletes expired backups and leftovers once a day.
	 *
	 * @return void
	 */
	public static function clean(): void {
		Records::clean( Backups::settings() );
	}

	/**
	 * Announces a failed backup.
	 *
	 * @param string $reason Reason, without paths or secrets.
	 * @return void
	 */
	public static function failed( string $reason ): void {
		/**
		 * Fires when a backup fails.
		 *
		 * @param string $reason Reason in words for the site owner. No paths or secrets.
		 */
		do_action( 'lfst_backup_failed', $reason );
		self::mail( false, $reason );
	}

	/**
	 * Sends the notice the owner asked for.
	 *
	 * @param bool   $success Whether the backup worked.
	 * @param string $text    What happened, without paths or secrets.
	 * @return void
	 */
	public static function mail( bool $success, string $text ): void {
		$settings = Backups::settings();
		if ( 'never' === $settings['notify'] || ( $success && 'always' !== $settings['notify'] ) ) {
			return;
		}
		$to   = is_email( $settings['email'] ) ? $settings['email'] : get_option( 'admin_email' );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name. */
		$subject = sprintf( $success ? __( '[%s] Backup finished', 'liteforge-site-tools' ) : __( '[%s] Backup problem', 'liteforge-site-tools' ), $site );
		$body    = array(
			home_url(),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			'',
			$text,
			'',
			/* translators: %s: address of the Backups screen. */
			sprintf( __( 'Backups: %s', 'liteforge-site-tools' ), admin_url( 'admin.php?page=liteforge-site-tools&tab=backups' ) ),
		);
		wp_mail( $to, $subject, implode( "\n", $body ) );
	}
}
