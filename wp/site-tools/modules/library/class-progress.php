<?php
/**
 * What each person has opened and finished.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table.

/**
 * Ticks for the current user. Nobody sees the ticks of somebody else.
 */
final class Progress {

	/**
	 * Remembers that a file was opened, and optionally changes its tick.
	 *
	 * @param object    $file File.
	 * @param bool|null $done New tick, or null to leave it.
	 * @return void
	 */
	public static function mark( object $file, ?bool $done ): void {
		global $wpdb;
		$when = $done ? time() : 0;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i ( user_id, file_id, item_id, done, seen ) VALUES ( %d, %d, %d, %d, %d ) ON DUPLICATE KEY UPDATE seen = %d, done = IF( %d, %d, done )',
				Tables::progress(),
				get_current_user_id(),
				$file->id,
				$file->item_id,
				$when,
				time(),
				time(),
				null === $done ? 0 : 1,
				$when
			)
		);
	}

	/**
	 * Progress in one item.
	 *
	 * @param int $item Item identifier.
	 * @return array{done: int[], last: int} Finished files, and the file opened last or 0.
	 */
	public static function of( int $item ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT file_id, done FROM %i WHERE user_id = %d AND item_id = %d ORDER BY seen DESC', Tables::progress(), get_current_user_id(), $item ) );
		return array(
			'done' => array_map( static fn( object $row ): int => (int) $row->file_id, array_values( array_filter( $rows, static fn( object $row ): bool => (int) $row->done > 0 ) ) ),
			'last' => (int) ( $rows[0]->file_id ?? 0 ),
		);
	}

	/**
	 * Number of finished files in every item.
	 *
	 * @return array<int, int> By item identifier.
	 */
	public static function counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT f.item_id, COUNT(*) AS total FROM %i p JOIN %i f ON f.id = p.file_id WHERE p.user_id = %d AND p.done > 0 AND f.trashed = '' AND f.extra = 0 GROUP BY f.item_id", Tables::progress(), Tables::files(), get_current_user_id() ) );
		return array_map( 'intval', array_column( $rows, 'total', 'item_id' ) );
	}

	/**
	 * Deletes the ticks of a deleted user.
	 *
	 * @param int $user User identifier.
	 * @return void
	 */
	public static function forget_user( $user ): void {
		global $wpdb;
		Tables::install();
		$wpdb->delete( Tables::progress(), array( 'user_id' => (int) $user ), array( '%d' ) );
	}
}
