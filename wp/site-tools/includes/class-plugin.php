<?php
/**
 * Plugin bootstrap and module registry.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * Finds modules in modules/<id>/module.php and boots the enabled ones.
 */
final class Plugin {

	private const ENABLED_OPTION = 'lfst_enabled_modules';

	/**
	 * Loaded modules keyed by identifier. Null for a module that is not loaded yet.
	 *
	 * @var array<string, Module|null>
	 */
	private static array $modules = array();

	/**
	 * Hooks the enabled modules. Visitor pages load only those.
	 *
	 * @return void
	 */
	public static function boot(): void {
		self::find();
		add_action( 'rest_api_init', array( Settings::class, 'register_routes' ) );
		Admin::register();
		Upgrade::register();
		if ( is_admin() || wp_doing_cron() || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			// Some modules still clean up and answer privacy requests while they are switched off.
			self::modules();
		}
		// These options are missing until something is saved or logged, and WordPress asks the database for a missing option every time.
		Settings::prime( array_keys( self::$modules ), array( self::ENABLED_OPTION, 'lfst_mail_db' ) );
		foreach ( self::enabled() as $id ) {
			self::module( $id )?->register();
		}
	}

	/**
	 * Lists the bundled modules without loading them. The name of a folder is the identifier.
	 *
	 * @return void
	 */
	private static function find(): void {
		if ( self::$modules ) {
			return;
		}
		self::$modules = array_fill_keys( array_diff( (array) scandir( LFST_DIR . 'modules' ), array( '.', '..', 'index.php' ) ), null );
	}

	/**
	 * Whether a module is bundled.
	 *
	 * @param string $id Module identifier.
	 * @return bool
	 */
	public static function has( string $id ): bool {
		self::find();
		return array_key_exists( $id, self::$modules );
	}

	/**
	 * All bundled modules.
	 *
	 * @return array<string, Module>
	 */
	public static function modules(): array {
		self::find();
		foreach ( array_keys( self::$modules ) as $id ) {
			self::module( $id );
		}
		return array_filter( self::$modules );
	}

	/**
	 * Returns one module, whether or not it is enabled. Its file returns a Module instance.
	 *
	 * @param string $id Module identifier.
	 * @return Module|null
	 */
	public static function module( string $id ): ?Module {
		if ( ! self::has( $id ) ) {
			return null;
		}
		if ( ! self::$modules[ $id ] ) {
			$module = require LFST_DIR . "modules/{$id}/module.php";
			if ( ! $module instanceof Module ) {
				unset( self::$modules[ $id ] );
				return null;
			}
			self::$modules[ $id ] = $module;
		}
		return self::$modules[ $id ];
	}

	/**
	 * Identifiers of enabled modules. Every module is enabled until an administrator changes the list.
	 *
	 * @return string[]
	 */
	public static function enabled(): array {
		$stored = get_option( self::ENABLED_OPTION, null );
		$all    = array_keys( self::$modules );
		return is_array( $stored ) ? array_values( array_intersect( $all, $stored ) ) : $all;
	}

	/**
	 * Whether a module is enabled.
	 *
	 * @param string $id Module identifier.
	 * @return bool
	 */
	public static function is_enabled( string $id ): bool {
		return in_array( $id, self::enabled(), true );
	}

	/**
	 * Saves the list of enabled modules, and lets each changed module clean up or prepare.
	 *
	 * @param string[] $ids Module identifiers.
	 * @return void
	 */
	public static function set_enabled( array $ids ): void {
		$before = self::enabled();
		$after  = array_values( array_intersect( array_keys( self::$modules ), $ids ) );
		update_option( self::ENABLED_OPTION, $after, true );
		foreach ( array_diff( $before, $after ) as $id ) {
			$module = self::module( $id );
			if ( $module && method_exists( $module, 'deactivate' ) ) {
				$module->deactivate();
			}
		}
		foreach ( array_diff( $after, $before ) as $id ) {
			$module = self::module( $id );
			if ( $module && method_exists( $module, 'activate' ) ) {
				$module->activate();
			}
		}
	}

	/**
	 * Switches on modules that came with a new version. Without this they would stay off on every site whose owner has
	 * changed the list once.
	 *
	 * @param string[] $ids Module identifiers.
	 * @return void
	 */
	public static function add_new( array $ids ): void {
		if ( ! $ids ) {
			return;
		}
		if ( is_array( get_option( self::ENABLED_OPTION, null ) ) ) {
			self::set_enabled( array_merge( self::enabled(), $ids ) );
			return;
		}
		foreach ( $ids as $id ) {
			$module = self::module( $id );
			if ( $module && method_exists( $module, 'activate' ) ) {
				$module->activate();
			}
		}
	}

	/**
	 * Module list for the admin screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe(): array {
		return array_values(
			array_map(
				static fn( Module $m ) => array(
					'id'          => $m->id(),
					'title'       => $m->title(),
					'description' => $m->description(),
					'enabled'     => self::is_enabled( $m->id() ),
					'schema'      => $m->schema(),
				),
				self::modules()
			)
		);
	}

	/**
	 * Runs module activation callbacks.
	 *
	 * @return void
	 */
	public static function activate(): void {
		$modules = self::modules();
		/** Fires once when Site Tools is activated, after modules are loaded. */
		do_action( 'lfst_activate' );
		foreach ( $modules as $module ) {
			if ( method_exists( $module, 'activate' ) ) {
				$module->activate();
			}
		}
	}

	/**
	 * Clears scheduled events. Settings and content are kept.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		foreach ( self::modules() as $module ) {
			if ( method_exists( $module, 'deactivate' ) ) {
				$module->deactivate();
			}
		}
	}
}
