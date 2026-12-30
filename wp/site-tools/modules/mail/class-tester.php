<?php
/**
 * Connection test and test message.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Tries the saved settings step by step. Hosts and ports are never taken from the request, so the test can only reach
 * a server that was saved as the site's mail server.
 */
final class Tester {

	private const TIMEOUT = 10;
	private const LIMIT   = 10;
	private const PERIOD  = 10 * MINUTE_IN_SECONDS;

	/**
	 * Counts a test and refuses it when there were too many. The row uses the layout of a transient, so WordPress
	 * deletes it. One SQL statement counts, because parallel requests could slip past the transient functions.
	 *
	 * @return true|\WP_Error
	 */
	public static function allow() {
		global $wpdb;
		$period = intdiv( time(), self::PERIOD );
		$name   = "lfst_mail_tests_{$period}";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'off')", "_transient_timeout_{$name}", ( $period + 2 ) * self::PERIOD ) );
		$rows = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, 1, 'off') ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(option_value + 1)", "_transient_{$name}" ) );
		// MySQL reports one row for a new counter. LAST_INSERT_ID() is then the number of the row, not the count.
		$count = 1 === $rows ? 1 : (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		// phpcs:enable
		if ( $count > self::LIMIT ) {
			$minutes = (int) ceil( ( ( $period + 1 ) * self::PERIOD - time() ) / MINUTE_IN_SECONDS );
			return new \WP_Error(
				'lfst_mail_limit',
				/* translators: %d: number of minutes. */
				sprintf( _n( 'That was a lot of tests in a short time. Many mail servers block a site that keeps trying. Test again in %d minute.', 'That was a lot of tests in a short time. Many mail servers block a site that keeps trying. Test again in %d minutes.', $minutes, 'liteforge-site-tools' ), $minutes ),
				array( 'status' => 429 )
			);
		}
		return true;
	}

	/**
	 * Tests the connection.
	 *
	 * @return array{ok: bool, stages: array<int, array{id: string, state: string, text: string, reply: string}>}|\WP_Error
	 *         State is ok, warning, failed or skipped.
	 */
	public static function run() {
		$settings = Mail::settings();
		if ( '' === $settings['host'] ) {
			return Mail::invalid( __( 'Enter and save a mail server first.', 'liteforge-site-tools' ) );
		}
		if ( ! in_array( $settings['port'], Server::ports(), true ) ) {
			return Mail::invalid( __( 'The saved port is not a mail port. Choose another one and save.', 'liteforge-site-tools' ) );
		}
		$allowed = self::allow();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$stages = array();
		$done   = static function ( string $id, string $state, string $text, string $reply = '' ) use ( &$stages ): void {
			$stages[ $id ] = array(
				'id'    => $id,
				'state' => $state,
				'text'  => $text,
				'reply' => $reply,
			);
		};
		$ok     = self::lookup( $settings['host'], $done ) && self::talk( $settings, $done );
		foreach ( array( 'lookup', 'connect', 'encryption', 'signin' ) as $id ) {
			if ( ! isset( $stages[ $id ] ) ) {
				$done( $id, 'skipped', __( 'Not tried, because an earlier step failed.', 'liteforge-site-tools' ) );
			}
		}
		return array(
			'ok'     => $ok,
			'stages' => array_values( $stages ),
		);
	}

	/**
	 * Looks the host up.
	 *
	 * @param string   $host Mail server.
	 * @param callable $done Receives a stage.
	 * @return bool
	 */
	private static function lookup( string $host, callable $done ): bool {
		if ( Server::is_ip( $host ) ) {
			$done( 'lookup', 'ok', __( 'The mail server is entered as a network address, so no name had to be looked up.', 'liteforge-site-tools' ) );
			return true;
		}
		// The dot keeps the server from trying the name inside its own domain.
		$name  = str_contains( $host, '.' ) ? "{$host}." : $host;
		$found = gethostbynamel( $name );
		if ( ! $found && function_exists( 'dns_get_record' ) ) {
			$found = array_column( (array) @dns_get_record( $name, DNS_AAAA ), 'ipv6' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup is reported below.
		}
		if ( ! $found ) {
			/* translators: %s: host name. */
			$done( 'lookup', 'failed', sprintf( __( 'No server with the name %s was found. Check the spelling, or copy the name from your provider again. If it is right, the name lookup of this website’s server does not work; ask your web host.', 'liteforge-site-tools' ), $host ) );
			return false;
		}
		/* translators: 1: host name, 2: network addresses. */
		$done( 'lookup', 'ok', sprintf( __( '%1$s was found at %2$s.', 'liteforge-site-tools' ), $host, implode( ', ', array_slice( $found, 0, 3 ) ) ) );
		return true;
	}

	/**
	 * Connects, encrypts and signs in.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param callable             $done     Receives a stage.
	 * @return bool
	 */
	private static function talk( array $settings, callable $done ): bool {
		$smtp = Transport::connection( self::TIMEOUT );
		$ssl  = 'ssl' === $settings['encryption'];
		$fail = static function () use ( $smtp, $settings, $done ): bool {
			$why = Explain::failure( (array) $smtp->failure(), $settings );
			if ( 'encryption' === $why['stage'] ) {
				$done( 'connect', 'ok', __( 'The server answered.', 'liteforge-site-tools' ) );
			}
			$done( $why['stage'], 'failed', $why['text'], $why['reply'] );
			$smtp->close();
			return false;
		};
		if ( ! $smtp->connect( ( $ssl ? 'ssl://' : '' ) . $settings['host'], $settings['port'], self::TIMEOUT, Server::options() ) || ! $smtp->hello( Server::greeting() ) ) {
			return $fail();
		}
		/* translators: %d: port number. */
		$done( 'connect', 'ok', sprintf( __( 'A mail server answered on port %d.', 'liteforge-site-tools' ), $settings['port'] ) );
		if ( 'tls' === $settings['encryption'] && ( ! $smtp->startTLS() || ! $smtp->hello( Server::greeting() ) ) ) {
			return $fail();
		}
		if ( 'none' !== $settings['encryption'] ) {
			$done( 'encryption', 'ok', __( 'The connection is encrypted and the certificate is valid.', 'liteforge-site-tools' ) );
		} elseif ( Server::is_local( $settings['host'] ) ) {
			$done( 'encryption', 'ok', __( 'Not encrypted. The mail server runs on the same computer as this website, so nothing crosses a network at this point.', 'liteforge-site-tools' ) );
		} else {
			$done( 'encryption', 'warning', $smtp->getServerExt( 'STARTTLS' ) ? __( 'Not encrypted, so others on the way can read the password and every message. This server offers TLS. Change the encryption to TLS.', 'liteforge-site-tools' ) : __( 'Not encrypted, so others on the way can read the password and every message.', 'liteforge-site-tools' ) );
		}
		if ( ! $settings['auth'] ) {
			$done( 'signin', 'skipped', __( 'Sign-in is turned off. Send a test message to see whether the server accepts mail without it.', 'liteforge-site-tools' ) );
		} else {
			$problem = '' === $settings['username'] ? __( 'Enter and save a user name.', 'liteforge-site-tools' ) : Password::problem( $settings['host'] );
			if ( '' !== $problem ) {
				$done( 'signin', 'failed', $problem );
				$smtp->quit();
				return false;
			}
			if ( ! $smtp->authenticate( $settings['username'], Password::get( $settings['host'] ) ) ) {
				return $fail();
			}
			$done( 'signin', 'ok', __( 'The server accepted the user name and password.', 'liteforge-site-tools' ) );
		}
		$smtp->quit();
		return true;
	}

	/**
	 * Sends a test message the same way as every other message of the site.
	 *
	 * @param string $to Address.
	 * @return array{ok: bool, text: string, reply: string, stage: string}|\WP_Error
	 */
	public static function send( string $to ) {
		$to = trim( $to );
		if ( ! is_email( $to ) ) {
			return Mail::invalid( __( 'Enter one complete email address, such as you@example.com.', 'liteforge-site-tools' ) );
		}
		$allowed = self::allow();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$why     = null;
		$capture = static function ( $error ) use ( &$why ): void {
			$why = $error instanceof \WP_Error ? Explain::error( $error, Mail::settings() ) : $why;
		};
		add_action( 'wp_mail_failed', $capture, 0 );
		Failures::testing( true );
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$sent = wp_mail(
			$to,
			/* translators: %s: site name. */
			sprintf( __( 'Test message from %s', 'liteforge-site-tools' ), $name ),
			/* translators: %s: site address. */
			sprintf( __( 'This is a test. If you can read it, %s can send email to this address.', 'liteforge-site-tools' ), home_url( '/' ) )
		);
		Failures::testing( false );
		remove_action( 'wp_mail_failed', $capture, 0 );
		if ( ! $sent ) {
			return array( 'ok' => false ) + ( $why ?? array(
				'stage' => 'message',
				'text'  => __( 'The message was not sent, and the plugin that handles email on this site did not say why. Check the settings of that plugin.', 'liteforge-site-tools' ),
				'reply' => '',
			) );
		}
		$texts = array(
			/* translators: %s: email address. */
			'own'   => __( 'The mail server accepted the message to %s. That does not prove that it arrives: look in the inbox and the spam folder.', 'liteforge-site-tools' ),
			/* translators: %s: email address. */
			'php'   => __( 'This website’s own server took the message to %s. It does not say whether it can deliver it, and such messages are often refused or marked as spam. Look in the inbox and the spam folder.', 'liteforge-site-tools' ),
			/* translators: %s: email address. */
			'other' => __( 'Another plugin’s mail server took the message to %s, not the one on this screen. Look in the inbox and the spam folder.', 'liteforge-site-tools' ),
			/* translators: %s: email address. */
			'none'  => __( 'Another plugin took over the message to %s and reported that it was sent. The server on this screen was not used. Look in the inbox and the spam folder.', 'liteforge-site-tools' ),
		);
		return array(
			'ok'    => true,
			'text'  => sprintf( $texts[ Transport::route() ], $to ),
			'reply' => '',
			'stage' => 'message',
		);
	}
}
