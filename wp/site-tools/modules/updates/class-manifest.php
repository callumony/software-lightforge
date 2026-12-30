<?php
/**
 * Signed description of a release.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Reads update.json. Nothing in it is used before its signature has been checked against the key of the installed theme.
 */
final class Manifest {

	/** Largest theme package, in bytes. */
	public const MAX_PACKAGE = 500 * MB_IN_BYTES;

	private const VERSION = '/^\d{1,6}(?:\.\d{1,6}){1,3}$/D';

	/**
	 * Whether a text was signed with a key.
	 *
	 * @param string $text      Text.
	 * @param string $signature Signature in base64.
	 * @param string $key       Public key in base64.
	 * @return bool
	 */
	public static function is_signed( string $text, string $signature, string $key ): bool {
		try {
			return sodium_crypto_sign_verify_detached( sodium_base642bin( $signature, SODIUM_BASE64_VARIANT_ORIGINAL ), $text, sodium_base642bin( $key, SODIUM_BASE64_VARIANT_ORIGINAL ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Reads and checks a manifest.
	 *
	 * @param string $json   Content of update.json.
	 * @param string $pinned Public key of the installed theme.
	 * @param string $slug   Folder name of the installed theme.
	 * @return array{version: string, date: int, package: string, sha256: string, bytes: int, requires: string, requires_php: string, tested: string, notes: string, key: string}|\WP_Error
	 */
	public static function read( string $json, string $pinned, string $slug ) {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || 1 !== ( $data['format'] ?? 0 ) || ! is_string( $data['signed'] ?? null ) || ! is_string( $data['signature'] ?? null ) || ! is_string( $data['publicKey'] ?? null ) ) {
			return self::refuse( 'format', __( 'The file at the update address is not an update file for this kind of theme. Upload the update.json that was made together with the theme ZIP.', 'liteforge-site-tools' ) );
		}
		if ( ! self::is_trusted( $pinned, $data['publicKey'], is_array( $data['keyChanges'] ?? null ) ? $data['keyChanges'] : array() ) ) {
			return self::refuse( 'key', __( 'The update is signed by somebody other than the maker of this theme, so it was refused. If the theme is now built on another computer, move the signing key to that computer and build again.', 'liteforge-site-tools' ) );
		}
		// The first line keeps a signature made for another purpose from being used here.
		if ( ! self::is_signed( "liteforge-update-1\n" . $data['signed'], $data['signature'], $data['publicKey'] ) ) {
			return self::refuse( 'signature', __( 'The update file was changed after it was signed, so it was refused. Upload the original update.json again.', 'liteforge-site-tools' ) );
		}
		$release = json_decode( $data['signed'], true );
		$text    = static fn( string $name ): string => is_array( $release ) && is_string( $release[ $name ] ?? null ) ? $release[ $name ] : '';
		if ( $text( 'theme' ) !== $slug ) {
			return self::refuse( 'theme', __( 'The update is for another theme. Check the update address.', 'liteforge-site-tools' ) );
		}
		$date  = (int) strtotime( $text( 'date' ) );
		$bytes = (int) ( $release['bytes'] ?? 0 );
		if (
			! preg_match( self::VERSION, $text( 'version' ) ) || ! preg_match( self::VERSION, $text( 'requires' ) ) || ! preg_match( self::VERSION, $text( 'requiresPhp' ) ) || $date <= 0
			|| ! preg_match( '/^[a-f0-9]{64}$/D', $text( 'sha256' ) ) || ! preg_match( '/^[a-z0-9][a-z0-9._-]{0,120}\.zip$/Di', $text( 'package' ) ) || $bytes < 1 || $bytes > self::MAX_PACKAGE
		) {
			return self::refuse( 'incomplete', __( 'The update file is incomplete. Build the theme again and upload both files.', 'liteforge-site-tools' ) );
		}
		if ( $date > time() + 2 * DAY_IN_SECONDS ) {
			return self::refuse( 'future', __( 'The update has a date in the future. Check the clock of this server and of the computer that built the theme.', 'liteforge-site-tools' ) );
		}
		return array(
			'version'      => $text( 'version' ),
			'date'         => $date,
			'package'      => $text( 'package' ),
			'sha256'       => $text( 'sha256' ),
			'bytes'        => $bytes,
			'requires'     => $text( 'requires' ),
			'requires_php' => $text( 'requiresPhp' ),
			'tested'       => preg_match( self::VERSION, $text( 'tested' ) ) ? $text( 'tested' ) : '',
			'notes'        => sanitize_textarea_field( substr( $text( 'notes' ), 0, 20000 ) ),
			'key'          => $data['publicKey'],
		);
	}

	/**
	 * Follows signed key changes from the key of the installed theme to the key of the manifest.
	 *
	 * A site that skipped the version with the new key still finds its way, because every later manifest carries the
	 * statements in which each old key names the next one.
	 *
	 * @param string $pinned  Key of the installed theme.
	 * @param string $key     Key of the manifest.
	 * @param array  $changes Statements with from, to, date and signature.
	 * @return bool
	 */
	private static function is_trusted( string $pinned, string $key, array $changes ): bool {
		$at = $pinned;
		for ( $step = 0; '' !== $at && $step <= 20; $step++ ) {
			if ( $at === $key ) {
				return true;
			}
			$next = '';
			foreach ( $changes as $change ) {
				if ( is_array( $change ) && ( $change['from'] ?? '' ) === $at && is_string( $change['to'] ?? null ) && is_string( $change['date'] ?? null ) && is_string( $change['signature'] ?? null ) && self::is_signed( "liteforge-key-change-1\n{$at}\n{$change['to']}\n{$change['date']}", $change['signature'], $at ) ) {
					$next = $change['to'];
					break;
				}
			}
			$at = $next;
		}
		return false;
	}

	/**
	 * Makes an error.
	 *
	 * @param string $code    Short code.
	 * @param string $message What is wrong and what to do.
	 * @return \WP_Error
	 */
	private static function refuse( string $code, string $message ): \WP_Error {
		return new \WP_Error( 'lfst_update_' . $code, $message, array( 'status' => 409 ) );
	}
}
