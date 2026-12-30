<?php
/**
 * File operations that cannot leave the directory they are given.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Works only with direct file access, checked by available(); failures are handled from return values.

/**
 * Private storage for deleted plugins and themes, and safe move and delete helpers.
 */
final class Files {

	private const RUNNABLE = '/\.(php\d*|phtml|phar|phps|pht|inc|cgi|pl|py|rb|sh|bash|asp|aspx|ashx|asmx|jsp|jspx|cfm|shtml|exe|bat|cmd|ps1)$|^(\.htaccess|\.user\.ini|web\.config)$/i';

	/**
	 * Storage directory. It sits beside the plugins and themes directories so that a move is normally a single rename.
	 *
	 * @return string
	 */
	public static function root(): string {
		return wp_normalize_path( WP_CONTENT_DIR . '/lfst-trash' );
	}

	/**
	 * Whether plugins and themes can be moved to the bin on this server.
	 *
	 * @param string $source Directory that holds the plugin or theme.
	 * @return true|\WP_Error
	 */
	public static function available( string $source ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( 'direct' !== get_filesystem_method( array(), $source ) ) {
			return new \WP_Error( 'lfst_no_access', __( 'This server only lets WordPress change plugin and theme files through FTP or SSH, so they cannot be moved to the trash. To delete them permanently instead, open the Trash screen and turn off “Keep deleted plugins and themes”.', 'liteforge-site-tools' ) );
		}
		$root = self::root();
		if ( is_link( $root ) || ! wp_mkdir_p( $root ) || ! wp_is_writable( $root ) || ! self::contains( WP_CONTENT_DIR, $root ) ) {
			/* translators: %s: directory path. */
			return new \WP_Error( 'lfst_no_bin', sprintf( __( 'The trash folder %s cannot be written to. Give the web server write access to it, then try again.', 'liteforge-site-tools' ), $root ) );
		}
		// Apache and IIS obey these. Other servers do not, so each item also gets an unguessable folder name and no runnable files.
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
		);
		foreach ( $guards as $name => $content ) {
			if ( ! file_exists( "{$root}/{$name}" ) ) {
				file_put_contents( "{$root}/{$name}", $content );
			}
		}
		return true;
	}

	/**
	 * Folder of one item.
	 *
	 * @param mixed $token Token from the record.
	 * @return string Path, or an empty string when the token is not one this module makes.
	 */
	public static function slot( $token ): string {
		return is_string( $token ) && preg_match( '/^[0-9a-f]{32}$/D', $token ) ? self::root() . '/' . $token : '';
	}

	/**
	 * Whether a path from a record is a plain relative path with no way out of its parent.
	 *
	 * @param mixed $path     Path.
	 * @param int   $segments Most directory levels allowed.
	 * @return bool
	 */
	public static function is_plain( $path, int $segments = 1 ): bool {
		if ( ! is_string( $path ) || '' === $path || 0 !== validate_file( $path ) ) {
			return false;
		}
		$parts = explode( '/', $path );
		return count( $parts ) <= $segments && ! array_filter( $parts, static fn( string $part ): bool => ! preg_match( '/^[^.\/\\\\:*?"<>|\x00-\x1f][^\/\\\\:*?"<>|\x00-\x1f]*(?<![. ])$/Du', $part ) );
	}

	/**
	 * Whether a path exists inside a directory without passing through a symbolic link below that directory.
	 *
	 * @param string $directory Directory that must contain it.
	 * @param string $path      Path to check.
	 * @return bool
	 */
	public static function contains( string $directory, string $path ): bool {
		$directory = untrailingslashit( wp_normalize_path( $directory ) );
		$path      = untrailingslashit( wp_normalize_path( $path ) );
		$real_dir  = realpath( $directory );
		$real_path = realpath( $path );
		if ( ! $real_dir || ! $real_path || is_link( $path ) || ! str_starts_with( $path, $directory . '/' ) ) {
			return false;
		}
		$expected  = wp_normalize_path( $real_dir ) . substr( $path, strlen( $directory ) );
		$real_path = wp_normalize_path( $real_path );
		return 'Windows' === PHP_OS_FAMILY ? 0 === strcasecmp( $expected, $real_path ) : $expected === $real_path;
	}

	/**
	 * Names in a directory.
	 *
	 * @param string $directory Directory.
	 * @return string[]
	 */
	private static function names( string $directory ): array {
		return array_values( array_diff( @scandir( $directory ) ?: array(), array( '.', '..' ) ) );
	}

	/**
	 * Total size of a file or directory. Symbolic links count as nothing.
	 *
	 * @param string $path Path.
	 * @return int Bytes.
	 */
	public static function size( string $path ): int {
		if ( is_link( $path ) ) {
			return 0;
		}
		if ( ! is_dir( $path ) ) {
			return (int) @filesize( $path );
		}
		$total = 0;
		foreach ( self::names( $path ) as $name ) {
			if ( self::contains( $path, "{$path}/{$name}" ) ) {
				$total += self::size( "{$path}/{$name}" );
			}
		}
		return $total;
	}

	/**
	 * Moves a file or directory to a path that does not exist yet. The source stays whole until the copy is complete.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	public static function move( string $from, string $to ): bool {
		clearstatcache();
		if ( file_exists( $to ) || is_link( $to ) || ! file_exists( $from ) ) {
			return false;
		}
		return @rename( $from, $to ) || self::move_by_copy( $from, $to );
	}

	/**
	 * Moves between disks, where a rename is not possible. Hidden names keep WordPress from seeing half a plugin.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	private static function move_by_copy( string $from, string $to ): bool {
		$partial = dirname( $to ) . '/.lfst-partial-' . basename( $to );
		$old     = dirname( $from ) . '/.lfst-old-' . basename( $from );
		self::remove( $partial, dirname( $to ) );
		self::remove( $old, dirname( $from ) );
		if ( ! self::copy( $from, $partial ) || ! @rename( $from, $old ) ) {
			self::remove( $partial, dirname( $to ) );
			return false;
		}
		if ( ! @rename( $partial, $to ) ) {
			@rename( $old, $from );
			self::remove( $partial, dirname( $to ) );
			return false;
		}
		self::remove( $old, dirname( $from ) );
		return true;
	}

	/**
	 * Deletes what an interrupted move_by_copy() left, putting the source back if it had been set aside.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return void
	 */
	public static function settle( string $from, string $to ): void {
		clearstatcache();
		$old = dirname( $from ) . '/.lfst-old-' . basename( $from );
		if ( file_exists( $old ) && ! file_exists( $from ) && ! file_exists( $to ) ) {
			@rename( $old, $from );
		}
		self::remove( $old, dirname( $from ) );
		self::remove( dirname( $to ) . '/.lfst-partial-' . basename( $to ), dirname( $to ) );
	}

	/**
	 * Copies a file or directory completely. Refuses symbolic links, because a copy cannot keep them safely.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	private static function copy( string $from, string $to ): bool {
		if ( is_link( $from ) ) {
			return false;
		}
		if ( ! is_dir( $from ) ) {
			return @copy( $from, $to ) && filesize( $from ) === filesize( $to );
		}
		if ( ! @mkdir( $to, fileperms( $from ) & 0777 ) ) {
			return false;
		}
		foreach ( self::names( $from ) as $name ) {
			if ( ! self::contains( $from, "{$from}/{$name}" ) || ! self::copy( "{$from}/{$name}", "{$to}/{$name}" ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Deletes a file or directory. Symbolic links are removed, never followed.
	 *
	 * @param string $path      Path to delete.
	 * @param string $directory Directory it must be inside.
	 * @return bool Whether nothing is left.
	 */
	public static function remove( string $path, string $directory ): bool {
		clearstatcache();
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		$is_child = dirname( wp_normalize_path( $path ) ) === untrailingslashit( wp_normalize_path( $directory ) ) && '..' !== basename( $path );
		if ( is_link( $path ) ) {
			return $is_child && ( @unlink( $path ) || @rmdir( $path ) );
		}
		if ( ! self::contains( $directory, $path ) ) {
			// A junction on Windows is a link that is_link() may not report. rmdir() removes it and leaves its target.
			return $is_child && 'Windows' === PHP_OS_FAMILY && @rmdir( $path );
		}
		if ( ! is_dir( $path ) ) {
			return @unlink( $path ) || ( @chmod( $path, 0644 ) && @unlink( $path ) );
		}
		$done = true;
		foreach ( self::names( $path ) as $name ) {
			$done = self::remove( "{$path}/{$name}", $path ) && $done;
		}
		return $done && @rmdir( $path );
	}

	/**
	 * Renames files a web server could run, or that could change its rules, so nothing in the bin can execute.
	 *
	 * @param string $path  File or directory in the bin.
	 * @param string $token Token of the item.
	 * @return void
	 */
	public static function disarm( string $path, string $token ): void {
		self::each_file(
			$path,
			static function ( string $file ) use ( $token ): void {
				if ( preg_match( self::RUNNABLE, basename( $file ) ) ) {
					@rename( $file, "{$file}.{$token}" );
				}
			}
		);
	}

	/**
	 * Undoes disarm(). Safe to run again after an interruption.
	 *
	 * @param string $path  File or directory in the bin.
	 * @param string $token Token of the item.
	 * @return bool Whether every file has its own name again.
	 */
	public static function rearm( string $path, string $token ): bool {
		$done = true;
		self::each_file(
			$path,
			static function ( string $file ) use ( $token, &$done ): void {
				if ( str_ends_with( $file, ".{$token}" ) ) {
					$done = @rename( $file, substr( $file, 0, -strlen( ".{$token}" ) ) ) && $done;
				}
			}
		);
		return $done;
	}

	/**
	 * Calls a function for each file in a directory without following links.
	 *
	 * @param string   $path     Directory. A single file is left alone, because its name in the bin has no extension.
	 * @param callable $callback Receives the full path.
	 * @return void
	 */
	private static function each_file( string $path, callable $callback ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			return;
		}
		foreach ( self::names( $path ) as $name ) {
			$child = "{$path}/{$name}";
			if ( ! self::contains( $path, $child ) ) {
				continue;
			}
			is_dir( $child ) ? self::each_file( $child, $callback ) : $callback( $child );
		}
	}
}
