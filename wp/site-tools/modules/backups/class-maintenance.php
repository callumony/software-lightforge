<?php
/**
 * Maintenance mode during a restore.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Uses WordPress's own .maintenance file. Visitors see "briefly unavailable", while the browser that runs the restore
 * gets through with a cookie. WordPress ignores the file ten minutes after its last renewal.
 */
final class Maintenance {

	private const COOKIE = 'lfst_restore';

	/** Marks a file as ours, so that an update that WordPress runs is never disturbed. */
	private const MARK = '// lfst-restore';

	/**
	 * Path of the file.
	 *
	 * @return string
	 */
	private static function file(): string {
		return ABSPATH . '.maintenance';
	}

	/**
	 * Starts maintenance mode or renews it.
	 *
	 * @param string $key Secret that lets a request through.
	 * @return void
	 * @throws Problem When the file cannot be written.
	 */
	public static function start( string $key ): void {
		$lines = array(
			'<?php',
			self::MARK,
			'$upgrading = ' . time() . ';',
			sprintf( "if ( isset( \$_COOKIE['%1\$s'] ) && is_string( \$_COOKIE['%1\$s'] ) && hash_equals( '%2\$s', hash( 'sha256', \$_COOKIE['%1\$s'] ) ) ) {", self::COOKIE, hash( 'sha256', $key ) ),
			"\t\$upgrading = 0;",
			"\tif ( str_contains( rawurldecode( \$_SERVER['REQUEST_URI'] ?? '' ), '/liteforge/v1/backups/' ) ) {",
			...self::only_own_code(),
			"\t}",
			'}',
		);
		$php   = implode( "\n", $lines ) . "\n";
		if ( ( file_exists( self::file() ) && ! self::is_ours() ) || strlen( $php ) !== @file_put_contents( self::file(), $php ) ) {
			throw new Problem( __( 'Maintenance mode could not be started. WordPress may be updating itself, or the web server may not write to the WordPress folder. Nothing was changed.', 'liteforge-site-tools' ), 'lfst_backup_maintenance' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( self::file(), true );
		}
	}

	/**
	 * Lines that keep other plugins, and the theme when this code is not part of it, out of the requests that run the
	 * restore. A restored plugin that breaks the site can then never stop the restore from being undone.
	 *
	 * @return string[]
	 */
	private static function only_own_code(): array {
		if ( LFST_IN_THEME ) {
			return array( "\t\tadd_filter( 'option_active_plugins', '__return_empty_array' );" );
		}
		$own = var_export( plugin_basename( LFST_FILE ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Writes PHP source.
		return array(
			"\t\tadd_filter( 'option_active_plugins', static fn( \$all ) => array_values( array_intersect( (array) \$all, array( {$own} ) ) ) );",
			"\t\tadd_filter( 'option_template', '__return_empty_string' );",
			"\t\tadd_filter( 'option_stylesheet', '__return_empty_string' );",
		);
	}

	/**
	 * Ends maintenance mode.
	 *
	 * @return void
	 */
	public static function stop(): void {
		if ( self::is_ours() ) {
			wp_delete_file( self::file() );
		}
	}

	/**
	 * Whether the current file was made here.
	 *
	 * @return bool
	 */
	private static function is_ours(): bool {
		return str_contains( (string) @file_get_contents( self::file(), false, null, 0, 40 ), self::MARK );
	}

	/**
	 * Lets the current browser through.
	 *
	 * @param string $key Secret.
	 * @return void
	 */
	public static function let_in( string $key ): void {
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				$key,
				array(
					'expires'  => time() + DAY_IN_SECONDS,
					'path'     => SITECOOKIEPATH,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Strict',
				)
			);
		}
	}

	/**
	 * Cookie header for a request from the site to itself.
	 *
	 * @param string $key Secret.
	 * @return string
	 */
	public static function cookie( string $key ): string {
		return self::COOKIE . '=' . $key;
	}
}
