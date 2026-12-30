<?php
/**
 * Cleaning of model output.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Turns untrusted answers into plain text or text with simple inline formatting.
 */
final class Output {

	/** Formatting that may stay. Links are handled apart, see inline(). */
	private const INLINE = array(
		'strong' => array(),
		'em'     => array(),
		'b'      => array(),
		'i'      => array(),
		's'      => array(),
		'code'   => array(),
		'sub'    => array(),
		'sup'    => array(),
		'br'     => array(),
	);

	/**
	 * Removes what a model puts around an answer: thinking notes of open models and code fences.
	 *
	 * @param string $answer Answer.
	 * @return string
	 */
	public static function text( string $answer ): string {
		$answer = wp_check_invalid_utf8( $answer );
		$answer = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}\x{2060}\x{FEFF}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $answer );
		$answer = (string) preg_replace( '#^\s*<think>.*?</think>#is', '', $answer );
		$answer = (string) preg_replace( '/^\s*```[a-z]*\s*\n(.*?)\n?```\s*$/is', '$1', $answer );
		return trim( $answer );
	}

	/**
	 * One line of text without any HTML.
	 *
	 * @param string $answer Answer or a part of it.
	 * @return string
	 */
	public static function line( string $answer ): string {
		$line = html_entity_decode( wp_strip_all_tags( $answer ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Entities can hide a tag. No angle bracket is left, so the text is safe wherever the editor puts it.
		$line = str_replace( array( '<', '>' ), '', $line );
		$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
		if ( preg_match( '/^(["“„«\'‘])(.+)(["”“»\'’])$/su', $line, $match ) && ! preg_match( '/["“”„«»]/u', $match[2] ) ) {
			$line = $match[2];
		}
		return trim( mb_substr( $line, 0, 1000 ) );
	}

	/**
	 * Reduces HTML from the editor to what is worth sending.
	 *
	 * @param string $html HTML of a text field.
	 * @return string
	 */
	public static function source( string $html ): string {
		return trim( wp_kses( self::without_code( $html ), self::INLINE + array( 'a' => array( 'href' => true ) ), array( 'http', 'https', 'mailto', 'tel' ) ) );
	}

	/**
	 * Text with simple formatting. Links stay only when the original text had the same address, and get their original
	 * attributes back. Text on the page could otherwise make the model add a link of its own.
	 *
	 * @param string $answer   Answer.
	 * @param string $original HTML the person selected.
	 * @return string
	 */
	public static function inline( string $answer, string $original ): string {
		$links = array();
		preg_match_all( '/<a\b[^>]*>/i', wp_kses_post( $original ), $tags );
		foreach ( $tags[0] as $tag ) {
			$links[ self::address( $tag ) ] = $tag;
		}
		unset( $links[''] );
		$html = wp_kses( self::without_code( $answer ), self::INLINE + array( 'a' => array( 'href' => true ) ), array( 'http', 'https', 'mailto', 'tel' ) );
		$html = (string) preg_replace_callback(
			'#<a\b[^>]*>(.*?)</a>#is',
			static function ( array $found ) use ( $links ): string {
				$tag = $links[ self::address( $found[0] ) ] ?? '';
				return '' === $tag ? $found[1] : $tag . $found[1] . '</a>';
			},
			$html
		);
		// What is left is a link without an end or a nested one.
		$allowed = array_values( $links );
		$html    = (string) preg_replace_callback( '/<a\b[^>]*>/i', static fn( array $found ): string => in_array( $found[0], $allowed, true ) ? $found[0] : '', $html );
		$break   = false !== stripos( $original, '<br' ) ? '<br>' : ' ';
		$html    = (string) preg_replace( '/\s*\n\s*/', $break, trim( $html ) );
		return trim( force_balance_tags( $html ) );
	}

	/**
	 * Address of the first link in a piece of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function address( string $html ): string {
		$tags = new \WP_HTML_Tag_Processor( $html );
		$href = $tags->next_tag( 'a' ) ? $tags->get_attribute( 'href' ) : '';
		return is_string( $href ) ? trim( $href ) : '';
	}

	/**
	 * Removes elements whose content is not text for readers.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function without_code( string $html ): string {
		return (string) preg_replace( '#<(script|style|iframe|object|svg|math|template|noscript|textarea|title)\b.*?(</\1\s*>|$)|<!--.*?(-->|$)#is', '', $html );
	}
}
