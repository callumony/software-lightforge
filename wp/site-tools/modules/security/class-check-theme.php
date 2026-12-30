<?php
/**
 * Compares the active theme with the file list it was delivered with.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Finds changed, missing and unknown theme files.
 */
final class Check_Theme {

	private const LIST = 'integrity.json';
	private const KEY  = 'lfst_security_theme_key';

	/** Files from earlier versions that pages still use, by theme. The updates module writes this list. */
	private const KEPT = 'lfst_theme_kept';

	/**
	 * Runs one step.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		$dir = untrailingslashit( wp_normalize_path( get_template_directory() ) );
		if ( ! is_file( $dir . '/' . self::LIST ) ) {
			$scan->check( 'theme', 'not_checked', 'theme_no_list' );
			return true;
		}
		$list  = json_decode( Files::read( $dir . '/' . self::LIST, 20 * MB_IN_BYTES ), true );
		$files = is_array( $list ) && is_array( $list['files'] ?? null ) ? $list['files'] : array();
		if ( ! $files || ! is_string( $list['version'] ?? null ) ) {
			$scan->add( 'theme_signature', Files::relative( $dir . '/' . self::LIST ) );
			$scan->check( 'theme', 'not_checked', 'theme_bad_list' );
			return true;
		}
		$kept = get_option( self::KEPT );
		$kept = is_array( $kept ) && is_array( $kept[ get_template() ] ?? null ) ? $kept[ get_template() ] : array();
		if ( ! $scan->cursor ) {
			$scan->cursor = array(
				'walk'   => Files::start( array( $dir ) ),
				'signed' => self::signature( $list, get_template() ),
			);
			if ( 'wrong' === $scan->cursor['signed'] ) {
				$scan->add( 'theme_signature', Files::relative( $dir . '/' . self::LIST ) );
			} elseif ( 'new_key' === $scan->cursor['signed'] ) {
				$scan->add( 'theme_key', Files::relative( $dir . '/' . self::LIST ), array(), (string) $list['publicKey'] );
			}
			foreach ( array_keys( $files ) as $name ) {
				if ( 0 === validate_file( (string) $name ) && ! is_file( $dir . '/' . $name ) ) {
					$scan->add( 'theme_missing', Files::relative( $dir . '/' . $name ) );
				}
			}
		}
		$done = Files::walk(
			$scan->cursor['walk'],
			$clock,
			static function ( $path ) use ( $scan, $dir, $files, $kept ) {
				$name = substr( $path, strlen( $dir ) + 1 );
				if ( self::LIST === $name ) {
					return;
				}
				$actual = (string) hash_file( 'sha256', $path );
				if ( ! isset( $files[ $name ] ) && isset( $kept[ $name ] ) && hash_equals( (string) $kept[ $name ], $actual ) ) {
					return;
				}
				if ( ! isset( $files[ $name ] ) ) {
					$scan->add( 'theme_unknown', Files::relative( $path ), array(), $actual );
				} elseif ( ! hash_equals( (string) $files[ $name ], $actual ) ) {
					$scan->add( 'theme_changed', Files::relative( $path ), array(), $actual );
				}
			}
		);
		if ( $done ) {
			$unsigned = in_array( $scan->cursor['signed'], array( 'wrong', 'unknown' ), true );
			$scan->check( 'theme', $unsigned ? 'partly' : 'checked', $unsigned ? 'theme_unsigned' : 'theme_compared', array( count( $files ) ) );
		}
		return $done;
	}

	/**
	 * Remembers the key of an update that the updates module has verified, so that a new key does not raise an alarm.
	 *
	 * @param string $theme Theme folder name.
	 * @param string $key   Public key.
	 * @return void
	 */
	public static function trust( string $theme, string $key ): void {
		$known = get_option( self::KEY );
		$known = is_array( $known ) ? $known : array();
		if ( '' !== $key && ( $known[ $theme ] ?? '' ) !== $key ) {
			$known[ $theme ] = $key;
			update_option( self::KEY, $known, false );
		}
	}

	/**
	 * Verifies the signature of the list and remembers its key.
	 *
	 * @param array  $data  Decoded list.
	 * @param string $theme Theme folder name.
	 * @return string valid, wrong, new_key, or unknown when this server cannot verify signatures.
	 */
	private static function signature( array $data, string $theme ): string {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! function_exists( 'sodium_base642bin' ) ) {
			return 'unknown';
		}
		$key = (string) ( $data['publicKey'] ?? '' );
		try {
			$valid = 'ed25519-sha256' === ( $data['algorithm'] ?? '' ) && sodium_crypto_sign_verify_detached(
				sodium_base642bin( (string) ( $data['signature'] ?? '' ), SODIUM_BASE64_VARIANT_ORIGINAL ),
				$data['version'] . "\n" . wp_json_encode( $data['files'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				sodium_base642bin( $key, SODIUM_BASE64_VARIANT_ORIGINAL )
			);
		} catch ( \Throwable $e ) {
			$valid = false;
		}
		if ( ! $valid ) {
			return 'wrong';
		}
		$known = get_option( self::KEY );
		$known = is_array( $known ) ? $known : array();
		if ( isset( $known[ $theme ] ) && $known[ $theme ] !== $key ) {
			return 'new_key';
		}
		if ( ! isset( $known[ $theme ] ) ) {
			$known[ $theme ] = $key;
			update_option( self::KEY, $known, false );
		}
		return 'valid';
	}
}
