<?php
/**
 * Functions other modules use to keep keys and passwords.
 *
 * They work whether or not the Connections feature is switched on.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a stored key. The constant LFST_KEY_<ID> in wp-config.php wins over the saved value.
 *
 * Never print the result, return it from REST or write it to a log.
 *
 * @param string $id Credential identifier: lowercase letters, digits, dashes and underscores.
 * @return string The key, or an empty string when there is none or it cannot be decrypted. See credential_status().
 */
function credential( string $id ): string {
	return Vault::get( $id );
}

/**
 * Describes a stored key without revealing it. Safe to show to administrators.
 *
 * @param string $id Credential identifier.
 * @return array{state: string, last4: string, constant: string, note: string} State is "none", "saved", "constant" or
 *                                                                              "locked" (the site's salts changed, so
 *                                                                              the key must be entered again).
 */
function credential_status( string $id ): array {
	return Vault::status( $id );
}

/**
 * Encrypts and saves a key. Check the user's capability first.
 *
 * @param string $id    Credential identifier.
 * @param string $value Key to store.
 * @param string $note  Optional text that is not secret, such as an account name.
 * @return true|\WP_Error
 */
function save_credential( string $id, string $value, string $note = '' ) {
	return Vault::save( $id, $value, $note );
}

/**
 * Deletes a saved key. A constant in wp-config.php is not affected.
 *
 * @param string $id Credential identifier.
 * @return void
 */
function delete_credential( string $id ): void {
	Vault::delete( $id );
}
