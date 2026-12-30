<?php
/**
 * Finished backups.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped where they are shown.

/**
 * One folder with a backup.json for each backup. Records are kept on disk, because a restore replaces the database.
 */
final class Records {

	/** Form of an identifier. */
	public const ID = '^\d{8}-\d{6}-[0-9a-f]{8}$';

	/** Safety backups are never removed automatically before this many days. */
	private const SAFETY_DAYS = 7;

	/**
	 * Makes an identifier that nobody can guess.
	 *
	 * @return string
	 */
	public static function make_id(): string {
		return gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 4 ) );
	}

	/**
	 * Folder of a backup.
	 *
	 * @param string $id Identifier.
	 * @return string
	 * @throws Problem When the identifier is not valid.
	 */
	public static function folder( string $id ): string {
		if ( ! preg_match( '/' . self::ID . '/D', $id ) ) {
			throw new Problem( __( 'There is no backup with this name.', 'liteforge-site-tools' ), 'lfst_backup_not_found', 404 );
		}
		return Storage::root() . '/' . $id;
	}

	/**
	 * All records, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$root = Storage::find();
		$all  = array();
		foreach ( '' === $root ? array() : Files::names( $root ) as $name ) {
			$record = preg_match( '/' . self::ID . '/D', $name ) ? Storage::read_json( "{$root}/{$name}/backup.json" ) : null;
			if ( $record && ( $record['id'] ?? '' ) === $name ) {
				$all[] = $record;
			}
		}
		usort( $all, static fn( array $a, array $b ): int => array( $b['created'], $b['id'] ) <=> array( $a['created'], $a['id'] ) );
		return $all;
	}

	/**
	 * One record.
	 *
	 * @param string $id Identifier.
	 * @return array<string, mixed>
	 * @throws Problem When it does not exist.
	 */
	public static function get( string $id ): array {
		$record = Storage::read_json( self::folder( $id ) . '/backup.json' );
		if ( ! $record || ( $record['id'] ?? '' ) !== $id ) {
			throw new Problem( __( 'This backup no longer exists.', 'liteforge-site-tools' ), 'lfst_backup_not_found', 404 );
		}
		return $record;
	}

	/**
	 * Saves a record.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return void
	 * @throws Problem When it cannot be written.
	 */
	public static function save( array $record ): void {
		if ( ! Storage::write_json( self::folder( $record['id'] ) . '/backup.json', $record ) ) {
			throw new Problem( __( 'The backup could not be written. The disk is probably full. Free some space, then try again.', 'liteforge-site-tools' ), 'lfst_backup_write' );
		}
	}

	/**
	 * Full path of a volume.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $number Number, starting at 1.
	 * @return string
	 */
	public static function volume( array $record, int $number ): string {
		return self::folder( $record['id'] ) . '/' . basename( $record['volumes'][ $number - 1 ]['file'] );
	}

	/**
	 * Deletes a backup with its files.
	 *
	 * @param string $id Identifier.
	 * @return bool Whether nothing is left.
	 */
	public static function delete( string $id ): bool {
		Archive::release();
		return Files::remove( self::folder( $id ) );
	}

	/**
	 * Identifier of the newest verified backup.
	 *
	 * @return string Empty when there is none.
	 */
	public static function last_verified(): string {
		foreach ( self::all() as $record ) {
			if ( 'verified' === $record['status'] ) {
				return $record['id'];
			}
		}
		return '';
	}

	/**
	 * Chooses the backups that the owner's limits no longer keep.
	 *
	 * @param array<int, array<string, mixed>> $records  Records, newest first.
	 * @param int                              $keep     Number of own backups to keep.
	 * @param int                              $max_days Greatest age in days, or 0 for no limit.
	 * @param int                              $now      Current time.
	 * @return string[] Identifiers.
	 */
	public static function expired( array $records, int $keep, int $max_days, int $now ): array {
		$expired = array();
		$own     = 0;
		$failed  = 0;
		$is_last = true;
		foreach ( $records as $record ) {
			$days = ( $now - $record['created'] ) / DAY_IN_SECONDS;
			if ( 'failed' === $record['status'] ) {
				if ( ++$failed > 5 ) {
					$expired[] = $record['id'];
				}
				continue;
			}
			// Damaged and uploaded backups are left for the owner to decide.
			if ( 'verified' !== $record['status'] ) {
				continue;
			}
			$is_own = in_array( $record['kind'], array( 'manual', 'scheduled' ), true );
			$own   += $is_own ? 1 : 0;
			// Whatever the limits say, the newest backup that works stays.
			if ( $is_last ) {
				$is_last = false;
				continue;
			}
			if ( $is_own && ( $own > $keep || ( $max_days && $days > $max_days && $own > 1 ) ) ) {
				$expired[] = $record['id'];
			} elseif ( 'safety' === $record['kind'] && $days > self::SAFETY_DAYS ) {
				$expired[] = $record['id'];
			}
		}
		return $expired;
	}

	/**
	 * Deletes expired backups and what interrupted work left behind.
	 *
	 * @param array<string, mixed> $settings Module settings.
	 * @return void
	 */
	public static function clean( array $settings ): void {
		$root = Storage::find();
		if ( '' === $root ) {
			return;
		}
		$records = self::all();
		foreach ( self::expired( $records, $settings['keep'], $settings['max_days'], time() ) as $id ) {
			$record = self::get( $id );
			if ( self::delete( $id ) && $settings['remote_clean'] ) {
				Offsite::forget( $record );
			}
		}
		$job = Job::get();
		foreach ( Files::names( $root ) as $name ) {
			$path = "{$root}/{$name}";
			// Everything a running job uses carries its identifier or is younger than two days.
			if ( $job && 'running' === $job['state'] && str_contains( (string) wp_json_encode( $job ), $name ) ) {
				continue;
			}
			$is_left = ( preg_match( '/' . self::ID . '/D', $name ) && ! is_file( "{$path}/backup.json" ) ) || preg_match( '/^(?:work|upload)-|\.tmp$/', $name );
			if ( $is_left && time() - (int) filemtime( $path ) > 2 * DAY_IN_SECONDS ) {
				Files::remove( $path );
			}
		}
		// A restore that could not be undone leaves the old files here on purpose, so they stay for a month.
		foreach ( $job && 'running' === $job['state'] ? array() : Files::names( WP_CONTENT_DIR ) as $name ) {
			if ( str_starts_with( $name, 'lfst-restore-' ) && preg_match( Storage::NAME, $name ) && time() - (int) filemtime( WP_CONTENT_DIR . "/{$name}" ) > MONTH_IN_SECONDS ) {
				Files::remove( Files::normal( WP_CONTENT_DIR ) . "/{$name}" );
			}
		}
	}

	/**
	 * Description of a record for the screen, without server paths.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>
	 */
	public static function view( array $record ): array {
		$manifest = $record['manifest'] ?? array();
		$offsite  = array();
		foreach ( $record['offsite'] ?? array() as $id => $copy ) {
			$offsite[] = array(
				'title'   => $copy['title'] ?? $id,
				'state'   => $copy['state'],
				'message' => $copy['message'] ?? '',
			);
		}
		return array(
			'id'        => $record['id'],
			'kind'      => $record['kind'],
			'status'    => $record['status'],
			'created'   => $record['created'],
			'parts'     => $record['parts'],
			'encrypted' => ! empty( $record['encrypted'] ),
			'partial'   => ! empty( $manifest['partial'] ),
			'bytes'     => array_sum( array_column( $record['volumes'] ?? array(), 'size' ) ),
			'files'     => $manifest['files'] ?? 0,
			'site'      => $manifest['site']['home'] ?? '',
			'message'   => $record['message'] ?? '',
			'notes'     => Notes::text( $manifest['notes'] ?? array() ),
			'offsite'   => $offsite,
			'volumes'   => array_map( static fn( array $volume ): int => $volume['size'], $record['volumes'] ?? array() ),
		);
	}
}
