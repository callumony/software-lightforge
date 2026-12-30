<?php
/**
 * Fonts.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses fonts for text and headings, from the theme and from the WordPress Font Library.
 */
final class Fonts {

	private const PATH = array( 'typography', 'fontFamilies' );

	/** Blocks that show headings and that some themes give a font of their own. */
	private const HEADING_BLOCKS = array( 'core/heading', 'core/post-title', 'core/query-title' );

	/**
	 * All fonts a person can choose.
	 *
	 * @return array<string, array{slug: string, name: string, css: string, source: string, active: bool, remote: bool, faces: array, preset: array}>
	 *         Keyed by slug. preset is the entry for global styles.
	 */
	public static function all(): array {
		$settings = Styles::merged( 'settings' );
		$fonts    = array();
		foreach ( Styles::presets( $settings, self::PATH, 'theme' ) as $preset ) {
			$fonts[ $preset['slug'] ] = self::describe( $preset, 'theme', true );
		}
		foreach ( Styles::presets( $settings, self::PATH, 'custom' ) as $preset ) {
			$fonts[ $preset['slug'] ] = self::describe( $preset, 'installed', true );
		}
		foreach ( self::installed() as $slug => $preset ) {
			if ( ! isset( $fonts[ $slug ] ) ) {
				$fonts[ $slug ] = self::describe( $preset, 'installed', false );
			}
		}
		return $fonts;
	}

	/**
	 * Fonts in the WordPress Font Library.
	 *
	 * @return array<string, array<string, mixed>> Entries for global styles, keyed by slug.
	 */
	private static function installed(): array {
		$families = get_posts(
			array(
				'post_type'   => 'wp_font_family',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);
		$faces    = array();
		if ( $families ) {
			$children = get_posts(
				array(
					'post_type'       => 'wp_font_face',
					'post_status'     => 'publish',
					'numberposts'     => -1,
					'orderby'         => 'ID',
					'order'           => 'ASC',
					'post_parent__in' => wp_list_pluck( $families, 'ID' ),
				)
			);
			foreach ( $children as $child ) {
				$face = json_decode( $child->post_content, true );
				if ( is_array( $face ) && ! empty( $face['src'] ) ) {
					$faces[ $child->post_parent ][] = array_diff_key( $face, array( 'preview' => true ) );
				}
			}
		}
		$found = array();
		foreach ( $families as $family ) {
			$content                     = json_decode( $family->post_content, true );
			$found[ $family->post_name ] = array(
				'name'       => $family->post_title,
				'slug'       => $family->post_name,
				'fontFamily' => is_string( $content['fontFamily'] ?? null ) ? $content['fontFamily'] : \WP_Font_Utils::sanitize_font_family( $family->post_title ),
			) + ( isset( $faces[ $family->ID ] ) ? array( 'fontFace' => $faces[ $family->ID ] ) : array() );
		}
		return $found;
	}

	/**
	 * Describes a font.
	 *
	 * @param array<string, mixed> $preset Entry in global styles.
	 * @param string               $source theme or installed.
	 * @param bool                 $active Whether the site already offers it.
	 * @return array{slug: string, name: string, css: string, source: string, active: bool, remote: bool, faces: array, preset: array}
	 */
	private static function describe( array $preset, string $source, bool $active ): array {
		$faces  = array();
		$remote = false;
		foreach ( is_array( $preset['fontFace'] ?? null ) ? $preset['fontFace'] : array() as $face ) {
			$files = array();
			foreach ( (array) ( $face['src'] ?? array() ) as $file ) {
				$file    = str_starts_with( (string) $file, 'file:./' ) ? get_theme_file_uri( substr( (string) $file, 7 ) ) : (string) $file;
				$files[] = $file;
				$remote  = $remote || ! self::is_local( $file );
			}
			$faces[] = array(
				'weight' => (string) ( $face['fontWeight'] ?? '400' ),
				'style'  => (string) ( $face['fontStyle'] ?? 'normal' ),
				'files'  => $files,
			);
		}
		$name = is_string( $preset['name'] ?? null ) ? $preset['name'] : $preset['slug'];
		return array(
			'slug'   => $preset['slug'],
			'name'   => html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ),
			'css'    => is_string( $preset['fontFamily'] ?? null ) ? $preset['fontFamily'] : '',
			'source' => $source,
			'active' => $active,
			'remote' => $remote,
			'faces'  => $faces,
			'preset' => $preset,
		);
	}

	/**
	 * Whether a font file is served by this site.
	 *
	 * @param string $url Address of the file.
	 * @return bool
	 */
	private static function is_local( string $url ): bool {
		$host  = wp_parse_url( $url, PHP_URL_HOST );
		$local = array_map( static fn( string $own ) => wp_parse_url( $own, PHP_URL_HOST ), array( home_url(), site_url(), get_theme_file_uri(), wp_get_font_dir()['baseurl'] ) );
		return ! $host || in_array( $host, $local, true );
	}

