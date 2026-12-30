<?php
/**
 * Files that must survive an update.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * An update replaces the whole theme folder. This copies what belongs to the owner into the new one: files they added
 * to the blocks and languages folders, and packaged files that pages still use but the new version no longer has.
 */
final class Carry {

	/** Folders in which owners put files of their own. */
	private const OWN = array( 'blocks', 'languages' );

	/**
	 * Copies the files.
	 *
	 * @param string $source Unpacked new version.
	 * @return array<string, string>|\WP_Error Hashes of packaged files that were kept, by path.
	 */
	public static function into( string $source ) {
		global $wp_filesystem;
		$old    = Theme::folder();
		$source = untrailingslashit( $source );
		$listed = Theme::listing( $old )['files'] ?? array();
		$own    = array();
		foreach ( self::OWN as $folder ) {
			foreach ( Theme::files( $old, $folder ) as $path ) {
				if ( ! isset( $listed[ $path ] ) ) {
					$own[] = $path;
				}
			}
		}
		$kept = array();
		foreach ( array_unique( array_merge( $own, self::used( $old ) ) ) as $path ) {
			$target = "{$source}/{$path}";
			if ( $wp_filesystem->exists( $target ) || ! is_file( "{$old}/{$path}" ) ) {
				continue;
			}
			if ( ! self::folder( $source, dirname( $path ) ) || ! $wp_filesystem->put_contents( $target, (string) file_get_contents( "{$old}/{$path}" ), FS_CHMOD_FILE ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
				/* translators: %s: file name. */
				return new \WP_Error( 'lfst_update_carry', sprintf( __( 'The file %s of this site could not be copied to the new version, so nothing was changed. Check the free disk space.', 'liteforge-site-tools' ), $path ), array( 'status' => 500 ) );
			}
			if ( ! in_array( $path, $own, true ) ) {
				$kept[ $path ] = (string) hash_file( 'sha256', "{$old}/{$path}" );
			}
		}
		return $kept;
	}

	/**
	 * Creates a folder below the new version.
	 *
	 * @param string $root Unpacked new version.
	 * @param string $path Folder relative to it.
	 * @return bool
	 */
	private static function folder( string $root, string $path ): bool {
		global $wp_filesystem;
		foreach ( explode( '/', $path ) as $part ) {
			$root .= '/' . $part;
			if ( ! $wp_filesystem->is_dir( $root ) && ! $wp_filesystem->mkdir( $root, FS_CHMOD_DIR ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Packaged files that the content of this site uses.
	 *
	 * @param string $root Theme folder.
	 * @return string[] Paths of files that exist.
	 */
	private static function used( string $root ): array {
		global $wpdb;
		$slug  = Theme::slug();
		$found = array();
		$last  = 0;
		do {
			// Read in small groups, because one page can be large.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content LIKE %s ORDER BY ID LIMIT 50", $last, '%' . $wpdb->esc_like( $slug ) . '%assets%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Runs once per update; no API searches all types of content.
			$more = count( $rows ) === 50;
			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				if ( preg_match_all( '~/' . preg_quote( $slug, '~' ) . '/(assets/[^"\'()<>\\\\?#&\s]+)~', str_replace( '\/', '/', $row->post_content ), $match ) ) {
					$found += array_fill_keys( array_map( 'rawurldecode', $match[1] ), true );
				}
			}
		} while ( $more );

		// Imported pages name their stylesheet in a hidden field that starts with the prefix of the theme.
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_' ) . '%' . $wpdb->esc_like( '_page' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		foreach ( $keys as $key ) {
			if ( is_string( $key ) && preg_match( '/^[a-z0-9_-]{1,200}$/D', $key ) ) {
				$found[ "assets/css/page-{$key}.css" ] = true;
			}
		}

		$files = array();
		foreach ( array_keys( $found ) as $path ) {
			$path = (string) $path;
			if ( 0 !== validate_file( $path ) || ! is_file( "{$root}/{$path}" ) ) {
				continue;
			}
			$files[] = $path;
			if ( str_ends_with( $path, '.css' ) ) {
				$files = array_merge( $files, self::linked( $root, $path ) );
			}
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * Files that a stylesheet loads.
	 *
	 * @param string $root Theme folder.
	 * @param string $path Stylesheet.
	 * @return string[]
	 */
	private static function linked( string $root, string $path ): array {
		$css   = (string) file_get_contents( "{$root}/{$path}" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$files = array();
		preg_match_all( '~url\(\s*["\']?([^"\')?#]+)~', $css, $match );
		foreach ( array_unique( $match[1] ) as $url ) {
			if ( preg_match( '~^(?:[a-z][a-z0-9+.-]*:|/)~i', $url ) ) {
				continue;
			}
			$parts = array();
			foreach ( explode( '/', dirname( $path ) . '/' . rawurldecode( trim( $url ) ) ) as $part ) {
				if ( '..' === $part ) {
					array_pop( $parts );
				} elseif ( '.' !== $part && '' !== $part ) {
					$parts[] = $part;
				}
			}
			$file = implode( '/', $parts );
			if ( str_starts_with( $file, 'assets/' ) && is_file( "{$root}/{$file}" ) ) {
				$files[] = $file;
			}
		}
		return $files;
	}
}
