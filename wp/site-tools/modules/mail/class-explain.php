<?php
/**
 * Mail server errors in plain words.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a failed step into what happened and what to change.
 */
final class Explain {

	private const MAX_LENGTH = 400;

	/** System error numbers of Linux, Windows and macOS. */
	private const REFUSED = array( 111, 10061, 61 );
	private const TIMEOUT = array( 110, 10060, 60 );
	private const BLOCKED = array( 13, 101, 113, 10013, 10051, 10065, 51, 65 );

	/**
	 * Explains a failure.
	 *
	 * @param array<string, mixed> $failure  Result of Smtp::failure().
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return array{stage: string, text: string, reply: string} Stage is connect, encryption, signin, sender, recipient
	 *                                                           or message. Reply is what the server said, if anything.
	 */
	public static function failure( array $failure, array $settings ): array {
		$stage = 'hello' === $failure['step'] ? 'connect' : $failure['step'];
		if ( '' !== $failure['refusal'] ) {
			return array(
				'stage' => 'signin',
				'text'  => $failure['refusal'],
				'reply' => '',
			);
		}
		// PHP reports a failed encryption without a system error number.
		if ( 'connect' === $stage && ! $failure['opened'] && ! $failure['code'] && preg_match( '/\bSSL\b|crypto|certificate/', implode( ' ', $failure['warnings'] ) ) ) {
			$stage = 'encryption';
		}
		$said = self::said( $failure );
		$text = self::provider( $said );
		if ( '' === $text ) {
			switch ( $stage ) {
				case 'connect':
					$text = self::connect( $failure, $settings );
					break;
				case 'encryption':
					$text = self::encryption( $failure, $settings );
					break;
				case 'signin':
					$text = self::sign_in( $failure, $settings );
					break;
				default:
					$text = self::delivery( $stage, $failure, $settings );
			}
		}
		return array(
			'stage' => $stage,
			'text'  => $text,
			'reply' => self::clean( $said, $settings ),
		);
	}

	/**
	 * What the server said. Text that is not a mail server's answer is left out, because the host may lead to
	 * something else that says more about a network than it should.
	 *
	 * @param array<string, mixed> $failure Failure.
	 * @return string
	 */
	private static function said( array $failure ): string {
		return preg_match( '/^[2-5]\d\d(?:[ -]|\s*$)/', $failure['reply'] ) ? trim( $failure['reply'] ) : '';
	}

	/**
	 * Makes text from outside safe to store and show: no password, no full email addresses, limited length.
	 *
	 * @param string               $text     Text.
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return string
	 */
	public static function clean( string $text, array $settings ): string {
		$text = Password::redact( wp_scrub_utf8( $text ), $settings['host'], $settings['username'] );
		// Servers write addresses as <name@example.com>, which would be taken for a tag and removed.
		$text = (string) preg_replace( '/<([^<>\s@]+@[^<>\s@]+)>/', '$1', $text );
		return mb_substr( Log::mask_all( sanitize_text_field( $text ) ), 0, self::MAX_LENGTH );
	}

