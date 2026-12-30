<?php
/**
 * Where files are used.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

// Every query here is a deliberate one-off search that must see current data.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Searches the database for links to an attachment and for its ID. The result is an estimate in both directions.
 */
final class Usage {

	/** Attachment meta: time of the check that found no use. */
	public const UNUSED = '_lfst_media_unused';

	/** Setting and field names that usually hold an image or file. */
	private const KEYS = 'image|img|thumb|logo|icon|photo|picture|media|gallery|attachment|background|avatar|banner|video|audio|file|download|theme_mods|widget';

	/**
	 * Places that are searched, for display.
	 *
	 * @return string[]
	 */
	public static function places(): array {
		return array(
			__( 'Pages, posts, templates, patterns, menus and every other content type, including drafts and the bin', 'liteforge-site-tools' ),
			__( 'Featured images and custom fields', 'liteforge-site-tools' ),
			__( 'Categories, tags and user profiles', 'liteforge-site-tools' ),
			__( 'Site logo, site icon, widgets and settings', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Places that are not searched, for display.
	 *
	 * @return string[]
	 */
	public static function blind_spots(): array {
		return array(
			__( 'Theme and plugin files, and tables that plugins add to the database', 'liteforge-site-tools' ),
			__( 'Older revisions of pages', 'liteforge-site-tools' ),
			__( 'Other websites, emails and documents that link to the file', 'liteforge-site-tools' ),
		);
	}

	/**
	 * SQL patterns for the address of a file, with plain and with escaped slashes.
	 *
	 * @param string $path Path below the uploads folder.
	 * @return string[]
	 */
	private static function address_patterns( string $path ): array {
		global $wpdb;
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		$forms   = array( $path, str_replace( '/', '\\/', $path ), $encoded, str_replace( '/', '\\/', $encoded ) );
		return array_map( static fn( $form ) => '%' . $wpdb->esc_like( $form ) . '%', array_values( array_unique( $forms ) ) );
	}

	/**
	 * Builds an SQL condition that matches any address pattern.
	 *
	 * @param string   $column Trusted column name.
	 * @param string[] $paths  Paths below the uploads folder.
	 * @return string Prepared SQL.
	 */
	private static function address_sql( string $column, array $paths ): string {
		global $wpdb;
		$patterns = $paths ? array_merge( ...array_map( array( self::class, 'address_patterns' ), $paths ) ) : array();
		$parts    = array_map( static fn( $pattern ) => $wpdb->prepare( "{$column} LIKE %s", $pattern ), $patterns ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $parts ? '( ' . implode( ' OR ', $parts ) . ' )' : '1 = 0';
	}

	/**
	 * Regular expression for an ID on its own, but not for the lengths in serialized data.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function number_pattern( int $id ): string {
		return "(^|[^0-9:]|[^as]:){$id}([^0-9]|$)";
	}

	/**
	 * Whether any content, field or setting contains one of these addresses.
	 *
	 * @param string[] $paths Paths below the uploads folder.
	 * @return bool
	 */
	public static function has_address( array $paths ): bool {
		global $wpdb;
		$content = self::address_sql( 'post_content', $paths );
		$value   = self::address_sql( 'meta_value', $paths );
		$option  = self::address_sql( 'option_value', $paths );
		// phpcs:disable WordPress.DB.PreparedSQL -- Built from prepared parts above.
		return (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->posts} WHERE post_type <> 'revision' AND {$content} LIMIT 1" )
			|| (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key NOT LIKE '\\_lfst\\_media%' AND meta_key NOT LIKE '\\_wp\\_att%' AND {$value} LIMIT 1" )
			|| (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->termmeta} WHERE {$value} LIMIT 1" )
			|| (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE 'lfst\\_media%' AND {$option} LIMIT 1" );
		// phpcs:enable
	}

	/**
	 * Finds uses of an attachment.
	 *
	 * @param int $id    Attachment ID.
	 * @param int $limit Most results per kind of place.
	 * @return array<int, array{kind: string, label: string, detail: string, url: string}>
	 */
	public static function find( int $id, int $limit = 20 ): array {
		global $wpdb;
		$names = get_post_meta( $id, Optimizer::STEM );
		$file  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$names = array_unique( array_merge( $names, $file ? array( Optimizer::stem( $file ) ) : array() ) );
		// Matching "photo" also finds "photo-2", so results are checked against the exact names below.
		$files = array_map( 'wp_basename', Optimizer::all_files( $id ) );
		$found = array();

		$address = self::address_sql( 'post_content', $names );
		$in_json = '"[a-z_-]*(id|image|img|media|logo|icon|photo|background|file)[a-z_-]*":"?' . $id . '[^0-9]|"(ids|images)":\\[("?[0-9]+"?,)*"?' . $id . '"?(,|\\])|ids="([0-9]+,)*' . $id . '[",]';
		// The LIKE conditions are cheap and keep the regular expression away from most rows.
		$by_id = $wpdb->prepare(
			'( post_content LIKE %s OR ( ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) AND post_content REGEXP %s ) )',
			"%wp-image-{$id}%",
			"%:{$id}%",
			"%\"{$id}%",
			"%,{$id}%",
			"%[{$id}%",
			$in_json
		);
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ( 'revision', 'attachment', 'customize_changeset' ) AND post_status <> 'auto-draft' AND ( {$address} OR {$by_id} ) ORDER BY ID DESC LIMIT %d", $limit * 5 ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Built from prepared parts above.
		foreach ( $rows as $row ) {
			if ( count( $found ) < $limit && self::content_uses( $row->post_content, $id, $names, $files ) ) {
				$found[] = self::describe_post( (int) $row->ID, __( 'Content', 'liteforge-site-tools' ) );
			}
		}
		return array_merge( $found, self::find_in_fields( $id, $names, $limit ), self::find_in_settings( $id, $names, $limit ) );
	}

	/**
	 * Confirms that content uses an attachment and not a file with a similar name.
	 *
	 * @param string   $content Post content.
	 * @param int      $id      Attachment ID.
	 * @param string[] $names   Paths without size and extension.
	 * @param string[] $files   Exact file names.
	 * @return bool
	 */
	private static function content_uses( string $content, int $id, array $names, array $files ): bool {
		if ( preg_match( '/wp-image-' . $id . '(?!\d)|"[a-z_-]*(?:id|image|img|media|logo|icon|photo|background|file)[a-z_-]*":"?' . $id . '(?!\d)|"(?:ids|images)":\[(?:"?\d+"?,)*"?' . $id . '(?!\d)|ids="(?:\d+,)*' . $id . '(?!\d)/i', $content ) ) {
			return true;
		}
		foreach ( $files as $file ) {
			if ( preg_match( '/[\/]' . preg_quote( $file, '/' ) . '(?![\w-])/', $content ) || str_contains( $content, '/' . rawurlencode( $file ) ) ) {
				return true;
			}
		}
		// A size that no longer exists, such as one from an earlier theme.
		foreach ( $names as $name ) {
			if ( preg_match( '/' . str_replace( '\/', '\\\\?\/', preg_quote( $name, '/' ) ) . '-\d+x\d+\.\w+/', $content ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Finds uses in fields of posts, terms and users.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $names Paths without size and extension.
	 * @param int      $limit Most results per table.
	 * @return array<int, array{kind: string, label: string, detail: string, url: string}>
	 */
	private static function find_in_fields( int $id, array $names, int $limit ): array {
		global $wpdb;
		$found   = array();
		$address = self::address_sql( 'meta_value', $names );
		$by_id   = $wpdb->prepare( '( meta_key REGEXP %s AND meta_value LIKE %s AND meta_value REGEXP %s )', self::KEYS, "%{$id}%", self::number_pattern( $id ) );
		// phpcs:disable WordPress.DB.PreparedSQL -- Built from prepared parts above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_key FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE p.post_type NOT IN ( 'revision', 'attachment' ) AND p.post_status <> 'auto-draft' AND m.meta_key NOT LIKE %s AND ( {$address} OR {$by_id} ) LIMIT %d",
				$wpdb->esc_like( '_lfst_media' ) . '%',
				$limit
			)
		);
		foreach ( $rows as $row ) {
			$found[] = self::describe_post( (int) $row->post_id, '_thumbnail_id' === $row->meta_key ? __( 'Featured image', 'liteforge-site-tools' ) : $row->meta_key );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, meta_key FROM {$wpdb->termmeta} WHERE {$address} OR {$by_id} LIMIT %d", $limit ) );
		foreach ( $rows as $row ) {
			$term    = get_term( (int) $row->term_id );
			$found[] = array(
				'kind'   => __( 'Category, tag or other term', 'liteforge-site-tools' ),
				'label'  => $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : (string) $row->term_id,
				'detail' => $row->meta_key,
				'url'    => $term instanceof \WP_Term && current_user_can( 'edit_term', $term->term_id ) ? (string) get_edit_term_link( $term ) : '',
			);
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE {$address} OR {$by_id} LIMIT %d", $limit ) );
		// phpcs:enable
		foreach ( $rows as $row ) {
			$found[] = array(
				'kind'   => __( 'User', 'liteforge-site-tools' ),
				'label'  => current_user_can( 'list_users' ) ? (string) get_the_author_meta( 'display_name', (int) $row->user_id ) : __( 'A user profile', 'liteforge-site-tools' ),
				'detail' => $row->meta_key,
				'url'    => current_user_can( 'edit_user', (int) $row->user_id ) ? get_edit_user_link( (int) $row->user_id ) : '',
			);
		}
		return $found;
	}

	/**
	 * Finds uses in settings, widgets and theme options.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $names Paths without size and extension.
	 * @param int      $limit Most results.
	 * @return array<int, array{kind: string, label: string, detail: string, url: string}>
	 */
	private static function find_in_settings( int $id, array $names, int $limit ): array {
		global $wpdb;
		$address = self::address_sql( 'option_value', $names );
		$by_id   = $wpdb->prepare( '( option_name REGEXP %s AND option_value LIKE %s AND option_value REGEXP %s )', self::KEYS, "%{$id}%", self::number_pattern( $id ) );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ( 'sidebars_widgets', 'uploads_use_yearmonth_folders', 'rewrite_rules', 'cron' ) AND ( {$address} OR {$by_id} ) LIMIT %d", '%' . $wpdb->esc_like( '_transient' ) . '%', $wpdb->esc_like( 'lfst_media' ) . '%', $wpdb->esc_like( 'lfst_trash' ) . '%', '%' . $wpdb->esc_like( '_size_' ) . '%', $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Built from prepared parts above.
		$labels  = array(
			'site_icon' => __( 'Site icon', 'liteforge-site-tools' ),
			'site_logo' => __( 'Site logo', 'liteforge-site-tools' ),
		);
		return array_map(
			static fn( $row ) => array(
				'kind'   => __( 'Setting', 'liteforge-site-tools' ),
				'label'  => $labels[ $row->option_name ] ?? $row->option_name,
				'detail' => '',
				'url'    => '',
			),
			$rows
		);
	}

	/**
	 * Describes a post that uses an attachment. Titles the user may not read are left out.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $detail  Where in the post.
	 * @return array{kind: string, label: string, detail: string, url: string}
	 */
	public static function describe_post( int $post_id, string $detail ): array {
		$post  = get_post( $post_id );
		$type  = get_post_type_object( $post->post_type );
		$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
		$label = '' !== $title ? $title : __( '(no title)', 'liteforge-site-tools' );
		if ( 'trash' === $post->post_status ) {
			/* translators: %s: page title. */
			$label = sprintf( __( '%s (in the bin)', 'liteforge-site-tools' ), $label );
		}
		return array(
			'kind'   => $type ? $type->labels->singular_name : $post->post_type,
			'label'  => current_user_can( 'read_post', $post_id ) ? $label : __( 'An item you do not have access to', 'liteforge-site-tools' ),
			'detail' => $detail,
			'url'    => current_user_can( 'edit_post', $post_id ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
		);
	}

	/**
	 * Checks one attachment for the list of files that look unused.
	 *
	 * @param int $id Attachment ID.
	 * @return bool Whether no use was found.
	 */
	public static function check( int $id ): bool {
		$unused = ! self::find( $id, 1 );
		if ( $unused ) {
			update_post_meta( $id, self::UNUSED, time() );
		} else {
			delete_post_meta( $id, self::UNUSED );
		}
		return $unused;
	}

	/**
	 * Lists files that looked unused at the last check.
	 *
	 * @param int $page   Page number.
	 * @param int $number Files per page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public static function unused( int $page, int $number = 20 ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => $number,
				'paged'          => $page,
				'orderby'        => 'ID',
				'meta_key'       => self::UNUSED, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return array(
			'items' => array_map(
				static function ( $post ) {
					$base = trailingslashit( wp_get_upload_dir()['basedir'] );
					return array(
						'id'      => $post->ID,
						'title'   => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
						'file'    => wp_basename( (string) get_attached_file( $post->ID, true ) ),
						'image'   => (string) wp_get_attachment_image_url( $post->ID, 'thumbnail', true ),
						'bytes'   => array_sum( array_map( static fn( $file ) => is_file( $base . $file ) ? filesize( $base . $file ) : 0, Optimizer::all_files( $post->ID ) ) ),
						'checked' => (int) get_post_meta( $post->ID, self::UNUSED, true ),
						'url'     => current_user_can( 'edit_post', $post->ID ) ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
					);
				},
				$query->posts
			),
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
		);
	}
}
