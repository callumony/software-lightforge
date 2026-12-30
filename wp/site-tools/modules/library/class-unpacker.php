<?php
/**
 * Unpacking of ZIP files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.NamingConventions.ValidVariableName, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; ZipArchive names its properties; messages are escaped where they are shown.

/**
 * Takes the files out of a ZIP and into an item. Every entry is checked before the first one is unpacked.
 *
 * No entry is ever written under its own name: each becomes a file with a random name, like every other upload.
 */
final class Unpacker {

	/** Seconds of work for one request. */
	private const SECONDS = 5;

	/** Most times a file may grow when it is unpacked. Honest files rarely pass 100. */
	private const RATIO = 250;

	/** Files that systems add for themselves. */
	private const JUNK = '~(?:^|/)(?:__MACOSX/|\.DS_Store$|Thumbs\.db$|desktop\.ini$)~i';

	/**
	 * Whether this server can unpack ZIP files.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return class_exists( '\ZipArchive' );
	}

	/**
	 * Checks a ZIP that is in the library and plans the work.
	 *
	 * @param object $file   ZIP file.
	 * @param string $folder Folder to unpack into, or an empty string for the top of the item.
	 * @param bool   $strip  Whether to leave out a single folder that holds everything.
	 * @param bool   $remove Whether the ZIP itself is no longer needed afterwards.
	 * @return array{job: string, total: int}
	 */
	public static function begin( object $file, string $folder, bool $strip, bool $remove ): array {
		$folder  = Paths::folder( $folder );
		$zip     = self::open( $file );
		$entries = self::inspect( $zip, $strip );
		$zip->close();
		foreach ( $entries as &$entry ) {
			$entry['path'] = Paths::join( $folder, $entry['path'] );
		}
		unset( $entry );
		Files::room( $file->item_id, count( $entries ) );
		$sizes = array_column( $entries, 'size' );
		// The ZIP stays until everything is out of it.
		Storage::need( max( 0, array_sum( $sizes ) - ( $remove ? $file->bytes : 0 ) ), $remove ? $file->bytes : 0 );
		return array(
			'job'   => Storage::begin(
				array(
					'kind'    => 'unpack',
					'file'    => $file->id,
					'remove'  => $remove,
					'entries' => $entries,
				)
			),
			'total' => count( $entries ),
		);
	}

