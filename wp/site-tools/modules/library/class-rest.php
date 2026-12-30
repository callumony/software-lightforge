<?php
/**
 * REST routes of the Library screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs the capability of the library, and none is listed in the public index of the REST API.
 */
final class Rest {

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
		$text   = static fn( int $length, string $clean = 'sanitize_text_field' ): array => array(
			'type'              => 'string',
			'maxLength'         => $length,
			'sanitize_callback' => $clean,
		);
		$number = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 0,
		);
		$token  = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => '^[0-9a-f]{32}$',
		);
		$flag   = array(
			'type'    => 'boolean',
			'default' => false,
		);
		// Paths are checked by Paths::clean(), which reports what is wrong. Cleaning them here would change names.
		$path  = array(
			'type'      => 'string',
			'maxLength' => 2000,
		);
		$about = array(
			'title'       => $text( 200 ),
			'description' => $text( 5000, 'sanitize_textarea_field' ),
			'category'    => $text( 100 ),
		);
		$id    = array( 'id' => $number );
		self::route( '', 'GET', 'index' );
		self::route( '/search', 'GET', 'search', array( 'text' => array( 'required' => true ) + $text( 200 ) ) );
		self::route( '/items', 'POST', 'add', $about );
		self::route( '/items/(?P<id>\d+)', 'GET', 'detail', $id );
		self::route( '/items/(?P<id>\d+)', 'POST', 'update', $id + $about + array( 'scripts' => array( 'type' => 'boolean' ) ) );
		self::route( '/items/(?P<id>\d+)/cover', 'POST', 'cover', $id );
		self::route( '/items/(?P<id>\d+)/delete', 'POST', 'delete', $id + array( 'discard' => $flag ) );
		self::route(
			'/items/(?P<id>\d+)/move',
			'POST',
			'move',
			$id + array(
				'moves' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => Files::MAX,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'from' => array( 'required' => true ) + $path,
							'to'   => array( 'required' => true ) + $path,
						),
					),
				),
			)
		);
		self::route(
			'/items/(?P<id>\d+)/remove',
			'POST',
			'remove',
			$id + array(
				'paths' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => 200,
					'items'    => $path,
				),
			)
		);
		self::route( '/items/(?P<id>\d+)/address', 'POST', 'address', $id + array( 'file' => $number ) );
		self::route(
			'/categories',
			'POST',
			'category',
			array(
				'from' => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
					'maxLength' => 100,
				),
				'to'   => array( 'required' => true ) + $text( 100 ),
			)
		);
		self::route(
			'/progress',
			'POST',
			'progress',
			array(
				'file' => $number,
				'done' => array( 'type' => 'boolean' ),
			)
		);
		self::route(
			'/uploads',
			'POST',
			'upload',
			array(
				'item'     => $number,
				'folder'   => array( 'default' => '' ) + $path,
				'conflict' => array(
					'type'    => 'string',
					'default' => 'keep',
					'enum'    => array( 'keep', 'skip', 'replace' ),
				),
				'files'    => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => Uploads::BATCH,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'path' => array( 'required' => true ) + $path,
							'size' => $number,
						),
					),
				),
			)
		);
		self::route(
			'/uploads/chunk',
			'POST',
			'chunk',
			array(
				'upload' => $token,
				'file'   => $number,
				'offset' => $number,
			)
		);
		self::route( '/uploads/end', 'POST', 'end', array( 'upload' => $token ) );
		self::route(
			'/unpack',
			'POST',
			'unpack',
			array(
				'file'   => $number,
				'folder' => array( 'default' => '' ) + $path,
				'strip'  => $flag,
				'remove' => $flag,
			)
		);
		self::route( '/unpack/step', 'POST', 'step', array( 'job' => $token ) );
		self::route( '/unpack/cancel', 'POST', 'cancel', array( 'job' => $token ) );
		self::route( '/folder/check', 'POST', 'check_folder' );
		self::route(
			'/folder/settle',
			'POST',
			'settle_folder',
			array(
				'choice' => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array( 'adopt', 'new' ),
				),
			)
		);
	}

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /library.
	 * @param string               $method   HTTP method.
	 * @param string               $callback Method of this class.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $method, string $callback, array $args = array() ): void {
		foreach ( $args as &$arg ) {
			$arg += array(
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'rest_sanitize_request_arg',
			);
		}
		unset( $arg );
		register_rest_route(
			'liteforge/v1',
			'/library' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => array( Access::class, 'can' ),
				'show_in_index'       => false,
				'args'                => $args,
				'callback'            => static function ( \WP_REST_Request $request ) use ( $callback ) {
					try {
						Tables::install();
						$response = new \WP_REST_Response( self::$callback( $request ) );
						$response->header( 'Cache-Control', 'no-store' );
						return $response;
					} catch ( Problem $problem ) {
						return $problem->to_error();
					}
				},
			)
		);
	}

	/**
	 * Everything the catalogue shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function index(): array {
		$problem = '';
		$state   = Storage::state();
		$free    = null;
		try {
			$free  = Storage::free();
			$state = Storage::state();
		} catch ( Problem $error ) {
			$problem = $error->getMessage();
		}
		if ( '' === $problem ) {
			try {
				Bin::sweep();
			} catch ( Problem $error ) {
				// A file that cannot be deleted now is tried again tomorrow. The library works without this.
				unset( $error );
			}
		}
		$exposure = Storage::exposure();
		return array(
			'items'      => Items::all(),
			'fileUrl'    => Delivery::url( Delivery::FILE ),
			'exportUrl'  => Delivery::url( Delivery::EXPORT ),
			'trash'      => Bin::is_on(),
			'unpack'     => Unpacker::is_available(),
			'batch'      => Uploads::BATCH,
			'maxFile'    => Uploads::max_bytes(),
			'maxFiles'   => Files::MAX,
			'problem'    => $problem,
			'folder'     => $state,
			'storage'    => Files::used() + array(
				'limit' => Library::settings()['maxTotalMb'] * MB_IN_BYTES,
				'free'  => $free,
				'state' => $exposure['state'],
				'stale' => $exposure['stale'],
				'rules' => 'open' === $exposure['state'] ? Storage::rules() : null,
			),
			'canSetting' => current_user_can( 'manage_options' ),
		);
	}

	/**
	 * Items with a file name that contains some text.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return int[]
	 */
	public static function search( \WP_REST_Request $request ): array {
		return '' === $request['text'] ? array() : Items::search( $request['text'] );
	}

	/**
	 * Adds an item.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{id: int}
	 */
	public static function add( \WP_REST_Request $request ): array {
		return array( 'id' => Items::add( self::given( $request, array( 'title', 'description', 'category' ) ) ) );
	}

	/**
	 * Values that the request has.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string[]         $names   Names.
	 * @return array<string, mixed>
	 */
	private static function given( \WP_REST_Request $request, array $names ): array {
		$values = array();
		foreach ( $names as $name ) {
			if ( null !== $request[ $name ] ) {
				$values[ $name ] = $request[ $name ];
			}
		}
		return $values;
	}

	/**
	 * One item with its files.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public static function detail( \WP_REST_Request $request ): array {
		return Items::detail( $request['id'] );
	}

	/**
	 * Changes an item.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function update( \WP_REST_Request $request ): array {
		Items::update( $request['id'], self::given( $request, array( 'title', 'description', 'category', 'scripts' ) ) );
		return array( 'ok' => true );
	}

	/**
	 * Replaces the cover with the raw body, or removes it when the body is empty.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function cover( \WP_REST_Request $request ): array {
		Covers::set( $request['id'], $request->get_body() );
		return array( 'ok' => true );
	}

	/**
	 * Deletes an item.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{trashed: bool}
	 */
	public static function delete( \WP_REST_Request $request ): array {
		$item = Items::get( $request['id'] );
		if ( $request['discard'] ) {
			// An upload that was cancelled before the first file arrived. An item with files is left alone.
			if ( ! Files::all( (int) $item->id ) ) {
				Items::erase( $item );
			}
			return array( 'trashed' => false );
		}
		return array( 'trashed' => Bin::item( $item ) );
	}

	/**
	 * Renames or moves files and folders.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function move( \WP_REST_Request $request ): array {
		Files::move( (int) Items::get( $request['id'] )->id, $request['moves'] );
		return array( 'ok' => true );
	}

	/**
	 * Deletes files and folders.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{trashed: bool}
	 */
	public static function remove( \WP_REST_Request $request ): array {
		$item    = Items::get( $request['id'] );
		$trashed = true;
		foreach ( $request['paths'] as $path ) {
			$trashed = Bin::path( $item, $path ) && $trashed;
		}
		return array( 'trashed' => $trashed );
	}

	/**
	 * Address that opens a page of an item in a sandbox.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{url: string, sandbox: string}
	 */
	public static function address( \WP_REST_Request $request ): array {
		$item = Items::get( $request['id'] );
		return array(
			'url'     => Page::address( Access::sign( (int) $item->id ), $request['file'] ),
			'sandbox' => Page::sandbox( (bool) $item->scripts ),
		);
	}

	/**
	 * Renames, merges or removes a category.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function category( \WP_REST_Request $request ): array {
		Items::rename_category( $request['from'], $request['to'] );
		return array( 'ok' => true );
	}

	/**
	 * Remembers what the current user opened or finished.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function progress( \WP_REST_Request $request ): array {
		Progress::mark( Files::get( $request['file'] ), $request['done'] );
		return array( 'ok' => true );
	}

	/**
	 * Announces an upload.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{upload: string, chunk: int, skip: int[]}
	 */
	public static function upload( \WP_REST_Request $request ): array {
		return Uploads::begin( $request['item'], $request['folder'], $request['files'], $request['conflict'] );
	}

	/**
	 * Receives a chunk as the raw body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{received: int, file: int}
	 */
	public static function chunk( \WP_REST_Request $request ): array {
		return Uploads::receive( $request['upload'], $request['file'], $request['offset'], $request->get_body() );
	}

	/**
	 * Ends an upload, finished or cancelled. Complete files are in the item already.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function end( \WP_REST_Request $request ): array {
		Storage::resume( $request['upload'], 'upload' );
		Storage::finish( $request['upload'] );
		return array( 'ok' => true );
	}

	/**
	 * Checks a ZIP and plans to unpack it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{job: string, total: int}
	 */
	public static function unpack( \WP_REST_Request $request ): array {
		return Unpacker::begin( Files::get( $request['file'] ), $request['folder'], $request['strip'], $request['remove'] );
	}

	/**
	 * Unpacks for a few seconds.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{done: int, total: int, finished: bool}
	 */
	public static function step( \WP_REST_Request $request ): array {
		return Unpacker::step( $request['job'] );
	}

	/**
	 * Stops unpacking. Files that are unpacked already stay.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function cancel( \WP_REST_Request $request ): array {
		Storage::resume( $request['job'], 'unpack' );
		Storage::finish( $request['job'] );
		return array( 'ok' => true );
	}

	/**
	 * Checks from the outside whether the folder is closed.
	 *
	 * @return array{state: string, stale: bool}
	 */
	public static function check_folder(): array {
		Storage::check();
		return Storage::exposure();
	}

	/**
	 * Settles a missing folder, or one from another installation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, bool>
	 */
	public static function settle_folder( \WP_REST_Request $request ): array {
		Storage::settle( $request['choice'] );
		return array( 'ok' => true );
	}
}
