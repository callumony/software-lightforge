<?php
/**
 * Off-site copies.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the files of a verified backup to every destination that is set up.
 */
final class Offsite {

	/**
	 * Destinations by identifier.
	 *
	 * @return array<string, Destination>
	 */
	public static function destinations(): array {
		/**
		 * Filters the places that receive copies of backups.
		 *
		 * @param array<string, Destination> $destinations Keyed by an identifier of lowercase letters, digits and dashes.
		 */
		$all = apply_filters( 'lfst_backup_destinations', array( 's3' => new S3( Backups::settings() ) ) );
		return array_filter( is_array( $all ) ? $all : array(), static fn( $one, $id ): bool => $one instanceof Destination && 1 === preg_match( '/^[a-z0-9-]{1,40}$/D', (string) $id ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Destinations that are set up.
	 *
	 * @return array<string, Destination>
	 */
	public static function ready(): array {
		return array_filter( self::destinations(), static fn( Destination $one ): bool => $one->is_ready() );
	}

	/**
	 * Plans the copies of a backup.
	 *
	 * @param string $id Identifier of the backup.
	 * @return array<string, mixed>|null State for tick(), or null when there is nowhere to send it.
	 */
	public static function start( string $id ): ?array {
		$names = array_keys( self::ready() );
		return $names ? array(
			'id'     => $id,
			'left'   => $names,
			'volume' => 1,
			'state'  => array(),
			'failed' => array(),
		) : null;
	}

	/**
	 * Name of a copy.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $number Volume.
	 * @return string
	 */
	private static function name( array $record, int $number ): string {
		$host = preg_replace( '/[^a-z0-9.-]+/', '-', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) . wp_parse_url( home_url(), PHP_URL_PATH ) ) );
		return "{$host}/{$record['id']}/{$record['volumes'][ $number - 1 ]['file']}";
	}

	/**
	 * Continues sending.
	 *
	 * @param array<string, mixed> $state State, updated in place.
	 * @param Clock                $clock Budget.
	 * @param int                  $tries Earlier attempts at this point that never came back.
	 * @return bool Whether every destination is done.
	 * @throws Problem Never leaves this method. A failure is stored with the backup.
	 */
	public static function tick( array &$state, Clock $clock, int $tries ): bool {
		$record = Records::get( $state['id'] );
		$id     = $state['left'][0] ?? '';
		$place  = self::ready()[ $id ] ?? null;
		if ( '' === $id ) {
			return true;
		}
		$result = array(
			'title' => $place ? $place->title() : $id,
			'state' => 'failed',
			'time'  => time(),
		);
		try {
			if ( ! $place ) {
				throw new Problem( __( 'This destination is no longer set up.', 'liteforge-site-tools' ) );
			}
			if ( $tries > 3 ) {
				throw new Problem( __( 'The server stopped several times while sending. Ask your host whether large outgoing transfers are limited.', 'liteforge-site-tools' ) );
			}
			$count = count( $record['volumes'] );
			while ( $state['volume'] <= $count ) {
				if ( $place->send( Records::volume( $record, $state['volume'] ), self::name( $record, $state['volume'] ), $state['state'] ) ) {
					++$state['volume'];
					$state['state'] = array();
				}
				if ( $clock->over() ) {
					return false;
				}
			}
			$result['state'] = 'sent';
			$result['names'] = array_map( static fn( int $number ): string => self::name( $record, $number ), range( 1, $count ) );
		} catch ( \Throwable $error ) {
			$result['message'] = $error->getMessage();
			$state['failed'][] = $result['title'] . ': ' . $error->getMessage();
			try {
				if ( $place && $state['state'] ) {
					$place->abandon( self::name( $record, $state['volume'] ), $state['state'] );
				}
			} catch ( \Throwable $ignored ) {
				// The first failure is the one worth reporting.
				unset( $ignored );
			}
		}
		$record['offsite'][ $id ] = $result;
		Records::save( $record );
		array_shift( $state['left'] );
		$state['volume'] = 1;
		$state['state']  = array();
		return ! $state['left'];
	}

	/**
	 * Progress from 0 to 1.
	 *
	 * @param array<string, mixed> $state State.
	 * @return float
	 */
	public static function progress( array $state ): float {
		$record = Storage::read_json( Records::folder( $state['id'] ) . '/backup.json' );
		$total  = max( 1, count( $record['volumes'] ?? array() ) );
		return min( 1, ( $state['volume'] - 1 ) / $total );
	}

	/**
	 * Deletes the copies of a backup. A failure is not reported, because the backup itself is already gone.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return string[] Names of destinations where copies are left.
	 * @throws Problem Never leaves this method.
	 */
	public static function forget( array $record ): array {
		$left   = array();
		$places = self::ready();
		foreach ( $record['offsite'] ?? array() as $id => $copy ) {
			try {
				foreach ( $copy['names'] ?? array() as $name ) {
					if ( ! isset( $places[ $id ] ) ) {
						throw new Problem( 'Not set up.' );
					}
					$places[ $id ]->delete( $name );
				}
			} catch ( \Throwable $error ) {
				$left[] = $copy['title'] ?? $id;
			}
		}
		return $left;
	}
}
