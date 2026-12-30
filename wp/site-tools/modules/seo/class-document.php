<?php
/**
 * Title, description, canonical address and indexing rules of the current page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Seo;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads page metadata. It adds no hooks, so other modules can use it whether or not the SEO module is enabled.
 * Overrides and templates apply only while the SEO module is enabled. All text is returned as plain text: escape it.
 */
final class Document {

	private const EXCERPT_LENGTH = 160;

	/**
	 * Cached settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $settings = null;

	/**
	 * Settings of the SEO module.
	 *
	 * @param bool $refresh Whether to read them again.
	 * @return array<string, mixed>
	 */
	public static function settings( bool $refresh = false ): array {
		if ( null === self::$settings || $refresh ) {
			self::$settings = Settings::get( Plugin::module( 'seo' ) );
		}
		return self::$settings;
	}

	/**
	 * Identifies the page being shown.
	 *
	 * @return array{key: string, object: \WP_Post|\WP_Term|\WP_User|null} Template key and the object it describes.
	 */
	public static function context(): array {
		$object = get_queried_object();
		$post   = $object instanceof \WP_Post ? $object : null;
		$term   = $object instanceof \WP_Term ? $object : null;
		if ( is_404() ) {
			return self::entry( '404' );
		}
		if ( is_search() ) {
			return self::entry( 'search' );
		}
		if ( is_front_page() ) {
			return self::entry( 'home', $post );
		}
		if ( $post && ( is_singular() || is_home() ) ) {
			return self::entry( 'post_type:' . $post->post_type, $post );
		}
		if ( is_post_type_archive() ) {
			$types = (array) get_query_var( 'post_type' );
			return self::entry( 'archive:' . reset( $types ) );
		}
		if ( $term ) {
			return self::entry( 'taxonomy:' . $term->taxonomy, $term );
		}
		if ( is_author() ) {
			return self::entry( 'author', $object instanceof \WP_User ? $object : null );
		}
		return self::entry( is_date() ? 'date' : '' );
	}

	/**
	 * Builds a context entry.
	 *
	 * @param string                          $key    Template key.
	 * @param \WP_Post|\WP_Term|\WP_User|null $object Described object.
	 * @return array{key: string, object: \WP_Post|\WP_Term|\WP_User|null}
	 */
	private static function entry( string $key, $object = null ): array {
		return array(
			'key'    => $key,
			'object' => $object,
		);
	}

	/**
	 * Reads a per-content override.
	 *
	 * @param \WP_Post|\WP_Term|\WP_User|null $object Described object. Only posts have overrides.
	 * @param string                          $field  Field name without the lfst_seo_ prefix.
	 * @return string Empty when there is none or the SEO module is disabled.
	 */
	public static function override( $object, string $field ): string {
		return $object instanceof \WP_Post && Plugin::is_enabled( 'seo' ) ? (string) get_post_meta( $object->ID, "lfst_seo_{$field}", true ) : '';
	}

	/**
	 * Default templates used where the owner has not entered one.
	 *
	 * @param string $key Template key.
	 * @return array{title: string, description: string}
	 */
	public static function default_template( string $key ): array {
		$title = '%title% %sep% %page% %sep% %sitename%';
		if ( 'home' === $key ) {
			$title = '%sitename% %sep% %tagline% %sep% %page%';
		}
		return array(
			'title'       => $title,
			'description' => in_array( $key, array( 'search', '404', 'date', '' ), true ) ? '' : '%excerpt%',
		);
	}

	/**
	 * Template for a page type.
	 *
	 * @param string $key   Template key, such as post_type:page.
	 * @param string $field title or description.
	 * @return string
	 */
	public static function template( string $key, string $field ): string {
		$saved = self::settings()['templates'][ $key ][ $field ] ?? '';
		return '' !== $saved ? $saved : self::default_template( $key )[ $field ];
	}

