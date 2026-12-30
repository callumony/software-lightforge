<?php
/**
 * Files that belong to Media Library items.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Looks for other uses of a file; results must be current.

/**
 * Finds the files of an attachment, and which of them something else still needs.
 */
final class Attachments {

	/**
	 * Files an attachment refers to, whether or not they exist, as names in one directory.
	 *
	 * @param string $file   Value of _wp_attached_file, relative to uploads or absolute.
	 * @param mixed  $meta   Attachment metadata.
	 * @param mixed  $backup Sizes kept from before an image was edited.
	 * @return string[] Paths in the same form as $file.
	 */
	private static function named( string $file, $meta, $backup ): array {
		if ( '' === $file ) {
			return array();
		}
		$meta  = is_array( $meta ) ? $meta : array();
		$names = array( wp_basename( $file ) );
		foreach ( array( 'original_image', 'source_image', 'animated_video', 'animated_video_poster', 'thumb' ) as $key ) {
			$names[] = $meta[ $key ] ?? '';
		}
		foreach ( array( $meta['sizes'] ?? array(), $backup ) as $sizes ) {
			foreach ( is_array( $sizes ) ? $sizes : array() as $size ) {
				$names[] = is_array( $size ) ? $size['file'] ?? '' : '';
			}
		}
		$directory = dirname( $file );
		$names     = array_unique( array_filter( $names, static fn( $name ): bool => is_string( $name ) && '' !== $name ) );
		return array_values( array_map( static fn( string $name ): string => '.' === $directory ? $name : "{$directory}/{$name}", $names ) );
	}

