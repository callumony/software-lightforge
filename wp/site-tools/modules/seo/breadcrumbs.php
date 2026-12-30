<?php
/**
 * Breadcrumb trail and block output.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the path from the home page to a page. Other modules can call this whether or not the SEO module is enabled.
 *
 * @param \WP_Post|null $post Content to describe. Defaults to the page being shown.
 * @return array<int, array{label: string, url: string, current: bool}> Plain text labels and unescaped addresses. The
 *                                                                      current page is last.
 */
function breadcrumb_trail( ?\WP_Post $post = null ): array {
	$context = $post
		? array(
			'key'    => (int) get_option( 'page_on_front' ) === $post->ID && 'page' === get_option( 'show_on_front' ) ? 'home' : 'post_type:' . $post->post_type,
			'object' => $post,
		)
		: Document::context();
	$object  = $context['object'];
	$items   = array( array( __( 'Home', 'liteforge-site-tools' ), home_url( '/' ) ) );
	$blog_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
	$blog    = $blog_id ? array( array( Document::plain( get_the_title( $blog_id ) ), (string) get_permalink( $blog_id ) ) ) : array();

	if ( 'home' === $context['key'] ) {
		$object = null;
	} elseif ( $object instanceof \WP_Post ) {
		$items   = array_merge( $items, post_parents( $object, $blog ) );
		$items[] = array( Document::content_title( $context ), (string) get_permalink( $object ) );
	} elseif ( $object instanceof \WP_Term ) {
		$types   = get_taxonomy( $object->taxonomy )->object_type;
		$items   = array_merge( $items, in_array( 'post', $types, true ) ? $blog : ( 1 === count( $types ) ? archive_item( $types[0] ) : array() ), term_items( $object ) );
	} elseif ( 'date' === $context['key'] ) {
		$items   = array_merge( $items, $blog );
		$year    = (int) get_the_date( 'Y' );
		$month   = (int) get_the_date( 'n' );
		$items[] = array( Document::plain( get_the_date( 'Y' ) ), get_year_link( $year ) );
		if ( is_month() || is_day() ) {
			$items[] = array( Document::plain( get_the_date( 'F' ) ), get_month_link( $year, $month ) );
		}
		if ( is_day() ) {
			$items[] = array( Document::plain( get_the_date( 'j' ) ), get_day_link( $year, $month, (int) get_the_date( 'j' ) ) );
		}
	} else {
		$url     = 'search' === $context['key'] ? (string) get_search_link() : Document::canonical( $context );
		$items[] = array( Document::content_title( $context ), $url );
	}

	$page = $post ? 0 : max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	if ( $page > 1 && ! is_404() ) {
		/* translators: %s: page number. */
		$items[] = array( sprintf( __( 'Page %s', 'liteforge-site-tools' ), number_format_i18n( $page ) ), '' );
	}
	$items = array_values( array_filter( $items, static fn( array $item ) => '' !== $item[0] ) );
	$last  = count( $items ) - 1;
	$trail = array();
	foreach ( $items as $i => $item ) {
		$trail[] = array(
			'label'   => $item[0],
			'url'     => $item[1],
			'current' => $i === $last,
		);
	}
	/**
	 * Filters the breadcrumb trail.
	 *
	 * @param array         $trail Items with label, url and current.
	 * @param \WP_Post|null $post  Content passed by the caller, or null for the page being shown.
	 */
	return apply_filters( 'lfst_breadcrumb_trail', $trail, $post );
}

/**
 * Items between the home page and a piece of content.
 *
 * @param \WP_Post                          $post Content.
 * @param array<int, array{string, string}> $blog Posts page item, if the site has one.
 * @return array<int, array{string, string}> Label and address pairs.
 */
function post_parents( \WP_Post $post, array $blog ): array {
	$items = 'post' === $post->post_type ? $blog : archive_item( $post->post_type );
	foreach ( array_reverse( get_post_ancestors( $post ) ) as $id ) {
		if ( is_post_publicly_viewable( $id ) ) {
			$items[] = array( Document::plain( get_the_title( $id ) ), (string) get_permalink( $id ) );
		}
	}
	if ( 'post' === $post->post_type ) {
		$terms = get_the_terms( $post, 'category' );
		if ( is_array( $terms ) && $terms ) {
			$items = array_merge( $items, term_items( $terms[0] ) );
		}
	}
	return $items;
}

/**
 * Archive item for a post type, when it has an archive.
 *
 * @param string $post_type Post type name.
 * @return array<int, array{string, string}> One label and address pair, or none.
 */
function archive_item( string $post_type ): array {
	$url = 'post' === $post_type ? false : get_post_type_archive_link( $post_type );
	return $url ? array( array( Document::plain( get_post_type_object( $post_type )->labels->name ), $url ) ) : array();
}

/**
 * A term preceded by its ancestors.
 *
 * @param \WP_Term $term Term.
 * @return array<int, array{string, string}> Label and address pairs.
 */
function term_items( \WP_Term $term ): array {
	$items = array();
	foreach ( array_merge( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ), array( $term->term_id ) ) as $id ) {
		$item = get_term( $id, $term->taxonomy );
		if ( $item instanceof \WP_Term ) {
			$link    = get_term_link( $item );
			$items[] = array( Document::plain( $item->name ), is_string( $link ) ? $link : '' );
		}
	}
	return $items;
}

/**
 * Renders the breadcrumbs block.
 *
 * @param array<string, mixed> $attributes Block attributes.
 * @param \WP_Block            $block      Block instance.
 * @return string Escaped HTML, empty on the home page.
 */
function render_breadcrumbs( array $attributes, \WP_Block $block ): string {
	// In the editor there is no page being shown, so use the content being edited.
	$post = wp_is_serving_rest_request() ? get_post( $block->context['postId'] ?? null ) : null;
	if ( ! $post && wp_is_serving_rest_request() ) {
		return '';
	}
	$trail = breadcrumb_trail( $post );
	if ( ! $attributes['showHome'] ) {
		array_shift( $trail );
	} elseif ( '' !== trim( $attributes['homeLabel'] ) ) {
		$trail[0]['label'] = $attributes['homeLabel'];
	}
	if ( ! $attributes['showCurrent'] ) {
		array_pop( $trail );
	}
	$trail = array_values( $trail );
	if ( ! $trail || ( ! $post && is_front_page() && ! is_paged() ) ) {
		return '';
	}
	$separator = '<span class="lfst-breadcrumbs__separator" aria-hidden="true">' . esc_html( $attributes['separator'] ) . '</span>';
	$html      = '';
	foreach ( $trail as $i => $item ) {
		$label = esc_html( $item['label'] );
		if ( $item['current'] ) {
			$label = '<span aria-current="page">' . $label . '</span>';
		} elseif ( '' !== $item['url'] ) {
			$label = '<a href="' . esc_url( $item['url'] ) . '">' . $label . '</a>';
		}
		$html .= '<li>' . ( $i ? $separator : '' ) . $label . '</li>';
	}
	return sprintf(
		'<nav %s><ol>%s</ol></nav>',
		get_block_wrapper_attributes( array( 'aria-label' => __( 'Breadcrumbs', 'liteforge-site-tools' ) ) ),
		$html
	);
}
