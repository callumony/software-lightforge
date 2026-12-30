<?php
/**
 * Makes a backup.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Works through the phases scan, database, files, seal and verify. Each call of tick() ends at a point from which the
 * next one can continue, and repeats safely when the last one was interrupted.
 */
final class Builder {

	/** Files up to this size are read into memory, larger ones are copied first. */
	private const SMALL = MB_IN_BYTES;

	/** Most files added to a volume in one go. */
	private const BATCH = 400;

	/** Bytes read into memory for one batch. */
	private const MEMORY = 12 * MB_IN_BYTES;

	/**
	 * Prepares a new backup.
	 *
	 * @param string               $kind     "manual", "scheduled" or "safety".
	 * @param string[]             $parts    Parts to store.
	 * @param array<string, mixed> $settings Module settings.
	 * @param string               $password Password, or an empty string.
	 * @param string               $only     For a safety backup: list of the uploads and other files to store.
	 * @return array<string, mixed> State for tick().
	 * @throws Problem When the backup cannot start.
	 */
	public static function start( string $kind, array $parts, array $settings, string $password = '', string $only = '' ): array {
		Archive::check( '' !== $password );
		$parts = array_values( array_intersect( Parts::ALL, $parts ) );
		if ( ! $parts ) {
			throw new Problem( __( 'Choose at least one part of the site to back up.', 'liteforge-site-tools' ), 'lfst_backup_parts', 400 );
		}
		$id     = Records::make_id();
		$folder = Records::folder( $id );
		Files::make( "{$folder}/work" );
		if ( '' !== $password ) {
			// Lets a later step check that it was given the same password, without storing the password.
			Archive::add( "{$folder}/work/lock.zip", 0, array( array( 'name' => 'lock', 'data' => 'locked with this password' ) ), $password );
		}
		return array(
			'id'        => $id,
			'kind'      => $kind,
			'parts'     => $parts,
			'encrypted' => '' !== $password,
			'created'   => time(),
			'phase'     => 'scan',
			'settings'  => array_intersect_key( $settings, array_flip( array( 'all_tables', 'include_trash', 'exclude', 'volume_mb' ) ) ),
			'only'      => $only,
			'only_at'   => 0,
			'scan'      => Parts::start( '' === $only ? $parts : array_intersect( $parts, Parts::WHOLE ) ),
			'list_at'   => 0,
			'list_size' => 0,
			'database'  => null,
			'views'     => array(),
			'piece'     => null,
			'volume'    => 1,
			'entries'   => 0,
			'size'      => 0,
			'hashes'    => array(),
			'index'     => 0,
			'files'     => 0,
			'bytes'     => 0,
			'stored'    => 0,
			'rate'      => 4 * MB_IN_BYTES,
			'verify'    => null,
			'notes'     => array(),
		);
	}

	/**
	 * Continues the backup.
	 *
	 * @param array<string, mixed> $run      State, updated in place.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @param int                  $tries    Earlier attempts at this point that never came back.
	 * @return bool Whether the backup is finished and verified.
	 */
	public static function tick( array &$run, Clock $clock, string $password, int $tries ): bool {
		$folder = Records::folder( $run['id'] );
		if ( $run['encrypted'] ) {
			Archive::check_password( "{$folder}/work/lock.zip", 'lock', $password );
			Archive::release();
		}
		switch ( $run['phase'] ) {
			case 'scan':
				self::scan( $run, $folder, $clock );
				break;
			case 'database':
				self::database( $run, $folder, $clock, $password, $tries );
				break;
			case 'files':
				self::files( $run, $folder, $password, $tries );
				break;
			case 'seal':
				self::seal( $run, $folder, $password );
				break;
			case 'verify':
				$record = Records::get( $run['id'] );
				if ( Verifier::tick( $run['verify'], $record, $clock, $password ) ) {
					$record['status']   = 'verified';
					$record['verified'] = time();
					Records::save( $record );
					Archive::release();
					Files::remove( "{$folder}/work" );
					$run['phase'] = 'done';
				}
				break;
		}
		return 'done' === $run['phase'];
	}

