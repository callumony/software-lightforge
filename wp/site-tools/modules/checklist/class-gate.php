<?php
/**
 * Runs the checks whenever content is published.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Follows every way to publish: block editor and REST, classic editor, Quick Edit, bulk edit, schedules, XML-RPC, WP-CLI
 * and other code. The decision is made before WordPress writes the new status, so content that is kept as a draft is
 * never public, not even for a moment. When the checks themselves fail to run, publishing goes on.
 */
final class Gate {

	/** Post meta: log entry of the audit that kept the content as a draft. */
	public const HELD = '_lfst_checklist_held';

	/** Post meta: decision to publish anyway, kept until scheduled content goes live. */
	public const OVERRIDE = '_lfst_checklist_override';

	/** Longest reason. */
	public const REASON_LENGTH = 500;

	/**
	 * Current REST request that saves content.
	 *
	 * @var array{id: int, type: string, request: \WP_REST_Request}|null
	 */
	private static ?array $rest = null;

	/**
	 * Arguments of the current XML-RPC call.
	 *
	 * @var array
	 */
	private static array $xmlrpc = array();

	/**
	 * Saves that have started. Keyed by post identifier, or by "new:" and the post type.
	 *
	 * @var array<int|string, array{event: string, route: string, audit: array|null, override: string|null, held: bool}>
	 */
	private static array $pending = array();

	/**
	 * Posts that were published before they went to the trash and are coming back now.
	 *
	 * @var array<int, bool>
	 */
	private static array $restored = array();

	/**
	 * Scheduled posts that were dealt with in this request.
	 *
	 * @var array<int, bool>
	 */
	private static array $scheduled = array();

