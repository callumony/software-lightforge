<?php
/**
 * Failure notice.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Tells administrators about messages that were not sent. Works without the log: only a count, two times and the last
 * reason are kept, never a recipient or a subject.
 */
final class Failures {

	private const OPTION  = 'lfst_mail_failures';
	private const SCREENS = array( 'dashboard', 'plugins', 'users', 'options-general' );

	/**
	 * Whether a test message is being sent. Its result is shown at once, so it needs no notice.
	 *
	 * @var bool
	 */
	private static bool $testing = false;

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_lfst_mail_dismiss', array( self::class, 'dismiss' ) );
	}

	/**
	 * Marks the start and end of a test message.
	 *
	 * @param bool $testing Whether one is being sent.
	 * @return void
	 */
	public static function testing( bool $testing ): void {
		self::$testing = $testing;
	}

	/**
	 * Counts a failure.
	 *
	 * @param string $reason Explanation, already free of addresses and passwords.
	 * @return void
	 */
	public static function add( string $reason ): void {
		if ( self::$testing ) {
			return;
		}
		$old = self::get();
		update_option(
			self::OPTION,
			array(
				'count'  => ( $old['count'] ?? 0 ) + 1,
				'first'  => $old['first'] ?? time(),
				'last'   => time(),
				'reason' => $reason,
			),
			false
		);
	}

	/**
	 * Failures since the notice was last dismissed.
	 *
	 * @return array{count: int, first: int, last: int, reason: string}|null
	 */
	public static function get(): ?array {
		$stored = get_option( self::OPTION );
		return is_array( $stored ) && isset( $stored['count'], $stored['first'], $stored['last'], $stored['reason'] ) ? $stored : null;
	}

	/**
	 * One sentence about the failures.
	 *
	 * @param array{count: int, first: int, last: int, reason: string} $failures Failures.
	 * @return string
	 */
	public static function summary( array $failures ): string {
		$count = $failures['count'];
		/* translators: 1: number of messages, 2: date and time. */
		return sprintf( _n( '%1$s email from this site was not sent (%2$s).', '%1$s emails from this site were not sent. The last one failed on %2$s.', $count, 'liteforge-site-tools' ), number_format_i18n( $count ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $failures['last'] ) );
	}

	/**
	 * Forgets the failures.
	 *
	 * @return void
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Shows the notice on the screens an administrator sees first.
	 *
	 * @return void
	 */
	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$failures = self::get();
		if ( ! $failures ) {
			return;
		}
		printf(
			'<div class="notice notice-error lfst-mail-notice"><p><strong>%1$s</strong></p><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button" href="%5$s">%6$s</a></p></div>',
			esc_html( self::summary( $failures ) ),
			nl2br( esc_html( $failures['reason'] ) ),
			esc_url( Mail::screen_url() ),
			esc_html__( 'Check the email settings', 'liteforge-site-tools' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=lfst_mail_dismiss' ), 'lfst_mail_dismiss' ) ),
			esc_html__( 'Dismiss', 'liteforge-site-tools' )
		);
	}

	/**
	 * Handles the dismiss link of the notice.
	 *
	 * @return void
	 */
	public static function dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'lfst_mail_dismiss' );
		self::clear();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
