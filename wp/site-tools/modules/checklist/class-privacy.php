<?php
/**
 * Privacy integration.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the audit log to the WordPress personal data tools and to retention.
 */
final class Privacy {

	private const PER_PAGE = 100;

	/**
	 * Adds hooks that stay active while the module is switched off.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( Log::CRON, array( Log::class, 'cleanup' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Registered exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function exporters( array $exporters ): array {
		$exporters['lfst-checklist'] = array(
			'exporter_friendly_name' => __( 'Publishing checks', 'liteforge-site-tools' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function erasers( array $erasers ): array {
		$erasers['lfst-checklist'] = array(
			'eraser_friendly_name' => __( 'Publishing checks', 'liteforge-site-tools' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports the log entries of a person.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number, starting at 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$user    = get_user_by( 'email', $email );
		$entries = $user ? Log::find( array( 'user' => $user->ID ), self::PER_PAGE, 0, ( max( 1, $page ) - 1 ) * self::PER_PAGE ) : array();
		$items   = array();
		foreach ( $entries as $entry ) {
			$rows = array(
				__( 'Date', 'liteforge-site-tools' )    => $entry['created'] . ' UTC',
				__( 'Content', 'liteforge-site-tools' ) => $entry['post_title'],
				__( 'Action', 'liteforge-site-tools' )  => Log::events()[ $entry['event'] ] ?? $entry['event'],
				__( 'Result', 'liteforge-site-tools' )  => Log::outcomes()[ $entry['outcome'] ] ?? $entry['outcome'],
				__( 'Reason', 'liteforge-site-tools' )  => $entry['reason'],
			);
			$data = array();
			foreach ( array_filter( $rows ) as $name => $value ) {
				$data[] = array(
					'name'  => $name,
					'value' => esc_html( $value ),
				);
			}
			$items[] = array(
				'group_id'    => 'lfst-checklist',
				'group_label' => __( 'Publishing checks', 'liteforge-site-tools' ),
				'item_id'     => 'lfst-checklist-' . $entry['id'],
				'data'        => $data,
			);
		}
		return array(
			'data' => $items,
			'done' => count( $entries ) < self::PER_PAGE,
		);
	}

	/**
	 * Removes a person from the log and from ticked items. The entries stay without a name.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email ): array {
		global $wpdb;
		$user    = get_user_by( 'email', $email );
		$changed = 0;
		if ( $user ) {
			$changed = Log::forget( $user->ID );
			foreach ( array( Content::TICKS, Gate::OVERRIDE ) as $key ) {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", $key, '%' . $wpdb->esc_like( 's:4:"user";i:' . $user->ID . ';' ) . '%' ) ); // phpcs:ignore WordPress.DB
				foreach ( $ids as $id ) {
					$value = get_post_meta( (int) $id, $key, true );
					$walk  = static function ( array $part ) use ( &$walk, $user ): array {
						if ( ( $part['user'] ?? 0 ) === $user->ID ) {
							$part['user'] = 0;
							unset( $part['reason'] );
						}
						return array_map( static fn( $child ) => is_array( $child ) ? $walk( $child ) : $child, $part );
					};
					update_post_meta( (int) $id, $key, wp_slash( $walk( (array) $value ) ) );
					++$changed;
				}
			}
		}
		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
