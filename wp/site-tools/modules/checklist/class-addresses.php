<?php
/**
 * Looks up links on this site.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

use Liteforge\SiteTools\Redirects\Database_Source;
use Liteforge\SiteTools\Redirects\Matcher;
use Liteforge\SiteTools\Redirects\Path;

defined( 'ABSPATH' ) || exit;

/**
 * Decides from the database and the files of the site whether an address exists. Nothing is requested over the network.
 */
final class Addresses {

	/**
	 * Looks up an address.
	 *
	 * @param string   $href Address as written in a link.
	 * @param \WP_Post $post Content that holds the link.
	 * @return array{status: string, post: int, fragment: string} Status is one of:
	 *         empty: no address or only #;
	 *         other: not a web page, such as mailto;
	 *         script: runs code instead of opening a page;
	 *         external: another site;
	 *         found: exists here;
	 *         hidden: content that visitors cannot open;
	 *         missing: does not exist here.
	 */
	public static function find( string $href, \WP_Post $post ): array {
		$href   = trim( $href );
		$answer = static fn( string $status, int $id = 0, string $fragment = '' ): array => array(
			'status'   => $status,
			'post'     => $id,
			'fragment' => $fragment,
		);
		if ( '' === $href || '#' === $href ) {
			return $answer( 'empty' );
		}
		if ( '#' === $href[0] ) {
			return $answer( 'found', $post->ID, rawurldecode( substr( $href, 1 ) ) );
		}
		if ( preg_match( '/^\s*(?:javascript|vbscript|data):/i', $href ) ) {
			return $answer( 'script' );
		}
		if ( preg_match( '/^[a-z][a-z0-9+.-]*:/i', $href ) && ! preg_match( '#^https?://#i', $href ) ) {
			return $answer( 'other' );
		}
		$base = 'publish' === $post->post_status ? (string) get_permalink( $post ) : home_url( '/' );
		$url  = \WP_Http::make_absolute_url( $href, $base );
		$host = static fn( string $address ): string => (string) preg_replace( '/^www\./', '', strtolower( wp_parse_url( $address, PHP_URL_HOST ) . ':' . wp_parse_url( $address, PHP_URL_PORT ) ) );
		if ( $host( $url ) !== $host( home_url() ) && $host( $url ) !== $host( site_url() ) ) {
			return $answer( 'external' );
		}
		$fragment = rawurldecode( (string) wp_parse_url( $url, PHP_URL_FRAGMENT ) );
		$found    = self::local( (string) strtok( $url, '#' ) );
		return $answer( $found['status'], $found['post'], $fragment );
	}

