<?php
/**
 * Records that belong to other modules.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Implements the lfst_trash_record and lfst_restore_record contract.
 */
final class Modules implements Kind {

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'lfst_trash_record', array( self::class, 'store' ), 10, 5 );
	}

	/**
	 * Stores another module's record.
	 *
	 * @param bool                 $stored Whether something has stored it already.
	 * @param string               $type   Record type, up to 64 letters, digits, dots, dashes or underscores.
	 * @param int|string           $id     Identifier the module uses.
	 * @param string               $label  Name shown to people.
	 * @param array<string, mixed> $data   Everything the module needs to put the record back. Scalars, null and arrays only.
	 * @return bool True when the bin has the record, so the module can delete it.
	 */
	public static function store( $stored, $type = '', $id = '', $label = '', $data = array() ): bool {
		if ( $stored ) {
			return true;
		}
		if ( ! is_string( $type ) || ! preg_match( '/^[A-Za-z0-9_.-]{1,64}$/D', $type ) || ! is_scalar( $id ) || strlen( (string) $id ) > 191 || ! is_scalar( $label ) || ! is_array( $data ) ) {
			_doing_it_wrong( 'lfst_trash_record', 'The record was not stored. Send a type, an identifier, a name and an array of data.', '1.0.0' );
			return false;
		}
		if ( ! Bin::collects( 'module', $type, (string) $id, false ) ) {
			return false;
		}
		return (bool) Store::add( 'module', $type, (string) $id, (string) $label, $data );
	}

	/**
	 * Name and capability for a record type.
	 *
	 * @param string $type Record type.
	 * @return array{label: string, capability: string}
	 */
	public static function type( string $type ): array {
		/**
		 * Filters how other modules' records are named in the bin and who may restore or delete them.
		 *
		 * @param array<string, array{label?: string, capability?: string}> $types Keyed by record type. The capability is
		 *                                                                         manage_options unless a module sets one.
		 */
		$types = apply_filters( 'lfst_trash_types', array() );
		$own   = is_array( $types[ $type ] ?? null ) ? $types[ $type ] : array();
		return array(
			'label'      => (string) ( $own['label'] ?? ucfirst( str_replace( array( '_', '-', '.' ), ' ', $type ) ) ),
			'capability' => (string) ( $own['capability'] ?? 'manage_options' ),
		);
	}

	/**
	 * Whether the current user may act on a record.
	 *
	 * @param object $item   Record.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public function can( object $item, string $action ): bool {
		return current_user_can( self::type( $item->type )['capability'] );
	}

	/**
	 * List details of a record.
	 *
	 * @param object $item Record.
	 * @return array{name: string, typeLabel: string, user: int|null, size: int|null}
	 */
	public function describe( object $item ): array {
		return array(
			'name'      => '' === $item->label ? $item->object_id : $item->label,
			'typeLabel' => self::type( $item->type )['label'],
			'user'      => $item->user_id,
			'size'      => $item->size,
		);
	}

	/**
	 * Conflicts are reported by the module that owns the record when it tries to restore it.
	 *
	 * @param object $item Record.
	 * @return string[]
	 */
	public function conflicts( object $item ): array {
		return array();
	}

	/**
	 * Asks the owning module to put its record back.
	 *
	 * @param object $item Record.
	 * @return true|\WP_Error
	 */
	public function restore( object $item ) {
		if ( ! Store::claim( $item->id, 'ready', 'restoring' ) ) {
			return Bin::busy();
		}
		try {
			/**
			 * Filters the result of restoring a module's record. Return true when it is back, or an error that explains
			 * why it is not. Never overwrite something that has taken its place. An error keeps the record in the bin.
			 *
			 * @param bool|\WP_Error $restored Result so far.
			 * @param string         $type     Record type.
			 * @param string         $id       Original identifier.
			 * @param array          $data     Data given to lfst_trash_record.
			 */
			$result = apply_filters( 'lfst_restore_record', false, $item->type, $item->object_id, $item->data );
		} catch ( \Throwable $error ) {
			$result = new \WP_Error( 'lfst_not_restored', $error->getMessage() );
		}
		if ( true === $result ) {
			Store::delete( $item->id );
			return true;
		}
		Store::claim( $item->id, 'restoring', 'ready' );
		return is_wp_error( $result ) ? $result : new \WP_Error( 'lfst_no_owner', __( 'The feature this came from is turned off. Turn it on, then restore this again.', 'liteforge-site-tools' ) );
	}

	/**
	 * What deleting a record removes.
	 *
	 * @param object $item Record.
	 * @return array{removes: string[], keeps: string[]}
	 */
	public function preview( object $item ): array {
		return array(
			'removes' => array( __( 'The record and any files stored only for it', 'liteforge-site-tools' ) ),
			'keeps'   => array(),
		);
	}

	/**
	 * Permanently deletes a record.
	 *
	 * @param object $item      Record.
	 * @param bool   $uninstall Not used for records.
	 * @return true|\WP_Error
	 */
	public function purge( object $item, bool $uninstall = false ) {
		if ( ! Store::claim( $item->id, 'ready', 'purging' ) ) {
			return Bin::busy();
		}
		try {
			/**
			 * Filters whether a module's record can be permanently deleted. Modules that keep files for a record delete
			 * them here. Return an error to keep the record in the bin.
			 *
			 * @param bool|\WP_Error $allowed Result so far.
			 * @param string         $type    Record type.
			 * @param string         $id      Original identifier.
			 * @param array          $data    Data given to lfst_trash_record.
			 */
			$result = apply_filters( 'lfst_purge_record', true, $item->type, $item->object_id, $item->data );
		} catch ( \Throwable $error ) {
			$result = new \WP_Error( 'lfst_not_deleted', $error->getMessage() );
		}
		if ( is_wp_error( $result ) ) {
			Store::claim( $item->id, 'purging', 'ready' );
			return $result;
		}
		Store::delete( $item->id );
		return true;
	}

	/**
	 * Returns a record to the bin after an interrupted change. The owning module decides again on the next attempt.
	 *
	 * @param object $item Record.
	 * @return void
	 */
	public static function recover( object $item ): void {
		Store::claim( $item->id, $item->state, 'ready' );
	}
}
