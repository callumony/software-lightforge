<?php
/**
 * Passwords and keys.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

use Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps secrets in the encrypted store of the Connections module, which works even while that module is switched off.
 */
final class Secrets {

	/** Secrets this module keeps, by short name. */
	public const NAMES = array( 'password', 's3' );

	/** Shortest accepted backup password. */
	public const MIN_PASSWORD = 10;

	/**
	 * Name in the encrypted store.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	private static function stored( string $name ): string {
		return 'backups_' . ( 's3' === $name ? 's3_secret' : $name );
	}

	/**
	 * Reads a secret. Never print or log the result.
	 *
	 * @param string $name Short name.
	 * @return string Empty when there is none or it cannot be decrypted.
	 */
	public static function get( string $name ): string {
		return function_exists( 'Liteforge\SiteTools\Connections\credential' ) ? Connections\credential( self::stored( $name ) ) : '';
	}

	/**
	 * Whether a secret is saved, without revealing any of it.
	 *
	 * @param string $name Short name.
	 * @return string "none", "saved", "constant" or "locked".
	 */
	public static function state( string $name ): string {
		return function_exists( 'Liteforge\SiteTools\Connections\credential_status' ) ? Connections\credential_status( self::stored( $name ) )['state'] : 'none';
	}

	/**
	 * Saves or removes a secret.
	 *
	 * @param string $name  Short name.
	 * @param string $value Secret, or an empty string to remove it.
	 * @return true|\WP_Error
	 */
	public static function set( string $name, string $value ) {
		if ( ! function_exists( 'Liteforge\SiteTools\Connections\save_credential' ) ) {
			return new \WP_Error( 'lfst_no_vault', __( 'Passwords cannot be stored, because the Connections feature is missing from this copy of the software.', 'liteforge-site-tools' ), array( 'status' => 501 ) );
		}
		if ( '' === $value ) {
			Connections\delete_credential( self::stored( $name ) );
			return true;
		}
		$problem = 'password' === $name ? self::check_password( $value ) : '';
		if ( '' !== $problem ) {
			return new \WP_Error( 'lfst_backup_password', $problem, array( 'status' => 400 ) );
		}
		return Connections\save_credential( self::stored( $name ), $value );
	}

	/**
	 * Checks a new backup password.
	 *
	 * @param string $password Password.
	 * @return string What is wrong with it, or an empty string.
	 */
	public static function check_password( string $password ): string {
		if ( strlen( $password ) < self::MIN_PASSWORD || strlen( $password ) > 200 ) {
			/* translators: %d: number of characters. */
			return sprintf( __( 'Use a password of at least %d characters.', 'liteforge-site-tools' ), self::MIN_PASSWORD );
		}
		return '';
	}
}
