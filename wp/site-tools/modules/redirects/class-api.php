<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the redirects screen. Every route needs the manage_options capability.
 */
final class Api {

	private const PER_PAGE  = 25;
	private const NAMESPACE = 'liteforge/v1';

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /redirects.
	 * @param string               $methods  HTTP method.
	 * @param string               $callback Method of this class.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $methods, string $callback, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			'/redirects' . $path,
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
	public static function register_routes(): void {
		$text   = static fn( int $length, string $value = '' ): array => array(
			'type'      => 'string',
			'default'   => $value,
			'maxLength' => $length,
		);
		$choice = static fn( array $values ): array => array(
			'type'    => 'string',
			'default' => $values[0],
			'enum'    => $values,
		);
		$flag   = static fn( bool $value ): array => array(
			'type'    => 'boolean',
			'default' => $value,
		);
		$ids    = array(
			'type'     => 'array',
			'maxItems' => 200,
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$page   = array(
			'type'    => 'integer',
			'default' => 1,
			'minimum' => 1,
		);
		$rule   = array(
			'kind'        => $choice( Rule::KINDS ),
			'source'      => array( 'required' => true ) + $text( 2000 ),
			'target'      => $text( 4000 ),
			'postId'      => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
			),
			'status'      => array(
				'type'    => 'integer',
				'default' => 301,
				'enum'    => Rule::STATUSES,
			),
			'query'       => $choice( Rule::QUERIES ),
			'ignoreSlash' => $flag( true ),
			'ignoreCase'  => $flag( true ),
			'enabled'     => $flag( true ),
			'force'       => $flag( false ),
			'retarget'    => $flag( false ),
			'remove'      => array( 'default' => array() ) + $ids,
		);
		self::route(
			'',
			'GET',
			'index',
			array(
				'search'  => $text( 200 ),
				'kind'    => $choice( array_merge( array( '' ), Rule::KINDS ) ),
				'origin'  => $choice( array( '', 'manual', 'auto', 'import', 'setup' ) ),
				'state'   => $choice( array( '', 'off', 'unused', 'broken' ) ),
				'orderby' => $choice( array( 'recent', 'hits' ) ),
				'page'    => $page,
			)
		);
		self::route( '', 'POST', 'save', $rule );
		self::route( '/(?P<id>\d+)', 'POST', 'save', $rule );
		self::route(
			'/bulk',
			'POST',
			'bulk',
			array(
				'action' => array( 'required' => true ) + $choice( array( 'delete', 'enable', 'disable' ) ),
				'ids'    => array(
					'required' => true,
					'minItems' => 1,
				) + $ids,
			)
		);
		self::route( '/test', 'GET', 'test', array( 'address' => array( 'required' => true ) + $text( 2000 ) ) );
		self::route(
			'/import',
			'POST',
			'import',
			array(
				'csv'     => array(
					'type'     => 'string',
					'required' => true,
				),
				'replace' => $flag( false ),
				'commit'  => $flag( false ),
			)
		);
		self::route(
			'/missing',
			'GET',
			'missing',
			array(
				'search'  => $text( 200 ),
				'orderby' => $choice( array( 'hits', 'recent' ) ),
				'page'    => $page,
			)
		);
		self::route( '/missing', 'DELETE', 'delete_missing' );
		self::route( '/missing/(?P<id>[1-9]\d*)', 'DELETE', 'delete_missing' );
		self::route( '/offers', 'GET', 'offers' );
		self::route( '/offers/(?P<id>\d+)', 'DELETE', 'dismiss_offer' );
	}

