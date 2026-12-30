<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Proofread;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the editor panel and the settings screen. They carry words and results. The check itself runs in the browser.
 */
final class Api {

	/** Pages sent to the browser at a time. */
	private const BATCH = 5;

	/**
	 * Registers one route.
	 *
	 * @param string               $path       Path below /proofread.
	 * @param string               $methods    HTTP method.
	 * @param string               $callback   Method of this class.
	 * @param callable             $permission Permission callback.
	 * @param array<string, mixed> $args       Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $methods, string $callback, callable $permission, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/proofread' . $path,
			array(
				'methods'             => $methods,
				'permission_callback' => $permission,
				'callback'            => array( self::class, $callback ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Registers all routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$owner  = static fn(): bool => current_user_can( 'manage_options' );
		$author = static fn( \WP_REST_Request $request ): bool => current_user_can( 'edit_post', (int) $request['post'] ) && in_array( get_post_type( (int) $request['post'] ), Proofread::types(), true );
		$editor = array( Proofread::class, 'can_manage' );
		$post   = array(
			'post' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
		$words  = array(
			'type'     => 'array',
			'default'  => array(),
			'maxItems' => Dictionary::MAX_WORDS,
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
		);
		$text   = array( 'type' => 'string' );
		self::route( '/context', 'GET', 'context', $author, $post );
		self::route( '/words', 'GET', 'words', $owner );
		self::route(
			'/words',
			'POST',
			'change_words',
			$editor,
			array(
				'add'    => $words,
				'remove' => $words,
			)
		);
		self::route(
			'/rules',
			'POST',
			'ignore_rule',
			$editor,
			array(
				'rule'    => array(
					'type'     => 'string',
					'required' => true,
					'pattern'  => '^[A-Za-z0-9_-]{1,80}$',
				),
				'ignored' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);
		self::route(
			'/ignore',
			'POST',
			'ignore',
			$author,
			$post + array(
				'key' => array(
					'description' => __( 'Finding to ignore on this page. Empty to show all ignored findings again.', 'liteforge-site-tools' ),
					'type'        => 'string',
					'required'    => true,
					'pattern'     => '^[0-9a-z]{0,32}$',
				),
			)
		);
		self::route(
			'/result',
			'POST',
			'result',
			$author,
			$post + array(
				'hash'    => array(
					'description' => __( 'Version of a saved text, as given by the list of published content.', 'liteforge-site-tools' ),
					'type'        => 'string',
					'pattern'     => '^[0-9a-f]{32}$',
				),
				'title'   => $text,
				'excerpt' => $text,
				'content' => $text,
				'count'   => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 0,
				),
				'issues'  => array(
					'type'     => 'array',
					'default'  => array(),
					'maxItems' => 25,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'message' => $text,
							'target'  => array(
								'type' => 'string',
								'enum' => array( '', 'title', 'excerpt' ),
							),
							'block'   => array(
								'type'     => 'array',
								'maxItems' => 50,
								'items'    => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							),
						),
					),
				),
			)
		);
		self::route(
			'/content',
			'GET',
			'content',
			$owner,
			array(
				'after' => array(
					'description' => __( 'Identifier of the last page that was received.', 'liteforge-site-tools' ),
					'type'        => 'integer',
					'default'     => 0,
					'minimum'     => 0,
				),
			)
		);
	}

	/**
	 * Settings, words and ignored findings for one page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function context( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = (int) $request['post'];
		return new \WP_REST_Response(
			array(
				'options' => Proofread::options( $post_id ) + array( 'words' => self::all_words() ),
				'ignored' => Dictionary::ignored( $post_id ),
			)
		);
	}

	/**
	 * Every word that counts as correct on this site.
	 *
	 * @return string[]
	 */
	private static function all_words(): array {
		return array_values( array_unique( array( ...Dictionary::words(), ...Dictionary::known() ) ) );
	}

	/**
	 * Dictionary and ignored rules for the settings screen.
	 *
	 * @return \WP_REST_Response
	 */
	public static function words(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'words'   => Dictionary::words(),
				'known'   => Dictionary::known(),
				'options' => Proofread::options(),
			)
		);
	}

	/**
	 * Adds and removes words.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function change_words( \WP_REST_Request $request ): \WP_REST_Response {
		Dictionary::remove( $request['remove'] );
		$result = Dictionary::add( $request['add'] );
		return new \WP_REST_Response( $result + array( 'words' => Dictionary::words() ) );
	}

	/**
	 * Ignores a rule on the whole site, or uses it again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function ignore_rule( \WP_REST_Request $request ): \WP_REST_Response {
		Dictionary::ignore_rule( $request['rule'], $request['ignored'] );
		return new \WP_REST_Response( array( 'ignoredRules' => Dictionary::ignored_rules() ) );
	}

	/**
	 * Ignores one finding on a page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function ignore( \WP_REST_Request $request ): \WP_REST_Response {
		Dictionary::ignore( (int) $request['post'], $request['key'] );
		return new \WP_REST_Response( array( 'ignored' => Dictionary::ignored( (int) $request['post'] ) ) );
	}

	/**
	 * Stores a result for the publishing checks.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function result( \WP_REST_Request $request ): \WP_REST_Response {
		$post = get_post( (int) $request['post'] );
		$hash = $request['hash'];
		if ( null === $hash ) {
			$content = $request['content'] ?? $post->post_content;
			if ( isset( $request['content'] ) && ! current_user_can( 'unfiltered_html' ) ) {
				// WordPress will remove the same tags when it saves, and the publishing checks do so before they read.
				$content = wp_kses_post( $content );
			}
			$hash = Publishing_Check::hash( $request['title'] ?? $post->post_title, $request['excerpt'] ?? $post->post_excerpt, $content );
		}
		Publishing_Check::store( $post->ID, $hash, $request['count'], $request['issues'] );
		return new \WP_REST_Response( array( 'stored' => true ) );
	}

	/**
	 * Published pages with their text, a few at a time, for the check of the whole site.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function content( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$types  = Proofread::types();
		$places = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- WP_Query cannot continue after an identifier. $places holds only placeholders, one for each type.
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$places} ) AND ID > %d ORDER BY ID LIMIT %d", array( ...$types, $request['after'], self::BATCH ) ) );
		$total = $request['after'] ? null : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$places} )", $types ) );
		// phpcs:enable
		$items = array();
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$type    = get_post_type_object( $post->post_type );
			$items[] = array(
				'id'      => $id,
				'type'    => $post->post_type,
				'label'   => $type ? $type->labels->singular_name : $post->post_type,
				'title'   => $post->post_title,
				'excerpt' => $post->post_excerpt,
				'content' => has_blocks( $post ) ? $post->post_content : wpautop( $post->post_content ),
				'edit'    => add_query_arg( 'lfst-proofread', '1', (string) get_edit_post_link( $id, 'raw' ) ),
				'hash'    => Publishing_Check::hash( $post->post_title, $post->post_excerpt, $post->post_content ),
				'variant' => Proofread::variant( $id ),
				'ignored' => Dictionary::ignored( $id ),
			);
		}
		$answer = array(
			'items' => $items,
			'last'  => $ids ? (int) end( $ids ) : 0,
			'done'  => count( $ids ) < self::BATCH,
			'read'  => count( $ids ),
		);
		if ( null !== $total ) {
			$answer['total']   = $total;
			$answer['options'] = Proofread::options() + array( 'words' => self::all_words() );
		}
		return new \WP_REST_Response( $answer );
	}
}
