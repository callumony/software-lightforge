<?php
/**
 * Brand kit module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Colours, fonts, logos, icons, sharing defaults and the login page on one screen.
 */
final class Brand implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'brand';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Brand kit', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Colors, fonts, logos, the site icon, sharing defaults and the look of the login page.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. Colours and fonts in use are not here: the global styles of WordPress hold them. The main logo and
	 * the site icon are WordPress settings too.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$picture = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'palettes' => Palettes::schema() + array(
					'default' => array(),
					'hidden'  => true,
				),
				'logos'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array_fill_keys( Pictures::VERSIONS, 0 ),
					'hidden'               => true,
					'properties'           => array_fill_keys( Pictures::VERSIONS, $picture ),
				),
				'login'    => Login::schema() + array( 'hidden' => true ),
				// Paths of the pictures above, so a search for unused files finds them. Filled in when saving.
				'files'    => array(
					'type'     => 'array',
					'default'  => array(),
					'hidden'   => true,
					'maxItems' => 10,
					'items'    => array( 'type' => 'string' ),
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
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'lfst_admin_assets', 'wp_enqueue_media', 10, 0 );
		add_filter( 'block_editor_settings_all', array( Colors::class, 'hide_removed' ) );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize_settings' ), 10, 2 );
		add_filter( 'lfst_restore_record', array( Palettes::class, 'restore' ), 10, 4 );
		add_filter( 'lfst_trash_types', array( Palettes::class, 'trash_type' ) );
		Login::register();
	}

	/**
	 * Registers the logo block.
	 *
	 * @return void
	 */
	public function register_block(): void {
		register_block_type( LFST_DIR . 'build/brand-logo' );
	}

	/**
	 * Checks what the schema cannot express.
	 *
	 * @param array|\WP_Error $settings Settings after schema validation.
	 * @param Module          $module   Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize_settings( $settings, Module $module ) {
		if ( $module->id() !== $this->id() || is_wp_error( $settings ) ) {
			return $settings;
		}
		$saved = Settings::get( $this );
		foreach ( $settings['palettes'] as $index => $palette ) {
			// A stored palette may hold a value of the theme that is gone since, and must not block other changes.
			if ( in_array( $palette, $saved['palettes'], true ) ) {
				continue;
			}
			foreach ( array( 'theme', 'custom' ) as $part ) {
				$colors = Colors::check( $palette[ $part ] );
				if ( is_wp_error( $colors ) ) {
					return $colors;
				}
				$settings['palettes'][ $index ][ $part ] = $colors;
			}
			$settings['palettes'][ $index ]['name'] = sanitize_text_field( $palette['name'] );
		}
		$settings['logos'] = array_merge( array_fill_keys( Pictures::VERSIONS, 0 ), $settings['logos'] );
		foreach ( $settings['logos'] as $version => $id ) {
			// A picture that was deleted since the last save is dropped. A new choice must be a picture.
			if ( $id && ! wp_attachment_is_image( $id ) ) {
				if ( ( $saved['logos'][ $version ] ?? 0 ) !== $id ) {
					return Pictures::not_a_picture();
				}
				$settings['logos'][ $version ] = 0;
			}
		}
		if ( $settings['login'] !== $saved['login'] ) {
			$picture = $settings['login']['picture'] ?? 0;
			if ( $picture && ( $saved['login']['picture'] ?? 0 ) === $picture && ! wp_attachment_is_image( $picture ) ) {
				$settings['login']['picture'] = 0;
			}
			$login = Login::clean( $settings['login'] );
			if ( is_wp_error( $login ) ) {
				return $login;
			}
			$settings['login'] = $login;
		}
		$ids               = array_filter( array_merge( array_values( $settings['logos'] ), array( $settings['login']['picture'] ?? 0 ) ) );
		$settings['files'] = array_values( array_unique( array_filter( array_map( static fn( int $id ): string => (string) get_post_meta( $id, '_wp_attached_file', true ), $ids ) ) ) );
		return $settings;
	}
}
