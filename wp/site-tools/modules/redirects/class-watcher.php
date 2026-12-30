<?php
/**
 * Content changes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a redirect when the address of a published page changes, and remembers deleted content so a redirect can be offered.
 *
 * WordPress itself redirects renamed posts of flat types through _wp_old_slug. It does nothing for hierarchical types,
 * so only those are handled here.
 */
final class Watcher {

	private const OFFERS       = 'lfst_redirects_offers';
	private const MAX_OFFERS   = 20;
	private const MAX_CHILDREN = 2000;

	/**
	 * Addresses before an update, by the post being updated and then by affected post.
	 *
	 * @var array<int, array<int, string>>
	 */
	private static array $before = array();

	/**
	 * Adds hooks.
	 *
	 * @param bool $auto Whether address changes create redirects.
	 * @return void
	 */
	public static function register( bool $auto ): void {
		add_action( 'wp_trash_post', array( self::class, 'before_trash' ), 1 );
		add_action( 'before_delete_post', array( self::class, 'before_trash' ), 1 );
		add_action( 'untrashed_post', array( self::class, 'dismiss' ) );
		add_action( 'wp_after_insert_post', array( self::class, 'after_save' ), 20, 2 );
		if ( $auto ) {
			add_action( 'wp_trash_post', array( self::class, 'remember' ), 1 );
			add_action( 'pre_post_update', array( self::class, 'before_update' ), 10, 2 );
			add_action( 'post_updated', array( self::class, 'after_update' ), 20 );
		}
	}

	/**
	 * Path of a post, if it has one that visitors can open.
	 *
	 * @param int $id Post identifier.
	 * @return string Path in stored form, or an empty string.
	 */
	private static function path( int $id ): string {
		if ( ! is_post_publicly_viewable( $id ) ) {
			return '';
		}
		$local = Path::local( (string) get_permalink( $id ) );
		return $local && '' === $local['query'] && '/' !== $local['path'] ? $local['path'] : '';
	}

	/**
	 * Notes current addresses when an update is about to change the slug or parent.
	 *
	 * @param int                  $post_id Post identifier.
	 * @param array<string, mixed> $data    New column values.
	 * @return void
	 */
	public static function before_update( $post_id, $data ): void {
		$post = get_post( $post_id );
		if ( $post && is_array( $data ) && ( ( $data['post_name'] ?? '' ) !== $post->post_name || (int) ( $data['post_parent'] ?? 0 ) !== $post->post_parent ) ) {
			self::remember( (int) $post_id );
		}
	}

