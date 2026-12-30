<?php
/**
 * Admin screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Site Tools screen and loads module panels on it.
 */
final class Admin {

	/**
	 * Adds admin hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		Overview::register();
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/**
	 * Adds the menu entry.
	 *
	 * @return void
	 */
	public static function menu(): void {
		$title = LFST_IN_THEME ? __( 'Theme settings', 'liteforge-site-tools' ) : __( 'Site Tools', 'liteforge-site-tools' );
		add_menu_page(
			$title,
			$title,
			'manage_options',
			'liteforge-site-tools',
			static function () use ( $title ) {
				echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1><div id="lfst-admin"></div></div>';
			},
			'dashicons-admin-tools',
			61
		);
	}

	/**
	 * Loads the admin application only on its own screen. The panels of the features are only registered: the screen gets
	 * their addresses and loads each one when it is opened.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( string $hook ): void {
		if ( 'toplevel_page_liteforge-site-tools' !== $hook ) {
			return;
		}
		self::enqueue( 'admin' );
		wp_enqueue_style( 'wp-components' );
		$names = array();
		foreach ( Plugin::enabled() as $id ) {
			if ( file_exists( LFST_DIR . "build/{$id}-admin/index.js" ) ) {
				$names[ $id ] = "{$id}-admin";
				self::register_bundle( $names[ $id ] );
			}
		}
		/** Fires when the Site Tools screen loads its assets. Data for a panel goes in front of its script, "lfst-<id>-admin". */
		do_action( 'lfst_admin_assets' );

		$settings = array();
		foreach ( Plugin::enabled() as $id ) {
			// Without the cast, a feature without settings would arrive as a list.
			$settings[ $id ] = (object) Settings::get( Plugin::modules()[ $id ] );
		}
		$data = array(
			'modules'  => Plugin::describe(),
			'settings' => $settings,
			'panels'   => array_map( array( self::class, 'panel' ), $names ),
			'overview' => isset( $_GET['tab'] ) ? null : Overview::items(), // phpcs:ignore WordPress.Security.NonceVerification -- Selects what to show.
		);
		wp_add_inline_script( 'lfst-admin', 'window.lfstAdmin = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/**
	 * What the screen needs to load a panel later. Scripts of WordPress that the panel uses are loaded at once.
	 *
	 * @param string $name Bundle directory name.
	 * @return array{js: string, css: string, before: string}
	 */
	private static function panel( string $name ): array {
		$scripts = wp_scripts();
		$handle  = "lfst-{$name}";
		$script  = $scripts->registered[ $handle ];
		$style   = wp_styles()->registered[ $handle ] ?? null;
		array_map( 'wp_enqueue_script', $script->deps );
		return array(
			'js'     => add_query_arg( 'ver', (string) $script->ver, (string) $script->src ),
			'css'    => $style ? add_query_arg( 'ver', (string) $style->ver, (string) $style->src ) : '',
			'before' => trim( $scripts->print_translations( $handle, false ) . "\n" . $scripts->get_inline_script_data( $handle, 'before' ) ),
		);
	}

	/**
	 * Enqueues a built bundle from build/<name>/ with its generated dependency list.
	 *
	 * @param string   $name  Bundle directory name.
	 * @param string[] $extra Additional script handles.
	 * @return void
	 */
	public static function enqueue( string $name, array $extra = array() ): void {
		self::register_bundle( $name, $extra );
		wp_enqueue_script( "lfst-{$name}" );
		if ( wp_style_is( "lfst-{$name}", 'registered' ) ) {
			wp_enqueue_style( "lfst-{$name}" );
		}
	}

	/**
	 * Registers a built bundle without loading it.
	 *
	 * @param string   $name  Bundle directory name.
	 * @param string[] $extra Additional script handles.
	 * @return void
	 */
	private static function register_bundle( string $name, array $extra = array() ): void {
		$asset = require LFST_DIR . "build/{$name}/index.asset.php";
		wp_register_script( "lfst-{$name}", LFST_URL . "build/{$name}/index.js", array_merge( $asset['dependencies'], $extra ), $asset['version'], true );
		wp_set_script_translations( "lfst-{$name}", 'liteforge-site-tools' );
		if ( file_exists( LFST_DIR . "build/{$name}/index.css" ) ) {
			wp_register_style( "lfst-{$name}", LFST_URL . "build/{$name}/index.css", array( 'wp-components' ), $asset['version'] );
		}
	}
}
