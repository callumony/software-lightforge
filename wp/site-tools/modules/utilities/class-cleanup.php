<?php
/**
 * Database cleanup.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Utilities;

defined( 'ABSPATH' ) || exit;

/**
 * Counts and deletes data that nothing uses, a small number at a time.
 */
final class Cleanup {

	private const BATCH = 200;

	/** Seconds of work in one request. */
	private const SECONDS = 3;

	/**
	 * Kinds of data that can be cleaned.
	 *
	 * @param int $keep Revisions to keep for each page.
	 * @return array<string, array{title: string, about: string}>
	 */
	public static function kinds( int $keep ): array {
		return array(
			'revisions'  => array(
				'title' => __( 'Old revisions', 'liteforge-site-tools' ),
				/* translators: %d: number of revisions. */
				'about' => sprintf( __( 'Earlier versions of pages. The newest %d of each page stay.', 'liteforge-site-tools' ), $keep ),
			),
			'drafts'     => array(
				'title' => __( 'Empty automatic drafts', 'liteforge-site-tools' ),
				'about' => __( 'Made when someone opens a new page and leaves without saving. Only those older than a week.', 'liteforge-site-tools' ),
			),
			'spam'       => array(
				'title' => __( 'Spam comments', 'liteforge-site-tools' ),
				'about' => __( 'Comments marked as spam more than two weeks ago.', 'liteforge-site-tools' ),
			),
			'transients' => array(
				'title' => __( 'Expired temporary data', 'liteforge-site-tools' ),
				'about' => __( 'Results that plugins stored for a while and no longer use.', 'liteforge-site-tools' ),
			),
			'postmeta'   => array(
				'title' => __( 'Details of deleted content', 'liteforge-site-tools' ),
				'about' => __( 'Extra fields whose page or file no longer exists.', 'liteforge-site-tools' ),
			),
			'terms'      => array(
				'title' => __( 'Category links of deleted content', 'liteforge-site-tools' ),
				'about' => __( 'Links between categories and content that no longer exists.', 'liteforge-site-tools' ),
			),
		);
	}

	/**
	 * Query for the identifiers of one kind.
	 *
	 * @param string $kind Kind.
	 * @param int    $keep Revisions to keep for each page.
	 * @return string Prepared SQL without a limit.
	 */
	private static function sql( string $kind, int $keep ): string {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names only.
		switch ( $kind ) {
			case 'revisions':
				return (string) $wpdb->prepare( "SELECT ID FROM ( SELECT ID, ROW_NUMBER() OVER ( PARTITION BY post_parent ORDER BY post_date DESC, ID DESC ) AS place FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE %s ) AS ranked WHERE place > %d", '%' . $wpdb->esc_like( '-autosave-v1' ), $keep );
			case 'drafts':
				return (string) $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_date < %s", wp_date( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) );
			case 'spam':
				return (string) $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam' AND comment_date_gmt < %s", gmdate( 'Y-m-d H:i:s', time() - 2 * WEEK_IN_SECONDS ) );
			case 'transients':
				return (string) $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( option_value AS UNSIGNED ) < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', time() );
			case 'postmeta':
				return "SELECT m.meta_id FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL";
			default:
				// Only taxonomies of post types are linked to posts. Others, such as link categories, are left alone.
				$taxonomies = array_merge( array( '' ), ...array_values( array_map( 'get_object_taxonomies', get_post_types() ) ) );
				$marks      = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
				return (string) $wpdb->prepare( "SELECT r.object_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id LEFT JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE p.ID IS NULL AND t.taxonomy IN ( {$marks} ) GROUP BY r.object_id", $taxonomies ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		}
		// phpcs:enable
	}

	/**
	 * Counts one kind.
	 *
	 * @param string $kind Kind.
	 * @param int    $keep Revisions to keep.
	 * @return int
	 */
	public static function count( string $kind, int $keep ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ( ' . self::sql( $kind, $keep ) . ' ) AS found' ); // phpcs:ignore WordPress.DB -- Prepared in sql().
	}

	/**
	 * Deletes for a few seconds.
	 *
	 * @param string $kind Kind.
	 * @param int    $keep Revisions to keep.
	 * @return int Number deleted.
	 */
	public static function clean( string $kind, int $keep ): int {
		$end  = microtime( true ) + self::SECONDS;
		$done = 0;
		do {
			$batch = self::clean_batch( $kind, $keep );
			$done += $batch;
		} while ( $batch >= self::BATCH && microtime( true ) < $end );
		return $done;
	}

	/**
	 * Deletes one batch.
	 *
	 * @param string $kind Kind.
	 * @param int    $keep Revisions to keep.
	 * @return int Number deleted.
	 */
	private static function clean_batch( string $kind, int $keep ): int {
		global $wpdb;
		if ( 'transients' === $kind ) {
			$before = self::count( $kind, $keep );
			delete_expired_transients( true );
			// Everything went at once, so this never counts as a full batch.
			return min( self::BATCH - 1, $before - self::count( $kind, $keep ) );
		}
		$ids = array_map( 'intval', $wpdb->get_col( self::sql( $kind, $keep ) . ' LIMIT ' . self::BATCH ) ); // phpcs:ignore WordPress.DB -- Prepared in sql().
		if ( 'postmeta' === $kind && $ids ) {
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) ); // phpcs:ignore WordPress.DB -- No page is left to do it through.
		}
		// These are leftovers, not something a person deleted, so they do not go to the trash.
		add_filter( 'lfst_trash_collects', '__return_false', PHP_INT_MAX );
		$done = 0;
		foreach ( $ids as $id ) {
			switch ( $kind ) {
				case 'revisions':
					$done += (int) ( wp_delete_post_revision( $id ) instanceof \WP_Post );
					break;
				case 'drafts':
					$done += (int) (bool) wp_delete_post( $id, true );
					break;
				case 'spam':
					$done += (int) wp_delete_comment( $id, true );
					break;
				default:
					$done += (int) (bool) $wpdb->query( $wpdb->prepare( "DELETE r FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = %d AND t.taxonomy <> 'link_category'", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No page is left to do it through.
			}
		}
		remove_filter( 'lfst_trash_collects', '__return_false', PHP_INT_MAX );
		return $done;
	}
}
