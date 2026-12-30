<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the updates screen. Reading and choosing the source need manage_options, changing files update_themes.
 */
final class Rest {

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /updates.
	 * @param string               $method   HTTP method.
	 * @param callable             $callback Returns data or an error.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @param string               $also     Second capability that is needed.
	 * @return void
	 */
	private static function route( string $path, string $method, callable $callback, array $args = array(), string $also = 'manage_options' ): void {
		register_rest_route(
			'liteforge/v1',
			'/updates' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ) && current_user_can( $also ),
				'callback'            => static fn( \WP_REST_Request $request ) => rest_ensure_response( $callback( $request ) ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Registers all routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		self::route( '', 'GET', array( self::class, 'status' ) );
		self::route(
			'/check',
			'POST',
			static function (): array {
				$release = Checker::check();
				if ( is_array( $release ) ) {
					Automatic::prepare();
				}
				Checker::publish();
				return self::status();
			}
		);
		self::route(
			'/auto',
			'POST',
			static function ( \WP_REST_Request $request ): array {
				Automatic::set( $request['mode'] );
				return self::status();
			},
			array(
				'mode' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array( 'all', 'minor', 'notify' ),
				),
			),
			'update_themes'
		);
		self::route(
			'/token',
			'POST',
			static function ( \WP_REST_Request $request ) {
				$saved = Source::save_token( trim( $request['value'] ) );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				Checker::reset();
				return self::status();
			},
			array(
				'value' => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
					'maxLength' => 400,
				),
			)
		);
		self::route(
			'/token',
			'DELETE',
			static function () {
				$saved = Source::save_token( '' );
				return is_wp_error( $saved ) ? $saved : self::status();
			}
		);
		self::route(
			'/back',
			'POST',
			static function ( \WP_REST_Request $request ) {
				$done = Installer::go_back( $request['version'] );
				return is_wp_error( $done ) ? $done : array( 'done' => true );
			},
			array(
				'version' => array(
					'type'      => 'string',
					'required'  => true,
					'maxLength' => 40,
				),
			),
			'update_themes'
		);
	}

	/**
	 * Everything the screen shows. The token is described, never returned.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$state   = Checker::state();
		$release = Checker::available();
		return array(
			'ours'       => Theme::is_ours(),
			'theme'      => array(
				'name'    => wp_get_theme( Theme::slug() )->get( 'Name' ),
				'version' => Theme::version(),
				'child'   => is_child_theme(),
			),
			'source'     => Source::current(),
			'built_in'   => Source::parse( Theme::update_uri() ),
			'settings'   => array_diff_key( Updates::settings(), array( 'scope' => true ) ),
			'token'      => Source::token_status(),
			'mode'       => Automatic::mode(),
			'checked'    => $state['checked'],
			'error'      => $state['error'],
			'available'  => $release ? array(
				'version' => $release['version'],
				'date'    => $release['date'],
				'notes'   => $release['notes'],
				'unmet'   => Checker::unmet( $release ),
				'skipped' => $state['skip'] === $release['version'],
			) : null,
			'last'       => $state['last'],
			'copies'     => array_map(
				static fn( array $copy ): array => array(
					'version' => $copy['version'],
					'time'    => $copy['time'],
					'bytes'   => $copy['bytes'],
				),
				Copies::choices()
			),
			'changed'    => Theme::changed(),
			'verifiable' => '' !== Theme::key(),
			'can_update' => current_user_can( 'update_themes' ),
			'blocked'    => self::blocked(),
			'manual'     => self::manual(),
			'update_url' => self_admin_url( 'update-core.php' ),
			'themes_url' => admin_url( 'themes.php' ),
		);
	}

	/**
	 * Says what keeps WordPress from changing theme files at all.
	 *
	 * @return string Empty when nothing does.
	 */
	private static function blocked(): string {
		if ( ! wp_is_file_mod_allowed( 'capability_update_core' ) ) {
			return __( 'This site does not allow changes to files (DISALLOW_FILE_MODS in wp-config.php, or a plugin that does the same). WordPress then installs no updates, by hand or automatically. Remove that line, or put the new version on the server yourself. The Security screen of this theme does not cause this: its switch only locks the file editors.', 'liteforge-site-tools' );
		}
		if ( is_multisite() && ! current_user_can( 'update_themes' ) ) {
			return __( 'In a network of sites only the network administrator can update themes.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Says what keeps WordPress from updating automatically, although updating by hand works.
	 *
	 * @return string Empty when nothing does.
	 */
	private static function manual(): string {
		// These functions are not there in a REST request.
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		if ( ! wp_is_auto_update_enabled_for_type( 'theme' ) ) {
			return __( 'Automatic theme updates are switched off for this whole site, in wp-config.php or by a plugin. You can still update by hand.', 'liteforge-site-tools' );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
		$updater = new \WP_Automatic_Updater();
		if ( $updater->is_disabled() ) {
			return __( 'Automatic updates are switched off for this whole site (AUTOMATIC_UPDATER_DISABLED in wp-config.php, or a plugin). You can still update by hand.', 'liteforge-site-tools' );
		}
		if ( $updater->is_vcs_checkout( get_theme_root( Theme::slug() ) ) ) {
			return __( 'This site is under version control (a .git or .svn folder), so WordPress does not update it automatically. You can still update by hand.', 'liteforge-site-tools' );
		}
		if ( 'direct' !== get_filesystem_method( array(), get_theme_root( Theme::slug() ) ) && ! defined( 'FTP_PASS' ) && ! defined( 'FTP_PRIKEY' ) ) {
			return __( 'WordPress needs an FTP password to change files on this server, so it cannot update automatically. You can still update by hand.', 'liteforge-site-tools' );
		}
		return '';
	}
}
