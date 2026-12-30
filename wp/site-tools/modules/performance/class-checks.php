<?php
/**
 * History of page checks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the figures of earlier checks in one option that WordPress reads only on this screen.
 */
final class Checks {

	public const TRASH_TYPE = 'speed_check';
	public const PER_PAGE   = 20;

	private const OPTION = 'lfst_performance_checks';
	private const LIMIT  = 200;

	/**
	 * Schema of the figures that a browser sends. Null means that the browser could not measure it.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function figures(): array {
		$number  = array(
			'type'    => array( 'number', 'null' ),
			'minimum' => 0,
			'maximum' => 1e12,
			'default' => null,
		);
		$figures = array();
		foreach ( array( 'load', 'ttfb', 'fcp', 'lcp', 'cls', 'longCount', 'longTime', 'requests', 'bytes', 'unknown', 'cached', 'images', 'imageBytes', 'scripts', 'scriptBytes', 'styles', 'styleBytes', 'fonts', 'fontBytes', 'blocking', 'serverMs', 'queries' ) as $name ) {
			$figures[ $name ] = $number;
		}
		return $figures;
	}

	/**
	 * All stored checks, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$checks = get_option( self::OPTION, array() );
		return is_array( $checks ) ? array_values( array_filter( $checks, 'is_array' ) ) : array();
	}

	/**
	 * Stores a check together with the fixes that were on at that moment.
	 *
	 * @param string               $url     Tested address.
	 * @param string               $page    Page key.
	 * @param string               $device  phone or desktop.
	 * @param int                  $runs    How many times the page was loaded.
	 * @param array<string, mixed> $figures Figures after validation.
	 * @return array<string, mixed> The stored check.
	 */
	public static function add( string $url, string $page, string $device, int $runs, array $figures ): array {
		$settings = Performance::settings();
		$home     = untrailingslashit( home_url() );
		$check    = array(
			'id'      => bin2hex( random_bytes( 8 ) ),
			'time'    => time(),
			'path'    => str_starts_with( $url, $home ) ? substr( $url, strlen( $home ) ) : $url,
			'title'   => 'other' === $page ? '' : Page::describe( $page )['title'],
			'device'  => $device,
			'runs'    => $runs,
			'figures' => array_map( static fn( $value ) => null === $value ? null : round( (float) $value, 4 ), $figures ),
			'fixes'   => array_values( array_filter( Fixes::SWITCHES, static fn( $key ) => $settings[ $key ] ) ),
			'preload' => count( Fixes::preloads( $page ) ),
		);
		self::save( array_merge( array( $check ), self::all() ) );
		return $check;
	}

	/**
	 * Saves the list and drops the oldest checks beyond the limits.
	 *
	 * @param array<int, array<string, mixed>> $checks Checks.
	 * @return void
	 */
	private static function save( array $checks ): void {
		usort( $checks, static fn( $a, $b ) => $b['time'] <=> $a['time'] );
		$counts = array();
		$kept   = array();
		foreach ( $checks as $check ) {
			$group            = $check['device'] . $check['path'];
			$counts[ $group ] = ( $counts[ $group ] ?? 0 ) + 1;
			if ( $counts[ $group ] <= self::PER_PAGE && count( $kept ) < self::LIMIT ) {
				$kept[] = $check;
			}
		}
		update_option( self::OPTION, $kept, false );
	}

	/**
	 * Deletes a check. It goes to the trash bin when that is available.
	 *
	 * @param string $id Identifier.
	 * @return bool Whether it existed.
	 */
	public static function delete( string $id ): bool {
		$checks = self::all();
		foreach ( $checks as $i => $check ) {
			if ( $id === $check['id'] ) {
				/**
				 * Offers a check to the trash bin before it is deleted.
				 *
				 * @param bool   $stored Whether the bin has kept a copy.
				 * @param string $type   Record type.
				 * @param string $id     Record identifier.
				 * @param string $label  Description shown in the bin.
				 * @param array  $data   Everything needed to restore the record.
				 */
				apply_filters( 'lfst_trash_record', false, self::TRASH_TYPE, $id, trim( $check['title'] . ' ' . $check['path'] ) . ', ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $check['time'] ), $check );
				unset( $checks[ $i ] );
				self::save( $checks );
				return true;
			}
		}
		return false;
	}

	/**
	 * Names checks in the trash bin.
	 *
	 * @param array<string, array{label?: string, capability?: string}> $types Record types.
	 * @return array<string, array{label?: string, capability?: string}>
	 */
	public static function trash_type( $types ): array {
		return array( self::TRASH_TYPE => array( 'label' => __( 'Speed check', 'liteforge-site-tools' ) ) ) + (array) $types;
	}

	/**
	 * Restores a check from the trash bin.
	 *
	 * @param bool|\WP_Error       $restored Result so far.
	 * @param string               $type     Record type.
	 * @param int|string           $id       Record identifier.
	 * @param array<string, mixed> $data     Data given to the bin.
	 * @return bool|\WP_Error
	 */
	public static function restore( $restored, $type, $id, $data ) {
		if ( self::TRASH_TYPE !== $type || true === $restored ) {
			return $restored;
		}
		$checks = self::all();
		if ( ! is_array( $data ) || ! isset( $data['id'], $data['time'], $data['path'], $data['device'], $data['figures'] ) ) {
			return new \WP_Error( 'lfst_check_damaged', __( 'This speed check is incomplete and cannot be restored.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( in_array( $data['id'], array_column( $checks, 'id' ), true ) ) {
			return true;
		}
		$checks[] = $data;
		self::save( $checks );
		if ( ! in_array( $data['id'], array_column( self::all(), 'id' ), true ) ) {
			/* translators: %d: number of checks. */
			return new \WP_Error( 'lfst_check_old', sprintf( __( 'There are already %d newer checks of this page. Delete one of them first.', 'liteforge-site-tools' ), self::PER_PAGE ), array( 'status' => 409 ) );
		}
		return true;
	}
}