	/**
	 * Values of the template variables for a page.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null} $context Page context.
	 * @return array<string, string>
	 */
	public static function variables( array $context ): array {
		$page   = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
		$values = array(
			'title'    => self::content_title( $context ),
			'sitename' => self::plain( get_bloginfo( 'name' ) ),
			'tagline'  => self::plain( get_bloginfo( 'description' ) ),
			'excerpt'  => self::excerpt( $context ),
			/* translators: %s: page number. */
			'page'     => $page > 1 && ! is_404() ? sprintf( __( 'Page %s', 'liteforge-site-tools' ), number_format_i18n( $page ) ) : '',
			'search'   => is_search() ? self::plain( get_search_query( false ) ) : '',
		);
		/**
		 * Filters the values available to title and description templates.
		 *
		 * @param array $values  Plain text values keyed by variable name, without percent signs.
		 * @param array $context Template key and described object.
		 */
		return apply_filters( 'lfst_seo_variables', $values, $context );
	}

	/**
	 * Fills a template. Separators next to empty values are removed.
	 *
	 * @param string                $template Template text.
	 * @param array<string, string> $values   Values keyed by variable name.
	 * @return string Plain text.
	 */
	public static function render( string $template, array $values ): string {
		$parts = array_map(
			static function ( string $part ) use ( $values ): string {
				$text = preg_replace_callback( '/%([a-z_]+)%/', static fn( array $m ) => (string) ( $values[ $m[1] ] ?? $m[0] ), $part );
				return trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
			},
			explode( '%sep%', $template )
		);
		return implode( ' ' . self::settings()['separator'] . ' ', array_filter( $parts, static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Title of the content itself, without the site name.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null} $context Page context.
	 * @return string
	 */
	public static function content_title( array $context ): string {
		$object = $context['object'];
		if ( $object instanceof \WP_Post ) {
			return self::plain( $object->post_title );
		}
		if ( $object instanceof \WP_Term ) {
			return self::plain( $object->name );
		}
		if ( $object instanceof \WP_User ) {
			return self::plain( $object->display_name );
		}
		if ( str_starts_with( $context['key'], 'archive:' ) ) {
			return self::plain( (string) post_type_archive_title( '', false ) );
		}
		switch ( $context['key'] ) {
			case 'home':
				return self::plain( get_bloginfo( 'name' ) );
			case '404':
				return __( 'Page not found', 'liteforge-site-tools' );
			case 'search':
				/* translators: %s: search words. */
				return sprintf( __( 'Search results for “%s”', 'liteforge-site-tools' ), self::plain( get_search_query( false ) ) );
			case 'date':
				return self::plain( is_day() ? get_the_date() : ( is_month() ? get_the_date( 'F Y' ) : get_the_date( 'Y' ) ) );
		}
		return '';
	}

	/**
	 * Page title: the override, or the filled template.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null}|null $context Page context. Defaults to the current page.
	 * @return string
	 */
	public static function title( ?array $context = null ): string {
		$context ??= self::context();
		$override  = self::override( $context['object'], 'title' );
		return '' !== $override ? $override : self::render( self::template( $context['key'], 'title' ), self::variables( $context ) );
	}

	/**
	 * Page description: the override, or the filled template.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null}|null $context Page context. Defaults to the current page.
	 * @return string
	 */
	public static function description( ?array $context = null ): string {
		$context ??= self::context();
		if ( ! Plugin::is_enabled( 'seo' ) ) {
			return self::excerpt( $context );
		}
		$override = self::override( $context['object'], 'description' );
		return '' !== $override ? $override : self::render( self::template( $context['key'], 'description' ), self::variables( $context ) );
	}

	/**
	 * Short summary of the content. Content behind a password is never used.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null} $context Page context.
	 * @return string
	 */
	public static function excerpt( array $context ): string {
		$object = $context['object'];
		$text   = '';
		if ( $object instanceof \WP_Post && '' === $object->post_password ) {
			if ( '' !== trim( $object->post_excerpt ) ) {
				return self::plain( $object->post_excerpt );
			}
			// Paragraphs make a better summary than headings and buttons. Fall back to all text when there are none.
			$content = strip_shortcodes( $object->post_content );
			$text    = preg_match_all( '~<p\b[^>]*>.*?</p>~is', $content, $m ) ? self::plain( implode( ' ', $m[0] ) ) : '';
			$text    = '' !== $text ? $text : self::plain( str_replace( '<', ' <', $content ) );
		} elseif ( $object instanceof \WP_Term ) {
			$text = self::plain( $object->description );
		} elseif ( $object instanceof \WP_User ) {
			$text = self::plain( (string) get_the_author_meta( 'description', $object->ID ) );
		} elseif ( str_starts_with( $context['key'], 'archive:' ) ) {
			$text = self::plain( (string) get_post_type_object( substr( $context['key'], 8 ) )?->description );
		}
		if ( '' === $text && 'home' === $context['key'] ) {
			$text = self::plain( get_bloginfo( 'description' ) );
		}
		if ( mb_strlen( $text ) <= self::EXCERPT_LENGTH ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, self::EXCERPT_LENGTH );
		return rtrim( (string) preg_replace( '/\s+\S*$/u', '', $cut ), ' ,;:' ) . '…';
	}

	/**
	 * Canonical address of the current page, including its page number.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null}|null $context Page context. Defaults to the current page.
	 * @return string Empty for error pages, searches and unpublished content.
	 */
	public static function canonical( ?array $context = null ): string {
		$context ??= self::context();
		$object    = $context['object'];
		if ( is_singular() && $object instanceof \WP_Post ) {
			return (string) wp_get_canonical_url( $object );
		}
		if ( $object instanceof \WP_Post ) {
			$override = self::override( $object, 'canonical' );
			if ( '' !== $override ) {
				return $override;
			}
			$url = get_permalink( $object );
		} elseif ( $object instanceof \WP_Term ) {
			$url = get_term_link( $object );
		} elseif ( $object instanceof \WP_User ) {
			$url = get_author_posts_url( $object->ID );
		} elseif ( str_starts_with( $context['key'], 'archive:' ) ) {
			$url = get_post_type_archive_link( substr( $context['key'], 8 ) );
		} elseif ( 'home' === $context['key'] ) {
			$url = home_url( '/' );
		} elseif ( 'date' === $context['key'] ) {
			$year  = (int) get_the_date( 'Y' );
			$month = (int) get_the_date( 'n' );
			$url   = is_day() ? get_day_link( $year, $month, (int) get_the_date( 'j' ) ) : ( is_month() ? get_month_link( $year, $month ) : get_year_link( $year ) );
		} else {
			$url = '';
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$paged = (int) get_query_var( 'paged' );
		if ( $paged < 2 ) {
			return $url;
		}
		global $wp_rewrite;
		return $wp_rewrite->using_permalinks()
			? trailingslashit( $url ) . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $paged, 'paged' )
			: add_query_arg( 'paged', $paged, $url );
	}

	/**
	 * Whether the owner asked search engines not to index a page.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null}|null $context Page context. Defaults to the current page.
	 * @return bool
	 */
	public static function noindex( ?array $context = null ): bool {
		if ( ! Plugin::is_enabled( 'seo' ) ) {
			return false;
		}
		$context ??= self::context();
		$object    = $context['object'];
		$key       = $object instanceof \WP_Post ? 'post_type:' . $object->post_type : $context['key'];
		return '' !== self::override( $object, 'noindex' ) || self::type_noindex( $key );
	}

	/**
	 * Whether a whole page type is set to noindex.
	 *
	 * @param string $key Template key.
	 * @return bool
	 */
	public static function type_noindex( string $key ): bool {
		return ! empty( self::settings()['templates'][ $key ]['noindex'] );
	}

	/**
	 * Converts HTML to a single line of plain text.
	 *
	 * @param string $html HTML or text.
	 * @return string
	 */
	public static function plain( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', wp_check_invalid_utf8( $text ) ) );
	}

	/**
	 * Cleans one line of text. Unlike sanitize_text_field(), it keeps percent signs, which templates need.
	 *
	 * @param string $text Submitted text.
	 * @return string
	 */
	public static function sanitize_text( string $text ): string {
		$text = wp_strip_all_tags( wp_pre_kses_less_than( wp_check_invalid_utf8( $text ) ), true );
		$text = str_replace( '&lt;', '<', $text );
		return trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', $text ) );
	}
}