	/**
	 * Looks up an address on this server.
	 *
	 * @param string $url Full address without fragment.
	 * @return array{status: string, post: int}
	 */
	private static function local( string $url ): array {
		$found = static fn( string $status = 'found', int $id = 0 ): array => array(
			'status' => $status,
			'post'   => $id,
		);
		$path  = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$home  = rawurldecode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		if ( preg_match( '/(?:^|&)(?:p|page_id|attachment_id)=(\d+)/', $query, $m ) ) {
			return self::post( (int) $m[1] );
		}
		$file = self::file( $path );
		if ( null !== $file ) {
			return $found( $file ? 'found' : 'missing' );
		}
		if ( ! str_starts_with( trailingslashit( $path ), $home ) ) {
			// Another program on the same domain, which cannot be judged from here.
			return $found();
		}
		$relative = trim( substr( $path, strlen( $home ) ), '/' );
		if ( '' === $relative || 'index.php' === $relative ) {
			return $found( 'found', 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0 );
		}
		$id = url_to_postid( $url );
		if ( $id && 'hidden' !== self::post( $id )['status'] ) {
			return self::post( $id );
		}
		if ( self::is_redirected( $url, basename( $relative ) ) || self::is_listing( $relative ) ) {
			return $found();
		}
		if ( ! $id ) {
			// Drafts have an address only once they are published, but the link may already use it.
			$page = get_page_by_path( $relative, OBJECT, array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) ) );
			$id   = $page ? $page->ID : 0;
		}
		return $id ? self::post( $id ) : $found( 'missing' );
	}

	/**
	 * Describes linked content.
	 *
	 * @param int $id Post identifier.
	 * @return array{status: string, post: int}
	 */
	private static function post( int $id ): array {
		$post = get_post( $id );
		return array(
			'status' => ! $post ? 'missing' : ( is_post_publicly_viewable( $post ) ? 'found' : 'hidden' ),
			'post'   => $post ? $id : 0,
		);
	}

	/**
	 * Checks an address that the web server answers with a file.
	 *
	 * @param string $path Decoded path.
	 * @return bool|null Whether the file exists, or null when the address is not a file.
	 */
	private static function file( string $path ): ?bool {
		$root = rawurldecode( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ) );
		if ( ! str_starts_with( $path, $root ) || validate_file( $path ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $root ) );
		if ( '' === $relative || 'index.php' === $relative ) {
			return null;
		}
		if ( file_exists( ABSPATH . $relative ) ) {
			return true;
		}
		$uploads = wp_get_upload_dir();
		$folder  = trailingslashit( rawurldecode( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) ) );
		return str_starts_with( $path, $folder ) ? file_exists( trailingslashit( $uploads['basedir'] ) . substr( $path, strlen( $folder ) ) ) : null;
	}

	/**
	 * Whether visitors are sent on from an old address.
	 *
	 * @param string $url  Full address.
	 * @param string $slug Last part of the address.
	 * @return bool
	 */
	private static function is_redirected( string $url, string $slug ): bool {
		if ( Content::feature( 'redirects' ) && class_exists( Matcher::class ) && class_exists( Database_Source::class ) ) {
			$local = Path::local( $url );
			$match = $local ? Matcher::find( new Database_Source(), $local['path'], $local['query'] ) : null;
			if ( $match ) {
				// An empty address means that the page is gone for good.
				return '' !== $match['url'];
			}
		}
		$old = get_posts(
			array(
				'post_type'        => 'any',
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => '_wp_old_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs only for a link that leads nowhere.
				'meta_value'       => sanitize_title( $slug ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return (bool) $old;
	}

	/**
	 * Whether an address is a list that WordPress makes, such as a category, an author or an archive.
	 *
	 * @param string $request Path below the home address.
	 * @return bool
	 */
	private static function is_listing( string $request ): bool {
		global $wp_rewrite;
		$taxonomies = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( $taxonomy->query_var ) {
				$taxonomies[ $taxonomy->query_var ] = $taxonomy->name;
			}
		}
		$singular = array( 'pagename', 'name', 'attachment' );
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( $type->query_var ) {
				$singular[] = $type->query_var;
			}
		}
		foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $pattern => $target ) {
			if ( ! preg_match( "#^{$pattern}#", $request, $matches ) ) {
				continue;
			}
			parse_str( \WP_MatchesMapRegex::apply( (string) preg_replace( '!^.+\?!', '', $target ), $matches ), $vars );
			$vars = array_filter( $vars, static fn( $value ): bool => is_string( $value ) && '' !== $value );
			if ( isset( $vars['pagename'] ) && $wp_rewrite->use_verbose_page_rules ) {
				// WordPress tries the next rule when there is no such page.
				continue;
			}
			if ( array_intersect( $singular, array_keys( $vars ) ) ) {
				return false;
			}
			foreach ( array_intersect_key( $vars, $taxonomies ) as $name => $slug ) {
				if ( ! get_term_by( 'slug', basename( $slug ), $taxonomies[ $name ] ) ) {
					return false;
				}
			}
			return ! isset( $vars['author_name'] ) || (bool) get_user_by( 'slug', $vars['author_name'] );
		}
		return false;
	}
}
