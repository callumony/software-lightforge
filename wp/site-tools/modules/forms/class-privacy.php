<?php
/**
 * Privacy integration.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Connects stored messages to the WordPress personal data tools and to retention.
 */
final class Privacy {

	private const PER_PAGE = 50;

	/**
	 * Adds hooks that stay active while the module is switched off.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( Entries::CRON, array( Entries::class, 'cleanup' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy_text' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Registered exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function exporters( array $exporters ): array {
		$exporters['lfst-forms'] = array(
			'exporter_friendly_name' => __( 'Form messages', 'liteforge-site-tools' ),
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
		$erasers['lfst-forms'] = array(
			'eraser_friendly_name' => __( 'Form messages', 'liteforge-site-tools' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports messages sent with an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number, starting at 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$items = array();
		$after = 0;
		$found = array();
		for ( $i = 0; $i < $page; $i++ ) {
			$found = Entries::find_by_email( $email, self::PER_PAGE, $after );
			$after = $found ? end( $found )['id'] : PHP_INT_MAX;
		}
		foreach ( $found as $entry ) {
			$data = array(
				array(
					'name'  => __( 'Sent', 'liteforge-site-tools' ),
					'value' => $entry['created'] . ' UTC',
				),
			);
			foreach ( $entry['data'] as $row ) {
				$data[] = array(
					'name'  => $row['label'],
					'value' => nl2br( esc_html( $row['value'] ) ),
				);
			}
			$items[] = array(
				'group_id'    => 'lfst-forms',
				'group_label' => __( 'Form messages', 'liteforge-site-tools' ),
				'item_id'     => 'lfst-form-entry-' . $entry['id'],
				'data'        => $data,
			);
		}
		return array(
			'data' => $items,
			'done' => count( $found ) < self::PER_PAGE,
		);
	}

	/**
	 * Erases messages sent with an email address, including their files.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email ): array {
		$found   = Entries::find_by_email( $email, self::PER_PAGE );
		$deleted = Entries::delete( $found );
		$failed  = $deleted < count( $found );
		return array(
			'items_removed'  => $deleted > 0,
			'items_retained' => $failed,
			'messages'       => $failed ? array( __( 'Some form messages could not be deleted. Check that the database accepts changes and try again.', 'liteforge-site-tools' ) ) : array(),
			'done'           => $failed || count( $found ) < self::PER_PAGE,
		);
	}

	/**
	 * Suggests text for the site's privacy policy.
	 *
	 * @return void
	 */
	public static function policy_text(): void {
		wp_add_privacy_policy_content(
			__( 'Forms', 'liteforge-site-tools' ),
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days. */
					__( 'When you send a form, we receive what you enter by email. To limit abuse we keep a scrambled form of your network address for a short time. Some forms also store the message on this site for up to %d days. Forms set no cookies.', 'liteforge-site-tools' ),
					Forms_Module::settings()['retentionDays']
				)
			) . '</p>'
		);
	}
}