	/**
	 * Recognises answers of particular providers.
	 *
	 * @param string $said Answer of the server.
	 * @return string Empty when it is none of them.
	 */
	private static function provider( string $said ): string {
		if ( preg_match( '/5\.7\.139|SmtpClientAuthentication|basic authentication is disabled/i', $said ) ) {
			return __( 'Microsoft does not allow this mailbox to sign in with a password for sending mail. An administrator may still be able to allow “Authenticated SMTP” for it in the Microsoft 365 admin center, but Microsoft is switching this off for everyone. Use another provider.', 'liteforge-site-tools' );
		}
		if ( preg_match( '/5\.7\.60|SendAsDenied/i', $said ) ) {
			return __( 'The mailbox you sign in with may not send from this From address. Use the mailbox’s own address, or ask an administrator for “Send As” permission.', 'liteforge-site-tools' );
		}
		if ( preg_match( '/application-specific password|app password|5\.7\.9\b/i', $said ) ) {
			return __( 'The provider wants an app password. Your normal password does not work here. Create an app password in the security settings of the mail account and enter that.', 'liteforge-site-tools' );
		}
		if ( preg_match( '/email address is not verified/i', $said ) ) {
			return __( 'The provider only sends from addresses you have verified there. Verify the From address or its domain. A new Amazon SES account can also only send to verified addresses until Amazon lifts that limit.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Explains why there is no conversation.
	 *
	 * @param array<string, mixed> $failure  Failure.
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return string
	 */
	private static function connect( array $failure, array $settings ): string {
		$host = $settings['host'];
		$port = $settings['port'];
		if ( ! $failure['opened'] ) {
			if ( str_contains( implode( ' ', $failure['warnings'] ), 'getaddrinfo' ) ) {
				/* translators: %s: host name. */
				return sprintf( __( 'No server with the name %s was found. Check the spelling, or copy the name from your provider again.', 'liteforge-site-tools' ), $host );
			}
			if ( in_array( $failure['code'], self::REFUSED, true ) ) {
				/* translators: 1: host name, 2: port number. */
				return sprintf( __( '%1$s refused the connection on port %2$d. Check the port with your provider. If it is right, your web host or a firewall may be blocking it.', 'liteforge-site-tools' ), $host, $port );
			}
			if ( $failure['silent'] || in_array( $failure['code'], self::TIMEOUT, true ) ) {
				/* translators: 1: host name, 2: port number. */
				return sprintf( __( '%1$s did not answer on port %2$d. Many web hosts block outgoing mail ports. Ask yours whether port %2$d is open, or try another port that your mail provider lists, such as 587, 465 or 2525.', 'liteforge-site-tools' ), $host, $port );
			}
			if ( in_array( $failure['code'], self::BLOCKED, true ) ) {
				/* translators: 1: host name, 2: port number. */
				return sprintf( __( 'This website’s server has no way to reach %1$s on port %2$d. Your web host has probably blocked it. Ask them to open the port.', 'liteforge-site-tools' ), $host, $port );
			}
			/* translators: 1: host name, 2: port number. */
			return sprintf( __( 'No connection to %1$s on port %2$d could be made. Check the server name and port, and ask your web host whether outgoing mail connections are allowed.', 'liteforge-site-tools' ), $host, $port );
		}
		$code = (int) substr( $failure['reply'], 0, 3 );
		if ( $code >= 400 && '' !== self::said( $failure ) ) {
			return $code < 500
				? __( 'The mail server is not accepting connections at the moment. Try again in a few minutes.', 'liteforge-site-tools' )
				: __( 'The mail server refused to talk to this website’s server. It may block its network address. Its answer below usually says why; your provider can remove a block.', 'liteforge-site-tools' );
		}
		if ( 'ssl' !== $settings['encryption'] && in_array( $port, array( 465, 2465 ), true ) ) {
			/* translators: %d: port number. */
			return sprintf( __( 'Port %d expects encryption from the start. Change the encryption to SSL.', 'liteforge-site-tools' ), $port );
		}
		// Asked before the time it took: PHPMailer waits for more when an answer does not look like SMTP.
		if ( '' !== trim( $failure['reply'] ) && ! preg_match( '/^\d{3}/', $failure['reply'] ) ) {
			return __( 'Something answered, but not like a mail server. Check the server name and the port.', 'liteforge-site-tools' );
		}
		if ( $failure['silent'] ) {
			return __( 'The connection opened, but the server said nothing. If it expects encryption from the start, change the encryption to SSL. Otherwise it is overloaded or not a mail server.', 'liteforge-site-tools' );
		}
		if ( '' === $failure['reply'] ) {
			return __( 'The server closed the connection before it said anything. It may block this website’s server, or be overloaded. Try again in a few minutes, then ask your mail provider.', 'liteforge-site-tools' );
		}
		return __( 'Something answered, but not like a mail server. Check the server name and the port.', 'liteforge-site-tools' );
	}

	/**
	 * Explains why the connection could not be encrypted.
	 *
	 * @param array<string, mixed> $failure  Failure.
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return string
	 */
	private static function encryption( array $failure, array $settings ): string {
		$host     = $settings['host'];
		$warnings = implode( ' ', $failure['warnings'] );
		if ( preg_match( '/did not match expected CN|Unable to locate peer certificate CN|subjectAltName/i', $warnings ) ) {
			$other = preg_match( '/Peer certificate CN=`([^\'`]{1,253})\'/', $warnings, $match ) ? sanitize_text_field( $match[1] ) : '';
			return '' === $other
				/* translators: %s: host name. */
				? sprintf( __( 'The server’s certificate was not made for %s. Use the exact server name your provider gives you. Nothing was sent.', 'liteforge-site-tools' ), $host )
				/* translators: 1: host name, 2: host name in the certificate. */
				: sprintf( __( 'The server’s certificate was made for %2$s, not for %1$s. Use the exact server name your provider gives you. Nothing was sent.', 'liteforge-site-tools' ), $host, $other );
		}
		if ( preg_match( '/certificate verify failed|could not verify peer|self.signed/i', $warnings ) ) {
			return __( 'The server’s certificate cannot be trusted: it is self-signed, has expired or comes from an authority this website’s server does not know. Nothing was sent. Ask whoever runs the mail server to install a valid certificate.', 'liteforge-site-tools' );
		}
		if ( preg_match( '/cafile|ca-bundle/i', $warnings ) ) {
			return __( 'This website’s server has no usable list of certificate authorities, so it cannot check any certificate. Ask your web host to correct openssl.cafile in the PHP settings.', 'liteforge-site-tools' );
		}
		if ( 'ssl' === $settings['encryption'] ) {
			return preg_match( '/wrong version number|unknown protocol|packet length too long|record layer/i', $warnings )
				/* translators: %d: port number. */
				? sprintf( __( 'Port %d does not start with encryption. Change the encryption to TLS, or use port 465.', 'liteforge-site-tools' ), $settings['port'] )
				: __( 'The server opened the connection, but no encrypted connection came about. Try TLS on port 587 if your provider offers it. If that fails too, the mail server or this website’s server may be too old to agree on an encryption.', 'liteforge-site-tools' );
		}
		if ( $failure['code'] ) {
			/* translators: %d: port number. */
			return sprintf( __( 'The server does not offer TLS on port %d. Try SSL on port 465, or ask your provider for the right settings. Nothing was sent.', 'liteforge-site-tools' ), $settings['port'] );
		}
		return __( 'The server offered encryption, but it could not be started. Try SSL on port 465 if your provider offers it. If that fails too, the mail server or this website’s server may be too old to agree on an encryption. Nothing was sent.', 'liteforge-site-tools' );
	}

	/**
	 * Explains why signing in failed.
	 *
	 * @param array<string, mixed> $failure  Failure.
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return string
	 */
	private static function sign_in( array $failure, array $settings ): string {
		if ( ! $failure['code'] ) {
			if ( ! $failure['dropped'] && ! $failure['silent'] ) {
				if ( ! $failure['methods'] ) {
					return 'none' === $settings['encryption']
						? __( 'The server does not let anyone sign in without encryption. Change the encryption to TLS.', 'liteforge-site-tools' )
						: __( 'The server does not offer sign-in here. If it accepts mail from this website without a password, turn sign-in off. Otherwise check the port.', 'liteforge-site-tools' );
				}
				return __( 'The server does not accept a user name and password, only sign-in methods that are not supported here, such as OAuth. Use another provider.', 'liteforge-site-tools' );
			}
			return __( 'The server stopped answering during sign-in. This can happen after too many attempts. Wait a few minutes and test again.', 'liteforge-site-tools' );
		}
		if ( $failure['code'] < 500 ) {
			return __( 'The server cannot check the sign-in at the moment, or there were too many attempts. Wait a few minutes and test again.', 'liteforge-site-tools' );
		}
		$id       = Providers::identify( $settings['host'] );
		$provider = '' === $id ? array() : Providers::all()[ $id ];
		$text     = __( 'The server did not accept the user name and password.', 'liteforge-site-tools' );
		return $provider
			/* translators: 1: general message, 2: provider name, 3: what to enter as user name, 4: what to enter as password. */
			? sprintf( __( '%1$s What %2$s expects as user name: %3$s Password: %4$s', 'liteforge-site-tools' ), $text, $provider['name'], $provider['username'], $provider['password'] )
			: $text . ' ' . __( 'Check both. The user name is often the full email address. If the account uses two-step sign-in, you probably need an app password.', 'liteforge-site-tools' );
	}

	/**
	 * Explains why a message was not accepted.
	 *
	 * @param string               $stage    Stage: sender, recipient or message.
	 * @param array<string, mixed> $failure  Failure.
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return string
	 */
	private static function delivery( string $stage, array $failure, array $settings ): string {
		if ( ! $failure['code'] ) {
			return 'message' === $stage
				? __( 'The connection ended before the server confirmed the message. It may or may not have been delivered.', 'liteforge-site-tools' )
				: __( 'The server ended the connection before the message was sent. Try again. If it keeps happening, ask your mail provider.', 'liteforge-site-tools' );
		}
		if ( $failure['code'] < 500 ) {
			return __( 'The server did not accept the message for now. It may be busy, or a sending limit was reached. WordPress does not try again by itself.', 'liteforge-site-tools' );
		}
		if ( ! $settings['auth'] && preg_match( '/authenticat|relay|\b5\.7\.[01]\b/i', $failure['reply'] ) ) {
			return __( 'The server only takes messages after sign-in. Turn sign-in on and enter a user name and password.', 'liteforge-site-tools' );
		}
		switch ( $stage ) {
			case 'sender':
				return __( 'The server does not let you send from this From address. Use an address of the account you sign in with, or confirm the address or its domain with your provider.', 'liteforge-site-tools' );
			case 'recipient':
				return __( 'The server refused a recipient. The address may not exist, or your account may not send to it.', 'liteforge-site-tools' );
		}
		return __( 'The server refused the message. Its answer below usually says why.', 'liteforge-site-tools' );
	}

	/**
	 * Explains a failure that WordPress reported.
	 *
	 * @param \WP_Error            $error    Error of wp_mail_failed.
	 * @param array<string, mixed> $settings Settings that were used.
	 * @return array{stage: string, text: string, reply: string}
	 */
	public static function error( \WP_Error $error, array $settings ): array {
		$failure = Transport::failure();
		if ( 'own' === Transport::route() && $failure ) {
			return self::failure( $failure, $settings );
		}
		$message = $error->get_error_message();
		if ( str_contains( $message, '(From)' ) ) {
			$text = '' === $settings['from_email']
				? __( 'The message has no valid sender. Enter a From address on this screen.', 'liteforge-site-tools' )
				: __( 'The message has no valid sender. The plugin that sent it has set a wrong From address. “Always use this name and address” corrects that.', 'liteforge-site-tools' );
		} elseif ( 'php' === Transport::route() ) {
			$text = __( 'The mail function of this website’s server did not take the message. Many web hosts switch it off. Set up a mail server here instead.', 'liteforge-site-tools' );
		} elseif ( 'other' === Transport::route() ) {
			$text = __( 'Another plugin’s mail server did not take the message. Check the settings of that plugin.', 'liteforge-site-tools' );
		} else {
			$text = __( 'WordPress could not send the message.', 'liteforge-site-tools' );
		}
		return array(
			'stage' => 'message',
			'text'  => $text,
			'reply' => self::clean( $message, $settings ),
		);
	}
}
