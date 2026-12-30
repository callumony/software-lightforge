<?php
/**
 * Who sees the inspector, and when.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Switches inspecting on and off for one administrator in one sign-in session.
 */
final class Access {

	public const ACTION = 'lfst_inspect';

	/**
	 * Whether the current user may use the inspector.
	 *
	 * @return bool
	 */
	public static function allowed(): bool {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	/**
	 * Whether inspecting is on for the current user in this session.
	 *
	 * @return bool
	 */
	public static function is_on(): bool {
		if ( ! self::allowed() ) {
			return false;
		}
		$token = wp_get_session_token();
		if ( '' === $token ) {
			return false;
		}
		$session = \WP_Session_Tokens::get_instance( get_current_user_id() )->get( $token );
		return is_array( $session ) && ! empty( $session[ self::ACTION ] );
	}

	/**
	 * Address that switches inspecting on or off and returns to a page of this site.
	 *
	 * @param bool   $on Whether to switch it on.
	 * @param string $to Address to return to.
	 * @return string
	 */
	public static function url( bool $on, string $to ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'on'       => $on ? '1' : '0',
				'to'       => rawurlencode( $to ),
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Address of the page being shown.
	 *
	 * @return string
	 */
	public static function current_url(): string {
		return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : home_url( '/' );
	}

	/**
	 * Handles the switch. The choice is kept in the sign-in session, so it ends when the person signs out.
	 *
	 * @return void
	 */
	public static function handle(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Only an administrator can inspect pages.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$token    = wp_get_session_token();
		$sessions = \WP_Session_Tokens::get_instance( get_current_user_id() );
		$session  = '' === $token ? null : $sessions->get( $token );
		if ( ! is_array( $session ) ) {
			wp_die( esc_html__( 'Your sign-in session could not be read. Sign out, sign in again and retry.', 'liteforge-site-tools' ), '', array( 'response' => 409 ) );
		}
		unset( $session[ self::ACTION ] );
		if ( isset( $_GET['on'] ) && '1' === $_GET['on'] ) {
			$session[ self::ACTION ] = 1;
		}
		$sessions->update( $token, $session );
		$to = isset( $_GET['to'] ) && is_string( $_GET['to'] ) ? esc_url_raw( wp_unslash( $_GET['to'] ) ) : '';
		nocache_headers();
		wp_safe_redirect( '' === $to ? home_url( '/' ) : wp_validate_redirect( $to, home_url( '/' ) ) );
		exit;
	}

	/**
	 * Adds the switch to the admin bar while looking at the site.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public static function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( is_admin() || is_customize_preview() || ! self::allowed() ) {
			return;
		}
		$on = self::is_on();
		$bar->add_node(
			array(
				'id'    => 'lfst-inspect',
				'title' => $on ? esc_html__( 'Inspect: on', 'liteforge-site-tools' ) : esc_html__( 'Inspect', 'liteforge-site-tools' ),
				'href'  => self::url( ! $on, self::current_url() ),
				'meta'  => array(
					'title' => $on ? __( 'Stop inspecting', 'liteforge-site-tools' ) : __( 'Point at a part of this page to see where it comes from', 'liteforge-site-tools' ),
				),
			)
		);
	}
}
