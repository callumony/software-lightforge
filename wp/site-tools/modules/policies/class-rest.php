<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the settings screen. All of them need the manage_options capability and answer with the whole state.
 */
final class Rest {

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$policy = array(
			'type'     => 'string',
			'required' => true,
			'enum'     => array_keys( Writer::policies() ),
		);
		$text   = array(
			'type'    => 'string',
			'default' => '',
		);
		$source = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 0,
		);
		self::route( '', 'GET', 'state' );
		self::route(
			'/answers',
			'POST',
			'answers',
			array(
				'answers' => array(
					'type'                 => 'object',
					'required'             => true,
					'additionalProperties' => array(
						'type'                 => array( 'object', 'null' ),
						'additionalProperties' => false,
						'properties'           => array(
							'unknown' => array( 'type' => 'boolean' ),
							'value'   => array(
								'type'  => array( 'string', 'array' ),
								'items' => array( 'type' => 'string' ),
							),
						),
					),
				),
			)
		);
		self::route(
			'/settle',
			'POST',
			'settle',
			array(
				'id'     => array(
					'type'      => 'string',
					'required'  => true,
					'maxLength' => 60,
				),
				'choice' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array( 'fix', 'keep', 'reopen' ),
				),
				'note'   => $text,
			)
		);
		self::route( '/drafts', 'POST', 'drafts' );
		self::route( '/page', 'POST', 'page', array( 'policy' => $policy ) );
		self::route( '/privacy-page', 'POST', 'privacy_page' );
		self::route(
			'/review',
			'POST',
			'review',
			array(
				'policy'    => $policy,
				'name'      => $text,
				'date'      => $text,
				'confirmed' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route(
			'/difference',
			'GET',
			'difference',
			array(
				'policy' => $policy,
				'from'   => $source,
				'to'     => $source,
			)
		);
	}

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /policies.
	 * @param string               $methods  HTTP method.
	 * @param string               $callback Method of this class.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $methods, string $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/policies' . $path,
			array(
				'methods'             => $methods,
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => array( self::class, $callback ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Answers with the state, or with the error.
	 *
	 * @param mixed  $result  Result of an action.
	 * @param string $message What to tell the owner.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function respond( $result, string $message ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = self::state();
		$response->set_data( array( 'message' => $message ) + $response->get_data() );
		return $response;
	}

	/**
	 * Everything the screen shows.
	 *
	 * @return \WP_REST_Response
	 */
	public static function state(): \WP_REST_Response {
		$scan      = Scan::run();
		$changes   = Watch::changes( $scan );
		$questions = array();
		$answers   = Answers::all();
		foreach ( Answers::questions() as $id => $question ) {
			$options = array();
			foreach ( $question['options'] ?? array() as $value => $label ) {
				$options[] = array(
					'value' => (string) $value,
					'label' => $label,
				);
			}
			$questions[] = array(
				'id'      => $id,
				'group'   => $question['group'],
				'type'    => $question['type'],
				'label'   => $question['label'],
				'help'    => $question['help'],
				'options' => $options,
				'range'   => $question['range'] ?? null,
				'when'    => $question['when'] ?? null,
				'answer'  => $answers[ $id ] ?? null,
			);
		}
		$types    = Scan::types();
		$findings = array();
		foreach ( $scan->findings() as $finding ) {
			$findings[] = array( 'typeLabel' => $types[ $finding['type'] ] ) + array_diff_key(
				$finding,
				array(
					'data' => 1,
					'mark' => 1,
				)
			);
		}
		$conflicts = array_map(
			static fn( array $one ): array => array(
				'id'      => $one['id'],
				'text'    => $one['text'],
				'where'   => $one['where'],
				'fix'     => $one['fix']['label'] ?? '',
				'settled' => $one['settled'] ? array( 'date' => (string) wp_date( (string) get_option( 'date_format' ), $one['settled']['date'] ) ) + $one['settled'] : null,
			),
			Conflicts::all( $scan )
		);
		$policies  = array();
		foreach ( Writer::policies() as $doc => $names ) {
			$policies[] = self::policy( $doc, $names, $scan, Watch::describe( $changes[ $doc ] ?? array() ) );
		}
		$page = (int) get_option( 'wp_page_for_privacy_policy' );
		$page = $page ? get_post( $page ) : null;
		return new \WP_REST_Response(
			array(
				'groups'      => Answers::groups(),
				'questions'   => $questions,
				'findings'    => $findings,
				'unknown'     => array_values( $scan->unknown() ),
				'conflicts'   => $conflicts,
				'policies'    => $policies,
				'versions'    => array_map( array( self::class, 'version' ), Versions::all() ),
				'privacyPage' => $page && 'trash' !== $page->post_status ? self::page_data( $page ) : null,
				'canSetPage'  => current_user_can( 'manage_privacy_options' ),
			)
		);
	}

	/**
	 * Describes a policy.
	 *
	 * @param string                             $doc     Policy.
	 * @param array{title: string, file: string} $names   Title and file name.
	 * @param Scan                               $scan    Scan.
	 * @param string[]                           $changes Changes since the newest draft.
	 * @return array<string, mixed>
	 */
	private static function policy( string $doc, array $names, Scan $scan, array $changes ): array {
		$version = Versions::latest( $doc );
		$page    = Pages::working( $doc );
		$live    = Pages::live( $doc );
		$text    = $page ?? $live ?? $version;
		return array(
			'id'       => $doc,
			'title'    => $names['title'],
			'file'     => $names['file'],
			'review'   => Review::state( $doc, $scan ),
			'version'  => $version ? self::version( $version ) : null,
			'changes'  => $changes,
			'answered' => ! $version || Answers::fingerprint( $doc ) === Versions::facts( $version )['answers'],
			'page'     => $page ? self::page_data( $page ) : null,
			'live'     => $live ? self::page_data( $live ) : null,
			'open'     => $text ? Markup::count_open( $text->post_content ) : 0,
			'download' => $text ? Download::url( $doc ) : '',
		);
	}

	/**
	 * Describes a version.
	 *
	 * @param \WP_Post $version Version.
	 * @return array<string, mixed>
	 */
	private static function version( \WP_Post $version ): array {
		$author = get_userdata( (int) $version->post_author );
		$doc    = Versions::kind( $version );
		return array(
			'id'       => $version->ID,
			'policy'   => $doc,
			'number'   => $version->menu_order,
			'date'     => get_the_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $version ),
			'author'   => $author ? $author->display_name : __( 'Someone who no longer has an account', 'liteforge-site-tools' ),
			'download' => Download::url( $doc, $version->ID ),
		);
	}

	/**
	 * Describes a page.
	 *
	 * @param \WP_Post $page Page.
	 * @return array<string, mixed>
	 */
	private static function page_data( \WP_Post $page ): array {
		$status = get_post_status_object( $page->post_status );
		$base   = Pages::base( $page );
		return array(
			'id'     => $page->ID,
			'title'  => '' === $page->post_title ? __( '(no title)', 'liteforge-site-tools' ) : $page->post_title,
			'status' => $status ? $status->label : $page->post_status,
			'public' => 'publish' === $page->post_status,
			'edit'   => (string) get_edit_post_link( $page, 'raw' ),
			'view'   => 'publish' === $page->post_status ? (string) get_permalink( $page ) : (string) get_preview_post_link( $page ),
			'number' => $base ? $base->menu_order : 0,
			'edited' => $base ? Pages::edited( $page ) : array(),
			'note'   => Sections::has_note( $page->post_content ),
		);
	}

	/**
	 * Saves answers.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function answers( \WP_REST_Request $request ) {
		return self::respond( Answers::save( (array) $request['answers'] ), __( 'Answers saved.', 'liteforge-site-tools' ) );
	}

	/**
	 * Settles a difference.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function settle( \WP_REST_Request $request ) {
		return self::respond( Conflicts::settle( $request['id'], $request['choice'], $request['note'] ), 'reopen' === $request['choice'] ? __( 'Opened again.', 'liteforge-site-tools' ) : __( 'Settled.', 'liteforge-site-tools' ) );
	}

	/**
	 * Makes new drafts of all policies.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function drafts() {
		$made = Writer::in_site_language(
			static function () {
				$scan  = Scan::run();
				$count = 0;
				foreach ( array_keys( Writer::policies() ) as $doc ) {
					$result = Versions::make( $doc, $scan );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$count += (int) $result;
				}
				Watch::remember( Watch::changes( $scan ) );
				return $count;
			}
		);
		/* translators: %d: number of drafts. */
		return self::respond( $made, $made ? sprintf( _n( '%d new draft made.', '%d new drafts made.', (int) ( is_wp_error( $made ) ? 0 : $made ), 'liteforge-site-tools' ), is_wp_error( $made ) ? 0 : $made ) : __( 'The text is the same as before, so no new drafts were needed.', 'liteforge-site-tools' ) );
	}

	/**
	 * Creates or updates the unpublished page of a policy.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function page( \WP_REST_Request $request ) {
		$result = Pages::write( $request['policy'] );
		$texts  = array(
			'created' => __( 'Page created. It is not published.', 'liteforge-site-tools' ),
			'updated' => __( 'Page updated. The parts you had edited were left as they are.', 'liteforge-site-tools' ),
			'same'    => __( 'The page already has the newest draft.', 'liteforge-site-tools' ),
		);
		return self::respond( $result, is_wp_error( $result ) ? '' : $texts[ $result ] );
	}

	/**
	 * Makes the privacy policy page the one WordPress links to.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function privacy_page() {
		if ( ! current_user_can( 'manage_privacy_options' ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to change the privacy page of this site.', 'liteforge-site-tools' ), array( 'status' => 403 ) );
		}
		$page = Pages::live( 'privacy' ) ?? Pages::working( 'privacy' );
		if ( ! $page ) {
			return Answers::invalid( __( 'Create the page of the privacy policy first.', 'liteforge-site-tools' ) );
		}
		update_option( 'wp_page_for_privacy_policy', $page->ID );
		return self::respond( true, 'publish' === $page->post_status ? __( 'WordPress now uses this page as the privacy page.', 'liteforge-site-tools' ) : __( 'WordPress now uses this page as the privacy page. Links to it appear once you publish it.', 'liteforge-site-tools' ) );
	}

	/**
	 * Records a review.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function review( \WP_REST_Request $request ) {
		$result = $request['confirmed'] ? Review::confirm( $request['policy'], $request['name'], $request['date'] ) : Answers::invalid( __( 'Tick the box to confirm that the whole text was read.', 'liteforge-site-tools' ) );
		return self::respond( $result, __( 'Review recorded.', 'liteforge-site-tools' ) );
	}

	/**
	 * Compares two versions, or a version with the text of the page. The number 0 stands for the page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function difference( \WP_REST_Request $request ) {
		$doc  = $request['policy'];
		$text = array();
		foreach ( array( 'from', 'to' ) as $side ) {
			$id   = (int) $request[ $side ];
			$post = $id ? Versions::get( $id ) : ( Pages::working( $doc ) ?? Pages::live( $doc ) );
			if ( ! $post || ( $id && Versions::kind( $post ) !== $doc ) ) {
				return new \WP_Error( 'lfst_policies_no_version', __( 'That version no longer exists. Reload the page.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
			}
			$text[ $side ] = $post->post_content;
		}
		return new \WP_REST_Response( Versions::difference( $text['from'], $text['to'] ) );
	}
}
