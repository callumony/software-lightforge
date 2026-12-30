<?php
/**
 * Font file check.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the start of a file to find out whether it really is a font. WordPress only compares the name of the file with
 * a guess about its content, and that guess is often "unknown".
 */
final class Font_File {

	public const EXTENSIONS = array( 'woff2', 'woff', 'ttf', 'otf' );

	/** Larger files are complete font collections, not fonts for a website. */
	private const MAX_BYTES = 10 * MB_IN_BYTES;

	/**
	 * Checks a file.
	 *
	 * @param string $path File on this server.
	 * @param string $name Name the person gave it.
	 * @return string Problem as a sentence, or empty when the file is a font.
	 */
	public static function problem( string $path, string $name ): string {
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, self::EXTENSIONS, true ) ) {
			return __( 'Choose a font file that ends in .woff2, .woff, .ttf or .otf.', 'liteforge-site-tools' );
		}
		$size = (int) filesize( $path );
		if ( $size > self::MAX_BYTES ) {
			return __( 'This file is larger than 10 MB. Visitors would wait too long. Use a WOFF2 version of the font.', 'liteforge-site-tools' );
		}
		$head  = (string) file_get_contents( $path, false, null, 0, 16384 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- An uploaded file on this server, not an address.
		$kind  = substr( $head, 0, 4 );
		$valid = false;
		if ( 'wOF2' === $kind || 'wOFF' === $kind ) {
			$valid = ( 'wOF2' === $kind ? 'woff2' : 'woff' ) === $extension && self::is_web_font( $head, $size );
		} elseif ( in_array( $kind, array( "\x00\x01\x00\x00", 'true', 'OTTO' ), true ) ) {
			$valid = in_array( $extension, array( 'ttf', 'otf' ), true ) && self::is_desktop_font( $head, $size );
		}
		return $valid ? '' : __( 'This is not a font file, or it is damaged. Download the font again and choose the file that ends in .woff2, .woff, .ttf or .otf.', 'liteforge-site-tools' );
	}

	/**
	 * Checks the header of a WOFF or WOFF2 file.
	 *
	 * @param string $head Start of the file.
	 * @param int    $size File size.
	 * @return bool
	 */
	private static function is_web_font( string $head, int $size ): bool {
		if ( strlen( $head ) < 44 ) {
			return false;
		}
		$header = unpack( 'Nkind/Nflavor/Nlength/ntables/nreserved', $head );
		return $header && $header['length'] === $size && $header['tables'] > 0 && 0 === $header['reserved'];
	}

	/**
	 * Checks the table directory of a TrueType or OpenType file.
	 *
	 * @param string $head Start of the file.
	 * @param int    $size File size.
	 * @return bool
	 */
	private static function is_desktop_font( string $head, int $size ): bool {
		$count = strlen( $head ) > 12 ? (int) unpack( 'n', $head, 4 )[1] : 0;
		if ( $count < 1 || strlen( $head ) < 12 + 16 * $count ) {
			return false;
		}
		$tables = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$table = unpack( 'a4tag/Nsum/Noffset/Nlength', $head, 12 + 16 * $i );
			if ( ! $table || $table['offset'] + $table['length'] > $size ) {
				return false;
			}
			$tables[] = $table['tag'];
		}
		return ! array_diff( array( 'cmap', 'head', 'hhea', 'hmtx', 'maxp' ), $tables );
	}
}
