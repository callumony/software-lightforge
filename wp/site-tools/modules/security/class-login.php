<?php
/**
 * Protection of the sign-in form.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Limits failed sign-ins and keeps error messages general.
 *
 * Failures are counted per network address. A browser that has signed in before has a signed cookie and its own count,
 * so attackers who share an address with the owner, for example behind a proxy, cannot lock the owner out. Every lock
 * ends by itself, and resetting the password by email ends it at once.
 */
final class Login {

	private const COOKIE = 'lfst_device';
	private const LOCKS  = 'lfst_security_locks';
	private const COUNT  = 'lfst_login_';

	/**
	 * Adds the hooks for the active switches.
	 *
	 * @return void
	 */
	public static function start(): void {
		$settings = Security::settings();
		if ( $settings['login_limit'] && ! ( defined( 'LFST_LOGIN_LIMIT_OFF' ) && LFST_LOGIN_LIMIT_OFF ) ) {
			add_filter( 'authenticate', array( self::class, 'refuse_locked' ), 100, 2 );
			add_action( 'wp_login_failed', array( self::class, 'failed' ), 10, 2 );
			add_action( 'wp_login', array( self::class, 'signed_in' ) );
			add_action( 'after_password_reset', array( self::class, 'unlock_here' ) );
		}
		if ( $settings['generic_login'] ) {
			add_filter( 'authenticate', array( self::class, 'general_error' ), 101 );
			add_filter( 'lostpassword_errors', array( self::class, 'general_reset' ), 99, 2 );
		}
	}

	/**
	 * Network address of the visitor.
	 *
	 * @return string
	 */
	private static function address(): string {
		$address = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		/**
		 * Filters the visitor's address used to count failed sign-ins.
		 *
		 * Forwarded-for headers are not trusted, because anyone can send them. Return the address from such a header only
		 * when a proxy you control always overwrites it.
		 *
		 * @param string $address Address of the connection.
		 */
		$address = (string) apply_filters( 'lfst_security_client_address', $address );
		$packed  = filter_var( $address, FILTER_VALIDATE_IP ) ? inet_pton( $address ) : false;
		if ( false === $packed ) {
			return 'unknown';
		}
		// One IPv6 customer usually controls a whole /64 network.
		return 16 === strlen( $packed ) ? inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64' : $address;
	}

