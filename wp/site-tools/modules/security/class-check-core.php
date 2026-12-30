<?php
/**
 * Compares WordPress itself with the official file list.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Finds changed, missing and unknown core files.
 */
final class Check_Core {

	private const CACHE = 'lfst_security_checksums';

	// Owners are often told to remove these, and WordPress does not need them.
	private const OPTIONAL = array( 'readme.html', 'license.txt', 'wp-config-sample.php' );

	/**
	 * Runs one step.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		$sums = self::checksums( ! $scan->cursor );
		if ( ! $scan->cursor ) {
			$root         = Files::root();
			$home         = untrailingslashit( wp_normalize_path( Server::home_path() ) );
			$scan->cursor = array(
				'walk'    => Files::start( array( $root . '/wp-admin', $root . '/wp-includes' ), array_unique( array( $root, $home ) ) ),
				'matched' => 0,
				'offline' => ! $sums,
			);
			self::missing( $scan, $sums );
			return false;
		}
		$done = Files::walk( $scan->cursor['walk'], $clock, static fn( $path ) => self::visit( $scan, $path, $sums ) );

		$scan->current = '';
		if ( ! $done ) {
			return false;
		}
		if ( $scan->cursor['offline'] || ! $sums ) {
			$scan->check( 'core', 'not_checked', 'core_offline', array( $scan->cursor['walk']['files'] ) );
		} else {
			$scan->check( 'core', 'checked', 'core_compared', array( $scan->cursor['matched'], wp_get_wp_version() ) );
		}
		return true;
	}

	/**
	 * Official MD5 sums for this version and language, without the bundled plugins and themes.
	 *
	 * @param bool $fetch Whether to ask WordPress.org when there is no stored copy.
	 * @return array<string, string> Empty when they are not available.
	 */
	private static function checksums( bool $fetch ): array {
		$key    = wp_get_wp_version() . '|' . ( $GLOBALS['wp_local_package'] ?? 'en_US' );
		$stored = get_transient( self::CACHE );
		if ( is_array( $stored ) && $stored['key'] === $key ) {
			return $stored['sums'];
		}
		if ( ! $fetch ) {
			return array();
		}
		require_once ABSPATH . 'wp-admin/includes/update.php';
		list( $version, $locale ) = explode( '|', $key );
		$sums                     = get_core_checksums( $version, $locale );
		if ( ! is_array( $sums ) || count( $sums ) < 100 ) {
			return array();
		}
		$sums = array_filter( $sums, static fn( $file ) => ! str_starts_with( (string) $file, 'wp-content/' ), ARRAY_FILTER_USE_KEY );
		set_transient(
			self::CACHE,
			array(
				'key'  => $key,
				'sums' => $sums,
			),
			DAY_IN_SECONDS
		);
		return $sums;
	}

	/**
	 * Reports files that should exist and do not.
	 *
	 * @param Scan                  $scan Scan.
	 * @param array<string, string> $sums Official sums.
	 * @return void
	 */
	private static function missing( Scan $scan, array $sums ): void {
		foreach ( array_keys( $sums ) as $file ) {
			if ( 0 === validate_file( $file ) && ! file_exists( ABSPATH . $file ) && ! in_array( $file, self::OPTIONAL, true ) ) {
				$scan->add( 'core_missing', $file );
			}
		}
	}

	/**
	 * Examines one file.
	 *
	 * @param Scan                  $scan Scan.
	 * @param string                $path Normalized path.
	 * @param array<string, string> $sums Official sums, or none.
	 * @return void
	 */
	private static function visit( Scan $scan, string $path, array $sums ): void {
		if ( in_array( $path, $scan->state['skip'], true ) ) {
			return;
		}
		$scan->current = $path;
		$name          = Files::relative( $path );
		$expected      = $sums[ $name ] ?? null;
		$is_php        = str_ends_with( $path, '.php' );
		if ( null !== $expected ) {
			$content = $is_php ? Files::read( $path, 8 * MB_IN_BYTES ) : '';
			$actual  = $is_php ? md5( $content ) : md5_file( $path );
			if ( $actual === $expected ) {
				++$scan->cursor['matched'];
				Check_Leftovers::mark( $scan, $content );
				return;
			}
			if ( ! in_array( $name, self::OPTIONAL, true ) ) {
				$scan->add( 'core_changed', $name, array(), (string) $actual );
			}
		} elseif ( $sums && $name !== $path ) {
			$runnable = (bool) preg_match( '/\.(php\d?|phtml|phar|pht)$/i', $name );
			if ( str_contains( $name, '/' ) ) {
				$scan->add( $runnable ? 'core_unknown' : 'core_extra', $name, array(), $runnable ? (string) md5_file( $path ) : '' );
			} elseif ( $runnable && 'wp-config.php' !== $name ) {
				$scan->add( 'root_unknown', $name, array(), (string) md5_file( $path ) );
			}
		}
		Check_Code::examine( $scan, $path, false );
	}
}
