<?php
/**
 * Export and import.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The whole brand kit as one file. Pictures and fonts are named in it, not included.
 */
final class Kit {

	private const FORMAT  = 'liteforge-brand-kit';
	private const VERSION = 1;

	/** Largest file that is read. */
	public const MAX_BYTES = 512 * KB_IN_BYTES;

	/**
	 * Schema of the file.
	 *
	 * @return array<string, mixed>
	 */
	private static function schema(): array {
		$object = static fn( array $properties, array $required = array() ): array => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties,
			'required'             => $required,
		);
		$file   = array(
			'type'      => 'string',
			'maxLength' => 255,
			'pattern'   => '^[^/\\\\\x00-\x1f]*$',
		);
		$text   = array(
			'type'      => 'string',
			'maxLength' => 200,
		);
		$font   = array(
			'type'                 => array( 'object', 'null' ),
			'additionalProperties' => false,
			'required'             => array( 'slug', 'name' ),
			'properties'           => array(
				'slug' => array(
					'type'    => 'string',
					'pattern' => '^[A-Za-z0-9_-]{1,200}$',
				),
				'name' => $text,
			),
		);
		$colors = array(
			'theme'  => Colors::schema(),
			'custom' => Colors::schema(),
		);
		$login  = Login::schema()['properties'];

