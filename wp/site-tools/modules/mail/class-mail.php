<?php
/**
 * Mail module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the site's email through the owner's mail server and shows whether that works.
 */
final class Mail implements Module {

	/**
	 * Default settings. Kept apart from the schema so a message can be sent without loading translations.
	 */
	private const DEFAULTS = array(
		'smtp'          => false,
		'host'          => '',
		'port'          => 587,
		'encryption'    => 'tls',
		'auth'          => true,
		'username'      => '',
		'from_name'     => '',
		'from_email'    => '',
		'force_from'    => false,
		'reply_to'      => '',
		'others'        => 'yield',
		'log'           => false,
		'log_days'      => 30,
		'dkim_selector' => '',
	);

	/**
	 * Adds the hooks that must also work while the module is off: its settings can still be saved, and old log entries
	 * must still be deleted.
	 */
	public function __construct() {
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
		add_action( Log::CRON, array( Log::class, 'cleanup' ) );
	}

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'mail';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Email', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Sends the site’s email through your own mail server or provider, and shows whether it works.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. The password is not part of it, see Password.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$text       = static fn( string $title, int $max, string $description = '' ): array => array(
			'type'        => 'string',
			'title'       => $title,
			'description' => $description,
			'maxLength'   => $max,
		);
		$flag       = static fn( string $title, string $description ): array => array(
			'type'        => 'boolean',
			'title'       => $title,
			'description' => $description,
		);
		$properties = array(
			'smtp'          => $flag( __( 'Send all email through this mail server', 'liteforge-site-tools' ), __( 'Covers every message WordPress and its plugins send, including password resets. If the server refuses a message, it is not sent another way. Save and test the server first, then turn this on.', 'liteforge-site-tools' ) ),
			'host'          => $text( __( 'Mail server', 'liteforge-site-tools' ), 253, __( 'The SMTP host name from your provider, such as smtp.example.com.', 'liteforge-site-tools' ) ),
			'port'          => array(
				'type'    => 'integer',
				'title'   => __( 'Port', 'liteforge-site-tools' ),
				'minimum' => 1,
				'maximum' => 65535,
			),
			'encryption'    => array(
				'type'      => 'string',
				'title'     => __( 'Encryption', 'liteforge-site-tools' ),
				'enum'      => array( 'tls', 'ssl', 'none' ),
				'enumNames' => array( __( 'TLS (STARTTLS, usual for port 587)', 'liteforge-site-tools' ), __( 'SSL (encrypted from the start, usual for port 465)', 'liteforge-site-tools' ), __( 'None', 'liteforge-site-tools' ) ),
			),
			'auth'          => $flag( __( 'Sign in to the mail server', 'liteforge-site-tools' ), __( 'Nearly every provider needs this. Turn it off only for a server that accepts mail from this site without a password.', 'liteforge-site-tools' ) ),
			'username'      => $text( __( 'User name', 'liteforge-site-tools' ), 320 ),
			'from_name'     => $text( __( 'From name', 'liteforge-site-tools' ), 200, __( 'Replaces “WordPress” as the sender’s name.', 'liteforge-site-tools' ) ),
			'from_email'    => $text( __( 'From address', 'liteforge-site-tools' ), 254, __( 'Used for messages that do not set their own sender. It must be an address your mail server lets you send from.', 'liteforge-site-tools' ) ),
			'force_from'    => $flag( __( 'Always use this name and address', 'liteforge-site-tools' ), __( 'Also replaces senders set by other plugins, such as a shop or a form. Turn it on if your provider refuses other addresses. Replies still go to the address a plugin had set.', 'liteforge-site-tools' ) ),
			'reply_to'      => $text( __( 'Reply-to address', 'liteforge-site-tools' ), 254, __( 'Optional. Where replies go when a message does not say so itself.', 'liteforge-site-tools' ) ),
			'others'        => array(
				'type'        => 'string',
				'title'       => __( 'When another plugin also sets up a mail server', 'liteforge-site-tools' ),
				'description' => __( 'Two mail plugins cannot both send a message. This choice only matters while such a plugin is active.', 'liteforge-site-tools' ),
				'enum'        => array( 'yield', 'replace' ),
				'enumNames'   => array( __( 'Use the other plugin’s server', 'liteforge-site-tools' ), __( 'Use the server on this screen', 'liteforge-site-tools' ) ),
			),
			'log'           => $flag( __( 'Keep a log of sent email', 'liteforge-site-tools' ), __( 'Stores the time, the shortened recipient, the subject, what sent it, the result and the error. Subjects can contain names or order numbers. The text of a message is never stored.', 'liteforge-site-tools' ) ),
			'log_days'      => array(
				'type'        => 'integer',
				'title'       => __( 'Days to keep log entries', 'liteforge-site-tools' ),
				/* translators: %s: number of messages. */
				'description' => sprintf( __( 'Older entries are deleted once a day. At most %s are kept.', 'liteforge-site-tools' ), number_format_i18n( Log::MAX_ROWS ) ),
				'minimum'     => 1,
				'maximum'     => 365,
			),
			'dkim_selector' => $text( __( 'DKIM selector', 'liteforge-site-tools' ), 63, __( 'The word before ._domainkey in the DNS record from your provider. Leave it empty to try your provider’s usual one.', 'liteforge-site-tools' ) ),
		);
		foreach ( $properties as $key => $property ) {
			$properties[ $key ]['default'] = self::DEFAULTS[ $key ];
		}
		return array(
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{smtp: bool, host: string, port: int, encryption: string, auth: bool, username: string, from_name: string, from_email: string, force_from: bool, reply_to: string, others: string, log: bool, log_days: int, dkim_selector: string}
	 */
	public static function settings(): array {
		$stored = get_option( 'lfst_mail', array() );
		return array_merge( self::DEFAULTS, is_array( $stored ) ? array_intersect_key( $stored, self::DEFAULTS ) : array() );
	}

	/**
	 * Adds the module's hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Transport::register();
		Log::register();
		Failures::register();
		add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
		add_action( 'init', array( Log::class, 'schedule' ) );
	}

	/**
	 * Removes the scheduled clean-up. The log itself stays, as settings do.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Log::CRON );
	}

	/**
	 * Address of this screen.
	 *
	 * @return string
	 */
	public static function screen_url(): string {
		return admin_url( 'admin.php?page=liteforge-site-tools&tab=mail' );
	}

	/**
	 * Suggests text for the site's privacy policy while the log is on.
	 *
	 * @return void
	 */
	public function policy_text(): void {
		$settings = self::settings();
		$days     = $settings['log_days'];
		if ( $settings['log'] && function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				$this->title(),
				/* translators: %d: number of days. */
				'<p>' . esc_html( sprintf( _n( 'When this site sends you an email, it records the time, the subject and a shortened form of your address for %d day. The text of the message is not recorded.', 'When this site sends you an email, it records the time, the subject and a shortened form of your address for %d days. The text of the message is not recorded.', $days, 'liteforge-site-tools' ), $days ) ) . '</p>'
			);
		}
	}

	/**
	 * Checks what the schema cannot describe.
	 *
	 * Only what changed is checked. Otherwise a password that can no longer be read would keep the owner from changing
	 * something unrelated, such as the log.
	 *
	 * @param array|\WP_Error $clean  Settings that passed the schema.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize( $clean, Module $module ) {
		if ( $this->id() !== $module->id() || is_wp_error( $clean ) ) {
			return $clean;
		}
		$before  = self::settings();
		$changed = static function ( string ...$keys ) use ( &$clean, $before ): bool {
			foreach ( $keys as $key ) {
				if ( $clean[ $key ] !== $before[ $key ] ) {
					return true;
				}
			}
			return false;
		};
		foreach ( array( 'host', 'username', 'from_email', 'reply_to', 'dkim_selector' ) as $key ) {
			$clean[ $key ] = trim( $clean[ $key ] );
		}
		$clean['host']      = strtolower( $clean['host'] );
		$clean['from_name'] = sanitize_text_field( $clean['from_name'] );
		if ( $changed( 'from_email' ) && '' !== $clean['from_email'] && ! is_email( $clean['from_email'] ) ) {
			return self::invalid( __( 'The From address is not a complete email address. Enter one such as hello@example.com.', 'liteforge-site-tools' ) );
		}
		if ( $changed( 'reply_to' ) && '' !== $clean['reply_to'] && ! is_email( $clean['reply_to'] ) ) {
			return self::invalid( __( 'The reply-to address is not a complete email address. Enter one such as hello@example.com, or leave it empty.', 'liteforge-site-tools' ) );
		}
		if ( $changed( 'force_from', 'from_email' ) && $clean['force_from'] && '' === $clean['from_email'] ) {
			return self::invalid( __( 'Enter the From address that should always be used.', 'liteforge-site-tools' ) );
		}
		if ( $changed( 'dkim_selector' ) && ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9._-]{0,61}[a-z0-9])?)?$/iD', $clean['dkim_selector'] ) ) {
			return self::invalid( __( 'The DKIM selector is only the word before ._domainkey, such as google or s1.', 'liteforge-site-tools' ) );
		}
		if ( $changed( 'smtp', 'host', 'port', 'encryption', 'auth', 'username', 'from_email' ) ) {
			$problem = self::check_server( $clean, $changed( 'port' ) );
			if ( '' !== $problem ) {
				return self::invalid( $problem );
			}
		}
		return $clean;
	}

	/**
	 * Checks the server settings. Without the main switch they may be incomplete, but not wrong.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param bool                 $new_port Whether the port is being changed.
	 * @return string What to fix, or an empty string.
	 */
	private static function check_server( array $settings, bool $new_port ): string {
		if ( '' !== $settings['host'] && ! Server::is_host( $settings['host'] ) ) {
			return __( 'Enter only the name of the mail server, such as smtp.example.com, without a port, a slash or ssl:// in front.', 'liteforge-site-tools' );
		}
		if ( ( $new_port || $settings['smtp'] ) && ! in_array( $settings['port'], Server::ports(), true ) ) {
			/* translators: 1: port number, 2: list of port numbers. */
			return sprintf( __( 'Port %1$d is not a mail port. Use one of these: %2$s. A developer can allow another one with the lfst_mail_ports filter.', 'liteforge-site-tools' ), $settings['port'], implode( ', ', Server::ports() ) );
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $settings['username'] ) ) {
			return __( 'The user name contains a line break or another invisible character. Type it again.', 'liteforge-site-tools' );
		}
		if ( ! $settings['smtp'] ) {
			return '';
		}
		if ( '' === $settings['host'] ) {
			return __( 'Enter the name of your mail server before you turn this on.', 'liteforge-site-tools' );
		}
		if ( '' === $settings['from_email'] ) {
			return __( 'Enter a From address before you turn this on. Mail servers refuse the address WordPress makes up.', 'liteforge-site-tools' );
		}
		if ( $settings['auth'] ) {
			return '' === $settings['username'] ? __( 'Enter the user name for the mail server, or turn sign-in off.', 'liteforge-site-tools' ) : Password::problem( $settings['host'] );
		}
		return '';
	}

	/**
	 * Validation error.
	 *
	 * @param string $message What to fix.
	 * @return \WP_Error
	 */
	public static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_mail_invalid', $message, array( 'status' => 400 ) );
	}
}
