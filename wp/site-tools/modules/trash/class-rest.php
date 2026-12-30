<?php
/**
 * REST routes of the Trash screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, restores and deletes. Opening the screen needs edit_posts; every item is then checked on its own.
 */
final class Rest {

	private const KEY = '^(post|comment|record)-[1-9][0-9]{0,18}$';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$items = array(
			'type'     => 'array',
			'required' => true,
			'minItems' => 1,
			'maxItems' => 50,
			'items'    => array(
				'type'    => 'string',
				'pattern' => self::KEY,
			),
		);
		$type  = array(
			'type'    => 'string',
			'default' => '',
			'pattern' => '^$|^[a-z]+:[A-Za-z0-9_.-]{1,64}$',
		);
		self::route(
			'',
			'GET',
			'index',
			array(
				'type'     => $type,
				'search'   => array(
					'type'      => 'string',
					'default'   => '',
					'maxLength' => 100,
				),
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 20,
					'minimum' => 1,
					'maximum' => 50,
				),
			)
		);
		self::route( '/preview', 'GET', 'preview', array( 'items' => $items ) );
		self::route(
			'/restore',
			'POST',
			'restore',
			array(
				'items'  => $items,
				'accept' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route(
			'/delete',
			'POST',
			'delete',
			array(
				'items'     => $items,
				'uninstall' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route(
			'/empty',
			'POST',
			'empty',
			array(
				'type'   => $type,
				'before' => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 1,
				),
				'skip'   => array(
					'required' => false,
					'default'  => array(),
					'minItems' => 0,
					'maxItems' => 500,
				) + $items,
			)
		);
	}

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /trash.
	 * @param string               $method   HTTP method.
	 * @param string               $callback Method of this class.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $method, string $callback, array $args ): void {
		foreach ( $args as &$arg ) {
			$arg += array(
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'rest_sanitize_request_arg',
			);
		}
		register_rest_route(
			'liteforge/v1',
			'/trash' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'callback'            => array( self::class, $callback ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Lists the bin.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function index( \WP_REST_Request $request ): \WP_REST_Response {
		Bin::recover();
		$settings = Trash::settings();
		$problem  = $settings['packages'] && Packages::can_type( 'plugin' ) ? Files::available( WP_PLUGIN_DIR ) : true;
		$args     = array(
			'type'   => $request['type'],
			'search' => $request['search'],
		);
		return new \WP_REST_Response(
			Bin::page( $args, $request['page'], $request['per_page'] ) + array(
				'types'   => Bin::types(),
				'days'    => $settings['days'],
				'now'     => time(),
				'problem' => is_wp_error( $problem ) ? $problem->get_error_message() : '',
				'overdue' => Bin::overdue(),
			)
		);
	}

	/**
	 * Lists what permanent deletion would remove and keep.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function preview( \WP_REST_Request $request ): \WP_REST_Response {
		return self::each(
			$request,
			static function ( string $key ): array {
				$found = Bin::allowed( $key, 'delete' );
				if ( is_wp_error( $found ) ) {
					return array( 'error' => $found->get_error_message() );
				}
				return array( 'name' => $found[0]->describe( $found[1] )['name'] ) + $found[0]->preview( $found[1] ) + array( 'uninstall' => false );
			}
		);
	}

	/**
	 * Restores items.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function restore( \WP_REST_Request $request ): \WP_REST_Response {
		return self::each( $request, static fn( string $key ): array => Bin::restore( $key, $request['accept'] ) );
	}

	/**
	 * Permanently deletes items.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function delete( \WP_REST_Request $request ): \WP_REST_Response {
		return self::each( $request, static fn( string $key ): array => Bin::delete( $key, $request['uninstall'] ) );
	}

	/**
	 * Deletes the next batch of everything the user may delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function empty( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( Bin::empty_batch( $request['before'], $request['type'], $request['skip'] ) );
	}

	/**
	 * Runs a callback for each requested item and returns one result per item.
	 *
	 * @param \WP_REST_Request $request  Request.
	 * @param callable         $callback Receives the item identifier and returns an array.
	 * @return \WP_REST_Response
	 */
	private static function each( \WP_REST_Request $request, callable $callback ): \WP_REST_Response {
		return new \WP_REST_Response( array_map( static fn( string $key ): array => array( 'id' => $key ) + $callback( $key ), array_values( array_unique( $request['items'] ) ) ) );
	}
}
