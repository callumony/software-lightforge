<?php
/**
 * Backups that somebody uploads.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Receives files in small chunks, because hosts limit the size of an upload, and treats them as hostile until every
 * check has passed. Nothing from them is used before that.
 */
final class Importer {

	/** Largest description accepted. */
	private const MAX_MANIFEST = 16 * MB_IN_BYTES;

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
	 * Folder of an upload.
	 *
	 * @param string $token Token from begin().
	 * @return string
	 * @throws Problem When there is no such upload.
	 */
	private static function folder( string $token ): string {
		$folder = Storage::root() . '/upload-' . $token;
		if ( ! preg_match( '/^[0-9a-f]{32}$/D', $token ) || ! is_file( "{$folder}/upload.json" ) ) {
			throw new Problem( __( 'This upload has expired. Start it again.', 'liteforge-site-tools' ), 'lfst_backup_upload', 404 );
		}
		return $folder;
	}

	/**
	 * Prepares an upload.
	 *
	 * @param int[] $sizes Sizes of the files.
	 * @return array{upload: string, chunk: int}
	 */
	public static function begin( array $sizes ): array {
		Archive::check();
		// The same files are unpacked once more while they are checked.
		Storage::need( Storage::root(), 2 * (int) array_sum( $sizes ) );
		$token  = bin2hex( random_bytes( 16 ) );
		$folder = Storage::root() . '/upload-' . $token;
		Files::make( $folder );
		Storage::write_json( "{$folder}/upload.json", array( 'sizes' => array_values( $sizes ) ) );
		return array(
			'upload' => $token,
			'chunk'  => self::chunk_size(),
		);
	}

	/**
	 * Adds a chunk to a file.
	 *
	 * @param string $token  Token from begin().
	 * @param int    $file   Number of the file, starting at 0.
	 * @param int    $offset Position of the chunk.
	 * @param string $data   Chunk.
	 * @return int Bytes received so far.
	 * @throws Problem When the chunk does not fit.
	 */
	public static function receive( string $token, int $file, int $offset, string $data ): int {
		$folder = self::folder( $token );
		$sizes  = Storage::read_json( "{$folder}/upload.json" )['sizes'];
		$path   = "{$folder}/{$file}.part";
		clearstatcache( true, $path );
		$have = is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( ! isset( $sizes[ $file ] ) || '' === $data || $offset > $have || $offset + strlen( $data ) > $sizes[ $file ] ) {
			throw new Problem( __( 'Part of the upload is missing. Start it again.', 'liteforge-site-tools' ), 'lfst_backup_upload', 400 );
		}
		return Lines::write( $path, $offset, $data );
	}

	/**
	 * Plans the check of an upload.
	 *
	 * @param string $token Token from begin().
	 * @return array<string, mixed> State for tick().
	 * @throws Problem When files are not complete.
	 */
	public static function start( string $token ): array {
		$folder = self::folder( $token );
		$sizes  = Storage::read_json( "{$folder}/upload.json" )['sizes'];
		foreach ( $sizes as $i => $size ) {
			if ( ! is_file( "{$folder}/{$i}.part" ) || filesize( "{$folder}/{$i}.part" ) !== $size ) {
				throw new Problem( __( 'Part of the upload is missing. Start it again.', 'liteforge-site-tools' ), 'lfst_backup_upload', 400 );
			}
		}
		return array(
			'upload' => $token,
			'count'  => count( $sizes ),
			'hashes' => array(),
			'id'     => '',
			'verify' => null,
		);
	}

