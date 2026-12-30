<?php
/**
 * Trash.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Trash\Store;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own tables.

/**
 * Hands deleted items and files to the trash feature. The files stay where they are until the trash is emptied.
 */
final class Bin {

	private const ITEM = 'library-item';
	private const FILE = 'library-file';

	/** Option with the time of the last clean-up. */
	private const SWEPT = 'lfst_library_swept';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'lfst_trash_types', array( self::class, 'types' ) );
		add_filter( 'lfst_restore_record', array( self::class, 'restore' ), 10, 4 );
		add_filter( 'lfst_purge_record', array( self::class, 'purge' ), 10, 4 );
	}

	/**
	 * Names the records in the trash and says who may act on them.
	 *
	 * @param array<string, array<string, string>> $types Types.
	 * @return array<string, array<string, string>>
	 */
	public static function types( $types ): array {
		$types               = (array) $types;
		$types[ self::ITEM ] = array(
			'label'      => __( 'Library item', 'liteforge-site-tools' ),
			'capability' => Access::capability(),
		);
		$types[ self::FILE ] = array(
			'label'      => __( 'Library files', 'liteforge-site-tools' ),
			'capability' => Access::capability(),
		);
		return $types;
	}

	/**
	 * Whether deleted things can be restored.
	 *
	 * @return bool
	 */
	public static function is_on(): bool {
		return null !== Plugin::module( 'trash' ) && Plugin::is_enabled( 'trash' );
	}

	/**
	 * Deletes an item.
	 *
	 * @param object $item Item.
	 * @return bool True when it is in the trash, false when it was deleted for good.
	 */
	public static function item( object $item ): bool {
		$token = bin2hex( random_bytes( 16 ) );
		/** This filter is documented in ARCHITECTURE.md and implemented by modules/trash/class-modules.php */
		if ( apply_filters( 'lfst_trash_record', false, self::ITEM, (string) $item->id, $item->title, array( 'token' => $token ) ) ) {
			Items::mark( (int) $item->id, $token );
			return true;
		}
		Items::erase( $item );
		return false;
	}

	/**
	 * Deletes a file or folder of an item.
	 *
	 * @param object $item Item.
	 * @param string $path File, or folder with a slash at the end.
	 * @return bool True when it is in the trash, false when it was deleted for good.
	 */
	public static function path( object $item, string $path ): bool {
		$files = Files::at_paths( (int) $item->id, array( $path ) );
		$token = bin2hex( random_bytes( 16 ) );
		/** This filter is documented in ARCHITECTURE.md and implemented by modules/trash/class-modules.php */
		$kept = (bool) apply_filters( 'lfst_trash_record', false, self::FILE, (string) $item->id, "{$path} ({$item->title})", array( 'token' => $token ) );
		if ( $kept ) {
			Files::hide( array_keys( $files ), $token );
		} else {
			Files::erase( $files );
		}
		Items::touch( (int) $item->id );
		return $kept;
	}

	/**
	 * Restores an item or files.
	 *
	 * @param bool|\WP_Error       $restored Result so far.
	 * @param string               $type     Record type.
	 * @param string               $id       Item identifier.
	 * @param array<string, mixed> $data     Data of the record.
	 * @return bool|\WP_Error
	 * @throws Problem Never leaves this method.
	 */
	public static function restore( $restored, $type, $id, $data ) {
		if ( true === $restored || ! in_array( $type, array( self::ITEM, self::FILE ), true ) ) {
			return $restored;
		}
		$token = (string) ( $data['token'] ?? '' );
		try {
			$item = Items::find( (int) $id );
			if ( ! $item ) {
				throw new Problem( __( 'The item was deleted for good, so this cannot be restored.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
			}
			if ( self::ITEM === $type ) {
				return '' === $item->trashed || ( $item->trashed === $token && Items::mark( (int) $id, '' ) );
			}
			if ( '' !== $item->trashed ) {
				/* translators: %s: name of a library item. */
				throw new Problem( sprintf( __( 'These files belong to “%s”, which is in the trash too. Restore that item first.', 'liteforge-site-tools' ), $item->title ) );
			}
			Files::show( Files::hidden( $token ) );
			Items::touch( (int) $id );
			return true;
		} catch ( Problem $problem ) {
			return $problem->to_error();
		}
	}

	/**
	 * Deletes the files of a record when it leaves the trash for good.
	 *
	 * @param bool|\WP_Error       $allowed Result so far.
	 * @param string               $type    Record type.
	 * @param string               $id      Item identifier.
	 * @param array<string, mixed> $data    Data of the record.
	 * @return bool|\WP_Error
	 */
	public static function purge( $allowed, $type, $id, $data ) {
		if ( is_wp_error( $allowed ) || ! in_array( $type, array( self::ITEM, self::FILE ), true ) ) {
			return $allowed;
		}
		$token = (string) ( $data['token'] ?? '' );
		try {
			if ( self::FILE === $type ) {
				Files::erase( Files::hidden( $token ) );
				return $allowed;
			}
			$item = Items::find( (int) $id );
			// The token must match: an item that is in use again is never deleted by an old record.
			if ( $item && '' !== $token && $item->trashed === $token ) {
				Items::erase( $item );
			}
			return $allowed;
		} catch ( Problem $problem ) {
			return $problem->to_error();
		}
	}

	/**
	 * Once a day, deletes files whose trash record is gone.
	 *
	 * The trash can be emptied while the library is switched off. Nobody deletes its files then, although their owner
	 * was told that they are gone.
	 *
	 * @return void
	 */
	public static function sweep(): void {
		global $wpdb;
		if ( ! self::is_on() || time() - (int) get_option( self::SWEPT, 0 ) < DAY_IN_SECONDS ) {
			return;
		}
		update_option( self::SWEPT, time(), false );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE trashed <> '' LIMIT 100", Tables::items() ) ) as $item ) {
			if ( ! Store::containing( 'module', self::ITEM, $item->trashed ) ) {
				Items::erase( $item );
			}
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT trashed FROM %i WHERE trashed <> '' LIMIT 100", Tables::files() ) ) as $token ) {
			if ( ! Store::containing( 'module', self::FILE, $token ) ) {
				Files::erase( Files::hidden( $token ) );
			}
		}
	}
}