	/**
	 * Progress from 0 to 1, and what is happening.
	 *
	 * @param array<string, mixed> $run State.
	 * @return array{0: float, 1: string}
	 */
	public static function progress( array $run ): array {
		$total = max( 1, $run['bytes'] );
		switch ( $run['phase'] ) {
			case 'scan':
				/* translators: %s: number of files. */
				return array( 0.01, sprintf( __( 'Looking for files: %s found', 'liteforge-site-tools' ), number_format_i18n( $run['files'] ) ) );
			case 'database':
				return array( 0.03 + 0.62 * min( 1, $run['stored'] / $total ), __( 'Copying the database', 'liteforge-site-tools' ) );
			case 'files':
				return array( 0.03 + 0.62 * min( 1, $run['stored'] / $total ), __( 'Copying files', 'liteforge-site-tools' ) );
			case 'seal':
				return array( 0.66, __( 'Finishing the backup files', 'liteforge-site-tools' ) );
			case 'verify':
				return array( 0.68 + 0.32 * Verifier::progress( $run['verify'] ), __( 'Checking that every file can be read back', 'liteforge-site-tools' ) );
		}
		return array( 1, '' );
	}

	/**
	 * Lists the files to store, then checks the free space.
	 *
	 * @param array<string, mixed> $run    State.
	 * @param string               $folder Folder of the backup.
	 * @param Clock                $clock  Budget.
	 * @return void
	 */
	private static function scan( array &$run, string $folder, Clock $clock ): void {
		$text = '';
		$add  = static function ( string $path, string $file ) use ( &$run, &$text ): void {
			$size = is_readable( $file ) ? @filesize( $file ) : false;
			$line = false === $size ? '' : Lines::encode( array( $path, $size ) );
			if ( '' === $line || ! Files::is_relative( $path ) ) {
				Notes::add( $run['notes'], false === $size ? 'unreadable' : 'names', $path );
				return;
			}
			$text .= $line;
			++$run['files'];
			$run['bytes'] += $size;
		};
		if ( 0 === $run['list_size'] && in_array( 'config', $run['parts'], true ) && ! $run['files'] ) {
			foreach ( Parts::config_files() as $name => $file ) {
				$add( "config/{$name}", $file );
			}
		}
		$done = Parts::walk( $run['scan'], $run['settings'], $clock, $add, $run['notes'] );
		if ( $done && '' !== $run['only'] ) {
			foreach ( Lines::read( Storage::root() . '/' . $run['only'], $run['only_at'] ) as $at => $line ) {
				if ( $line[1] ) {
					$add( $line[0], Parts::locate( $line[0] ) );
				}
				$run['only_at'] = $at;
				if ( $clock->over() ) {
					$done = false;
					break;
				}
			}
		}
		$run['list_size'] = Lines::write( "{$folder}/work/list.jsonl", $run['list_size'], $text );
		if ( ! $done ) {
			return;
		}
		if ( in_array( 'database', $run['parts'], true ) ) {
			$found           = Dump::tables( $run['settings']['all_tables'], $run['notes'] );
			$run['database'] = Dump::start( $found['tables'] );
			$run['views']    = Dump::views( $found['views'], $run['notes'] );
			$run['bytes']   += array_sum( array_column( $found['tables'], 'bytes' ) );
			Files::make( "{$folder}/work/database" );
		}
		Storage::need( $folder, $run['bytes'] );
		$run['phase'] = $run['database'] ? 'database' : 'files';
	}

	/**
	 * Exports the next rows, and stores the database file when it is large enough.
	 *
	 * @param array<string, mixed> $run      State.
	 * @param string               $folder   Folder of the backup.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @param int                  $tries    Earlier attempts that never came back.
	 * @return void
	 */
	private static function database( array &$run, string $folder, Clock $clock, string $password, int $tries ): void {
		$directory = "{$folder}/work/database";
		$state     = &$run['database'];
		// The file before this one is safely in a volume, because that was saved before this request.
		Files::remove( Dump::file( $directory, $state['file'] - 1 ) );
		do {
			$done = Dump::chunk( $state, $directory, $run['notes'], $tries );
		} while ( ! $done && $state['size'] < Dump::FILE && ! $clock->over() && 0 === $tries );
		if ( $state['size'] && ( $done || $state['size'] >= Dump::FILE ) ) {
			$file = Dump::file( $directory, $state['file'] );
			$size = (int) filesize( $file );
			$item = array(
				'p'    => 'database/' . basename( $file ),
				's'    => $size,
				't'    => $size,
				'o'    => 0,
				'r'    => 0,
				'm'    => time(),
				'h'    => hash_file( 'sha256', $file ),
				'file' => $file,
			);
			self::make_room( $run, $size );
			self::store( $run, $folder, array( $item ), $password );
			$run['stored'] += min( $size, max( 0, $run['bytes'] - $run['stored'] ) );
			$state['size']  = 0;
			++$state['file'];
		}
		if ( $done ) {
			$run['phase'] = 'files';
		}
	}

