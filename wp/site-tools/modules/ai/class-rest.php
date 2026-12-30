<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Lets administrators set up a provider and editors ask for suggestions. No route returns a key or changes content.
 */
final class Rest {

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$provider = array(
			'type'     => 'string',
			'required' => true,
			'enum'     => array_keys( Providers::all() ),
		);
		$admin    = static fn() => current_user_can( 'manage_options' );
		register_rest_route(
			'liteforge/v1',
			'/ai/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static fn() => rest_ensure_response( self::status() ),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/ai/key',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => $admin,
					'callback'            => array( self::class, 'save_key' ),
					'args'                => array(
						'provider' => $provider,
						'key'      => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 2000,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => $admin,
					'callback'            => array( self::class, 'delete_key' ),
					'args'                => array( 'provider' => $provider ),
				),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/ai/models',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => array( self::class, 'load_models' ),
				'args'                => array( 'provider' => $provider ),
			)
		);
		$text = static fn( int $length ): array => array(
			'type'      => 'string',
			'default'   => '',
			'maxLength' => $length,
		);
		register_rest_route(
			'liteforge/v1',
			'/ai/suggest',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( self::class, 'may_suggest' ),
				'callback'            => array( self::class, 'suggest' ),
				'args'                => array(
					'task'    => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Tasks::names(),
					),
					'post'    => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'text'    => $text( 1000000 ),
					'title'   => $text( 2000 ),
					'tone'    => array(
						'type'    => 'string',
						'default' => 'plain',
						'enum'    => array_keys( Tasks::tones() ),
					),
					'image'   => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'consent' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Whether the current user may ask for suggestions for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function may_suggest( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'edit_post', (int) $request['post'] ) ) {
			return false;
		}
		return can_use() ? true : Reasons::error( 'role' );
	}

	/**
	 * Returns suggestions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function suggest( \WP_REST_Request $request ) {
		if ( 'alt' === $request['task'] ) {
			if ( ! $request['consent'] ) {
				return new \WP_Error( 'lfst_ai_consent', __( 'Agree to send the image first.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
			if ( ! wp_attachment_is_image( $request['image'] ) || ! current_user_can( 'read_post', $request['image'] ) ) {
				return Reasons::error( 'file' );
			}
		}
		$result = Tasks::run( $request['task'], $request['text'], $request['title'], $request['tone'], $request['image'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Saves a key after asking the provider whether it works.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_key( \WP_REST_Request $request ) {
		$id  = $request['provider'];
		$key = Providers::clean_key( $request['key'] );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		if ( ! Providers::has_store() ) {
			return new \WP_Error( 'lfst_ai_store', __( 'Keys cannot be saved, because the Connections feature is not part of this theme.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( 'custom' === $id && '' === Providers::host( $id ) ) {
			return new \WP_Error( 'lfst_ai_no_address', __( 'Save the address of the service first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$check = Models::load( $id, $key );
		if ( is_wp_error( $check ) && in_array( $check->get_error_code(), array( 'lfst_ai_key', 'lfst_ai_address', 'lfst_ai_moved', 'lfst_ai_prevented' ), true ) ) {
			return $check;
		}
		$saved = Connections\save_credential( Providers::credential_id( $id ), $key, 'custom' === $id ? Providers::host( $id ) : '' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return rest_ensure_response( self::status( is_wp_error( $check ) ? $check->get_error_message() : '' ) );
	}

	/**
	 * Deletes a key at once. Keys do not go to the trash.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function delete_key( \WP_REST_Request $request ): \WP_REST_Response {
		if ( Providers::has_store() ) {
			Connections\delete_credential( Providers::credential_id( $request['provider'] ) );
		}
		Models::forget( $request['provider'] );
		return rest_ensure_response( self::status() );
	}

	/**
	 * Loads the list of models again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function load_models( \WP_REST_Request $request ) {
		$key = Providers::key( $request['provider'] );
		if ( '' === $key ) {
			return new \WP_Error( 'lfst_ai_no_key', __( 'Save a key first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$loaded = Models::load( $request['provider'], $key );
		return is_wp_error( $loaded ) ? $loaded : rest_ensure_response( self::status() );
	}

	/**
	 * Everything the settings screen shows. Holds no key.
	 *
	 * @param string $warning Problem that did not stop the action.
	 * @return array<string, mixed>
	 */
	private static function status( string $warning = '' ): array {
		$providers = array();
		foreach ( Providers::all() as $id => $provider ) {
			$providers[] = array(
				'id'     => $id,
				'name'   => $provider['name'],
				'host'   => Providers::host( $id ),
				'keys'   => $provider['keys'],
				'key'    => Providers::key_state( $id ),
				'models' => Models::known( $id ),
			);
		}
		$connection = Client::connection();
		return array(
			'providers' => $providers,
			'ready'     => ! is_wp_error( $connection ),
			'message'   => is_wp_error( $connection ) ? $connection->get_error_message() : '',
			'warning'   => $warning,
			'roles'     => Ai::roles(),
			'month'     => Usage::this_month(),
			'usage'     => Usage::report(),
		);
	}
}
