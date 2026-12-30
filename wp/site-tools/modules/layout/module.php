<?php
/**
 * Layout module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Layout;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Named block areas with sidebar and visibility settings.
 */
final class Layout implements Module {

	/**
	 * Region renderer.
	 *
	 * @var Regions
	 */
	private Regions $regions;

	/**
	 * Override resolver.
	 *
	 * @var Overrides
	 */
	private Overrides $overrides;

	/**
	 * Creates the module's collaborators.
	 */
	public function __construct() {
		$this->overrides = new Overrides( $this );
		$this->regions   = new Regions( $this, $this->overrides );
	}

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'layout';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Layout regions', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Named areas for sidebars, the header, the footer and the space around content, with settings for the whole site, one post type or one page.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$labels = wp_list_pluck( Regions::all(), 'label' );
		return array(
			'type'       => 'object',
			'properties' => array(
				'side'          => array(
					'type'        => 'string',
					'enum'        => array( 'right', 'left', 'none' ),
					'enumNames'   => array( __( 'Right', 'liteforge-site-tools' ), __( 'Left', 'liteforge-site-tools' ), __( 'No sidebars', 'liteforge-site-tools' ) ),
					'default'     => 'right',
					'title'       => __( 'Primary sidebar side', 'liteforge-site-tools' ),
					'description' => __( 'The secondary sidebar goes on the other side.', 'liteforge-site-tools' ),
				),
				'width'         => array(
					'type'        => 'string',
					'pattern'     => Overrides::WIDTH_PATTERN,
					'default'     => '300px',
					'title'       => __( 'Sidebar width', 'liteforge-site-tools' ),
					'description' => __( 'A number with px, rem, em, ch, vw or %, for example 300px or 25%.', 'liteforge-site-tools' ),
				),
				'sticky'        => array(
					'type'        => 'boolean',
					'default'     => false,
					'title'       => __( 'Keep sidebars in view while scrolling', 'liteforge-site-tools' ),
					'description' => __( 'Applies to wide screens.', 'liteforge-site-tools' ),
				),
				'mobile'        => array(
					'type'      => 'string',
					'enum'      => array( 'after', 'before', 'hidden' ),
					'enumNames' => array( __( 'After the content', 'liteforge-site-tools' ), __( 'Before the content', 'liteforge-site-tools' ), __( 'Hidden', 'liteforge-site-tools' ) ),
					'default'   => 'after',
					'title'     => __( 'Sidebars on small screens', 'liteforge-site-tools' ),
				),
				'hidden'        => array(
					'type'        => 'array',
					'items'       => array(
						'type'      => 'string',
						'enum'      => array_keys( $labels ),
						'enumNames' => array_values( $labels ),
					),
					'uniqueItems' => true,
					'default'     => array(),
					'title'       => __( 'Hidden regions', 'liteforge-site-tools' ),
				),
				'legacyWidgets' => array(
					'type'        => 'boolean',
					'default'     => false,
					'title'       => __( 'Also offer regions as widget areas', 'liteforge-site-tools' ),
					'description' => __( 'Adds every region to Appearance > Widgets. A region that contains widgets shows them instead of its template part. Turning this off does not delete widgets.', 'liteforge-site-tools' ),
				),
				'postTypes'     => array(
					'type'                 => 'object',
					'additionalProperties' => Overrides::level_schema(),
					'default'              => array(),
					'hidden'               => true,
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
		$this->regions->register();
		$this->overrides->register();
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize_settings' ), 10, 2 );
	}

	/**
	 * Drops empty overrides so only real choices are stored.
	 *
	 * @param mixed  $clean  Validated settings, or an error from an earlier callback.
	 * @param Module $module Module being saved.
	 * @return mixed
	 */
	public function sanitize_settings( $clean, Module $module ) {
		if ( $module->id() === $this->id() && is_array( $clean ) ) {
			$clean['postTypes'] = array_filter( array_map( array( Overrides::class, 'tidy' ), (array) $clean['postTypes'] ) );
		}
		return $clean;
	}

	/**
	 * Registers the status route used by the settings screen and the region block.
	 *
	 * @return void
	 */
	public function routes(): void {
		register_rest_route(
			'liteforge/v1',
			'/layout/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn() => current_user_can( 'edit_theme_options' ),
				'callback'            => array( $this, 'status' ),
			)
		);
	}

	/**
	 * Reports what each region shows and where to edit it.
	 *
	 * @return \WP_REST_Response
	 */
	public function status(): \WP_REST_Response {
		$types = array_filter( get_post_types( array( 'public' => true ), 'objects' ), static fn( $type ) => 'attachment' !== $type->name );
		return rest_ensure_response(
			array(
				'legacy'     => (bool) Settings::get( $this )['legacyWidgets'],
				'blockTheme' => wp_is_block_theme() || current_theme_supports( 'block-template-parts' ),
				'widgetsUrl' => admin_url( 'widgets.php' ),
				'editorUrl'  => admin_url( 'site-editor.php' ),
				'regions'    => $this->regions->status(),
				'postTypes'  => array_values(
					array_map(
						static fn( $type ) => array(
							'name'  => $type->name,
							'label' => $type->labels->name,
						),
						$types
					)
				),
			)
		);
	}
}

return new Layout();
