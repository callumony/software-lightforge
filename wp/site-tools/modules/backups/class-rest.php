<?php
/**
 * REST routes of the Backups screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs the right to manage backups. Restoring needs more.
 */
final class Rest {

	/** Seconds of work for one request from the browser. */
	private const SECONDS = 5;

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
		$id       = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => Records::ID,
		);
		$parts    = array(
			'type'        => 'array',
			'required'    => true,
			'minItems'    => 1,
			'uniqueItems' => true,
			'items'       => array(
				'type' => 'string',
				'enum' => Parts::ALL,
			),
		);
		$password = array(
			'type'      => 'string',
			'default'   => '',
			'maxLength' => 200,
			// Text cleaning would change the password.
			'sanitize'  => false,
		);
		$token    = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => '^[0-9a-f]{32}$',
		);
		$count    = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 0,
		);
		$flag     = array(
			'type'    => 'boolean',
			'default' => false,
		);
		self::route( '', 'GET', 'index' );
		self::route( '/start', 'POST', 'start', compact( 'parts', 'password' ) );
		self::route( '/step', 'POST', 'step', compact( 'password' ) );
		self::route( '/cancel', 'POST', 'cancel' );
		self::route( '/dismiss', 'POST', 'dismiss' );
		self::route( '/verify', 'POST', 'verify', compact( 'id' ) );
		self::route( '/send', 'POST', 'send', compact( 'id' ) );
		self::route(
			'/delete',
			'POST',
			'delete',
			array(
				'id'     => $id,
				'last'   => $flag,
				'copies' => $flag,
			)
		);
		self::route( '/preview', 'POST', 'preview', compact( 'id', 'password' ) );
		self::route(
			'/restore',
			'POST',
			'restore',
			array(
				'id'      => $id,
				'parts'   => $parts,
				'confirm' => array( 'required' => true ) + $flag,
			),
			array( Access::class, 'restore' )
		);
		self::route(
			'/upload',
			'POST',
			'upload',
			array(
				'sizes' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => 1000,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 5 * GB_IN_BYTES,
					),
				),
			)
		);
		self::route(
			'/upload/chunk',
			'POST',
			'chunk',
			array(
				'upload' => $token,
				'file'   => $count,
				'offset' => $count,
			)
		);
		self::route( '/import', 'POST', 'import', array( 'upload' => $token ) );
		self::route(
			'/secret',
			'POST',
			'secret',
			array(
				'name'  => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => Secrets::NAMES,
				),
				'value' => array( 'required' => true ) + $password,
			)
		);
		self::route( '/check-folder', 'POST', 'check_folder' );
		self::route(
			'/test-copy',
			'POST',
			'test_copy',
			array(
				'destination' => array(
					'type'    => 'string',
					'default' => 's3',
					'pattern' => '^[a-z0-9-]{1,40}$',
				),
			)
		);
		self::route(
			'/continue',
			'POST',
			'proceed',
			array(
				'token' => array(
					'type'     => 'string',
					'required' => true,
					'pattern'  => '^[0-9a-f]{48}$',
				),
			),
			static fn( \WP_REST_Request $request ): bool => is_string( $request['token'] ) && Job::is_token( $request['token'] )
		);
	}

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /backups.
	 * @param string               $method   HTTP method.
	 * @param string               $callback Method of this class.
	 * @param array<string, mixed> $args     Argument schemas. Key "sanitize" set to false keeps text unchanged.
	 * @param callable|null        $allowed  Permission check. Managing backups when left out.
	 * @return void
	 */
	private static function route( string $path, string $method, string $callback, array $args = array(), ?callable $allowed = null ): void {
		foreach ( $args as &$arg ) {
			$arg['validate_callback'] = 'rest_validate_request_arg';
			if ( $arg['sanitize'] ?? true ) {
				$arg['sanitize_callback'] = 'rest_sanitize_request_arg';
			}
			unset( $arg['sanitize'] );
		}
		unset( $arg );
		register_rest_route(
			'liteforge/v1',
			'/backups' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => $allowed ?? array( Access::class, 'manage' ),
				'args'                => $args,
				'callback'            => static function ( \WP_REST_Request $request ) use ( $callback ) {
					try {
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
	 * Everything the screen shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function index(): array {
		$settings = Backups::settings();
		$problem  = '';
		$root     = '';
		try {
			Archive::check();
			$root = Storage::root();
		} catch ( Problem $error ) {
			$problem = $error->getMessage();
		}
		$plan     = wp_next_scheduled( Schedule::RUN );
		$exposure = Storage::exposure();
		$labels   = array();
		foreach ( Parts::labels() as $id => $label ) {
			$labels[] = compact( 'id', 'label' );
		}
		return array(
			'backups'     => array_map( array( Records::class, 'view' ), Records::all() ),
			'last'        => Records::last_verified(),
			'job'         => Job::view( Job::get() ),
			'problem'     => $problem,
			'next'        => (int) $plan,
			'overdue'     => $plan && $plan < time() - HOUR_IN_SECONDS,
			'parts'       => $labels,
			'storage'     => array(
				'folder' => $root,
				'state'  => $exposure['state'],
				'free'   => '' === $root ? null : Storage::free( $root ),
				'rules'  => 'open' === $exposure['state'] ? Storage::rules() : null,
			),
			'can_encrypt' => Archive::can_encrypt(),
			'can_restore' => Access::restore() && ! is_multisite(),
			'network'     => is_multisite(),
			'secrets'     => array_map( array( Secrets::class, 'state' ), array_combine( Secrets::NAMES, Secrets::NAMES ) ),
			'unlocked'    => $settings['encrypt'] && '' === Secrets::get( 'password' ),
			'offsite'     => (bool) Offsite::ready(),
			'download'    => Download::url(),
		);
	}

	/**
	 * Starts a backup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|null
	 * @throws Problem When the password is too short.
	 */
	public static function start( \WP_REST_Request $request ): ?array {
		$password = $request['password'];
		$wrong    = '' === $password ? '' : Secrets::check_password( $password );
		if ( '' !== $wrong ) {
			throw new Problem( $wrong, 'lfst_backup_password_short', 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}
		return Job::view( Job::start_backup( 'manual', $request['parts'], $password ) );
	}

	/**
	 * Works for a few seconds.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public static function step( \WP_REST_Request $request ): array {
		$job = Job::get();
		if ( $job && 'restore' === $job['kind'] && 'running' === $job['state'] && ! Access::restore() ) {
			return array( 'job' => Job::view( $job ) );
		}
		$job = Job::step( self::SECONDS, $request['password'] );
		return array(
			'job'   => Job::view( $job ),
			'nonce' => Restorer::$nonce,
		);
	}

	/**
	 * Continues a job in the background.
	 *
	 * @return array<string, bool>
	 */
	public static function proceed(): array {
		Job::work( true );
		return array( 'ok' => true );
	}

	/**
	 * Cancels the job.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function cancel(): ?array {
		return Job::view( Job::cancel() );
	}

	/**
	 * Hides the result of the last job.
	 *
	 * @return array<string, bool>
	 */
	public static function dismiss(): array {
		Job::dismiss();
		return array( 'ok' => true );
	}

	/**
	 * Checks a backup again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|null
	 * @throws Problem When there is nothing to check.
	 */
	public static function verify( \WP_REST_Request $request ): ?array {
		$record = Records::get( $request['id'] );
		if ( ! $record['volumes'] ) {
			throw new Problem( esc_html__( 'This backup was never finished, so there is nothing to check.', 'liteforge-site-tools' ) );
		}
		return Job::view( Job::start_verify( $record ) );
	}

	/**
	 * Sends a backup to off-site storage.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|null
	 */
	public static function send( \WP_REST_Request $request ): ?array {
		return Job::view( Job::start_send( Records::get( $request['id'] ) ) );
	}

	/**
	 * Deletes a backup. It does not go to the trash, because it would keep using the same disk space there.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{deleted: bool, left: string[]}
	 * @throws Problem When it is in use, or is the last one that works and this was not confirmed.
	 */
	public static function delete( \WP_REST_Request $request ): array {
		$record = Records::get( $request['id'] );
		$job    = Job::view( Job::get() );
		if ( $job && 'running' === $job['state'] && $job['backup'] === $record['id'] ) {
			throw new Problem( esc_html__( 'This backup is in use. Wait until the current work has finished.', 'liteforge-site-tools' ), 'lfst_backup_busy' );
		}
		if ( ! $request['last'] && Records::last_verified() === $record['id'] ) {
			throw new Problem( esc_html__( 'This is the newest backup that works. Confirm that you want to delete it.', 'liteforge-site-tools' ), 'lfst_backup_last' );
		}
		if ( ! Records::delete( $record['id'] ) ) {
			throw new Problem( esc_html__( 'The backup could not be deleted completely. The web server may not be allowed to delete these files.', 'liteforge-site-tools' ), 'lfst_backup_write', 500 );
		}
		return array(
			'deleted' => true,
			'left'    => $request['copies'] ? Offsite::forget( $record ) : array(),
		);
	}

	/**
	 * Shows what a restore would change.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 * @throws Problem When the backup cannot be restored.
	 */
	public static function preview( \WP_REST_Request $request ): array {
		$record = Records::get( $request['id'] );
		if ( 'verified' !== $record['status'] ) {
			throw new Problem( esc_html__( 'This backup is not complete, so it cannot be restored.', 'liteforge-site-tools' ), 'lfst_backup_unverified' );
		}
		return Preview::make( $record, $request['password'] );
	}

	/**
	 * Starts a restore.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|null
	 * @throws Problem When it was not confirmed.
	 */
	public static function restore( \WP_REST_Request $request ): ?array {
		if ( ! $request['confirm'] ) {
			throw new Problem( esc_html__( 'Confirm that you want to replace the current site.', 'liteforge-site-tools' ), 'lfst_backup_confirm', 400 );
		}
		$job = Job::start_restore( Records::get( $request['id'] ), $request['parts'] );
		// This browser gets through while visitors see the maintenance message.
		Maintenance::let_in( $job['restore']['key'] );
		return Job::view( $job );
	}

	/**
	 * Prepares an upload.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{upload: string, chunk: int}
	 */
	public static function upload( \WP_REST_Request $request ): array {
		return Importer::begin( $request['sizes'] );
	}

	/**
	 * Receives a chunk of an upload as the raw body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{received: int}
	 */
	public static function chunk( \WP_REST_Request $request ): array {
		return array( 'received' => Importer::receive( $request['upload'], $request['file'], $request['offset'], $request->get_body() ) );
	}

	/**
	 * Checks an upload.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|null
	 */
	public static function import( \WP_REST_Request $request ): ?array {
		return Job::view( Job::start_import( $request['upload'] ) );
	}

	/**
	 * Saves or removes a password or key. It is never sent back.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{state: string}|\WP_Error
	 */
	public static function secret( \WP_REST_Request $request ) {
		$saved = Secrets::set( $request['name'], $request['value'] );
		return is_wp_error( $saved ) ? $saved : array( 'state' => Secrets::state( $request['name'] ) );
	}

	/**
	 * Checks from the outside whether the folder is closed.
	 *
	 * @return array{state: string, checked: int}
	 */
	public static function check_folder(): array {
		Storage::root();
		return Storage::exposure( true );
	}

	/**
	 * Tests an off-site destination.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{message: string}
	 * @throws Problem When it does not work.
	 */
	public static function test_copy( \WP_REST_Request $request ): array {
		$place = Offsite::destinations()[ $request['destination'] ] ?? null;
		if ( ! $place ) {
			throw new Problem( esc_html__( 'There is no such destination.', 'liteforge-site-tools' ), 'lfst_backup_not_found', 404 );
		}
		try {
			$place->test();
		} catch ( \Exception $error ) {
			throw new Problem( $error->getMessage(), 'lfst_backup_copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}
		return array( 'message' => __( 'It works. A small test file was written and deleted.', 'liteforge-site-tools' ) );
	}
}
