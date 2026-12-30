<?php
/**
 * The page a graph is built for.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Describes one page: its address, title and post, if it has one.
 */
final class Context {

	/**
	 * Sets the page details.
	 *
	 * @param string        $kind  One of front, post, archive or search.
	 * @param string        $url   Canonical address.
	 * @param string        $title Page title.
	 * @param \WP_Post|null $post  Post shown on the page.
	 */
	public function __construct( public string $kind, public string $url, public string $title, public ?\WP_Post $post = null ) {}

	/**
	 * Address of the home page with a trailing slash. Site-wide identifiers start with it.
	 *
	 * @return string
	 */
	public static function home_url(): string {
		return home_url( '/' );
	}

	/**
	 * Context for the front page, whether it shows a page or the latest posts.
	 *
	 * @return self
	 */
	public static function front(): self {
		$post = 'page' === get_option( 'show_on_front' ) ? get_post( (int) get_option( 'page_on_front' ) ) : null;
		return $post ? self::from_post( $post ) : new self( 'front', self::home_url(), self::plain( get_bloginfo( 'name' ) ) );
	}

	/**
	 * Context for one post, saved or being edited.
	 *
	 * @param \WP_Post $post Post object.
	 * @return self
	 */
	public static function from_post( \WP_Post $post ): self {
		$paged = 'page' === get_option( 'show_on_front' );
		$front = $paged && (int) get_option( 'page_on_front' ) === $post->ID;
		$blog  = $paged && (int) get_option( 'page_for_posts' ) === $post->ID;
		return new self( $front ? 'front' : ( $blog ? 'archive' : 'post' ), $front ? self::home_url() : (string) get_permalink( $post ), self::plain( $post->post_title ), $post );
	}

	/**
	 * Context for the current front-end request.
	 *
	 * @return self|null Null when the request has no page to describe, such as an error page.
	 */
	public static function from_query(): ?self {
		if ( is_404() || is_feed() || is_embed() ) {
			return null;
		}
		if ( is_search() ) {
			return new self( 'search', get_search_link(), '' );
		}
		if ( is_front_page() ) {
			return self::front();
		}
		if ( is_singular() || is_home() ) {
			$post = get_queried_object();
			return $post instanceof \WP_Post ? self::from_post( $post ) : null;
		}
		$object = get_queried_object();
		$url    = '';
		if ( $object instanceof \WP_Term ) {
			$url = get_term_link( $object );
		} elseif ( $object instanceof \WP_User ) {
			$url = get_author_posts_url( $object->ID );
		} elseif ( $object instanceof \WP_Post_Type ) {
			$url = get_post_type_archive_link( $object->name );
		} elseif ( is_day() ) {
			$url = get_day_link( get_query_var( 'year' ), get_query_var( 'monthnum' ), get_query_var( 'day' ) );
		} elseif ( is_month() ) {
			$url = get_month_link( get_query_var( 'year' ), get_query_var( 'monthnum' ) );
		} elseif ( is_year() ) {
			$url = get_year_link( get_query_var( 'year' ) );
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		return new self( 'archive', $url, self::plain( get_the_archive_title() ) );
	}

	/**
	 * Whether visitors can read the post content without a password.
	 *
	 * @return bool
	 */
	public function has_public_content(): bool {
		return $this->post && '' === $this->post->post_password;
	}

	/**
	 * Converts a title to plain text.
	 *
	 * @param string $text Text that may contain tags and entities.
	 * @return string
	 */
	public static function plain( string $text ): string {
		return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ?? '' );
	}
}
