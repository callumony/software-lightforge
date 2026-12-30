<?php
/**
 * Prints metadata in the page head without duplicating tags from other sources.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Captures wp_head once, so a tag that another plugin or theme already printed is either kept or replaced.
 */
final class Head {

	/**
	 * Registered outputs.
	 *
	 * @var array<string, array{callback: callable, replace: bool}>
	 */
	private static array $outputs = array();

	/**
	 * Output buffer level before capturing started.
	 *
	 * @var int
	 */
	private static int $level = 0;

	/**
	 * Registers an output for the current request.
	 *
	 * @param string   $output   Output identifier from Providers::OUTPUTS.
	 * @param callable $callback Returns the escaped HTML to print.
	 * @param bool     $replace  True to remove the same tags printed by other code. False to print only when there are none.
	 * @return void
	 */
	public static function add( string $output, callable $callback, bool $replace ): void {
		if ( ! self::$outputs ) {
			add_action( 'wp_head', array( self::class, 'start' ), PHP_INT_MIN );
			add_action( 'wp_head', array( self::class, 'finish' ), PHP_INT_MAX );
		}
		self::$outputs[ $output ] = array(
			'callback' => $callback,
			'replace'  => $replace,
		);
	}

	/**
	 * Starts capturing the head.
	 *
	 * @return void
	 */
	public static function start(): void {
		self::$level = ob_get_level();
		ob_start();
	}

	/**
	 * Prints the registered tags followed by the captured head.
	 *
	 * Tags go first because some link preview crawlers read only the beginning of a page.
	 *
	 * @return void
	 */
	public static function finish(): void {
		$head = '';
		while ( ob_get_level() > self::$level ) {
			$head = ob_get_clean() . $head;
		}
		$found = array();
		$clean = preg_replace_callback(
			'~<!--.*?-->|<(script|style|noscript)\b.*?</\1\s*>|<title\b[^>]*>.*?</title\s*>|<(?:meta|link)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is',
			static function ( array $tag ) use ( &$found ): string {
				$output = self::identify( $tag[0] );
				if ( ! isset( self::$outputs[ $output ] ) ) {
					return $tag[0];
				}
				$found[ $output ] = true;
				return self::$outputs[ $output ]['replace'] ? '' : $tag[0];
			},
			$head
		);
		foreach ( self::$outputs as $output => $entry ) {
			if ( $entry['replace'] || ! isset( $found[ $output ] ) ) {
				echo call_user_func( $entry['callback'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Callbacks return escaped HTML.
			}
		}
		echo $clean ?? $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output already printed by wp_head callbacks.
	}

	/**
	 * Finds which output a head element belongs to.
	 *
	 * @param string $html One element.
	 * @return string Output identifier, or an empty string.
	 */
	private static function identify( string $html ): string {
		if ( 0 === stripos( $html, '<title' ) ) {
			return 'title';
		}
		if ( 0 !== stripos( $html, '<meta' ) && 0 !== stripos( $html, '<link' ) ) {
			return '';
		}
		$tag = new \WP_HTML_Tag_Processor( $html );
		$tag->next_tag();
		if ( 'LINK' === $tag->get_tag() ) {
			return in_array( 'canonical', preg_split( '/\s+/', strtolower( (string) $tag->get_attribute( 'rel' ) ) ), true ) ? 'canonical' : '';
		}
		$name = strtolower( (string) ( $tag->get_attribute( 'property' ) ?? $tag->get_attribute( 'name' ) ) );
		if ( 'description' === $name || 'robots' === $name ) {
			return $name;
		}
		if ( str_starts_with( $name, 'twitter:' ) ) {
			return 'x_card';
		}
		return preg_match( '/^(og|article|profile|fb):/', $name ) ? 'open_graph' : '';
	}
}
