<?php
/**
 * Finds hidden frames and scripts in markup.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Reads markup as text. Nothing is rendered or run.
 */
final class Markup {

	// Tag Manager's own fallback is a hidden frame.
	private const KNOWN_FRAMES = array( 'www.googletagmanager.com' );

	private const DATA_TYPES = '~\btype\s*=\s*["\']?\s*(application/(ld\+)?json|importmap|speculationrules|text/(plain|template|html|x-[\w-]+))~i';

	/**
	 * Host names of this site.
	 *
	 * @return string[]
	 */
	private static function own_hosts(): array {
		return array_filter( array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ), wp_parse_url( content_url(), PHP_URL_HOST ) ) );
	}

	/**
	 * Host of the src attribute when it points to another site.
	 *
	 * @param string $tag Opening tag.
	 * @return string Empty for no address or an address on this site.
	 */
	private static function other_host( string $tag ): string {
		if ( ! preg_match( '~\bsrc\s*=\s*\\\\?["\']?\s*(?:https?:)?//([a-z0-9.-]+)~i', $tag, $m ) ) {
			return '';
		}
		$host = strtolower( $m[1] );
		return in_array( $host, self::own_hosts(), true ) ? '' : $host;
	}

	/**
	 * Frames from other sites that visitors cannot see.
	 *
	 * @param string $html Markup or source code.
	 * @return array<int, array{host: string, offset: int}>
	 */
	public static function hidden_frames( string $html ): array {
		if ( false === stripos( $html, '<iframe' ) || ! preg_match_all( '~<iframe\b[^>]{0,2000}~i', $html, $tags, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$found = array();
		foreach ( $tags[0] as list( $tag, $offset ) ) {
			$host   = self::other_host( $tag );
			$hidden = preg_match( '~\b(?:width|height)\s*=\s*\\\\?["\']?\s*[01](?:px)?\s*(?:\\\\?["\'\s/]|$)|display\s*:\s*none|visibility\s*:\s*hidden|(?:left|top)\s*:\s*-\d{3,}|(?:width|height)\s*:\s*[01](?:px)?\s*[;"\']~i', $tag );
			if ( '' !== $host && $hidden && ! in_array( $host, self::KNOWN_FRAMES, true ) ) {
				$found[] = array(
					'host'   => $host,
					'offset' => $offset,
				);
			}
		}
		return $found;
	}

	/**
	 * Scripts in stored content, one entry per kind and host.
	 *
	 * @param string $html Post content or an option value.
	 * @return array<string, array{code: string, host: string}>
	 */
	public static function scripts( string $html ): array {
		$found = array();
		if ( false === stripos( $html, '<script' ) || ! preg_match_all( '~<script\b([^>]{0,2000})>~i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $found;
		}
		foreach ( $tags as $tag ) {
			$attributes = $tag[1][0];
			if ( preg_match( self::DATA_TYPES, $attributes ) ) {
				continue;
			}
			$rest = substr( $html, $tag[0][1] + strlen( $tag[0][0] ), 50000 );
			$body = preg_split( '~<\\\\?/script~i', $rest, 2 )[0] ?? '';
			$host = self::other_host( $attributes );
			$code = '';
			if ( Code::script_hides( $body ) ) {
				$code = 'content_script_hidden';
			} elseif ( '' !== $host ) {
				$code = 'content_script_external';
			} elseif ( '' !== trim( $body ) ) {
				$code = 'content_script_inline';
			}
			if ( '' !== $code ) {
				$found[ $code . $host ] = array(
					'code' => $code,
					'host' => $host,
				);
			}
		}
		return $found;
	}
}
