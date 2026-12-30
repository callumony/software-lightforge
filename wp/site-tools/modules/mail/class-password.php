<?php
/**
 * Mail server password.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the password in the encrypted storage of the connections module, together with the host it belongs to.
 *
 * A saved password is only used for that host. Otherwise anyone who can change the settings could send it to a server
 * of their own and read it there.
 */
final class Password {

	private const ID       = 'smtp';
	private const CONSTANT = 'LFST_KEY_SMTP';
	private const STORAGE  = 'Liteforge\SiteTools\Connections\\';

	/**
	 * Whether passwords can be saved here. The functions belong to another module, which may be missing.
	 *
	 * @return bool
	 */
	public static function has_storage(): bool {
		return null !== self::find( 'save_credential' );
	}

	/**
	 * Finds a function of the encrypted storage.
	 *
	 * @param string $name Function name.
	 * @return callable|null
	 */
	private static function find( string $name ): ?callable {
		$callback = self::STORAGE . $name;
		return is_callable( $callback ) ? $callback : null;
	}

	/**
	 * Calls a function of the encrypted storage.
	 *
	 * @param string $name    Function name.
	 * @param string ...$args Arguments.
	 * @return mixed Null when the storage is missing.
	 */
	private static function storage( string $name, string ...$args ) {
		$callback = self::find( $name );
		return $callback ? $callback( ...$args ) : null;
	}

	/**
	 * Value of the constant in wp-config.php.
	 *
	 * @return string
	 */
	private static function constant_value(): string {
		return defined( self::CONSTANT ) && is_string( constant( self::CONSTANT ) ) ? trim( constant( self::CONSTANT ) ) : '';
	}

	/**
	 * Describes the password without revealing any of it.
	 *
	 * @param string $host Mail server.
	 * @return string One of none, saved, constant, locked (cannot be decrypted) and other_host (saved for another server).
	 */
	public static function state( string $host ): string {
		if ( '' !== self::constant_value() ) {
			return 'constant';
		}
		$status = self::storage( 'credential_status', self::ID );
		if ( ! is_array( $status ) || 'none' === $status['state'] ) {
			return 'none';
		}
		if ( 'locked' === $status['state'] ) {
			return 'locked';
		}
		return $status['note'] === $host ? 'saved' : 'other_host';
	}

	/**
	 * The password for a mail server.
	 *
	 * @param string $host Mail server.
	 * @return string Empty when there is none for this server.
	 */
	public static function get( string $host ): string {
		$state = self::state( $host );
		if ( 'constant' === $state ) {
			return self::constant_value();
		}
		return 'saved' === $state ? (string) self::storage( 'credential', self::ID ) : '';
	}

	/**
	 * Says why there is no usable password.
	 *
	 * @param string $host Mail server.
	 * @return string Empty when there is one.
	 */
	public static function problem( string $host ): string {
		switch ( self::state( $host ) ) {
			case 'none':
				return self::has_storage()
					? __( 'No password is saved for the mail server. Enter it on this screen.', 'liteforge-site-tools' )
					/* translators: %s: constant name. */
					: sprintf( __( 'There is no password for the mail server. Add %s to wp-config.php.', 'liteforge-site-tools' ), self::CONSTANT );
			case 'locked':
				return __( 'The saved password can no longer be read, because the security keys in wp-config.php have changed. Enter it again.', 'liteforge-site-tools' );
			case 'other_host':
				return __( 'The saved password belongs to another mail server and is never sent to a new one. Enter the password for this server.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Facts for the settings screen.
	 *
	 * @param string $host Mail server.
	 * @return array{state: string, constant: string, storage: bool}
	 */
	public static function describe( string $host ): array {
		return array(
			'state'    => self::state( $host ),
			'constant' => self::CONSTANT,
			'storage'  => self::has_storage(),
		);
	}

	/**
	 * Saves the password for a mail server.
	 *
	 * @param string $value Password.
	 * @param string $host  Mail server it belongs to.
	 * @return true|\WP_Error
	 */
	public static function save( string $value, string $host ) {
		$value = trim( $value );
		$host  = strtolower( trim( $host ) );
		if ( ! self::has_storage() ) {
			/* translators: %s: constant name. */
			return new \WP_Error( 'lfst_mail_storage', sprintf( __( 'Passwords cannot be saved here, because the encrypted storage is missing. Add %s to wp-config.php instead.', 'liteforge-site-tools' ), self::CONSTANT ), array( 'status' => 409 ) );
		}
		if ( ! Server::is_host( $host ) ) {
			return Mail::invalid( __( 'Enter the mail server first. The password is saved for that server only.', 'liteforge-site-tools' ) );
		}
		if ( '' === $value || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return Mail::invalid( __( 'The password is empty or contains a line break. Copy it again.', 'liteforge-site-tools' ) );
		}
		// Google shows app passwords in four groups. The spaces are not part of the password.
		if ( preg_match( '/^[a-z]{4}(?: [a-z]{4}){3}$/D', $value ) ) {
			$value = str_replace( ' ', '', $value );
		}
		return self::storage( 'save_credential', self::ID, $value, $host );
	}

	/**
	 * Deletes the saved password.
	 *
	 * @return void
	 */
	public static function delete(): void {
		self::storage( 'delete_credential', self::ID );
	}

	/**
	 * Removes the password from text, in every form in which it is sent. Some servers repeat what they received.
	 *
	 * @param string $text     Text from a mail server.
	 * @param string $host     Mail server.
	 * @param string $username User name.
	 * @return string
	 */
	public static function redact( string $text, string $host, string $username ): string {
		$password = self::get( $host );
		if ( '' === $password ) {
			return $text;
		}
		$encode = static fn( string $value ): string => sodium_bin2base64( $value, SODIUM_BASE64_VARIANT_ORIGINAL );
		return str_replace( array( $encode( "\0{$username}\0{$password}" ), $encode( $password ), $password ), '[…]', $text );
	}
}
