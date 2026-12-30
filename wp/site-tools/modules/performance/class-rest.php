<?php
/**
 * REST routes of the Speed screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Starts page checks, reads results and receives measurements from visits.
 */
final class Rest {

	private const LARGEST_BODY = 1000;

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$id      = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => '^[a-f0-9]{16}$',
		);
		$url     = array(
			'type'      => 'string',
			'required'  => true,
			'minLength' => 1,
			'maxLength' => 2000,
		);
		$page    = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => Page::PATTERN,
		);
		$devices = array( 'phone', 'desktop' );
		self::route( '/start', 'POST', 'start', array( 'url' => $url ) );
		self::route( '/facts', 'GET', 'facts', array( 'id' => $id ) );
		self::route( '/server', 'GET', 'server' );
		self::route( '/checks', 'GET', 'checks' );
		self::route(
			'/checks',
			'POST',
			'add_check',
			array(
				'url'     => $url,
				'page'    => $page,
				'device'  => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => $devices,
				),
				'runs'    => array(
					'type'     => 'integer',
					'required' => true,
					'enum'     => array( 1, 3 ),
				),
				'figures' => array(
					'type'                 => 'object',
					'required'             => true,
					'properties'           => Checks::figures(),
					'additionalProperties' => false,
				),
			)
		);
		self::route( '/checks/delete', 'POST', 'delete_check', array( 'id' => $id ) );
		self::route(
			'/visits',
			'GET',
			'visits',
			array(
				'days'   => array(
					'type'    => 'integer',
					'default' => 7,
					'enum'    => array( 1, 7, Visits::DAYS ),
				),
				'device' => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array_merge( array( '' ), $devices ),
				),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/performance/visit',
			array(
				'methods'             => 'POST',
				// Visitors are not signed in. The callback checks the size, the origin and how many arrive.
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'add_visit' ),
				'args'                => array(
					'page'   => $page,
					'device' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => $devices,
					),
				) + self::metrics(),
			)
		);
	}

	/**
	 * Schema of the values a visit may send.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function metrics(): array {
		return array(
			'lcp' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 60000,
			),
			'inp' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 60000,
			),
			'cls' => array(
				'type'    => 'number',
				'minimum' => 0,
				'maximum' => 10,
			),
		);
	}

	/**
	 * Registers a route for administrators.
	 *
	 * @param string $path     Path below the feature.
	 * @param string $method   HTTP method.
	 * @param string $callback Method of this class.
	 * @param array  $args     Argument schema.
	 * @return void
	 */
	private static function route( string $path, string $method, string $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/performance' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'callback'            => array( self::class, $callback ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Prepares a check of one page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{id: string, probe: string, url: string}|\WP_Error
	 */
	public static function start( \WP_REST_Request $request ) {
		$url = Page::address( $request['url'] );
		if ( '' === $url ) {
			return new \WP_Error( 'lfst_not_this_site', __( 'Enter the address of a public page on this site, for example /contact/.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$probe = Probe::create( $url );
		return array(
			'id'    => $probe['id'],
			'probe' => $probe['url'],
			'url'   => $url,
		);
	}

	/**
	 * What the server measured while it built the tested page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function facts( \WP_REST_Request $request ) {
		$result = Probe::result( $request['id'] );
		if ( ! $result ) {
			return new \WP_Error( 'lfst_no_facts', __( 'WordPress did not measure this page. A cache may have answered instead, or the page stopped with an error.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		return $result + array(
			'about'    => Page::describe( $result['page'] ),
			'preloads' => Fixes::preloads( $result['page'] ),
		);
	}

	/**
	 * Facts about the server.
	 *
	 * @return array<string, mixed>
	 */
	public static function server(): array {
		return Server::facts();
	}

	/**
	 * Earlier checks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function checks(): array {
		return Checks::all();
	}

	/**
	 * Stores the figures of a check.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function add_check( \WP_REST_Request $request ) {
		$url = Page::address( $request['url'] );
		if ( '' === $url ) {
			return new \WP_Error( 'lfst_not_this_site', __( 'Enter the address of a public page on this site, for example /contact/.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		Checks::add( $url, $request['page'], $request['device'], $request['runs'], $request['figures'] );
		return Checks::all();
	}

	/**
	 * Deletes a check.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function delete_check( \WP_REST_Request $request ) {
		if ( ! Checks::delete( $request['id'] ) ) {
			return new \WP_Error( 'lfst_check_gone', __( 'This check no longer exists. Reload this screen.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		return Checks::all();
	}

	/**
	 * Figures from real visits.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public static function visits( \WP_REST_Request $request ): array {
		return Visits::report( $request['days'], $request['device'] );
	}

	/**
	 * Receives the measurements of one visit.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function add_visit( \WP_REST_Request $request ) {
		if ( ! Performance::settings()['visits'] ) {
			return new \WP_Error( 'lfst_visits_off', __( 'Measuring visits is switched off.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		$body   = strlen( $request->get_body() ) <= self::LARGEST_BODY ? $request->get_json_params() : null;
		$origin = (string) $request->get_header( 'origin' );
		// Sites without pretty addresses pass the route itself in the query.
		$query  = array_diff_key( $request->get_query_params(), array( 'rest_route' => '' ) );
		$own    = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
		if ( ! is_array( $body ) || $query || array_diff_key( $body, self::metrics() + array_flip( array( 'page', 'device' ) ) ) || ! array_intersect_key( $body, self::metrics() ) ) {
			return new \WP_Error( 'lfst_bad_visit', __( 'These are not measurements of a visit.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		if ( '' !== $origin && ! in_array( wp_parse_url( $origin, PHP_URL_HOST ), $own, true ) ) {
			return new \WP_Error( 'lfst_foreign_visit', __( 'Measurements are accepted only from pages of this site.', 'liteforge-site-tools' ), array( 'status' => 403 ) );
		}
		if ( Visits::too_many() ) {
			return new \WP_Error( 'lfst_too_many_visits', __( 'Too many measurements at the moment.', 'liteforge-site-tools' ), array( 'status' => 429 ) );
		}
		if ( ! Page::exists( $request['page'] ) ) {
			return new \WP_Error( 'lfst_bad_visit', __( 'These are not measurements of a visit.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$values = array();
		foreach ( array_keys( self::metrics() ) as $metric ) {
			if ( isset( $body[ $metric ] ) ) {
				$values[ $metric ] = $request[ $metric ];
			}
		}
		Visits::add( $request['page'], $request['device'], $values );
		return new \WP_REST_Response( null, 204 );
	}
}
