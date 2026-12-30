<?php
/**
 * Policy pages.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Puts drafts into WordPress pages. Only pages that are not published are ever written to.
 */
final class Pages {

	private const KIND = '_lfst_policy_page';
	private const BASE = '_lfst_policy_base';

	private const UNPUBLISHED = array( 'draft', 'pending' );
	private const PUBLISHED   = array( 'publish', 'private', 'future' );

	/**
	 * Newest page of a policy.
	 *
	 * @param string   $doc      Policy.
	 * @param string[] $statuses Statuses to look for.
	 * @return \WP_Post|null
	 */
	private static function find( string $doc, array $statuses ): ?\WP_Post {
		return get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => $statuses,
				'numberposts' => 1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
				'meta_key'    => self::KIND, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs only on this screen.
				'meta_value'  => $doc, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		)[0] ?? null;
	}

	/**
	 * Page that new drafts go to.
	 *
	 * @param string $doc Policy.
	 * @return \WP_Post|null
	 */
	public static function working( string $doc ): ?\WP_Post {
		return self::find( $doc, self::UNPUBLISHED );
	}

	/**
	 * Page that visitors see, or will see at a planned time.
	 *
	 * @param string $doc Policy.
	 * @return \WP_Post|null
	 */
	public static function live( string $doc ): ?\WP_Post {
		return self::find( $doc, self::PUBLISHED );
	}

	/**
	 * Version a page was last filled from.
	 *
	 * @param \WP_Post $page Page.
	 * @return \WP_Post|null
	 */
	public static function base( \WP_Post $page ): ?\WP_Post {
		return Versions::get( (int) get_post_meta( $page->ID, self::BASE, true ) );
	}

	/**
	 * Sections of a page that the owner has changed.
	 *
	 * @param \WP_Post $page Page.
	 * @return string[]
	 */
	public static function edited( \WP_Post $page ): array {
		$base = self::base( $page );
		return Sections::edited( $base ? $base->post_content : '', $page->post_content );
	}

	/**
	 * Creates the page of a policy, or brings the unpublished one up to date. Edited sections stay as they are. A
	 * published page is left alone, and its text is continued on a new unpublished page.
	 *
	 * @param string $doc Policy.
	 * @return string|\WP_Error What happened: created, updated or same.
	 */
	public static function write( string $doc ) {
		$version = Versions::latest( $doc );
		if ( ! $version ) {
			return Answers::invalid( __( 'Make a draft first.', 'liteforge-site-tools' ) );
		}
		$page   = self::working( $doc );
		$source = $page ?? self::live( $doc );
		$base   = $source ? self::base( $source ) : null;
		if ( $page && $base && $base->ID === $version->ID ) {
			return 'same';
		}
		$content = $source ? Sections::merge( $base ? $base->post_content : '', $source->post_content, $version->post_content ) : $version->post_content;
		if ( $page ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
			$editor = wp_check_post_lock( $page->ID );
			if ( $editor ) {
				$user = get_userdata( (int) $editor );
				/* translators: %s: name of a person. */
				return new \WP_Error( 'lfst_policies_locked', sprintf( __( '%s is editing this page now. Try again when they have closed it.', 'liteforge-site-tools' ), $user ? $user->display_name : __( 'Someone', 'liteforge-site-tools' ) ), array( 'status' => 409 ) );
			}
			$id = wp_update_post(
				wp_slash(
					array(
						'ID'           => $page->ID,
						'post_content' => $content,
					)
				),
				true
			);
		} else {
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'      => 'page',
						'post_status'    => 'draft',
						'post_title'     => $source ? $source->post_title : Writer::in_site_language( static fn(): string => Writer::policies()[ $doc ]['title'] ),
						'post_content'   => $content,
						'post_author'    => get_current_user_id(),
						'comment_status' => 'closed',
						'meta_input'     => array( self::KIND => $doc ),
					)
				),
				true
			);
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::BASE, $version->ID );
		return $page ? 'updated' : 'created';
	}

	/**
	 * Current text of a policy: its unpublished page, its published page or the newest draft.
	 *
	 * @param string $doc Policy.
	 * @return \WP_Post|null
	 */
	public static function text( string $doc ): ?\WP_Post {
		return self::working( $doc ) ?? self::live( $doc ) ?? Versions::latest( $doc );
	}
}
