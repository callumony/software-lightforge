<?php
/**
 * Safe, resumable access to the site's files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Lists and reads files as untrusted data. Links are never followed.
 */
final class Files {

	private const VERSION_CONTROL = array( '.git', '.svn', '.hg' );

	/**
	 * WordPress folder without a trailing slash.
	 *
	 * @return string
	 */
	public static function root(): string {
		return untrailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * Uploads folder without a trailing slash.
	 *
	 * @return string
	 */
	public static function uploads(): string {
		return untrailingslashit( wp_normalize_path( wp_upload_dir( null, false )['basedir'] ) );
	}

	/**
	 * Folders that hold everything added to WordPress: themes, plugins, must-use plugins and uploads.
	 *
	 * @return string[]
	 */
	public static function content_roots(): array {
		$roots = array();
		foreach ( array( WP_CONTENT_DIR, WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, get_theme_root(), self::uploads() ) as $dir ) {
			$dir = untrailingslashit( wp_normalize_path( $dir ) );
			foreach ( $roots as $root ) {
				if ( self::within( $dir, $root ) ) {
					continue 2;
				}
			}
			if ( is_dir( $dir ) ) {
				$roots[] = $dir;
			}
		}
		return $roots;
	}

	/**
	 * Whether a normalized path is a folder or lies inside it. Compares text only.
	 *
	 * @param string $path Path to test.
	 * @param string $root Folder without a trailing slash.
	 * @return bool
	 */
	public static function within( string $path, string $root ): bool {
		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	/**
	 * Path relative to the WordPress folder, for display and for identifying a finding.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	public static function relative( string $path ): string {
		$root = self::root();
		return self::within( $path, $root ) ? ltrim( substr( $path, strlen( $root ) ), '/' ) : $path;
	}

	/**
	 * Whether a path is a real file or folder where it says it is, and not a link to somewhere else.
	 *
	 * @param string $path   Path to test.
	 * @param string $folder Real path of the folder that holds it.
	 * @return bool
	 */
	private static function is_real( string $path, string $folder ): bool {
		if ( is_link( $path ) ) {
			return false;
		}
		// Windows junctions are not reported as links.
		return '\\' !== DIRECTORY_SEPARATOR || ! is_dir( $path ) || 0 === strcasecmp( (string) realpath( $path ), $folder . '\\' . basename( $path ) );
	}

	/**
	 * New position for walk().
	 *
	 * @param string[] $deep Folders to read with everything inside them.
	 * @param string[] $flat Folders to read without their subfolders.
	 * @return array<string, mixed>
	 */
	public static function start( array $deep, array $flat = array() ): array {
		$stack = array();
		foreach ( $deep as $dir ) {
			$stack[] = array( $dir, true );
		}
		foreach ( $flat as $dir ) {
			$stack[] = array( $dir, false );
		}
		return array(
			'stack' => $stack,
			'dir'   => null,
			'at'    => '',
			'done'  => 0,
			'links' => 0,
			'files' => 0,
		);
	}

	/**
	 * Visits files until the clock runs out. Call again with the same position to continue.
	 *
	 * @param array    $cursor Position from start(), updated in place.
	 * @param Clock    $clock  Budget.
	 * @param callable $visit  Receives the normalized path of each file.
	 * @return bool Whether every file has been visited.
	 */
	public static function walk( array &$cursor, Clock $clock, callable $visit ): bool {
		while ( null !== $cursor['dir'] || $cursor['stack'] ) {
			$fresh = null === $cursor['dir'];
			if ( $fresh ) {
				$cursor['dir'] = array_pop( $cursor['stack'] );
				$cursor['at']  = '';
			}
			list( $dir, $deep ) = $cursor['dir'];
			foreach ( self::entries( $dir, $deep, $fresh, $cursor ) as $name ) {
				if ( strcmp( $name, $cursor['at'] ) <= 0 ) {
					continue;
				}
				$cursor['at'] = $name;
				++$cursor['files'];
				$visit( $dir . '/' . $name );
				if ( $clock->over() ) {
					return false;
				}
			}
			$cursor['dir'] = null;
			++$cursor['done'];
			if ( $clock->over() ) {
				return ! $cursor['stack'];
			}
		}
		return true;
	}

	/**
	 * Sorted file names in a folder. Queues its subfolders the first time.
	 *
	 * @param string $dir    Folder.
	 * @param bool   $deep   Whether to queue subfolders.
	 * @param bool   $fresh  Whether the folder is being opened for the first time.
	 * @param array  $cursor Position, updated in place.
	 * @return string[]
	 */
	private static function entries( string $dir, bool $deep, bool $fresh, array &$cursor ): array {
		$names  = is_dir( $dir ) && is_readable( $dir ) ? scandir( $dir ) : array();
		$parent = (string) realpath( $dir );
		$files  = array();
		foreach ( $names ? $names : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( ! self::is_real( $path, $parent ) ) {
				$cursor['links'] += $fresh ? 1 : 0;
			} elseif ( ! is_dir( $path ) ) {
				$files[] = $name;
			} elseif ( $deep && $fresh && ! in_array( $name, self::VERSION_CONTROL, true ) ) {
				$cursor['stack'][] = array( $path, true );
			}
		}
		sort( $files, SORT_STRING );
		return $files;
	}

	/**
	 * Share of the known folders already visited.
	 *
	 * @param array $cursor Position.
	 * @return float From 0 to 1.
	 */
	public static function progress( array $cursor ): float {
		$known = $cursor['done'] + count( $cursor['stack'] ) + 1;
		return $cursor['done'] / $known;
	}

	/**
	 * Reads part of a file.
	 *
	 * @param string $path   File.
	 * @param int    $max    Most bytes to read.
	 * @param int    $offset Where to start.
	 * @return string Empty when it cannot be read.
	 */
	public static function read( string $path, int $max, int $offset = 0 ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		return (string) file_get_contents( $path, false, null, $offset, $max ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
