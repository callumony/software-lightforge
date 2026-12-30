<?php
/**
 * Default sharing content.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and changes settings that belong to the social sharing and SEO features. Nothing is stored here.
 */
final class Sharing {

	private const SOCIAL = array( 'default_image', 'title_suffix', 'default_description' );

	/** Title templates offered here, keyed by field. */
	private const TITLES = array(
		'page_title' => 'post_type:page',
		'post_title' => 'post_type:post',
	);

	/**
	 * Whether another feature can be read and changed.
	 *
	 * @param string $id social or seo.
	 * @return bool
	 */
	public static function available( string $id ): bool {
		return null !== Plugin::module( $id ) && Plugin::is_enabled( $id );
	}

	/**
	 * Schema of the fields.
	 *
	 * @param bool $by_name Whether the picture is given by file name, as in an exported kit.
	 * @return array<string, mixed>
	 */
	public static function schema( bool $by_name = false ): array {
		$text  = array(
			'type'      => 'string',
			'maxLength' => 300,
		);
		$group = static fn( array $properties ): array => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties,
		);
		return $group(
			array(
				'social' => $group(
					array(
						'default_image'       => $by_name ? $text : array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'title_suffix'        => $text,
						'default_description' => array( 'maxLength' => 1000 ) + $text,
					)
				),
				'seo'    => $group(
					array(
						'separator'  => array( 'maxLength' => 5 ) + $text,
						'page_title' => $text,
						'post_title' => $text,
					)
				),
			)
		);
	}

	/**
	 * Current values. A feature that is off has none.
	 *
	 * @return array{social: array<string, mixed>|null, seo: array<string, mixed>|null}
	 */
	public static function get(): array {
		$values = array(
			'social' => null,
			'seo'    => null,
		);
		if ( self::available( 'social' ) ) {
			$values['social'] = array_intersect_key( Settings::get( Plugin::module( 'social' ) ), array_flip( self::SOCIAL ) );
		}
		if ( self::available( 'seo' ) ) {
			$seo           = Settings::get( Plugin::module( 'seo' ) );
			$values['seo'] = array( 'separator' => (string) ( $seo['separator'] ?? '' ) );
			foreach ( self::TITLES as $field => $key ) {
				$values['seo'][ $field ] = (string) ( $seo['templates'][ $key ]['title'] ?? '' );
			}
		}
		return $values;
	}

	/**
	 * Values for the screen.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$values = self::get();
		return $values + array( 'image' => Pictures::describe( (int) ( $values['social']['default_image'] ?? 0 ) ) );
	}

	/**
	 * Saves values in the features they belong to.
	 *
	 * @param array<string, array<string, mixed>> $values Values that match schema().
	 * @return true|\WP_Error
	 */
	public static function save( array $values ) {
		foreach ( array( 'social', 'seo' ) as $id ) {
			if ( empty( $values[ $id ] ) ) {
				continue;
			}
			if ( ! self::available( $id ) ) {
				return new \WP_Error( 'lfst_brand_off', __( 'The feature that owns this setting is turned off. Turn it on under Features first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
			}
			$module = Plugin::module( $id );
			$change = $values[ $id ];
			if ( 'seo' === $id ) {
				$templates = (array) Settings::get( $module )['templates'];
				foreach ( self::TITLES as $field => $key ) {
					if ( isset( $change[ $field ] ) ) {
						$templates[ $key ] = array_merge( $templates[ $key ] ?? array(), array( 'title' => $change[ $field ] ) );
					}
				}
				$change = array_intersect_key( $change, array( 'separator' => true ) ) + array( 'templates' => $templates );
			}
			$saved = Settings::update( $module, $change );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return true;
	}
}
