<?php
/**
 * Replacing a file.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

/**
 * Swaps the file behind an attachment. The ID and every address stay the same, including those of image sizes.
 */
final class Replacer {

	/**
	 * Replaces the file of an attachment. Nothing is changed when any step before the last one fails.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $upload One entry of $_FILES.
	 * @return true|\WP_Error
	 */
	public static function replace( int $id, array $upload ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$current = (string) get_attached_file( $id, true );
		$mime    = (string) get_post_mime_type( $id );
		$base    = trailingslashit( wp_get_upload_dir()['basedir'] );
		if ( '' === $current || ! str_starts_with( wp_normalize_path( $current ), wp_normalize_path( $base ) ) ) {
			return new \WP_Error( 'lfst_not_local', __( 'This file is not stored in the uploads folder of this site, so it cannot be replaced here.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		// WordPress applies its own checks of size, name, type and content.
		$new = wp_handle_upload( $upload, array( 'test_form' => false ) );
		if ( isset( $new['error'] ) ) {
			return new \WP_Error( 'lfst_upload', $new['error'], array( 'status' => 400 ) );
		}
		$convertible = array_merge( Optimizer::SOURCES, array( 'image/webp' ) );
		$is_image    = in_array( $mime, $convertible, true ) && in_array( $new['type'], $convertible, true );
		if ( $new['type'] !== $mime && ! ( $is_image && wp_image_editor_supports( array( 'mime_type' => $mime ) ) ) ) {
			wp_delete_file( $new['file'] );
			$allowed = in_array( $mime, $convertible, true ) ? 'JPEG, PNG, WebP' : strtoupper( pathinfo( $current, PATHINFO_EXTENSION ) );
			/* translators: %s: file types, such as PDF. */
			return new \WP_Error( 'lfst_other_type', sprintf( __( 'The address of a file includes its type, so the new file must be one of these: %s. Upload other types as a new file.', 'liteforge-site-tools' ), $allowed ), array( 'status' => 400 ) );
		}
		$result = $is_image ? self::replace_image( $id, $new['file'], $current, $mime ) : self::replace_file( $id, $new['file'], $current );
		wp_delete_file( $new['file'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		clean_attachment_cache( $id );
		/**
		 * Fires after the file behind an attachment was replaced. Page caches should drop pages that use it.
		 *
		 * @param int $id Attachment ID.
		 */
		do_action( 'lfst_media_replaced', $id );
		return true;
	}

	/**
	 * Replaces a file that is not a convertible image.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $file    New file.
	 * @param string $current Current file.
	 * @return true|\WP_Error
	 */
	private static function replace_file( int $id, string $file, string $current ) {
		$old = (array) wp_get_attachment_metadata( $id, true );
		if ( ! Optimizer::move( $file, $current ) ) {
			return self::write_error();
		}
		foreach ( Optimizer::file_names( array( 'sizes' => $old['sizes'] ?? array() ) ) as $size ) {
			wp_delete_file( trailingslashit( dirname( $current ) ) . $size );
		}
		wp_update_attachment_metadata( $id, Optimizer::without_conversion( static fn() => wp_generate_attachment_metadata( $id, $current ) ) );
		return true;
	}

	/**
	 * Replaces an image, including every older size and format that pages may still link to.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $file    New image.
	 * @param string $current Current main file.
	 * @param string $mime    Type of the main file.
	 * @return true|\WP_Error
	 */
	private static function replace_image( int $id, string $file, string $current, string $mime ) {
		$base  = trailingslashit( wp_get_upload_dir()['basedir'] );
		$size  = wp_getimagesize( $file );
		$stage = Optimizer::staging_directory();
		if ( ! $size || ! Image_File::fits_memory( $size[0] * $size[1] ) ) {
			return new \WP_Error( 'lfst_unreadable', __( 'The new image is damaged or too large for this server. The current file was not changed.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		if ( ! $stage ) {
			return self::write_error();
		}
		add_filter( 'wp_editor_set_quality', array( Optimizer::class, 'quality' ), PHP_INT_MAX, 2 );
		try {
			$max   = (int) Optimizer::settings()['max_dimension'];
			$max   = $max ? $max : max( $size[0], $size[1] );
			$ready = array();
			foreach ( Optimizer::all_files( $id ) as $index => $path ) {
				$is_main = $base . $path === $current;
				$old     = is_file( $base . $path ) ? wp_getimagesize( $base . $path ) : false;
				if ( ! $is_main && ! $old ) {
					continue;
				}
				$editor = Optimizer::open( $file );
				if ( is_wp_error( $editor ) ) {
					return new \WP_Error( 'lfst_unreadable', __( 'The new image could not be read. The current file was not changed.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
				}
				$new_size = $editor->get_size();
				if ( $is_main && max( $new_size ) > $max ) {
					$editor->resize( $max, $max );
				} elseif ( ! $is_main && ( $new_size['width'] > $old[0] || $new_size['height'] > $old[1] ) ) {
					// Cropped to the old shape, because pages reserve space with the old width and height.
					$editor->resize( $old[0], $old[1], true );
				}
				$type  = $is_main ? $mime : $old['mime'];
				$saved = $editor->save( $stage . $index . '.' . pathinfo( $path, PATHINFO_EXTENSION ), $type );
				unset( $editor );
				if ( is_wp_error( $saved ) ) {
					return self::write_error();
				}
				if ( 'image/webp' === $type ) {
					Image_File::clean_webp( $saved['path'], Image_File::colour_profile( $file, (string) $size['mime'] ) );
				}
				$ready[ $path ] = $saved['path'];
			}
			foreach ( $ready as $path => $made ) {
				if ( ! Optimizer::move( $made, $base . $path ) ) {
					return self::write_error();
				}
			}
			$old_files = Optimizer::all_files( $id );
			$meta      = Optimizer::without_conversion(
				static function () use ( $id, $current ) {
					// The main file has its final size already.
					add_filter( 'big_image_size_threshold', '__return_false', PHP_INT_MAX );
					$meta = wp_generate_attachment_metadata( $id, $current );
					remove_filter( 'big_image_size_threshold', '__return_false', PHP_INT_MAX );
					return $meta;
				}
			);
		} finally {
			remove_filter( 'wp_editor_set_quality', array( Optimizer::class, 'quality' ), PHP_INT_MAX );
			foreach ( (array) glob( $stage . '*' ) as $left ) {
				wp_delete_file( $left );
			}
			rmdir( $stage ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Empty temporary directory.
		}
		// The former picture is gone, so there is nothing left to restore.
		foreach ( array( Optimizer::META, Optimizer::BEFORE, Optimizer::AFTER, '_wp_attachment_backup_sizes' ) as $key ) {
			delete_post_meta( $id, $key );
		}
		wp_update_attachment_metadata( $id, $meta );
		Optimizer::keep_extra( $id, array_values( array_diff( $old_files, Optimizer::all_files( $id ) ) ) );
		return true;
	}

	/**
	 * Error for a file that could not be written.
	 *
	 * @return \WP_Error
	 */
	private static function write_error(): \WP_Error {
		return new \WP_Error( 'lfst_write', __( 'The new file could not be saved. Check that the uploads folder is writable and the disk is not full.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
	}
}
