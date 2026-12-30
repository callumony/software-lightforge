<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the editor panel, which need permission to edit the content, and for the settings screen, which need the
 * manage_options capability.
 */
final class Api {

	private const PER_PAGE = 25;

	/**
	 * Registers one route.
	 *
	 * @param string               $path       Path below /checklist.
	 * @param string               $methods    HTTP method.
	 * @param string               $callback   Method of this class.
	 * @param callable             $permission Permission callback.
	 * @param array<string, mixed> $args       Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $methods, string $callback, callable $permission, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/checklist' . $path,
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
		$author = static fn( \WP_REST_Request $request ): bool => current_user_can( 'edit_post', (int) $request['post'] ) && in_array( get_post_type( (int) $request['post'] ), Checks::types(), true );
		$post   = array(
			'post' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
		$flag   = array(
			'type'     => 'boolean',
			'required' => true,
		);
		self::route(
			'/run',
			'POST',
			'run',
			$author,
			$post + array(
				'fields' => array(
					'description' => __( 'Unsaved changes, with the names of the posts route.', 'liteforge-site-tools' ),
					'type'        => 'object',
					'default'     => array(),
				),
				'event'  => array(
					'description' => __( 'Set when the author pressed the button. A failed audit is then recorded.', 'liteforge-site-tools' ),
					'type'        => 'string',
					'default'     => '',
					'enum'        => array( '', 'publish', 'schedule', 'update' ),
				),
			)
		);
		self::route(
			'/tick',
			'POST',
			'tick',
			$author,
			$post + array(
				'item' => array(
					'type'     => 'string',
					'required' => true,
				),
				'done' => $flag,
			)
		);
		self::route(
			'/decorative',
			'POST',
			'decorative',
			$author,
			$post + array(
				'image'      => array(
					'type'     => 'string',
					'required' => true,
					'pattern'  => '^[0-9a-f]{1,32}$',
				),
				'decorative' => $flag,
			)
		);
		self::route(
			'/log',
			'GET',
			'log',
			$owner,
			self::log_filter() + array(
				'page' => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
			)
		);
		self::route( '/log/(?P<id>\d+)', 'GET', 'entry', $owner );
		self::route( '/scan', 'GET', 'scan', $owner );
		self::route( '/scan', 'POST', 'start_scan', $owner );
		self::route(
			'/scan/step',
			'POST',
			'step_scan',
			$owner,
			array(
				'id'   => array(
					'type'     => 'string',
					'required' => true,
				),
				'last' => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 0,
				),
			)
		);
	}

	/**
	 * Schema of the log filter, shared with the export.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function log_filter(): array {
		$choice = static fn( array $values ): array => array(
			'type'    => 'string',
			'default' => '',
			'enum'    => array( '', ...$values ),
		);
		$day    = array(
			'type'    => 'string',
			'default' => '',
			'pattern' => '^(\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01]))?$',
		);
		return array(
			'search'  => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => 200,
			),
			'outcome' => $choice( Log::OUTCOMES ),
			'route'   => $choice( array_keys( Log::routes() ) ),
			'user'    => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => -1,
			),
			'post'    => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
			),
			'from'    => $day,
			'to'      => $day,
		);
	}

	/**
	 * Checks content with its unsaved changes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function run( \WP_REST_Request $request ): \WP_REST_Response {
		$post    = get_post( (int) $request['post'] );
		$changes = Content::changes( (array) $request['fields'], $post->post_type );
		if ( isset( $changes['content'] ) && ! current_user_can( 'unfiltered_html' ) ) {
			// WordPress will remove the same tags when it saves.
			$changes['content'] = wp_kses_post( $changes['content'] );
		}
		$content = new Content( $post, $changes );
		$audit   = Auditor::run( $content );
		$stops   = 'update' === $request['event'] || in_array( 'editor', Checklist::settings()['hold'], true );
		if ( '' !== $request['event'] && $audit['failed'] && $stops ) {
			Log::add(
				$content->post(),
				$audit,
				array(
					'event'   => $request['event'],
					'route'   => 'editor',
					'outcome' => 'stopped',
				)
			);
		}
		$audit['checks'] = array_map( static fn( array $check ): array => array_diff_key( $check, array( 'error' => 1 ) ), $audit['checks'] );
		return new \WP_REST_Response( $audit );
	}

	/**
	 * Ticks or clears a manual item.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function tick( \WP_REST_Request $request ) {
		foreach ( Checks::active( (string) get_post_type( (int) $request['post'] ) ) as $item ) {
			if ( 'tick' === $item['kind'] && $item['id'] === $request['item'] ) {
				Screens::tick( (int) $request['post'], $item['id'], $request['done'] );
				return new \WP_REST_Response( array( 'done' => $request['done'] ) );
			}
		}
		return new \WP_Error( 'lfst_checklist_no_item', __( 'This item is no longer in the list. Reload the page.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}

	/**
	 * Marks an image as decoration on one page, or takes the mark away.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function decorative( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = (int) $request['post'];
		$keys = get_post_meta( $id, Content::DECORATIVE, true );
		$keys = array_diff( is_array( $keys ) ? $keys : array(), array( $request['image'] ) );
		if ( $request['decorative'] ) {
			$keys[] = $request['image'];
		}
		update_post_meta( $id, Content::DECORATIVE, array_slice( array_values( $keys ), -500 ) );
		return new \WP_REST_Response( array( 'decorative' => $request['decorative'] ) );
	}

	/**
	 * Describes a log entry for the screen.
	 *
	 * @param array $entry Entry.
	 * @param bool  $full  Whether to add the result of each check.
	 * @return array<string, mixed>
	 */
	private static function describe( array $entry, bool $full = false ): array {
		$item = array(
			'id'       => $entry['id'],
			'date'     => get_date_from_gmt( $entry['created'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			'person'   => Log::person( $entry['user_id'] ),
			'postId'   => $entry['post_id'],
			'title'    => $entry['post_title'],
			'edit'     => get_post( $entry['post_id'] ) ? (string) get_edit_post_link( $entry['post_id'], 'raw' ) : '',
			'event'    => Log::events()[ $entry['event'] ] ?? $entry['event'],
			'route'    => Log::routes()[ $entry['route'] ] ?? $entry['route'],
			'outcome'  => $entry['outcome'],
			'failed'   => $entry['failed'],
			'warnings' => $entry['warnings'],
			'reason'   => $entry['reason'],
		);
		return $full ? $item + array( 'checks' => $entry['checks'] ) : $item;
	}

	/**
	 * Lists log entries.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function log( \WP_REST_Request $request ): \WP_REST_Response {
		$filter = array_intersect_key( $request->get_params(), self::log_filter() );
		$total  = Log::count( $filter );
		$items  = Log::find( $filter, self::PER_PAGE, 0, ( $request['page'] - 1 ) * self::PER_PAGE );
		_prime_post_caches( array_column( $items, 'post_id' ), false, false );
		$people = array();
		foreach ( Log::users() as $id ) {
			$people[] = array(
				'id'   => $id ? $id : -1,
				'name' => Log::person( $id ),
			);
		}
		return new \WP_REST_Response(
			array(
				'items'  => array_map( array( self::class, 'describe' ), $items ),
				'total'  => $total,
				'pages'  => (int) ceil( $total / self::PER_PAGE ),
				'people' => $people,
			)
		);
	}

	/**
	 * Returns one log entry with every result.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function entry( \WP_REST_Request $request ) {
		$entry = Log::get( (int) $request['id'] );
		return $entry ? new \WP_REST_Response( self::describe( $entry, true ) ) : new \WP_Error( 'lfst_checklist_no_entry', __( 'This entry no longer exists.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}

	/**
	 * Describes the check of published content for the screen.
	 *
	 * @param array|null $scan Progress.
	 * @return array|null
	 */
	private static function describe_scan( ?array $scan ): ?array {
		if ( ! $scan ) {
			return null;
		}
		uasort( $scan['checks'], static fn( array $a, array $b ): int => $b['count'] <=> $a['count'] );
		$scan['checks'] = array_values( $scan['checks'] );
		$scan['date']   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scan['started'] );
		foreach ( $scan['posts'] as $i => $post ) {
			$scan['posts'][ $i ]['edit'] = (string) get_edit_post_link( $post['id'], 'raw' );
		}
		return $scan;
	}

	/**
	 * Returns the current or last check of published content.
	 *
	 * @return \WP_REST_Response
	 */
	public static function scan(): \WP_REST_Response {
		return new \WP_REST_Response( self::describe_scan( Scan::get() ) );
	}

	/**
	 * Starts a check of published content.
	 *
	 * @return \WP_REST_Response
	 */
	public static function start_scan(): \WP_REST_Response {
		return new \WP_REST_Response( self::describe_scan( Scan::start() ) );
	}

	/**
	 * Goes on with the check of published content.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function step_scan( \WP_REST_Request $request ) {
		$scan = Scan::step( $request['id'], $request['last'] );
		return is_wp_error( $scan ) ? $scan : new \WP_REST_Response( self::describe_scan( $scan ) );
	}
}
