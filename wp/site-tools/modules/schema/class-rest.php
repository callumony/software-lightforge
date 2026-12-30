<?php
/**
 * Preview endpoint.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and checks a graph from saved or unsaved values without storing anything.
 */
final class Rest {

	/**
	 * Registers the route.
	 *
	 * @param Schema_Module $module Module instance.
	 * @return void
	 */
	public static function register( Schema_Module $module ): void {
		$text     = array(
			'type'      => 'string',
			'maxLength' => 1000000,
		);
		$settings = array( 'type' => 'object' ) + $module->schema();

		$settings['additionalProperties'] = false;
		register_rest_route(
			'liteforge/v1',
			'/schema/preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( self::class, 'permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => self::preview( $request, $module ),
				'args'                => array(
					'post'       => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'settings'   => $settings,
					'override'   => Schema_Module::override_schema(),
					'title'      => array( 'maxLength' => 2000 ) + $text,
					'excerpt'    => array( 'maxLength' => 20000 ) + $text,
					'content'    => $text,
					'image'      => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'pageText'   => $text,
					'otherTypes' => array(
						'type'     => 'array',
						'maxItems' => 100,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'type'   => array(
									'type'      => 'string',
									'maxLength' => 100,
								),
								'source' => array(
									'type'      => 'string',
									'maxLength' => 200,
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Allows editors of a post to preview it, and administrators to preview unsaved settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function permission( \WP_REST_Request $request ) {
		$post = (int) $request['post'];
		if ( ( ! $post || null !== $request['settings'] ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'lfst_schema_forbidden', __( 'You are not allowed to preview site-wide structured data.', 'liteforge-site-tools' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( $post && ! current_user_can( 'edit_post', $post ) ) {
			return new \WP_Error( 'lfst_schema_forbidden', __( 'You are not allowed to edit this page.', 'liteforge-site-tools' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Builds the preview.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param Schema_Module    $module  Module instance.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function preview( \WP_REST_Request $request, Schema_Module $module ) {
		$settings = $module->settings();
		if ( is_array( $request['settings'] ) ) {
			$settings = Schema_Module::clean_settings( array_merge( $settings, $request['settings'] ) );
		}
		$override = array();
		$drafts   = null;
		if ( $request['post'] ) {
			$post = get_post( (int) $request['post'] );
			if ( ! $post ) {
				return new \WP_Error( 'lfst_schema_not_found', __( 'This page no longer exists.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
			}
			// A copy, so unsaved text never reaches the object cache.
			$post = clone $post;
			foreach ( array( 'title', 'excerpt', 'content' ) as $field ) {
				if ( null !== $request[ $field ] ) {
					$post->{"post_$field"} = $request[ $field ];
				}
			}
			if ( null !== $request['image'] ) {
				$image  = (int) $request['image'];
				$drafts = static fn( $id, $thumb_post ) => $thumb_post && (int) $thumb_post->ID === $post->ID ? $image : $id;
				add_filter( 'post_thumbnail_id', $drafts, 10, 2 );
			}
			$context  = Context::from_post( $post );
			$override = is_array( $request['override'] ) ? Schema_Module::clean_override( $request['override'] ) : Schema_Module::override( $post->ID );
		} else {
			$context = Context::front();
			$override = $context->post ? Schema_Module::override( $context->post->ID ) : array();
		}
		$result = ( new Builder( $context, $settings, $override ) )->build();
		if ( $drafts ) {
			remove_filter( 'post_thumbnail_id', $drafts, 10 );
		}

		$issues = $result['issues'];
		$text   = $context->title;
		if ( $context->has_public_content() ) {
			$text .= ' ' . Faq::static_text( parse_blocks( $context->post->post_content ) );
		}
		$checked = null === $request['pageText'] ? 'content' : 'page';
		$issues  = array_merge( $issues, ( new Visibility( $text . "\n" . (string) $request['pageText'] ) )->check( $result['nodes'] ) );
		$issues  = array_merge( $issues, self::duplicates( $result['nodes'], $request['otherTypes'] ?? array() ) );

		return rest_ensure_response(
			array(
				'url'       => $context->url,
				'graph'     => $result['nodes'],
				'json'      => Graph::encode( $result['nodes'], true ),
				'issues'    => $issues,
				'owners'    => (object) $result['owners'],
				'states'    => (object) $result['states'],
				'providers' => (object) Providers::active( $context ),
				'checked'   => $checked,
			)
		);
	}

	/**
	 * Warns about types that another script on the page also outputs.
	 *
	 * @param array<int, array<string, mixed>>  $nodes  Items in this graph.
	 * @param array<int, array<string, string>> $others Types found in other scripts on the page.
	 * @return array<int, array<string, string>>
	 */
	private static function duplicates( array $nodes, array $others ): array {
		$ours   = array();
		$issues = array();
		foreach ( $nodes as $node ) {
			foreach ( (array) ( $node['@type'] ?? array() ) as $type ) {
				$ours[ self::family( (string) $type ) ] = true;
			}
		}
		foreach ( $others as $other ) {
			$family = self::family( $other['type'] ?? '' );
			if ( isset( $ours[ $family ] ) ) {
				unset( $ours[ $family ] );
				$issues[] = array(
					'level'   => 'warning',
					'code'    => 'duplicate',
					'type'    => $family,
					'field'   => '',
					/* translators: 1: structured data type, 2: description of a script. */
					'message' => sprintf( __( 'Another script on this page also outputs %1$s (%2$s). Turn one of them off.', 'liteforge-site-tools' ), sanitize_text_field( $other['type'] ), sanitize_text_field( $other['source'] ?? '' ) ?: __( 'unnamed script', 'liteforge-site-tools' ) ),
				);
			}
		}
		return $issues;
	}

	/**
	 * Type key that a specific type belongs to, such as Article for BlogPosting.
	 *
	 * @param string $type Structured data type.
	 * @return string
	 */
	private static function family( string $type ): string {
		foreach ( Fields::rules()['types'] as $key => $rule ) {
			if ( $key === $type || in_array( $type, $rule['subtypes'] ?? array(), true ) ) {
				return $key;
			}
		}
		return $type;
	}
}
