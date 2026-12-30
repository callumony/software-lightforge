<?php
/**
 * Duplicating content.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Utilities;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Duplicate" link to the content lists. The copy is a draft.
 */
final class Duplicate {

	private const ACTION = 'lfst_duplicate';

	/** Fields that belong to the original only. */
	private const SKIP = '/^(?:_edit_|_wp_old_|_wp_trash_|_lfst_google|_lfst_indexnow|_pingme|_encloseme)/';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'post_row_actions', array( self::class, 'link' ), 10, 2 );
		add_filter( 'page_row_actions', array( self::class, 'link' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'run' ) );
	}

	/**
	 * Whether the current user may copy a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function allowed( \WP_Post $post ): bool {
		$type = get_post_type_object( $post->post_type );
		return $type && 'attachment' !== $post->post_type && 'trash' !== $post->post_status && current_user_can( $type->cap->create_posts ) && current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Adds the link.
	 *
	 * @param array<string, string> $actions Links.
	 * @param \WP_Post              $post    Post.
	 * @return array<string, string>
	 */
	public static function link( $actions, $post ) {
		if ( self::allowed( $post ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . "&post={$post->ID}" ), self::ACTION . $post->ID );
			/* translators: %s: title. */
			$actions['lfst_duplicate'] = sprintf( '<a href="%1$s" aria-label="%2$s">%3$s</a>', esc_url( $url ), esc_attr( sprintf( __( 'Duplicate "%s"', 'liteforge-site-tools' ), get_the_title( $post ) ) ), esc_html__( 'Duplicate', 'liteforge-site-tools' ) );
		}
		return $actions;
	}

	/**
	 * Makes the copy and opens it.
	 *
	 * @return void
	 */
	public static function run(): void {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		check_admin_referer( self::ACTION . $id );
		$post = get_post( $id );
		if ( ! $post || ! self::allowed( $post ) ) {
			wp_die( esc_html__( 'You are not allowed to copy this.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		$copy = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => $post->post_type,
					'post_status'    => 'draft',
					/* translators: %s: title. */
					'post_title'     => sprintf( __( '%s (copy)', 'liteforge-site-tools' ), $post->post_title ),
					'post_content'   => $post->post_content,
					'post_excerpt'   => $post->post_excerpt,
					'post_parent'    => $post->post_parent,
					'post_password'  => $post->post_password,
					'menu_order'     => $post->menu_order,
					'comment_status' => $post->comment_status,
					'ping_status'    => $post->ping_status,
					'post_author'    => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $copy ) ) {
			wp_die( esc_html( $copy->get_error_message() ), '', array( 'response' => 500 ) );
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				wp_set_object_terms( $copy, $terms, $taxonomy );
			}
		}
		foreach ( get_post_meta( $id ) as $key => $values ) {
			if ( preg_match( self::SKIP, (string) $key ) ) {
				continue;
			}
			delete_post_meta( $copy, $key );
			foreach ( $values as $value ) {
				add_post_meta( $copy, $key, wp_slash( maybe_unserialize( $value ) ) );
			}
		}
		wp_safe_redirect( (string) get_edit_post_link( $copy, 'raw' ) );
		exit;
	}
}
