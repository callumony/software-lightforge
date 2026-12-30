<?php
/**
 * Named palettes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sets of colours that were saved to switch between them. Only the global styles decide which colours the site shows.
 */
final class Palettes {

	public const TRASH_TYPE = 'brand_palette';
	public const LIMIT      = 20;

	/**
	 * Schema of the stored palettes.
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
				'required'             => array( 'id', 'name', 'theme', 'custom' ),
				'properties'           => array(
					'id'     => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9-]{8,40}$',
					),
					'name'   => self::name_schema(),
					'theme'  => Colors::schema(),
					'custom' => Colors::schema(),
				),
			),
		);
	}

	/**
	 * Schema of a palette name.
	 *
	 * @return array<string, mixed>
	 */
	public static function name_schema(): array {
		return array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 60,
		);
	}

	/**
	 * Stored palettes.
	 *
	 * @return array<int, array{id: string, name: string, theme: array, custom: array}>
	 */
	public static function all(): array {
		return array_values( Settings::get( Plugin::module( 'brand' ) )['palettes'] );
	}

	/**
	 * Stored palettes, with a note on the one that matches the site.
	 *
	 * @param array{theme: array, custom: array, removed: array} $current Colours in use.
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe( array $current ): array {
		$values = static fn( array $colors ): array => array_map( 'strtolower', array_column( $colors, 'color', 'slug' ) );
		$now    = $values( array_merge( $current['theme'], $current['custom'] ) );
		return array_map(
			static function ( array $palette ) use ( $values, $now, $current ): array {
				$own = $values( array_merge( $palette['theme'], $palette['custom'] ) );
				// Colours of another theme are left out when a palette is used, so they do not count here either.
				$own = array_intersect_key( $own, $now + $values( $current['removed'] ) + $values( $palette['custom'] ) );
				return $palette + array( 'current' => $own && ! array_diff_assoc( $own, $now ) );
			},
			self::all()
		);
	}

	/**
	 * Saves the list.
	 *
	 * @param array<int, array<string, mixed>> $palettes Palettes.
	 * @return true|\WP_Error
	 */
	public static function store( array $palettes ) {
		$saved = Settings::update( Plugin::module( 'brand' ), array( 'palettes' => array_values( $palettes ) ) );
		return is_wp_error( $saved ) ? $saved : true;
	}

	/**
	 * Adds a palette, or replaces the one with the same name.
	 *
	 * @param string                           $name   Name.
	 * @param array<int, array<string, mixed>> $theme  Checked theme colours.
	 * @param array<int, array<string, mixed>> $custom Checked own colours.
	 * @return true|\WP_Error
	 */
	public static function add( string $name, array $theme, array $custom ) {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return new \WP_Error( 'lfst_brand_name', __( 'Give the palette a name.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$palettes = self::all();
		$place    = array_search( $name, array_column( $palettes, 'name' ), true );
		if ( false === $place && count( $palettes ) >= self::LIMIT ) {
			/* translators: %d: number of palettes. */
			return new \WP_Error( 'lfst_brand_limit', sprintf( __( 'You can keep %d palettes. Delete one first.', 'liteforge-site-tools' ), self::LIMIT ), array( 'status' => 400 ) );
		}
		$palettes[ false === $place ? count( $palettes ) : $place ] = array(
			'id'     => false === $place ? wp_generate_uuid4() : $palettes[ $place ]['id'],
			'name'   => $name,
			'theme'  => $theme,
			'custom' => $custom,
		);
		return self::store( $palettes );
	}

	/**
	 * Finds a palette.
	 *
	 * @param string $id Identifier.
	 * @return array{id: string, name: string, theme: array, custom: array}|\WP_Error
	 */
	public static function find( string $id ) {
		$found = array_column( self::all(), null, 'id' )[ $id ] ?? null;
		return $found ? $found : new \WP_Error( 'lfst_brand_palette', __( 'This palette no longer exists. Reload this screen.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}

	/**
	 * Puts the colours of a palette in the owner's styles. Own colours that are not in the palette stay, because a page
	 * may use them.
	 *
	 * @param array<string, mixed>               $config  Owner's styles.
	 * @param array{theme: array, custom: array} $palette Palette.
	 * @return array<string, mixed>
	 */
	public static function put( array $config, array $palette ): array {
		$custom = array();
		foreach ( Colors::current()['custom'] as $color ) {
			$custom[ $color['slug'] ] = array_intersect_key( $color, array_flip( array( 'slug', 'name', 'color' ) ) );
		}
		$new = array();
		foreach ( $palette['custom'] as $color ) {
			if ( '' === ( $color['slug'] ?? '' ) ) {
				$new[] = $color + array( 'slug' => '' );
			} else {
				$custom[ $color['slug'] ] = $color;
			}
		}
		return Colors::put( $config, $palette['theme'], array_merge( array_values( $custom ), $new ) );
	}

	/**
	 * Deletes a palette. The trash keeps it when that feature is on.
	 *
	 * @param string $id Identifier.
	 * @return true|\WP_Error
	 */
	public static function delete( string $id ) {
		$palette = self::find( $id );
		if ( is_wp_error( $palette ) ) {
			return $palette;
		}
		/** This filter is documented in modules/trash/class-modules.php */
		apply_filters( 'lfst_trash_record', false, self::TRASH_TYPE, $id, $palette['name'], $palette );
		return self::store( array_filter( self::all(), static fn( array $item ): bool => $item['id'] !== $id ) );
	}

	/**
	 * Restores a palette from the trash.
	 *
	 * @param bool|\WP_Error $restored Result so far.
	 * @param string         $type     Record type.
	 * @param string         $id       Identifier.
	 * @param array          $data     Palette.
	 * @return bool|\WP_Error
	 */
	public static function restore( $restored, $type, $id, $data ) {
		if ( self::TRASH_TYPE !== $type || true === $restored ) {
			return $restored;
		}
		if ( in_array( $data['name'] ?? '', array_column( self::all(), 'name' ), true ) ) {
			return new \WP_Error( 'lfst_brand_name', __( 'There is another palette with this name now. Delete that one first.', 'liteforge-site-tools' ) );
		}
		return self::store( array_merge( self::all(), array( $data ) ) );
	}

	/**
	 * Names palettes in the trash.
	 *
	 * @param array<string, array<string, string>> $types Record types.
	 * @return array<string, array<string, string>>
	 */
	public static function trash_type( $types ): array {
		$types                     = (array) $types;
		$types[ self::TRASH_TYPE ] = array( 'label' => __( 'Color palette', 'liteforge-site-tools' ) );
		return $types;
	}
}
