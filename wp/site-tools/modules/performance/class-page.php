<?php
/**
 * Pages of the site.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Gives each page a short key, so that no address a visitor typed is ever stored.
 *
 * Keys: home, post:<id>, term:<id>, type:<post type archive> and other.
 */
final class Page {

	public const PATTERN = '^(?:home|other|(?:post|term):[1-9][0-9]{0,18}|type:[a-z0-9_-]{1,20})$';

	/**
	 * Key of the page being shown. Works from the "wp" action on.
	 *
	 * @return string
	 */
	public static function current(): string {
		$object = get_queried_object();
		if ( is_front_page() && ! is_paged() ) {
			return 'home';
		}
		if ( ! is_paged() && ( is_singular() || is_home() ) && $object instanceof \WP_Post ) {
			return 'post:' . $object->ID;
		}
		if ( ( is_category() || is_tag() || is_tax() ) && $object instanceof \WP_Term ) {
			return 'term:' . $object->term_id;
		}
		if ( is_post_type_archive() && $object instanceof \WP_Post_Type ) {
			return 'type:' . $object->name;
		}
		return 'other';
	}

	/**
	 * Whether a key belongs to a page that visitors can open.
	 *
	 * @param string $key Page key.
	 * @return bool
	 */
	public static function exists( string $key ): bool {
		if ( in_array( $key, array( 'home', 'other' ), true ) ) {
			return true;
		}
		list( $kind, $name ) = array_pad( explode( ':', $key, 2 ), 2, '' );
		if ( 'post' === $kind ) {
			return is_post_publicly_viewable( (int) $name );
		}
		if ( 'term' === $kind ) {
			$term = get_term( (int) $name );
			return $term instanceof \WP_Term && is_taxonomy_viewable( $term->taxonomy );
		}
		$type = 'type' === $kind ? get_post_type_object( $name ) : null;
		return $type && $type->has_archive && is_post_type_viewable( $type );
	}

	/**
	 * Name, address and editor of a page.
	 *
	 * @param string $key Page key.
	 * @return array{title: string, url: string, edit: string} Address and editor are empty when there are none.
	 */
	public static function describe( string $key ): array {
		$page                = array(
			'title' => __( 'Other pages', 'liteforge-site-tools' ),
			'url'   => '',
			'edit'  => '',
		);
		list( $kind, $name ) = array_pad( explode( ':', $key, 2 ), 2, '' );
		if ( 'home' === $kind ) {
			$front         = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
			$page['title'] = __( 'Home page', 'liteforge-site-tools' );
			$page['url']   = home_url( '/' );
			$page['edit']  = $front ? (string) get_edit_post_link( $front, 'raw' ) : '';
		} elseif ( 'post' === $kind ) {
			$post          = get_post( (int) $name );
			$title         = $post ? trim( wp_strip_all_tags( get_the_title( $post ) ) ) : '';
			$page['title'] = $title ? $title : __( 'Page without a title, or deleted', 'liteforge-site-tools' );
			$page['url']   = $post ? (string) get_permalink( $post ) : '';
			$page['edit']  = $post ? (string) get_edit_post_link( $post, 'raw' ) : '';
		} elseif ( 'term' === $kind ) {
			$term          = get_term( (int) $name );
			$link          = $term instanceof \WP_Term ? get_term_link( $term ) : '';
			$page['title'] = $term instanceof \WP_Term ? $term->name : __( 'Deleted category', 'liteforge-site-tools' );
			$page['url']   = is_string( $link ) ? $link : '';
		} elseif ( 'type' === $kind ) {
			$type          = get_post_type_object( $name );
			$page['title'] = $type ? $type->labels->name : $name;
			$page['url']   = (string) get_post_type_archive_link( $name );
		}
		$page['title'] = html_entity_decode( $page['title'], ENT_QUOTES, 'UTF-8' );
		return $page;
	}

	/**
	 * Turns an entered address into a full address on this site.
	 *
	 * @param string $url Full address, or a path that starts with a slash.
	 * @return string Empty when the address is not a public page of this site.
	 */
	public static function address( string $url ): string {
		$url  = trim( $url );
		$home = (array) wp_parse_url( home_url( '/' ) );
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $url;
		}
		$url   = sanitize_url( $url, array( 'http', 'https' ) );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || strtolower( $parts['host'] ?? '' ) !== strtolower( $home['host'] ) || ( $parts['port'] ?? 0 ) !== ( $home['port'] ?? 0 ) ) {
			return '';
		}
		if ( preg_match( '~/(?:wp-admin|wp-json|wp-includes|wp-content)(?:/|$)|(?<!/index)\.php(?:/|$)~i', $parts['path'] ?? '/' ) ) {
			return '';
		}
		$url = remove_query_arg( Probe::PARAM, strtok( $url, '#' ) );
		return set_url_scheme( $url, $home['scheme'] );
	}

	/**
	 * Whether a file is served by this site.
	 *
	 * @param string $url Full address.
	 * @return bool
	 */
	public static function is_own_file( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$own  = array_map(
			static fn( $address ) => strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ),
			array( home_url(), site_url(), content_url(), wp_upload_dir( null, false )['baseurl'] )
		);
		return '' !== $host && in_array( $host, $own, true ) && preg_match( '~^https?://~i', $url );
	}
}
