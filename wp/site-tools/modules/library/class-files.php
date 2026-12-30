<?php
/**
 * Files of an item.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Own tables; lists of identifiers are whole numbers; messages are escaped where they are shown.

/**
 * Keeps the list of files. Folders exist only as part of a path.
 */
final class Files {

	/** Most files in one item. */
	public const MAX = 5000;

	/**
	 * Files of an item that are not in the trash.
	 *
	 * @param int $item Item identifier.
	 * @return array<int, object> By identifier.
	 */
	public static function all( int $item ): array {
		global $wpdb;
		return array_map( array( self::class, 'typed' ), $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE item_id = %d AND trashed = '' ORDER BY id", Tables::files(), $item ), OBJECT_K ) );
	}

	/**
	 * One file of an item that is not in the trash.
	 *
	 * @param int $id File identifier.
	 * @return object
	 * @throws Problem When there is none.
	 */
	public static function get( int $id ): object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT f.* FROM %i f JOIN %i i ON i.id = f.item_id WHERE f.id = %d AND f.trashed = '' AND i.trashed = ''", Tables::files(), Tables::items(), $id ) );
		if ( ! $row ) {
			throw new Problem( __( 'This file does not exist any more. Reload the item to see what is in it.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
		}
		return self::typed( $row );
	}

	/**
	 * Turns database text into numbers.
	 *
	 * @param object $row Row.
	 * @return object
	 */
	private static function typed( object $row ): object {
		foreach ( array( 'id', 'item_id', 'bytes', 'extra', 'created' ) as $name ) {
			$row->$name = (int) $row->$name;
		}
		return $row;
	}

	/**
	 * Space used by all files, including those in the trash.
	 *
	 * @return array{bytes: int, trashed: int}
	 */
	public static function used(): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE( SUM( f.bytes ), 0 ) AS bytes, COALESCE( SUM( IF( f.trashed <> '' OR i.trashed <> '', f.bytes, 0 ) ), 0 ) AS trashed FROM %i f JOIN %i i ON i.id = f.item_id", Tables::files(), Tables::items() ) );
		return array(
			'bytes'   => (int) ( $row->bytes ?? 0 ),
			'trashed' => (int) ( $row->trashed ?? 0 ),
		);
	}

	/**
	 * Refuses more files than an item can hold.
	 *
	 * @param int $item Item identifier.
	 * @param int $more Files to add.
	 * @return void
	 * @throws Problem When there are too many.
	 */
	public static function room( int $item, int $more ): void {
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE item_id = %d AND trashed = ''", Tables::files(), $item ) );
		if ( $count + $more > self::MAX ) {
			/* translators: 1: largest number of files, 2: number of files the item would have. */
			throw new Problem( sprintf( __( 'One item can hold %1$d files, and this would make %2$d. Keep the files in a ZIP, or spread them over several items.', 'liteforge-site-tools' ), self::MAX, $count + $more ), 'lfst_library_many', 400 );
		}
	}

	/**
	 * Identifier of the file at a path.
	 *
	 * @param int    $item Item identifier.
	 * @param string $path Path.
	 * @return int Zero when the path is free.
	 * @phpstan-impure
	 */
	public static function at( int $item, string $path ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE item_id = %d AND path_key = %s', Tables::files(), $item, Paths::key( $path ) ) );
	}

	/**
	 * Takes over a finished file.
	 *
	 * @param int    $item   Item identifier.
	 * @param string $path   Checked path. It gets a number when it is taken.
	 * @param string $source File on disk, which is moved.
	 * @param string $crc    CRC-32 as eight hexadecimal digits, used for exports.
	 * @return int File identifier.
	 * @throws Problem When it cannot be stored.
	 */
	public static function add( int $item, string $path, string $source, string $crc ): int {
		global $wpdb;
		$bytes  = (int) filesize( $source );
		$stored = Storage::store( $source );
		$wanted = $path;
		for ( $number = 2; $number < 1000; $number++ ) {
			if ( ! self::at( $item, $path ) ) {
				// Another request can take the path at this moment. The unique key then refuses this row.
				$quiet = $wpdb->suppress_errors();
				$added = $wpdb->insert(
					Tables::files(),
					array(
						'item_id'  => $item,
						'path'     => $path,
						'path_key' => Paths::key( $path ),
						'stored'   => $stored,
						'bytes'    => $bytes,
						'crc'      => $crc,
						'created'  => time(),
					),
					array( '%d', '%s', '%s', '%s', '%d', '%s', '%d' )
				);
				$id    = (int) $wpdb->insert_id;
				$wpdb->suppress_errors( $quiet );
				if ( $added ) {
					Items::touch( $item );
					return $id;
				}
				if ( ! self::at( $item, $path ) ) {
					break;
				}
			}
			$path = Paths::numbered( $wanted, $number );
		}
		Storage::forget( $stored );
		throw new Problem( __( 'The file arrived, but the database did not accept it. Try again.', 'liteforge-site-tools' ), 'lfst_library_database', 500 );
	}

	/**
	 * Files at some paths.
	 *
	 * @param int      $item  Item identifier.
	 * @param string[] $paths Files, and folders with a slash at the end.
	 * @return array<int, object>
	 * @throws Problem When nothing is there.
	 */
	public static function at_paths( int $item, array $paths ): array {
		$found = array_filter(
			self::all( $item ),
			static function ( object $file ) use ( $paths ): bool {
				foreach ( $paths as $path ) {
					if ( Paths::matches( $file->path, $path ) ) {
						return true;
					}
				}
				return false;
			}
		);
		if ( ! $found ) {
			throw new Problem( __( 'These files are not in the item any more. Reload it to see what is in it.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
		}
		return $found;
	}

	/**
	 * Renames or moves files and folders. Nothing moves when a name is taken.
	 *
	 * @param int                                         $item  Item identifier.
	 * @param array<int, array{from: string, to: string}> $moves Files, or folders with a slash at the end.
	 * @return void
	 * @throws Problem When a new name is taken or not acceptable.
	 */
	public static function move( int $item, array $moves ): void {
		global $wpdb;
		$files = self::all( $item );
		$new   = array();
		foreach ( $moves as $move ) {
			$from = $move['from'];
			$to   = Paths::clean( rtrim( $move['to'], '/' ) );
			if ( str_ends_with( $from, '/' ) && Paths::matches( $to, $from ) ) {
				throw new Problem( __( 'A folder cannot be moved into itself.', 'liteforge-site-tools' ), 'lfst_library_name', 400 );
			}
			foreach ( $files as $id => $file ) {
				if ( Paths::matches( $file->path, $from ) ) {
					$new[ $id ] = Paths::clean( $to . mb_substr( $file->path, mb_strlen( rtrim( $from, '/' ) ) ) );
				}
			}
		}
		if ( ! $new ) {
			throw new Problem( __( 'These files are not in the item any more. Reload it to see what is in it.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
		}
		$taken = array();
		foreach ( $files as $id => $file ) {
			$key = Paths::key( $new[ $id ] ?? $file->path );
			if ( isset( $taken[ $key ] ) ) {
				/* translators: %s: path of a file. */
				throw new Problem( sprintf( __( 'There is already a file called “%s”. Choose another name or folder.', 'liteforge-site-tools' ), $new[ $id ] ?? $file->path ), 'lfst_library_taken' );
			}
			$taken[ $key ] = true;
		}
		// Temporary keys first, so files can swap names without meeting the unique key.
		$ids = implode( ',', array_keys( $new ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET path_key = CONCAT( 'moving-', id ) WHERE id IN ( {$ids} )", Tables::files() ) );
		$failed = false;
		foreach ( $new as $id => $path ) {
			$row = array(
				'path'     => $path,
				'path_key' => Paths::key( $path ),
			);
			if ( false === $wpdb->update( Tables::files(), $row, array( 'id' => $id ), '%s', '%d' ) ) {
				// Something took the name in the last moment. The file keeps its old name.
				$failed = true;
				$old    = $files[ $id ]->path;
				$wpdb->update( Tables::files(), array( 'path_key' => Paths::key( $old ) ), array( 'id' => $id ), '%s', '%d' );
			}
		}
		Items::touch( $item );
		if ( $failed ) {
			throw new Problem( __( 'Some files could not be renamed, because the item changed at the same time. Reload it and try again.', 'liteforge-site-tools' ), 'lfst_library_taken' );
		}
	}

	/**
	 * Marks files as being in the trash, which frees their names.
	 *
	 * @param int[]  $ids   File identifiers.
	 * @param string $token Token of the trash record.
	 * @return void
	 */
	public static function hide( array $ids, string $token ): void {
		global $wpdb;
		$list = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET trashed = %s, path_key = CONCAT( %s, '-', id ) WHERE id IN ( {$list} ) AND trashed = ''", Tables::files(), $token, $token ) );
	}

	/**
	 * Files of one trash record.
	 *
	 * @param string $token Token of the trash record.
	 * @return array<int, object>
	 */
	public static function hidden( string $token ): array {
		global $wpdb;
		return '' === $token ? array() : array_map( array( self::class, 'typed' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE trashed = %s', Tables::files(), $token ), OBJECT_K ) );
	}

	/**
	 * Puts files back from the trash.
	 *
	 * @param array<int, object> $files Files of one trash record.
	 * @return void
	 * @throws Problem When something else has taken a name.
	 */
	public static function show( array $files ): void {
		global $wpdb;
		foreach ( $files as $file ) {
			if ( self::at( $file->item_id, $file->path ) ) {
				/* translators: %s: path of a file. */
				throw new Problem( sprintf( __( 'The item has a new file called “%s”. Rename that one first, then restore this again.', 'liteforge-site-tools' ), $file->path ), 'lfst_library_taken' );
			}
		}
		foreach ( $files as $file ) {
			$row = array(
				'trashed'  => '',
				'path_key' => Paths::key( $file->path ),
			);
			if ( false === $wpdb->update( Tables::files(), $row, array( 'id' => $file->id ), '%s', '%d' ) ) {
				throw new Problem( __( 'Some files could not be restored, because the item changed at the same time. Try again.', 'liteforge-site-tools' ), 'lfst_library_taken' );
			}
		}
	}

	/**
	 * Deletes files for good, from the disk first.
	 *
	 * @param array<int, object> $files Files.
	 * @return void
	 * @throws Problem When the server refuses to delete one.
	 */
	public static function erase( array $files ): void {
		global $wpdb;
		$gone = array();
		$left = false;
		foreach ( $files as $file ) {
			if ( Storage::forget( $file->stored ) ) {
				$gone[] = (int) $file->id;
			} else {
				$left = true;
			}
		}
		foreach ( array_chunk( $gone, 500 ) as $part ) {
			$list = implode( ',', $part );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ( {$list} )", Tables::files() ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE file_id IN ( {$list} )", Tables::progress() ) );
		}
		if ( $left ) {
			throw new Problem( __( 'Some files could not be deleted. The web server may not be allowed to delete them, or another program is using them. Try again later.', 'liteforge-site-tools' ), 'lfst_library_write', 500 );
		}
	}
}
