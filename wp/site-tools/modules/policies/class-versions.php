<?php
/**
 * Kept drafts.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps every generated draft with its date, its author and what the site did at that moment.
 */
final class Versions {

	public const POST_TYPE = 'lfst_policy';

	private const KIND  = '_lfst_policy_kind';
	private const FACTS = '_lfst_policy_facts';

	/**
	 * Registers the private post type.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'           => array(
					'name'          => __( 'Policy drafts', 'liteforge-site-tools' ),
					'singular_name' => __( 'Policy draft', 'liteforge-site-tools' ),
				),
				'public'           => false,
				'show_in_rest'     => false,
				'can_export'       => true,
				// The history stays when the person who made a draft leaves.
				'delete_with_user' => false,
				'capabilities'     => array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts', 'delete_others_posts', 'publish_posts', 'read_private_posts', 'create_posts' ), 'manage_options' ),
				'map_meta_cap'     => false,
				'supports'         => array( 'title', 'editor', 'author' ),
			)
		);
	}

	/**
	 * All versions, newest first.
	 *
	 * @param string $doc   Policy, or an empty string for all.
	 * @param int    $limit Highest number, or -1.
	 * @return \WP_Post[]
	 */
	public static function all( string $doc = '', int $limit = -1 ): array {
		$args = array(
			'post_type'   => self::POST_TYPE,
			'post_status' => 'private',
			'numberposts' => $limit,
			'orderby'     => 'ID',
			'order'       => 'DESC',
		);
		if ( '' !== $doc ) {
			$args['meta_key']   = self::KIND; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A handful of rows.
			$args['meta_value'] = $doc; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}
		return get_posts( $args );
	}

	/**
	 * Newest version of a policy.
	 *
	 * @param string $doc Policy.
	 * @return \WP_Post|null
	 */
	public static function latest( string $doc ): ?\WP_Post {
		return self::all( $doc, 1 )[0] ?? null;
	}

	/**
	 * One version.
	 *
	 * @param int $id Version.
	 * @return \WP_Post|null
	 */
	public static function get( int $id ): ?\WP_Post {
		$post = $id ? get_post( $id ) : null;
		return $post && self::POST_TYPE === $post->post_type ? $post : null;
	}

	/**
	 * Policy a version belongs to.
	 *
	 * @param \WP_Post $version Version.
	 * @return string
	 */
	public static function kind( \WP_Post $version ): string {
		return (string) get_post_meta( $version->ID, self::KIND, true );
	}

	/**
	 * What the site did and what the owner had answered when a version was made.
	 *
	 * @param \WP_Post $version Version.
	 * @return array{site: array<string, array{title: string, mark: string}>, answers: string}
	 */
	public static function facts( \WP_Post $version ): array {
		$facts = get_post_meta( $version->ID, self::FACTS, true );
		return ( is_array( $facts ) ? $facts : array() ) + array(
			'site'    => array(),
			'answers' => '',
		);
	}

	/**
	 * Writes a new draft. When the text is the same as before, the last version stays the newest.
	 *
	 * @param string $doc  Policy.
	 * @param Scan   $scan Scan made in the language of the site.
	 * @return bool|\WP_Error Whether a new version was made.
	 */
	public static function make( string $doc, Scan $scan ) {
		$content = ( new Writer( $scan ) )->draft( $doc );
		$facts   = array(
			'site'    => $scan->snapshot( $doc ),
			'answers' => Answers::fingerprint( $doc ),
		);
		$last    = self::latest( $doc );
		if ( $last && Sections::normalize( $last->post_content ) === Sections::normalize( $content ) ) {
			update_post_meta( $last->ID, self::FACTS, wp_slash( $facts ) );
			return false;
		}
		$number = $last ? $last->menu_order + 1 : 1;
		$id     = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'private',
					'post_title'   => Writer::policies()[ $doc ]['title'] . ' ' . $number,
					'post_content' => $content,
					'post_author'  => get_current_user_id(),
					'menu_order'   => $number,
					'meta_input'   => array(
						self::KIND  => $doc,
						self::FACTS => $facts,
					),
				)
			),
			true
		);
		return is_wp_error( $id ) ? $id : true;
	}

	/**
	 * Lines that differ between two texts.
	 *
	 * @param string $from Older block markup.
	 * @param string $to   Newer block markup.
	 * @return array<int, array{type: string, text: string}> The type is same, added or removed.
	 */
	public static function difference( string $from, string $to ): array {
		require_once ABSPATH . 'wp-includes/Text/Diff.php';
		$diff  = new \Text_Diff( 'auto', array( Markup::lines( $from ), Markup::lines( $to ) ) );
		$lines = array();
		foreach ( $diff->getDiff() as $step ) {
			$is_same = $step instanceof \Text_Diff_Op_copy;
			$parts   = $is_same ? array( 'same' => $step->orig ) : array(
				'removed' => $step->orig,
				'added'   => $step->final,
			);
			foreach ( $parts as $type => $texts ) {
				foreach ( is_array( $texts ) ? $texts : array() as $text ) {
					$lines[] = array(
						'type' => $type,
						'text' => $text,
					);
				}
			}
		}
		return $lines;
	}
}
