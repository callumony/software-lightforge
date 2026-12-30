<?php
/**
 * Lists that are too long to keep in memory.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Files with one JSON value per line. Positions are byte offsets, so an interrupted writer or reader can continue.
 */
final class Lines {

	/** Longest accepted line. */
	private const MAX = 65536;

	/**
	 * Encodes one value.
	 *
	 * @param mixed $value Value.
	 * @return string Line with its line break, or an empty string when the value holds text that is not UTF-8.
	 */
	public static function encode( $value ): string {
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $json ) && preg_match( '//u', $json ) ? $json . "\n" : '';
	}

	/**
	 * Writes text at a position and drops whatever an interrupted request left after it.
	 *
	 * @param string $file   File.
	 * @param int    $offset Position known to be good.
	 * @param string $text   Encoded lines.
	 * @return int Position after the text.
	 * @throws Problem When the disk is full or not writable.
	 */
	public static function write( string $file, int $offset, string $text ): int {
		$handle = @fopen( $file, 'cb' );
		$ok     = $handle && ftruncate( $handle, $offset ) && 0 === fseek( $handle, $offset ) && fwrite( $handle, $text ) === strlen( $text ) && fflush( $handle );
		if ( $handle ) {
			fclose( $handle );
		}
		if ( ! $ok ) {
			throw new Problem( __( 'The backup could not be written. The disk is probably full. Free some space, then try again.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
		return $offset + strlen( $text );
	}

	/**
	 * Reads values from a position.
	 *
	 * @param string $file   File.
	 * @param int    $offset Position to start from.
	 * @return \Generator<int, mixed> Position after each line, and its value.
	 * @throws Problem When the list cannot be read.
	 */
	public static function read( string $file, int $offset = 0 ): \Generator {
		$handle = @fopen( $file, 'rb' );
		if ( ! $handle || 0 !== fseek( $handle, $offset ) ) {
			throw new Problem( __( 'A file that this backup needs is missing.', 'liteforge-site-tools' ), 'lfst_backup_missing' );
		}
		try {
			while ( true ) {
				$line = fgets( $handle, self::MAX );
				if ( false === $line ) {
					return;
				}
				$offset += strlen( $line );
				$value   = str_ends_with( $line, "\n" ) ? json_decode( $line, true, 8 ) : null;
				if ( null === $value ) {
					throw new Problem( __( 'The list of files in this backup is damaged.', 'liteforge-site-tools' ), 'lfst_backup_damaged' );
				}
				yield $offset => $value;
			}
		} finally {
			fclose( $handle );
		}
	}
}