	/**
	 * Sorts an attachment's files into those only it uses, those another item shares and those that are out of bounds.
	 *
	 * @param int $id Attachment ID.
	 * @return array{own: array<string, int>, shared: string[], outside: string[]} Own files are sizes keyed by path.
	 */
	public static function files( int $id ): array {
		$out  = array(
			'own'     => array(),
			'shared'  => array(),
			'outside' => array(),
		);
		$base = untrailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
		$file = wp_normalize_path( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		if ( str_starts_with( $file, $base . '/' ) ) {
			$file = substr( $file, strlen( $base ) + 1 );
		}
		if ( '' === $file || wp_is_stream( $file ) ) {
			return $out;
		}
		$names  = self::named( $file, get_post_meta( $id, '_wp_attachment_metadata', true ), get_post_meta( $id, '_wp_attachment_backup_sizes', true ) );
		$shared = self::shared( $id, $names );
		foreach ( $names as $name ) {
			$path = path_is_absolute( $name ) ? $name : "{$base}/{$name}";
			if ( ! file_exists( $path ) ) {
				continue;
			}
			if ( ! Files::contains( $base, $path ) || is_dir( $path ) ) {
				$out['outside'][] = $path;
			} elseif ( in_array( $name, $shared, true ) ) {
				$out['shared'][] = $path;
			} else {
				$out['own'][ $path ] = (int) filesize( $path );
			}
		}
		return $out;
	}

	/**
	 * Files from a list that another Media Library item also refers to.
	 *
	 * @param int      $id    Attachment to leave out.
	 * @param string[] $names Paths relative to uploads, all in one directory.
	 * @return string[]
	 */
	private static function shared( int $id, array $names ): array {
		global $wpdb;
		$where = array();
		foreach ( $names as $name ) {
			$where[] = $wpdb->prepare( '( m.meta_value = %s OR d.meta_value LIKE %s )', $name, '%' . $wpdb->esc_like( '"' . wp_basename( $name ) . '"' ) . '%' );
		}
		if ( ! $where ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL -- Each condition is prepared above.
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id LEFT JOIN {$wpdb->postmeta} d ON d.post_id = m.post_id AND d.meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) WHERE m.meta_key = '_wp_attached_file' AND m.post_id <> %d AND ( ", $id ) . implode( ' OR ', $where ) . ' )' );
		$shared = array();
		foreach ( $ids as $other ) {
			$theirs = self::named( (string) get_post_meta( (int) $other, '_wp_attached_file', true ), get_post_meta( (int) $other, '_wp_attachment_metadata', true ), get_post_meta( (int) $other, '_wp_attachment_backup_sizes', true ) );
			$shared = array_merge( $shared, array_intersect( $names, $theirs ) );
		}
		return array_values( array_unique( $shared ) );
	}

	/**
	 * Permanently deletes a trashed attachment and only the files nothing else uses.
	 *
	 * @param \WP_Post $post Attachment.
	 * @return true|\WP_Error
	 */
	public static function purge( \WP_Post $post ) {
		$files = self::files( $post->ID );
		foreach ( array_keys( $files['own'] ) as $path ) {
			if ( ! wp_is_writable( dirname( $path ) ) ) {
				/* translators: %s: directory path. */
				return new \WP_Error( 'lfst_files_locked', sprintf( __( 'Nothing was deleted, because the web server cannot delete files in %s. Give it write access to that folder, then try again.', 'liteforge-site-tools' ), dirname( $path ) ) );
			}
		}
		$base  = wp_get_upload_dir()['basedir'];
		// Other plugins may delete more files made from this one, such as WebP copies. They get the same limits.
		$guard = static fn( $path ) => ! is_string( $path ) || wp_is_stream( $path ) || ( Files::contains( $base, $path ) && ! in_array( wp_normalize_path( $path ), $files['shared'], true ) ) ? $path : '';
		add_filter( 'wp_delete_file', $guard, PHP_INT_MAX );
		$deleted = wp_delete_attachment( $post->ID, true );
		remove_filter( 'wp_delete_file', $guard, PHP_INT_MAX );
		clearstatcache();
		if ( ! $deleted || get_post( $post->ID ) ) {
			return new \WP_Error( 'lfst_not_deleted', __( 'WordPress or another plugin refused to delete this file. It is still in the trash.', 'liteforge-site-tools' ) );
		}
		$left = array_filter( array_keys( $files['own'] ), static fn( string $path ): bool => file_exists( $path ) && ! wp_delete_file( $path ) );
		if ( $left ) {
			/* translators: %s: list of file paths. */
			return new \WP_Error( 'lfst_files_left', sprintf( __( 'The item was deleted, but the server did not delete these files: %s. Remove them with your host’s file manager.', 'liteforge-site-tools' ), implode( ', ', $left ) ), array( 'gone' => true ) );
		}
		return true;
	}

	/**
	 * Content that shows or refers to an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return string[] Titles the current user may see, then a count of any others.
	 */
	public static function used_by( int $id ): array {
		global $wpdb;
		$stem  = preg_replace( '/-scaled$/', '', pathinfo( (string) get_post_meta( $id, '_wp_attached_file', true ), PATHINFO_FILENAME ) );
		$texts = array( "wp-image-{$id}\"", "wp-image-{$id} ", "\"id\":{$id},", "\"id\":{$id}}" );
		if ( '' !== $stem ) {
			array_push( $texts, "/{$stem}.", "/{$stem}-" );
		}
		$where = implode( ' OR ', array_map( static fn( string $text ): string => $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( $text ) . '%' ), $texts ) );
		// phpcs:ignore WordPress.DB.PreparedSQL -- Each condition is prepared above.
		$found  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID <> %d AND post_status NOT IN ( 'trash', 'auto-draft' ) AND post_type NOT IN ( 'revision', 'attachment' ) AND ( ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( '_thumbnail_id', 'lfst_seo_social_image_id' ) AND meta_value = %s ) OR ", $id, (string) $id ) . $where . ' ) ORDER BY ID LIMIT 200' );
		$titles = array();
		$hidden = 0;
		foreach ( $found as $post_id ) {
			if ( count( $titles ) < 5 && current_user_can( 'edit_post', $post_id ) ) {
				$titles[] = Posts::name( get_post( $post_id ) );
			} else {
				++$hidden;
			}
		}
		if ( (int) get_option( 'site_icon' ) === $id ) {
			array_unshift( $titles, __( 'the site icon', 'liteforge-site-tools' ) );
		}
		if ( (int) get_theme_mod( 'custom_logo' ) === $id || (int) get_option( 'site_logo' ) === $id ) {
			array_unshift( $titles, __( 'the site logo', 'liteforge-site-tools' ) );
		}
		foreach ( array( 'brand', 'social' ) as $name ) {
			$module = Plugin::is_enabled( $name ) ? Plugin::module( $name ) : null;
			if ( $module && self::mentions( Settings::get( $module ), $id ) ) {
				/* translators: %s: name of a feature under Theme settings. */
				array_unshift( $titles, sprintf( __( 'Theme settings, %s', 'liteforge-site-tools' ), $module->title() ) );
			}
		}
		if ( $hidden ) {
			/* translators: %s: number of items. */
			$titles[] = sprintf( _n( '%s other item', '%s other items', $hidden, 'liteforge-site-tools' ), number_format_i18n( $hidden ) );
		}
		return $titles;
	}

	/**
	 * Whether saved settings name a file. Only whole numbers under a key for pictures count, so a width is not mistaken for one.
	 *
	 * @param array<string|int, mixed> $settings Settings.
	 * @param int                      $id       Attachment.
	 * @param bool                     $pictures Whether the key above this level is one for pictures.
	 * @return bool
	 */
	private static function mentions( array $settings, int $id, bool $pictures = false ): bool {
		foreach ( $settings as $key => $value ) {
			$here = $pictures || ( is_string( $key ) && preg_match( '/logo|image|icon|picture|attachment/', $key ) );
			if ( is_array( $value ) ? self::mentions( $value, $id, $here ) : ( $here && $id === $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Media Library items a page uses. They are separate items and stay when the page is deleted.
	 *
	 * @param \WP_Post $post Post.
	 * @return string[] File names.
	 */
	public static function used_in( \WP_Post $post ): array {
		preg_match_all( '/wp-image-(\d+)|"(?:id|mediaId|imgID|bgImgID)":(\d+)/', $post->post_content, $found );
		$ids   = array_filter( array_map( 'intval', array_merge( $found[1], $found[2], array( get_post_thumbnail_id( $post ) ) ) ) );
		$ids   = array_merge(
			$ids,
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'post_parent' => $post->ID,
					'numberposts' => 200,
					'fields'      => 'ids',
				)
			)
		);
		$names = array();
		foreach ( array_unique( $ids ) as $id ) {
			if ( 'attachment' === get_post_type( $id ) ) {
				$names[] = wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
			}
		}
		return array_values( array_filter( $names ) );
	}
}
