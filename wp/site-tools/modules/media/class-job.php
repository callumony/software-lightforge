<?php
/**
 * Jobs that go through the whole library.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one job at a time in small batches. Progress is stored, so a job can be paused, survives a closed browser and
 * continues where it stopped.
 */
final class Job {

	/** Option holding the job. */
	private const OPTION = 'lfst_media_job';

	/**
	 * Option holding the ID of the paused job. Kept apart from the job: a batch and a click on pause can save at the
	 * same moment, and neither may undo the other.
	 */
	private const PAUSED = 'lfst_media_job_paused';

	/** Option used as a lock while a batch runs. */
	private const LOCK = 'lfst_media_job_lock';

	/** Seconds after which a batch hands back control. */
	private const SECONDS = 5;

	/** Most entries kept in the report of a job. */
	private const REPORT = 100;

	/** Kinds of job. */
	public const KINDS = array( 'optimize', 'restore', 'preview', 'references', 'unused' );

	/**
	 * Whether this request holds the lock.
	 *
	 * @var bool
	 */
	private static bool $locked = false;

	/**
	 * The stored job.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get(): ?array {
		$job = get_option( self::OPTION );
		if ( ! is_array( $job ) ) {
			return null;
		}
		if ( 'running' === $job['state'] && get_option( self::PAUSED ) === $job['id'] ) {
			$job['state'] = 'paused';
		}
		return $job;
	}

	/**
	 * The stored job including changes other requests made since this one began.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function fresh(): ?array {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( self::PAUSED, 'options' );
		return self::get();
	}

	/**
	 * Saves the job.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return void
	 */
	private static function save( array $job ): void {
		// Whether it is paused is stored on its own.
		$job['state'] = 'paused' === $job['state'] ? 'running' : $job['state'];
		update_option( self::OPTION, $job, false );
	}