	/**
	 * Unpacks for a few seconds.
	 *
	 * @param string $token Token from begin().
	 * @return array{done: int, total: int, finished: bool}
	 * @throws Problem When the ZIP is damaged or cannot be unpacked.
	 */
	public static function step( string $token ): array {
		list( $folder, $plan ) = Storage::resume( $token, 'unpack' );
		$total                 = count( $plan['entries'] );
		$lock                  = @fopen( "{$folder}/lock", 'c' );
		if ( ! $lock ) {
			Storage::fail();
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			// An earlier request that the browser has given up on is still working.
			fclose( $lock );
			return array(
				'done'     => (int) @file_get_contents( "{$folder}/at" ),
				'total'    => $total,
				'finished' => false,
			);
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		$finished = false;
		try {
			$file = Files::get( $plan['file'] );
			$at   = (int) @file_get_contents( "{$folder}/at" );
			$end  = microtime( true ) + self::SECONDS;
			$zip  = self::open( $file );
			while ( $at < $total && microtime( true ) < $end ) {
				$entry = $plan['entries'][ $at ];
				$crc   = self::extract( $zip, $entry, "{$folder}/entry" );
				Files::add( $file->item_id, $entry['path'], "{$folder}/entry", $crc );
				++$at;
				Storage::write( "{$folder}/at", (string) $at );
			}
			$zip->close();
			$finished = $at >= $total;
			if ( $finished && $plan['remove'] ) {
				Files::erase( array( $file ) );
				Items::touch( $file->item_id );
			}
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
		if ( $finished ) {
			Storage::finish( $token );
		}
		return array(
			'done'     => $at,
			'total'    => $total,
			'finished' => $finished,
		);
	}

	/**
	 * Opens a ZIP.
	 *
	 * @param object $file File of the library.
	 * @return \ZipArchive
	 * @throws Problem When it cannot be read.
	 */
	private static function open( object $file ): \ZipArchive {
		if ( ! self::is_available() ) {
			throw new Problem( __( 'This server cannot unpack ZIP files. Ask your host to turn on the PHP extension “zip”, or upload the unpacked folder.', 'liteforge-site-tools' ), 'lfst_library_zip', 501 );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( Storage::path( $file->stored ), \ZipArchive::RDONLY ) ) {
			throw new Problem( __( 'This is not a ZIP file, or it is damaged. It was kept as it is.', 'liteforge-site-tools' ), 'lfst_library_zip', 400 );
		}
		return $zip;
	}

	/**
	 * Checks every entry of a ZIP.
	 *
	 * @param \ZipArchive $zip   Open ZIP.
	 * @param bool        $strip Whether to leave out a single folder that holds everything.
	 * @return array<int, array{index: int, path: string, size: int}>
	 * @throws Problem When the ZIP is refused.
	 */
	private static function inspect( \ZipArchive $zip, bool $strip ): array {
		// Folders are entries too, so this allows more entries than files.
		if ( $zip->numFiles > 4 * Files::MAX ) {
			/* translators: %d: largest number of files. */
			throw self::refused( sprintf( __( 'it holds more than %d files', 'liteforge-site-tools' ), Files::MAX ) );
		}
		$entries = array();
		$seen    = array();
		$total   = 0;
		$packed  = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			$name = $stat ? str_replace( '\\', '/', (string) $stat['name'] ) : '';
			try {
				$path = Paths::clean( rtrim( $name, '/' ) );
			} catch ( Problem $problem ) {
				/* translators: %s: name of an entry in a ZIP file. */
				throw self::refused( sprintf( __( 'the name “%s” is not safe', 'liteforge-site-tools' ), mb_substr( wp_check_invalid_utf8( $name, true ), 0, 100 ) ) );
			}
			$system     = 0;
			$attributes = 0;
			$zip->getExternalAttributesIndex( $i, $system, $attributes );
			$type = \ZipArchive::OPSYS_UNIX === $system || \ZipArchive::OPSYS_OS_X === $system ? ( $attributes >> 16 ) & 0170000 : 0;
			if ( ! in_array( $type, array( 0, 0100000, 0040000 ), true ) ) {
				/* translators: %s: name of an entry in a ZIP file. */
				throw self::refused( sprintf( __( '“%s” is a link or a special file', 'liteforge-site-tools' ), $path ) );
			}
			if ( str_ends_with( $name, '/' ) || preg_match( self::JUNK, $path ) ) {
				continue;
			}
			if ( isset( $seen[ $path ] ) ) {
				/* translators: %s: name of an entry in a ZIP file. */
				throw self::refused( sprintf( __( 'it holds “%s” twice', 'liteforge-site-tools' ), $path ) );
			}
			$seen[ $path ] = true;
			if ( 0 !== ( $stat['encryption_method'] ?? 0 ) ) {
				throw self::refused( __( 'it is protected with a password. Unpack it on your computer and upload the folder', 'liteforge-site-tools' ) );
			}
			$size    = (int) $stat['size'];
			$total  += $size;
			$packed += (int) $stat['comp_size'];
			if ( $size < 0 || $size > Uploads::max_bytes() ) {
				/* translators: 1: name of an entry in a ZIP file, 2: size limit. */
				throw self::refused( sprintf( __( '“%1$s” would be larger than %2$s, the limit in the settings of this feature', 'liteforge-site-tools' ), $path, size_format( Uploads::max_bytes() ) ) );
			}
			if ( $size > MB_IN_BYTES && $size > self::RATIO * max( 1, (int) $stat['comp_size'] ) ) {
				throw self::bomb();
			}
			$entries[] = array(
				'index' => $i,
				'path'  => $path,
				'size'  => $size,
			);
		}
		if ( $total > 10 * MB_IN_BYTES && $total > self::RATIO * max( 1, $packed ) ) {
			throw self::bomb();
		}
		if ( ! $entries ) {
			throw self::refused( __( 'it is empty', 'liteforge-site-tools' ) );
		}
		return $strip ? self::strip( $entries ) : $entries;
	}

	/**
	 * Leaves out a folder that holds everything.
	 *
	 * @param array<int, array{index: int, path: string, size: int}> $entries Entries.
	 * @return array<int, array{index: int, path: string, size: int}>
	 */
	private static function strip( array $entries ): array {
		$top = strstr( $entries[0]['path'], '/', true );
		foreach ( $entries as $entry ) {
			if ( false === $top || ! str_starts_with( $entry['path'], "{$top}/" ) ) {
				return $entries;
			}
		}
		return array_map(
			static function ( array $entry ) use ( $top ): array {
				$entry['path'] = substr( $entry['path'], strlen( $top ) + 1 );
				return $entry;
			},
			$entries
		);
	}

	/**
	 * Writes one entry to a file, and stops as soon as it is longer than announced.
	 *
	 * @param \ZipArchive                                $zip    Open ZIP.
	 * @param array{index: int, path: string, size: int} $entry  Entry.
	 * @param string                                     $target File to write.
	 * @return string CRC-32 of the contents.
	 * @throws Problem When it cannot be unpacked whole.
	 */
	private static function extract( \ZipArchive $zip, array $entry, string $target ): string {
		$stat = $zip->statIndex( $entry['index'] );
		// Older versions of PHP can only look entries up by name. Names are unique, which inspect() has made sure of.
		$by_index = PHP_VERSION_ID >= 80200;
		$from     = $stat ? ( $by_index ? @$zip->getStreamIndex( $entry['index'] ) : @$zip->getStream( $stat['name'] ) ) : false;
		$to   = @fopen( $target, 'wb' );
		$hash = hash_init( 'crc32b' );
		$read = 0;
		$full = false;
		while ( $from && $to && ! feof( $from ) ) {
			$data = @fread( $from, 65536 );
			if ( false === $data || ( '' === $data && ! feof( $from ) ) ) {
				break;
			}
			$read += strlen( $data );
			if ( $read > $entry['size'] ) {
				break;
			}
			hash_update( $hash, $data );
			if ( fwrite( $to, $data ) !== strlen( $data ) ) {
				$full = true;
				break;
			}
		}
		if ( $from ) {
			fclose( $from );
		}
		$full = ! $to || ! fclose( $to ) || $full;
		if ( $full ) {
			Storage::fail();
		}
		clearstatcache( true, $target );
		$crc = hash_final( $hash );
		if ( ! $from || $read !== $entry['size'] || hexdec( $crc ) !== ( $stat['crc'] & 0xffffffff ) ) {
			/* translators: %s: name of an entry in a ZIP file. */
			throw new Problem( sprintf( __( 'Unpacking stopped at “%s”, because the ZIP is damaged there or packed in a way this server does not know. The files before it are in the item, and the ZIP was kept.', 'liteforge-site-tools' ), $entry['path'] ), 'lfst_library_zip', 400 );
		}
		return $crc;
	}

	/**
	 * The failure for a ZIP that is not accepted.
	 *
	 * @param string $reason Part of a sentence.
	 * @return Problem
	 */
	private static function refused( string $reason ): Problem {
		/* translators: %s: reason, as part of the sentence. */
		return new Problem( sprintf( __( 'The ZIP was not unpacked: %s. It was kept as a file.', 'liteforge-site-tools' ), $reason ), 'lfst_library_refused', 400 );
	}

	/**
	 * The failure for a ZIP that would grow far too much.
	 *
	 * @return Problem
	 */
	private static function bomb(): Problem {
		return self::refused( __( 'its contents would become more than 250 times larger, which is a known way to fill up a server', 'liteforge-site-tools' ) );
	}
}