	/**
	 * Fonts and choices for the screen.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$config  = Styles::config();
		$merged  = Styles::merged( 'styles' );
		$theme   = Styles::merged( 'styles', true );
		$heading = array( 'elements', 'heading', 'typography', 'fontFamily' );
		$text    = array( 'typography', 'fontFamily' );
		return array(
			'list'         => array_values( array_map( static fn( array $font ): array => array_diff_key( $font, array( 'preset' => true ) ), self::all() ) ),
			'text'         => self::slug( _wp_array_get( $config['styles'], $text, '' ) ),
			'heading'      => self::slug( _wp_array_get( $config['styles'], $heading, '' ) ),
			'usedText'     => self::slug( _wp_array_get( $merged, $text, '' ) ),
			'usedHeading'  => self::slug( _wp_array_get( $merged, $heading, '' ) ),
			'themeText'    => self::slug( _wp_array_get( $theme, $text, '' ) ),
			'themeHeading' => self::slug( _wp_array_get( $theme, $heading, '' ) ),
			'maxUpload'    => wp_max_upload_size(),
		);
	}

	/**
	 * Reads the slug out of a reference to a font.
	 *
	 * @param mixed $value Font family in global styles.
	 * @return string Empty when it is not a preset.
	 */
	private static function slug( $value ): string {
		$value = is_string( $value ) ? $value : '';
		if ( preg_match( '/^var:preset\|font-family\|([A-Za-z0-9_-]+)$|^var\(--wp--preset--font-family--([a-z0-9-]+)\)$/', $value, $match ) ) {
			return $match[2] ?? $match[1];
		}
		return '';
	}