	/**
	 * Starts a job.
	 *
	 * @param string $kind One of KINDS.
	 * @param bool   $redo For conversions: include images that were kept, skipped, failed or restored before.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function start( string $kind, bool $redo = false ) {
		$current = self::get();
		if ( $current && 'running' === $current['state'] && time() - $current['active'] < MINUTE_IN_SECONDS ) {
			return new \WP_Error( 'lfst_job_running', __( 'Another job is still running. Wait for it to finish or pause it first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( 'optimize' === $kind && ! Optimizer::supported() ) {
			return new \WP_Error( 'lfst_no_webp', __( 'This server cannot create WebP images. Ask your host to enable WebP in the PHP GD or Imagick extension.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( 'references' === $kind && ( ! $current || 'preview' !== $current['kind'] || 'done' !== $current['state'] ) ) {
			return new \WP_Error( 'lfst_no_preview', __( 'Search for old addresses first and check the result.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$job          = array(
			'id'       => wp_generate_password( 12, false ),
			'kind'     => $kind,
			'redo'     => $redo,
			'state'    => 'running',
			'started'  => time(),
			'active'   => time(),
			'place'    => 0,
			'last'     => 0,
			'current'  => 0,
			'done'     => 0,
			'total'    => 0,
			'changed'  => 0,
			'failed'   => 0,
			'before'   => 0,
			'after'    => 0,
			'report'   => array(),
			'finished' => 0,
		);
		$job['total'] = self::remaining( $job );
		update_option( self::PAUSED, '', false );
		self::save( $job );
		return $job;
	}

	/**
	 * Pauses, resumes or clears the job.
	 *
	 * @param string $action One of pause, resume, clear.
	 * @return array<string, mixed>|null|\WP_Error
	 */
	public static function control( string $action ) {
		$job = self::fresh();
		if ( ! $job ) {
			return new \WP_Error( 'lfst_no_job', __( 'There is no job to change.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		if ( 'clear' === $action ) {
			delete_option( self::OPTION );
			delete_option( self::PAUSED );
			return null;
		}
		update_option( self::PAUSED, 'pause' === $action ? $job['id'] : '', false );
		return self::fresh();
	}

	/**
	 * Builds the query for the attachments of a job.
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param string               $select Trusted column list.
	 * @return string Prepared SQL without order and limit.
	 */
	private static function attachments_sql( array $job, string $select ): string {
		global $wpdb;
		$sql = "SELECT {$select} FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_status IN ( 'inherit', 'private' )";
		if ( 'optimize' === $job['kind'] ) {
			$sql .= " AND p.post_mime_type IN ( 'image/jpeg', 'image/png' )";
			if ( ! $job['redo'] ) {
				$sql .= $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s )", Optimizer::META );
			}
		} elseif ( 'restore' === $job['kind'] ) {
			$sql .= $wpdb->prepare( " AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s )", Optimizer::BEFORE );
		}
		return $sql . $wpdb->prepare( ' AND p.ID > %d', $job['last'] );
	}

	/**
	 * Counts what is left to do. Address searches count places, because the number of matches is not known.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return int
	 */
	private static function remaining( array $job ): int {
		global $wpdb;
		return in_array( $job['kind'], array( 'preview', 'references' ), true ) ? count( References::PLACES ) : (int) $wpdb->get_var( self::attachments_sql( $job, 'COUNT(*)' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Takes the lock, so two browser windows cannot run the same batch.
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", self::LOCK, time() - 5 * MINUTE_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$locked = (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::LOCK, time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Runs even when PHP stops because of a time or memory limit.
		register_shutdown_function( array( self::class, 'unlock' ) );
		return self::$locked;
	}

	/**
	 * Gives the lock back.
	 *
	 * @return void
	 */
	public static function unlock(): void {
		global $wpdb;
		if ( self::$locked ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$locked = false;
		}
	}

	/**
	 * Works for a few seconds.
	 *
	 * @return array<string, mixed>|\WP_Error|null The job.
	 */
	public static function step() {
		$job = self::get();
		if ( ! $job || 'running' !== $job['state'] ) {
			return $job;
		}
		if ( ! self::lock() ) {
			return new \WP_Error( 'lfst_job_busy', __( 'The job is running in another window.', 'liteforge-site-tools' ), array( 'status' => 423 ) );
		}
		// Another batch may have moved on between reading the job and getting the lock.
		$job = self::fresh();
		if ( ! $job || 'running' !== $job['state'] ) {
			self::unlock();
			return $job;
		}
		$end = microtime( true ) + self::SECONDS;
		if ( $job['current'] ) {
			// The last batch never came back from this image.
			$job['last'] = $job['current'];
			++$job['done'];
			++$job['failed'];
			$job['report'][] = self::entry( $job['current'], Optimizer::reason( 'stopped' ) );
			$job['current']  = 0;
		}
		do {
			$job           = in_array( $job['kind'], array( 'preview', 'references' ), true ) ? self::search_batch( $job ) : self::attachment_batch( $job );
			$job['active'] = time();
			$job['report'] = array_slice( $job['report'], 0, self::REPORT );
			// The owner may have pressed pause while this batch was working.
			$stored = self::fresh();
			if ( ! $stored || $stored['id'] !== $job['id'] ) {
				self::unlock();
				return $stored;
			}
			if ( 'done' === $job['state'] ) {
				$job['finished'] = time();
			} else {
				$job['state'] = $stored['state'];
			}
			self::save( $job );
		} while ( 'running' === $job['state'] && microtime( true ) < $end );
		self::unlock();
		return $job;
	}

	/**
	 * Handles the next attachment.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private static function attachment_batch( array $job ): array {
		global $wpdb;
		$id = (int) $wpdb->get_var( self::attachments_sql( $job, 'p.ID' ) . ' ORDER BY p.ID LIMIT 1' ); // phpcs:ignore WordPress.DB
		if ( ! $id ) {
			$job['state'] = 'done';
			return $job;
		}
		// Saved first: if PHP stops here, the next batch skips this image instead of failing on it again.
		$job['current'] = $id;
		self::save_progress( $job );
		$problem = '';
		if ( 'unused' === $job['kind'] ) {
			$job['changed'] += Usage::check( $id ) ? 1 : 0;
		} else {
			$result = 'restore' === $job['kind'] ? Optimizer::restore( $id ) : Optimizer::optimize( $id );
			if ( is_wp_error( $result ) ) {
				$problem = $result->get_error_message();
				++$job['failed'];
			} elseif ( 'optimized' === $result['status'] ) {
				++$job['changed'];
				$job['before'] += $result['before'];
				$job['after']  += $result['after'];
			} elseif ( 'restored' === $result['status'] ) {
				++$job['changed'];
				$problem = $result['in_use'] ? __( 'Restored. A page uses the WebP version, so that file was kept.', 'liteforge-site-tools' ) : '';
			} else {
				$job['failed'] += 'failed' === $result['status'] ? 1 : 0;
				$problem        = Optimizer::reason( $result['reason'] );
			}
		}
		if ( $problem ) {
			$job['report'][] = self::entry( $id, $problem );
		}
		$job['last']    = $id;
		$job['current'] = 0;
		++$job['done'];
		return $job;
	}

	/**
	 * Stores the image being worked on, unless the job was cleared or replaced meanwhile.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return void
	 */
	private static function save_progress( array $job ): void {
		$stored = self::fresh();
		if ( $stored && $stored['id'] === $job['id'] ) {
			self::save( $job );
		}
	}

	/**
	 * Searches the next rows for old addresses.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private static function search_batch( array $job ): array {
		$place = References::PLACES[ $job['place'] ] ?? '';
		if ( ! $place ) {
			$job['state'] = 'done';
			return $job;
		}
		$result = References::step( $place, $job['last'], 'references' === $job['kind'] );
		foreach ( $result['found'] as $found ) {
			$job['changed'] += 'references' === $job['kind'] && ! $found['saved'] ? 0 : $found['count'];
			$job['failed']  += $found['skipped'] || ( 'references' === $job['kind'] && ! $found['saved'] ) ? 1 : 0;
			$job['report'][] = $found;
		}
		$job['last'] = $result['last'];
		if ( $result['done'] ) {
			$job['last'] = 0;
			++$job['place'];
			++$job['done'];
		}
		return $job;
	}

	/**
	 * Builds a report entry for an attachment.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $message What happened.
	 * @return array{kind: string, label: string, detail: string, url: string}
	 */
	private static function entry( int $id, string $message ): array {
		return array(
			'kind'   => __( 'Image', 'liteforge-site-tools' ),
			'label'  => wp_basename( (string) get_attached_file( $id, true ) ),
			'detail' => $message,
			'url'    => (string) get_edit_post_link( $id, 'raw' ),
		);
	}
}
