<?php
/**
 * Checks a backup.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped where they are shown.

/**
 * Reads every volume back from the disk and compares each file with its checksum. Database files are also read with the
 * same strict reader that a restore uses, so "verified" means that it can be restored.
 */
final class Verifier {

	/**
	 * Starting position.
	 *
	 * @param string $id Identifier of the backup.
	 * @return array<string, mixed>
	 */
	public static function start( string $id ): array {
		return array(
			'id'     => $id,
			'phase'  => 'volumes',
			'volume' => 0,
			'at'     => 0,
			'seen'   => array(),
			'rows'   => array(),
			'bytes'  => 0,
			'done'   => 0,
			'total'  => 0,
		);
	}

	/**
	 * Progress from 0 to 1.
	 *
	 * @param array<string, mixed>|null $state Position.
	 * @return float
	 */
	public static function progress( ?array $state ): float {
		return $state && 'volumes' !== $state['phase'] ? min( 1, $state['done'] / max( 1, $state['total'] ) ) : 0.0;
	}

	/**
	 * Copy of the file list that a check works with.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return string
	 */
	public static function list_file( array $record ): string {
		return Records::folder( $record['id'] ) . '/work/checked.jsonl';
	}

	/**
	 * Continues the check.
	 *
	 * @param array<string, mixed> $state    Position, updated in place.
	 * @param array<string, mixed> $record   Record.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @return bool Whether everything has been checked.
	 * @throws Problem When something is damaged.
	 */
	public static function tick( array &$state, array $record, Clock $clock, string $password ): bool {
		$volumes = $record['volumes'];
		if ( 'volumes' === $state['phase'] ) {
			if ( ! isset( $volumes[ $state['volume'] ] ) ) {
				// On its own, because it stops here until the right password is given.
				self::unpack_list( $record, $password );
				$state['phase'] = 'entries';
				$state['total'] = $record['manifest']['list']['size'];
				return false;
			}
			$volume = $volumes[ $state['volume'] ];
			$file   = Records::volume( $record, $state['volume'] + 1 );
			clearstatcache( true, $file );
			if ( ! is_file( $file ) || filesize( $file ) !== $volume['size'] || ! hash_equals( $volume['hash'], (string) hash_file( 'sha256', $file ) ) ) {
				/* translators: %d: number of the file. */
				throw new Problem( sprintf( __( 'File %d of this backup is missing or damaged, so the backup was not used.', 'liteforge-site-tools' ), $state['volume'] + 1 ), 'lfst_backup_damaged' );
			}
			Archive::inspect( $file );
			++$state['volume'];
			return false;
		}
		if ( 'entries' === $state['phase'] ) {
			foreach ( Lines::read( self::list_file( $record ), $state['at'] ) as $at => $line ) {
				self::entry( $state, $record, Manifest::line( $line, count( $volumes ) ), $password );
				$state['at']   = $at;
				$state['done'] = $at;
				if ( $clock->over() ) {
					return false;
				}
			}
			$state['phase'] = 'counts';
		}
		self::counts( $state, $record );
		return true;
	}

	/**
	 * Copies the file list out of the last volume.
	 *
	 * @param array<string, mixed> $record   Record.
	 * @param string               $password Password, or an empty string.
	 * @return void
	 */
	public static function unpack_list( array $record, string $password ): void {
		$list   = $record['manifest']['list'];
		$target = self::list_file( $record );
		Files::make( dirname( $target ) );
		Archive::extract( Records::volume( $record, count( $record['volumes'] ) ), Manifest::LIST, $list['size'], $list['hash'], $password, $target );
	}

	/**
	 * Checks one stored piece.
	 *
	 * @param array<string, mixed> $state    Position, updated in place.
	 * @param array<string, mixed> $record   Record.
	 * @param array<string, mixed> $line     Line of the file list.
	 * @param string               $password Password, or an empty string.
	 * @return void
	 * @throws Problem When it is damaged.
	 */
	private static function entry( array &$state, array $record, array $line, string $password ): void {
		$file = Records::volume( $record, $line['v'] );
		$name = Manifest::entry( $line );
		if ( str_starts_with( $line['p'], 'database/' ) ) {
			$copy = Records::folder( $record['id'] ) . '/work/checked.sql';
			Archive::extract( $file, $name, $line['s'], $line['h'], $password, $copy );
			$rows   = array();
			$reader = new Reader( $copy );
			while ( true ) {
				$statement = $reader->next();
				if ( ! $statement ) {
					break;
				}
				if ( 'insert' === $statement['do'] ) {
					$rows[ $statement['table'] ] = ( $rows[ $statement['table'] ] ?? 0 ) + count( $statement['rows'] );
				} elseif ( 'create' === $statement['do'] ) {
					$rows[ $statement['name'] ] = $rows[ $statement['name'] ] ?? 0;
				}
			}
			unset( $reader );
			Files::remove( $copy );
			foreach ( $rows as $table => $count ) {
				$state['rows'][ $table ] = ( $state['rows'][ $table ] ?? 0 ) + $count;
			}
		} else {
			Archive::read( $file, $name, $line['s'], $line['h'], $password );
		}
		$state['bytes']             += $line['s'];
		$state['seen'][ $line['v'] ] = ( $state['seen'][ $line['v'] ] ?? 0 ) + 1;
	}

	/**
	 * Compares the number of files and rows with the description.
	 *
	 * @param array<string, mixed> $state  Position.
	 * @param array<string, mixed> $record Record.
	 * @return void
	 * @throws Problem When they differ.
	 */
	private static function counts( array $state, array $record ): void {
		$last = count( $record['volumes'] );
		foreach ( array_keys( $record['volumes'] ) as $i ) {
			// The last volume also holds the file list and the description.
			$expected = ( $state['seen'][ $i + 1 ] ?? 0 ) + ( $i + 1 === $last ? 2 : 0 );
			if ( Archive::open( Records::volume( $record, $i + 1 ) )->count() !== $expected ) {
				throw new Problem( __( 'This backup holds files that are not in its own list, so it was refused.', 'liteforge-site-tools' ), 'lfst_backup_refused' );
			}
		}
		$tables = array_column( $record['manifest']['tables'], 'rows', 'name' );
		ksort( $tables );
		$rows = $state['rows'];
		ksort( $rows );
		if ( $tables !== $rows ) {
			throw new Problem( __( 'The number of database rows does not match the description of this backup, so it was not used.', 'liteforge-site-tools' ), 'lfst_backup_damaged' );
		}
	}
}
