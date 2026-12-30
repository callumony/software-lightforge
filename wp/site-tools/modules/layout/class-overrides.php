<?php
/**
 * Layout settings at site, post type and page level.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Layout;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Stores page overrides and works out the settings that apply to the current request.
 */
final class Overrides {

	public const META          = '_lfst_layout';
	public const WIDTH_PATTERN = '^\d{1,4}(\.\d{1,3})?(px|rem|em|ch|vw|%)$';

	/**
	 * Settings resolved for this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $current = null;

	/**
	 * Stores the module.
	 *
	 * @param Layout $module Layout module.
	 */
	public function __construct( private Layout $module ) {}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Late, so post types registered by other plugins are included.
		add_action( 'init', array( $this, 'register_meta' ), 99 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
	}

	/**
	 * Schema shared by post type and page overrides. An empty string means "use the wider setting".
	 *
	 * @return array<string, mixed>
	 */
	public static function level_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'side'    => array(
					'type' => 'string',
					'enum' => array( '', 'left', 'right', 'none' ),
				),
				'width'   => array(
					'type'    => 'string',
					'pattern' => '^$|' . self::WIDTH_PATTERN,
				),
				'sticky'  => array(
					'type' => 'string',
					'enum' => array( '', 'on', 'off' ),
				),
				'mobile'  => array(
					'type' => 'string',
					'enum' => array( '', 'before', 'after', 'hidden' ),
				),
				'regions' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array_map(
						static fn() => array(
							'type' => 'string',
							'enum' => array( '', 'show', 'hide' ),
						),
						Regions::all()
					),
				),
			),
		);
	}

	/**
	 * Removes values that mean "inherit".
	 *
	 * @param mixed $level Override values.
	 * @return array<string, mixed>
	 */
	public static function tidy( $level ): array {
		$level = is_array( $level ) ? $level : array();
		if ( isset( $level['regions'] ) ) {
			$level['regions'] = array_filter( (array) $level['regions'] );
		}
		return array_filter( $level );
	}

	/**
	 * Validates page overrides whichever way they are saved.
	 *
	 * @param mixed $value Submitted meta value.
	 * @return array<string, mixed>
	 */
	public static function sanitize_meta( $value ): array {
		$schema = self::level_schema();
		return is_array( $value ) && true === rest_validate_value_from_schema( $value, $schema, self::META )
			? self::tidy( rest_sanitize_value_from_schema( $value, $schema, self::META ) )
			: array();
	}

	/**
	 * Registers the page override for every public post type.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			register_post_meta(
				$type,
				self::META,
				array(
					'type'              => 'object',
					'single'            => true,
					'show_in_rest'      => array( 'schema' => self::level_schema() ),
					'sanitize_callback' => array( self::class, 'sanitize_meta' ),
					'auth_callback'     => static fn( $allowed, $key, $post_id ) => current_user_can( 'edit_post', $post_id ),
				)
			);
		}
	}

	/**
	 * Loads the document panel when a post of a supported type is edited.
	 *
	 * @return void
	 */
	public function editor_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! registered_meta_key_exists( 'post', self::META, $screen->post_type ) ) {
			return;
		}
		Admin::enqueue( 'layout-editor' );
		$data = array(
			'meta'    => self::META,
			'pattern' => self::WIDTH_PATTERN,
			'regions' => wp_list_pluck( Regions::all(), 'label' ),
		);
		wp_add_inline_script( 'lfst-layout-editor', 'window.lfstLayout = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Settings for the page being viewed.
	 *
	 * @return array<string, mixed> See resolve().
	 */
	public function current(): array {
		if ( null !== $this->current ) {
			return $this->current;
		}
		$post_id = 0;
		$type    = '';
		if ( is_singular() ) {
			$post_id = get_queried_object_id();
			$type    = (string) get_post_type( $post_id );
		} elseif ( is_home() ) {
			$post_id = (int) get_option( 'page_for_posts' );
			$type    = 'post';
		} elseif ( is_post_type_archive() ) {
			$object = get_queried_object();
			$type   = $object instanceof \WP_Post_Type ? $object->name : '';
		}
		$resolved = $this->resolve( $type, $post_id );
		if ( did_action( 'wp' ) ) {
			$this->current = $resolved;
		}
		return $resolved;
	}

	/**
	 * Combines the site, post type and page levels. The nearest level that sets a value wins.
	 *
	 * @param string $post_type Post type name, or an empty string.
	 * @param int    $post_id   Post whose own overrides apply, or 0.
	 * @return array{side: string, width: string, sticky: bool, mobile: string, visible: array<string, bool>}
	 */
	public function resolve( string $post_type, int $post_id ): array {
		$site    = Settings::get( $this->module );
		$visible = array();
		foreach ( array_keys( Regions::all() ) as $slug ) {
			$visible[ $slug ] = ! in_array( $slug, $site['hidden'], true );
		}
		// "No sidebars" is kept apart from region visibility, so a nearer level can choose a side again without
		// also showing a region that was hidden by name.
		$off    = array_fill_keys( Regions::SIDEBARS, 'none' === $site['side'] );
		$result = array(
			'side'   => 'left' === $site['side'] ? 'left' : 'right',
			'width'  => $site['width'],
			'sticky' => (bool) $site['sticky'],
			'mobile' => $site['mobile'],
		);
		$levels = array(
			$site['postTypes'][ $post_type ] ?? array(),
			$post_id ? self::sanitize_meta( get_post_meta( $post_id, self::META, true ) ) : array(),
		);
		foreach ( $levels as $level ) {
			if ( ! empty( $level['side'] ) ) {
				$off = array_fill_keys( Regions::SIDEBARS, 'none' === $level['side'] );
				if ( 'none' !== $level['side'] ) {
					$result['side'] = $level['side'];
				}
			}
			foreach ( array( 'width', 'mobile' ) as $key ) {
				if ( ! empty( $level[ $key ] ) ) {
					$result[ $key ] = $level[ $key ];
				}
			}
			if ( ! empty( $level['sticky'] ) ) {
				$result['sticky'] = 'on' === $level['sticky'];
			}
			foreach ( $level['regions'] ?? array() as $slug => $choice ) {
				$visible[ $slug ] = 'show' === $choice;
				if ( 'show' === $choice ) {
					$off[ $slug ] = false;
				}
			}
		}
		foreach ( Regions::SIDEBARS as $slug ) {
			$visible[ $slug ] = $visible[ $slug ] && ! $off[ $slug ];
		}
		$result['visible'] = $visible;
		/**
		 * Filters the layout settings for a request after all three levels are combined.
		 *
		 * @param array  $result    Keys side, width, sticky, mobile and visible (region slug to bool).
		 * @param string $post_type Post type name, or an empty string.
		 * @param int    $post_id   Post ID, or 0.
		 */
		return apply_filters( 'lfst_layout_settings', $result, $post_type, $post_id );
	}
}
