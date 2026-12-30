<?php
/**
 * Output of saved shortcodes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Shortcodes;

defined( 'ABSPATH' ) || exit;

/**
 * Fills the placeholders of a saved shortcode. Values come from whoever places the shortcode, so each is escaped for the spot it lands in.
 */
final class Renderer {

	/** Attributes that hold an address. */
	private const LINKS = array( 'href', 'src', 'action', 'formaction', 'poster', 'cite', 'data', 'xlink:href' );

	/**
	 * Identifiers of the shortcodes being shown, to stop one that contains itself.
	 *
	 * @var array<int, true>
	 */
	private static array $open = array();

	/**
	 * Renders one shortcode.
	 *
	 * @param int                   $id      Saved shortcode.
	 * @param array<string, string> $values  Values by placeholder name.
	 * @param string                $content Content between the opening and closing tag.
	 * @return string HTML.
	 */
	public static function render( int $id, array $values, string $content ): string {
		$post = get_post( $id );
		if ( ! $post || 'publish' !== $post->post_status || isset( self::$open[ $id ] ) ) {
			return '';
		}
		self::$open[ $id ] = true;
		$html              = do_shortcode( shortcode_unautop( do_blocks( $post->post_content ) ) );
		$html              = self::fill( $html, array_merge( self::site_values(), $values ) );
		if ( str_contains( $html, '{{content}}' ) ) {
			$html = str_replace( '{{content}}', do_shortcode( $content ), $html );
		}
		unset( self::$open[ $id ] );
		return trim( wp_filter_content_tags( $html, 'lfst_shortcode' ) );
	}

	/**
	 * Values every shortcode can use.
	 *
	 * @return array<string, string>
	 */
	public static function site_values(): array {
		$post = get_post();
		$user = wp_get_current_user();
		return array(
			'site_name'    => get_bloginfo( 'name' ),
			'site_tagline' => get_bloginfo( 'description' ),
			'site_url'     => home_url( '/' ),
			'year'         => wp_date( 'Y' ),
			'date'         => wp_date( get_option( 'date_format' ) ),
			'page_title'   => $post ? wp_strip_all_tags( get_the_title( $post ) ) : '',
			'page_url'     => $post ? (string) get_permalink( $post ) : '',
			'page_author'  => $post ? (string) get_the_author_meta( 'display_name', (int) $post->post_author ) : '',
			'page_updated' => $post ? (string) get_the_modified_date( '', $post ) : '',
			'visitor_name' => $user->exists() ? $user->display_name : '',
		);
	}

	/**
	 * Replaces the placeholders.
	 *
	 * @param string                $html   HTML with {{name}} in text, or #param-name in links.
	 * @param array<string, string> $values Values by name.
	 * @return string
	 */
	private static function fill( string $html, array $values ): string {
		$put  = static fn( string $text ): string => (string) preg_replace_callback( '/\{\{([a-z][a-z0-9_]*)\}\}/', static fn( array $m ): string => 'content' === $m[1] ? $m[0] : ( $values[ $m[1] ] ?? '' ), $text );
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				$value = $tags->get_attribute( $name );
				if ( ! is_string( $value ) || ( ! str_contains( $value, '{{' ) && ! str_contains( $value, '#param-' ) ) ) {
					continue;
				}
				if ( str_starts_with( $name, 'on' ) || 'srcdoc' === $name || 'srcset' === $name ) {
					$tags->remove_attribute( $name );
				} elseif ( in_array( $name, self::LINKS, true ) ) {
					$whole = preg_match( '/#param-([a-z][a-z0-9_]*)$/D', $value, $m ) ? ( $values[ $m[1] ] ?? '' ) : str_replace( '{{content}}', '', $put( $value ) );
					$tags->set_attribute( $name, sanitize_url( $whole ) );
				} elseif ( 'style' === $name ) {
					$tags->set_attribute( $name, safecss_filter_attr( str_replace( '{{content}}', '', $put( $value ) ) ) );
				} else {
					$tags->set_attribute( $name, str_replace( '{{content}}', '', $put( $value ) ) );
				}
			}
		}
		// Inside a script or style no escaping is safe, so placeholders there stay empty.
		$parts = preg_split( '#(<(script|style)\b.*?</\2\s*>)#is', $tags->get_updated_html(), -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		$count = count( $parts );
		for ( $i = 0; $i < $count; $i += 3 ) {
			$out .= preg_replace_callback( '/\{\{([a-z][a-z0-9_]*)\}\}/', static fn( array $m ): string => 'content' === $m[1] ? $m[0] : nl2br( esc_html( $values[ $m[1] ] ?? '' ), false ), $parts[ $i ] );
			$out .= isset( $parts[ $i + 1 ] ) ? preg_replace( '/\{\{[a-z][a-z0-9_]*\}\}/', '', $parts[ $i + 1 ] ) : '';
		}
		return $out;
	}
}
