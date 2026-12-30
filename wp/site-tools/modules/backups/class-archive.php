<?php
/**
 * ZIP files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.NamingConventions.ValidVariableName, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; ZipArchive names its properties; messages are escaped where they are shown.

/**
 * Writes and reads the volumes of a backup. Everything read from a volume is treated as untrusted.
 */
final class Archive {

	/** Largest piece of a file stored as one entry. */
	public const PIECE = 8 * MB_IN_BYTES;

	/** Largest entry accepted when reading. The writer stays far below it. */
	private const MAX_ENTRY = 256 * MB_IN_BYTES;

	/** File types that are compressed already. */
	private const COMPRESSED = '/\.(?:zip|gz|tgz|bz2|xz|zst|7z|rar|jpe?g|png|gif|webp|avif|heic|mp3|m4a|aac|ogg|oga|flac|mp4|m4v|mov|webm|mkv|avi|woff2?|pdf|docx|xlsx|pptx|jar|phar)$/i';

	/**
	 * Open volumes of this request.
	 *
	 * @var array<string, \ZipArchive>
	 */
	private static array $open = array();

	/**
	 * Stops with a clear message when PHP cannot make ZIP files.
	 *
	 * @param bool $encrypted Whether a password is used.
	 * @return void
	 * @throws Problem When something is missing.
	 */
	public static function check( bool $encrypted = false ): void {
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw new Problem( __( 'This server cannot make ZIP files. Ask your host to turn on the PHP extension “zip”, then try again.', 'liteforge-site-tools' ), 'lfst_backup_zip', 501 );
		}
		if ( $encrypted && ! self::can_encrypt() ) {
			throw new Problem( __( 'This server cannot protect ZIP files with a password. Ask your host for a newer PHP “zip” extension, or make the backup without a password.', 'liteforge-site-tools' ), 'lfst_backup_zip', 501 );
		}
	}

	/**
	 * Whether AES-256 encryption is available.
	 *
	 * @return bool
	 */
	public static function can_encrypt(): bool {
		return class_exists( '\ZipArchive' ) && defined( '\ZipArchive::EM_AES_256' ) && \ZipArchive::isEncryptionMethodSupported( \ZipArchive::EM_AES_256, true );
	}

	/**
	 * Adds entries to a volume in one go.
	 *
	 * @param string $file     Volume.
	 * @param int    $entries  Entries the volume is known to hold. Later ones were left by an interrupted request.
	 * @param array  $items    Entries: name, and either data or file.
	 * @param string $password Password, or an empty string.
	 * @return int Size of the volume.
	 * @throws Problem When it cannot be written.
	 */
	public static function add( string $file, int $entries, array $items, string $password ): int {
		self::release();
		$zip  = new \ZipArchive();
		$code = $zip->open( $file, 0 === $entries ? \ZipArchive::CREATE | \ZipArchive::OVERWRITE : 0 );
		if ( true !== $code || $zip->numFiles < $entries ) {
			throw new Problem( __( 'The backup file could not be opened again. The disk may be full.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
		for ( $i = $zip->numFiles - 1; $i >= $entries; $i-- ) {
			$zip->deleteIndex( $i );
		}
		$ok = true;
		foreach ( $items as $item ) {
			$ok = $ok && ( isset( $item['file'] ) ? $zip->addFile( $item['file'], $item['name'] ) : $zip->addFromString( $item['name'], $item['data'] ) );
			if ( $ok && preg_match( self::COMPRESSED, $item['type'] ?? $item['name'] ) ) {
				$zip->setCompressionName( $item['name'], \ZipArchive::CM_STORE );
			}
			if ( $ok && '' !== $password && empty( $item['open'] ) ) {
				$ok = $zip->setEncryptionName( $item['name'], \ZipArchive::EM_AES_256, $password );
			}
		}
		$ok = @$zip->close() && $ok;
		clearstatcache( true, $file );
		if ( ! $ok || ! is_file( $file ) ) {
			throw new Problem( __( 'The backup file could not be written. The disk is probably full. Free some space, then try again.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
		return (int) filesize( $file );
	}

	/**
	 * Opens a volume for reading and keeps it open for the rest of the request.
	 *
	 * @param string $file Volume.
	 * @return \ZipArchive
	 * @throws Problem When it is not a ZIP file.
	 */
	public static function open( string $file ): \ZipArchive {
		if ( ! isset( self::$open[ $file ] ) ) {
			self::release();
			$zip = new \ZipArchive();
			if ( ! is_file( $file ) || true !== $zip->open( $file, \ZipArchive::RDONLY ) ) {
				throw new Problem( __( 'A file of this backup is missing or is not a ZIP file.', 'liteforge-site-tools' ), 'lfst_backup_damaged' );
			}
			self::$open[ $file ] = $zip;
		}
		return self::$open[ $file ];
	}

	/**
	 * Closes every volume, so the files can be moved or deleted.
	 *
	 * @return void
	 */
	public static function release(): void {
		foreach ( self::$open as $zip ) {
			$zip->close();
		}
		self::$open = array();
	}

	/**
	 * Refuses a volume with anything a backup never contains: links, odd names, unknown methods or extreme sizes.
	 *
	 * @param string $file Volume.
	 * @return int Total size of its contents.
	 * @throws Problem When something is not accepted.
	 */
	public static function inspect( string $file ): int {
		$zip   = self::open( $file );
		$total = 0;
		$names = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			$name = $stat ? (string) $stat['name'] : '';
			$zip->getExternalAttributesIndex( $i, $system, $attributes );
			$type   = \ZipArchive::OPSYS_UNIX === $system ? ( $attributes >> 16 ) & 0170000 : 0;
			$is_bad = ! Files::is_relative( $name ) || isset( $names[ $name ] )
				|| ( 0 !== $type && 0100000 !== $type )
				|| ! in_array( $stat['comp_method'], array( \ZipArchive::CM_STORE, \ZipArchive::CM_DEFLATE ), true )
				|| ! in_array( $stat['encryption_method'] ?? 0, array( \ZipArchive::EM_NONE, \ZipArchive::EM_AES_256 ), true )
				|| $stat['size'] < 0 || $stat['size'] > self::MAX_ENTRY
				|| ( $stat['size'] > MB_IN_BYTES && $stat['size'] > 1100 * max( 1, $stat['comp_size'] ) );
			if ( $is_bad ) {
				/* translators: %s: name of an entry in a ZIP file. */
				throw new Problem( sprintf( __( 'This file was refused, because it holds something that a backup made here never contains: %s', 'liteforge-site-tools' ), mb_substr( wp_check_invalid_utf8( $name, true ), 0, 100 ) ), 'lfst_backup_refused' );
			}
			$names[ $name ] = true;
			$total         += $stat['size'];
		}
		return $total;
	}

	/**
	 * Reads one entry in small pieces and checks it.
	 *
	 * @param string        $file     Volume.
	 * @param string        $name     Entry.
	 * @param int           $size     Expected size.
	 * @param string        $hash     Expected SHA-256, or an empty string when it is not known.
	 * @param string        $password Password, or an empty string.
	 * @param callable|null $write    Receives each piece.
	 * @return void
	 * @throws Problem When the entry is missing, damaged or longer than expected.
	 */
	public static function read( string $file, string $name, int $size, string $hash, string $password, ?callable $write = null ): void {
		$zip  = self::open( $file );
		$stat = $zip->statName( $name );
		if ( ! $stat || $stat['size'] !== $size || $size > self::MAX_ENTRY ) {
			throw self::damaged( $name );
		}
		$is_locked = \ZipArchive::EM_NONE !== ( $stat['encryption_method'] ?? 0 );
		if ( $is_locked ) {
			$zip->setPassword( $password );
		}
		$stream = $is_locked && '' === $password ? false : @$zip->getStream( $name );
		if ( ! $stream ) {
			throw $is_locked ? self::wrong_password() : self::damaged( $name );
		}
		$context = hash_init( 'sha256' );
		$read    = 0;
		while ( ! feof( $stream ) ) {
			$data = @fread( $stream, 65536 );
			if ( false === $data || ( '' === $data && ! feof( $stream ) ) ) {
				break;
			}
			$read += strlen( $data );
			if ( $read > $size ) {
				break;
			}
			hash_update( $context, $data );
			if ( $write ) {
				$write( $data );
			}
		}
		fclose( $stream );
		if ( $read !== $size || ( '' !== $hash && ! hash_equals( $hash, hash_final( $context ) ) ) ) {
			throw self::damaged( $name );
		}
	}

	/**
	 * Copies one entry to a file.
	 *
	 * @param string $file     Volume.
	 * @param string $name     Entry.
	 * @param int    $size     Expected size.
	 * @param string $hash     Expected SHA-256, or an empty string.
	 * @param string $password Password, or an empty string.
	 * @param string $target   File to write.
	 * @param int    $offset   Position in that file. Anything after it is dropped first.
	 * @return void
	 * @throws Problem When it cannot be copied whole.
	 */
	public static function extract( string $file, string $name, int $size, string $hash, string $password, string $target, int $offset = 0 ): void {
		$handle = @fopen( $target, 'cb' );
		$ok     = $handle && ftruncate( $handle, $offset ) && 0 === fseek( $handle, $offset );
		try {
			if ( $ok ) {
				self::read(
					$file,
					$name,
					$size,
					$hash,
					$password,
					static function ( string $data ) use ( $handle, &$ok ): void {
						$ok = $ok && fwrite( $handle, $data ) === strlen( $data );
					}
				);
			}
		} finally {
			if ( $handle ) {
				$ok = fclose( $handle ) && $ok;
			}
		}
		if ( ! $ok ) {
			throw new Problem( __( 'A file could not be written. The disk may be full, or the web server may not be allowed to write there.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
	}

	/**
	 * Checks a password against an entry.
	 *
	 * @param string $file     Volume.
	 * @param string $name     Encrypted entry.
	 * @param string $password Password.
	 * @return void
	 * @throws Problem When the password is wrong.
	 */
	public static function check_password( string $file, string $name, string $password ): void {
		$zip = self::open( $file );
		$zip->setPassword( $password );
		$stream = '' === $password ? false : @$zip->getStream( $name );
		$first  = $stream ? @fread( $stream, 16 ) : false;
		if ( $stream ) {
			fclose( $stream );
		}
		if ( ! $first ) {
			throw self::wrong_password();
		}
	}

	/**
	 * The failure for a wrong password.
	 *
	 * @return Problem
	 */
	public static function wrong_password(): Problem {
		return new Problem( __( 'This backup is protected. Enter the password that was used to make it.', 'liteforge-site-tools' ), 'lfst_backup_password', 403 );
	}

	/**
	 * The failure for damaged data.
	 *
	 * @param string $name Entry.
	 * @return Problem
	 */
	private static function damaged( string $name ): Problem {
		/* translators: %s: name of a file in the backup. */
		return new Problem( sprintf( __( 'This backup is damaged and was not used. The first file with an error is %s.', 'liteforge-site-tools' ), $name ), 'lfst_backup_damaged' );
	}
}
