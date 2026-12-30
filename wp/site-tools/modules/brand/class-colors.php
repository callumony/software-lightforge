<?php
/**
 * Theme colours.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * The palette of the active theme and the owner's own colours.
 *
 * A colour that was taken out stays in the global styles as a pointer to the one that replaced it, with its old value
 * under "was". So text and areas that use it keep a colour, also in theme files and while this feature is off.
 */
final class Colors {

	private const PATH = array( 'color', 'palette' );

	/** Most own colours in one palette. */
	public const LIMIT = 60;

	/** Value of a colour that only points to another one. */
	private const POINTER = '/^var\((--wp--preset--color--[a-z0-9-]+)\)$/D';

	/**
	 * Schema of a list of colours.
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		return array(
			'type'     => 'array',
			'maxItems' => self::LIMIT,
			'items'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'name', 'color' ),
				'properties'           => array(
					'slug'  => array(
						'type'    => 'string',
						'pattern' => '^[A-Za-z0-9_-]{0,80}$',
					),
					'name'  => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 80,
					),
					'color' => array(
						'type'      => 'string',
						'minLength' => 3,
						'maxLength' => 300,
					),
				),
			),
		);
	}

	/**
	 * Schema of the colours that are taken out in one change.
	 *
	 * @return array<string, mixed>
	 */
	public static function removed_schema(): array {
		$slug = array(
			'type'      => 'string',
			'pattern'   => '^[A-Za-z0-9_-]{1,80}$',
			'required'  => true,
		);
		return array(
			'type'     => 'array',
			'maxItems' => 2 * self::LIMIT,
			'default'  => array(),
			'items'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'slug' => $slug,
					'by'   => $slug,
				),
			),
		);
	}

	/**
	 * CSS variable of a colour.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	private static function variable( string $slug ): string {
		return '--wp--preset--color--' . _wp_to_kebab_case( $slug );
	}

	/**
	 * Finds what took the place of a colour that was taken out.
	 *
	 * @param array<string, mixed> $color Stored colour.
	 * @return string CSS variable of the replacement, or empty for a colour that is still in the palette.
	 */
	private static function replacement( array $color ): string {
		return is_string( $color['was'] ?? null ) && is_string( $color['color'] ?? null ) && preg_match( self::POINTER, $color['color'], $found ) ? $found[1] : '';
	}

	/**
	 * Lets a colour point to the one that takes its place.
	 *
	 * @param array<string, mixed> $color Stored colour.
	 * @param string               $by    Slug of the replacement.
	 * @return array<string, mixed>
	 */
	private static function replaced( array $color, string $by ): array {
		return array_merge(
			$color,
			array(
				'was'   => $color['was'] ?? $color['color'] ?? '',
				'color' => 'var(' . self::variable( $by ) . ')',
			)
		);
	}

	/**
	 * Leaves colours that were taken out of the colour pickers of the editor.
	 *
	 * @param array<string, mixed> $settings Editor settings.
	 * @return array<string, mixed>
	 */
	public static function hide_removed( $settings ): array {
		$settings = (array) $settings;
		$paths    = array( array( 'colors' ), array( '__experimentalFeatures', 'color', 'palette', 'theme' ), array( '__experimentalFeatures', 'color', 'palette', 'custom' ) );
		foreach ( $paths as $path ) {
			$colors = _wp_array_get( $settings, $path, null );
			if ( is_array( $colors ) ) {
				_wp_array_set( $settings, $path, array_values( array_filter( $colors, static fn( $color ): bool => ! is_array( $color ) || '' === self::replacement( $color ) ) ) );
			}
		}
		return $settings;
	}

	/**
	 * Colours in use.
	 *
	 * @return array{theme: array<int, array<string, string>>, custom: array<int, array<string, string>>, removed: array<int, array<string, string>>, defaults: array<int, array<string, string>>}
	 *         Theme colours carry the theme's own name and colour as well. Removed ones carry their old colour, where they
	 *         came from (theme or custom) and the CSS variable of their replacement.
	 */
	public static function current(): array {
		$settings  = Styles::merged( 'settings' );
		$originals = array_column( Styles::presets( Styles::merged( 'settings', true ), self::PATH, 'theme' ), null, 'slug' );
		$plain     = static fn( array $color ): array => array(
			'slug'  => $color['slug'],
			'var'   => self::variable( $color['slug'] ),
			'name'  => is_string( $color['name'] ?? null ) ? html_entity_decode( $color['name'], ENT_QUOTES, 'UTF-8' ) : $color['slug'],
			'color' => is_string( $color['color'] ?? null ) ? $color['color'] : '',
		);
		$lists     = array(
			'theme'   => array(),
			'custom'  => array(),
			'removed' => array(),
		);
		foreach ( array( 'theme', 'custom' ) as $origin ) {
			foreach ( Styles::presets( $settings, self::PATH, $origin ) as $color ) {
				$own = 'theme' === $origin ? array(
					'originalName'  => (string) ( $originals[ $color['slug'] ]['name'] ?? '' ),
					'originalColor' => (string) ( $originals[ $color['slug'] ]['color'] ?? '' ),
				) : array();
				$by  = self::replacement( $color );
				if ( '' === $by ) {
					$lists[ $origin ][] = $plain( $color ) + $own;
				} else {
					$lists['removed'][] = array_merge(
						$plain( $color ) + $own,
						array(
							'color'  => $color['was'],
							'origin' => $origin,
							'by'     => $by,
						)
					);
				}
			}
		}
		return $lists + array(
			'defaults' => array_map( $plain, Styles::presets( $settings, self::PATH, 'default' ) ),
		);
	}

	/**
	 * Checks submitted colours. A value that is already in use is accepted as it is, because a theme may use any CSS.
	 *
	 * @param array<int, array<string, string>> $colors Colours that match schema().
	 * @return array<int, array{slug: string, name: string, color: string}>|\WP_Error
	 */
	public static function check( array $colors ) {
		$current = self::current();
		$known   = array();
		foreach ( $current['theme'] as $color ) {
			array_push( $known, $color['color'], $color['originalColor'] );
		}
		$known = array_merge( $known, array_column( $current['custom'], 'color' ), array_column( $current['removed'], 'color' ) );
		$clean = array();
		$slugs = array();
		foreach ( $colors as $color ) {
			$name  = sanitize_text_field( $color['name'] );
			$value = trim( $color['color'] );
			$slug  = $color['slug'] ?? '';
			if ( '' === $name ) {
				return self::invalid( __( 'Give every color a name.', 'liteforge-site-tools' ) );
			}
			if ( ! in_array( $value, $known, true ) && ! Css::is_color( $value ) ) {
				/* translators: %s: color name. */
				return self::invalid( sprintf( __( 'The value of “%s” is not a color. Use a value like #1a4f8b or rgb(26 79 139).', 'liteforge-site-tools' ), $name ) );
			}
			if ( '' !== $slug && in_array( $slug, $slugs, true ) ) {
				/* translators: %s: color name. */
				return self::invalid( sprintf( __( 'The color “%s” is in the list twice.', 'liteforge-site-tools' ), $name ) );
			}
			$slugs[] = $slug;
			$clean[] = array(
				'slug'  => $slug,
				'name'  => $name,
				'color' => $value,
			);
		}
		return $clean;
	}

	/**
	 * Checks that every colour that is taken out has a replacement that stays.
	 *
	 * @param array<int, array{slug: string, by: string}> $removed Colours that match removed_schema().
	 * @param array<int, array<string, string>>           $theme   Checked theme colours of the same change.
	 * @param array<int, array<string, string>>           $custom  Checked own colours of the same change.
	 * @return array<int, array{slug: string, by: string}>|\WP_Error
	 */
	public static function check_removed( array $removed, array $theme, array $custom ) {
		$current = self::current();
		$back    = array_intersect( array_column( $theme, 'slug' ), array_column( $current['removed'], 'slug' ) );
		$stays   = array_diff( array_merge( array_column( $current['theme'], 'slug' ), $back, array_filter( array_column( $custom, 'slug' ) ) ), array_column( $removed, 'slug' ) );
		foreach ( $removed as $color ) {
			if ( ! in_array( $color['by'], $stays, true ) ) {
				return self::invalid( __( 'Choose a color from the palette to replace each color you remove.', 'liteforge-site-tools' ) );
			}
		}
		return $removed;
	}

	/**
	 * Validation error.
	 *
	 * @param string $message Translated message.
	 * @return \WP_Error
	 */
	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_brand_color', $message, array( 'status' => 400 ) );
	}

	/**
	 * Puts a complete set of colours in the owner's styles.
	 *
	 * @param array<string, mixed>                                         $config Owner's styles.
	 * @param array<int, array{slug: string, name: string, color: string}> $theme  Theme colours to change. Others stay.
	 * @param array<int, array{slug: string, name: string, color: string}> $custom All own colours. Others are removed.
	 * @param array<int, array{slug: string, by: string}>                  $removed Colours to take out, with the slug of
	 *                                                                              the colour that replaces each. One that
	 *                                                                              was taken out before stays out, unless
	 *                                                                              it is among the colours above.
	 * @return array<string, mixed>
	 */
	public static function put( array $config, array $theme, array $custom, array $removed = array() ): array {
		$settings = Styles::merged( 'settings' );
		$present  = Styles::presets( $settings, self::PATH, 'theme' );
		$changes  = array_column( $theme, null, 'slug' );
		$gone     = array_column( $removed, 'by', 'slug' );
		$was      = array( 'was' => true );
		$next     = array_map(
			static function ( array $color ) use ( $changes, $gone, $was ): array {
				if ( isset( $gone[ $color['slug'] ] ) ) {
					return self::replaced( $color, $gone[ $color['slug'] ] );
				}
				return isset( $changes[ $color['slug'] ] ) ? array_merge( array_diff_key( $color, $was ), $changes[ $color['slug'] ] ) : $color;
			},
			$present
		);
		if ( $next !== $present ) {
			$own    = Styles::presets( Styles::merged( 'settings', true ), self::PATH, 'theme' );
			$config = Styles::with_presets( $config, self::PATH, 'theme', self::pairs( $next ) === self::pairs( $own ) ? array() : $next );
		}

		$stored = Styles::presets( $settings, self::PATH, 'custom' );
		$old    = array_column( $stored, null, 'slug' );
		$taken  = array_merge( array_column( $present, 'slug' ), array_column( $stored, 'slug' ), array_column( $custom, 'slug' ) );
		$list   = array();
		$fixed  = array_column( $present, 'slug' );
		foreach ( $custom as $color ) {
			// An own colour must not take the place of a theme colour.
			if ( '' === $color['slug'] || in_array( $color['slug'], $fixed, true ) ) {
				$color['slug'] = self::new_slug( $color['name'], $taken );
				$taken[]       = $color['slug'];
			}
			if ( ! isset( $gone[ $color['slug'] ] ) ) {
				$list[] = array_merge( array_diff_key( $old[ $color['slug'] ] ?? array(), $was ), $color );
			}
		}
		$listed = array_column( $list, 'slug' );
		foreach ( $stored as $color ) {
			if ( isset( $gone[ $color['slug'] ] ) ) {
				$list[] = self::replaced( $color, $gone[ $color['slug'] ] );
			} elseif ( '' !== self::replacement( $color ) && ! in_array( $color['slug'], $listed, true ) ) {
				$list[] = $color;
			}
		}
		return $list === $stored ? $config : Styles::with_presets( $config, self::PATH, 'custom', $list );
	}

	/**
	 * Values that decide whether two palettes are the same.
	 *
	 * @param array<int, array<string, mixed>> $colors Colours.
	 * @return array<int, array<int, mixed>>
	 */
	private static function pairs( array $colors ): array {
		return array_map( static fn( array $color ): array => array( $color['slug'], $color['name'] ?? '', $color['color'] ?? '' ), $colors );
	}

	/**
	 * Slug for a new own colour, in the form the site editor uses.
	 *
	 * @param string   $name  Name of the colour.
	 * @param string[] $taken Slugs in use.
	 * @return string
	 */
	private static function new_slug( string $name, array $taken ): string {
		$slug = _wp_to_kebab_case( strtolower( remove_accents( $name ) ) );
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $slug ), '-' );
		$slug = 'custom-' . substr( '' === $slug ? 'color' : $slug, 0, 50 );
		$next = $slug;
		$count = 1;
		while ( in_array( $next, $taken, true ) ) {
			++$count;
			$next = "{$slug}-{$count}";
		}
		return $next;
	}
}
