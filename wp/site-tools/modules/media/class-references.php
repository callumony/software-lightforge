<?php
/**
 * Replacing old file addresses.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

// These searches run only on request, in batches, and must see current data.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Finds addresses of files that were converted or restored, and points them at the current files.
 *
 * The direction follows from the attachment: after a conversion old addresses become WebP addresses, after a restore
 * WebP addresses become the original ones again.
 */
final class References {

	/** Order in which places are searched. */
	public const PLACES = array( 'posts', 'postmeta', 'termmeta', 'options' );

	/** Rows read at once. */
	private const BATCH = 25;

	/**
	 * Old and current path by attachment, kept for one request.
	 *
	 * @var array<int, array<string, string>>
	 */
	private static array $maps = array();

	/**
	 * Current path for each outdated path of an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, string> Paths below the uploads folder.
	 */
	public static function map( int $id ): array {
		if ( isset( self::$maps[ $id ] ) ) {
			return self::$maps[ $id ];
		}
		$record = Optimizer::record( $id );
		$from   = $record['old'] ?? $record['was'] ?? null;
		$to     = wp_get_attachment_metadata( $id, true );
		$map    = array();
		if ( is_array( $from ) && is_array( $to ) && ! empty( $from['file'] ) && ! empty( $to['file'] ) ) {
			$subdir = '.' === dirname( $to['file'] ) ? '' : trailingslashit( dirname( $to['file'] ) );
			foreach ( $from['sizes'] ?? array() as $size => $data ) {
				$map[ $subdir . wp_basename( $data['file'] ) ] = $subdir . wp_basename( $to['sizes'][ $size ]['file'] ?? $to['file'] );
			}
			$map[ $subdir . wp_basename( $from['file'] ) ] = $to['file'];
		}
		self::$maps[ $id ] = array_filter( $map, static fn( $new_path, $old_path ) => $new_path !== $old_path, ARRAY_FILTER_USE_BOTH );
		return self::$maps[ $id ];
	}