	/**
	 * Identifier of this browser, when it has signed in here before.
	 *
	 * @return string Empty for an unknown browser.
	 */
	private static function device(): string {
		$value = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ?? '' ) );
		if ( ! preg_match( '~^([a-f0-9]{32})\.([a-f0-9]+)$~', $value, $m ) ) {
			return '';
		}
		return hash_equals( wp_hash( 'lfst_device|' . $m[1], 'auth' ), $m[2] ) ? $m[1] : '';
	}

	/**
	 * Key that failures are counted under.
	 *
	 * @return string
	 */
	private static function key(): string {
		$device = self::device();
		return md5( '' !== $device ? 'device|' . $device : 'address|' . self::address() );
	}

	/**
	 * Current locks. Expired ones are left out.
	 *
	 * @return array<string, array{address: string, known: bool, until: int}>
	 */
	public static function locks(): array {
		$locks = get_option( self::LOCKS );
		return array_filter( is_array( $locks ) ? $locks : array(), static fn( $l ) => $l['until'] > time() );
	}

	/**
	 * Removes a lock and its count.
	 *
	 * @param string $key Key from locks().
	 * @return void
	 */
	public static function unlock( string $key ): void {
		$locks = self::locks();
		unset( $locks[ $key ] );
		update_option( self::LOCKS, $locks, false );
		delete_transient( self::COUNT . $key );
	}

	/**
	 * Removes the lock of the visitor who has just reset a password with a link from their email.
	 *
	 * @return void
	 */
	public static function unlock_here(): void {
		self::unlock( md5( 'address|' . self::address() ) );
		self::unlock( self::key() );
	}

	/**
	 * Refuses a sign-in while locked, even with the right password.
	 *
	 * @param mixed  $user     User, error or null.
	 * @param string $username Name that was entered.
	 * @return mixed
	 */
	public static function refuse_locked( $user, $username ) {
		$lock = self::locks()[ self::key() ] ?? null;
		// Without a name WordPress is checking an existing session, which stays valid.
		if ( ! $lock || '' === (string) $username ) {
			return $user;
		}
		$minutes = max( 1, (int) ceil( ( $lock['until'] - time() ) / MINUTE_IN_SECONDS ) );
		return new \WP_Error(
			'lfst_locked',
			/* translators: %d: number of minutes. */
			esc_html( sprintf( _n( 'Too many failed sign-ins. Try again in %d minute, or use "Lost your password?" to get back in now.', 'Too many failed sign-ins. Try again in %d minutes, or use "Lost your password?" to get back in now.', $minutes, 'liteforge-site-tools' ), $minutes ) )
		);
	}

	/**
	 * Counts a failed sign-in and locks when there were too many.
	 *
	 * @param string         $username Name that was entered.
	 * @param \WP_Error|null $error    Why it failed.
	 * @return void
	 */
	public static function failed( $username, $error = null ): void {
		if ( is_wp_error( $error ) && 'lfst_locked' === $error->get_error_code() ) {
			return;
		}
		$settings = Security::settings();
		$key      = self::key();
		$seconds  = $settings['login_minutes'] * MINUTE_IN_SECONDS;
		$count    = (int) get_transient( self::COUNT . $key ) + 1;
		if ( $count < $settings['login_attempts'] ) {
			set_transient( self::COUNT . $key, $count, $seconds );
			return;
		}
		delete_transient( self::COUNT . $key );
		$known         = '' !== self::device();
		$locks         = array_slice( self::locks(), -199, null, true );
		$locks[ $key ] = array(
			'address' => self::address(),
			'known'   => $known,
			'until'   => time() + $seconds,
		);
		update_option( self::LOCKS, $locks, false );
		/**
		 * Fires when sign-ins are locked after too many failures.
		 *
		 * @param string $address Network address.
		 * @param int    $until   When the lock ends, as a Unix time.
		 */
		do_action( 'lfst_security_login_locked', self::address(), time() + $seconds );
	}

	/**
	 * Clears the count after a successful sign-in and remembers the browser.
	 *
	 * @return void
	 */
	public static function signed_in(): void {
		self::unlock( self::key() );
		if ( '' !== self::device() || headers_sent() ) {
			return;
		}
		$id = md5( wp_generate_password( 64, true, true ) );
		setcookie(
			self::COOKIE,
			$id . '.' . wp_hash( 'lfst_device|' . $id, 'auth' ),
			array(
				'expires'  => time() + 180 * DAY_IN_SECONDS,
				'path'     => SITECOOKIEPATH,
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Gives the same message for a wrong name and a wrong password.
	 *
	 * @param mixed $user User, error or null.
	 * @return mixed
	 */
	public static function general_error( $user ) {
		if ( ! is_wp_error( $user ) || ! array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password', 'invalidcombo', 'authentication_failed' ) ) ) {
			return $user;
		}
		return new \WP_Error( 'lfst_login_failed', esc_html__( 'The user name or password is not correct.', 'liteforge-site-tools' ) );
	}

	/**
	 * Shows the usual "check your email" page when a password reset is asked for an unknown account.
	 *
	 * @param \WP_Error $errors Errors so far.
	 * @param mixed     $user   User, or false when there is none.
	 * @return \WP_Error
	 */
	public static function general_reset( $errors, $user ) {
		$unknown = ! $user && ! array_diff( $errors->get_error_codes(), array( 'invalid_email', 'invalidcombo' ) );
		if ( $unknown && did_action( 'login_init' ) ) {
			wp_safe_redirect( site_url( 'wp-login.php?checkemail=confirm' ) );
			exit;
		}
		return $errors;
	}
}
