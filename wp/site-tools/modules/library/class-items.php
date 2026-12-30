<?php
/**
 * Items of the library.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Own tables; lists of identifiers are whole numbers; messages are escaped where they are shown.

/**
 * Reads and changes items. An item is one card in the catalogue and holds one or more files.
 */
final class Items {

	/**
	 * All items that are not in the trash.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		self::settle();
		$done = Progress::counts();
		return array_map(
			static fn( object $row ): array => self::view( $row, $done[ (int) $row->id ] ?? 0 ),
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE trashed = '' ORDER BY id DESC", Tables::items() ) )
		);
	}

	/**
	 * One item that is not in the trash.
	 *
	 * @param int $id Item identifier.
	 * @return object
	 * @throws Problem When there is none.
	 */
	public static function get( int $id ): object {
		$row = self::find( $id );
		if ( ! $row || '' !== $row->trashed ) {
			throw new Problem( __( 'This item is not in the library any more.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
		}
		return $row;
	}

	/**
	 * One item, even when it is in the trash.
	 *
	 * @param int $id Item identifier.
	 * @return object|null
	 */
	public static function find( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Tables::items(), $id ) );
	}

	/**
	 * One item with its files, for the detail page.
	 *
	 * @param int $id Item identifier.
	 * @return array<string, mixed>
	 */
	public static function detail( int $id ): array {
		self::get( $id );
		self::settle();
		$progress = Progress::of( $id );
		$done     = array_flip( $progress['done'] );
		$files    = array();
		$finished = 0;
		foreach ( Files::all( $id ) as $file ) {
			$files[]   = array(
				'id'      => $file->id,
				'path'    => $file->path,
				'bytes'   => $file->bytes,
				'kind'    => Types::kind( $file->path ),
				'extra'   => 1 === $file->extra,
				'created' => $file->created,
				'done'    => isset( $done[ $file->id ] ),
			);
			$finished += isset( $done[ $file->id ] ) && ! $file->extra ? 1 : 0;
		}
		return array(
			'item'  => self::view( self::get( $id ), $finished ),
			'files' => $files,
			'last'  => $progress['last'],
		);
	}

	/**
	 * What the screen shows of an item.
	 *
	 * @param object $row  Item.
	 * @param int    $done Files the current user has finished.
	 * @return array<string, mixed>
	 */
	private static function view( object $row, int $done ): array {
		return array(
			'id'          => (int) $row->id,
			'title'       => $row->title,
			'description' => $row->description,
			'category'    => $row->category,
			'kind'        => $row->kind,
			'files'       => (int) $row->files,
			'lessons'     => (int) $row->lessons,
			'done'        => $done,
			'bytes'       => (int) $row->bytes,
			// Changes with every new cover, so the browser asks for it again.
			'cover'       => '' === $row->cover ? '' : substr( hash( 'sha256', $row->cover ), 0, 8 ),
			'scripts'     => (bool) $row->scripts,
			'created'     => (int) $row->created,
			'updated'     => (int) $row->updated,
		);
	}

