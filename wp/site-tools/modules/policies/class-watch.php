<?php
/**
 * Notices later changes of the site.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the site again once a day and soon after a change, and tells administrators when a draft no longer matches.
 */
final class Watch {

	public const DAILY = 'lfst_policies_scan';
	public const SOON  = 'lfst_policies_scan_soon';

	private const OPTION = 'lfst_policies_changes';
	private const HIDE   = 'lfst_policies_hide';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::DAILY, array( self::class, 'check' ) );
		add_action( self::SOON, array( self::class, 'check' ) );
		foreach ( array( 'lfst_settings_saved', 'activated_plugin', 'deactivated_plugin', 'update_option_lfst_enabled_modules', 'update_option_users_can_register' ) as $hook ) {
			add_action( $hook, array( self::class, 'soon' ), 10, 0 );
		}
		add_action( 'save_post', array( self::class, 'saved_post' ), 10, 2 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::HIDE, array( self::class, 'hide' ) );
	}

	/**
	 * Plans the daily check.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::DAILY );
		}
	}

	/**
	 * Removes planned checks.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::DAILY );
		wp_clear_scheduled_hook( self::SOON );
	}

	/**
	 * Plans a check in a minute.
	 *
	 * @return void
	 */
	public static function soon(): void {
		if ( ! wp_next_scheduled( self::SOON ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SOON );
		}
	}

	/**
	 * Plans a check when content that visitors see is saved.
	 *
	 * @param int      $id   Post.
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function saved_post( $id, $post ): void {
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && ! wp_is_post_revision( $post ) ) {
			self::soon();
		}
	}

	/**
	 * What has changed since each newest draft.
	 *
	 * @param Scan $scan Scan.
	 * @return array<string, array<int, array{what: string, title: string}>> By policy, only those with changes.
	 */
	public static function changes( Scan $scan ): array {
		$out = array();
		foreach ( array_keys( Writer::policies() ) as $doc ) {
			$version = Versions::latest( $doc );
			$changes = $version ? Scan::compare( Versions::facts( $version )['site'], $scan->snapshot( $doc ) ) : array();
			if ( $changes ) {
				$out[ $doc ] = $changes;
			}
		}
		return $out;
	}

	/**
	 * Reads the site and remembers what has changed.
	 *
	 * @return void
	 */
	public static function check(): void {
		if ( Versions::all( '', 1 ) ) {
			self::remember( Writer::in_site_language( static fn(): array => self::changes( Scan::run() ) ) );
		}
	}

	/**
	 * Stores the changes for the notice.
	 *
	 * @param array<string, array<int, array{what: string, title: string}>> $changes Changes by policy.
	 * @return void
	 */
	public static function remember( array $changes ): void {
		$stored = self::stored();
		if ( $stored['changes'] !== $changes ) {
			update_option( self::OPTION, array( 'changes' => $changes ) + $stored, false );
		}
	}

	/**
	 * Stored changes and the fingerprint of those that were hidden.
	 *
	 * @return array{changes: array<string, array<int, array{what: string, title: string}>>, hidden: string}
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return ( is_array( $stored ) ? $stored : array() ) + array(
			'changes' => array(),
			'hidden'  => '',
		);
	}

	/**
	 * One sentence for each change.
	 *
	 * @param array<int, array{what: string, title: string}> $changes Changes.
	 * @return string[]
	 */
	public static function describe( array $changes ): array {
		$text = array(
			/* translators: %s: what was found, such as Forms: Contact. */
			'added'   => __( 'New: %s', 'liteforge-site-tools' ),
			/* translators: %s: what was found, such as Forms: Contact. */
			'changed' => __( 'Changed: %s', 'liteforge-site-tools' ),
			/* translators: %s: what was found, such as Forms: Contact. */
			'removed' => __( 'No longer there: %s', 'liteforge-site-tools' ),
		);
		return array_map( static fn( array $one ): string => sprintf( $text[ $one['what'] ], $one['title'] ), $changes );
	}

	/**
	 * Tells administrators that the site no longer matches the drafts.
	 *
	 * @return void
	 */
	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'edit-page', 'options-privacy', 'privacy' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$stored = self::stored();
		if ( ! $stored['changes'] || md5( (string) wp_json_encode( $stored['changes'] ) ) === $stored['hidden'] ) {
			return;
		}
		$lines = array_unique( self::describe( array_merge( ...array_values( $stored['changes'] ) ) ) );
		$items = '';
		foreach ( array_slice( $lines, 0, 5 ) as $line ) {
			$items .= '<li>' . esc_html( $line ) . '</li>';
		}
		if ( count( $lines ) > 5 ) {
			/* translators: %d: number of changes. */
			$items .= '<li>' . esc_html( sprintf( __( 'And %d more.', 'liteforge-site-tools' ), count( $lines ) - 5 ) ) . '</li>';
		}
		$message = '<p><strong>' . esc_html__( 'This site has changed since its policies were written', 'liteforge-site-tools' ) . '</strong></p><ul class="ul-disc">' . $items . '</ul><p>'
			. esc_html__( 'Your pages have not been touched.', 'liteforge-site-tools' )
			. ' <a href="' . esc_url( Policies::screen_url() ) . '">' . esc_html__( 'Look at the policies', 'liteforge-site-tools' ) . '</a> | <a href="'
			. esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::HIDE ), self::HIDE ) ) . '">' . esc_html__( 'Hide this until something else changes', 'liteforge-site-tools' ) . '</a></p>';
		wp_admin_notice(
			$message,
			array(
				'type'           => 'warning',
				'paragraph_wrap' => false,
			)
		);
	}

	/**
	 * Hides the notice for the changes it shows now.
	 *
	 * @return void
	 */
	public static function hide(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::HIDE );
		$stored           = self::stored();
		$stored['hidden'] = md5( (string) wp_json_encode( $stored['changes'] ) );
		update_option( self::OPTION, $stored, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
