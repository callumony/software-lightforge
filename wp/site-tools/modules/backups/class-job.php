<?php
/**
 * The one thing that is being worked on.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.DB, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Uses a file lock and a database lock; messages are escaped where they are shown.

/**
 * Runs a backup, check, upload, restore or off-site copy in short steps.
 *
 * The browser asks for the next step while the screen is open. Otherwise WP-Cron and a request from the site to itself
 * continue the work. The state is a file, because a restore replaces the database under its feet.
 */
final class Job {

	private const FILE = 'job.json';

	/** Most attempts at one point that never came back. */
	private const TRIES = 5;

	/** Seconds after which WP-Cron takes over from a browser that stopped asking. */
	private const QUIET = 45;

	/**
	 * Handle of the lock file.
	 *
	 * @var resource|null
	 */
	private static $lock = null;

	/**
	 * The stored job.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get(): ?array {
		$root = Storage::find();
		return '' === $root ? null : Storage::read_json( "{$root}/" . self::FILE );
	}

	/**
	 * Saves the job.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return void
	 * @throws Problem When it cannot be written.
	 */
	public static function save( array $job ): void {
		if ( ! Storage::write_json( Storage::root() . '/' . self::FILE, $job ) ) {
			throw new Problem( __( 'The backup could not be written. The disk is probably full. Free some space, then try again.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
	}

	/**
	 * Takes the lock, so that two requests never work at the same time. Both locks end by themselves when PHP stops.
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		global $wpdb;
		if ( self::$lock ) {
			return false;
		}
		$handle = @fopen( Storage::root() . '/job.lock', 'cb' );
		if ( ! $handle || ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			if ( $handle ) {
				fclose( $handle );
			}
			return false;
		}
		// Some network disks accept every file lock, so the database has to agree.
		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) ) ) {
			fclose( $handle );
			return false;
		}
		self::$lock = $handle;
		return true;
	}

	/**
	 * Name of the database lock.
	 *
	 * @return string
	 */
	private static function lock_name(): string {
		global $wpdb;
		return 'lfst_backups_' . md5( DB_NAME . $wpdb->base_prefix );
	}

	/**
	 * Gives the lock back.
	 *
	 * @return void
	 */
	private static function unlock(): void {
		global $wpdb;
		if ( self::$lock ) {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', self::lock_name() ) );
			flock( self::$lock, LOCK_UN );
			fclose( self::$lock );
			self::$lock = null;
		}
	}

	/**
	 * Stores a new job when nothing else is running.
	 *
	 * @param string   $kind     "backup", "verify", "import", "restore" or "send".
	 * @param callable $prepare  Returns the job's own state.
	 * @param string   $password "none", "ask" when each step needs it from the browser, or "stored".
	 * @return array<string, mixed>
	 * @throws Problem When something else is running.
	 */
	private static function start( string $kind, callable $prepare, string $password = 'none' ): array {
		if ( ! self::lock() ) {
			throw self::busy();
		}
		try {
			$current = self::get();
			if ( $current && 'running' === $current['state'] ) {
				throw self::busy();
			}
			$job = array(
				'id'       => bin2hex( random_bytes( 8 ) ),
				'kind'     => $kind,
				'state'    => 'running',
				'message'  => '',
				'notes'    => array(),
				'started'  => time(),
				'active'   => time(),
				'tries'    => 0,
				'password' => $password,
				'waiting'  => false,
				'token'    => bin2hex( random_bytes( 24 ) ),
			);
			Session::open();
			$job += $prepare();
			self::save( $job );
		} finally {
			Session::close();
			self::unlock();
		}
		if ( ! wp_next_scheduled( Schedule::WORK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Schedule::WORK );
		}
		return $job;
	}

	/**
	 * The failure when something else is running.
	 *
	 * @return Problem
	 */
	private static function busy(): Problem {
		return new Problem( __( 'Another backup or restore is running. Wait until it has finished.', 'liteforge-site-tools' ), 'lfst_backup_busy', 409 );
	}

	/**
	 * Starts a backup.
	 *
	 * @param string   $kind     "manual" or "scheduled".
	 * @param string[] $parts    Parts.
	 * @param string   $password Password, or an empty string.
	 * @param bool     $stored   Whether the password is the saved one, so that no browser has to repeat it.
	 * @return array<string, mixed>
	 */
	public static function start_backup( string $kind, array $parts, string $password, bool $stored = false ): array {
		return self::start(
			'backup',
			static fn(): array => array(
				'run'     => Builder::start( $kind, $parts, Backups::settings(), $password ),
				'offsite' => null,
				'saved'   => false,
			),
			'' === $password ? 'none' : ( $stored ? 'stored' : 'ask' )
		);
	}

	/**
	 * Starts a check of an existing backup.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>
	 */
	public static function start_verify( array $record ): array {
		return self::start(
			'verify',
			static fn(): array => array(
				'backup' => $record['id'],
				'verify' => Verifier::start( $record['id'] ),
			),
			$record['encrypted'] ? 'ask' : 'none'
		);
	}

	/**
	 * Starts the check of an upload.
	 *
	 * @param string $token Token of the upload.
	 * @return array<string, mixed>
	 */
	public static function start_import( string $token ): array {
		// Only the check itself can tell whether a password is needed.
		return self::start( 'import', static fn(): array => array( 'import' => Importer::start( $token ) ), 'ask' );
	}

	/**
	 * Starts a restore.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param string[]             $parts  Parts.
	 * @return array<string, mixed>
	 */
	public static function start_restore( array $record, array $parts ): array {
		return self::start( 'restore', static fn(): array => array( 'restore' => Restorer::start( $record, $parts ) ), $record['encrypted'] ? 'ask' : 'none' );
	}

	/**
	 * Starts sending a backup to the off-site destinations.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>
	 * @throws Problem When none is set up.
	 */
	public static function start_send( array $record ): array {
		$plan = Offsite::start( $record['id'] );
		if ( ! $plan || 'verified' !== $record['status'] ) {
			throw new Problem( $plan ? __( 'Only a verified backup can be sent.', 'liteforge-site-tools' ) : __( 'Set up off-site storage first.', 'liteforge-site-tools' ) );
		}
		return self::start( 'send', static fn(): array => array( 'offsite' => $plan ) );
	}

	/**
	 * Works for a few seconds.
	 *
	 * @param float  $seconds  Budget.
	 * @param string $password Password from the browser, or an empty string.
	 * @return array<string, mixed>|null The job.
	 * @throws Problem When another request is working, or a password is needed.
	 */
	public static function step( float $seconds, string $password = '' ): ?array {
		$job = self::get();
		if ( ! $job || 'running' !== $job['state'] ) {
			return $job;
		}
		if ( ! self::lock() ) {
			throw new Problem( __( 'The work continues in another window or in the background.', 'liteforge-site-tools' ), 'lfst_backup_locked', 423 );
		}
		try {
			ignore_user_abort( true );
			wp_raise_memory_limit( 'admin' );
			Session::open();
			$job = self::get();
			if ( 'stored' === $job['password'] ) {
				$password = Secrets::get( 'password' );
			}
			$clock = new Clock( $seconds );
			while ( 'running' === $job['state'] ) {
				$job = self::advance( $job, $clock, $password );
				if ( $clock->over() ) {
					break;
				}
			}
		} finally {
			Archive::release();
			Session::close();
			self::unlock();
		}
		return $job;
	}

	/**
	 * Does the next piece of work and saves the result.
	 *
	 * @param array<string, mixed> $job      Job.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @return array<string, mixed> The job.
	 * @throws Problem When the browser has to ask for a password.
	 */
	private static function advance( array $job, Clock $clock, string $password ): array {
		$cancel = Storage::root() . "/cancel-{$job['id']}.tmp";
		$tries  = $job['tries'];
		try {
			if ( is_file( $cancel ) && self::can_cancel( $job ) ) {
				wp_delete_file( $cancel );
				return self::finish( self::undo( $job, '' ), 'cancelled', __( 'Cancelled. Nothing was kept or changed.', 'liteforge-site-tools' ) );
			}
			if ( $tries >= self::TRIES ) {
				throw new Problem( __( 'The server stopped several times at the same point. It may have too little memory or time for this. Ask your host to raise the PHP limits, or choose fewer parts.', 'liteforge-site-tools' ), 'lfst_backup_stuck' );
			}
			// Saved first: when PHP stops here, the next step knows about it.
			$job['active'] = time();
			++$job['tries'];
			self::save( $job );
			$done           = self::work_on( $job, $clock, $password, $tries );
			$job['tries']   = 0;
			$job['waiting'] = false;
			if ( $done ) {
				return self::complete( $job );
			}
			self::save( $job );
			return $job;
		} catch ( Problem $problem ) {
			if ( 'lfst_backup_password' === $problem->reason() && 'ask' === $job['password'] ) {
				$job['tries']   = 0;
				$job['waiting'] = true;
				self::save( $job );
				throw $problem;
			}
			return self::failed( $job, $problem->getMessage(), $problem->reason() );
		} catch ( \Throwable $error ) {
			// Text from PHP can hold paths, which are of no use to the owner.
			$text = str_replace( array( ABSPATH, wp_normalize_path( ABSPATH ) ), '', $error->getMessage() );
			/* translators: %s: technical message. */
			return self::failed( $job, sprintf( __( 'An unexpected error stopped the work: %s', 'liteforge-site-tools' ), $text ), 'lfst_backup_error' );
		}
	}

	/**
	 * Calls the class that does the work.
	 *
	 * @param array<string, mixed> $job      Job, updated in place.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @param int                  $tries    Earlier attempts at this point that never came back.
	 * @return bool Whether the job is done.
	 */
	private static function work_on( array &$job, Clock $clock, string $password, int $tries ): bool {
		switch ( $job['kind'] ) {
			case 'backup':
				if ( ! $job['saved'] ) {
					if ( ! Builder::tick( $job['run'], $clock, $password, $tries ) ) {
						return false;
					}
					$job['saved']   = true;
					$job['offsite'] = Offsite::start( $job['run']['id'] );
					$job['notes']   = $job['run']['notes'];
					self::announce( $job );
					return ! $job['offsite'];
				}
				return Offsite::tick( $job['offsite'], $clock, $tries );
			case 'send':
				return Offsite::tick( $job['offsite'], $clock, $tries );
			case 'verify':
				$record = Records::get( $job['backup'] );
				if ( ! Verifier::tick( $job['verify'], $record, $clock, $password ) ) {
					return false;
				}
				$record['status']   = 'verified';
				$record['message']  = '';
				$record['verified'] = time();
				Records::save( $record );
				Archive::release();
				Files::remove( Records::folder( $record['id'] ) . '/work' );
				return true;
			case 'import':
				return Importer::tick( $job['import'], $clock, $password );
			default:
				return Restorer::tick( $job, $clock, $password, $tries );
		}
	}

	/**
	 * Tells other features about a finished backup and applies the limits.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return void
	 */
	private static function announce( array $job ): void {
		// Saved first, so that an interruption here does not announce the backup twice.
		self::save( array( 'tries' => 0 ) + $job );
		Session::close();
		/**
		 * Fires when a backup is finished and verified.
		 *
		 * @param array $backup Description: id, kind, created, parts, bytes, files, encrypted, site. No paths or secrets.
		 */
		do_action( 'lfst_backup_finished', Records::view( Records::get( $job['run']['id'] ) ) );
		Records::clean( Backups::settings() );
		Session::open();
	}

	/**
	 * Ends a job whose work is done.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private static function complete( array $job ): array {
		$lost = $job['offsite']['failed'] ?? array();
		switch ( $job['kind'] ) {
			case 'backup':
				$text = __( 'The backup is finished, and every file in it was checked.', 'liteforge-site-tools' );
				if ( $lost ) {
					/* translators: %s: reason. */
					$problem = sprintf( __( 'The backup is safe on this server, but the off-site copy failed. %s', 'liteforge-site-tools' ), implode( ' ', $lost ) );
					Schedule::failed( $problem );
					return self::finish( $job, 'done', $problem );
				}
				Schedule::mail( true, $text . ( $job['notes'] ? "\n\n" . implode( "\n", Notes::text( $job['notes'] ) ) : '' ) );
				return self::finish( $job, 'done', $text );
			case 'send':
				return self::finish( $job, $lost ? 'failed' : 'done', $lost ? implode( ' ', $lost ) : __( 'The off-site copy is complete.', 'liteforge-site-tools' ) );
			case 'verify':
				return self::finish( $job, 'done', __( 'Every file in this backup is intact.', 'liteforge-site-tools' ) );
			case 'import':
				return self::finish( $job, 'done', __( 'The uploaded backup is complete and can be restored.', 'liteforge-site-tools' ) );
			default:
				$state        = $job['restore'];
				$job['notes'] = $state['notes'];
				return self::finish( $job, '' === $state['error'] ? 'done' : 'failed', Restorer::message( $state ) );
		}
	}

