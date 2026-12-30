<?php
/**
 * REST routes of the brand kit.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Routes below liteforge/v1/brand.
 */
final class Rest {

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		$base   = array(
			'type'      => 'string',
			'required'  => true,
			'maxLength' => 64,
		);
		$colors = array(
			'theme'  => Colors::schema() + array( 'required' => true ),
			'custom' => Colors::schema() + array( 'required' => true ),
		);
		$slug   = array(
			'type'    => 'string',
			'pattern' => '^[A-Za-z0-9_-]{0,200}$',
		);
		$id     = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 0,
		);

		self::route( '', 'GET', static fn() => true );
		self::route(
			'/colors',
			'POST',
			array( self::class, 'save_colors' ),
			$colors + array(
				'removed' => Colors::removed_schema(),
				'base'    => $base,
			)
		);
		self::route(
			'/fonts',
			'POST',
			array( self::class, 'save_fonts' ),
			array(
				'text'    => $slug,
				'heading' => $slug,
				'base'    => $base,
			)
		);
		self::route( '/fonts/upload', 'POST', array( self::class, 'upload_font' ), self::upload_args() );
		self::route( '/undo', 'POST', static fn() => Styles::undo() );
		self::route( '/palettes', 'POST', array( self::class, 'save_palette' ), array( 'name' => Palettes::name_schema() + array( 'required' => true ) ) + $colors );
		self::route( '/palettes/(?P<id>[a-z0-9-]{8,40})', 'DELETE', static fn( \WP_REST_Request $request ) => Palettes::delete( $request['id'] ) );
		self::route( '/palettes/(?P<id>[a-z0-9-]{8,40})/use', 'POST', array( self::class, 'use_palette' ), array( 'base' => $base ) );
		self::route( '/logo', 'POST', static fn( \WP_REST_Request $request ) => Pictures::set_main( $request['id'] ), array( 'id' => $id ) );
		self::route( '/icon', 'POST', static fn( \WP_REST_Request $request ) => Pictures::set_icon( $request['id'] ), array( 'id' => $id ) );
		self::route( '/sharing', 'POST', static fn( \WP_REST_Request $request ) => Sharing::save( $request['values'] ), array( 'values' => Sharing::schema() + array( 'required' => true ) ) );
		self::plain_route( '/pairs', 'GET', static fn() => ( new Pairs() )->find() );
		self::plain_route( '/export', 'GET', static fn() => Kit::export() );
		self::plain_route(
			'/import',
			'POST',
			array( self::class, 'import' ),
			array(
				'kit'   => array(
					'type'     => 'object',
					'required' => true,
				),
				'apply' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
	}

	/**
	 * Fields sent with a font file.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function upload_args(): array {
		return array(
			'name'     => array(
				'type'      => 'string',
				'required'  => true,
				'maxLength' => 60,
			),
			'weight'   => array(
				'type'    => 'string',
				'enum'    => array( '100', '200', '300', '400', '500', '600', '700', '800', '900', '100 900' ),
				'default' => '400',
			),
			'style'    => array(
				'type'    => 'string',
				'enum'    => array( 'normal', 'italic' ),
				'default' => 'normal',
			),
			'fallback' => array(
				'type'    => 'string',
				'enum'    => array( 'sans-serif', 'serif', 'monospace', 'cursive' ),
				'default' => 'sans-serif',
			),
			'licence'  => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
	}

	/**
	 * Whether the current user may use this screen. It changes site options and styles, so both rights are needed.
	 *
	 * @return bool
	 */
	public static function permission(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'edit_theme_options' );
	}

	/**
	 * Adds a route that answers with the result of its callback.
	 *
	 * @param string   $path     Path below liteforge/v1/brand.
	 * @param string   $method   HTTP method.
	 * @param callable $callback Callback.
	 * @param array    $args     Argument schemas.
	 * @return void
	 */
	private static function plain_route( string $path, string $method, callable $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/brand' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => array( self::class, 'permission' ),
				'callback'            => $callback,
				'args'                => $args,
			)
		);
	}

	/**
	 * Adds a route that answers with everything the screen shows, after its callback has done its work.
	 *
	 * @param string   $path     Path below liteforge/v1/brand.
	 * @param string   $method   HTTP method.
	 * @param callable $callback Callback that returns true or an error.
	 * @param array    $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $method, callable $callback, array $args = array() ): void {
		self::plain_route(
			$path,
			$method,
			static function ( \WP_REST_Request $request ) use ( $callback ) {
				$result = $callback( $request );
				return is_wp_error( $result ) ? $result : self::state();
			},
			$args
		);
	}

	/**
	 * Everything the screen shows.
	 *
	 * @return array<string, mixed>
	 */
	private static function state(): array {
		$colors = Colors::current();
		return array(
			'blockTheme' => wp_is_block_theme(),
			'theme'      => html_entity_decode( (string) wp_get_theme()->get( 'Name' ), ENT_QUOTES, 'UTF-8' ),
			'base'       => Styles::fingerprint(),
			'undo'       => Styles::undo_info(),
			'revisions'  => Styles::has_revisions(),
			'colors'     => $colors,
			'basics'     => ( new Pairs() )->basics(),
			'palettes'   => Palettes::describe( $colors ),
			'fonts'      => Fonts::state(),
			'pictures'   => Pictures::state(),
			'sharing'    => Sharing::state(),
			'login'      => array( 'picture' => Pictures::describe( Login::settings()['picture'] ) ),
			'urls'       => array(
				'home'     => home_url( '/' ),
				'login'    => add_query_arg( 'action', 'lostpassword', wp_login_url() ),
				'editor'   => admin_url( 'site-editor.php?p=' . rawurlencode( '/styles' ) ),
				'fonts'    => admin_url( 'font-library.php' ),
				'features' => admin_url( 'admin.php?page=liteforge-site-tools' ),
			),
		);
	}

	/**
	 * Saves the colours of the site.
	 *
	 * @param \WP_REST_Request $request Request with theme, custom, removed and base.
	 * @return true|\WP_Error
	 */
	public static function save_colors( \WP_REST_Request $request ) {
		$conflict = Styles::conflict( $request['base'] );
		if ( $conflict ) {
			return $conflict;
		}
		$theme  = Colors::check( $request['theme'] );
		$custom = Colors::check( $request['custom'] );
		if ( is_wp_error( $theme ) || is_wp_error( $custom ) ) {
			return is_wp_error( $theme ) ? $theme : $custom;
		}
		$removed = Colors::check_removed( $request['removed'], $theme, $custom );
		if ( is_wp_error( $removed ) ) {
			return $removed;
		}
		return Styles::save( Colors::put( Styles::config(), $theme, $custom, $removed ), __( 'Colors changed', 'liteforge-site-tools' ) );
	}

	/**
	 * Saves the fonts of text and headings.
	 *
	 * @param \WP_REST_Request $request Request with text, heading and base.
	 * @return true|\WP_Error
	 */
	public static function save_fonts( \WP_REST_Request $request ) {
		$conflict = Styles::conflict( $request['base'] );
		if ( $conflict ) {
			return $conflict;
		}
		$choices = array_filter(
			array(
				'text'    => $request['text'],
				'heading' => $request['heading'],
			),
			'is_string'
		);
		$config  = Fonts::put( Styles::config(), $choices );
		return is_wp_error( $config ) ? $config : Styles::save( $config, __( 'Fonts changed', 'liteforge-site-tools' ) );
	}

	/**
	 * Installs a font file.
	 *
	 * @param \WP_REST_Request $request Request with a file and its details.
	 * @return true|\WP_Error
	 */
	public static function upload_font( \WP_REST_Request $request ) {
		$file   = $request->get_file_params()['file'] ?? array();
		$result = Fonts::upload( is_array( $file ) ? $file : array(), $request->get_params() );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Saves a named palette.
	 *
	 * @param \WP_REST_Request $request Request with name, theme and custom.
	 * @return true|\WP_Error
	 */
	public static function save_palette( \WP_REST_Request $request ) {
		$theme  = Colors::check( $request['theme'] );
		$custom = Colors::check( $request['custom'] );
		if ( is_wp_error( $theme ) || is_wp_error( $custom ) ) {
			return is_wp_error( $theme ) ? $theme : $custom;
		}
		return Palettes::add( $request['name'], $theme, $custom );
	}

	/**
	 * Switches the site to a named palette.
	 *
	 * @param \WP_REST_Request $request Request with id and base.
	 * @return true|\WP_Error
	 */
	public static function use_palette( \WP_REST_Request $request ) {
		$conflict = Styles::conflict( $request['base'] );
		$palette  = $conflict ? $conflict : Palettes::find( $request['id'] );
		if ( is_wp_error( $palette ) ) {
			return $palette;
		}
		foreach ( array( 'theme', 'custom' ) as $part ) {
			$palette[ $part ] = Colors::check( $palette[ $part ] );
			if ( is_wp_error( $palette[ $part ] ) ) {
				return $palette[ $part ];
			}
		}
		/* translators: %s: palette name. */
		return Styles::save( Palettes::put( Styles::config(), $palette ), sprintf( __( 'Switched to the palette “%s”', 'liteforge-site-tools' ), $palette['name'] ) );
	}

	/**
	 * Describes or applies an imported kit.
	 *
	 * @param \WP_REST_Request $request Request with kit and apply.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import( \WP_REST_Request $request ) {
		if ( strlen( $request->get_body() ) > Kit::MAX_BYTES ) {
			return new \WP_Error( 'lfst_brand_kit', __( 'This file is too large for a brand kit. Choose the JSON file that was exported from this screen.', 'liteforge-site-tools' ), array( 'status' => 413 ) );
		}
		$result = Kit::import( $request['kit'], $request['apply'] );
		return is_wp_error( $result ) ? $result : $result + array( 'state' => $request['apply'] ? self::state() : null );
	}
}
