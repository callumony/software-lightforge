<?php
/**
 * Posts, pages, media, templates, patterns, menu items and every other post type.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-off reads before a change; results must be current.

/**
 * Uses the trash WordPress has for posts, and sends deletions that would skip it there too.
 */
final class Posts implements Kind {

	public const META  = '_lfst_trash';
	public const GROUP = '_lfst_trash_group';

	/**
	 * Post types without screens of their own that people still delete through the editor.
	 */
	private const EDITOR_TYPES = array( 'attachment', 'nav_menu_item', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_block', 'wp_font_family', 'wp_font_face' );

	/**
	 * Post types WordPress manages by itself. They are never offered for restoring.
	 */
	public const INTERNAL_TYPES = array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'custom_css', 'wp_global_styles' );

	/**
	 * Posts being permanently deleted right now, keyed by ID.
	 *
	 * @var array<int, true>
	 */
	private static array $deleting = array();

	/**
	 * Rows of posts moving in or out of the trash, keyed by ID.
	 *
	 * @var array<int, \stdClass>
	 */
	private static array $moving = array();

	/**
	 * Menu items sent to the trash during this request.
	 *
	 * @var int[]
	 */
	public static array $menu_items = array();

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'pre_delete_post', array( self::class, 'intercept' ), 100, 2 );
		add_filter( 'pre_delete_attachment', array( self::class, 'intercept' ), 100, 2 );
		add_filter( 'rest_attachment_trashable', '__return_true' );
		add_action( 'deleted_post', array( self::class, 'deleted' ) );
		add_action( 'wp_trash_post', array( self::class, 'remember' ), 1 );
		add_action( 'untrash_post', array( self::class, 'keep_content' ), 1 );
		add_filter( 'wp_insert_post_data', array( self::class, 'unchanged_content' ), PHP_INT_MAX, 2 );
		add_action( 'trashed_post', array( self::class, 'moved' ) );
		add_action( 'untrashed_post', array( self::class, 'moved' ) );
		add_action( 'untrashed_post', array( self::class, 'forget' ) );
	}

	/**
	 * Sends a post to the trash when something asks WordPress to delete it permanently.
	 *
	 * @param mixed    $check Null unless another plugin has already decided.
	 * @param \WP_Post $post  Post.
	 * @return mixed Null to let the deletion continue, otherwise the trashed post or false.
	 */
	public static function intercept( $check, $post ) {
		if ( null !== $check || ! $post instanceof \WP_Post ) {
			return $check;
		}
		if ( ! self::collects( $post ) ) {
			self::$deleting[ $post->ID ] = true;
			return null;
		}
		if ( ! self::trash( $post->ID ) ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			/* translators: 1: item name, 2: item number. */
			\WP_CLI::log( sprintf( __( 'Moved to the trash instead of deleting: %1$s (%2$d). Delete it again to remove it permanently.', 'liteforge-site-tools' ), self::name( $post ), $post->ID ) );
		}
		return $post;
	}

	/**
	 * Whether a deletion should go to the trash.
	 *
	 * @param \WP_Post $post Post about to be deleted.
	 * @return bool
	 */
	private static function collects( \WP_Post $post ): bool {
		$type = get_post_type_object( $post->post_type );
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status || ! $type || in_array( $post->post_type, self::INTERNAL_TYPES, true ) || ! ( $type->show_ui || in_array( $post->post_type, self::EDITOR_TYPES, true ) ) ) {
			return false;
		}
		if ( self::$deleting && in_array( $post->post_type, array( 'nav_menu_item', 'wp_font_face' ), true ) ) {
			// Parts of an item that is itself being permanently deleted.
			return false;
		}
		if ( 'nav_menu_item' === $post->post_type && 'publish' !== $post->post_status ) {
			return false;
		}
		if ( 'attachment' === $post->post_type ) {
			// phpcs:ignore WordPress.Security.NonceVerification -- Only recognises WordPress cleaning up a failed upload, which has checked its own nonce.
			if ( ! empty( $_POST['_wp_upload_failed_cleanup'] ) || in_array( get_post_meta( $post->ID, '_wp_attachment_context', true ), array( 'upgrader', 'import' ), true ) ) {
				return false;
			}
		}
		return Bin::collects( 'post', $post->post_type, (string) $post->ID );
	}

	/**
	 * Moves a post to the trash, even when wp-config.php turns the WordPress trash off.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	public static function trash( int $id ): bool {
		if ( EMPTY_TRASH_DAYS ) {
			return (bool) wp_trash_post( $id );
		}
		// The same steps as wp_trash_post(), which would delete the post here.
		$status = get_post_status( $id );
		/** This filter is documented in wp-includes/post.php */
		$check  = apply_filters( 'pre_trash_post', null, get_post( $id ), $status ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress hook.
		if ( null !== $check ) {
			return (bool) $check;
		}
		/** This action is documented in wp-includes/post.php */
		do_action( 'wp_trash_post', $id, $status ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress hook.
		add_post_meta( $id, '_wp_trash_meta_status', $status );
		add_post_meta( $id, '_wp_trash_meta_time', time() );
		$updated = wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'trash',
			)
		);
		if ( ! $updated ) {
			return false;
		}
		wp_trash_post_comments( $id );
		/** This action is documented in wp-includes/post.php */
		do_action( 'trashed_post', $id, $status ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress hook.
		return true;
	}

	/**
	 * Notes who is deleting a post, and settings WordPress is about to change because of it.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public static function remember( $id ): void {
		self::keep_content( $id );
		$id = (int) $id;
		update_post_meta(
			$id,
			self::META,
			array(
				'user'   => Bin::actor(),
				'front'  => 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $id,
				'posts'  => (int) get_option( 'page_for_posts' ) === $id,
				'sticky' => is_sticky( $id ),
			)
		);
		if ( 'nav_menu_item' === get_post_type( $id ) ) {
			self::$menu_items[] = $id;
			if ( Terms::$open ) {
				update_post_meta( $id, self::GROUP, end( Terms::$open ) );
			}
		}
	}

	/**
	 * Notes the stored text of a post that is about to move in or out of the trash.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public static function keep_content( $id ): void {
		global $wpdb;
		self::$moving[ (int) $id ] = $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt, post_content_filtered, post_status FROM {$wpdb->posts} WHERE ID = %d", $id ) );
	}

	/**
	 * Stops WordPress from filtering the text of a post only because its status changes. Without this, a page with an
	 * embed would lose it when someone who may not save embeds deletes or restores the page.
	 *
	 * @param array<string, mixed> $data    Slashed post fields to be saved.
	 * @param array<string, mixed> $postarr Submitted fields.
	 * @return array<string, mixed>
	 */
	public static function unchanged_content( $data, $postarr ): array {
		$row = self::$moving[ (int) ( $postarr['ID'] ?? 0 ) ] ?? null;
		if ( $row && ( 'trash' === $row->post_status ) !== ( 'trash' === $data['post_status'] ) ) {
			foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' ) as $field ) {
				$data[ $field ] = wp_slash( $row->$field );
			}
		}
		return $data;
	}

	/**
	 * Ends the protection started by keep_content().
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public static function moved( $id ): void {
		unset( self::$moving[ (int) $id ] );
	}

	/**
	 * Clears notes after a post is restored from any screen.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public static function forget( $id ): void {
		delete_post_meta( $id, self::META );
		delete_post_meta( $id, self::GROUP );
	}

	/**
	 * Marks the end of a permanent deletion.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public static function deleted( $id ): void {
		unset( self::$deleting[ (int) $id ] );
	}

	/**
	 * Name to show for a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function name( \WP_Post $post ): string {
		$name = $post->post_title;
		if ( '' === $name && 'nav_menu_item' === $post->post_type ) {
			$object = (int) get_post_meta( $post->ID, '_menu_item_object_id', true );
			$term   = 'taxonomy' === get_post_meta( $post->ID, '_menu_item_type', true ) ? get_term( $object ) : null;
			$name   = $term instanceof \WP_Term ? $term->name : (string) get_post_field( 'post_title', $object, 'raw' );
		}
		$name = trim( html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ) );
		/* translators: %d: item number. */
		return '' === $name ? sprintf( __( 'Untitled (%d)', 'liteforge-site-tools' ), $post->ID ) : $name;
	}

	/**
	 * Conditions that limit a query on the posts table to trashed posts the current user may delete.
	 *
	 * @return array<string, string> SQL conditions keyed by post type.
	 */
	public static function visible(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_col( "SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE post_status = 'trash'" ) as $type ) {
			$object = get_post_type_object( $type );
			if ( in_array( $type, self::INTERNAL_TYPES, true ) ) {
				continue;
			}
			$condition = $wpdb->prepare( 'p.post_type = %s', $type );
			if ( $object ? current_user_can( $object->cap->delete_others_posts ?? 'manage_options' ) : current_user_can( 'manage_options' ) ) {
				$out[ $type ] = $condition;
			} elseif ( $object && current_user_can( $object->cap->delete_posts ?? 'manage_options' ) ) {
				$out[ $type ] = $condition . $wpdb->prepare( ' AND p.post_author = %d', get_current_user_id() );
			}
		}
		return $out;
	}

	/**
	 * Whether the current user may act on a post.
	 *
	 * @param object $item   Post.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public function can( object $item, string $action ): bool {
		// Capabilities of a post type that is not registered cannot be known, so only administrators may act.
		return post_type_exists( $item->post_type ) ? current_user_can( 'delete_post', $item->ID ) : current_user_can( 'manage_options' );
	}

	/**
	 * List details of a post.
	 *
	 * @param object $item Post.
	 * @return array{name: string, typeLabel: string, user: int|null, size: int|null}
	 */
	public function describe( object $item ): array {
		$notes = get_post_meta( $item->ID, self::META, true );
		return array(
			'name'      => self::name( $item ),
			'typeLabel' => self::type_label( $item->post_type ),
			'user'      => is_array( $notes ) ? (int) ( $notes['user'] ?? 0 ) : null,
			'size'      => 'attachment' === $item->post_type ? array_sum( Attachments::files( $item->ID )['own'] ) : null,
		);
	}

	/**
	 * Readable name of a post type.
	 *
	 * @param string $type Post type.
	 * @return string
	 */
	public static function type_label( string $type ): string {
		$object = get_post_type_object( $type );
		return $object ? $object->labels->singular_name : $type;
	}

	/**
	 * Status a post gets when it is restored.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{0: string, 1: string} Status, and the reason when it is not the original one.
	 */
	private static function target( \WP_Post $post ): array {
		$status = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
		if ( 'attachment' === $post->post_type ) {
			return array( 'private' === $status ? 'private' : 'inherit', '' );
		}
		if ( ! get_post_status_object( $status ) || 'trash' === $status ) {
			return array( 'draft', __( 'Its earlier status is not known or no longer exists, so it will be a draft.', 'liteforge-site-tools' ) );
		}
		$type = get_post_type_object( $post->post_type );
		if ( $type && in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) {
			return array( 'draft', __( 'You are not allowed to publish, so it will be a draft.', 'liteforge-site-tools' ) );
		}
		if ( 'future' === $status && strtotime( $post->post_date_gmt . ' UTC' ) <= time() ) {
			return array( 'draft', __( 'The date it was scheduled for has passed. It will be a draft, so it is not published by surprise.', 'liteforge-site-tools' ) );
		}
		return array( $status, '' );
	}

	/**
	 * Differences a restored post would have.
	 *
	 * @param object $item Post.
	 * @return string[]|\WP_Error
	 */
	public function conflicts( object $item ) {
		$out  = array();
		$type = get_post_type_object( $item->post_type );
		if ( ! $type ) {
			/* translators: %s: post type identifier. */
			$out[] = sprintf( __( 'The feature that adds “%s” content is off, so you will not see this item until it is on again.', 'liteforge-site-tools' ), $item->post_type );
		}
		if ( 'nav_menu_item' === $item->post_type && ! wp_get_object_terms( $item->ID, 'nav_menu' ) ) {
			return new \WP_Error( 'lfst_menu_gone', __( 'The menu this item was in has been deleted. Restore the menu first.', 'liteforge-site-tools' ) );
		}
		list( $status, $reason ) = self::target( $item );
		if ( '' !== $reason ) {
			$out[] = $reason;
		}
		$slug = (string) get_post_meta( $item->ID, '_wp_desired_post_slug', true );
		$slug = '' === $slug ? $item->post_name : $slug;
		if ( '' !== $slug && $type ) {
			$unique = wp_unique_post_slug( $slug, $item->ID, $status, $item->post_type, $item->post_parent );
			if ( $unique !== $slug && in_array( $item->post_type, array( 'wp_template', 'wp_template_part' ), true ) ) {
				/* translators: 1: template identifier, 2: new identifier. */
				$out[] = sprintf( __( 'Another template now uses “%1$s”. This one will be kept as “%2$s” and will not replace it.', 'liteforge-site-tools' ), $slug, $unique );
			} elseif ( $unique !== $slug ) {
				/* translators: 1: address ending, 2: new address ending. */
				$out[] = sprintf( __( 'Something else now uses the address “%1$s”. This will use “%2$s”.', 'liteforge-site-tools' ), $slug, $unique );
			}
		}
		if ( $item->post_parent && $type && $type->hierarchical ) {
			$parent = get_post( $item->post_parent );
			if ( ! $parent ) {
				$out[] = __( 'Its parent page no longer exists, so it will be at the top level and its address will change.', 'liteforge-site-tools' );
			} elseif ( 'trash' === $parent->post_status ) {
				/* translators: %s: page title. */
				$out[] = sprintf( __( 'Its parent “%s” is also in the trash. Restore the parent too, or the address of this page will be wrong.', 'liteforge-site-tools' ), self::name( $parent ) );
			}
		}
		if ( 'attachment' === $item->post_type ) {
			$file = (string) get_attached_file( $item->ID );
			if ( ! wp_is_stream( $file ) && ! file_exists( $file ) ) {
				$out[] = __( 'Its file is missing from the uploads folder. Only the title, text and settings can be restored.', 'liteforge-site-tools' );
			}
		}
		$notes = (array) get_post_meta( $item->ID, self::META, true );
		$roles = array(
			'front' => array( 'page_on_front', __( 'It was the homepage, but another page is now. That will not change.', 'liteforge-site-tools' ) ),
			'posts' => array( 'page_for_posts', __( 'It was the posts page, but another page is now. That will not change.', 'liteforge-site-tools' ) ),
		);
		foreach ( $roles as $role => list( $option, $message ) ) {
			if ( ! empty( $notes[ $role ] ) && get_option( $option ) ) {
				$out[] = $message;
			} elseif ( ! empty( $notes[ $role ] ) && ! current_user_can( 'manage_options' ) ) {
				$out[] = __( 'It was the homepage or posts page. Only an administrator can give it that role again, under Settings > Reading.', 'liteforge-site-tools' );
			}
		}
		return $out;
	}

	/**
	 * Restores a post with its comments, status, address and homepage role.
	 *
	 * @param object $item Post.
	 * @return true|\WP_Error
	 */
	public function restore( object $item ) {
		global $wpdb;
		$notes  = (array) get_post_meta( $item->ID, self::META, true );
		$status = self::target( $item )[0];
		if ( $item->post_parent && is_post_type_hierarchical( $item->post_type ) && ! get_post( $item->post_parent ) ) {
			$wpdb->update( $wpdb->posts, array( 'post_parent' => 0 ), array( 'ID' => $item->ID ) );
			clean_post_cache( $item->ID );
		}
		$filter = static fn() => $status;
		add_filter( 'wp_untrash_post_status', $filter, PHP_INT_MAX );
		$done = wp_untrash_post( $item->ID );
		remove_filter( 'wp_untrash_post_status', $filter, PHP_INT_MAX );
		if ( ! $done || 'trash' === get_post_status( $item->ID ) ) {
			return new \WP_Error( 'lfst_not_restored', __( 'WordPress or another plugin refused to restore this. It is still in the trash.', 'liteforge-site-tools' ) );
		}
		if ( 'publish' === $status && current_user_can( 'manage_options' ) ) {
			if ( ! empty( $notes['front'] ) && ! get_option( 'page_on_front' ) ) {
				update_option( 'page_on_front', $item->ID );
				update_option( 'show_on_front', 'page' );
			}
			if ( ! empty( $notes['posts'] ) && ! get_option( 'page_for_posts' ) ) {
				update_option( 'page_for_posts', $item->ID );
			}
		}
		if ( ! empty( $notes['sticky'] ) ) {
			stick_post( $item->ID );
		}
		return true;
	}

	/**
	 * What deleting a post removes and leaves.
	 *
	 * @param object $item Post.
	 * @return array{removes: string[], keeps: string[]}
	 */
	public function preview( object $item ): array {
		global $wpdb;
		$removes = array( __( 'The item, its settings and its links to categories and menus', 'liteforge-site-tools' ) );
		$keeps   = array();
		$count   = static fn( string $sql ): int => (int) $wpdb->get_var( $wpdb->prepare( $sql, $item->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Constant strings below.
		$total   = $count( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'" );
		if ( $total ) {
			/* translators: %s: number of revisions. */
			$removes[] = sprintf( _n( '%s saved revision', '%s saved revisions', $total, 'liteforge-site-tools' ), number_format_i18n( $total ) );
		}
		$total = $count( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d" );
		if ( $total ) {
			/* translators: %s: number of comments. */
			$removes[] = sprintf( _n( '%s comment on it', '%s comments on it', $total, 'liteforge-site-tools' ), number_format_i18n( $total ) );
		}
		if ( 'attachment' === $item->post_type ) {
			$files = Attachments::files( $item->ID );
			foreach ( $files['own'] as $path => $size ) {
				$removes[] = wp_basename( $path ) . ' (' . size_format( $size ) . ')';
			}
			foreach ( $files['shared'] as $path ) {
				/* translators: %s: file name. */
				$keeps[] = sprintf( __( '%s, because another Media Library item uses the same file', 'liteforge-site-tools' ), wp_basename( $path ) );
			}
			foreach ( $files['outside'] as $path ) {
				/* translators: %s: file path. */
				$keeps[] = sprintf( __( '%s, because it is not a plain file inside the uploads folder', 'liteforge-site-tools' ), $path );
			}
			$used = Attachments::used_by( $item->ID );
			if ( $used ) {
				/* translators: %s: list of page titles. */
				$keeps[] = sprintf( __( 'Content that uses this file: %s. The file will be missing there, so replace it first.', 'liteforge-site-tools' ), implode( ', ', $used ) );
			}
			return compact( 'removes', 'keeps' );
		}
		$media = Attachments::used_in( $item );
		if ( $media ) {
			$shown = array_slice( $media, 0, 5 );
			if ( count( $media ) > 5 ) {
				/* translators: %s: number of files. */
				$shown[] = sprintf( __( 'and %s more', 'liteforge-site-tools' ), number_format_i18n( count( $media ) - 5 ) );
			}
			/* translators: %s: list of file names. */
			$keeps[] = sprintf( __( 'Images and files it uses, which are separate items in the Media Library: %s', 'liteforge-site-tools' ), implode( ', ', $shown ) );
		}
		if ( is_post_type_hierarchical( $item->post_type ) ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s", $item->ID, $item->post_type ) );
			if ( $total ) {
				/* translators: %s: number of pages. */
				$keeps[] = sprintf( _n( '%s page below it, which moves up one level', '%s pages below it, which move up one level', $total, 'liteforge-site-tools' ), number_format_i18n( $total ) );
			}
		}
		return compact( 'removes', 'keeps' );
	}

	/**
	 * Permanently deletes a trashed post.
	 *
	 * @param object $item      Post.
	 * @param bool   $uninstall Not used for posts.
	 * @return true|\WP_Error
	 */
	public function purge( object $item, bool $uninstall = false ) {
		if ( 'attachment' === $item->post_type ) {
			return Attachments::purge( $item );
		}
		if ( ! wp_delete_post( $item->ID, true ) || get_post( $item->ID ) ) {
			return new \WP_Error( 'lfst_not_deleted', __( 'WordPress or another plugin refused to delete this. It is still in the trash.', 'liteforge-site-tools' ) );
		}
		return true;
	}
}
