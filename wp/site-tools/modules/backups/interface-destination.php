<?php
/**
 * Contract for off-site storage.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * A place outside this server that receives copies of backups.
 *
 * Add one with the lfst_backup_destinations filter:
 *
 *     add_filter( 'lfst_backup_destinations', function ( $destinations ) {
 *         $destinations['nas'] = new My_Nas();
 *         return $destinations;
 *     } );
 *
 * Every method may throw an exception. Its message is shown to the owner and sent by email, so it must say what to do
 * and must never hold a password or key.
 */
interface Destination {

	/**
	 * Name shown to the owner.
	 *
	 * @return string
	 */
	public function title(): string;

	/**
	 * Whether the owner has set this destination up. Nothing is sent while this is false.
	 *
	 * @return bool
	 */
	public function is_ready(): bool;

	/**
	 * Sends the next piece of a file. Called again until it returns true, possibly in a later request.
	 *
	 * One call should take a few seconds at most.
	 *
	 * @param string               $file  Full path of the file.
	 * @param string               $name  Name for the copy, with forward slashes. Unique for each file.
	 * @param array<string, mixed> $state Whatever is needed to continue, updated in place. Empty at first. It is stored
	 *                                    as JSON, so no secrets and no binary text.
	 * @return bool Whether the file has arrived complete.
	 */
	public function send( string $file, string $name, array &$state ): bool;

	/**
	 * Drops an unfinished transfer.
	 *
	 * @param string               $name  Name for the copy.
	 * @param array<string, mixed> $state State from send().
	 * @return void
	 */
	public function abandon( string $name, array $state ): void;

	/**
	 * Deletes a copy. A copy that no longer exists is not an error.
	 *
	 * @param string $name Name of the copy.
	 * @return void
	 */
	public function delete( string $name ): void;

	/**
	 * Checks the connection by writing and deleting a small file.
	 *
	 * @return void
	 */
	public function test(): void;
}
