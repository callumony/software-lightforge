<?php
/**
 * Marks HTML with the number of a record.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Adds marks that do not change the layout or what CSS selectors match. They hold a number and nothing else.
 */
final class Marker {

	public const ATTRIBUTE = 'data-lfst-inspect';

	/**
	 * Comment before a marked part.
	 *
	 * @param int $id Record number.
	 * @return string
	 */
	public static function open( int $id ): string {
		return '<!--lfst:' . $id . '-->';
	}

	/**
	 * Comment after a marked part.
	 *
	 * @param int $id Record number.
	 * @return string
	 */
	public static function close( int $id ): string {
		return '<!--/lfst:' . $id . '-->';
	}

	/**
	 * Puts comments around a part. Empty parts stay empty, because many blocks check for that.
	 *
	 * @param string $html HTML.
	 * @param int    $id   Record number.
	 * @return string
	 */
	public static function wrap( string $html, int $id ): string {
		if ( '' === trim( $html ) || str_starts_with( $html, self::open( $id ) ) ) {
			return $html;
		}
		return self::open( $id ) . $html . self::close( $id );
	}

	/**
	 * Adds the number to the outermost elements. Used where automatic paragraphs would wrap a comment in a paragraph.
	 *
	 * @param string $html HTML.
	 * @param int    $id   Record number.
	 * @return string|null Null when there is no element to mark.
	 */
	public static function tag( string $html, int $id ): ?string {
		if ( ! preg_match( '/^\s*(<!--.*?-->\s*)*<[a-z]/is', $html ) ) {
			return null;
		}
		$count  = 0;
		$marked = \WP_HTML_Processor::create_fragment( $html );
		while ( $marked && $marked->next_tag() ) {
			// Inside html and body.
			if ( 3 === count( (array) $marked->get_breadcrumbs() ) ) {
				self::add( $marked, $id );
				++$count;
			}
		}
		if ( ! $marked || ! $count ) {
			$marked = new \WP_HTML_Tag_Processor( $html );
			if ( ! $marked->next_tag() ) {
				return null;
			}
			self::add( $marked, $id );
		}
		return $marked->get_updated_html();
	}

	/**
	 * Adds the number to the current tag, before the numbers of parts inside it.
	 *
	 * @param \WP_HTML_Tag_Processor $tags Processor at a tag.
	 * @param int                    $id   Record number.
	 * @return void
	 */
	private static function add( \WP_HTML_Tag_Processor $tags, int $id ): void {
		$inner = $tags->get_attribute( self::ATTRIBUTE );
		$tags->set_attribute( self::ATTRIBUTE, is_string( $inner ) && '' !== $inner ? $id . ' ' . $inner : (string) $id );
	}
}
