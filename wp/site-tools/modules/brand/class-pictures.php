<?php
/**
 * Logos and the site icon.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pictures of the brand. The main logo and the icon are the settings that WordPress itself uses.
 */
final class Pictures {

	/** Logo versions stored by this module. The main logo is not one of them. */
	public const VERSIONS = array( 'dark', 'icon', 'wide' );

	/** Size of a complete site icon. */
	private const ICON_SIZE = 512;

	/**
	 * Attachment of a logo version.
	 *
	 * @param string $version main, dark, icon or wide.
	 * @param bool   $strict  Whether to return 0 for a version that is not set, instead of the main logo.
	 * @return int Attachment ID, or 0.
	 */
	public static function logo( string $version, bool $strict = false ): int {
		$main = (int) get_theme_mod( 'custom_logo' );
		$id   = 'main' === $version ? $main : (int) ( Settings::get( Plugin::module( 'brand' ) )['logos'][ $version ] ?? 0 );
		if ( $id && wp_attachment_is_image( $id ) ) {
			return $id;
		}
		return ! $strict && $main && wp_attachment_is_image( $main ) ? $main : 0;
	}

	/**
	 * Describes a picture.
	 *
	 * @param int $id Attachment ID.
	 * @return array{id: int, url: string, width: int, height: int, alt: string, file: string}|null
	 */
	public static function describe( int $id ): ?array {
		$source = $id && wp_attachment_is_image( $id ) ? wp_get_attachment_image_src( $id, 'full' ) : false;
		return $source ? array(
			'id'     => $id,
			'url'    => $source[0],
			'width'  => (int) $source[1],
			'height' => (int) $source[2],
			'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'file'   => wp_basename( (string) get_attached_file( $id ) ),
		) : null;
	}

	/**
	 * All pictures for the screen.
	 *
	 * @return array<string, array<string, mixed>|null>
	 */
	public static function state(): array {
		$state = array();
		foreach ( array( 'main', ...self::VERSIONS ) as $version ) {
			$state[ $version ] = self::describe( self::logo( $version, true ) );
		}
		$state['siteIcon'] = self::describe( (int) get_option( 'site_icon' ) );
		return $state;
	}

	/**
	 * Changes the logo that WordPress uses.
	 *
	 * @param int $id Attachment ID, or 0 to remove it.
	 * @return true|\WP_Error
	 */
	public static function set_main( int $id ) {
		if ( $id && ! wp_attachment_is_image( $id ) ) {
			return self::not_a_picture();
		}
		if ( $id ) {
			// WordPress copies the option to the setting of the theme.
			set_theme_mod( 'custom_logo', $id );
			update_option( 'site_logo', $id );
		} else {
			remove_theme_mod( 'custom_logo' );
			delete_option( 'site_logo' );
		}
		return true;
	}

	/**
	 * Error for an attachment that is not a picture.
	 *
	 * @return \WP_Error
	 */
	public static function not_a_picture(): \WP_Error {
		return new \WP_Error( 'lfst_brand_picture', __( 'Choose a picture from the Media Library.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
	}

	/**
	 * Makes the site icon from a picture, in the sizes that browsers and phones ask for.
	 *
	 * @param int $id Attachment ID, or 0 to remove the icon.
	 * @return true|\WP_Error
	 */
	public static function set_icon( int $id ) {
		if ( ! $id ) {
			delete_option( 'site_icon' );
			return true;
		}
		if ( ! wp_attachment_is_image( $id ) ) {
			return self::not_a_picture();
		}
		if ( 'site-icon' !== get_post_meta( $id, '_wp_attachment_context', true ) ) {
			$id = self::crop_icon( $id );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
		}
		update_option( 'site_icon', $id );
		return true;
	}

	/**
	 * Cuts the middle square out of a picture, as the WordPress icon screen does.
	 *
	 * @param int $id Attachment ID.
	 * @return int|\WP_Error New attachment.
	 */
	private static function crop_icon( int $id ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-site-icon.php';
		$source = wp_get_attachment_image_src( $id, 'full' );
		$width  = (int) ( $source[1] ?? 0 );
		$height = (int) ( $source[2] ?? 0 );
		$side   = min( $width, $height );
		if ( $side < 16 ) {
			return new \WP_Error( 'lfst_brand_icon', __( 'This picture is too small to be an icon. Use a square picture of at least 512 by 512 pixels.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		// A small picture keeps its size, because enlarging it would only look blurred.
		$target  = min( $side, self::ICON_SIZE );
		$cropped = wp_crop_image( $id, intdiv( $width - $side, 2 ), intdiv( $height - $side, 2 ), $side, $side, $target, $target );
		if ( ! $cropped || is_wp_error( $cropped ) ) {
			return new \WP_Error( 'lfst_brand_icon', __( 'The server could not read this picture. Use a PNG or JPEG file.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$icon = new \WP_Site_Icon();
		/** This filter is documented in wp-admin/includes/class-custom-image-header.php */
		$cropped = apply_filters( 'wp_create_file_in_uploads', $cropped, $id );
		add_filter( 'intermediate_image_sizes_advanced', array( $icon, 'additional_sizes' ) );
		$new = $icon->insert_attachment( wp_copy_parent_attachment_properties( $cropped, $id, 'site-icon' ), $cropped );
		remove_filter( 'intermediate_image_sizes_advanced', array( $icon, 'additional_sizes' ) );
		return $new;
	}

	/**
	 * Finds a picture in the Media Library by its file name.
	 *
	 * @param string $name File name without folders.
	 * @return int Attachment ID of the newest match, or 0.
	 */
	public static function find( string $name ): int {
		global $wpdb;
		$name = wp_basename( $name );
		if ( '' === $name ) {
			return 0;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value = %s OR meta_value LIKE %s ) ORDER BY post_id DESC LIMIT 20", $name, '%/' . $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A meta query cannot match the end of a value without scanning twice.
		foreach ( $ids as $id ) {
			if ( wp_attachment_is_image( (int) $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Renders the logo block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Escaped HTML, empty when the site has no logo.
	 */
	public static function render( array $attributes ): string {
		$id = self::logo( $attributes['version'] );
		if ( ! $id ) {
			return '';
		}
		$alt   = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		$width = (int) $attributes['width'];
		$extra = $width ? array(
			'sizes' => "{$width}px",
			'style' => "width:{$width}px",
		) : array();
		$image = wp_get_attachment_image(
			$id,
			'full',
			false,
			$extra + array(
				'alt'     => '' !== $alt ? $alt : get_bloginfo( 'name', 'display' ),
				'loading' => false,
			)
		);
		if ( $attributes['isLink'] ) {
			$current = is_front_page() && ! is_paged() ? ' aria-current="page"' : '';
			$image   = '<a href="' . esc_url( home_url( '/' ) ) . '" rel="home"' . $current . '>' . $image . '</a>';
		}
		return '<div ' . get_block_wrapper_attributes() . '>' . $image . '</div>';
	}
}