		$login['picture'] = $file;
		return $object(
			array(
				'format'    => array(
					'type' => 'string',
					'enum' => array( self::FORMAT ),
				),
				'version'   => array(
					'type' => 'integer',
					'enum' => array( self::VERSION ),
				),
				'name'      => $text,
				'created'   => $text,
				'theme'     => $text,
				'colors'    => $object( $colors, array( 'theme', 'custom' ) ),
				'fonts'     => $object(
					array(
						'text'    => $font,
						'heading' => $font,
					)
				),
				'palettes'  => array(
					'type'     => 'array',
					'maxItems' => Palettes::LIMIT,
					'items'    => $object( array( 'name' => Palettes::name_schema() ) + $colors, array( 'name', 'theme', 'custom' ) ),
				),
				'logos'     => $object( array_fill_keys( array( 'main', ...Pictures::VERSIONS ), $file ) ),
				'site_icon' => $file,
				'sharing'   => Sharing::schema( true ),
				'login'     => $object( $login ),
			),
			array( 'format', 'version' )
		);
	}

	/**
	 * Builds the file.
	 *
	 * @return array<string, mixed>
	 */
	public static function export(): array {
		$plain  = static fn( array $colors ): array => array_map( static fn( array $color ): array => array_intersect_key( $color, array_flip( array( 'slug', 'name', 'color' ) ) ), $colors );
		$fonts  = Fonts::all();
		$state  = Fonts::state();
		$font   = static fn( string $slug ): ?array => isset( $fonts[ $slug ] ) ? array(
			'slug' => $slug,
			'name' => $fonts[ $slug ]['name'],
		) : null;
		$file   = static fn( int $id ): string => Pictures::describe( $id )['file'] ?? '';
		$colors = Colors::current();
		$login  = Login::settings();
		$logos  = array();
		foreach ( array( 'main', ...Pictures::VERSIONS ) as $version ) {
			$logos[ $version ] = $file( Pictures::logo( $version, true ) );
		}
		$login['picture'] = $file( $login['picture'] );
		$sharing          = array_filter( Sharing::get() );
		if ( isset( $sharing['social'] ) ) {
			$sharing['social']['default_image'] = $file( (int) $sharing['social']['default_image'] );
		}
		$kit = array(
			'format'    => self::FORMAT,
			'version'   => self::VERSION,
			'name'      => mb_substr( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ), 0, 200 ),
			'created'   => gmdate( 'Y-m-d' ),
			'theme'     => get_stylesheet(),
			'colors'    => array(
				'theme'  => $plain( $colors['theme'] ),
				'custom' => $plain( $colors['custom'] ),
			),
			'fonts'     => array(
				'text'    => $font( $state['text'] ),
				'heading' => $font( $state['heading'] ),
			),
			'palettes'  => array_map( static fn( array $palette ): array => array_diff_key( $palette, array( 'id' => true ) ), Palettes::all() ),
			'logos'     => $logos,
			'site_icon' => $file( (int) get_option( 'site_icon' ) ),
			'login'     => $login,
		);
		return $sharing ? $kit + array( 'sharing' => $sharing ) : $kit;
	}

	/**
	 * Reads a file and, when asked, applies it. Pictures and fonts that are missing on this site leave the present choice.
	 *
	 * @param array<string, mixed> $kit   Decoded file.
	 * @param bool                 $apply Whether to save. Otherwise only the result is described.
	 * @return array{changes: string[], missing: string[], applied: bool}|\WP_Error
	 */
	public static function import( array $kit, bool $apply ) {
		$schema = self::schema();
		$valid  = rest_validate_value_from_schema( $kit, $schema, 'kit' );
		if ( is_wp_error( $valid ) ) {
			return self::error( $valid->get_error_message() );
		}
		$kit = rest_sanitize_value_from_schema( $kit, $schema, 'kit' );
		if ( is_wp_error( $kit ) ) {
			return self::error( $kit->get_error_message() );
		}
		$changes = array();
		$missing = array();

		$styles = self::read_styles( $kit, $changes, $missing );
		if ( is_wp_error( $styles ) ) {
			return $styles;
		}
		$palettes = self::read_palettes( $kit['palettes'] ?? array(), $changes );
		if ( is_wp_error( $palettes ) ) {
			return $palettes;
		}
		$pictures = self::read_pictures( $kit, $changes, $missing );
		$settings = array(
			'palettes' => $palettes,
			'logos'    => array_merge( Settings::get( Plugin::module( 'brand' ) )['logos'], array_intersect_key( $pictures, array_flip( Pictures::VERSIONS ) ) ),
		);
		if ( isset( $kit['login'] ) ) {
			$login = Login::clean( array( 'picture' => $pictures['login'] ?? 0 ) + $kit['login'] );
			if ( is_wp_error( $login ) ) {
				return $login;
			}
			$settings['login'] = $login;
			$changes[]         = $login['enabled'] ? __( 'Login page: on', 'liteforge-site-tools' ) : __( 'Login page: standard look', 'liteforge-site-tools' );
		}
		$sharing = self::read_sharing( $kit['sharing'] ?? array(), $pictures, $changes, $missing );

		if ( $apply ) {
			$saved = Settings::update( Plugin::module( 'brand' ), $settings );
			if ( ! is_wp_error( $saved ) ) {
				$saved = Styles::save( $styles, __( 'Brand kit imported', 'liteforge-site-tools' ) );
			}
			if ( ! is_wp_error( $saved ) && isset( $pictures['main'] ) ) {
				$saved = Pictures::set_main( $pictures['main'] );
			}
			if ( ! is_wp_error( $saved ) && isset( $pictures['site_icon'] ) && (int) get_option( 'site_icon' ) !== $pictures['site_icon'] ) {
				$saved = Pictures::set_icon( $pictures['site_icon'] );
			}
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$shared = Sharing::save( $sharing );
			if ( is_wp_error( $shared ) ) {
				/* translators: %s: error message. */
				$missing[] = sprintf( __( 'Sharing content was not changed. %s', 'liteforge-site-tools' ), $shared->get_error_message() );
			}
		}
		return array(
			'changes' => $changes,
			'missing' => $missing,
			'applied' => $apply,
		);
	}

	/**
	 * Error for a file that cannot be used.
	 *
	 * @param string $detail What is wrong.
	 * @return \WP_Error
	 */
	private static function error( string $detail ): \WP_Error {
		/* translators: %s: technical detail. */
		return new \WP_Error( 'lfst_brand_kit', sprintf( __( 'This is not a brand kit file, or it was changed by hand and has a mistake. Nothing was saved. Detail: %s', 'liteforge-site-tools' ), $detail ), array( 'status' => 400 ) );
	}

	/**
	 * Works out the new colours and fonts.
	 *
	 * @param array<string, mixed> $kit     Checked file.
	 * @param string[]             $changes Descriptions of changes, added to.
	 * @param string[]             $missing Descriptions of what cannot be used, added to.
	 * @return array<string, mixed>|\WP_Error Owner's styles.
	 */
	private static function read_styles( array $kit, array &$changes, array &$missing ) {
		$config = Styles::config();
		if ( isset( $kit['colors'] ) ) {
			$known  = array_column( Colors::current()['theme'], 'slug' );
			$usable = array_values( array_filter( $kit['colors']['theme'], static fn( array $color ): bool => in_array( $color['slug'] ?? '', $known, true ) ) );
			$other  = count( $kit['colors']['theme'] ) - count( $usable );
			$theme  = Colors::check( $usable );
			$custom = Colors::check( $kit['colors']['custom'] );
			foreach ( array( $theme, $custom ) as $colors ) {
				if ( is_wp_error( $colors ) ) {
					return $colors;
				}
			}
			$config = Palettes::put(
				$config,
				array(
					'theme'  => $theme,
					'custom' => $custom,
				)
			);
			/* translators: 1: number of theme colors, 2: number of own colors. */
			$changes[] = sprintf( __( 'Theme colors: %1$d. Own colors: %2$d', 'liteforge-site-tools' ), count( $theme ), count( $custom ) );
			if ( $other ) {
				/* translators: %d: number of colors. */
				$missing[] = sprintf( _n( '%d color belongs to another theme and is left out.', '%d colors belong to another theme and are left out.', $other, 'liteforge-site-tools' ), $other );
			}
		}
		$fonts  = Fonts::all();
		$labels = array(
			'text'    => __( 'Font of the text', 'liteforge-site-tools' ),
			'heading' => __( 'Font of the headings', 'liteforge-site-tools' ),
		);
		foreach ( $labels as $role => $label ) {
			if ( ! array_key_exists( $role, $kit['fonts'] ?? array() ) ) {
				continue;
			}
			$font = $kit['fonts'][ $role ];
			if ( $font && ! isset( $fonts[ $font['slug'] ] ) ) {
				/* translators: %s: font name. */
				$missing[] = sprintf( __( 'The font “%s” is not on this site. Upload it under Fonts, then import this file again.', 'liteforge-site-tools' ), $font['name'] );
				continue;
			}
			$config = Fonts::put( $config, array( $role => $font['slug'] ?? '' ) );
			if ( is_wp_error( $config ) ) {
				return $config;
			}
			$changes[] = $label . ': ' . ( $font ? $fonts[ $font['slug'] ]['name'] : __( 'as in the theme', 'liteforge-site-tools' ) );
		}
		return $config;
	}

	/**
	 * Adds the palettes of the file to those of the site. One with the same name is replaced.
	 *
	 * @param array<int, array<string, mixed>> $palettes Palettes in the file.
	 * @param string[]                         $changes  Descriptions of changes, added to.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private static function read_palettes( array $palettes, array &$changes ) {
		$stored = array_column( Palettes::all(), null, 'name' );
		foreach ( $palettes as $palette ) {
			$name = sanitize_text_field( $palette['name'] );
			foreach ( array( 'theme', 'custom' ) as $part ) {
				$palette[ $part ] = Colors::check( $palette[ $part ] );
				if ( is_wp_error( $palette[ $part ] ) ) {
					return $palette[ $part ];
				}
			}
			$stored[ $name ] = array(
				'id'     => $stored[ $name ]['id'] ?? wp_generate_uuid4(),
				'name'   => $name,
				'theme'  => $palette['theme'],
				'custom' => $palette['custom'],
			);
		}
		if ( count( $stored ) > Palettes::LIMIT ) {
			/* translators: %d: number of palettes. */
			return new \WP_Error( 'lfst_brand_limit', sprintf( __( 'You can keep %d palettes. Delete some first.', 'liteforge-site-tools' ), Palettes::LIMIT ), array( 'status' => 400 ) );
		}
		if ( $palettes ) {
			/* translators: %s: list of names. */
			$changes[] = sprintf( __( 'Palettes: %s', 'liteforge-site-tools' ), implode( ', ', array_column( $palettes, 'name' ) ) );
		}
		return array_values( $stored );
	}

	/**
	 * Finds the pictures that the file names.
	 *
	 * @param array<string, mixed> $kit     Checked file.
	 * @param string[]             $changes Descriptions of changes, added to.
	 * @param string[]             $missing Descriptions of what cannot be used, added to.
	 * @return array<string, int> Attachment IDs of the pictures that were found.
	 */
	private static function read_pictures( array $kit, array &$changes, array &$missing ): array {
		$labels = array(
			'main'      => __( 'Main logo', 'liteforge-site-tools' ),
			'dark'      => __( 'Logo for dark backgrounds', 'liteforge-site-tools' ),
			'icon'      => __( 'Logo, icon only', 'liteforge-site-tools' ),
			'wide'      => __( 'Wide logo', 'liteforge-site-tools' ),
			'site_icon' => __( 'Site icon', 'liteforge-site-tools' ),
			'login'     => __( 'Login background', 'liteforge-site-tools' ),
			'sharing'   => __( 'Sharing picture', 'liteforge-site-tools' ),
		);
		$names  = ( $kit['logos'] ?? array() ) + array(
			'site_icon' => $kit['site_icon'] ?? '',
			'login'     => $kit['login']['picture'] ?? '',
			'sharing'   => $kit['sharing']['social']['default_image'] ?? '',
		);
		$found  = array();
		foreach ( $names as $key => $name ) {
			if ( '' === $name ) {
				continue;
			}
			$id = Pictures::find( $name );
			if ( ! $id && 'site_icon' === $key ) {
				$id = Pictures::find( (string) preg_replace( '/^cropped-/', '', $name ) );
			}
			if ( $id ) {
				$found[ $key ] = $id;
				$changes[]     = "{$labels[ $key ]}: {$name}";
			} else {
				/* translators: 1: what the picture is for, 2: file name. */
				$missing[] = sprintf( __( '%1$s: there is no picture called %2$s in the Media Library. Upload it, then import this file again.', 'liteforge-site-tools' ), $labels[ $key ], $name );
			}
		}
		return $found;
	}

	/**
	 * Works out the new sharing content.
	 *
	 * @param array<string, array<string, mixed>> $sharing  Sharing part of the file.
	 * @param array<string, int>                  $pictures Pictures that were found.
	 * @param string[]                            $changes  Descriptions of changes, added to.
	 * @param string[]                            $missing  Descriptions of what cannot be used, added to.
	 * @return array<string, array<string, mixed>> Values for Sharing::save().
	 */
	private static function read_sharing( array $sharing, array $pictures, array &$changes, array &$missing ): array {
		$labels = array(
			'social' => __( 'Social sharing', 'liteforge-site-tools' ),
			'seo'    => __( 'SEO', 'liteforge-site-tools' ),
		);
		$values = array();
		foreach ( array_filter( $sharing ) as $id => $fields ) {
			if ( ! Sharing::available( $id ) ) {
				/* translators: %s: feature name. */
				$missing[] = sprintf( __( 'The feature “%s” is turned off, so its part of the file is left out.', 'liteforge-site-tools' ), $labels[ $id ] );
				continue;
			}
			if ( isset( $fields['default_image'] ) ) {
				unset( $fields['default_image'] );
				if ( isset( $pictures['sharing'] ) ) {
					$fields['default_image'] = $pictures['sharing'];
				}
			}
			$values[ $id ] = $fields;
			/* translators: %s: feature name. */
			$changes[] = sprintf( __( 'Defaults of “%s”', 'liteforge-site-tools' ), $labels[ $id ] );
		}
		return $values;
	}
}
