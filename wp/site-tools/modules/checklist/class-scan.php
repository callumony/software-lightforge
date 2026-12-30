<?php
/**
 * Check of all published content.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Goes through published content in small batches. Progress is stored, so an interrupted check can go on later.
 */
final class Scan {

	private const OPTION = 'lfst_checklist_scan';

	/** Seconds after which a batch hands back control. */
	private const SECONDS = 3;

	/** Most entries listed in the summary. */
	private const LISTED = 50;

	/**
	 * The current or last check.
	 *
	 * @return array{id: string, state: string, started: int, last: int, current: int, total: int, done: int, passed: int, failed: int, skipped: int, checks: array<string, array{title: string, count: int}>, posts: array}|null
	 */
	public static function get(): ?array {
		wp_cache_delete( self::OPTION, 'options' );
		$scan = get_option( self::OPTION );
		return is_array( $scan ) ? $scan : null;
	}

	/**
	 * Starts from the beginning.
	 *
	 * @return array
	 */
	public static function start(): array {
		$scan          = array(
			'id'      => wp_generate_password( 12, false ),
			'state'   => 'running',
			'started' => time(),
			'last'    => 0,
			'current' => 0,
			'total'   => 0,
			'done'    => 0,
			'passed'  => 0,
			'failed'  => 0,
			'skipped' => 0,
			'checks'  => array(),
			'posts'   => array(),
		);
		$scan['total'] = (int) self::query( 0, 'COUNT(*)' );
		$scan['state'] = $scan['total'] ? 'running' : 'done';
		update_option( self::OPTION, $scan, false );
		return $scan;
	}

	/**
	 * Works for a few seconds.
	 *
	 * @param string $id   Identifier given by start().
	 * @param int    $last Last post the caller knows about. Stops two windows from checking the same content.
	 * @return array|\WP_Error
	 */
	public static function step( string $id, int $last ) {
		$scan = self::get();
		if ( ! $scan || $scan['id'] !== $id ) {
			return new \WP_Error( 'lfst_scan_gone', __( 'Another check was started. Reload this screen to see it.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( 'running' !== $scan['state'] ) {
			return $scan;
		}
		if ( $scan['last'] !== $last ) {
			return new \WP_Error( 'lfst_scan_busy', __( 'The check is running in another window. Reload this screen to see its progress.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( $scan['current'] ) {
			// The last batch never came back from this one.
			$scan['last'] = $scan['current'];
			++$scan['done'];
			++$scan['skipped'];
			$scan['current'] = 0;
		}
		$end = microtime( true ) + self::SECONDS;
		do {
			$post = get_post( (int) self::query( $scan['last'], 'MIN(ID)' ) ?: -1 );
			if ( ! $post ) {
				$scan['state'] = 'done';
				break;
			}
			$scan['current'] = $post->ID;
			update_option( self::OPTION, $scan, false );
			$scan = self::check( $post, $scan );
			// Long lists would otherwise fill the memory.
			wp_cache_delete( $post->ID, 'posts' );
			wp_cache_delete( $post->ID, 'post_meta' );
		} while ( microtime( true ) < $end );
		update_option( self::OPTION, $scan, false );
		return $scan;
	}

	/**
	 * Checks one post and adds it to the summary.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $scan Progress.
	 * @return array Progress.
	 */
	private static function check( \WP_Post $post, array $scan ): array {
		$audit   = Auditor::run( new Content( $post ) );
		$missing = Auditor::missing( $audit );
		$entry   = Log::add(
			$post,
			$audit,
			array(
				'event'   => 'scan',
				'route'   => 'scan',
				'outcome' => $missing ? 'missing' : 'passed',
			)
		);
		foreach ( $audit['checks'] as $check ) {
			if ( 'fail' === $check['status'] ) {
				$scan['checks'][ $check['id'] ] ??= array(
					'title' => $check['title'],
					'count' => 0,
				);
				++$scan['checks'][ $check['id'] ]['count'];
			}
		}
		if ( $missing && count( $scan['posts'] ) < self::LISTED ) {
			$scan['posts'][] = array(
				'id'      => $post->ID,
				'entry'   => $entry,
				'title'   => ( new Content( $post ) )->title(),
				'missing' => array_values( $missing ),
			);
		}
		++$scan[ $missing ? 'failed' : 'passed' ];
		++$scan['done'];
		$scan['last']    = $post->ID;
		$scan['current'] = 0;
		return $scan;
	}

	/**
	 * Reads one value about the published content that is left.
	 *
	 * @param int    $after  Last post that was checked.
	 * @param string $select COUNT(*) or MIN(ID).
	 * @return string|null
	 */
	private static function query( int $after, string $select ): ?string {
		global $wpdb;
		$types = array_values( array_filter( Checks::types(), static fn( string $type ): bool => (bool) Checks::active( $type ) ) );
		if ( ! $types ) {
			return null;
		}
		$marks = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		return $wpdb->get_var( $wpdb->prepare( "SELECT {$select} FROM {$wpdb->posts} WHERE post_status = 'publish' AND ID > %d AND post_type IN ( {$marks} )", $after, ...$types ) ); // phpcs:ignore WordPress.DB
	}
}