	/**
	 * Results of this request, for the REST response.
	 *
	 * @var array<int, array{outcome: string, message: string, missing: string[]}>
	 */
	private static array $results = array();

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_rest' ) );
		add_action( 'xmlrpc_call', array( self::class, 'remember_xmlrpc' ), 10, 2 );
		add_action( 'untrash_post', array( self::class, 'remember_restored' ), 10, 2 );
		// Late, so the content is judged with the changes other code makes.
		add_filter( 'wp_insert_post_data', array( self::class, 'decide' ), PHP_INT_MAX - 10, 2 );
		add_action( 'wp_after_insert_post', array( self::class, 'finish' ), PHP_INT_MAX, 3 );
		// Before WordPress publishes the post at priority 10.
		add_action( 'publish_future_post', array( self::class, 'publish_scheduled' ), 1 );
		add_action( 'transition_post_status', array( self::class, 'published_directly' ), 10, 3 );
	}

	/**
	 * Connects the routes of every content type.
	 *
	 * @return void
	 */
	public static function register_rest(): void {
		foreach ( Checks::types() as $type ) {
			add_filter( "rest_pre_insert_{$type}", array( self::class, 'start_rest' ), PHP_INT_MAX, 2 );
			add_action( "rest_after_insert_{$type}", array( self::class, 'remember_blocks' ), 10, 2 );
			register_rest_field(
				$type,
				'lfst_checklist',
				array(
					'get_callback' => static fn( $data ) => self::$results[ (int) ( is_array( $data ) ? $data['id'] ?? 0 : 0 ) ] ?? null,
					'schema'       => array(
						'description' => __( 'Publishing checks. Send override to publish although must-haves are missing. The answer has the outcome of this request.', 'liteforge-site-tools' ),
						'type'        => array( 'object', 'null' ),
						'context'     => array( 'edit' ),
						'properties'  => array(
							'override' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'reason' => array(
										'type'      => 'string',
										'maxLength' => self::REASON_LENGTH,
									),
								),
							),
							'broken'   => array(
								'description' => __( 'Positions of blocks the editor could not read.', 'liteforge-site-tools' ),
								'type'        => 'array',
								'maxItems'    => 100,
								'items'       => array(
									'type'  => 'array',
									'items' => array( 'type' => 'integer' ),
								),
							),
							'outcome'  => array( 'type' => 'string' ),
							'message'  => array( 'type' => 'string' ),
							'missing'  => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
					),
				)
			);
		}
	}

	/**
	 * Notes a REST request that saves content, and refuses an override by somebody who may not publish it.
	 *
	 * @param \stdClass|\WP_Error $prepared Post about to be saved.
	 * @param \WP_REST_Request    $request  Request.
	 * @return \stdClass|\WP_Error
	 */
	public static function start_rest( $prepared, $request ) {
		if ( is_wp_error( $prepared ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared;
		}
		$id    = (int) ( $prepared->ID ?? 0 );
		$type  = $id ? (string) get_post_type( $id ) : (string) ( $prepared->post_type ?? '' );
		$given = $request['lfst_checklist'];
		if ( is_array( $given ) && isset( $given['override'] ) ) {
			$object = get_post_type_object( $type );
			if ( ! $object || ! ( $id ? current_user_can( 'publish_post', $id ) : current_user_can( $object->cap->publish_posts ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined
				return new \WP_Error( 'lfst_checklist_override', __( 'Only somebody who may publish this content can publish it with must-haves missing.', 'liteforge-site-tools' ), array( 'status' => rest_authorization_required_code() ) );
			}
			$is_live = $id && 'publish' === get_post_status( $id );
			if ( ! $is_live && Checklist::settings()['reason_required'] && '' === trim( (string) ( $given['override']['reason'] ?? '' ) ) ) {
				return new \WP_Error( 'lfst_checklist_reason', __( 'Enter a short reason for publishing with must-haves missing.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
		}
		self::$rest = array(
			'id'      => $id,
			'type'    => $type,
			'request' => $request,
		);
		return $prepared;
	}

	/**
	 * Remembers which blocks the editor could not read.
	 *
	 * @param \WP_Post         $post    Saved post.
	 * @param \WP_REST_Request $request Request.
	 * @return void
	 */
	public static function remember_blocks( $post, $request ): void {
		$given = $request['lfst_checklist'];
		if ( is_array( $given ) && is_array( $given['broken'] ?? null ) ) {
			Content::remember_broken( $post->ID, Content::clean_positions( $given['broken'] ) );
		}
	}

	/**
	 * Notes the arguments of an XML-RPC call. Some clients send the featured image, which WordPress sets only later.
	 *
	 * @param string $method Method.
	 * @param mixed  $args   Arguments.
	 * @return void
	 */
	public static function remember_xmlrpc( $method, $args = array() ): void {
		self::$xmlrpc = is_array( $args ) ? $args : array();
	}

	/**
	 * Notes that content comes back from the trash. If visitors could see it before, it is not new.
	 *
	 * @param int    $post_id         Post.
	 * @param string $previous_status Status before it was trashed.
	 * @return void
	 */
	public static function remember_restored( $post_id, $previous_status = '' ): void {
		self::$restored[ (int) $post_id ] = 'publish' === $previous_status;
	}

	/**
	 * How the current request saves a post.
	 *
	 * @param int    $post_id Post, or 0 for a new one.
	 * @param string $type    Post type.
	 * @return string Key of Log::routes().
	 */
	private static function route( int $post_id, string $type ): string {
		global $pagenow;
		if ( self::$rest && self::$rest['id'] === $post_id && self::$rest['type'] === $type ) {
			// Browsers signed in to the dashboard send this header. Apps sign in with a password instead.
			return self::$rest['request']->get_header( 'X-WP-Nonce' ) ? 'editor' : 'api';
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		// Only names the screen here. WordPress has checked the nonce before it saves.
		// phpcs:disable WordPress.Security.NonceVerification
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : '';
		if ( wp_doing_ajax() ) {
			return 'inline-save' === $action && isset( $_POST['post_ID'] ) && absint( $_POST['post_ID'] ) === $post_id ? 'quick' : 'other';
		}
		if ( is_admin() && 'edit.php' === $pagenow && isset( $_REQUEST['bulk_edit'] ) ) {
			return 'bulk';
		}
		if ( is_admin() && 'post.php' === $pagenow && ! isset( $_REQUEST['meta-box-loader'] ) && in_array( $action, array( 'editpost', 'post' ), true ) && isset( $_POST['post_ID'] ) && absint( $_POST['post_ID'] ) === $post_id ) {
			return 'classic';
		}
		// phpcs:enable
		return 'other';
	}

	/**
	 * What a change of status means.
	 *
	 * @param string $before  Old status, or new.
	 * @param string $after   New status.
	 * @param int    $post_id Post, or 0 for a new one.
	 * @return string publish, schedule, update, or an empty string when nothing has to be checked.
	 */
	private static function event( string $before, string $after, int $post_id ): string {
		$event = '';
		if ( 'publish' === $after ) {
			$event = 'publish' === $before ? 'update' : 'publish';
		} elseif ( 'future' === $after && ! in_array( $before, array( 'future', 'publish' ), true ) ) {
			$event = 'schedule';
		}
		if ( '' === $event || ! empty( self::$restored[ $post_id ] ) || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
			return '';
		}
		return Checklist::settings()[ "on_{$event}" ] ? $event : '';
	}

	/**
	 * Judges content just before WordPress saves it.
	 *
	 * @param array $data    Slashed post fields.
	 * @param array $postarr Slashed values given to wp_insert_post().
	 * @return array Fields, with the status changed when the content is kept as a draft.
	 */
	public static function decide( $data, $postarr ) {
		try {
			return self::judge( $data, $postarr );
		} catch ( \Throwable $error ) {
			// A fault in here must never stop anybody from saving.
			return $data;
		}
	}

	/**
	 * Judges content. See decide().
	 *
	 * @param array $data    Slashed post fields.
	 * @param array $postarr Slashed values given to wp_insert_post().
	 * @return array
	 */
	private static function judge( array $data, array $postarr ): array {
		$type   = (string) $data['post_type'];
		$status = (string) $data['post_status'];
		if ( ! in_array( $type, Checks::types(), true ) ) {
			return $data;
		}
		$id    = (int) ( $postarr['ID'] ?? 0 );
		$old   = $id ? get_post( $id ) : null;
		$route = self::route( $id, $type );
		if ( 'classic' === $route ) {
			Screens::save_ticks( $id );
		}
		$event = self::event( $old ? $old->post_status : 'new', $status, $id );
		if ( '' === $event || ! Checks::active( $type ) ) {
			return $data;
		}
		$override = self::override( $route, $postarr );
		$may_hold = 'update' !== $event && in_array( $route, Checklist::settings()['hold'], true );
		$pending  = array(
			'event'    => $event,
			'route'    => $route,
			'audit'    => null,
			'override' => $override,
			'held'     => false,
		);
		if ( $may_hold ) {
			$pending['audit'] = Auditor::run( self::candidate( $data, $postarr, $old ) );
			if ( $pending['audit']['failed'] && null === $override ) {
				$pending['held']     = true;
				$data['post_status'] = $old && in_array( $old->post_status, array( 'pending', 'private' ), true ) ? $old->post_status : 'draft';
				// WordPress had already fixed the address and the date as for published content.
				if ( empty( $postarr['post_name'] ) ) {
					$data['post_name'] = '';
				}
				if ( 'publish' === $event && 'private' !== $data['post_status'] && ( empty( $postarr['post_date_gmt'] ) || '0000-00-00 00:00:00' === $postarr['post_date_gmt'] ) ) {
					$data['post_date_gmt'] = '0000-00-00 00:00:00';
				}
			}
		}
		self::$pending[ $id ? $id : "new:{$type}" ] = $pending;
		return $data;
	}

	/**
	 * Decision to publish anyway that came with the request.
	 *
	 * @param string $route   Way of publishing.
	 * @param array  $postarr Slashed values given to wp_insert_post().
	 * @return string|null Reason, which may be empty, or null when there is no such decision.
	 */
	private static function override( string $route, array $postarr ): ?string {
		$reason = null;
		if ( in_array( $route, array( 'editor', 'api' ), true ) && self::$rest ) {
			$given  = self::$rest['request']['lfst_checklist'];
			$reason = is_array( $given ) && isset( $given['override'] ) ? (string) ( $given['override']['reason'] ?? '' ) : null;
		} elseif ( 'classic' === $route ) {
			$reason = Screens::posted_override();
		} elseif ( in_array( $route, array( 'cli', 'other' ), true ) && is_scalar( $postarr['lfst_checklist_override'] ?? null ) ) {
			// Only for code that calls wp_insert_post(). Screens above send forms, which could carry the same name.
			$reason = wp_unslash( (string) $postarr['lfst_checklist_override'] );
		}
		return null === $reason ? null : Result::brief( sanitize_text_field( $reason ), self::REASON_LENGTH );
	}

	/**
	 * Content as it will be once this save is complete.
	 *
	 * @param array         $data    Slashed post fields.
	 * @param array         $postarr Slashed values given to wp_insert_post().
	 * @param \WP_Post|null $old     Saved post.
	 * @return Content
	 */
	private static function candidate( array $data, array $postarr, ?\WP_Post $old ): Content {
		$given   = wp_unslash( $postarr );
		$fields  = wp_unslash( $data );
		$changes = array(
			'title'   => $fields['post_title'],
			'content' => $fields['post_content'],
			'excerpt' => $fields['post_excerpt'],
			// The address before WordPress fills it in from the title, as the editor sees it.
			'slug'    => (string) ( $given['post_name'] ?? '' ),
			'terms'   => array(),
			'meta'    => is_array( $given['meta_input'] ?? null ) ? $given['meta_input'] : array(),
		);
		if ( isset( $given['_thumbnail_id'] ) ) {
			$changes['thumbnail'] = (int) $given['_thumbnail_id'];
		}
		if ( ! empty( $given['page_template'] ) ) {
			$changes['template'] = (string) $given['page_template'];
		}
		if ( is_array( $given['post_category'] ?? null ) ) {
			$changes['terms']['category'] = array_values( array_filter( array_map( 'intval', $given['post_category'] ) ) );
		}
		$tags = isset( $given['tags_input'] ) ? array( 'post_tag' => $given['tags_input'] ) : array();
		foreach ( $tags + ( is_array( $given['tax_input'] ?? null ) ? $given['tax_input'] : array() ) as $taxonomy => $terms ) {
			$terms                             = is_array( $terms ) ? $terms : explode( ',', (string) $terms );
			$changes['terms'][ $taxonomy ] = array_values( array_filter( array_map( static fn( $term ) => is_scalar( $term ) ? trim( (string) $term ) : '', $terms ) ) );
		}
		if ( self::$rest && ( $old ? $old->ID : 0 ) === self::$rest['id'] ) {
			$request          = Content::changes( self::$rest['request']->get_params(), $data['post_type'] );
			$request['terms'] = ( $request['terms'] ?? array() ) + $changes['terms'];
			$request['meta']  = ( $request['meta'] ?? array() ) + $changes['meta'];
			$changes          = array_diff_key( $request, array_flip( array( 'title', 'content', 'excerpt', 'slug' ) ) ) + $changes;
		}
		$struct = self::$xmlrpc[3] ?? null;
		if ( is_array( $struct ) && isset( $struct['wp_post_thumbnail'] ) ) {
			$changes['thumbnail'] = (int) $struct['wp_post_thumbnail'];
		}
		$post = $old ?? new \WP_Post(
			(object) array(
				'ID'          => 0,
				'post_type'   => $data['post_type'],
				'post_status' => 'draft',
				'post_author' => $data['post_author'],
				'filter'      => 'raw',
			)
		);
		return new Content( $post, $changes );
	}

	/**
	 * Records the audit once the content is saved, with its terms and custom fields.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 * @param bool     $update  Whether it existed before.
	 * @return void
	 */
	public static function finish( $post_id, $post, $update ): void {
		$key = isset( self::$pending[ $post_id ] ) || $update ? (int) $post_id : "new:{$post->post_type}";
		if ( ! isset( self::$pending[ $key ] ) ) {
			return;
		}
		$pending = self::$pending[ $key ];
		unset( self::$pending[ $key ] );
		try {
			$outcome = self::record( $post, $pending );
		} catch ( \Throwable $error ) {
			// The content is saved. Losing a log entry must not turn that into an error for the author.
			return;
		} finally {
			self::$rest = null;
		}
		if ( 'held' === $outcome && 'quick' === $pending['route'] ) {
			// Quick Edit shows this text in the row that is being edited.
			wp_die( esc_html( self::$results[ $post->ID ]['message'] . ' ' . __( 'Your other changes are saved. Open it in the editor to fix this or to publish anyway.', 'liteforge-site-tools' ) ) );
		}
	}

	/**
	 * Stores the outcome of an audit.
	 *
	 * @param \WP_Post $post    Saved post.
	 * @param array    $pending Entry of the pending list.
	 * @return string Outcome.
	 */
	private static function record( \WP_Post $post, array $pending ): string {
		$request = self::$rest ? Content::changes( self::$rest['request']->get_params(), $post->post_type ) : array();
		$audit   = $pending['audit'] ?? Auditor::run( new Content( $post, array_intersect_key( $request, array( 'broken' => 1 ) ) ) );
		$missing = Auditor::missing( $audit );
		$outcome = 'passed';
		if ( $pending['held'] ) {
			$outcome = 'held';
		} elseif ( $missing ) {
			$outcome = null === $pending['override'] ? 'recorded' : 'overridden';
		}
		$reason = 'overridden' === $outcome ? (string) $pending['override'] : '';
		$entry  = Log::add(
			$post,
			$audit,
			array(
				'event'   => $pending['event'],
				'route'   => $pending['route'],
				'outcome' => $outcome,
				'reason'  => $reason,
			)
		);
		delete_post_meta( $post->ID, self::OVERRIDE );
		if ( 'overridden' === $outcome && 'schedule' === $pending['event'] ) {
			update_post_meta(
				$post->ID,
				self::OVERRIDE,
				wp_slash(
					array(
						'user'   => get_current_user_id(),
						'reason' => $reason,
						'checks' => array_keys( $missing ),
					)
				)
			);
		}
		self::$results[ $post->ID ] = array(
			'outcome' => $outcome,
			'message' => 'held' === $outcome ? self::explain( $post, $missing ) : '',
			'missing' => array_values( $missing ),
		);
		if ( 'held' === $outcome ) {
			update_post_meta( $post->ID, self::HELD, $entry );
			Screens::announce( $post->ID, $pending['route'] );
		} else {
			delete_post_meta( $post->ID, self::HELD );
		}
		if ( 'cli' === $pending['route'] && $missing && 'overridden' !== $outcome ) {
			$text = 'held' === $outcome
				? self::$results[ $post->ID ]['message']
				/* translators: %s: list of checks. */
				: sprintf( __( 'Must-haves missing: %s.', 'liteforge-site-tools' ), implode( ', ', $missing ) );
			// Not to standard output, which scripts read.
			fwrite( STDERR, "Warning: {$text}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $outcome;
	}

	/**
	 * Tells why content was not published.
	 *
	 * @param \WP_Post              $post    Post.
	 * @param array<string, string> $missing Names of the failed checks.
	 * @return string
	 */
	public static function explain( \WP_Post $post, array $missing ): string {
		$title = Result::brief( ( new Content( $post ) )->title() );
		return sprintf(
			/* translators: 1: title, 2: list of checks. */
			__( '“%1$s” was saved but not published. Must-haves missing: %2$s.', 'liteforge-site-tools' ),
			'' !== $title ? $title : __( '(no title)', 'liteforge-site-tools' ),
			implode( ', ', $missing )
		);
	}

	/**
	 * Checks scheduled content when its time has come.
	 *
	 * @param int|\WP_Post $post Post.
	 * @return void
	 */
	public static function publish_scheduled( $post ): void {
		$post = get_post( $post );
		if ( ! $post || 'future' !== $post->post_status || strtotime( $post->post_date_gmt . ' GMT' ) > time() || '' === self::event( 'future', 'publish', $post->ID ) ) {
			return;
		}
		try {
			if ( ! Checks::active( $post->post_type ) ) {
				return;
			}
			$audit   = Auditor::run( new Content( $post ) );
			$missing = Auditor::missing( $audit );
			$given   = get_post_meta( $post->ID, self::OVERRIDE, true );
			// The decision covers only what was missing when it was made.
			$override = is_array( $given ) && ! array_diff( array_keys( $missing ), (array) ( $given['checks'] ?? array() ) ) ? $given : null;
			$held     = $missing && ! $override && in_array( 'scheduled', Checklist::settings()['hold'], true );

			self::$scheduled[ $post->ID ] = true;
			if ( $held ) {
				self::unschedule( $post );
			}
			$about = array(
				'event'   => 'publish',
				'route'   => 'scheduled',
				'outcome' => $held ? 'held' : ( ! $missing ? 'passed' : ( $override ? 'overridden' : 'recorded' ) ),
			);
			if ( $missing && $override ) {
				$about['reason'] = (string) ( $override['reason'] ?? '' );
				$about['user']   = (int) ( $override['user'] ?? 0 );
			}
			$entry = Log::add( $post, $audit, $about );
			delete_post_meta( $post->ID, self::OVERRIDE );
			if ( $held ) {
				update_post_meta( $post->ID, self::HELD, $entry );
				Screens::announce( $post->ID, 'scheduled' );
			}
		} catch ( \Throwable $error ) {
			// WordPress publishes the post, as it would without the checks.
			return;
		}
	}

	/**
	 * Turns a scheduled post into a draft. Written the way WordPress publishes scheduled posts: wp_update_post() would
	 * run content filters for a visitor and could remove HTML that the author was allowed to use.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	private static function unschedule( \WP_Post $post ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $post->ID );
		$post->post_status = 'draft';
		wp_transition_post_status( 'draft', 'future', $post );
	}

	/**
	 * Records content that code published without saving it, which nothing above has seen.
	 *
	 * @param string   $after  New status.
	 * @param string   $before Old status.
	 * @param \WP_Post $post   Post.
	 * @return void
	 */
	public static function published_directly( $after, $before, $post ): void {
		if ( 'publish' !== $after || 'publish' === $before || ! $post instanceof \WP_Post || isset( self::$scheduled[ $post->ID ] ) || isset( self::$pending[ $post->ID ] ) || isset( self::$pending[ "new:{$post->post_type}" ] ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, Checks::types(), true ) || '' === self::event( $before, $after, $post->ID ) || ! Checks::active( $post->post_type ) ) {
			return;
		}
		try {
			self::record(
				$post,
				array(
					'event'    => 'publish',
					'route'    => defined( 'WP_CLI' ) && WP_CLI ? 'cli' : 'other',
					'audit'    => null,
					'override' => null,
					'held'     => false,
				)
			);
		} catch ( \Throwable $error ) {
			return;
		}
	}
}