	/**
	 * Continues the check.
	 *
	 * @param array<string, mixed> $state    State, updated in place.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @return bool Whether the backup is ready to restore.
	 */
	public static function tick( array &$state, Clock $clock, string $password ): bool {
		if ( '' === $state['id'] ) {
			$folder = self::folder( $state['upload'] );
			$number = count( $state['hashes'] );
			if ( $number < $state['count'] ) {
				Archive::inspect( "{$folder}/{$number}.part" );
				$state['hashes'][] = (string) hash_file( 'sha256', "{$folder}/{$number}.part" );
				return false;
			}
			$state['id']     = self::arrange( $state, $folder );
			$state['verify'] = Verifier::start( $state['id'] );
			return false;
		}
		$record = Records::get( $state['id'] );
		if ( ! Verifier::tick( $state['verify'], $record, $clock, $password ) ) {
			return false;
		}
		$record['status']   = 'verified';
		$record['verified'] = time();
		Records::save( $record );
		Archive::release();
		Files::remove( Records::folder( $state['id'] ) . '/work' );
		Files::remove( Storage::root() . '/upload-' . $state['upload'] );
		return true;
	}

	/**
	 * Finds out which file is which and stores them as a backup that is not verified yet.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param string               $folder Folder of the upload.
	 * @return string Identifier of the new record.
	 * @throws Problem When files are missing or do not belong together.
	 */
	private static function arrange( array $state, string $folder ): string {
		$last     = null;
		$manifest = array();
		for ( $i = 0; $i < $state['count']; $i++ ) {
			$file = "{$folder}/{$i}.part";
			$stat = Archive::open( $file )->statName( Manifest::ENTRY );
			if ( ! $stat ) {
				continue;
			}
			if ( null !== $last ) {
				throw new Problem( __( 'These files belong to more than one backup. Upload one backup at a time.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
			}
			$last = $i;
			$json = '';
			if ( $stat['size'] > self::MAX_MANIFEST ) {
				throw new Problem( __( 'The description inside this backup is damaged, so it was refused.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
			}
			Archive::read(
				$file,
				Manifest::ENTRY,
				$stat['size'],
				'',
				'',
				static function ( string $data ) use ( &$json ): void {
					$json .= $data;
				}
			);
			$manifest = Manifest::parse( $json );
		}
		if ( null === $last ) {
			throw new Problem( __( 'The last file of the backup is missing, or this is not a backup made by this feature. Choose all files of the backup together.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
		}
		$order = array();
		foreach ( $manifest['volumes'] as $number => $volume ) {
			$found = array_search( $volume['hash'], $state['hashes'], true );
			if ( false === $found ) {
				/* translators: 1: number of the missing file, 2: number of files. */
				throw new Problem( sprintf( __( 'File %1$d of %2$d is missing or damaged. Choose all files of the backup together.', 'liteforge-site-tools' ), $number + 1, count( $manifest['volumes'] ) + 1 ), 'lfst_backup_refused', 400 );
			}
			$order[] = $found;
		}
		$order[] = $last;
		if ( count( $order ) !== $state['count'] || count( array_unique( $order ) ) !== $state['count'] ) {
			throw new Problem( __( 'One of these files does not belong to the backup. Choose only the files of one backup.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
		}
		Archive::release();
		$id = Records::make_id();
		Files::make( Records::folder( $id ) . '/work' );
		$volumes = array();
		foreach ( $order as $number => $i ) {
			$name = "backup-{$id}-" . ( $number + 1 ) . '.zip';
			Files::move( "{$folder}/{$i}.part", Records::folder( $id ) . '/' . $name );
			$volumes[] = array(
				'file' => $name,
				'size' => (int) filesize( Records::folder( $id ) . '/' . $name ),
				'hash' => $state['hashes'][ $i ],
			);
		}
		Records::save(
			array(
				'id'        => $id,
				'kind'      => 'uploaded',
				'status'    => 'unverified',
				'created'   => min( time(), $manifest['created'] ),
				'parts'     => $manifest['parts'],
				'encrypted' => $manifest['encrypted'],
				'volumes'   => $volumes,
				'manifest'  => $manifest,
				'offsite'   => array(),
			)
		);
		return $id;
	}

	/**
	 * Deletes a refused or cancelled upload.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	public static function abandon( array $state ): void {
		Archive::release();
		Files::remove( Storage::root() . '/upload-' . $state['upload'] );
		if ( '' !== $state['id'] ) {
			Records::delete( $state['id'] );
		}
	}
}
