<?php
/**
 * Uploads.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Receives files in small chunks, because hosts limit the size of an upload.
 */
final class Uploads {

	/** Most files announced at once. The browser sends larger folders in several rounds. */
	public const BATCH = 200;

	/**
	 * Bytes the browser may send at once.
	 *
	 * @return int
	 */
	public static function chunk_size(): int {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		return (int) max( 128 * KB_IN_BYTES, min( 4 * MB_IN_BYTES, $limit > 0 ? $limit * 0.8 : 4 * MB_IN_BYTES ) );
	}

	/**
	 * Largest file.
	 *
	 * @return int
	 */
	public static function max_bytes(): int {
		return Library::settings()['maxFileMb'] * MB_IN_BYTES;
	}

	/**
	 * Checks what will be sent, before any of it is sent.
	 *
	 * @param int                                        $item     Item identifier.
	 * @param string                                     $folder   Folder to put the files in, or an empty string.
	 * @param array<int, array{path: string, size: int}> $files    Files.
	 * @param string                                     $conflict What to do with a name that is taken: keep, skip or replace.
	 * @return array{upload: string, chunk: int, skip: int[]} Skip has the positions of files that need not be sent.
	 * @throws Problem When something does not fit.
	 */
	public static function begin( int $item, string $folder, array $files, string $conflict ): array {
		Items::get( $item );
		$folder = Paths::folder( $folder );
		$plan   = array();
		$skip   = array();
		$total  = 0;
		foreach ( $files as $number => $file ) {
			$path = Paths::join( $folder, $file['path'] );
			if ( $file['size'] > self::max_bytes() ) {
				/* translators: 1: file name, 2: size limit. */
				throw new Problem( sprintf( __( '“%1$s” is larger than %2$s. Raise the limit in the settings of this feature, or make the file smaller.', 'liteforge-site-tools' ), $path, size_format( self::max_bytes() ) ), 'lfst_library_size', 400 );
			}
			if ( 'skip' === $conflict && Files::at( $item, $path ) ) {
				$skip[] = $number;
				continue;
			}
			$plan[ $number ] = array(
				'path' => $path,
				'size' => $file['size'],
			);
			$total          += $file['size'];
		}
		Files::room( $item, count( $plan ) );
		Storage::need( $total );
		$token = Storage::begin(
			array(
				'kind'    => 'upload',
				'item'    => $item,
				'replace' => 'replace' === $conflict,
				'files'   => $plan,
			)
		);
		return array(
			'upload' => $token,
			'chunk'  => self::chunk_size(),
			'skip'   => $skip,
		);
	}

	/**
	 * Adds a chunk to a file. The last one completes it.
	 *
	 * @param string $token  Token from begin().
	 * @param int    $number Position of the file in the list given to begin().
	 * @param int    $offset Position of the chunk in the file.
	 * @param string $data   Chunk. Empty only for an empty file.
	 * @return array{received: int, file: int} File is its identifier once it is complete, and 0 before that.
	 * @throws Problem When the chunk does not fit.
	 */
	public static function receive( string $token, int $number, int $offset, string $data ): array {
		list( $folder, $plan ) = Storage::resume( $token, 'upload' );
		$file                  = $plan['files'][ $number ] ?? null;
		$part                  = "{$folder}/{$number}.part";
		$lost                  = new Problem( __( 'Part of the upload is missing. Start it again.', 'liteforge-site-tools' ), 'lfst_library_upload', 400 );
		if ( ! $file ) {
			throw $lost;
		}
		// The answer to the last chunk can get lost. The browser then sends it again.
		if ( is_file( "{$folder}/{$number}.done" ) ) {
			return array(
				'received' => $file['size'],
				'file'     => (int) file_get_contents( "{$folder}/{$number}.done" ),
			);
		}
		clearstatcache( true, $part );
		$have = is_file( $part ) ? (int) filesize( $part ) : 0;
		$end  = $offset + strlen( $data );
		if ( $offset > $have || $end > $file['size'] || ( '' === $data && 0 !== $file['size'] ) || strlen( $data ) > 5 * MB_IN_BYTES ) {
			throw $lost;
		}
		$handle = @fopen( $part, 'cb' );
		$ok     = $handle && ftruncate( $handle, $offset ) && 0 === fseek( $handle, $offset ) && fwrite( $handle, $data ) === strlen( $data );
		if ( $handle ) {
			$ok = fclose( $handle ) && $ok;
		}
		if ( ! $ok ) {
			Storage::fail();
		}
		return array(
			'received' => $end,
			'file'     => $end === $file['size'] ? self::complete( $folder, $number, $plan, $file ) : 0,
		);
	}

	/**
	 * Moves a complete file into its item.
	 *
	 * @param string                         $folder Work folder.
	 * @param int                            $number Position of the file.
	 * @param array<string, mixed>           $plan   Plan of the upload.
	 * @param array{path: string, size: int} $file   Path and size.
	 * @return int File identifier.
	 * @throws Problem When it cannot be stored.
	 */
	private static function complete( string $folder, int $number, array $plan, array $file ): int {
		$ready = "{$folder}/{$number}.ready";
		// Only one request can win this move, so a chunk that was sent twice cannot store the file twice.
		if ( ! @rename( "{$folder}/{$number}.part", $ready ) ) {
			throw new Problem( __( 'This file is already being stored. Wait a moment.', 'liteforge-site-tools' ), 'lfst_library_busy' );
		}
		clearstatcache( true, $ready );
		$item = Items::get( $plan['item'] );
		if ( $plan['replace'] && Files::at( $plan['item'], $file['path'] ) ) {
			Bin::path( $item, $file['path'] );
		}
		$id = Files::add( $plan['item'], $file['path'], $ready, (string) hash_file( 'crc32b', $ready ) );
		Storage::write( "{$folder}/{$number}.done", (string) $id );
		return $id;
	}
}
