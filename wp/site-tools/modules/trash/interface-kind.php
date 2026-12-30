<?php
/**
 * Contract for each kind of item in the bin.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Handles one kind of deleted item. An item is a WP_Post, a WP_Comment or a row from Store.
 */
interface Kind {

	/**
	 * Whether the current user may restore or permanently delete an item.
	 *
	 * @param object $item   Item.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public function can( object $item, string $action ): bool;

	/**
	 * Name, type label and size for the list.
	 *
	 * @param object $item Item.
	 * @return array{name: string, typeLabel: string, user: int|null, size: int|null}
	 */
	public function describe( object $item ): array;

	/**
	 * What would differ from the original if the item were restored now.
	 *
	 * @param object $item Item.
	 * @return string[]|\WP_Error Sentences for the owner, or an error when it cannot be restored at all.
	 */
	public function conflicts( object $item );

	/**
	 * Puts the item back, using the changes conflicts() describes where they are needed.
	 *
	 * @param object $item Item.
	 * @return true|\WP_Error
	 */
	public function restore( object $item );

	/**
	 * What permanent deletion removes and what it leaves.
	 *
	 * @param object $item Item.
	 * @return array{removes: string[], keeps: string[], uninstall?: bool}
	 */
	public function preview( object $item ): array;

	/**
	 * Permanently deletes the item.
	 *
	 * @param object $item      Item.
	 * @param bool   $uninstall Whether the user also agreed to run a plugin's own uninstall routine.
	 * @return true|\WP_Error
	 */
	public function purge( object $item, bool $uninstall = false );
}
