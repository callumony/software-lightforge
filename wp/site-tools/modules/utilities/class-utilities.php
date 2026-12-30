<?php
/**
 * Utilities.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Utilities;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Maintenance page, duplicating content, revisions and database cleanup.
 */
final class Utilities implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'utilities';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Utilities', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'A maintenance page, a Duplicate link in the lists of pages and posts, and a cleanup of data that nothing uses.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'maintenance' => array(
					'type'        => 'boolean',
					'title'       => __( 'Show a maintenance page to visitors', 'liteforge-site-tools' ),
					'description' => __( 'People who can edit content still see the site. Signing in keeps working. A page cache can keep showing old pages until it is emptied.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'message'     => array(
					'type'        => 'string',
					'title'       => __( 'Text on the maintenance page', 'liteforge-site-tools' ),
					'description' => __( 'Leave empty for a short standard text.', 'liteforge-site-tools' ),
					'multiline'   => true,
					'maxLength'   => 2000,
					'default'     => '',
				),
				'duplicate'   => array(
					'type'    => 'boolean',
					'title'   => __( 'Add a Duplicate link to the lists of pages and posts', 'liteforge-site-tools' ),
					'default' => true,
				),
				'revisions'   => array(
					'type'        => 'integer',
					'title'       => __( 'Earlier versions to keep for each page', 'liteforge-site-tools' ),
					'description' => __( 'WordPress keeps all of them by default. Older ones are removed when a page is saved.', 'liteforge-site-tools' ),
					'minimum'     => 3,
					'maximum'     => 200,
					'default'     => 20,
				),
			),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$settings = Settings::get( $this );
		Maintenance::register( $settings );
		if ( $settings['duplicate'] ) {
			Duplicate::register();
		}
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
		add_filter( 'wp_revisions_to_keep', static fn( $keep ) => (int) $keep < 0 ? (int) $settings['revisions'] : $keep );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Keeps only simple formatting in the message.
	 *
	 * @param mixed  $clean  Settings.
	 * @param Module $module Module being saved.
	 * @return mixed
	 */
	public function sanitize( $clean, $module ) {
		if ( $module instanceof self && is_array( $clean ) ) {
			$clean['message'] = wp_kses( $clean['message'], 'data' );
		}
		return $clean;
	}

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public function routes(): void {
		$allowed = static fn(): bool => current_user_can( 'manage_options' );
		register_rest_route(
			'liteforge/v1',
			'/utilities/cleanup',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $allowed,
					'callback'            => array( $this, 'counts' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $allowed,
					'callback'            => function ( \WP_REST_Request $request ): array {
						$keep = (int) Settings::get( $this )['revisions'];
						return array(
							'done' => Cleanup::clean( $request['kind'], $keep ),
							'left' => Cleanup::count( $request['kind'], $keep ),
						);
					},
					'args'                => array(
						'kind' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array_keys( Cleanup::kinds( 0 ) ),
						),
					),
				),
			)
		);
	}

	/**
	 * What can be cleaned.
	 *
	 * @return array<int, array{id: string, title: string, about: string, count: int}>
	 */
	public function counts(): array {
		$keep  = (int) Settings::get( $this )['revisions'];
		$kinds = array();
		foreach ( Cleanup::kinds( $keep ) as $id => $kind ) {
			$kinds[] = array( 'id' => $id ) + $kind + array( 'count' => Cleanup::count( $id, $keep ) );
		}
		return $kinds;
	}
}
