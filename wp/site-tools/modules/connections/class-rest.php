<?php
/**
 * REST routes of the settings screen.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Saves keys, tests and disconnects. No route returns a key.
 */
final class Rest {

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$cards = array_merge( array_keys( Catalog::tags() ), array_map( static fn( string $id ) => 'verify-' . $id, array_keys( Catalog::verifications() ) ), array_keys( Catalog::services() ) );
		$id    = static fn( array $allowed ) => array(
			'type'     => 'string',
			'required' => true,
			'enum'     => $allowed,
		);
		self::route( 'status', 'GET', static fn() => Status::all() );
		self::route(
			'key',
			'POST',
			array( self::class, 'save_key' ),
			array(
				'id'    => $id( array_keys( self::credentials() ) ),
				'value' => array(
					'type'      => 'string',
					'required'  => true,
					'maxLength' => 16384,
				),
			)
		);
		self::route( 'test', 'POST', array( self::class, 'test' ), array( 'id' => $id( $cards ) ) );
		self::route( 'disconnect', 'POST', array( self::class, 'disconnect' ), array( 'id' => $id( $cards ) ) );
		self::route(
			'google',
			'GET',
			static fn( \WP_REST_Request $request ) => Google::report( $request['refresh'] ),
			array(
				'refresh' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route(
			'log',
			'DELETE',
			static function () {
				Queue::clear_log();
				return Status::all();
			}
		);
	}

	/**
	 * Registers one administrator route.
	 *
	 * @param string               $path     Path below /connections/.
	 * @param string               $method   HTTP method.
	 * @param callable             $callback Returns data or an error.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $method, callable $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/connections/' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'callback'            => static fn( \WP_REST_Request $request ) => rest_ensure_response( $callback( $request ) ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Keys that can be saved through REST.
	 *
	 * @return array<string, array{check?: callable}>
	 */
	private static function credentials(): array {
		$own = array_map( static fn() => array(), Catalog::services() );
		/**
		 * Filters which keys an administrator can save through liteforge/v1/connections/key.
		 *
		 * @param array<string, array{check?: callable}> $credentials Keyed by credential identifier. The optional check
		 *                                                            receives the trimmed value and returns the value to
		 *                                                            store or a WP_Error.
		 */
		return $own + (array) apply_filters( 'lfst_credentials', array() );
	}

	/**
	 * Saves a key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function save_key( \WP_REST_Request $request ) {
		$id   = $request['id'];
		$note = '';
		if ( isset( Catalog::services()[ $id ] ) ) {
			$clean = Catalog::clean_key( $id, $request['value'] );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$value = $clean['value'];
			$note  = $clean['note'];
		} else {
			$check = self::credentials()[ $id ]['check'] ?? null;
			$value = trim( $request['value'] );
			$value = is_callable( $check ) ? $check( $value ) : $value;
			if ( is_wp_error( $value ) ) {
				return $value;
			}
		}
		$saved = Vault::save( $id, (string) $value, $note );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( 'google' === $id ) {
			Google::forget();
		}
		return isset( Catalog::services()[ $id ] ) ? Status::all() : Vault::status( $id );
	}

	/**
	 * Tests a connection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function test( \WP_REST_Request $request ) {
		$id = $request['id'];
		if ( str_starts_with( $id, 'verify-' ) ) {
			return self::test_verification( substr( $id, 7 ) );
		}
		if ( isset( Catalog::tags()[ $id ] ) ) {
			return Catalog::invalid( __( 'This tag runs in the browser of your visitors, so it cannot be tested from here.', 'liteforge-site-tools' ) );
		}
		return 'google' === $id ? Google::test() : Services::test( $id );
	}

	/**
	 * Opens the public home page and looks for the ownership tag.
	 *
	 * @param string $service Verification identifier.
	 * @return array{message: string}|\WP_Error
	 */
	private static function test_verification( string $service ) {
		$tokens = Front::verifications()[ $service ] ?? array();
		if ( ! $tokens ) {
			return Catalog::invalid( __( 'Save a tag first.', 'liteforge-site-tools' ) );
		}
		$fail     = static fn( string $message ) => new \WP_Error( 'lfst_connections_test', $message, array( 'status' => 502 ) );
		$response = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: technical error message. */
			return $fail( sprintf( __( 'The home page could not be opened from the server: %s', 'liteforge-site-tools' ), $response->get_error_message() ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			/* translators: %d: HTTP status code. */
			return $fail( sprintf( __( 'The home page answered with status %d instead of 200, so other services may not see the tag either.', 'liteforge-site-tools' ), $status ) );
		}
		if ( array_diff( $tokens, Front::find_tokens( wp_remote_retrieve_body( $response ), Catalog::verifications()[ $service ]['meta'] ) ) ) {
			return $fail( __( 'The tag is not on the public home page. If the site uses a page cache, clear it and test again.', 'liteforge-site-tools' ) );
		}
		return array( 'message' => __( 'The tag is on the public home page. Now press Verify on the other site.', 'liteforge-site-tools' ) );
	}

	/**
	 * Settings that belong to a connection.
	 *
	 * @param string               $id       Card identifier.
	 * @param array<string, mixed> $settings Current settings.
	 * @return array<string, mixed> Empty when nothing is set.
	 */
	private static function parts( string $id, array $settings ): array {
		$pick = static fn( string $list, string $key ) => array_values( array_filter( $settings[ $list ], static fn( array $row ) => $row[ $key ] === $id ) );
		if ( str_starts_with( $id, 'verify-' ) ) {
			$tokens = $settings['verification'][ substr( $id, 7 ) ];
			return $tokens ? array( 'verification' => array( substr( $id, 7 ) => $tokens ) ) : array();
		}
		if ( isset( Catalog::tags()[ $id ] ) ) {
			$tag    = $settings['tags'][ $id ];
			$events = $pick( 'events', 'platform' );
			return '' !== $tag['id'] || $events ? array(
				'tags'   => array( $id => $tag ),
				'events' => $events,
			) : array();
		}
		$forms   = $pick( 'forms', 'service' );
		$default = Plugin::module( 'connections' )->schema()['properties'][ $id ]['default'];
		return $forms || $settings[ $id ] !== $default ? array(
			'forms' => $forms,
			$id     => $settings[ $id ],
		) : array();
	}

	/**
	 * Removes a connection. Its settings go to the trash. Its key and its waiting messages are deleted at once.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public static function disconnect( \WP_REST_Request $request ): array {
		$id       = $request['id'];
		$settings = Connections::settings();
		$parts    = self::parts( $id, $settings );
		$defaults = Plugin::module( 'connections' )->schema()['properties'];
		if ( $parts ) {
			$names = array_column( Catalog::verifications(), 'name' );
			$name  = Catalog::tags()[ $id ]['name'] ?? Catalog::services()[ $id ]['name'] ?? $names[ array_search( substr( $id, 7 ), array_keys( Catalog::verifications() ), true ) ];
			/** This filter is documented in ARCHITECTURE.md. */
			apply_filters( 'lfst_trash_record', false, 'lfst_connection', $id, $name, $parts );
			foreach ( $parts as $key => $value ) {
				if ( 'events' === $key || 'forms' === $key ) {
					$settings[ $key ] = array_values( array_filter( $settings[ $key ], static fn( array $row ) => ! in_array( $row, $value, true ) ) );
				} elseif ( 'tags' === $key || 'verification' === $key ) {
					$inner                      = (string) array_key_first( $value );
					$settings[ $key ][ $inner ] = $defaults[ $key ]['default'][ $inner ];
				} else {
					$settings[ $key ] = $defaults[ $key ]['default'];
				}
			}
			// Written directly: what remains was checked when it was saved, and a problem in another connection must
			// not keep this one from being removed.
			update_option( Settings::option( 'connections' ), $settings, true );
		}
		if ( isset( Catalog::services()[ $id ] ) ) {
			Vault::delete( $id );
			Queue::forget( $id );
			Google::forget();
		}
		return array(
			'status'   => Status::all(),
			'settings' => $settings,
		);
	}

	/**
	 * Puts the settings of a connection back from the trash.
	 *
	 * @param bool|\WP_Error       $restored Result so far.
	 * @param string               $type     Record type.
	 * @param string               $id       Card identifier.
	 * @param array<string, mixed> $data     Settings that belong to it.
	 * @return bool|\WP_Error
	 */
	public static function restore( $restored, $type = '', $id = '', $data = array() ) {
		if ( 'lfst_connection' !== $type || true === $restored ) {
			return $restored;
		}
		$settings = Connections::settings();
		if ( self::parts( (string) $id, $settings ) ) {
			return new \WP_Error( 'lfst_connection_exists', __( 'This connection has been set up again. Disconnect it before you restore the old settings.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		foreach ( (array) $data as $key => $value ) {
			if ( 'events' === $key || 'forms' === $key ) {
				$settings[ $key ] = array_merge( $settings[ $key ], $value );
			} elseif ( isset( $settings[ $key ] ) ) {
				$settings[ $key ] = array_replace( $settings[ $key ], $value );
			}
		}
		$saved = Settings::update( Plugin::module( 'connections' ), $settings );
		return is_wp_error( $saved ) ? $saved : true;
	}
}
