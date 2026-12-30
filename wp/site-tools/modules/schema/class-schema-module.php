<?php
/**
 * Schema module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prints one structured data graph per page and provides the screens to edit it.
 */
final class Schema_Module implements Module {

	/** Post meta key that holds a page's choices. */
	public const META = '_lfst_schema';

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'schema';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Structured data', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Describes your organization, pages, articles, products and questions to search engines in one JSON-LD graph per page.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$fields = Fields::json_schema();
		$types  = Fields::rules()['types'];
		$usable = static fn( string $use ) => array_keys( array_filter( $types, static fn( $type ) => in_array( $use, $type['use'], true ) ) );
		$labels = array_values( array_map( static fn( $type ) => $type['label'], $types ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'entities'          => array(
					'type'     => 'array',
					'hidden'   => true,
					'maxItems' => 50,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'id'      => array(
								'type'     => 'string',
								'pattern'  => '^[a-z0-9-]{1,40}$',
								'required' => true,
							),
							'type'    => array(
								'type'     => 'string',
								'enum'     => $usable( 'entity' ),
								'required' => true,
							),
							'subtype' => array(
								'type'      => 'string',
								'maxLength' => 60,
							),
							'scope'   => array(
								'type' => 'string',
								'enum' => array( 'front', 'site' ),
							),
							'fields'  => $fields,
						),
					),
					'default'  => array(
						array(
							'id'      => 'organization',
							'type'    => 'Organization',
							'subtype' => 'Organization',
							'scope'   => 'front',
							'fields'  => array(),
						),
					),
				),
				'website'           => array( 'hidden' => true ) + $fields + array( 'default' => array() ),
				'rules'             => array(
					'type'     => 'array',
					'hidden'   => true,
					'maxItems' => 50,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'postType' => array(
								'type'     => 'string',
								'pattern'  => '^[a-z0-9_-]{1,20}$',
								'required' => true,
							),
							'type'     => array(
								'type'     => 'string',
								'enum'     => $usable( 'rule' ),
								'required' => true,
							),
							'subtype'  => array(
								'type'      => 'string',
								'maxLength' => 60,
							),
							'fields'   => $fields,
						),
					),
					'default'  => array(
						array(
							'postType' => 'post',
							'type'     => 'Article',
							'subtype'  => 'BlogPosting',
							'fields'   => array(),
						),
					),
				),
				'breadcrumbs'       => array(
					'type'        => 'boolean',
					'default'     => true,
					'title'       => __( 'Add breadcrumbs', 'liteforge-site-tools' ),
					'description' => __( 'Describes the path from the home page to each page.', 'liteforge-site-tools' ),
				),
				'faq'               => array(
					'type'        => 'string',
					'default'     => 'questions',
					'enum'        => array( 'questions', 'all', 'off' ),
					'enumNames'   => array( __( 'Items whose title ends in a question mark', 'liteforge-site-tools' ), __( 'Every accordion and details block', 'liteforge-site-tools' ), __( 'Do not look for questions', 'liteforge-site-tools' ) ),
					'title'       => __( 'Find questions and answers in accordions', 'liteforge-site-tools' ),
					'description' => __( 'Reads Kadence Accordion, Accordion and Details blocks in the page content. Google stopped showing FAQ rich results in May 2026, but the data stays valid.', 'liteforge-site-tools' ),
				),
				'replaceKadenceFaq' => array(
					'type'        => 'boolean',
					'default'     => false,
					'title'       => __( 'Take over FAQ data from Kadence Accordion', 'liteforge-site-tools' ),
					'description' => __( 'Kadence prints its own FAQ data when its FAQ schema option is on, so no second copy is added. Turn this on to replace the Kadence data and include the questions in the same graph as everything else.', 'liteforge-site-tools' ),
				),
				'ignoreProviders'   => array(
					'type'     => 'array',
					'hidden'   => true,
					'default'  => array(),
					'maxItems' => 20,
					'items'    => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9-]{1,40}$',
					),
				),
				'skipTypes'         => array(
					'type'        => 'array',
					'default'     => array(),
					'title'       => __( 'Never print these types', 'liteforge-site-tools' ),
					'description' => __( 'Use this when a tool that is not detected above already prints them.', 'liteforge-site-tools' ),
					'items'       => array(
						'type'      => 'string',
						'enum'      => array_keys( $types ),
						'enumNames' => $labels,
					),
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
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
		add_action( 'init', array( $this, 'register_meta' ), 99 );
		// Describing every type takes time that a visitor should not wait for. Only the REST API needs it.
		add_action( 'rest_api_init', array( $this, 'register_meta' ), 5 );
		add_action( 'rest_api_init', fn() => Rest::register( $this ) );
		// Kadence prints its FAQ script at priority 91, after it has collected every accordion.
		add_action( 'wp_head', array( $this, 'output' ), 90 );
		add_action( 'lfst_admin_assets', array( $this, 'admin_data' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
	}

	/**
	 * Saved settings.
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		return Settings::get( $this );
	}

	/**
	 * Cleans this module's settings before they are saved.
	 *
	 * @param mixed  $clean  Validated settings, or an error from another filter.
	 * @param Module $module Module being saved.
	 * @return mixed
	 */
	public function sanitize( $clean, Module $module ) {
		return $module instanceof self && is_array( $clean ) ? self::clean_settings( $clean ) : $clean;
	}

	/**
	 * Removes unknown fields, unknown subtypes and repeated identifiers.
	 *
	 * @param array<string, mixed> $settings Settings that match the schema.
	 * @return array<string, mixed>
	 */
	public static function clean_settings( array $settings ): array {
		$types    = Fields::rules()['types'];
		$entities = array();
		foreach ( $settings['entities'] as $entity ) {
			// These names always point to the first site item, this website and this page.
			if ( isset( $entities[ $entity['id'] ] ) || in_array( $entity['id'], array( 'identity', 'website', 'webpage' ), true ) ) {
				$entity['id'] = strtolower( $entity['type'] ) . '-' . substr( md5( $entity['id'] . count( $entities ) ), 0, 6 );
			}
			$entity['fields']           = Fields::clean( $types[ $entity['type'] ]['fields'], $entity['fields'] ?? array() );
			$entity['subtype']          = self::clean_subtype( $entity['type'], $entity['subtype'] ?? '' );
			$entity['scope']          ??= 'front';
			$entities[ $entity['id'] ]  = $entity;
		}
		$settings['entities'] = array_values( $entities );
		$settings['website']  = Fields::clean( $types['WebSite']['fields'], $settings['website'] );
		foreach ( $settings['rules'] as $index => $rule ) {
			$settings['rules'][ $index ]['fields']  = Fields::clean( $types[ $rule['type'] ]['fields'], $rule['fields'] ?? array() );
			$settings['rules'][ $index ]['subtype'] = self::clean_subtype( $rule['type'], $rule['subtype'] ?? '' );
		}
		return $settings;
	}

	/**
	 * Keeps a subtype only if the rules table lists it.
	 *
	 * @param string $type    Type key.
	 * @param string $subtype Requested subtype.
	 * @return string
	 */
	private static function clean_subtype( string $type, string $subtype ): string {
		return in_array( $subtype, Fields::rules()['types'][ $type ]['subtypes'] ?? array(), true ) ? $subtype : '';
	}

	/**
	 * JSON schema for page overrides.
	 *
	 * @return array<string, mixed>
	 */
	public static function override_schema(): array {
		$types = array();
		foreach ( Fields::rules()['types'] as $key => $type ) {
			if ( in_array( 'page', $type['use'], true ) ) {
				$types[ $key ] = array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'mode'    => array(
							'type' => 'string',
							'enum' => array( '', 'on', 'off' ),
						),
						'subtype' => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), $type['subtypes'] ?? array() ),
						),
						'fields'  => Fields::json_schema(),
					),
				);
			}
		}
		return array(
			'type'                 => 'object',
			'context'              => array( 'edit' ),
			'additionalProperties' => false,
			'properties'           => $types,
		);
	}

	/**
	 * Cleans page overrides and drops the empty ones.
	 *
	 * @param mixed $value Overrides keyed by type.
	 * @return array<string, array<string, mixed>>
	 */
	public static function clean_override( $value ): array {
		$types = Fields::rules()['types'];
		$clean = array();
		foreach ( is_array( $value ) ? $value : array() as $type => $item ) {
			if ( ! isset( $types[ $type ] ) || ! is_array( $item ) || ! in_array( 'page', $types[ $type ]['use'], true ) ) {
				continue;
			}
			$item = array_filter(
				array(
					'mode'    => in_array( $item['mode'] ?? '', array( 'on', 'off' ), true ) ? $item['mode'] : '',
					'subtype' => self::clean_subtype( $type, is_string( $item['subtype'] ?? '' ) ? $item['subtype'] ?? '' : '' ),
					'fields'  => Fields::clean( $types[ $type ]['fields'], $item['fields'] ?? array() ),
				)
			);
			if ( $item ) {
				$clean[ $type ] = $item;
			}
		}
		return $clean;
	}

	/**
	 * Saved overrides for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array<string, mixed>>
	 */
	public static function override( int $post_id ): array {
		$value = get_post_meta( $post_id, self::META, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Post types that have public pages.
	 *
	 * @return array<string, string> Post type name mapped to its label.
	 */
	public static function post_types(): array {
		$types = array_filter( get_post_types( array( 'public' => true ), 'objects' ), static fn( $type ) => 'attachment' !== $type->name && is_post_type_viewable( $type ) );
		return array_map( static fn( $type ) => $type->labels->singular_name, $types );
	}

	/**
	 * Registers the page overrides as protected post meta.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		$rest = doing_action( 'rest_api_init' ) ? array( 'schema' => self::override_schema() ) : false;
		foreach ( array_keys( self::post_types() ) as $post_type ) {
			register_post_meta(
				$post_type,
				self::META,
				array(
					'type'              => 'object',
					'single'            => true,
					'default'           => array(),
					'sanitize_callback' => array( self::class, 'clean_override' ),
					'auth_callback'     => static fn( $allowed, $key, $post_id, $user_id ) => user_can( $user_id, 'edit_post', $post_id ),
					'show_in_rest'      => $rest,
				)
			);
		}
	}

	/**
	 * Prints the graph in the page head.
	 *
	 * @return void
	 */
	public function output(): void {
		$context = Context::from_query();
		if ( ! $context ) {
			return;
		}
		$settings = $this->settings();
		$result   = ( new Builder( $context, $settings, $context->post ? self::override( $context->post->ID ) : array() ) )->build();
		if ( ! $result['nodes'] ) {
			return;
		}
		if ( $settings['replaceKadenceFaq'] && 'printed' === ( $result['states']['FAQPage'] ?? '' ) ) {
			add_filter( 'kadence_blocks_print_faq_schema', '__return_false' );
		}
		wp_print_inline_script_tag(
			Graph::encode( $result['nodes'] ),
			array(
				'type'  => 'application/ld+json',
				'class' => 'lfst-schema',
			)
		);
	}

	/**
	 * Data shared by the admin panel and the editor panel.
	 *
	 * @return array<string, mixed>
	 */
	private function script_data(): array {
		$rules = Fields::rules();
		return array(
			'types'     => $rules['types'],
			'checked'   => wp_date( get_option( 'date_format' ), strtotime( $rules['checked'] . ' 12:00 UTC' ) ),
			'source'    => $rules['source'],
			'bindings'  => Bindings::all(),
			'postTypes' => self::post_types(),
			'entities'  => array_map(
				static fn( $entity ) => array(
					'id'   => $entity['id'],
					'type' => $entity['type'],
				),
				$this->settings()['entities']
			),
			'rules'     => array_map(
				static fn( $rule ) => array(
					'postType' => $rule['postType'],
					'type'     => $rule['type'],
					'subtype'  => $rule['subtype'],
					'fields'   => (object) $rule['fields'],
				),
				$this->settings()['rules']
			),
		);
	}

	/**
	 * Adds data for the settings panel.
	 *
	 * @return void
	 */
	public function admin_data(): void {
		wp_enqueue_media();
		wp_add_inline_script( 'lfst-schema-admin', 'window.lfstSchema = ' . wp_json_encode( $this->script_data(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Loads the document panel in the post editor.
	 *
	 * @return void
	 */
	public function editor_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! isset( self::post_types()[ $screen->post_type ] ) || ! file_exists( LFST_DIR . 'build/schema-editor/index.js' ) ) {
			return;
		}
		Admin::enqueue( 'schema-editor' );
		wp_add_inline_script( 'lfst-schema-editor', 'window.lfstSchema = ' . wp_json_encode( $this->script_data(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}
}
