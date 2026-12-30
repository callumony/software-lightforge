<?php
/**
 * Comments.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the trash WordPress has for comments.
 */
final class Comments implements Kind {

	public const META = '_lfst_trash_user';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'trashed_comment', array( self::class, 'remember' ) );
		add_action( 'untrashed_comment', array( self::class, 'forget' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'rest_delete' ), 10, 3 );
	}

	/**
	 * Notes who deleted a comment.
	 *
	 * @param int|string $id Comment ID.
	 * @return void
	 */
	public static function remember( $id ): void {
		update_comment_meta( (int) $id, self::META, Bin::actor() );
	}

	/**
	 * Clears the note after a comment is restored.
	 *
	 * @param int|string $id Comment ID.
	 * @return void
	 */
	public static function forget( $id ): void {
		delete_comment_meta( (int) $id, self::META );
	}

	/**
	 * Turns a forced REST deletion of a live comment into a move to the trash. WordPress has no filter in
	 * wp_delete_comment(), so the request is the only place to do it. Spam is still deleted at once.
	 *
	 * @param mixed            $response Current response.
	 * @param array            $handler  Matched route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function rest_delete( $response, $handler, $request ) {
		if ( EMPTY_TRASH_DAYS && 'DELETE' === $request->get_method() && $request['force'] && preg_match( '#^/wp/v2/comments/\d+$#D', $request->get_route() ) ) {
			$comment = get_comment( (int) $request['id'] );
			if ( $comment && ! in_array( $comment->comment_approved, array( 'trash', 'spam' ), true ) && Bin::collects( 'comment', $comment->comment_type, $comment->comment_ID ) ) {
				$request->set_param( 'force', false );
			}
		}
		return $response;
	}

	/**
	 * Whether the current user may act on a comment.
	 *
	 * @param object $item   Comment.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public function can( object $item, string $action ): bool {
		return current_user_can( 'edit_comment', $item->comment_ID );
	}

	/**
	 * List details of a comment.
	 *
	 * @param object $item Comment.
	 * @return array{name: string, typeLabel: string, user: int|null, size: int|null}
	 */
	public function describe( object $item ): array {
		$user = get_comment_meta( $item->comment_ID, self::META, true );
		$text = html_entity_decode( wp_strip_all_tags( $item->comment_content, true ), ENT_QUOTES, 'UTF-8' );
		$name = '' === $item->comment_author ? __( 'Anonymous', 'liteforge-site-tools' ) : wp_strip_all_tags( $item->comment_author );
		return array(
			'name'      => $name . ': ' . wp_html_excerpt( $text, 80, '…' ),
			'typeLabel' => __( 'Comment', 'liteforge-site-tools' ),
			'user'      => '' === $user ? null : (int) $user,
			'size'      => null,
		);
	}

	/**
	 * Differences a restored comment would have.
	 *
	 * @param object $item Comment.
	 * @return string[]|\WP_Error
	 */
	public function conflicts( object $item ) {
		$post = get_post( (int) $item->comment_post_ID );
		if ( ! $post ) {
			return new \WP_Error( 'lfst_post_gone', __( 'The page this comment was on no longer exists, so there is nowhere to restore it.', 'liteforge-site-tools' ) );
		}
		if ( 'trash' === $post->post_status ) {
			/* translators: %s: page title. */
			return array( sprintf( __( 'It is a comment on “%s”, which is in the trash. Visitors will not see it until that is restored too.', 'liteforge-site-tools' ), Posts::name( $post ) ) );
		}
		return array();
	}

	/**
	 * Restores a comment with its earlier status.
	 *
	 * @param object $item Comment.
	 * @return true|\WP_Error
	 */
	public function restore( object $item ) {
		return wp_untrash_comment( $item->comment_ID ) ? true : new \WP_Error( 'lfst_not_restored', __( 'WordPress could not restore this comment. It is still in the trash.', 'liteforge-site-tools' ) );
	}

	/**
	 * What deleting a comment removes and leaves.
	 *
	 * @param object $item Comment.
	 * @return array{removes: string[], keeps: string[]}
	 */
	public function preview( object $item ): array {
		$replies = (int) get_comments(
			array(
				'parent' => $item->comment_ID,
				'count'  => true,
				'status' => 'any',
			)
		);
		return array(
			'removes' => array( __( 'The comment and its settings', 'liteforge-site-tools' ) ),
			/* translators: %s: number of replies. */
			'keeps'   => $replies ? array( sprintf( _n( '%s reply, which moves up one level', '%s replies, which move up one level', $replies, 'liteforge-site-tools' ), number_format_i18n( $replies ) ) ) : array(),
		);
	}

	/**
	 * Permanently deletes a trashed comment.
	 *
	 * @param object $item      Comment.
	 * @param bool   $uninstall Not used for comments.
	 * @return true|\WP_Error
	 */
	public function purge( object $item, bool $uninstall = false ) {
		return wp_delete_comment( $item->comment_ID, true ) ? true : new \WP_Error( 'lfst_not_deleted', __( 'WordPress could not delete this comment. It is still in the trash.', 'liteforge-site-tools' ) );
	}
}