	/**
	 * Stores the result.
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param string               $state   "done", "failed" or "cancelled".
	 * @param string               $message Text for the owner.
	 * @return array<string, mixed>
	 */
	private static function finish( array $job, string $state, string $message ): array {
		$job['state']   = $state;
		$job['message'] = $message;
		$job['waiting'] = false;
		self::save( $job );
		wp_clear_scheduled_hook( Schedule::WORK );
		return $job;
	}

	/**
	 * Handles a failure.
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param string               $message Reason for the owner.
	 * @param string               $reason  Machine-readable reason.
	 * @return array<string, mixed>
	 */
	private static function failed( array $job, string $message, string $reason ): array {
		$is_bad = in_array( $reason, array( 'lfst_backup_damaged', 'lfst_backup_refused' ), true );
		if ( 'verify' === $job['kind'] || ( 'restore' === $job['kind'] && 'verify' === $job['restore']['phase'] ) ) {
			if ( $is_bad ) {
				$record            = Records::get( $job['backup'] ?? $job['restore']['id'] );
				$record['status']  = 'damaged';
				$record['message'] = $message;
				Records::save( $record );
			}
		}
		if ( 'restore' === $job['kind'] && Restorer::fail( $job['restore'], $message ) ) {
			// Cleaning up takes more steps.
			$job['tries'] = 0;
			self::save( $job );
			return $job;
		}
		$job = self::undo( $job, $message );
		if ( 'restore' === $job['kind'] ) {
			return self::complete( $job );
		}
		$job = self::finish( $job, 'failed', $message );
		if ( 'backup' === $job['kind'] ) {
			Schedule::failed( $message );
		}
		return $job;
	}