	/**
	 * Starts the next volume when the current one has no room.
	 *
	 * @param array<string, mixed> $run  State.
	 * @param int                  $size Size to add, before compression.
	 * @return void
	 */
	private static function make_room( array &$run, int $size ): void {
		if ( $run['entries'] && $run['size'] + $size + 64 * KB_IN_BYTES > $run['settings']['volume_mb'] * MB_IN_BYTES ) {
			++$run['volume'];
			$run['entries'] = 0;
			$run['size']    = 0;
		}
	}

	/**
	 * Path of a volume that is being written.
	 *
	 * @param array<string, mixed> $run    State.
	 * @param int                  $number Number.
	 * @return string
	 */
	private static function volume( array $run, int $number ): string {
		return Records::folder( $run['id'] ) . "/backup-{$run['id']}-{$number}.zip";
	}

	/**
	 * Adds entries to the current volume and to the file list.
	 *
	 * @param array<string, mixed>             $run      State.
	 * @param string                           $folder   Folder of the backup.
	 * @param array<int, array<string, mixed>> $items    Lines of the file list, each with data or file.
	 * @param string                           $password Password, or an empty string.
	 * @return void
	 */
	private static function store( array &$run, string $folder, array $items, string $password ): void {
		$text    = '';
		$entries = array();
		foreach ( $items as $item ) {
			$entry         = array_intersect_key( $item, array_flip( array( 'data', 'file' ) ) );
			$entry['type'] = $item['p'];
			unset( $item['data'], $item['file'] );
			$item['v']     = $run['volume'];
			$entry['name'] = Manifest::entry( $item );
			$entries[]     = $entry;
			$text         .= Lines::encode( $item );
		}
		$run['size']     = Archive::add( self::volume( $run, $run['volume'] ), $run['entries'], $entries, $password );
		$run['entries'] += count( $entries );
		$run['index']    = Lines::write( "{$folder}/work/" . Manifest::LIST, $run['index'], $text );
	}

	/**
	 * Stores the next batch of files.
	 *
	 * @param array<string, mixed> $run      State.
	 * @param string               $folder   Folder of the backup.
	 * @param string               $password Password, or an empty string.
	 * @param int                  $tries    Earlier attempts that never came back.
	 * @return void
	 */
	private static function files( array &$run, string $folder, string $password, int $tries ): void {
		$began  = microtime( true );
		$target = max( 256 * KB_IN_BYTES, (int) min( 64 * MB_IN_BYTES, 3 * $run['rate'] ) >> ( 2 * $tries ) );
		// After an interruption the batch gets smaller, until only the file that stops the server is left.
		$most   = array( self::BATCH, 20, 1, 1 )[ min( 3, $tries ) ];
		$limit  = $run['settings']['volume_mb'] * MB_IN_BYTES - 64 * KB_IN_BYTES;
		$items  = array();
		$bytes  = 0;
		$memory = 0;
		$used   = 0;
		$done   = true;
		Files::remove( "{$folder}/work/pieces" );
		foreach ( Lines::read( "{$folder}/work/list.jsonl", $run['list_at'] ) as $at => list( $path, $size ) ) {
			$is_big = $size > self::SMALL;
			$file   = Parts::locate( $path );
			do {
				$length = min( $size - (int) ( $run['piece']['o'] ?? 0 ), Archive::PIECE );
				if ( $items && ( $bytes + $length > $target || count( $items ) >= $most || ( ! $is_big && $memory + $length > self::MEMORY ) || $run['size'] + $bytes + $length > $limit ) ) {
					$done = false;
					break 2;
				}
				if ( ! $items ) {
					self::make_room( $run, $length );
				}
				if ( $tries >= 3 ) {
					Notes::add( $run['notes'], 'crashed', $path );
					$run['piece']   = null;
					$run['list_at'] = $at;
					$done           = false;
					break 2;
				}
				$item  = $is_big ? self::big( $run, $folder, $path, $file, count( $items ) ) : self::small( $run, $path, $file );
				$used += $length;
				if ( $item ) {
					$items[] = $item;
					$bytes  += $item['s'];
					$memory += $is_big ? 0 : $item['s'];
				}
			} while ( $run['piece'] );
			$run['list_at'] = $at;
		}
		if ( $items ) {
			self::store( $run, $folder, $items, $password );
			$spent       = max( 0.05, microtime( true ) - $began );
			$run['rate'] = (int) max( MB_IN_BYTES / 4, ( $run['rate'] + $bytes / $spent ) / 2 );
		}
		$run['stored'] += min( $used, max( 0, $run['bytes'] - $run['stored'] ) );
		if ( $done ) {
			Files::remove( "{$folder}/work/pieces" );
			$run['phase'] = 'seal';
		}
	}

