<?php
/**
 * Encrypted storage for keys.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts secrets with a key derived from the salts in wp-config.php.
 *
 * This protects a copy of the database on its own, such as a leaked backup. It does not protect against anyone who can
 * read wp-config.php or run code on the server, because the site itself must be able to decrypt.
 */
final class Vault {

	private const OPTION     = 'lfst_credentials';
	private const MAX_LENGTH = 16384;

	/**
	 * Reads a secret.
	 *
	 * @param string $id Credential identifier.
	 * @return string Empty when missing or unreadable.
	 */
	public static function get( string $id ): string {
		$constant = self::constant_value( $id );
		if ( '' !== $constant ) {
			return $constant;
		}
		$record = self::records()[ $id ] ?? null;
		return $record ? (string) self::open( $record['box'], "credential:{$id}" ) : '';
	}

	/**
	 * Describes a secret without revealing it.
	 *
	 * @param string $id Credential identifier.
	 * @return array{state: string, last4: string, constant: string, note: string}
	 */
	public static function status( string $id ): array {
		$constant = self::constant_value( $id );
		$record   = self::records()[ $id ] ?? null;
		$result   = array(
			'state'    => 'none',
			'last4'    => '',
			'constant' => self::constant_name( $id ),
			'note'     => '',
		);
		if ( '' !== $constant ) {
			$result['state'] = 'constant';
			$result['last4'] = self::last4( $constant );
		} elseif ( $record ) {
			$result['state'] = null === self::open( $record['box'], "credential:{$id}" ) ? 'locked' : 'saved';
			$result['last4'] = $record['last4'];
			$result['note']  = $record['note'];
		}
		return $result;
	}

	/**
	 * Encrypts and saves a secret.
	 *
	 * @param string $id    Credential identifier.
	 * @param string $value Secret.
	 * @param string $note  Text that is not secret.
	 * @return true|\WP_Error
	 */
	public static function save( string $id, string $value, string $note = '' ) {
		if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/D', $id ) ) {
			return new \WP_Error( 'lfst_credential_id', __( 'The key was not saved because its identifier is not valid.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		if ( '' === $value || strlen( $value ) > self::MAX_LENGTH ) {
			return new \WP_Error( 'lfst_credential_value', __( 'Enter the key. It can have up to 16,384 characters.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		if ( '' !== self::constant_value( $id ) ) {
			/* translators: %s: constant name. */
			return new \WP_Error( 'lfst_credential_constant', sprintf( __( 'This key is set by %s in wp-config.php. Change it there, or remove that line to save a key here.', 'liteforge-site-tools' ), self::constant_name( $id ) ), array( 'status' => 409 ) );
		}
		$records        = self::records();
		$records[ $id ] = array(
			'box'   => self::seal( $value, "credential:{$id}" ),
			'last4' => self::last4( $value ),
			'note'  => sanitize_text_field( $note ),
		);
		update_option( self::OPTION, $records, false );
		return true;
	}

	/**
	 * Deletes a saved secret.
	 *
	 * @param string $id Credential identifier.
	 * @return void
	 */
	public static function delete( string $id ): void {
		$records = self::records();
		if ( ! isset( $records[ $id ] ) ) {
			return;
		}
		unset( $records[ $id ] );
		if ( $records ) {
			update_option( self::OPTION, $records, false );
		} else {
			delete_option( self::OPTION );
		}
	}

	/**
	 * Encrypts text.
	 *
	 * @param string $plain   Text.
	 * @param string $context What the text is for. The same value is needed to decrypt it, so a box cannot be moved.
	 * @return string
	 */
	public static function seal( string $plain, string $context ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		return base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plain, $context, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Binary data in a text column.
	}

	/**
	 * Decrypts text.
	 *
	 * @param string $box     Result of seal().
	 * @param string $context Value given to seal().
	 * @return string|null Null when the salts changed or the data was altered.
	 */
	public static function open( string $box, string $context ): ?string {
		$raw  = (string) base64_decode( $box, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- See seal().
		$size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ( strlen( $raw ) < $size + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $size ), $context, substr( $raw, 0, $size ), self::key() );
		} catch ( \SodiumException $error ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}

	/**
	 * Whether wp-config.php has no usable salts. WordPress then keeps them in the database, next to the encrypted keys.
	 *
	 * @return bool
	 */
	public static function has_weak_salts(): bool {
		foreach ( array( 'AUTH_KEY', 'AUTH_SALT' ) as $name ) {
			if ( ! defined( $name ) || strlen( (string) constant( $name ) ) < 16 || 'put your unique phrase here' === constant( $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Name of the constant that overrides a secret.
	 *
	 * @param string $id Credential identifier.
	 * @return string
	 */
	public static function constant_name( string $id ): string {
		return 'LFST_KEY_' . strtoupper( str_replace( '-', '_', $id ) );
	}

	/**
	 * Value from wp-config.php.
	 *
	 * @param string $id Credential identifier.
	 * @return string
	 */
	private static function constant_value( string $id ): string {
		$name = self::constant_name( $id );
		return defined( $name ) && is_string( constant( $name ) ) ? trim( constant( $name ) ) : '';
	}

	/**
	 * Saved records.
	 *
	 * @return array<string, array{box: string, last4: string, note: string}>
	 */
	private static function records(): array {
		$records = get_option( self::OPTION, array() );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * Last four characters, or nothing when they would give away too much of a short secret.
	 *
	 * @param string $value Secret.
	 * @return string
	 */
	private static function last4( string $value ): string {
		return strlen( $value ) >= 16 && preg_match( '/[A-Za-z0-9_-]{4}$/D', $value, $match ) ? $match[0] : '';
	}

	/**
	 * Encryption key.
	 *
	 * @return string
	 */
	private static function key(): string {
		return hash_hkdf( 'sha256', wp_salt( 'auth' ), SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'lfst-credentials-v1' );
	}
}