	/**
	 * Removes what an unfinished job made.
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param string               $message Reason to remember, or an empty string.
	 * @return array<string, mixed>
	 */
	private static function undo( array $job, string $message ): array {
		Archive::release();
		if ( 'backup' === $job['kind'] && ! $job['saved'] ) {
			Builder::abandon( $job['run'], $message );
		} elseif ( 'import' === $job['kind'] ) {
			Importer::abandon( $job['import'] );
		} elseif ( 'verify' === $job['kind'] ) {
			Files::remove( Records::folder( $job['backup'] ) . '/work' );
		} elseif ( 'restore' === $job['kind'] && '' === $message ) {
			// Only offered before anything has changed.
			Restorer::fail( $job['restore'], __( 'You cancelled it.', 'liteforge-site-tools' ) );
			Restorer::tick( $job, new Clock( 20 ), '', 0 );
		}
		return $job;
	}

	/**
	 * Whether a job can be cancelled now.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return bool
	 */
	private static function can_cancel( array $job ): bool {
		if ( 'running' !== $job['state'] || ( 'backup' === $job['kind'] && $job['saved'] ) || 'send' === $job['kind'] ) {
			return false;
		}
		return 'restore' !== $job['kind'] || Restorer::is_harmless( $job['restore'] );
	}

