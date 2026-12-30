<?php
/**
 * Work after a change of version.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * Notices on the first request that another version is installed. It does not matter how the files got there.
 */
final class Upgrade {

	private const OPTION = 'lfst_version';

	/**
	 * Adds the hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Late, so that modules have registered their content types.
		add_action( 'init', array( self::class, 'run' ), 99 );
	}

	/**
	 * Compares the version in the database with the files.
	 *
	 * @return void
	 */
	public static function run(): void {
		// A test request during an update must not change data, because the old version may still come back.
		if ( defined( 'WP_SANDBOX_SCRAPING' ) || wp_installing() ) {
			return;
		}
		$now  = array(
			'source'  => LFST_IN_THEME ? get_template() : 'plugin',
			'version' => LFST_IN_THEME ? (string) wp_get_theme( get_template() )->get( 'Version' ) : VERSION,
		);
		$last = get_option( self::OPTION );
		$last = is_array( $last ) ? $last : array();
		if ( ( $last['source'] ?? '' ) === $now['source'] && ( $last['version'] ?? '' ) === $now['version'] ) {
			return;
		}
		$modules = array_keys( Plugin::modules() );
		// Saved first, so that a problem in one step does not repeat on every request.
		update_option( self::OPTION, $now + array( 'modules' => $modules ), true );
		if ( ! $last ) {
			return;
		}
		Plugin::add_new( array_values( array_diff( $modules, (array) ( $last['modules'] ?? $modules ) ) ) );
		if ( ( $last['source'] ?? '' ) === $now['source'] ) {
			/**
			 * Fires once after the theme or plugin was replaced by another version. Change stored data here.
			 *
			 * The new version can be lower, when the owner went back. Two requests can arrive at the same moment, so the
			 * work must be safe to do twice.
			 *
			 * @param string $new Version that is installed now.
			 * @param string $old Version before.
			 */
			do_action( 'lfst_upgraded', $now['version'], (string) ( $last['version'] ?? '' ) );
		}
	}
}
