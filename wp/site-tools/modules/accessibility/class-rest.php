<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the settings screen. All of them need the manage_options capability.
 */
final class Rest {

	private const PER_PAGE = 20;

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /accessibility.
	 * @param string               $methods  HTTP method.
	 * @param string               $callback Method of this class.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $methods, string $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/accessibility' . $path,
			array(
				'methods'             => $methods,
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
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
	public static function register(): void {
		$target = array(
			'target' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 0,
			),
		);
		self::route(
			'/pages',
			'GET',
			'pages',
			array(
				'search' => array(
					'type'      => 'string',
					'default'   => '',
					'maxLength' => 200,
				),
				'state'  => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array( '', 'problems', 'reviews', 'changed' ),
				),
				'page'   => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
			)
		);
		self::route(
			'/next',
			'GET',
			'next',
			array(
				'after'   => array(
					'type'    => 'integer',
					'default' => -1,
					'minimum' => -1,
				),
				'changed' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route( '/results/(?P<target>\d+)', 'GET', 'result', $target );
		self::route(
			'/results/(?P<target>\d+)',
			'POST',
			'save',
			$target + array(
				'page'     => array(
					'description' => __( 'State of the page, as given in the checked page.', 'liteforge-site-tools' ),
					'type'        => 'string',
					'required'    => true,
					'pattern'     => '^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})?$',
				),
				'design'   => array(
					'description' => __( 'State of the design, as given in the checked page.', 'liteforge-site-tools' ),
					'type'        => 'string',
					'required'    => true,
					'pattern'     => '^[0-9a-f]{32}$',
				),
				'problems' => self::findings(),
				'reviews'  => self::findings(),
			)
		);
		self::route(
			'/results/(?P<target>\d+)/trouble',
			'POST',
			'trouble',
			$target + array(
				'trouble' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => Results::TROUBLES,
				),
			)
		);
		self::route( '/manual', 'GET', 'manual' );
		self::route(
			'/manual',
			'POST',
			'record',
			array(
				'id'    => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array_keys( Manual::items() ),
				),
				'state' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => Manual::STATES,
				),
				'note'  => array(
					'type'              => 'string',
					'default'           => '',
					'maxLength'         => 2000,
					'validate_callback' => 'rest_validate_request_arg',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			)
		);
		self::route( '/statement', 'GET', 'statement' );
		self::route( '/statement', 'POST', 'write_statement', Statement::schema() );
	}

	/**
	 * Schema of a list of findings.
	 *
	 * @return array<string, mixed>
	 */
	private static function findings(): array {
		$object = static fn( array $properties ): array => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array_map( static fn( array $property ): array => $property + array( 'required' => true ), $properties ),
		);
		$text   = static fn( int $length ): array => array(
			'type'      => 'string',
			'maxLength' => $length,
		);
		$match  = static fn( string $pattern ): array => array(
			'type'    => 'string',
			'pattern' => $pattern,
		);
		return array(
			'type'     => 'array',
			'required' => true,
			'maxItems' => 100,
			'items'    => $object(
				array(
					'rule'     => $match( '^[a-z0-9-]{1,60}$' ),
					'help'     => $text( 300 ),
					'impact'   => array(
						'type' => 'string',
						'enum' => array( 'critical', 'serious', 'moderate', 'minor', '' ),
					),
					'criteria' => array(
						'type'     => 'array',
						'maxItems' => 10,
						'items'    => $match( '^\d\.\d\.\d{1,2}$' ),
					),
					'total'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'items'    => array(
						'type'     => 'array',
						'maxItems' => 20,
						'items'    => $object(
							array(
								'selector' => $text( 500 ),
								'html'     => $text( 500 ),
								'block'    => $match( '^([a-z0-9-]+/[a-z0-9-]+)?$' ),
								'place'    => $match( '^((content|pattern|menu):\d{1,19}|(part|template):[^<>"\x00-\x1f]{1,200})?$' ),
								'widths'   => array(
									'type'     => 'array',
									'maxItems' => 2,
									'items'    => array(
										'type' => 'string',
										'enum' => array( 'desktop', 'phone' ),
									),
								),
								'contrast' => $match( '^(\d{1,2}(\.\d{1,2})?\|\d(\.\d)?\|#[0-9a-f]{3,8}\|#[0-9a-f]{3,8})?$' ),
							)
						),
					),
				)
			),
		);
	}

	/**
	 * Lists pages with the state of their last check.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function pages( \WP_REST_Request $request ): \WP_REST_Response {
		$found          = Pages::find( trim( $request['search'] ), $request['state'], $request['page'], self::PER_PAGE );
		$found['pages'] = (int) ceil( $found['total'] / self::PER_PAGE );
		return new \WP_REST_Response( $found );
	}

	/**
	 * Returns the next few pages to check.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function next( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( Pages::next( $request['after'], $request['changed'], self::PER_PAGE ) );
	}

	/**
	 * Error for a page that is gone, private or protected by a password.
	 *
	 * @return \WP_Error
	 */
	private static function missing(): \WP_Error {
		return new \WP_Error( 'lfst_accessibility_no_page', __( 'This page is no longer published. Reload the list.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}

	/**
	 * Returns the latest result of one page with explanations.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function result( \WP_REST_Request $request ) {
		$page = Pages::get( $request['target'] );
		if ( ! $page ) {
			return self::missing();
		}
		$found = Results::get( $request['target'] );
		return new \WP_REST_Response(
			array(
				'page'     => $page,
				'problems' => Rules::explain( $found['problems'] ?? array() ),
				'reviews'  => Rules::explain( $found['reviews'] ?? array() ),
			)
		);
	}

	/**
	 * Stores a finished check.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( \WP_REST_Request $request ) {
		if ( ! Pages::get( $request['target'] ) ) {
			return self::missing();
		}
		$stamps = array(
			'page'   => $request['page'],
			'design' => $request['design'],
		);
		$found  = array(
			'problems' => $request['problems'],
			'reviews'  => $request['reviews'],
		);
		if ( ! Results::save( $request['target'], $stamps, $found ) ) {
			return self::not_saved();
		}
		return new \WP_REST_Response( Pages::get( $request['target'] ) );
	}

	/**
	 * Records that a page could not be checked.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function trouble( \WP_REST_Request $request ) {
		if ( ! Pages::get( $request['target'] ) ) {
			return self::missing();
		}
		return Results::save_trouble( $request['target'], $request['trouble'] ) ? new \WP_REST_Response( Pages::get( $request['target'] ) ) : self::not_saved();
	}

	/**
	 * Error for a result that the database refused.
	 *
	 * @return \WP_Error
	 */
	private static function not_saved(): \WP_Error {
		return new \WP_Error( 'lfst_accessibility_not_saved', __( 'The result could not be saved. The database may be full or read-only. Ask your host.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
	}

	/**
	 * Returns the checks by hand.
	 *
	 * @return \WP_REST_Response
	 */
	public static function manual(): \WP_REST_Response {
		return new \WP_REST_Response( Manual::describe() );
	}

	/**
	 * Records one check by hand.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function record( \WP_REST_Request $request ): \WP_REST_Response {
		Manual::record( $request['id'], $request['state'], $request['note'] );
		return self::manual();
	}

	/**
	 * Returns the answers for the statement and its pages.
	 *
	 * @return \WP_REST_Response
	 */
	public static function statement(): \WP_REST_Response {
		return new \WP_REST_Response( Statement::describe() );
	}

	/**
	 * Saves the answers and writes the unpublished page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function write_statement( \WP_REST_Request $request ) {
		$done = Statement::write( $request->get_params() );
		return is_wp_error( $done ) ? $done : new \WP_REST_Response( array( 'done' => $done ) + Statement::describe() );
	}
}
