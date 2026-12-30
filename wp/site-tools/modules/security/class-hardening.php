<?php
/**
 * Protections that WordPress itself can enforce.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

use Liteforge\SiteTools\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds hooks only for the switches that are on. Nothing is stored, so a switch that is turned off leaves nothing behind.
 */
final class Hardening {

	/**
	 * Settings of this request.
	 *
	 * @var array<string, mixed>
	 */
	private static array $on = array();

	/**
	 * Adds the hooks for the active switches.
	 *
	 * @return void
	 */
	public static function start(): void {
		self::$on = Security::settings();
		if ( self::$on['no_theme_editor'] || self::$on['no_plugin_editor'] || self::$on['block_htaccess'] ) {
			add_filter( 'map_meta_cap', array( self::class, 'editor_caps' ), 10, 2 );
			add_action( 'load-theme-editor.php', array( self::class, 'refuse_editor' ) );
			add_action( 'load-plugin-editor.php', array( self::class, 'refuse_editor' ) );
			add_action( 'wp_ajax_edit-theme-plugin-file', array( self::class, 'refuse_edit' ), 0 );
		}
		if ( self::$on['block_htaccess'] ) {
			add_filter( 'editable_extensions', array( self::class, 'no_server_files' ), 99 );
			add_filter( 'wp_theme_editor_filetypes', array( self::class, 'no_server_files' ), 99 );
			// Yoast SEO has its own .htaccess editor and asks this filter first.
			add_filter( 'wpseo_allow_system_file_edit', '__return_false', 99 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
		if ( self::$on['security_headers'] || self::$on['same_site_frames'] ) {
			add_action( 'send_headers', array( self::class, 'headers' ), 99 );
			add_action( 'admin_init', array( self::class, 'headers' ), 99 );
			add_action( 'login_init', array( self::class, 'headers' ), 99 );
		}
		if ( self::$on['hide_version'] ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string', 99 );
			add_filter( 'style_loader_src', array( self::class, 'mask_version' ), 99 );
			add_filter( 'script_loader_src', array( self::class, 'mask_version' ), 99 );
		}
		if ( self::$on['no_xmlrpc'] ) {
			self::stop_xmlrpc();
		}
		if ( self::$on['no_user_list'] ) {
			add_filter( 'request', array( self::class, 'no_author_number' ) );
			add_filter( 'rest_pre_dispatch', array( self::class, 'no_user_route' ), 10, 3 );
			add_filter( 'oembed_response_data', array( self::class, 'no_embed_author' ), 99 );
			add_filter( 'wp_sitemaps_add_provider', array( self::class, 'no_user_sitemap' ), 10, 2 );
		}
		if ( self::$on['no_right_click'] || self::$on['no_image_drag'] ) {
			add_action( 'wp_enqueue_scripts', array( self::class, 'copy_script' ) );
		}
	}

	/**
	 * Takes away the right to edit theme or plugin files.
	 *
	 * @param string[] $caps Required capabilities.
	 * @param string   $cap  Requested capability.
	 * @return string[]
	 */
	public static function editor_caps( $caps, $cap ): array {
		$blocked = array(
			'edit_themes'  => 'no_theme_editor',
			'edit_plugins' => 'no_plugin_editor',
			'edit_files'   => 'block_htaccess',
		);
		$caps    = (array) $caps;
		if ( isset( $blocked[ $cap ] ) && self::$on[ $blocked[ $cap ] ] ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	/**
	 * Refuses the theme or plugin file editor screen.
	 *
	 * @return void
	 */
	public static function refuse_editor(): void {
		$setting = 'load-theme-editor.php' === current_action() ? 'no_theme_editor' : 'no_plugin_editor';
		if ( self::$on[ $setting ] ) {
			wp_die( esc_html__( 'Editing these files is switched off under Security.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Refuses saving a file through the editors' background request.
	 *
	 * @return void
	 */
	public static function refuse_edit(): void {
		// phpcs:disable WordPress.Security -- Only refuses. WordPress checks the nonce before it saves anything.
		$name    = strtolower( basename( str_replace( '\\', '/', (string) wp_unslash( is_string( $_POST['file'] ?? null ) ? $_POST['file'] : '' ) ) ) );
		$refused = ( ! empty( $_POST['theme'] ) && self::$on['no_theme_editor'] ) || ( ! empty( $_POST['plugin'] ) && self::$on['no_plugin_editor'] );
		// phpcs:enable
		if ( $refused || ( self::$on['block_htaccess'] && ( str_contains( $name, '.ht' ) || str_ends_with( $name, '.user.ini' ) ) ) ) {
			wp_send_json_error(
				array(
					'code'    => 'lfst_editing_off',
					'message' => __( 'Editing this file is switched off under Security.', 'liteforge-site-tools' ),
				),
				403
			);
		}
	}

	/**
	 * Keeps server settings files out of the file editors.
	 *
	 * @param string[] $types File extensions.
	 * @return string[]
	 */
	public static function no_server_files( $types ): array {
		return array_values( array_diff( (array) $types, array( 'htaccess', 'htpasswd', 'ini' ) ) );
	}

	/**
	 * Sends protective headers, unless the server or another plugin already sent its own.
	 *
	 * @return void
	 */
	public static function headers(): void {
		if ( headers_sent() ) {
			return;
		}
		$headers = array();
		if ( self::$on['security_headers'] ) {
			$headers = array(
				'X-Content-Type-Options' => 'nosniff',
				'Referrer-Policy'        => 'strict-origin-when-cross-origin',
				'Permissions-Policy'     => 'camera=(self), microphone=(self), geolocation=(self), usb=()',
			);
		}
		// Embedding a post elsewhere is what the embed address is for.
		if ( self::$on['same_site_frames'] && ! is_embed() ) {
			$headers['X-Frame-Options']         = 'SAMEORIGIN';
			$headers['Content-Security-Policy'] = "frame-ancestors 'self'";
		}
		/**
		 * Filters the protective headers.
		 *
		 * @param array<string, string> $headers Header values by name.
		 */
		$headers = (array) apply_filters( 'lfst_security_headers', $headers );
		$sent    = array_map( static fn( $line ) => strtolower( strtok( $line, ':' ) ), headers_list() );
		foreach ( $headers as $name => $value ) {
			// Browsers apply every Content-Security-Policy they receive, so this one is added to an existing one.
			$add = 'Content-Security-Policy' === $name;
			if ( $add || ! in_array( strtolower( $name ), $sent, true ) ) {
				header( $name . ': ' . str_replace( array( "\r", "\n" ), '', $value ), ! $add );
			}
		}
	}

	/**
	 * Replaces the WordPress version in file addresses. The value still changes with each update, so caches keep working.
	 *
	 * @param string $src File address.
	 * @return string
	 */
	public static function mask_version( $src ) {
		$version = wp_get_wp_version();
		if ( ! is_string( $src ) || is_admin() || ! preg_match( '~[?&]ver=' . preg_quote( $version, '~' ) . '(?:&|$)~', $src ) ) {
			return $src;
		}
		return add_query_arg( 'ver', substr( wp_hash( $version ), 0, 8 ), $src );
	}

	/**
	 * Refuses every XML-RPC request and stops announcing the address.
	 *
	 * @return void
	 */
	private static function stop_xmlrpc(): void {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			status_header( 403 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'XML-RPC is switched off on this site.';
			exit;
		}
		add_filter( 'xmlrpc_enabled', '__return_false', 99 );
		add_filter( 'pings_open', '__return_false', 99 );
		remove_action( 'wp_head', 'rsd_link' );
		add_filter(
			'wp_headers',
			static function ( $headers ) {
				unset( $headers['X-Pingback'] );
				return $headers;
			}
		);
	}

	/**
	 * Answers "not found" when a visitor asks for an author by number, which would reveal the user name, and for the
	 * sitemap of users, which WordPress before 7.2 would answer with the home page.
	 *
	 * @param array $vars Query variables.
	 * @return array
	 */
	public static function no_author_number( $vars ) {
		if ( 'users' === ( $vars['sitemap'] ?? '' ) ) {
			return array( 'error' => '404' );
		}
		if ( ! is_admin() && ! is_user_logged_in() && isset( $vars['author'] ) && '' !== $vars['author'] ) {
			return array( 'error' => '404' );
		}
		return $vars;
	}

	/**
	 * Hides the user list of the REST API from visitors.
	 *
	 * @param mixed            $result  Earlier result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function no_user_route( $result, $server, $request ) {
		if ( null === $result && ! is_user_logged_in() && preg_match( '~^/wp/v2/users(?:/|$)~i', $request->get_route() ) ) {
			return new \WP_Error( 'rest_user_cannot_view', __( 'Sign in to see users.', 'liteforge-site-tools' ), array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * Leaves the author out of embed information.
	 *
	 * @param array $data Embed information.
	 * @return array
	 */
	public static function no_embed_author( $data ) {
		unset( $data['author_name'], $data['author_url'] );
		return $data;
	}

	/**
	 * Leaves users out of the sitemap.
	 *
	 * @param mixed  $provider Sitemap provider.
	 * @param string $name     Provider name.
	 * @return mixed
	 */
	public static function no_user_sitemap( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	}

	/**
	 * Loads the script that discourages copying, for everyone except administrators.
	 *
	 * @return void
	 */
	public static function copy_script(): void {
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}
		$asset = require LFST_DIR . 'build/security-view/view.asset.php';
		wp_enqueue_script(
			'lfst-security-view',
			LFST_URL . 'build/security-view/view.js',
			array(),
			$asset['version'],
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script(
			'lfst-security-view',
			'window.lfstSecurity = ' . wp_json_encode(
				array(
					'menu' => (bool) self::$on['no_right_click'],
					'drag' => (bool) self::$on['no_image_drag'],
				)
			) . ';',
			'before'
		);
	}
}