	/**
	 * Describes a redirect for the screen.
	 *
	 * @param Rule $rule Redirect.
	 * @return array<string, mixed>
	 */
	private static function describe( Rule $rule ): array {
		$url     = 410 === $rule->status || $rule->captures() ? '' : (string) $rule->resolve( array(), '' );
		$problem = '';
		if ( $rule->post_id && '' === $url && 410 !== $rule->status ) {
			$problem = get_post( $rule->post_id ) ? __( 'Not working: the target page is not published.', 'liteforge-site-tools' ) : __( 'Not working: the target page was deleted.', 'liteforge-site-tools' );
		} elseif ( $rule->enabled && 'exact' === $rule->kind ) {
			$next = '' === $url ? null : Path::local( $url );
			$page = Live::at( $rule->path(), $rule->query() );
			if ( $next && Matcher::state( $next['path'], $next['query'] ) === Matcher::state( $rule->path(), $rule->query() ) ) {
				$problem = __( 'Not used: the new address is the same as the old one.', 'liteforge-site-tools' );
			} elseif ( $page ) {
				/* translators: %s: page title. */
				$problem = sprintf( __( 'Hides a page: %s.', 'liteforge-site-tools' ), $page['title'] );
			}
		}
		return array(
			'id'          => $rule->id,
			'kind'        => $rule->kind,
			'source'      => $rule->shown_source(),
			'target'      => $rule->shown_target(),
			'targetUrl'   => $url,
			'postId'      => $rule->post_id,
			'postTitle'   => $rule->post_id ? html_entity_decode( wp_strip_all_tags( get_the_title( $rule->post_id ) ), ENT_QUOTES, 'UTF-8' ) : '',
			'external'    => preg_match( '#^https?://([^/]+)#', $rule->target, $m ) ? $m[1] : '',
			'status'      => $rule->status,
			'query'       => $rule->query_mode,
			'ignoreSlash' => $rule->ignore_slash,
			'ignoreCase'  => $rule->ignore_case,
			'enabled'     => $rule->enabled,
			'origin'      => $rule->origin,
			'hits'        => $rule->hits,
			'lastUsed'    => '' === $rule->last_used ? '' : self::date( $rule->last_used ),
			'problem'     => $problem,
		);
	}

