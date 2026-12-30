<?php
/**
 * Shortcode builder.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Shortcodes;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Saves pieces of content made in the block editor under a shortcode of the owner's choice. It never runs PHP.
 */
final class Shortcodes implements Module {

	public const POST_TYPE = 'lfst_shortcode';

	private const MAP    = 'lfst_shortcodes_map';
	private const PARAMS = 'lfst_shortcode_params';

	/**
	 * Names taken by another plugin or by WordPress.
	 *
	 * @var string[]
	 */
	private array $taken = array();

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'shortcodes';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Shortcodes', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Turns any content into a shortcode: text, images, buttons, forms, lists of posts or HTML. Change it once and every page that uses it changes.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'post_type' ) );
		// Late, so the names of other plugins are known.
		add_action( 'init', array( $this, 'add_shortcodes' ), 99 );
		foreach ( array( 'save_post_' . self::POST_TYPE, 'trashed_post', 'untrashed_post', 'deleted_post' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ) );
		}
		add_filter( 'wp_insert_post_data', array( $this, 'name' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor' ) );
	}

	/**
	 * Registers the post type and its placeholders.
	 *
	 * @return void
	 */
	public function post_type(): void {
		$capabilities = array_fill_keys(
			array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'publish_posts', 'read_private_posts', 'create_posts' ),
			'manage_options'
		);
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'                => array(
					'name'               => __( 'Shortcodes', 'liteforge-site-tools' ),
					'singular_name'      => __( 'Shortcode', 'liteforge-site-tools' ),
					'add_new'            => __( 'Add shortcode', 'liteforge-site-tools' ),
					'add_new_item'       => __( 'Add shortcode', 'liteforge-site-tools' ),
					'edit_item'          => __( 'Edit shortcode', 'liteforge-site-tools' ),
					'new_item'           => __( 'New shortcode', 'liteforge-site-tools' ),
					'search_items'       => __( 'Search shortcodes', 'liteforge-site-tools' ),
					'not_found'          => __( 'No shortcodes yet.', 'liteforge-site-tools' ),
					'not_found_in_trash' => __( 'No shortcodes in the trash.', 'liteforge-site-tools' ),
				),
				'public'                => false,
				'show_ui'               => true,
				'show_in_menu'          => false,
				'show_in_admin_bar'     => false,
				'show_in_rest'          => true,
				'rest_controller_class' => \WP_REST_Blocks_Controller::class,
				'map_meta_cap'          => false,
				'capabilities'          => $capabilities,
				'supports'              => array( 'title', 'editor', 'revisions', 'custom-fields' ),
			)
		);
		$text = static fn( int $max ): array => array(
			'type'      => 'string',
			'maxLength' => $max,
		);
		register_post_meta(
			self::POST_TYPE,
			self::PARAMS,
			array(
				'type'              => 'array',
				'single'            => true,
				'default'           => array(),
				'auth_callback'     => static fn(): bool => current_user_can( 'manage_options' ),
				'sanitize_callback' => array( self::class, 'clean_params' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'     => 'array',
						'maxItems' => 30,
						'items'    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'name'  => $text( 40 ),
								'value' => $text( 2000 ),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Cleans the list of placeholders.
	 *
	 * @param mixed $params Submitted list.
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function clean_params( $params ): array {
		$clean = array();
		foreach ( is_array( $params ) ? $params : array() as $param ) {
			$name = self::param_name( (string) ( $param['name'] ?? '' ) );
			if ( '' !== $name && 'content' !== $name ) {
				$clean[ $name ] = array(
					'name'  => $name,
					'value' => sanitize_textarea_field( (string) ( $param['value'] ?? '' ) ),
				);
			}
		}
		return array_values( $clean );
	}

	/**
	 * Turns text into a placeholder name. WordPress makes shortcode attributes lowercase.
	 *
	 * @param string $name Submitted name.
	 * @return string
	 */
	private static function param_name( string $name ): string {
		return ltrim( trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( $name ) ) ), '_' ), '0123456789_' );
	}

	/**
	 * Gives a new shortcode a name made from its title. WordPress keeps the name unique and unchanged after that.
	 *
	 * @param array<string, mixed> $data Post fields, slashed.
	 * @param array<string, mixed> $post Submitted values.
	 * @return array<string, mixed>
	 */
	public function name( $data, $post ) {
		if ( self::POST_TYPE !== $data['post_type'] || 'publish' !== $data['post_status'] ) {
			return $data;
		}
		$id   = (int) ( $post['ID'] ?? 0 );
		$name = trim( substr( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( urldecode( (string) ( $data['post_name'] ?: $data['post_title'] ) ) ) ) ), 0, 60 ), '-' );
		if ( '' === $name ) {
			$name = 'shortcode';
		}
		$own = array_search( $id, self::map(), true );
		if ( $name !== $own && shortcode_exists( $name ) ) {
			$name = "my-{$name}";
		}
		$data['post_name'] = wp_unique_post_slug( $name, $id, 'publish', self::POST_TYPE, 0 );
		return $data;
	}

	/**
	 * Published shortcodes by name. Kept in one option, so pages need no extra query.
	 *
	 * @return array<string, int>
	 */
	private static function map(): array {
		$map = get_option( self::MAP );
		if ( is_array( $map ) ) {
			return $map;
		}
		$map = array();
		foreach ( get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'publish',
				'posts_per_page'   => 500,
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		) as $post ) {
			$map[ $post->post_name ] = $post->ID;
		}
		update_option( self::MAP, $map, true );
		return $map;
	}

	/**
	 * Rebuilds the list on the next request.
	 *
	 * @return void
	 */
	public static function forget(): void {
		delete_option( self::MAP );
	}

	/**
	 * Registers the saved shortcodes. A name that something else uses is left alone.
	 *
	 * @return void
	 */
	public function add_shortcodes(): void {
		foreach ( self::map() as $name => $id ) {
			if ( shortcode_exists( (string) $name ) ) {
				$this->taken[] = (string) $name;
				continue;
			}
			add_shortcode(
				(string) $name,
				static function ( $attributes, $content = '' ) use ( $id, $name ): string {
					$defaults = array_column( self::clean_params( get_post_meta( $id, self::PARAMS, true ) ), 'value', 'name' );
					return Renderer::render( $id, array_map( 'strval', shortcode_atts( $defaults, (array) $attributes, (string) $name ) ), (string) $content );
				}
			);
		}
	}

	/**
	 * Registers the REST route for the overview.
	 *
	 * @return void
	 */
	public function routes(): void {
		register_rest_route(
			'liteforge/v1',
			'/shortcodes',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => array( $this, 'overview' ),
			)
		);
	}

	/**
	 * Saved shortcodes, and the names other code has registered.
	 *
	 * @return array{own: array, others: string[], create: string}
	 */
	public function overview(): array {
		global $wpdb, $shortcode_tags;
		$own = array();
		foreach ( get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		) as $post ) {
			$params = self::clean_params( get_post_meta( $post->ID, self::PARAMS, true ) );
			$live   = 'publish' === $post->post_status;
			$code   = '[' . $post->post_name . implode( '', array_map( static fn( array $p ): string => ' ' . $p['name'] . '="' . str_replace( array( '"', '[', ']' ), '', $p['value'] ) . '"', $params ) ) . ']';
			$own[]  = array(
				'id'    => $post->ID,
				'title' => get_the_title( $post ),
				'code'  => $live ? $code . ( str_contains( $post->post_content, '{{content}}' ) ? '…[/' . $post->post_name . ']' : '' ) : '',
				'taken' => $live && in_array( $post->post_name, $this->taken, true ),
				'edit'  => (string) get_edit_post_link( $post->ID, 'raw' ),
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A live count for one screen.
				'used'  => $live ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type <> 'revision' AND ID <> %d AND ( post_content LIKE %s OR post_content LIKE %s )", $post->ID, '%[' . $wpdb->esc_like( $post->post_name ) . ' %', '%[' . $wpdb->esc_like( $post->post_name ) . ']%' ) ) : 0,
			);
		}
		$others = array_diff( array_map( 'strval', array_keys( $shortcode_tags ) ), array_diff( array_map( 'strval', array_keys( self::map() ) ), $this->taken ) );
		sort( $others );
		return array(
			'own'    => $own,
			'others' => $others,
			'create' => admin_url( 'post-new.php?post_type=' . self::POST_TYPE ),
		);
	}

	/**
	 * Loads the placeholder panel while a shortcode is edited.
	 *
	 * @return void
	 */
	public function editor(): void {
		$screen = get_current_screen();
		if ( $screen && self::POST_TYPE === $screen->post_type ) {
			Admin::enqueue( 'shortcodes-editor' );
			wp_add_inline_script( 'lfst-shortcodes-editor', 'window.lfstShortcodeValues=' . wp_json_encode( array_keys( Renderer::site_values() ) ) . ';', 'before' );
		}
	}
}
