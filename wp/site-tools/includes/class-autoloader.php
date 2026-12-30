<?php
/**
 * Loads classes when they are first used.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the file of a class by its name, so that a page view reads only the files it needs.
 *
 * Example: Mega_Menu in the namespace MegaMenu is modules/mega-menu/class-mega-menu.php.
 */
final class Autoloader {

	/** Namespaces whose folder has another name. */
	private const FOLDERS = array( 'MediaLibrary' => 'media' );

	/** Interfaces, which are in files that start with "interface-". */
	private const INTERFACES = array( 'Module', 'Backups\Destination', 'Redirects\Source', 'Trash\Kind' );

	/** Classes that extend parts of WordPress that are not always loaded. Their own module loads them. */
	private const LATE = array( 'ai/class-failure.php', 'ai/class-model.php', 'ai/class-registry.php', 'ai/class-transport.php', 'mail/class-smtp.php' );

	/**
	 * Starts loading classes on demand.
	 *
	 * @return void
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'load' ), true, true );
		// These replace files of this code while it runs. Everything must be in memory first, so that versions never mix.
		add_filter( 'upgrader_pre_install', array( self::class, 'load_all' ), 0 );
		add_filter( 'lfst_backup_restore_step', array( self::class, 'load_all' ), 0 );
	}

	/**
	 * Loads one class or interface.
	 *
	 * @param string $name Full name.
	 * @return void
	 */
	public static function load( string $name ): void {
		if ( ! str_starts_with( $name, __NAMESPACE__ . '\\' ) ) {
			return;
		}
		$name  = substr( $name, strlen( __NAMESPACE__ ) + 1 );
		$parts = explode( '\\', $name );
		$file  = ( in_array( $name, self::INTERFACES, true ) ? 'interface-' : 'class-' ) . strtolower( str_replace( '_', '-', (string) array_pop( $parts ) ) ) . '.php';
		if ( ! $parts ) {
			require_once LFST_DIR . 'includes/' . $file;
			return;
		}
		$folder = self::FOLDERS[ $parts[0] ] ?? strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '-$0', $parts[0] ) );
		// A theme may leave a module out. Asking the disk for each file instead would undo what the opcode cache saves.
		if ( Plugin::has( $folder ) ) {
			require_once LFST_DIR . "modules/{$folder}/{$file}";
		}
	}

	/**
	 * Loads every class.
	 *
	 * @param mixed $value Value of the filter, which is not changed.
	 * @return mixed
	 */
	public static function load_all( $value = null ) {
		Plugin::modules();
		$late = array_map( static fn( string $file ): string => LFST_DIR . 'modules/' . $file, self::LATE );
		foreach ( array_merge( (array) glob( LFST_DIR . 'includes/class-*.php' ), array_diff( (array) glob( LFST_DIR . 'modules/*/class-*.php' ), $late ) ) as $file ) {
			require_once $file;
		}
		return $value;
	}
}