	/**
	 * Formats a UTC date in the site's time zone.
	 *
	 * @param string $date UTC date and time.
	 * @return string
	 */
	private static function date( string $date ): string {
		return get_date_from_gmt( $date, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	/**
	 * Lists redirects.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function index( \WP_REST_Request $request ): \WP_REST_Response {
		$found = Store::find( array_intersect_key( $request->get_params(), array_flip( array( 'search', 'kind', 'origin', 'state', 'orderby' ) ) ), self::PER_PAGE, ( $request['page'] - 1 ) * self::PER_PAGE );
		Live::prime( array_map( static fn( Rule $rule ): string => 'exact' === $rule->kind ? $rule->path() : '', $found['rules'] ) );
		_prime_post_caches( array_filter( array_map( static fn( Rule $rule ): int => (int) $rule->post_id, $found['rules'] ) ), false, false );
		return new \WP_REST_Response(
			array(
				'items' => array_map( array( self::class, 'describe' ), $found['rules'] ),
				'total' => $found['total'],
				'pages' => (int) ceil( $found['total'] / self::PER_PAGE ),
			)
		);
	}

	/**
	 * Adds or changes a redirect. Problems are returned with status 409 and a list of issues, see Checker. Warnings
	 * stop the save until force is set; errors always do.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( \WP_REST_Request $request ) {
		$id  = (int) ( $request->get_url_params()['id'] ?? 0 );
		$old = $id ? Store::get( $id ) : null;
		if ( $id && ! $old ) {
			return self::gone();
		}
		$rule = Rule::make(
			array(
				'kind'         => $request['kind'],
				'source'       => $request['source'],
				'target'       => $request['target'],
				'post_id'      => $request['postId'],
				'status'       => $request['status'],
				'query_mode'   => $request['query'],
				'ignore_slash' => $request['ignoreSlash'],
				'ignore_case'  => $request['ignoreCase'],
				'enabled'      => $request['enabled'],
			)
		);
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$rule->id = $id;
		if ( $old ) {
			$rule->hits      = $old->hits;
			$rule->last_used = $old->last_used;
		}
		if ( ! $old && Store::count() >= Store::MAX_RULES ) {
			/* translators: %s: number. */
			return new \WP_Error( 'lfst_redirect_limit', sprintf( __( 'A site can have at most %s redirects. Use a wildcard to combine similar ones.', 'liteforge-site-tools' ), number_format_i18n( Store::MAX_RULES ) ), array( 'status' => 400 ) );
		}
		if ( 'regex' === $rule->kind && ( ! $old || 'regex' !== $old->kind ) && Store::count( 'regex' ) >= Pattern::MAX_RULES ) {
			/* translators: %d: number. */
			return new \WP_Error( 'lfst_redirect_limit', sprintf( __( 'A site can have at most %d patterns.', 'liteforge-site-tools' ), Pattern::MAX_RULES ), array( 'status' => 400 ) );
		}
		$remove = array_diff( $request['remove'], array( $id ) );
		$others = array_values( array_filter( Store::all(), static fn( Rule $other ): bool => $other->id !== $id && ! in_array( $other->id, $remove, true ) ) );
		$issues = Checker::issues( $rule, $others );
		if ( $request['retarget'] ) {
			$issues = array_values( array_filter( $issues, static fn( array $issue ): bool => 'chain_before' !== $issue['code'] ) );
		}
		$errors = in_array( 'error', array_column( $issues, 'level' ), true );
		if ( $errors || ( $issues && ! $request['force'] ) ) {
			return new \WP_Error(
				'lfst_redirect_issues',
				$errors ? __( 'The redirect was not saved because it would not work.', 'liteforge-site-tools' ) : __( 'Check this before you save.', 'liteforge-site-tools' ),
				array(
					'status' => 409,
					'issues' => $issues,
				)
			);
		}
		Redirects::remove( $remove );
		$saved = $old ? Store::update( array( $rule ) ) : 1 === Store::insert( array( $rule ) );
		if ( ! $saved ) {
			return new \WP_Error( 'lfst_redirect_not_saved', __( 'The redirect could not be saved. Reload this screen and try again.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
		}
		if ( $request['retarget'] ) {
			$leading = Checker::leading_here( $rule, $others );
			foreach ( $leading as $other ) {
				$other->target  = $rule->target;
				$other->post_id = $rule->post_id;
			}
			Store::update( $leading );
		}
		Missing_Log::resolve( $rule );
		return new \WP_REST_Response( self::describe( $rule ), $old ? 200 : 201 );
	}

	/**
	 * Error for a redirect that was deleted in the meantime.
	 *
	 * @return \WP_Error
	 */
	private static function gone(): \WP_Error {
		return new \WP_Error( 'lfst_redirect_missing', __( 'That redirect no longer exists. Reload this screen.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}

	/**
	 * Deletes redirects or turns them on or off.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function bulk( \WP_REST_Request $request ) {
		$ids = array_unique( $request['ids'] );
		if ( 'delete' === $request['action'] ) {
			$done = Redirects::remove( $ids );
			return $done ? new \WP_REST_Response(
				array(
					'done'   => $done,
					'errors' => array(),
				)
			) : self::gone();
		}
		$rules = array_filter( array_map( array( Store::class, 'get' ), $ids ) );
		if ( ! $rules ) {
			return self::gone();
		}
		$errors = array();
		$all    = Store::all();
		foreach ( $rules as $i => $rule ) {
			$rule->enabled = 'enable' === $request['action'];
			$all           = array_merge( array_filter( $all, static fn( Rule $other ): bool => $other->id !== $rule->id ), array( $rule ) );
			$issue         = Checker::path_issue( $rule, new Memory_Source( $all ) );
			if ( $issue && 'error' === $issue['level'] ) {
				$errors[]      = $rule->label() . ': ' . $issue['message'];
				$rule->enabled = false;
				unset( $rules[ $i ] );
			}
		}
		Store::update( $rules );
		return new \WP_REST_Response(
			array(
				'done'   => count( $rules ),
				'errors' => $errors,
			)
		);
	}

	/**
	 * Shows what happens to an address, without counting it as a visit.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function test( \WP_REST_Request $request ) {
		$address = trim( $request['address'] );
		if ( ! preg_match( '#^https?://#i', $address ) ) {
			list( $path, $query ) = Path::split( $address );
			$path                 = Path::canonical( $path );
			$local                = array(
				'path'  => Path::relative( $path ) ?? $path,
				'query' => $query,
			);
		} else {
			$local = Path::local( $address );
		}
		if ( ! $local ) {
			/* translators: %s: home address. */
			return new \WP_Error( 'lfst_redirect_address', sprintf( __( 'Enter an address on this site. It starts with %s.', 'liteforge-site-tools' ), Path::base() . '/' ), array( 'status' => 400 ) );
		}
		if ( Path::is_protected( $local['path'] ) ) {
			return new \WP_REST_Response(
				array(
					'end'   => 'protected',
					'steps' => array(),
				)
			);
		}
		$trace = Matcher::trace( new Database_Source(), $local['path'], $local['query'], array( Checker::class, 'core_redirect' ) );
		$page  = $trace['steps'] ? null : Live::at( $local['path'], $local['query'] );
		return new \WP_REST_Response(
			array(
				'end'   => $trace['end'],
				'page'  => $page['title'] ?? '',
				'steps' => array_map(
					static fn( array $step ): array => array(
						'id'     => $step['rule']->id ?? 0,
						'label'  => $step['rule'] ? $step['rule']->label() : __( 'WordPress redirects a renamed post', 'liteforge-site-tools' ),
						'status' => $step['rule']->status ?? 301,
						'url'    => $step['url'],
					),
					$trace['steps']
				),
			)
		);
	}

	/**
	 * Previews or runs an import.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function import( \WP_REST_Request $request ) {
		$plan = Csv::plan( $request['csv'], $request['replace'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$counts = array_merge(
			array(
				'create' => 0,
				'update' => 0,
				'skip'   => 0,
				'error'  => 0,
			),
			array_count_values( array_column( $plan['rows'], 'result' ) )
		);
		if ( $request['commit'] ) {
			if ( $plan['update'] ) {
				Store::update( $plan['update'] );
			}
			$counts['create'] = $plan['create'] ? Store::insert( $plan['create'] ) : 0;
		}
		// A long file would make the screen slow, so rows that need attention come first.
		$rows = $plan['rows'];
		usort( $rows, static fn( array $a, array $b ): int => array( 'error' !== $a['result'], '' === $a['message'], $a['line'] ) <=> array( 'error' !== $b['result'], '' === $b['message'], $b['line'] ) );
		return new \WP_REST_Response(
			array(
				'counts'    => $counts,
				'rows'      => array_slice( $rows, 0, 200 ),
				'total'     => count( $rows ),
				'committed' => $request['commit'],
			)
		);
	}

	/**
	 * Lists addresses that were not found.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function missing( \WP_REST_Request $request ): \WP_REST_Response {
		$found  = Missing_Log::find( $request['search'], $request['orderby'], self::PER_PAGE, ( $request['page'] - 1 ) * self::PER_PAGE );
		$source = new Database_Source();
		return new \WP_REST_Response(
			array(
				'items' => array_map(
					static fn( array $row ): array => array(
						'id'         => (int) $row['id'],
						'path'       => $row['path'],
						'hits'       => (int) $row['hits'],
						'firstSeen'  => self::date( $row['first_seen'] ),
						'lastSeen'   => self::date( $row['last_seen'] ),
						'referrer'   => $row['referrer'],
						'external'   => (bool) $row['referrer_external'],
						'redirected' => null !== Matcher::find( $source, $row['path'], '' ),
					),
					$found['rows']
				),
				'total' => $found['total'],
				'pages' => (int) ceil( $found['total'] / self::PER_PAGE ),
			)
		);
	}

	/**
	 * Deletes one recorded address, or all of them.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function delete_missing( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'deleted' => Missing_Log::delete( (int) ( $request->get_url_params()['id'] ?? 0 ) ) ) );
	}

	/**
	 * Lists deleted content that may need a redirect.
	 *
	 * @return \WP_REST_Response
	 */
	public static function offers(): \WP_REST_Response {
		return new \WP_REST_Response( Watcher::offers() );
	}

	/**
	 * Dismisses an offer.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function dismiss_offer( \WP_REST_Request $request ): \WP_REST_Response {
		Watcher::dismiss( (int) $request->get_url_params()['id'] );
		return new \WP_REST_Response( array( 'deleted' => true ) );
	}
}