	/**
	 * Size and time of a file, without PHP's memory of an earlier answer.
	 *
	 * @param string $file File.
	 * @return array{0: int, 1: int}|null Null when it is gone.
	 */
	private static function stat( string $file ): ?array {
		clearstatcache( true, $file );
		$stat = is_link( $file ) || ! is_file( $file ) ? false : @stat( $file );
		return $stat ? array( (int) $stat['size'], (int) $stat['mtime'] ) : null;
	}

	/**
	 * Reads a small file whole, again when it changed meanwhile.
	 *
	 * @param array<string, mixed> $run  State.
	 * @param string               $path Path in the backup.
	 * @param string               $file Full path.
	 * @return array<string, mixed>|null Line with data, or null when the file cannot be stored.
	 */
	private static function small( array &$run, string $path, string $file ): ?array {
		for ( $try = 0; $try < 3; $try++ ) {
			$before = self::stat( $file );
			if ( ! $before ) {
				Notes::add( $run['notes'], 'vanished', $path );
				return null;
			}
			$data = @file_get_contents( $file, false, null, 0, Archive::PIECE + 1 );
			if ( false === $data ) {
				Notes::add( $run['notes'], 'unreadable', $path );
				return null;
			}
			$is_steady = self::stat( $file ) === $before && strlen( $data ) === $before[0];
			if ( $is_steady ) {
				break;
			}
			usleep( 50000 );
		}
		if ( strlen( $data ) > Archive::PIECE ) {
			Notes::add( $run['notes'], 'unstable', $path );
			return null;
		}
		if ( ! $is_steady ) {
			Notes::add( $run['notes'], 'changed', $path );
		}
		return array(
			'p'    => $path,
			's'    => strlen( $data ),
			't'    => strlen( $data ),
			'o'    => 0,
			'r'    => 0,
			'm'    => $before[1],
			'h'    => hash( 'sha256', $data ),
			'data' => $data,
		);
	}

	/**
	 * Copies the next piece of a large file, so that it cannot change while it is compressed.
	 *
	 * @param array<string, mixed> $run    State. Key "piece" is null once the file is complete.
	 * @param string               $folder Folder of the backup.
	 * @param string               $path   Path in the backup.
	 * @param string               $file   Full path.
	 * @param int                  $number Number of the piece in this batch.
	 * @return array<string, mixed>|null Line with file, or null when nothing can be stored.
	 */
	private static function big( array &$run, string $folder, string $path, string $file, int $number ): ?array {
		$now   = self::stat( $file );
		$piece = $run['piece'] ?? array(
			'o'    => 0,
			'r'    => 0,
			'stat' => $now,
		);
		if ( ! $now ) {
			Notes::add( $run['notes'], $piece['o'] ? 'unstable' : 'vanished', $path );
			$run['piece'] = null;
			return null;
		}
		$copy = "{$folder}/work/pieces/{$number}";
		Files::make( dirname( $copy ) );
		$length  = min( $now[0] - $piece['o'], Archive::PIECE );
		$from    = @fopen( $file, 'rb' );
		$to      = @fopen( $copy, 'wb' );
		$is_read = $from && $to && 0 === fseek( $from, $piece['o'] );
		$copied  = $is_read && $length > 0 ? stream_copy_to_stream( $from, $to, $length ) : 0;
		if ( $from ) {
			fclose( $from );
		}
		$is_saved = $to && fclose( $to );
		if ( ! $is_read || ! $is_saved ) {
			Notes::add( $run['notes'], 'unreadable', $path );
			$run['piece'] = null;
			return null;
		}
		if ( $copied !== $length || $length < 1 || self::stat( $file ) !== $piece['stat'] || $now !== $piece['stat'] ) {
			// Start over. Pieces that are already stored are ignored on restore, because they never become complete.
			$run['piece'] = $piece['r'] < 2 ? array(
				'o'    => 0,
				'r'    => $piece['r'] + 1,
				'stat' => self::stat( $file ),
			) : null;
			if ( ! $run['piece'] ) {
				Notes::add( $run['notes'], 'unstable', $path );
			}
			return null;
		}
		$line         = array(
			'p'    => $path,
			's'    => $length,
			't'    => $now[0],
			'o'    => $piece['o'],
			'r'    => $piece['r'],
			'm'    => $now[1],
			'h'    => hash_file( 'sha256', $copy ),
			'file' => $copy,
		);
		$piece['o']  += $length;
		$run['piece'] = $piece['o'] < $now[0] ? $piece : null;
		return $line;
	}