	/**
	 * Adds an empty item.
	 *
	 * @param array<string, mixed> $values Title, description and category.
	 * @return int Item identifier.
	 * @throws Problem When it cannot be saved.
	 */
	public static function add( array $values ): int {
		global $wpdb;
		$row = self::check( $values + array( 'title' => '' ) ) + array(
			'description' => '',
			'user_id'     => get_current_user_id(),
			'created'     => time(),
			'updated'     => time(),
		);
		if ( ! $wpdb->insert( Tables::items(), $row ) ) {
			throw self::unsaved();
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Changes an item.
	 *
	 * @param int                  $id     Item identifier.
	 * @param array<string, mixed> $values Any of title, description, category and scripts.
	 * @return void
	 * @throws Problem When it cannot be saved.
	 */
	public static function update( int $id, array $values ): void {
		global $wpdb;
		self::get( $id );
		$row = self::check( $values );
		if ( $row && false === $wpdb->update( Tables::items(), $row, array( 'id' => $id ) ) ) {
			throw self::unsaved();
		}
	}

	/**
	 * Checks text for an item.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed>
	 * @throws Problem When the name is empty.
	 */
	private static function check( array $values ): array {
		$row = array();
		if ( isset( $values['title'] ) ) {
			$row['title'] = mb_substr( trim( $values['title'] ), 0, 200 );
			if ( '' === $row['title'] ) {
				throw new Problem( __( 'Give the item a name.', 'liteforge-site-tools' ), 'lfst_library_title', 400 );
			}
		}
		if ( isset( $values['description'] ) ) {
			$row['description'] = trim( $values['description'] );
		}
		if ( isset( $values['category'] ) ) {
			$row['category'] = mb_substr( trim( $values['category'] ), 0, 100 );
		}
		if ( isset( $values['scripts'] ) ) {
			$row['scripts'] = $values['scripts'] ? 1 : 0;
		}
		return $row;
	}

	/**
	 * The failure for a change that the database refused.
	 *
	 * @return Problem
	 */
	private static function unsaved(): Problem {
		return new Problem( __( 'The item could not be saved. Try again.', 'liteforge-site-tools' ), 'lfst_library_database', 500 );
	}

	/**
	 * Renames a category everywhere, also in the trash. An existing name merges the two, an empty one removes it.
	 *
	 * @param string $from Current name.
	 * @param string $to   New name.
	 * @return void
	 */
	public static function rename_category( string $from, string $to ): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, category FROM %i WHERE category = %s', Tables::items(), $from ) );
		// The database can treat different accents as equal, so the exact names are compared here.
		$ids = array_map( static fn( object $row ): int => $row->category === $from ? (int) $row->id : 0, $rows );
		$ids = implode( ',', array_filter( $ids ) );
		if ( '' !== $ids ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET category = %s WHERE id IN ( {$ids} )", Tables::items(), mb_substr( trim( $to ), 0, 100 ) ) );
		}
	}

	/**
	 * Items that hold a file with some text in its path.
	 *
	 * @param string $text Text.
	 * @return int[]
	 */
	public static function search( string $text ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT item_id FROM %i WHERE trashed = '' AND path LIKE %s LIMIT 1000", Tables::files(), '%' . $wpdb->esc_like( $text ) . '%' ) ) );
	}

	/**
	 * Notes that the files of an item have changed. The totals are counted when somebody looks, not after every file.
	 *
	 * @param int $id Item identifier.
	 * @return void
	 */
	public static function touch( int $id ): void {
		global $wpdb;
		$wpdb->update(
			Tables::items(),
			array(
				'dirty'   => 1,
				'updated' => time(),
			),
			array( 'id' => $id ),
			'%d',
			'%d'
		);
	}

	/**
	 * Counts the files of every item that has changed.
	 *
	 * @return void
	 */
	private static function settle(): void {
		global $wpdb;
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE dirty = 1 LIMIT 200', Tables::items() ) ) as $id ) {
			$id = (int) $id;
			// Cleared first: a file that arrives during the count marks the item again.
			$wpdb->update( Tables::items(), array( 'dirty' => 0 ), array( 'id' => $id ), '%d', '%d' );
			$files   = Files::all( $id );
			$summary = Types::summary( array_map( static fn( object $file ): string => $file->path, $files ) );
			$extra   = implode( ',', $summary['extra'] );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET extra = 0 WHERE item_id = %d AND extra = 1' . ( '' === $extra ? '' : " AND id NOT IN ( {$extra} )" ), Tables::files(), $id ) );
			if ( '' !== $extra ) {
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET extra = 1 WHERE id IN ( {$extra} )", Tables::files() ) );
			}
			$wpdb->update(
				Tables::items(),
				array(
					'kind'    => $summary['kind'],
					'files'   => count( $files ),
					'lessons' => count( $files ) - count( $summary['extra'] ),
					'bytes'   => array_sum( array_map( static fn( object $file ): int => $file->bytes, $files ) ),
				),
				array( 'id' => $id ),
				array( '%s', '%d', '%d', '%d' ),
				'%d'
			);
		}
	}

	/**
	 * Moves an item into or out of the trash.
	 *
	 * @param int    $id    Item identifier.
	 * @param string $token Token of the trash record, or an empty string to bring the item back.
	 * @return bool
	 */
	public static function mark( int $id, string $token ): bool {
		global $wpdb;
		return false !== $wpdb->update( Tables::items(), array( 'trashed' => $token ), array( 'id' => $id ), '%s', '%d' );
	}

	/**
	 * Deletes an item and all its files for good.
	 *
	 * @param object $item Item.
	 * @return void
	 */
	public static function erase( object $item ): void {
		global $wpdb;
		$files = $wpdb->get_results( $wpdb->prepare( 'SELECT id, stored FROM %i WHERE item_id = %d', Tables::files(), $item->id ) );
		Files::erase( $files );
		if ( '' !== $item->cover ) {
			Storage::forget( $item->cover );
		}
		$wpdb->delete( Tables::progress(), array( 'item_id' => $item->id ), '%d' );
		$wpdb->delete( Tables::items(), array( 'id' => $item->id ), '%d' );
	}
}