	/**
	 * Replaces outdated addresses in plain text, HTML, block markup or JSON.
	 *
	 * @param string $text  Text.
	 * @param int    $count Number of replacements, added to.
	 * @param array  $pairs Replaced addresses, added to.
	 * @return string
	 */
	public static function replace_text( string $text, int &$count, array &$pairs = array() ): string {
		$base = trailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );
		// In JSON a slash can be written as "\/".
		$base = implode( '\\\\?/', array_map( static fn( $part ) => preg_quote( $part, '~' ), explode( '/', $base ) ) );
		$find = '~(?:(?<host>\\\\?/\\\\?/[^/"\'\s\\\\<>()]+)|(?<![\w.-]))(?<base>' . $base . ')(?<path>(?:[^"\'\s<>()?#&\\\\,;]|\\\\/)+?\.(?:jpe?g|png|webp))(?![\w-]|\.\w)~i';
		preg_match_all( $find, $text, $matches );
		$paths = array_unique( array_map( static fn( $path ) => rawurldecode( str_replace( '\\/', '/', $path ) ), $matches['path'] ?? array() ) );
		$map   = $paths ? self::map_paths( $paths ) : array();
		if ( ! $map ) {
			return $text;
		}
		$hosts = array_filter( array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ), wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_HOST ) ) );
		return (string) preg_replace_callback(
			$find,
			static function ( $match ) use ( $map, $hosts, &$count, &$pairs ) {
				$host    = strtolower( (string) preg_replace( '/:\d+$/', '', ltrim( $match['host'], '\\/' ) ) );
				$escaped = str_contains( $match['path'], '\\/' );
				$path    = str_replace( '\\/', '/', $match['path'] );
				$old     = rawurldecode( $path );
				if ( ! isset( $map[ $old ] ) || ( '' !== $host && ! in_array( $host, $hosts, true ) ) ) {
					return $match[0];
				}
				$new = $path === $old ? $map[ $old ] : implode( '/', array_map( 'rawurlencode', explode( '/', $map[ $old ] ) ) );
				++$count;
				$pairs[ $old ] = $map[ $old ];
				return $match['host'] . $match['base'] . ( $escaped ? str_replace( '/', '\\/', $new ) : $new );
			},
			$text
		);
	}

	/**
	 * Looks up which of these paths are outdated.
	 *
	 * @param string[] $paths Paths below the uploads folder.
	 * @return array<string, string>
	 */
	private static function map_paths( array $paths ): array {
		global $wpdb;
		$map   = array();
		$stems = array_values( array_unique( array_map( array( Optimizer::class, 'stem' ), $paths ) ) );
		foreach ( array_chunk( $stems, 100 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ( {$marks} )", Optimizer::STEM, ...$chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
			foreach ( $ids as $id ) {
				$map += self::map( (int) $id );
			}
		}
		return array_intersect_key( $map, array_flip( $paths ) );
	}

	/**
	 * Replaces outdated addresses in a stored value, keeping serialized data valid.
	 *
	 * @param string $value   Stored value.
	 * @param int    $count   Number of replacements, added to.
	 * @param array  $pairs   Replaced addresses, added to.
	 * @param bool   $skipped Set to true when the value holds PHP objects, which are not changed.
	 * @return string
	 */
	public static function replace_value( string $value, int &$count, array &$pairs, bool &$skipped ): string {
		if ( ! is_serialized( $value ) ) {
			return self::replace_text( $value, $count, $pairs );
		}
		if ( preg_match( '/(^|[;{}])[OCE]:\d+:"/', $value ) ) {
			$found = 0;
			self::replace_text( $value, $found );
			$skipped = $skipped || $found > 0;
			return $value;
		}
		$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP -- Objects are excluded; damaged data returns false.
		if ( false === $data && 'b:0;' !== $value ) {
			return $value;
		}
		$walk = static function ( $item ) use ( &$walk, &$count, &$pairs, &$skipped ) {
			if ( is_array( $item ) ) {
				return array_map( $walk, $item );
			}
			return is_string( $item ) ? self::replace_value( $item, $count, $pairs, $skipped ) : $item;
		};
		$before = $count;
		$data   = $walk( $data );
		return $count > $before ? serialize( $data ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Written back in the format it was read in.
	}

	/**
	 * Searches the next batch of one place, and replaces what it finds when asked to.
	 *
	 * @param string $place One of PLACES.
	 * @param int    $after Last row already searched.
	 * @param bool   $apply Whether to save changes.
	 * @return array{last: int, done: bool, found: array<int, array<string, mixed>>}
	 */
	public static function step( string $place, int $after, bool $apply ): array {
		global $wpdb;
		$like   = '%' . $wpdb->esc_like( wp_basename( wp_get_upload_dir()['baseurl'] ) ) . '%';
		$tables = array(
			'posts'    => array( $wpdb->posts, 'ID', 'post_content', "post_type NOT IN ( 'revision', 'attachment', 'customize_changeset' )", 'ID AS owner, post_type AS name' ),
			'postmeta' => array( $wpdb->postmeta, 'meta_id', 'meta_value', "meta_key NOT LIKE '\\_lfst\\_%' AND meta_key NOT IN ( '_wp_attachment_metadata', '_wp_attached_file', '_wp_attachment_backup_sizes' )", 'post_id AS owner, meta_key AS name' ),
			'termmeta' => array( $wpdb->termmeta, 'meta_id', 'meta_value', "meta_key NOT LIKE '\\_lfst\\_%'", 'term_id AS owner, meta_key AS name' ),
			'options'  => array( $wpdb->options, 'option_id', 'option_value', "option_name NOT LIKE '%\\_transient%' AND option_name NOT LIKE 'lfst\\_media%' AND option_name NOT LIKE 'lfst\\_trash%' AND option_name <> 'cron'", 'option_id AS owner, option_name AS name' ),
		);

		list( $table, $key, $column, $where, $select ) = $tables[ $place ];

		$where = str_replace( '%', '%%', $where );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$key} AS row_id, {$column} AS content, {$select} FROM {$table} WHERE {$key} > %d AND {$column} LIKE %s AND {$where} ORDER BY {$key} LIMIT %d", $after, $like, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Names come from the list above.
		$found = array();
		foreach ( $rows as $row ) {
			$count   = 0;
			$pairs   = array();
			$skipped = false;
			$new     = 'posts' === $place ? self::replace_text( $row->content, $count, $pairs ) : self::replace_value( $row->content, $count, $pairs, $skipped );
			if ( ! $count && ! $skipped ) {
				continue;
			}
			$saved   = $apply && $count && self::save_row( $place, $row, $new );
			$found[] = self::describe( $place, $row ) + array(
				'count'   => $count,
				'skipped' => $skipped,
				'saved'   => $saved,
				'example' => $pairs ? array( (string) array_key_first( $pairs ), reset( $pairs ) ) : array(),
			);
		}
		return array(
			'last'  => $rows ? (int) end( $rows )->row_id : $after,
			'done'  => count( $rows ) < self::BATCH,
			'found' => $found,
		);
	}

	/**
	 * Saves one changed row.
	 *
	 * @param string    $place One of PLACES.
	 * @param \stdClass $row   Row as read.
	 * @param string    $value New value.
	 * @return bool
	 */
	private static function save_row( string $place, \stdClass $row, string $value ): bool {
		global $wpdb;
		$owner = (int) $row->owner;
		switch ( $place ) {
			case 'posts':
				// The revision holds the text as it was, so the change can be undone from the editor.
				wp_save_post_revision( $owner );
				// Not wp_update_post(): its filters could change other parts of the content.
				$saved = $wpdb->update( $wpdb->posts, array( 'post_content' => $value ), array( 'ID' => $owner, 'post_content' => $row->content ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				clean_post_cache( $owner );
				return (bool) $saved;
			case 'postmeta':
			case 'termmeta':
				$saved = $wpdb->update( $wpdb->$place, array( 'meta_value' => $value ), array( 'meta_id' => (int) $row->row_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				wp_cache_delete( $owner, 'postmeta' === $place ? 'post_meta' : 'term_meta' );
				return (bool) $saved;
		}
		$saved = $wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_id' => (int) $row->row_id ) );
		wp_cache_delete( $row->name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return (bool) $saved;
	}

	/**
	 * Describes a row for the preview.
	 *
	 * @param string    $place One of PLACES.
	 * @param \stdClass $row   Row as read.
	 * @return array{kind: string, label: string, detail: string, url: string}
	 */
	private static function describe( string $place, \stdClass $row ): array {
		if ( 'posts' === $place || ( 'postmeta' === $place && get_post( (int) $row->owner ) ) ) {
			return Usage::describe_post( (int) $row->owner, 'posts' === $place ? __( 'Content', 'liteforge-site-tools' ) : $row->name );
		}
		$term = 'termmeta' === $place ? get_term( (int) $row->owner ) : null;
		return array(
			'kind'   => 'termmeta' === $place ? __( 'Category, tag or other term', 'liteforge-site-tools' ) : __( 'Setting', 'liteforge-site-tools' ),
			'label'  => $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : $row->name,
			'detail' => $term instanceof \WP_Term ? $row->name : '',
			'url'    => '',
		);
	}
}