	/**
	 * Notes the addresses of a page and everything below it.
	 *
	 * @param int $post_id Post identifier.
	 * @return void
	 */
	public static function remember( $post_id ): void {
		global $wpdb;
		$post_id = (int) $post_id;
		$type    = (string) get_post_type( $post_id );
		// Trashing renames the post before pre_post_update fires, so the first copy is the right one.
		if ( isset( self::$before[ $post_id ] ) || ! is_post_type_hierarchical( $type ) || ! is_post_type_viewable( $type ) ) {
			return;
		}
		$ids   = array( $post_id );
		$level = array( $post_id );
		$found = 1;
		while ( $level && $found < self::MAX_CHILDREN ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$children = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_parent IN (" . implode( ',', $level ) . ')', $type ) ) );
			$level    = array_diff( $children, $ids );
			$ids      = array_merge( $ids, $level );
			$found    = count( $ids );
		}
		_prime_post_caches( $ids, false, false );
		self::$before[ $post_id ] = array_filter( array_combine( $ids, array_map( array( self::class, 'path' ), $ids ) ) );
	}

	/**
	 * Adds redirects for every address that changed.
	 *
	 * @param int $post_id Post identifier.
	 * @return void
	 */
	public static function after_update( $post_id ): void {
		$before = self::$before[ (int) $post_id ] ?? array();
		unset( self::$before[ (int) $post_id ] );
		$create = array();
		$change = array();
		$free   = array();
		foreach ( $before as $id => $old ) {
			$new = self::path( $id );
			if ( '' === $new || Path::slashless( $new ) === Path::slashless( $old ) ) {
				continue;
			}
			$free[] = $new;
			Store::follow( $old, $id );
			// An address with this suffix exists only while the parent page is in the trash.
			if ( str_contains( $old, '__trashed/' ) ) {
				continue;
			}
			$rule          = new Rule();
			$rule->source  = $old;
			$rule->post_id = $id;
			$rule->origin  = 'auto';
			$existing      = Store::same_source( $rule );
			if ( ! $existing ) {
				$create[] = $rule;
			} elseif ( 'auto' === $existing->origin ) {
				$existing->post_id = $id;
				$change[]          = $existing;
			}
		}
		self::release( $free );
		if ( $change ) {
			Store::update( $change );
		}
		if ( $create && Store::count() + count( $create ) <= Store::MAX_RULES ) {
			Store::insert( $create );
		}
	}

	/**
	 * Lets new content use an address that an automatic redirect still holds.
	 *
	 * @param int      $post_id Post identifier.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function after_save( $post_id, $post ): void {
		if ( Store::index() && $post instanceof \WP_Post && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) {
			self::release( array( self::path( (int) $post_id ) ) );
		}
	}

	/**
	 * Deletes automatic redirects from addresses that are in use again. Redirects made by a person are kept.
	 *
	 * @param string[] $paths Paths in stored form.
	 * @return void
	 */
	private static function release( array $paths ): void {
		$ids    = array();
		$source = new Database_Source();
		foreach ( array_filter( $paths ) as $path ) {
			$rule         = new Rule();
			$rule->source = $path;
			foreach ( $source->find( array( $rule->key() ) ) as $found ) {
				if ( 'auto' === $found->origin && null !== $found->match( $path, '' ) ) {
					$ids[] = $found->id;
				}
			}
		}
		Store::delete( $ids );
	}

	/**
	 * Remembers public content that is about to be deleted, so the owner can be offered a redirect.
	 *
	 * @param int $post_id Post identifier.
	 * @return void
	 */
	public static function before_trash( $post_id ): void {
		$path = self::path( (int) $post_id );
		if ( '' === $path || 'attachment' === get_post_type( $post_id ) ) {
			return;
		}
		$offers = self::stored();
		unset( $offers[ $post_id ] );
		$offers[ $post_id ] = array(
			'path'  => $path,
			'title' => html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' ),
			'time'  => time(),
		);
		update_option( self::OFFERS, array_slice( $offers, -self::MAX_OFFERS, null, true ), false );
	}

	/**
	 * Forgets an offer.
	 *
	 * @param int $post_id Post identifier.
	 * @return void
	 */
	public static function dismiss( $post_id ): void {
		$offers = self::stored();
		if ( isset( $offers[ $post_id ] ) ) {
			unset( $offers[ $post_id ] );
			update_option( self::OFFERS, $offers, false );
		}
	}

	/**
	 * Stored offers by post identifier.
	 *
	 * @return array<int, array{path: string, title: string, time: int}>
	 */
	private static function stored(): array {
		$offers = get_option( self::OFFERS, array() );
		return is_array( $offers ) ? $offers : array();
	}

	/**
	 * Deleted content whose address has no redirect and is not in use again, newest first.
	 *
	 * @return array<int, array{id: int, path: string, title: string, time: int}>
	 */
	public static function offers(): array {
		$source = new Database_Source();
		$list   = array();
		foreach ( self::stored() as $id => $offer ) {
			if ( ! Matcher::find( $source, $offer['path'], '' ) && ! Live::at( $offer['path'] ) ) {
				$list[] = array( 'id' => $id ) + $offer;
			}
		}
		return array_reverse( $list );
	}

	/**
	 * Offers a redirect on the content list right after something was deleted.
	 *
	 * @return void
	 */
	public static function notice(): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification -- Only decides whether a message is shown.
		if ( ! $screen || 'edit' !== $screen->base || ! current_user_can( 'manage_options' ) || ( ! isset( $_GET['trashed'] ) && ! isset( $_GET['deleted'] ) ) ) {
			return;
		}
		$offers = array_filter( self::offers(), static fn( array $offer ): bool => $offer['time'] > time() - 5 * MINUTE_IN_SECONDS );
		if ( ! $offers ) {
			return;
		}
		$links = array_map(
			static fn( array $offer ): string => sprintf(
				'<li><code>%1$s</code> <a href="%2$s">%3$s</a></li>',
				esc_html( $offer['path'] ),
				esc_url( Redirects::screen_url( array( 'from' => $offer['path'] ) ) ),
				/* translators: %s: page title. */
				esc_html( sprintf( __( 'Redirect “%s” to another page', 'liteforge-site-tools' ), $offer['title'] ) )
			),
			array_slice( $offers, 0, 5 )
		);
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Visitors and search engines may still use these addresses:', 'liteforge-site-tools' ) . '</p><ul>' . implode( '', $links ) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
	}
}
