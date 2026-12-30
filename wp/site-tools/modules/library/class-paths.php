<?php
/**
 * Names and paths inside an item.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped where they are shown.

/**
 * Paths are only labels in the database. Files on disk have random names, so nothing here ever becomes a real path.
 * They are still checked, because they come back in downloads and in exported ZIP files.
 */
final class Paths {

	/** Most characters in a whole path. */
	public const MAX = 400;

	/** Most characters in one name. */
	private const MAX_NAME = 200;

	/** Most folders inside each other. */
	private const MAX_DEPTH = 20;

	/**
	 * Checks a path and brings it into one form.
	 *
	 * @param string $path Path from a browser or a ZIP file.
	 * @return string Relative path with forward slashes.
	 * @throws Problem When it is not acceptable.
	 */
	public static function clean( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		if ( class_exists( '\Normalizer' ) && preg_match( '//u', $path ) ) {
			$path = (string) \Normalizer::normalize( $path );
		}
		// Besides control characters, this refuses characters that make a name read backwards on screen.
		if ( '' === $path || ! preg_match( '//u', $path ) || preg_match( '/[\x00-\x1f\x7f\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $path ) ) {
			throw self::refused( $path );
		}
		$parts = array_map( 'trim', explode( '/', $path ) );
		if ( preg_match( '/^[a-z]:$/i', $parts[0] ) || count( $parts ) > self::MAX_DEPTH ) {
			throw self::refused( $path );
		}
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part || mb_strlen( $part ) > self::MAX_NAME ) {
				throw self::refused( $path );
			}
		}
		$path = implode( '/', $parts );
		if ( mb_strlen( $path ) > self::MAX ) {
			throw self::refused( $path );
		}
		return $path;
	}

	/**
	 * Checks a folder. An empty one means the top of the item.
	 *
	 * @param string $folder Folder.
	 * @return string
	 */
	public static function folder( string $folder ): string {
		$folder = trim( str_replace( '\\', '/', $folder ), "/ \t" );
		return '' === $folder ? '' : self::clean( $folder );
	}

	/**
	 * Puts a path in a folder.
	 *
	 * @param string $folder Folder, or an empty string for the top.
	 * @param string $path   Path.
	 * @return string
	 */
	public static function join( string $folder, string $path ): string {
		return self::clean( '' === $folder ? $path : "{$folder}/{$path}" );
	}

	/**
	 * Form in which two paths are compared. Upper and lower case count as the same, as on Windows and macOS.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function fold( string $path ): string {
		return mb_strtolower( $path, 'UTF-8' );
	}

	/**
	 * Key that makes a path unique in its item.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function key( string $path ): string {
		return hash( 'sha256', self::fold( $path ) );
	}

	/**
	 * Whether a path is a certain file or lies in a certain folder.
	 *
	 * A file and a folder can have the same name, so a folder is written with a slash at the end.
	 *
	 * @param string $path  Path to test.
	 * @param string $where File, or folder with a slash at the end.
	 * @return bool
	 */
	public static function matches( string $path, string $where ): bool {
		$path  = self::fold( $path );
		$where = self::fold( $where );
		return str_ends_with( $where, '/' ) ? str_starts_with( $path, $where ) : $path === $where;
	}

	/**
	 * Lowercase extension without the dot.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function extension( string $path ): string {
		$name = self::name( $path );
		$dot  = strrpos( $name, '.' );
		return false === $dot ? '' : strtolower( substr( $name, $dot + 1 ) );
	}

	/**
	 * Last part of a path. basename() depends on the language of the server.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function name( string $path ): string {
		$slash = strrpos( $path, '/' );
		return false === $slash ? $path : substr( $path, $slash + 1 );
	}

	/**
	 * Folder of a path.
	 *
	 * @param string $path Path.
	 * @return string Empty for the top.
	 */
	public static function parent( string $path ): string {
		return (string) substr( $path, 0, (int) strrpos( $path, '/' ) );
	}

	/**
	 * The same path with a number, for a name that is taken.
	 *
	 * @param string $path   Path.
	 * @param int    $number Number.
	 * @return string
	 */
	public static function numbered( string $path, int $number ): string {
		$name = self::name( $path );
		$dot  = strrpos( $name, '.' );
		$stem = $dot ? substr( $name, 0, $dot ) : $name;
		$end  = $dot ? substr( $name, $dot ) : '';
		$head = self::parent( $path );
		return ( '' === $head ? '' : "{$head}/" ) . "{$stem} ({$number}){$end}";
	}

	/**
	 * Content-Disposition header for a download.
	 *
	 * @param string $kind Either inline or attachment.
	 * @param string $name File name.
	 * @return string
	 */
	public static function disposition( string $kind, string $name ): string {
		$plain = trim( (string) preg_replace( '/[^\x20-\x7e]|["\\\\%;\/]/', '_', remove_accents( $name ) ) );
		return "{$kind}; filename=\"" . ( '' === $plain ? 'file' : $plain ) . "\"; filename*=UTF-8''" . rawurlencode( $name );
	}

	/**
	 * The failure for a path that is not accepted.
	 *
	 * @param string $path Path.
	 * @return Problem
	 */
	private static function refused( string $path ): Problem {
		$name = mb_substr( (string) preg_replace( '/[^\P{C}]/u', '?', wp_check_invalid_utf8( $path, true ) ), 0, 100 );
		/* translators: %s: file name. */
		return new Problem( sprintf( __( 'This name cannot be used: “%s”. It is empty or too long, has hidden characters, or points outside the item. Rename it, then try again.', 'liteforge-site-tools' ), $name ), 'lfst_library_name', 400 );
	}
}
