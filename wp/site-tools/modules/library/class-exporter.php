<?php
/**
 * Export of an item.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput -- Streams binary data; failures are handled from return values.

/**
 * Writes a ZIP straight to the browser, so an export needs no space on the server and no PHP extension.
 *
 * The files are stored without compression, because their sizes and checksums are then known before the first byte is
 * sent. Parts larger than 4 GB use the ZIP64 fields that every current system reads.
 */
final class Exporter {

	/** Largest number that fits in the classic fields. */
	private const LIMIT = 0xffffffff;

	/**
	 * Prepares an export.
	 *
	 * @param int $item Item identifier.
	 * @return array{entries: array<int, array<string, mixed>>, length: int, missing: int}
	 */
	public static function plan( int $item ): array {
		$entries = array();
		$missing = array();
		foreach ( Files::all( $item ) as $file ) {
			$source = Storage::path( $file->stored );
			if ( is_file( $source ) && filesize( $source ) === $file->bytes ) {
				$entries[] = array(
					'path'   => $file->path,
					'size'   => $file->bytes,
					'crc'    => (int) hexdec( $file->crc ),
					'time'   => $file->created,
					'source' => $source,
				);
			} else {
				$missing[] = $file->path;
			}
		}
		if ( $missing ) {
			$text      = __( 'These files belong to this item, but they are missing or damaged on the server:', 'liteforge-site-tools' ) . "\r\n\r\n" . implode( "\r\n", $missing ) . "\r\n";
			$entries[] = array(
				'path' => 'missing-files-' . bin2hex( random_bytes( 3 ) ) . '.txt',
				'size' => strlen( $text ),
				'crc'  => (int) hexdec( hash( 'crc32b', $text ) ),
				'time' => time(),
				'text' => $text,
			);
		}
		$offset = 0;
		$length = 0;
		foreach ( $entries as &$entry ) {
			$entry['offset'] = $offset;
			$offset         += strlen( self::header( $entry ) ) + $entry['size'];
			$length         += strlen( self::record( $entry ) );
		}
		unset( $entry );
		return array(
			'entries' => $entries,
			'length'  => $offset + $length + strlen( self::ending( count( $entries ), $offset, $length ) ),
			'missing' => count( $missing ),
		);
	}

	/**
	 * Sends the ZIP.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries from plan().
	 * @return void
	 */
	public static function send( array $entries ): void {
		$offset = 0;
		foreach ( $entries as $entry ) {
			$header = self::header( $entry );
			echo $header;
			if ( isset( $entry['text'] ) ) {
				echo $entry['text'];
			} elseif ( ! Delivery::copy( $entry['source'], 0, $entry['size'] ) ) {
				// The announced length is not reached, so the browser reports a failed download.
				return;
			}
			$offset += strlen( $header ) + $entry['size'];
		}
		$length = 0;
		foreach ( $entries as $entry ) {
			$record  = self::record( $entry );
			$length += strlen( $record );
			echo $record;
		}
		echo self::ending( count( $entries ), $offset, $length );
	}

	/**
	 * Date and time in the form ZIP uses.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function time( int $time ): string {
		list( $year, $month, $day, $hour, $minute, $second ) = array_map( 'intval', explode( ' ', wp_date( 'Y n j G i s', $time ) ) );
		return pack( 'vv', ( $hour << 11 ) | ( $minute << 5 ) | ( $second >> 1 ), ( max( 0, $year - 1980 ) << 9 ) | ( $month << 5 ) | $day );
	}

	/**
	 * Header in front of a file.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string
	 */
	private static function header( array $entry ): string {
		$big   = $entry['size'] >= self::LIMIT;
		$extra = $big ? pack( 'vvPP', 1, 16, $entry['size'], $entry['size'] ) : '';
		$size  = $big ? self::LIMIT : $entry['size'];
		// Flag 0x0800: the name is UTF-8.
		return pack( 'Vvvv', 0x04034b50, $big ? 45 : 20, 0x0800, 0 ) . self::time( $entry['time'] ) . pack( 'VVVvv', $entry['crc'], $size, $size, strlen( $entry['path'] ), strlen( $extra ) ) . $entry['path'] . $extra;
	}

	/**
	 * Record of a file in the list at the end.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string
	 */
	private static function record( array $entry ): string {
		$big    = $entry['size'] >= self::LIMIT;
		$far    = $entry['offset'] >= self::LIMIT;
		$fields = ( $big ? pack( 'PP', $entry['size'], $entry['size'] ) : '' ) . ( $far ? pack( 'P', $entry['offset'] ) : '' );
		$extra  = '' === $fields ? '' : pack( 'vv', 1, strlen( $fields ) ) . $fields;
		$size   = $big ? self::LIMIT : $entry['size'];
		// Made on Unix, as an ordinary file that its owner may change and others may read.
		return pack( 'Vvvvv', 0x02014b50, 0x0300 | 45, $big || $far ? 45 : 20, 0x0800, 0 ) . self::time( $entry['time'] ) . pack( 'VVVvvvvvVV', $entry['crc'], $size, $size, strlen( $entry['path'] ), strlen( $extra ), 0, 0, 0, 0100644 << 16, $far ? self::LIMIT : $entry['offset'] ) . $entry['path'] . $extra;
	}

	/**
	 * End of the ZIP.
	 *
	 * @param int $count  Number of files.
	 * @param int $offset Position of the list.
	 * @param int $length Length of the list.
	 * @return string
	 */
	private static function ending( int $count, int $offset, int $length ): string {
		$large = '';
		if ( $offset >= self::LIMIT || $length >= self::LIMIT ) {
			$large = pack( 'VPvvVVPPPP', 0x06064b50, 44, 0x0300 | 45, 45, 0, 0, $count, $count, $length, $offset ) . pack( 'VVPV', 0x07064b50, 0, $offset + $length, 1 );
		}
		return $large . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, min( $length, self::LIMIT ), min( $offset, self::LIMIT ), 0 );
	}
}