	/**
	 * Cancels the job, or asks the request that is working on it to stop.
	 *
	 * @return array<string, mixed>|null
	 * @throws Problem When it is too late.
	 */
	public static function cancel(): ?array {
		$job = self::get();
		if ( ! $job || 'running' !== $job['state'] ) {
			return $job;
		}
		if ( ! self::can_cancel( $job ) ) {
			throw new Problem( __( 'This can no longer be cancelled. It will finish shortly.', 'liteforge-site-tools' ), 'lfst_backup_late' );
		}
		file_put_contents( Storage::root() . "/cancel-{$job['id']}.tmp", '1' );
		try {
			return self::step( 1 );
		} catch ( Problem $problem ) {
			// Another request is working and will see the note within seconds.
			return self::get();
		}
	}

	/**
	 * Forgets a finished job, so that its message is no longer shown.
	 *
	 * @return void
	 */
	public static function dismiss(): void {
		$job = self::get();
		if ( $job && 'running' !== $job['state'] ) {
			wp_delete_file( Storage::root() . '/' . self::FILE );
		}
	}

	/**
	 * Continues in the background. Runs from WP-Cron and from the site's request to itself.
	 *
	 * @param bool $is_chained Whether the last background step asked for this one.
	 * @return void
	 */
	public static function work( $is_chained = false ): void {
		$job = self::get();
		if ( ! $job || 'running' !== $job['state'] ) {
			return;
		}
		wp_clear_scheduled_hook( Schedule::WORK );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Schedule::WORK );
		$quiet = time() - $job['active'];
		try {
			if ( 'restore' === $job['kind'] ) {
				self::rescue( $job, $quiet );
				return;
			}
			if ( 'ask' === $job['password'] ) {
				if ( $quiet > DAY_IN_SECONDS ) {
					self::cancel();
				}
				return;
			}
			$is_own = 'backup' === $job['kind'] && 'scheduled' === $job['run']['kind'];
			if ( ! $is_own && $quiet < self::QUIET && true !== $is_chained ) {
				return;
			}
			$job = self::step( 15 );
		} catch ( Problem $problem ) {
			return;
		}
		if ( $job && 'running' === $job['state'] ) {
			self::chain( $job );
		}
	}

	/**
	 * Ends a restore whose browser went away. A restore is never continued without somebody watching: before the exchange
	 * it is cancelled, and during the exchange everything is put back.
	 *
	 * @param array<string, mixed> $job   Job.
	 * @param int                  $quiet Seconds since the last step.
	 * @return void
	 */
	private static function rescue( array $job, int $quiet ): void {
		if ( Restorer::is_harmless( $job['restore'] ) ) {
			if ( $quiet > ( 'safety' === $job['restore']['phase'] ? 10 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS ) ) {
				self::cancel();
			}
			return;
		}
		if ( $quiet < 5 * MINUTE_IN_SECONDS || ! self::lock() ) {
			return;
		}
		$job = self::get();
		if ( ! in_array( $job['restore']['phase'], array( 'rollback', 'abandon', 'cleanup' ), true ) ) {
			Restorer::fail( $job['restore'], __( 'The browser window was closed, or the server stopped, while the files were being exchanged.', 'liteforge-site-tools' ) );
			$job['tries'] = 0;
			self::save( $job );
		}
		self::unlock();
		self::step( 20 );
	}

	/**
	 * Asks the site to continue in a new request, so that a quiet site does not have to wait for a visitor.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return void
	 */
	private static function chain( array $job ): void {
		wp_remote_post(
			rest_url( 'liteforge/v1/backups/continue' ),
			array(
				'timeout'   => 1,
				'blocking'  => false,
				'body'      => array( 'token' => $job['token'] ),
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/**
	 * Whether a request from the site to itself may continue the job.
	 *
	 * @param string $token Token of the job.
	 * @return bool
	 */
	public static function is_token( string $token ): bool {
		$job = self::get();
		return $job && 'running' === $job['state'] && hash_equals( $job['token'], $token );
	}

	/**
	 * Description of the job for the screen, without paths or tokens.
	 *
	 * @param array<string, mixed>|null $job Job.
	 * @return array<string, mixed>|null
	 */
	public static function view( ?array $job ): ?array {
		if ( ! $job ) {
			return null;
		}
		$progress = array( 1, '' );
		if ( 'running' === $job['state'] ) {
			switch ( $job['kind'] ) {
				case 'backup':
					$progress = $job['saved'] ? array( Offsite::progress( $job['offsite'] ), __( 'Sending the off-site copy', 'liteforge-site-tools' ) ) : Builder::progress( $job['run'] );
					break;
				case 'send':
					$progress = array( Offsite::progress( $job['offsite'] ), __( 'Sending the off-site copy', 'liteforge-site-tools' ) );
					break;
				case 'restore':
					$progress = Restorer::progress( $job['restore'] );
					break;
				default:
					$progress = array( Verifier::progress( $job['verify'] ?? $job['import']['verify'] ), __( 'Checking every file in the backup', 'liteforge-site-tools' ) );
			}
		}
		return array(
			'id'         => $job['id'],
			'kind'       => $job['kind'],
			'state'      => $job['state'],
			'percent'    => (int) floor( 100 * $progress[0] ),
			'label'      => $progress[1],
			'message'    => $job['message'],
			'notes'      => Notes::text( $job['notes'] ),
			'waiting'    => $job['waiting'],
			'password'   => 'ask' === $job['password'] && 'import' !== $job['kind'],
			'can_cancel' => self::can_cancel( $job ),
			'backup'     => $job['run']['id'] ?? $job['backup'] ?? $job['import']['id'] ?? $job['restore']['id'] ?? $job['offsite']['id'] ?? '',
		);
	}
}
