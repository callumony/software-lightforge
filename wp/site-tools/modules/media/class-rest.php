<?php
/**
 * REST routes of the media module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

/**
 * Routes below liteforge/v1/media.
 */
final class Rest {

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		self::register_folder_routes();
		self::register_item_routes();
		self::register_job_routes();
	}

	/**
	 * Adds one route.
	 *
	 * @param string   $path       Path below liteforge/v1/media.
	 * @param string   $method     HTTP method.
	 * @param callable $permission Permission callback.
	 * @param callable $callback   Callback.
	 * @param array    $args       Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $method, callable $permission, callable $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/media' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => $permission,
				'callback'            => $callback,
				'args'                => $args,
			)
		);
	}

	/**
	 * Permission callback for changing one attachment.
	 *
	 * @param \WP_REST_Request $request Request with an id.
	 * @return bool
	 */
	public static function can_edit_item( \WP_REST_Request $request ): bool {
		return current_user_can( 'upload_files' ) && 'attachment' === get_post_type( (int) $request['id'] ) && current_user_can( 'edit_post', (int) $request['id'] );
	}

	/**
	 * Routes for folders.
	 *
	 * @return void
	 */
	private static function register_folder_routes(): void {
		$name   = array(
			'type'      => 'string',
			'maxLength' => 100,
		);
		$parent = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$colour = array(
			'type' => 'string',
			'enum' => Folders::COLOURS,
		);
		$create = array( Folders::class, 'can_create' );
		$manage = array( Folders::class, 'can_manage' );
		$save   = static function ( \WP_REST_Request $request ) {
			$values = array_filter( array( 'name' => $request['name'], 'parent' => $request['parent'], 'colour' => $request['colour'] ), static fn( $value ) => null !== $value ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			$id     = Folders::save( (int) $request['id'], $values );
			return is_wp_error( $id ) ? $id : rest_ensure_response( array( 'id' => $id ) + Folders::tree() );
		};
		$fields = array(
			'name'   => $name,
			'parent' => $parent,
			'colour' => $colour,
		);
		self::route( '/folders', 'GET', $create, static fn() => rest_ensure_response( Folders::tree() ) );
		self::route( '/folders', 'POST', $create, $save, array( 'name' => $name + array( 'required' => true ) ) + $fields );
		self::route( '/folders/(?P<id>\d+)', 'POST', $manage, $save, $fields );
		self::route(
			'/folders/(?P<id>\d+)',
			'DELETE',
			$manage,
			static function ( \WP_REST_Request $request ) {
				$result = Folders::delete( (int) $request['id'] );
				return is_wp_error( $result ) ? $result : rest_ensure_response( Folders::tree() );
			}
		);
		self::route(
			'/folders/assign',
			'POST',
			$create,
			static function ( \WP_REST_Request $request ) {
				$result = Folders::assign( $request['ids'], $request['folder'] );
				return is_wp_error( $result ) ? $result : rest_ensure_response( $result + Folders::tree() );
			},
			array(
				'ids'    => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => 500,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'folder' => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => Folders::UNSORTED,
				),
			)
		);
	}

	/**
	 * Routes for single files and lists of files.
	 *
	 * @return void
	 */
	private static function register_item_routes(): void {
		$upload = static fn() => current_user_can( 'upload_files' );
		$others = static fn() => current_user_can( 'upload_files' ) && current_user_can( 'edit_others_posts' );
		$edit   = array( self::class, 'can_edit_item' );
		$page   = array(
			'type'    => 'integer',
			'default' => 1,
			'minimum' => 1,
		);
		self::route(
			'/alt',
			'GET',
			$upload,
			static fn( \WP_REST_Request $request ) => rest_ensure_response( Alt_Text::find( $request['group'], $request['search'], $request['page'] ) ),
			array(
				'group'  => array(
					'type'    => 'string',
					'enum'    => array( 'generated', 'missing', 'decorative', 'all' ),
					'default' => 'generated',
				),
				'search' => array(
					'type'      => 'string',
					'default'   => '',
					'maxLength' => 100,
				),
				'page'   => $page,
			)
		);
		self::route(
			'/alt/(?P<id>\d+)',
			'POST',
			$edit,
			static function ( \WP_REST_Request $request ) {
				Alt_Text::save( (int) $request['id'], $request['alt'], $request['decorative'] );
				return rest_ensure_response( Alt_Text::describe( (int) $request['id'] ) );
			},
			array(
				'alt'        => array(
					'type'      => 'string',
					'default'   => '',
					'maxLength' => 1000,
				),
				'decorative' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route(
			'/unused',
			'GET',
			$others,
			static fn( \WP_REST_Request $request ) => rest_ensure_response( Usage::unused( $request['page'] ) ),
			array( 'page' => $page )
		);
		self::route( '/item/(?P<id>\d+)', 'GET', $edit, static fn( \WP_REST_Request $request ) => rest_ensure_response( self::describe( (int) $request['id'] ) ) );
		self::route(
			'/item/(?P<id>\d+)/(?P<action>optimize|restore|replace)',
			'POST',
			$edit,
			static function ( \WP_REST_Request $request ) {
				$id = (int) $request['id'];
				if ( 'replace' === $request['action'] ) {
					$file = $request->get_file_params()['file'] ?? null;
					if ( ! $file || ! is_string( $file['name'] ?? null ) ) {
						return new \WP_Error( 'lfst_no_file', __( 'Choose a file first. If you did, it may be larger than this server accepts.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
					}
					$result = Replacer::replace( $id, $file );
				} else {
					$result = 'optimize' === $request['action'] ? Optimizer::optimize( $id ) : Optimizer::restore( $id );
				}
				return is_wp_error( $result ) ? $result : rest_ensure_response( self::describe( $id ) );
			}
		);
	}

	/**
	 * Routes for library-wide jobs.
	 *
	 * @return void
	 */
	private static function register_job_routes(): void {
		$manage = static fn() => current_user_can( 'manage_options' );
		$state  = static function ( $job ) {
			return is_wp_error( $job ) ? $job : rest_ensure_response(
				array(
					'job'    => $job,
					'totals' => Optimizer::totals(),
				)
			);
		};
		self::route( '/job', 'GET', $manage, static fn() => $state( Job::get() ) );
		self::route(
			'/job',
			'POST',
			$manage,
			static fn( \WP_REST_Request $request ) => $state( Job::start( $request['kind'], $request['redo'] ) ),
			array(
				'kind' => array(
					'type'     => 'string',
					'enum'     => Job::KINDS,
					'required' => true,
				),
				'redo' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route( '/job/step', 'POST', $manage, static fn() => $state( Job::step() ) );
		self::route( '/job/(?P<action>pause|resume|clear)', 'POST', $manage, static fn( \WP_REST_Request $request ) => $state( Job::control( $request['action'] ) ) );
	}

	/**
	 * Everything the file screen shows about one file.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	public static function describe( int $id ): array {
		$record = Optimizer::record( $id );
		$path   = (string) get_attached_file( $id, true );
		$meta   = wp_get_attachment_metadata( $id, true );
		$mime   = (string) get_post_mime_type( $id );
		return array(
			'id'        => $id,
			'title'     => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'file'      => wp_basename( $path ),
			'url'       => (string) wp_get_attachment_url( $id ),
			'image'     => (string) wp_get_attachment_image_url( $id, 'medium', true ),
			'type'      => $mime,
			'bytes'     => is_file( $path ) ? filesize( $path ) : 0,
			'width'     => (int) ( $meta['width'] ?? 0 ),
			'height'    => (int) ( $meta['height'] ?? 0 ),
			'editUrl'   => (string) get_edit_post_link( $id, 'raw' ),
			'optimize'  => in_array( $mime, Optimizer::SOURCES, true ) && 'optimized' !== ( $record['status'] ?? '' ) && Optimizer::supported(),
			'restore'   => 'optimized' === ( $record['status'] ?? '' ) && ! empty( $record['restore'] ),
			'status'    => $record['status'] ?? '',
			'reason'    => Optimizer::reason( $record['reason'] ?? '' ),
			'before'    => (int) ( $record['before'] ?? 0 ),
			'after'     => (int) ( $record['after'] ?? 0 ),
			'uses'      => Usage::find( $id ),
			'accept'    => in_array( $mime, array_merge( Optimizer::SOURCES, array( 'image/webp' ) ), true ) ? '.jpg,.jpeg,.png,.webp' : '.' . pathinfo( $path, PATHINFO_EXTENSION ),
			'maxUpload' => wp_max_upload_size(),
		);
	}
}