	/**
	 * Puts font choices in the owner's styles.
	 *
	 * @param array<string, mixed>  $config  Owner's styles.
	 * @param array<string, string> $choices Slugs keyed by text and heading. An empty slug returns to the theme's font.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function put( array $config, array $choices ) {
		$fonts = self::all();
		foreach ( $choices as $role => $slug ) {
			$font = $fonts[ $slug ] ?? null;
			if ( '' !== $slug && ! $font ) {
				return self::error( __( 'This font is no longer on the site. Reload this screen and choose another one.', 'liteforge-site-tools' ) );
			}
			if ( $font && $font['remote'] ) {
				return self::error( __( 'This font is loaded from another website. That slows pages down and shares visitors’ addresses. Upload the font file instead.', 'liteforge-site-tools' ) );
			}
			if ( $font && ! $font['active'] ) {
				$config = self::activate( $config, $font['preset'] );
			}
			$value = $font ? "var:preset|font-family|{$slug}" : null;
			foreach ( 'heading' === $role ? self::heading_paths( $config ) : array( array() ) as $path ) {
				$config = Styles::with( $config, array_merge( array( 'styles' ), $path, array( 'typography', 'fontFamily' ) ), $value );
			}
		}
		return $config;
	}

	/**
	 * Places that decide the font of headings: the general one, and each level or block that has a font of its own.
	 *
	 * @param array<string, mixed> $config Owner's styles.
	 * @return array<int, string[]>
	 */
	private static function heading_paths( array $config ): array {
		$theme = Styles::merged( 'styles', true );
		$paths = array( array( 'elements', 'heading' ) );
		$more  = array_merge(
			array_map( static fn( int $level ): array => array( 'elements', "h{$level}" ), range( 1, 6 ) ),
			array_map( static fn( string $block ): array => array( 'blocks', $block ), self::HEADING_BLOCKS )
		);
		foreach ( $more as $path ) {
			$font = array_merge( $path, array( 'typography', 'fontFamily' ) );
			if ( _wp_array_get( $theme, $font ) || _wp_array_get( $config['styles'], $font ) ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	/**
	 * Adds an installed font to the fonts of the site, as the site editor does, or updates it there.
	 *
	 * @param array<string, mixed> $config Owner's styles.
	 * @param array<string, mixed> $preset Entry for global styles.
	 * @return array<string, mixed>
	 */
	private static function activate( array $config, array $preset ): array {
		$list = array_filter( Styles::presets( Styles::merged( 'settings' ), self::PATH, 'custom' ), static fn( array $font ): bool => $font['slug'] !== $preset['slug'] );
		// Two fonts can be added in one save, so the ones added a moment ago count too.
		$stored = _wp_array_get( $config['settings'], array_merge( self::PATH, array( 'custom' ) ), array() );
		$list   = array_column( array_merge( $list, is_array( $stored ) ? $stored : array() ), null, 'slug' );

		$list[ $preset['slug'] ] = $preset;
		return Styles::with_presets( $config, self::PATH, 'custom', array_values( $list ) );
	}

	/**
	 * Error for a font that cannot be used.
	 *
	 * @param string $message Translated message.
	 * @return \WP_Error
	 */
	private static function error( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_brand_font', $message, array( 'status' => 400 ) );
	}

	/**
	 * Installs an uploaded font through the font library of WordPress.
	 *
	 * @param array<string, mixed> $file   Entry of the uploaded file.
	 * @param array<string, mixed> $values name, weight, style, fallback and licence.
	 * @return string|\WP_Error Slug of the font.
	 */
	public static function upload( array $file, array $values ) {
		if ( true !== $values['licence'] ) {
			return self::error( __( 'Confirm that the licence of this font allows use on a website.', 'liteforge-site-tools' ) );
		}
		$name = trim( (string) preg_replace( '/\s+/', ' ', $values['name'] ) );
		if ( ! preg_match( '/^[\p{L}\p{N}][\p{L}\p{M}\p{N} ._+-]{0,59}$/Du', $name ) ) {
			return self::error( __( 'Enter the name of the font with letters, numbers and spaces only.', 'liteforge-site-tools' ) );
		}
		if ( UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return self::error( __( 'The file did not arrive. Choose it again. It may be larger than this server accepts.', 'liteforge-site-tools' ) );
		}
		$problem = Font_File::problem( $file['tmp_name'], (string) $file['name'] );
		if ( '' !== $problem ) {
			return self::error( $problem );
		}
		$slug = sanitize_title( _wp_to_kebab_case( strtolower( remove_accents( $name ) ) ) );
		$slug = preg_match( '/^[a-z0-9-]+$/', $slug ) ? $slug : 'font-' . substr( md5( $name ), 0, 8 );
		$used = self::all()[ $slug ] ?? null;
		if ( $used && 'theme' === $used['source'] ) {
			/* translators: %s: font name. */
			return self::error( sprintf( __( 'The theme already has a font called %s. Give yours another name, for example with a number behind it.', 'liteforge-site-tools' ), $used['name'] ) );
		}

		$css    = \WP_Font_Utils::sanitize_font_family( $name );
		$family = self::family( $slug, $name, $css . ', ' . $values['fallback'] );
		if ( is_wp_error( $family ) ) {
			return $family;
		}
		$request = new \WP_REST_Request( 'POST', "/wp/v2/font-families/{$family['id']}/font-faces" );
		$request->set_file_params( array( 'file-0' => $file ) );
		$request->set_body_params(
			array(
				'font_face_settings' => wp_json_encode(
					array(
						'fontFamily'  => $css,
						'fontWeight'  => $values['weight'],
						'fontStyle'   => $values['style'],
						'fontDisplay' => 'swap',
						'src'         => 'file-0',
					)
				),
			)
		);
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			if ( $family['new'] ) {
				wp_delete_post( $family['id'], true );
			}
			$error = $response->as_error();
			return 'rest_duplicate_font_face' === $error->get_error_code() ? self::error( __( 'This font already has a file with this thickness and style. Choose another thickness, or delete the old file under Appearance, Fonts.', 'liteforge-site-tools' ) ) : $error;
		}
		// Kept so that the owner can see later who confirmed the licence.
		update_post_meta( $response->get_data()['id'], '_lfst_font_licence', get_current_user_id() . ' ' . gmdate( 'Y-m-d' ) );

		// A font that the site already offers gets the new file straight away.
		if ( $used && $used['active'] ) {
			/* translators: %s: font name. */
			$saved = Styles::save( self::activate( Styles::config(), self::installed()[ $slug ] ), sprintf( __( 'File added to %s', 'liteforge-site-tools' ), $name ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return $slug;
	}

	/**
	 * Finds a font family in the library, or adds it.
	 *
	 * @param string $slug Slug.
	 * @param string $name Name.
	 * @param string $css  CSS font family.
	 * @return array{id: int, new: bool}|\WP_Error
	 */
	private static function family( string $slug, string $name, string $css ) {
		$known = get_posts(
			array(
				'post_type'   => 'wp_font_family',
				'name'        => $slug,
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( $known ) {
			return array(
				'id'  => (int) $known[0],
				'new' => false,
			);
		}
		$request = new \WP_REST_Request( 'POST', '/wp/v2/font-families' );
		$request->set_body_params(
			array(
				'font_family_settings' => wp_json_encode(
					array(
						'name'       => $name,
						'slug'       => $slug,
						'fontFamily' => $css,
					)
				),
			)
		);
		$response = rest_do_request( $request );
		return $response->is_error() ? $response->as_error() : array(
			'id'  => (int) $response->get_data()['id'],
			'new' => true,
		);
	}
}
