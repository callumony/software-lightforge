<?php
/**
 * Settings storage and REST access.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * Stores one validated option per module.
 */
final class Settings {

	/**
	 * Defaults by language and module. Some modules describe dozens of settings, and most are asked for several times.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $defaults = array();

	/**
	 * Reads the settings of several modules, and other options, with one query.
	 *
	 * @param string[] $ids   Module identifiers.
	 * @param string[] $other Names of other options.
	 * @return void
	 */
	public static function prime( array $ids, array $other ): void {
		wp_prime_option_caches( array_merge( array_map( array( self::class, 'option' ), $ids ), $other ) );
	}

	/**
	 * Returns a module's settings merged over its schema defaults.
	 *
	 * @param Module $module Module to read.
	 * @return array<string, mixed>
	 */
	public static function get( Module $module ): array {
		$stored   = get_option( self::option( $module->id() ), array() );
		$defaults = self::defaults( $module );
		return array_merge( $defaults, is_array( $stored ) ? array_intersect_key( $stored, $defaults ) : array() );
	}

	/**
	 * Default value of every setting.
	 *
	 * @param Module $module Module to read.
	 * @return array<string, mixed>
	 */
	private static function defaults( Module $module ): array {
		$key = determine_locale() . ' ' . $module->id();
		if ( isset( self::$defaults[ $key ] ) ) {
			return self::$defaults[ $key ];
		}
		$defaults = array();
		foreach ( $module->schema()['properties'] ?? array() as $name => $property ) {
			$defaults[ $name ] = $property['default'] ?? null;
		}
		if ( did_action( 'init' ) ) {
			// Before that, translations and post types are not complete.
			self::$defaults[ $key ] = $defaults;
		}
		return $defaults;
	}

	/**
	 * Validates, sanitizes and saves a module's settings.
	 *
	 * @param Module               $module Module to update.
	 * @param array<string, mixed> $values Partial or full settings.
	 * @return array<string, mixed>|\WP_Error Saved settings or the validation error.
	 */
	public static function update( Module $module, array $values ) {
		$schema                         = $module->schema();
		$schema['type']                 = 'object';
		$schema['additionalProperties'] = false;
		$merged                         = array_merge( self::get( $module ), $values );
		$valid                          = rest_validate_value_from_schema( $merged, $schema, $module->id() );
		if ( is_wp_error( $valid ) ) {
			$valid->add_data( array( 'status' => 400 ) );
			return $valid;
		}
		$clean = rest_sanitize_value_from_schema( $merged, $schema, $module->id() );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		/**
		 * Filters a module's settings after schema validation and before they are saved.
		 *
		 * @param array  $clean  Sanitized settings.
		 * @param Module $module Module being saved.
		 */
		$clean = apply_filters( 'lfst_sanitize_settings', $clean, $module );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		update_option( self::option( $module->id() ), $clean, true );
		/**
		 * Fires after a module's settings are saved.
		 *
		 * @param string $id    Module identifier.
		 * @param array  $clean Saved settings.
		 */
		do_action( 'lfst_settings_saved', $module->id(), $clean );
		return $clean;
	}

	/**
	 * Option name for a module.
	 *
	 * @param string $id Module identifier.
	 * @return string
	 */
	public static function option( string $id ): string {
		return 'lfst_' . str_replace( '-', '_', $id );
	}

	/**
	 * Registers REST routes for module settings and module switches.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$permission = static fn() => current_user_can( 'manage_options' );
		register_rest_route(
			'liteforge/v1',
			'/modules',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $permission,
					'callback'            => static fn() => rest_ensure_response( Plugin::describe() ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $permission,
					'callback'            => static function ( \WP_REST_Request $request ) {
						Plugin::set_enabled( $request['enabled'] );
						return rest_ensure_response( Plugin::describe() );
					},
					'args'                => array(
						'enabled' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array(
								'type' => 'string',
								'enum' => array_keys( Plugin::modules() ),
							),
						),
					),
				),
			)
		);
		foreach ( Plugin::modules() as $module ) {
			register_rest_route(
				'liteforge/v1',
				'/settings/' . $module->id(),
				array(
					array(
						'methods'             => 'GET',
						'permission_callback' => $permission,
						'callback'            => static fn() => rest_ensure_response( self::get( $module ) ),
					),
					array(
						'methods'             => 'POST',
						'permission_callback' => $permission,
						'callback'            => static function ( \WP_REST_Request $request ) use ( $module ) {
							$body = $request->get_json_params();
							if ( ! is_array( $body ) ) {
								return new \WP_Error( 'lfst_invalid_body', __( 'Send settings as a JSON object.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
							}
							return rest_ensure_response( self::update( $module, $body ) );
						},
					),
				)
			);
		}
	}
}
