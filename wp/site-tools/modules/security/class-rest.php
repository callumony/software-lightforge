<?php
/**
 * REST routes of the Security screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Runs scans, lists findings and checks protections. Administrators only; on a network, network administrators only.
 */
final class Rest {

	private const LEVELS   = array( 'critical', 'high', 'medium', 'low', 'info' );
	private const GROUPS   = array( 'malware', 'files', 'weak', 'leftover' );
	private const PER_PAGE = 25;

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$id = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => '^[a-f0-9]{32}$',
		);
		self::route( '/status', 'GET', 'status' );
		self::route(
			'/findings',
			'GET',
			'findings',
			array(
				'group'    => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array_merge( array( '' ), self::GROUPS ),
				),
				'severity' => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array_merge( array( '' ), self::LEVELS ),
				),
				'ignored'  => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
			)
		);
		self::route( '/scan/start', 'POST', 'start' );
		self::route( '/scan/step', 'POST', 'step' );
		self::route( '/scan/stop', 'POST', 'stop' );
		self::route(
			'/ignore',
			'POST',
			'ignore',
			array(
				'id'     => $id,
				'reason' => array(
					'type'              => 'string',
					'required'          => true,
					'maxLength'         => 300,
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		self::route( '/unignore', 'POST', 'unignore', array( 'id' => $id ) );
		self::route( '/check', 'POST', 'check' );
		self::route( '/unlock', 'POST', 'unlock', array( 'id' => $id ) );
	}

	/**
	 * Registers one route.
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
			'/security' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => array( Security::class, 'allowed' ),
				'callback'            => array( self::class, $callback ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Everything the screen shows except the findings.
	 *
	 * @return \WP_REST_Response
	 */
	public static function status(): \WP_REST_Response {
		$results = Scanner::results();
		$scan    = Scan::load();
		$ignored = Scanner::ignored();
		$counts  = array_fill_keys( self::LEVELS, 0 );
		$groups  = array_fill_keys( self::GROUPS, 0 );
		foreach ( array_diff_key( $results['found'], $ignored ) as $id => $finding ) {
			$item = Messages::describe( (string) $id, $finding );
			++$counts[ $item['severity'] ];
			++$groups[ $item['group'] ];
		}
		$checks = array();
		foreach ( $results['checks'] as $id => $check ) {
			$checks[] = Messages::check( (string) $id, $check );
		}
		$running = $scan && 'running' === $scan->state['status'];
		return rest_ensure_response(
			array(
				'running'  => $running,
				'progress' => $running ? $scan->state['progress'] : 0,
				'last'     => $scan ? $scan->state['status'] : '',
				'finished' => $results['finished'],
				'trigger'  => $results['trigger'],
				'counts'   => $counts,
				'groups'   => $groups,
				'ignored'  => count( array_intersect_key( $ignored, $results['found'] ) ),
				'omitted'  => array_sum( $results['more'] ),
				'checks'   => $checks,
				'next'     => (int) wp_next_scheduled( Scanner::DAILY ),
				'cronOff'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'server'   => self::server(),
				'locks'    => self::locks(),
				'editing'  => array(
					'constant' => ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ! wp_is_file_mod_allowed( 'capability_edit_themes' ),
				),
			)
		);
	}

	/**
	 * Web server, and the rules and state of each protection it has to enforce.
	 *
	 * @return array<string, mixed>
	 */
	private static function server(): array {
		$kind     = Server::kind();
		$results  = Server::results();
		$settings = Security::settings();
		$features = array();
		foreach ( Server::FEATURES as $feature ) {
			$features[ $feature ] = array(
				'state' => $settings[ $feature ] ? Messages::server( $results['states'][ $feature ] ?? '' ) : null,
				'works' => 'active' === ( $results['states'][ $feature ] ?? '' ),
				'rules' => Server::rules( $feature, $kind ),
			);
		}
		return array(
			'kind'     => $kind,
			'writes'   => 'apache' === $kind && Server::may_write(),
			'checked'  => $results['checked'],
			'features' => $features,
		);
	}

	/**
	 * Current sign-in locks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function locks(): array {
		$list = array();
		foreach ( Login::locks() as $key => $lock ) {
			$list[] = array( 'id' => (string) $key ) + $lock;
		}
		return $list;
	}

	/**
	 * One page of findings, most serious first.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function findings( \WP_REST_Request $request ): \WP_REST_Response {
		$found   = Scanner::results()['found'];
		$ignored = Scanner::ignored();
		$items   = array();
		foreach ( $request['ignored'] ? array_intersect_key( $found, $ignored ) : array_diff_key( $found, $ignored ) as $id => $finding ) {
			$item = Messages::describe( (string) $id, $finding );
			if ( ( '' === $request['group'] || $item['group'] === $request['group'] ) && ( '' === $request['severity'] || $item['severity'] === $request['severity'] ) ) {
				$item['ignored'] = isset( $ignored[ $id ] ) ? array(
					'reason' => $ignored[ $id ]['reason'],
					'by'     => get_the_author_meta( 'display_name', $ignored[ $id ]['user'] ),
					'time'   => $ignored[ $id ]['time'],
				) : null;
				$items[]         = $item;
			}
		}
		$rank = array_flip( self::LEVELS );
		usort( $items, static fn( $a, $b ) => array( $rank[ $a['severity'] ], $a['title'], $a['place'] ) <=> array( $rank[ $b['severity'] ], $b['title'], $b['place'] ) );
		return rest_ensure_response(
			array(
				'items' => array_slice( $items, ( $request['page'] - 1 ) * self::PER_PAGE, self::PER_PAGE ),
				'total' => count( $items ),
				'pages' => (int) ceil( count( $items ) / self::PER_PAGE ),
			)
		);
	}

	/**
	 * Starts a scan.
	 *
	 * @return \WP_REST_Response
	 */
	public static function start(): \WP_REST_Response {
		Scanner::start( 'manual' );
		return self::status();
	}

	/**
	 * Does a few seconds of work on the running scan.
	 *
	 * @return \WP_REST_Response
	 */
	public static function step(): \WP_REST_Response {
		Scanner::step();
		return self::status();
	}

	/**
	 * Stops the running scan.
	 *
	 * @return \WP_REST_Response
	 */
	public static function stop(): \WP_REST_Response {
		Scanner::stop();
		return self::status();
	}

	/**
	 * Ignores a finding and stores the reason.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function ignore( \WP_REST_Request $request ) {
		if ( mb_strlen( trim( $request['reason'] ) ) < 3 ) {
			return new \WP_Error( 'lfst_reason_missing', __( 'Write down why this is fine, so that you still know later.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		return Scanner::ignore( $request['id'], trim( $request['reason'] ) ) ? self::status() : self::unknown();
	}

	/**
	 * Shows an ignored finding again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function unignore( \WP_REST_Request $request ) {
		return Scanner::unignore( $request['id'] ) ? self::status() : self::unknown();
	}

	/**
	 * Applies the server rules again and checks them.
	 *
	 * @return \WP_REST_Response
	 */
	public static function check(): \WP_REST_Response {
		Server::sync();
		return self::status();
	}

	/**
	 * Ends a sign-in lock.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function unlock( \WP_REST_Request $request ): \WP_REST_Response {
		Login::unlock( $request['id'] );
		return self::status();
	}

	/**
	 * Error for a finding that no longer exists.
	 *
	 * @return \WP_Error
	 */
	private static function unknown(): \WP_Error {
		return new \WP_Error( 'lfst_finding_gone', __( 'This finding no longer exists. Reload this screen.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}
}
