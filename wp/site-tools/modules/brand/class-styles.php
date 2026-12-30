<?php
/**
 * Global styles of the active theme.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the styles that the site editor also uses. WordPress keeps a revision of each version.
 */
final class Styles {

	private const UNDO = 'lfst_brand_undo';

	/**
	 * The owner's own styles and settings, without the values of the theme. Reading does not create anything.
	 *
	 * @return array<string, mixed> Keys settings and styles.
	 */
	public static function config(): array {
		$post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme() );
		return self::decode( (string) ( $post['post_content'] ?? '' ) );
	}

	/**
	 * Decodes stored global styles.
	 *
	 * @param string $json Content of a global styles post or of one of its revisions.
	 * @return array<string, mixed> Keys settings and styles.
	 */
	private static function decode( string $json ): array {
		$config = json_decode( $json, true );
		$config = is_array( $config ) && ! empty( $config['isGlobalStylesUserThemeJSON'] ) ? \WP_Theme_JSON_Schema::migrate( $config, 'custom' ) : array();
		return array(
			'settings' => is_array( $config['settings'] ?? null ) ? $config['settings'] : array(),
			'styles'   => is_array( $config['styles'] ?? null ) ? $config['styles'] : array(),
		);
	}

	/**
	 * Identifies a version of the styles, so a change made elsewhere is noticed.
	 *
	 * @param array<string, mixed>|null $config Version. Defaults to the saved one.
	 * @return string
	 */
	public static function fingerprint( ?array $config = null ): string {
		$config = $config ?? self::config();
		return md5( get_stylesheet() . wp_json_encode( array( $config['settings'], $config['styles'] ) ) );
	}

	/**
	 * Refuses a change that is based on an old version.
	 *
	 * @param string $base Fingerprint of the version the person was looking at.
	 * @return \WP_Error|null
	 */
	public static function conflict( string $base ): ?\WP_Error {
		return hash_equals( self::fingerprint(), $base ) ? null : new \WP_Error(
			'lfst_brand_conflict',
			__( 'The styles were changed somewhere else after you opened this screen, for example in the site editor. Reload this screen and make your change again.', 'liteforge-site-tools' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Saves the owner's styles through the WordPress REST API and remembers how to go back.
	 *
	 * @param array<string, mixed> $config Complete new version, made from config().
	 * @param string               $label  What changed, for the undo button.
	 * @return true|\WP_Error
	 */
	public static function save( array $config, string $label ) {
		if ( self::fingerprint( $config ) === self::fingerprint() ) {
			return true;
		}
		$id       = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$revision = $id ? self::keep_revision( $id ) : 0;
		$result   = self::write( (int) $id, $config );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$steps = self::steps();
		if ( $revision ) {
			$steps[] = array(
				'revision' => $revision,
				'after'    => self::fingerprint(),
				'label'    => $label,
				'time'     => time(),
			);
		} else {
			$steps = array();
		}
		update_option( self::UNDO, array( get_stylesheet() => array_slice( $steps, -10 ) ), false );
		return true;
	}

	/**
	 * Writes a version.
	 *
	 * @param int                  $id     Global styles post.
	 * @param array<string, mixed> $config Version.
	 * @return true|\WP_Error
	 */
	private static function write( int $id, array $config ) {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/global-styles/' . $id );
		$request->set_param( 'settings', $config['settings'] );
		$request->set_param( 'styles', $config['styles'] );
		$response = rest_do_request( $request );
		wp_clean_theme_json_cache();
		return $response->is_error() ? $response->as_error() : true;
	}

	/**
	 * Makes sure a revision holds the present version.
	 *
	 * @param int $id Global styles post.
	 * @return int Revision ID, or 0 when WordPress keeps no revisions.
	 */
	private static function keep_revision( int $id ): int {
		$latest = self::latest_revision( $id );
		if ( ! $latest || get_post( $id )->post_content !== $latest->post_content ) {
			wp_save_post_revision( $id );
			$latest = self::latest_revision( $id );
		}
		return $latest && get_post( $id )->post_content === $latest->post_content ? $latest->ID : 0;
	}

	/**
	 * Whether WordPress keeps revisions of the styles, which undo needs.
	 *
	 * @return bool
	 */
	public static function has_revisions(): bool {
		$post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme() );
		// Before the first change there is no post yet, and nothing to undo.
		return ! isset( $post['ID'] ) || 0 !== wp_revisions_to_keep( get_post( $post['ID'] ) );
	}

	/**
	 * Newest revision of the styles.
	 *
	 * @param int $id Global styles post.
	 * @return \WP_Post|null
	 */
	private static function latest_revision( int $id ): ?\WP_Post {
		$revisions = wp_get_post_revisions( $id, array( 'posts_per_page' => 1 ) );
		$latest    = reset( $revisions );
		return $latest instanceof \WP_Post ? $latest : null;
	}

	/**
	 * Changes that can be undone for the active theme, oldest first.
	 *
	 * @return array<int, array{revision: int, after: string, label: string, time: int}>
	 */
	private static function steps(): array {
		$stored = get_option( self::UNDO, array() );
		$steps  = is_array( $stored ) ? $stored[ get_stylesheet() ] ?? array() : array();
		return is_array( $steps ) ? array_values( $steps ) : array();
	}

	/**
	 * Describes the change that the undo button would take back.
	 *
	 * @return array{label: string, time: string}|null Null when nothing can be undone.
	 */
	public static function undo_info(): ?array {
		$steps = self::steps();
		$last  = end( $steps );
		if ( ! $last || self::fingerprint() !== $last['after'] || ! wp_get_post_revision( $last['revision'] ) ) {
			return null;
		}
		return array(
			'label' => $last['label'],
			'time'  => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['time'] ),
		);
	}

	/**
	 * Restores the version before the last change made on this screen.
	 *
	 * @return true|\WP_Error
	 */
	public static function undo() {
		if ( ! self::undo_info() ) {
			return new \WP_Error( 'lfst_brand_no_undo', __( 'There is no change to undo, or the styles were changed in the site editor since. Older versions are in the site editor under Styles, Revisions.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$steps    = self::steps();
		$last     = array_pop( $steps );
		$revision = wp_get_post_revision( $last['revision'] );
		$result   = self::write( (int) $revision->post_parent, self::decode( $revision->post_content ) );
		if ( true === $result ) {
			update_option( self::UNDO, array( get_stylesheet() => $steps ), false );
		}
		return $result;
	}

	/**
	 * Settings or styles in use, with the owner's changes.
	 *
	 * @param string $kind settings or styles.
	 * @param bool   $own  Whether to leave out the owner's changes and return what the theme sets.
	 * @return array<string, mixed>
	 */
	public static function merged( string $kind, bool $own = false ): array {
		$context = array( 'origin' => $own ? 'base' : 'all' );
		return 'settings' === $kind ? (array) wp_get_global_settings( array(), $context ) : (array) wp_get_global_styles( array(), $context );
	}

	/**
	 * Presets of one origin, such as the theme's colours.
	 *
	 * @param array<string, mixed> $settings Merged settings.
	 * @param string[]             $path     Path to the presets.
	 * @param string               $origin   default, theme or custom.
	 * @return array<int, array<string, mixed>>
	 */
	public static function presets( array $settings, array $path, string $origin ): array {
		$presets = _wp_array_get( $settings, array_merge( $path, array( $origin ) ), array() );
		return is_array( $presets ) ? array_values( array_filter( $presets, static fn( $preset ) => is_array( $preset ) && is_string( $preset['slug'] ?? null ) ) ) : array();
	}

	/**
	 * Replaces presets of one origin in the owner's settings. An empty list removes them, so the theme's own apply again.
	 *
	 * @param array<string, mixed>             $config  Owner's styles.
	 * @param string[]                         $path    Path to the presets below settings.
	 * @param string                           $origin  theme or custom.
	 * @param array<int, array<string, mixed>> $presets New presets.
	 * @return array<string, mixed>
	 */
	public static function with_presets( array $config, array $path, string $origin, array $presets ): array {
		$stored = _wp_array_get( $config['settings'], $path, array() );
		// Older versions of WordPress stored own presets as a plain list.
		$stored = is_array( $stored ) && $stored && array_is_list( $stored ) ? array( 'custom' => $stored ) : (array) $stored;
		unset( $stored[ $origin ] );
		if ( $presets ) {
			$stored[ $origin ] = array_values( $presets );
		}
		return self::with( $config, array_merge( array( 'settings' ), $path ), $stored ? $stored : null );
	}

	/**
	 * Sets or removes one value and leaves everything else as it is.
	 *
	 * @param array<string, mixed> $config Owner's styles.
	 * @param string[]             $path   Path to the value.
	 * @param mixed                $value  New value, or null to remove it.
	 * @return array<string, mixed>
	 */
	public static function with( array $config, array $path, $value ): array {
		if ( null !== $value ) {
			_wp_array_set( $config, $path, $value );
			return $config;
		}
		$last   = array_pop( $path );
		$parent = _wp_array_get( $config, $path, array() );
		if ( is_array( $parent ) && array_key_exists( $last, $parent ) ) {
			unset( $parent[ $last ] );
			_wp_array_set( $config, $path, $parent );
			// Empty containers would look like a change, so they go as well. The two top levels stay.
			if ( ! $parent && count( $path ) > 1 ) {
				return self::with( $config, $path, null );
			}
		}
		return $config;
	}

	/**
	 * Turns a stored value into CSS.
	 *
	 * @param mixed                $value  Value from global styles.
	 * @param array<string, mixed> $styles Merged styles, for values that point to another value.
	 * @return string Empty when there is none.
	 */
	public static function css( $value, array $styles ): string {
		if ( is_array( $value ) && is_string( $value['ref'] ?? null ) ) {
			$value = _wp_array_get( array( 'styles' => $styles ), explode( '.', $value['ref'] ), '' );
		}
		if ( ! is_string( $value ) ) {
			return '';
		}
		return (string) preg_replace_callback(
			'/var:preset\|([a-z-]+)\|([A-Za-z0-9_-]+)/',
			static fn( array $found ): string => 'var(--wp--preset--' . $found[1] . '--' . _wp_to_kebab_case( $found[2] ) . ')',
			$value
		);
	}
}
