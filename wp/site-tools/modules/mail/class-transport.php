<?php
/**
 * Sending.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Points WordPress's own mailer at the configured server and sets the sender.
 */
final class Transport {

	/** Seconds to wait for a connection. */
	private const CONNECT = 10;

	/** Seconds to wait for each answer. Some servers wait on purpose before they greet. */
	private const ANSWER = 30;

	/**
	 * Sender that was replaced in the current message.
	 *
	 * @var string
	 */
	private static string $replaced = '';

	/**
	 * How the current message is sent: own, other (another plugin's server), php or none (not reached).
	 *
	 * @var string
	 */
	private static string $route = 'none';

	/**
	 * Why the current message failed at the mail server.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $failure = null;

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'wp_mail', array( self::class, 'begin' ), PHP_INT_MIN );
		// The default runs first, so another plugin can still set its own sender. The forced sender runs last.
		add_filter( 'wp_mail_from', array( self::class, 'default_address' ), 1 );
		add_filter( 'wp_mail_from_name', array( self::class, 'default_name' ), 1 );
		add_filter( 'wp_mail_from', array( self::class, 'forced_address' ), PHP_INT_MAX );
		add_filter( 'wp_mail_from_name', array( self::class, 'forced_name' ), PHP_INT_MAX );
		add_action( 'phpmailer_init', array( self::class, 'configure' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( self::class, 'finish' ), PHP_INT_MIN );
		add_action( 'wp_mail_failed', array( self::class, 'finish' ), PHP_INT_MIN );
	}

	/**
	 * Forgets the previous message.
	 *
	 * @param mixed $message Arguments of wp_mail().
	 * @return mixed The same arguments.
	 */
	public static function begin( $message ) {
		self::$replaced = '';
		self::$route    = 'none';
		self::$failure  = null;
		return $message;
	}

	/**
	 * The address WordPress makes up when a message has no sender.
	 *
	 * @return string
	 */
	public static function wordpress_address(): string {
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		return 'wordpress@' . ( str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host );
	}

	/**
	 * Replaces the made-up address.
	 *
	 * @param mixed $address Sender.
	 * @return mixed
	 */
	public static function default_address( $address ) {
		$own = Mail::settings()['from_email'];
		return '' !== $own && self::wordpress_address() === $address ? $own : $address;
	}

	/**
	 * Replaces the name "WordPress".
	 *
	 * @param mixed $name Sender name.
	 * @return mixed
	 */
	public static function default_name( $name ) {
		$own = Mail::settings()['from_name'];
		return '' !== $own && 'WordPress' === $name ? $own : $name;
	}

	/**
	 * Replaces every sender when the owner chose that.
	 *
	 * @param mixed $address Sender.
	 * @return mixed
	 */
	public static function forced_address( $address ) {
		$settings = Mail::settings();
		if ( ! $settings['force_from'] || '' === $settings['from_email'] || $settings['from_email'] === $address ) {
			return $address;
		}
		if ( self::wordpress_address() !== $address && is_string( $address ) && is_email( $address ) ) {
			self::$replaced = $address;
		}
		return $settings['from_email'];
	}

	/**
	 * Replaces every sender name when the owner chose that.
	 *
	 * @param mixed $name Sender name.
	 * @return mixed
	 */
	public static function forced_name( $name ) {
		$settings = Mail::settings();
		return $settings['force_from'] && '' !== $settings['from_email'] && '' !== $settings['from_name'] ? $settings['from_name'] : $name;
	}

	/**
	 * Sets the reply address and the mail server of a message.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
	 * @return void
	 */
	public static function configure( $mailer ): void {
		$settings = Mail::settings();
		$reply    = '' !== self::$replaced ? self::$replaced : $settings['reply_to'];
		if ( '' !== $reply && ! $mailer->getReplyToAddresses() ) {
			try {
				$mailer->addReplyTo( $reply );
			} catch ( \PHPMailer\PHPMailer\Exception $error ) {
				// The message is worth more than its reply address.
				$reply = '';
			}
		}
		// WordPress selects PHP's mail function just before this hook, so anything else was chosen by another plugin.
		$other = 'mail' !== $mailer->{'Mailer'};
		if ( ! $settings['smtp'] || ( $other && 'yield' === $settings['others'] ) ) {
			self::$route = $other ? 'other' : 'php';
			return;
		}
		self::$route = 'own';
		$password    = $settings['auth'] ? Password::get( $settings['host'] ) : '';
		$smtp        = self::connection( self::ANSWER );
		if ( $settings['auth'] && '' === $password ) {
			$smtp->refuse( Password::problem( $settings['host'] ) );
		}
		$mailer->isSMTP();
		$mailer->setSMTPInstance( $smtp );
		$values = array(
			'Host'          => $settings['host'],
			'Port'          => $settings['port'],
			'SMTPSecure'    => 'none' === $settings['encryption'] ? '' : $settings['encryption'],
			'SMTPAutoTLS'   => false,
			'SMTPAuth'      => $settings['auth'],
			'AuthType'      => '',
			'Username'      => $settings['auth'] ? $settings['username'] : '',
			'Password'      => $password,
			// Also undoes code that switches certificate checks off.
			'SMTPOptions'   => Server::options(),
			'SMTPKeepAlive' => false,
			'SMTPDebug'     => 0,
			'Timeout'       => self::CONNECT,
			'Helo'          => Server::greeting(),
		);
		foreach ( $values as $name => $value ) {
			$mailer->{$name} = $value;
		}
	}

	/**
	 * Creates a connection that has not been opened yet.
	 *
	 * @param int $answer Seconds to wait for each answer.
	 * @return Smtp
	 */
	public static function connection( int $answer ): Smtp {
		require_once __DIR__ . '/class-smtp.php';
		$smtp                = new Smtp();
		$smtp->{'Timelimit'} = $answer;
		return $smtp;
	}

	/**
	 * Keeps the reason of a failure and takes the password out of the mailer, which stays in memory for the whole
	 * request and is open to every plugin.
	 *
	 * @return void
	 */
	public static function finish(): void {
		global $phpmailer;
		if ( 'own' !== self::$route || ! $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			return;
		}
		$smtp = $phpmailer->getSMTPInstance();
		if ( $smtp instanceof Smtp ) {
			self::$failure = $smtp->failure();
		}
		$phpmailer->setSMTPInstance( new \PHPMailer\PHPMailer\SMTP() );
		foreach ( array( 'Username', 'Password' ) as $name ) {
			$phpmailer->{$name} = '';
		}
	}

	/**
	 * How the last message was sent.
	 *
	 * @return string See $route.
	 */
	public static function route(): string {
		return self::$route;
	}

	/**
	 * Why the last message failed at the mail server.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function failure(): ?array {
		return self::$failure;
	}
}