	/**
	 * Works out checksums, adds the description and writes the record.
	 *
	 * @param array<string, mixed> $run      State.
	 * @param string               $folder   Folder of the backup.
	 * @param string               $password Password, or an empty string.
	 * @return void
	 * @throws Problem When there was nothing to store.
	 */
	private static function seal( array &$run, string $folder, string $password ): void {
		if ( ! $run['index'] && 'safety' !== $run['kind'] ) {
			throw new Problem( __( 'There was nothing to back up in the parts you chose.', 'liteforge-site-tools' ), 'lfst_backup_empty' );
		}
		$number = count( $run['hashes'] ) + 1;
		if ( $number < $run['volume'] ) {
			$file            = self::volume( $run, $number );
			$run['hashes'][] = array(
				'size' => (int) filesize( $file ),
				'hash' => (string) hash_file( 'sha256', $file ),
			);
			return;
		}
		$list = "{$folder}/work/" . Manifest::LIST;
		Lines::write( $list, $run['index'], '' );
		$manifest = array(
			'format'    => Manifest::FORMAT,
			'id'        => $run['id'],
			'created'   => $run['created'],
			'kind'      => $run['kind'],
			'partial'   => '' !== $run['only'],
			'encrypted' => $run['encrypted'],
			'parts'     => $run['parts'],
			'site'      => Manifest::site(),
			'tables'    => $run['database']['finished'] ?? array(),
			'views'     => $run['views'],
			'files'     => $run['files'],
			'bytes'     => $run['bytes'],
			'list'      => array(
				'size' => $run['index'],
				'hash' => (string) hash_file( 'sha256', $list ),
			),
			'volumes'   => $run['hashes'],
			'notes'     => $run['notes'],
		);
		// Signed in the form it has after reading it back.
		$manifest              = json_decode( (string) wp_json_encode( $manifest ), true );
		$manifest['signature'] = Manifest::sign( $manifest );
		$file                  = self::volume( $run, $run['volume'] );
		Archive::add(
			$file,
			$run['entries'],
			array(
				array(
					'name' => Manifest::LIST,
					'file' => $list,
				),
				array(
					'name' => Manifest::ENTRY,
					'data' => wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ),
					'open' => true,
				),
			),
			$password
		);
		$volumes = array();
		foreach ( array(
			...$run['hashes'],
			array(
				'size' => (int) filesize( $file ),
				'hash' => (string) hash_file( 'sha256', $file ),
			),
		) as $i => $volume ) {
			$volumes[] = array( 'file' => basename( self::volume( $run, $i + 1 ) ) ) + $volume;
		}
		Records::save(
			array(
				'id'        => $run['id'],
				'kind'      => $run['kind'],
				'status'    => 'unverified',
				'created'   => $run['created'],
				'parts'     => $run['parts'],
				'encrypted' => $run['encrypted'],
				'volumes'   => $volumes,
				'manifest'  => $manifest,
				'offsite'   => array(),
			)
		);
		$run['verify'] = Verifier::start( $run['id'] );
		$run['phase']  = 'verify';
	}

	/**
	 * Removes an unfinished backup.
	 *
	 * @param array<string, mixed> $run     State.
	 * @param string               $message Why it failed, to keep a record of it, or an empty string.
	 * @return void
	 */
	public static function abandon( array $run, string $message = '' ): void {
		Records::delete( $run['id'] );
		if ( '' !== $message ) {
			Files::make( Records::folder( $run['id'] ) );
			Records::save(
				array(
					'id'      => $run['id'],
					'kind'    => $run['kind'],
					'status'  => 'failed',
					'created' => $run['created'],
					'parts'   => $run['parts'],
					'volumes' => array(),
					'message' => $message,
				)
			);
		}
	}
}
