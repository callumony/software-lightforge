<?php
/**
 * Looks through posts and pages.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Finds scripts and hidden frames in content, and shortcodes and blocks that nothing handles any more.
 */
final class Check_Content {

	private const BATCH = 40;

	/**
	 * Runs one step.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		global $wpdb;
		if ( ! $scan->cursor ) {
			$scan->cursor        = array(
				'post'  => 0,
				'count' => 0,
			);
			$scan->notes['gone'] = array();
		}
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads every post type once, including those of removed plugins.
			$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type NOT IN ('revision', 'attachment', 'oembed_cache', 'customize_changeset') AND post_status NOT IN ('auto-draft', 'trash') AND post_content <> '' ORDER BY ID LIMIT %d", $scan->cursor['post'], self::BATCH ) );
			foreach ( $posts as $post ) {
				self::examine( $scan, (int) $post->ID, (string) $post->post_content );
				$scan->cursor['post'] = (int) $post->ID;
				++$scan->cursor['count'];
			}
		} while ( $posts && ! $clock->over() );
		if ( $posts ) {
			return false;
		}
		$scan->check( 'content', 'checked', 'content_read', array( $scan->cursor['count'] ) );
		return true;
	}

	/**
	 * Examines one post.
	 *
	 * @param Scan   $scan    Scan.
	 * @param int    $id      Post ID.
	 * @param string $content Post content.
	 * @return void
	 */
	private static function examine( Scan $scan, int $id, string $content ): void {
		foreach ( Markup::scripts( $content ) as $script ) {
			$scan->add( $script['code'], 'post:' . $id, array_filter( array( 'host' => $script['host'] ) ), $script['host'] );
		}
		foreach ( Markup::hidden_frames( $content ) as $frame ) {
			$scan->add( 'content_frame', 'post:' . $id, array( 'host' => $frame['host'] ), $frame['host'] );
		}
		if ( preg_match_all( '~<!--\s+wp:([a-z][a-z0-9-]*/[a-z][a-z0-9-]*)~', $content, $blocks ) ) {
			foreach ( array_unique( $blocks[1] ) as $name ) {
				if ( ! self::block_known( $name ) ) {
					self::note( $scan, 'left_block', $name, $id );
				}
			}
		}
		if ( str_contains( $content, '[' ) ) {
			// Code samples often show shortcodes that are not meant to run. Block comments hold JSON lists.
			$text = (string) preg_replace( '~<!--.*?-->|<(pre|code|script|style)\b.*?</\1>~is', '', $content );
			if ( preg_match_all( '~(?<!\[)\[([a-z][a-z0-9_-]{2,})(\s+[a-z_-]+=[^\]]*)?/?\](?!\])~i', $text, $codes, PREG_SET_ORDER ) ) {
				foreach ( $codes as $code ) {
					$likely = ! empty( $code[2] ) || strpbrk( $code[1], '_-' ) || str_contains( $text, '[/' . $code[1] . ']' );
					if ( $likely && ! shortcode_exists( $code[1] ) ) {
						self::note( $scan, 'left_shortcode', $code[1], $id );
					}
				}
			}
		}
	}

	/**
	 * Whether a block type, or any other block of the same plugin, is registered.
	 *
	 * Some plugins register a few of their blocks only in the editor.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	private static function block_known( string $name ): bool {
		static $namespaces = null;
		if ( null === $namespaces ) {
			$namespaces = array( 'core' => true );
			foreach ( array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $registered ) {
				$namespaces[ strtok( $registered, '/' ) ] = true;
			}
		}
		return isset( $namespaces[ strtok( $name, '/' ) ] );
	}

	/**
	 * Remembers where something without a handler is used.
	 *
	 * @param Scan   $scan Scan.
	 * @param string $code Message code.
	 * @param string $name Shortcode or block name.
	 * @param int    $post Post ID.
	 * @return void
	 */
	private static function note( Scan $scan, string $code, string $name, int $post ): void {
		$posts = $scan->notes['gone'][ $code ][ $name ] ?? array();
		if ( count( $posts ) < 20 && ! in_array( $post, $posts, true ) && ( $posts || count( $scan->notes['gone'][ $code ] ?? array() ) < 100 ) ) {
			$scan->notes['gone'][ $code ][ $name ][] = $post;
		}
	}
}
