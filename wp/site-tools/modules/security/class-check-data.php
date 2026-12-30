<?php
/**
 * Looks through settings, administrators and scheduled events.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Finds signs of tampering in the database.
 */
final class Check_Data {

	/**
	 * Runs one step.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		if ( ! $scan->cursor ) {
			self::administrators( $scan );
			self::events( $scan );
			$scan->cursor = array( 'option' => 0 );
		}
		if ( ! self::options( $scan, $clock ) ) {
			return false;
		}
		$scan->check( 'data', 'checked', 'data_read' );
		return true;
	}

	/**
	 * Scripts and hidden frames in settings.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether every setting was read.
	 */
	private static function options( Scan $scan, Clock $clock ): bool {
		global $wpdb;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads settings of every plugin, which no WordPress function lists.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, LEFT(option_value, 1000000) AS value FROM {$wpdb->options} WHERE option_id > %d AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND (option_value LIKE %s OR option_value LIKE %s) ORDER BY option_id LIMIT 20", $scan->cursor['option'], $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', $wpdb->esc_like( 'lfst_security' ) . '%', '%<script%', '%<iframe%' ) );
			foreach ( $rows as $row ) {
				$scan->cursor['option'] = (int) $row->option_id;
				foreach ( Markup::scripts( $row->value ) as $script ) {
					$scan->add( $script['code'], 'option:' . $row->option_name, array_filter( array( 'host' => $script['host'] ) ), $script['host'] );
				}
				foreach ( Markup::hidden_frames( $row->value ) as $frame ) {
					$scan->add( 'content_frame', 'option:' . $row->option_name, array( 'host' => $frame['host'] ), $frame['host'] );
				}
			}
		} while ( $rows && ! $clock->over() );
		return ! $rows;
	}

	/**
	 * New administrators, and administrators that WordPress lists nowhere.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function administrators( Scan $scan ): void {
		global $wpdb;
		$users = get_users(
			array(
				'role'    => 'administrator',
				'fields'  => array( 'ID', 'user_registered' ),
				'orderby' => 'ID',
				'number'  => 500,
			)
		);
		$ids   = array_map( static fn( $u ) => (int) $u->ID, $users );
		foreach ( $users as $user ) {
			// The first administrator was created together with the site.
			if ( min( $ids ) !== (int) $user->ID && strtotime( $user->user_registered . ' UTC' ) > time() - 30 * DAY_IN_SECONDS ) {
				$scan->add( 'new_admin', 'user:' . $user->ID );
			}
		}
		if ( count( $ids ) < 500 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compares with the user list, which malicious code can filter.
			$all = $wpdb->get_col( $wpdb->prepare( "SELECT m.user_id FROM {$wpdb->usermeta} m JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value LIKE %s LIMIT 600", $wpdb->get_blog_prefix() . 'capabilities', '%"administrator"%' ) );
			foreach ( array_diff( array_map( 'intval', $all ), $ids ) as $id ) {
				$scan->add( 'hidden_admin', 'user:' . $id );
			}
		}
	}

	/**
	 * Scheduled events that carry code or run suspiciously often.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function events( Scan $scan ): void {
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				foreach ( (array) $events as $event ) {
					$args = (string) wp_json_encode( $event['args'] ?? array(), JSON_UNESCAPED_SLASHES );
					$code = preg_match( '~<\?php|\beval\s*\(|https?://[^"\s]+\.(?:php|txt)\b|[A-Za-z0-9+/]{300,}~i', $args );
					$fast = isset( $event['interval'] ) && $event['interval'] > 0 && $event['interval'] < MINUTE_IN_SECONDS;
					$odd  = preg_match( '~^(?:[a-f0-9]{16,}|[bcdfghjklmnpqrstvwxz0-9]{10,})$~', (string) $hook );
					if ( $code || $fast || $odd ) {
						$scan->add( 'odd_event', 'event:' . substr( (string) $hook, 0, 100 ), array(), md5( $args ) );
					}
				}
			}
		}
	}
}
