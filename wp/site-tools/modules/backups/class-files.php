<?php
/**
 * File operations that cannot leave the directory they are given.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Safe paths, moves and deletes. Links are never followed below a starting directory.
 */
final class Files {

	/**
	 * Path with forward slashes and without a trailing slash.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function normal( string $path ): string {
		return untrailingslashit( wp_normalize_path( $path ) );
	}

	/**
	 * Whether a normalized path is a directory or lies inside it. Compares text only.
	 *
	 * @param string $path      Path to test.
	 * @param string $directory Directory.
	 * @return bool
	 */
	public static function within( string $path, string $directory ): bool {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$path      = strtolower( $path );
			$directory = strtolower( $directory );
		}
		return $path === $directory || str_starts_with( $path, $directory . '/' );
	}

	/**
	 * Whether text is a plain relative path that stays inside its parent on every system.
	 *
	 * @param mixed $path Path with forward slashes.
	 * @return bool
	 */
	public static function is_relative( $path ): bool {
		if ( ! is_string( $path ) || '' === $path || strlen( $path ) > 4000 || preg_match( '/[\x00-\x1f\\\\]/', $path ) || ! preg_match( '//u', $path ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return false;
			}
			if ( 'Windows' === PHP_OS_FAMILY && preg_match( '/[:*?"<>|]|[. ]$|^(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$)/i', $part ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a directory entry is a real file or folder and not a link to somewhere else.
	 *
	 * @param string $path      Path to test.
	 * @param string $directory Real path of the directory that holds it.
	 * @return bool
	 */
	public static function is_real( string $path, string $directory ): bool {
		if ( is_link( $path ) ) {
			return false;
		}
		// Windows junctions are not reported as links.
		return '\\' !== DIRECTORY_SEPARATOR || ! is_dir( $path ) || 0 === strcasecmp( (string) realpath( $path ), rtrim( $directory, '\\' ) . '\\' . basename( $path ) );
	}

	/**
	 * Whether every existing directory between a root and a path is real, so writing there cannot end up elsewhere.
	 *
	 * @param string $root     Starting directory. It may itself be a link.
	 * @param string $relative Relative path below it.
	 * @return bool
	 */
	public static function is_inside( string $root, string $relative ): bool {
		if ( ! self::is_relative( $relative ) ) {
			return false;
		}
		$path = $root;
		foreach ( explode( '/', $relative ) as $part ) {
			$parent = (string) realpath( $path );
			$path  .= '/' . $part;
			if ( is_link( $path ) ) {
				return false;
			}
			if ( ! file_exists( $path ) ) {
				return true;
			}
			if ( ! self::is_real( $path, $parent ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Creates a directory with its parents.
	 *
	 * @param string $directory Directory.
	 * @return void
	 * @throws Problem When it cannot be created.
	 */
	public static function make( string $directory ): void {
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			throw new Problem( __( 'A folder could not be created. The disk may be full, or the web server may not be allowed to write there.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
	}

	/**
	 * Moves a file or directory to a path that does not exist yet.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return void
	 * @throws Problem When it cannot be moved.
	 */
	public static function move( string $from, string $to ): void {
		clearstatcache();
		$ok = ! file_exists( $to ) && ! is_link( $to );
		if ( $ok && ! @rename( $from, $to ) ) {
			// Another disk: copy beside the destination first, so nothing half-copied ever has the real name.
			$partial = dirname( $to ) . '/.lfst-partial-' . substr( md5( $to ), 0, 12 );
			self::remove( $partial );
			$ok = self::copy( $from, $partial ) && @rename( $partial, $to );
			self::remove( $ok ? $from : $partial );
		}
		if ( ! $ok ) {
			/* translators: %s: file or folder name. */
			throw new Problem( sprintf( __( '“%s” could not be moved. Another program may be using it, or the web server may not be allowed to change it.', 'liteforge-site-tools' ), basename( $to ) ), 'lfst_backup_move' );
		}
	}

	/**
	 * Copies a file or directory. Links are left out.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	private static function copy( string $from, string $to ): bool {
		if ( ! is_dir( $from ) ) {
			return @copy( $from, $to ) && filesize( $from ) === filesize( $to );
		}
		if ( ! @mkdir( $to ) ) {
			return false;
		}
		$parent = (string) realpath( $from );
		foreach ( self::names( $from ) as $name ) {
			if ( self::is_real( "{$from}/{$name}", $parent ) && ! self::copy( "{$from}/{$name}", "{$to}/{$name}" ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Names in a directory, sorted.
	 *
	 * @param string $directory Directory.
	 * @return string[]
	 */
	public static function names( string $directory ): array {
		$names = is_dir( $directory ) ? @scandir( $directory ) : false;
		return $names ? array_values( array_diff( $names, array( '.', '..' ) ) ) : array();
	}

	/**
	 * Deletes a file or directory. Links are removed, never followed.
	 *
	 * @param string     $path  Path to delete.
	 * @param Clock|null $clock Budget. Without one, everything is deleted at once.
	 * @return bool Whether nothing is left.
	 */
	public static function remove( string $path, ?Clock $clock = null ): bool {
		clearstatcache( true, $path );
		if ( is_link( $path ) ) {
			return @unlink( $path ) || @rmdir( $path );
		}
		if ( ! file_exists( $path ) ) {
			return true;
		}
		if ( ! is_dir( $path ) ) {
			return @unlink( $path ) || ( @chmod( $path, 0644 ) && @unlink( $path ) );
		}
		if ( ! self::is_real( $path, (string) realpath( dirname( $path ) ) ) ) {
			// Removes a Windows junction and leaves its target.
			return @rmdir( $path );
		}
		$done = true;
		foreach ( self::names( $path ) as $name ) {
			if ( $clock && $clock->over() ) {
				return false;
			}
			$done = self::remove( "{$path}/{$name}", $clock ) && $done;
		}
		return $done && @rmdir( $path );
	}
}
