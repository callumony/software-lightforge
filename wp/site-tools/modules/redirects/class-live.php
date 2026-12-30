<?php
/**
 * Pages that already use an address.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Finds public content by address, to warn before a redirect hides it.
 */
final class Live {

	private const LIMIT = 5000;

	/**
	 * Parts of addresses that were looked up, and whether a post or term has that name.
	 *
	 * @var array<string, bool>
	 */
	private static array $names = array();

	/**
	 * Parts of a path in the form WordPress stores names.
	 *
	 * @param string $path Path in stored form.
	 * @return string[]
	 */
	private static function parts( string $path ): array {
		return array_map( 'sanitize_title_for_query', array_filter( explode( '/', $path ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Looks up the names in many paths at once, which spares a list several queries for each address.
	 *
	 * @param string[] $paths Paths in stored form.
	 * @return void
	 */
	public static function prime( array $paths ): void {
		global $wpdb;
		$names = array_unique( array_merge( array(), ...array_map( array( self::class, 'parts' ), array_values( $paths ) ) ) );
		// With other permalinks, or a plugin that answers itself, a page can have an address without its name.
		if ( ! $names || ! str_contains( (string) get_option( 'permalink_structure' ), '%postname%' ) || has_filter( 'url_to_postid' ) ) {
			return;
		}
		$slots = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		// phpcs:ignore WordPress.DB
		$found       = $wpdb->get_col( $wpdb->prepare( "SELECT post_name FROM {$wpdb->posts} WHERE post_name IN ({$slots}) UNION SELECT slug FROM {$wpdb->terms} WHERE slug IN ({$slots})", array( ...$names, ...$names ) ) );
		self::$names = array_fill_keys( array_map( 'strtolower', $found ), true ) + array_fill_keys( $names, false ) + self::$names;
	}

	/**
	 * Whether prime() found that no post or term can have this path.
	 *
	 * @param string $path Path in stored form.
	 * @return bool
	 */
	private static function is_unused( string $path ): bool {
		foreach ( self::parts( $path ) as $name ) {
			// A number can be an identifier.
			if ( ctype_digit( $name ) || ( self::$names[ strtolower( $name ) ] ?? true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * What visitors see at an address now.
	 *
	 * @param string $path  Path in stored form.
	 * @param string $query Required query, or an empty string.
	 * @return array{title: string, edit: string}|null
	 */
	public static function at( string $path, string $query = '' ): ?array {
		if ( '' !== $query ) {
			// Other parameters do not select a page, so only the address with these parameters is affected.
			return preg_match( '/(?:^|&)(?:p|page_id|attachment_id)=\d/', $query ) ? self::post( url_to_postid( Path::url( $path, $query ) ) ) : null;
		}
		if ( '/' === $path ) {
			return self::found( __( 'the home page', 'liteforge-site-tools' ) );
		}
		$unused = self::is_unused( $path );
		$post   = $unused ? null : self::post( url_to_postid( Path::url( $path ) ) );
		if ( $post ) {
			return $post;
		}
		$is_same = static function ( $url ) use ( $path ): bool {
			$local = is_string( $url ) ? Path::local( $url ) : null;
			return $local && '' === $local['query'] && Path::fold( Path::slashless( $local['path'] ) ) === Path::fold( Path::slashless( $path ) );
		};
		foreach ( get_post_types( array( 'has_archive' => true ), 'objects' ) as $type ) {
			if ( is_post_type_viewable( $type ) && $is_same( get_post_type_archive_link( $type->name ) ) ) {
				return self::found( $type->labels->name );
			}
		}
		$slug  = basename( Path::slashless( $path ) );
		$terms = $unused || '' === $slug ? array() : get_terms(
			array(
				'taxonomy'               => array_values( array_filter( get_taxonomies(), 'is_taxonomy_viewable' ) ),
				'slug'                   => $slug,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $is_same( get_term_link( $term ) ) ) {
				return self::found( $term->name );
			}
		}
		return null;
	}

	/**
	 * Whether the web server delivers a file at this address without asking WordPress.
	 *
	 * @param string $path Path in stored form.
	 * @return bool
	 */
	public static function is_file( string $path ): bool {
		// WordPress itself answers for index.php.
		return '/index.php' !== $path && Path::base() === untrailingslashit( set_url_scheme( (string) get_option( 'siteurl' ) ) ) && ! Path::has_dots( $path ) && ! str_contains( $path, '%' ) && is_file( ABSPATH . ltrim( $path, '/' ) );
	}

	/**
	 * Describes a post when visitors can open it.
	 *
	 * @param int $id Post identifier, or 0.
	 * @return array{title: string, edit: string}|null
	 */
	private static function post( int $id ): ?array {
		if ( ! $id || ! is_post_publicly_viewable( $id ) ) {
			return null;
		}
		$title = trim( wp_strip_all_tags( get_the_title( $id ) ) );
		/* translators: %d: post identifier. */
		return self::found( '' === $title ? sprintf( __( 'untitled content %d', 'liteforge-site-tools' ), $id ) : $title, (string) get_edit_post_link( $id, 'raw' ) );
	}

	/**
	 * Result of a search.
	 *
	 * @param string $title Name of the page.
	 * @param string $edit  Address of its edit screen, or an empty string.
	 * @return array{title: string, edit: string}
	 */
	private static function found( string $title, string $edit = '' ): array {
		return array(
			'title' => html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ),
			'edit'  => $edit,
		);
	}

	/**
	 * Addresses of the newest public content.
	 *
	 * @return array<string, int> Post identifiers by lower-case path without trailing slash.
	 */
	public static function map(): array {
		static $map = null;
		if ( null === $map ) {
			$map   = array();
			$types = array_diff( array_filter( get_post_types(), 'is_post_type_viewable' ), array( 'attachment' ) );
			$ids   = $types ? get_posts(
				array(
					'post_type'        => array_values( $types ),
					'post_status'      => 'publish',
					'posts_per_page'   => self::LIMIT, // phpcs:ignore WordPress.WP.PostsPerPage -- Runs only while a redirect is saved or a file is checked.
					'fields'           => 'ids',
					'suppress_filters' => true,
				)
			) : array();
			_prime_post_caches( $ids, str_contains( (string) get_option( 'permalink_structure' ), '%category%' ), false );
			foreach ( $ids as $id ) {
				$local = Path::local( (string) get_permalink( $id ) );
				if ( $local && '' === $local['query'] ) {
					$map[ Path::fold( Path::slashless( $local['path'] ) ) ] = $id;
				}
			}
		}
		return $map;
	}

	/**
	 * Whether the map covers all content.
	 *
	 * @return bool
	 */
	public static function is_complete(): bool {
		return count( self::map() ) < self::LIMIT - 1;
	}

	/**
	 * Pages hidden by a wildcard or pattern.
	 *
	 * @param Rule $rule Redirect.
	 * @return int[]
	 */
	public static function matching( Rule $rule ): array {
		if ( '' !== $rule->query() ) {
			return array();
		}
		$ids    = array();
		$source = new Memory_Source( array( $rule ) );
		foreach ( self::map() as $path => $id ) {
			if ( Matcher::find( $source, trailingslashit( (string) $path ), '' ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}
}
