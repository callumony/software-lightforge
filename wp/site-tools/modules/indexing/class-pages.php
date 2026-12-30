<?php
/**
 * Pages that search engines may show.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Indexing;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which content is reported to search engines.
 */
final class Pages {

	/**
	 * Post types with their own public pages.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array_values( array_filter( get_post_types( array( 'public' => true ) ), static fn( string $type ): bool => 'attachment' !== $type && is_post_type_viewable( $type ) ) );
	}

	/**
	 * Whether a post is public and may be indexed.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function is_open( \WP_Post $post ): bool {
		if ( 'publish' !== $post->post_status || '' !== $post->post_password || ! in_array( $post->post_type, self::types(), true ) ) {
			return false;
		}
		$document = 'Liteforge\SiteTools\Seo\Document';
		return ! Plugin::is_enabled( 'seo' ) || ! class_exists( $document ) || ! $document::noindex(
			array(
				'key'    => 'singular',
				'object' => $post,
			)
		);
	}

	/**
	 * Why nothing is sent from this site, or an empty string.
	 *
	 * @return string
	 */
	public static function blocked(): string {
		if ( ! get_option( 'blog_public' ) ) {
			return __( 'Under Settings, Reading, search engines are asked not to index this site. Nothing is sent until that is changed.', 'liteforge-site-tools' );
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( 'production' !== wp_get_environment_type() || ! str_contains( $host, '.' ) || preg_match( '/^[\d.]+$|\.(?:test|local|localhost|invalid|example)$/', $host ) ) {
			return __( 'This is a test copy or a local site, so nothing is sent.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Address of the sitemap.
	 *
	 * @param string $chosen Address the owner entered, or an empty string.
	 * @return string Empty when there is none.
	 */
	public static function sitemap( string $chosen ): string {
		if ( '' !== $chosen ) {
			return $chosen;
		}
		return wp_sitemaps_get_server()->sitemaps_enabled() ? (string) get_sitemap_url( 'index' ) : '';
	}
}
