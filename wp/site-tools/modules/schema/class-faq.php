<?php
/**
 * Questions and answers found in content.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reads accordion blocks without rendering them, so forms and scripts inside them do not run twice.
 */
final class Faq {

	/** Tags that Google and Kadence accept in answers. */
	private const ANSWER_TAGS = array(
		'h2'     => array(),
		'h3'     => array(),
		'h4'     => array(),
		'h5'     => array(),
		'h6'     => array(),
		'p'      => array(),
		'br'     => array(),
		'ul'     => array(),
		'ol'     => array(),
		'li'     => array(),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'a'      => array( 'href' => true ),
	);

	/**
	 * Content that was parsed last, and its blocks. Several parts of a graph read the same page.
	 *
	 * @var array{0: string, 1: array<int, array<string, mixed>>}
	 */
	private static array $parsed = array( '', array() );

	/**
	 * Splits content into blocks.
	 *
	 * @param string $content Post content.
	 * @return array<int, array<string, mixed>>
	 */
	public static function parse( string $content ): array {
		if ( self::$parsed[0] !== $content ) {
			self::$parsed = array( $content, parse_blocks( $content ) );
		}
		return self::$parsed[1];
	}

	/**
	 * Finds questions and answers in accordion and details blocks, including those in synced patterns.
	 *
	 * @param string $content        Post content.
	 * @param bool   $questions_only Keep only titles that end with a question mark.
	 * @return array<int, array{name: string, answer: string}>
	 */
	public static function find( string $content, bool $questions_only ): array {
		if ( ! preg_match( '/<!-- wp:(kadence\/accordion|accordion|details|block)\b/', $content ) ) {
			return array();
		}
		$items = array();
		self::walk(
			self::parse( $content ),
			static function ( array $block ) use ( &$items, $questions_only ) {
				$item = self::item( $block );
				if ( ! $item || '' === $item['name'] || '' === Context::plain( $item['answer'] ) ) {
					return;
				}
				if ( $questions_only && ! preg_match( '/[?\x{FF1F}\x{061F}\x{037E}]$/u', $item['name'] ) ) {
					return;
				}
				$items[ $item['name'] ] ??= $item;
			}
		);
		return array_values( $items );
	}

	/**
	 * Whether the content has a block with a given name, optionally with an attribute switched on.
	 *
	 * @param string $content   Post content.
	 * @param string $name      Block name.
	 * @param string $attribute Attribute that must be true, or an empty string.
	 * @return bool
	 */
	public static function has_block( string $content, string $name, string $attribute = '' ): bool {
		if ( ! str_contains( $content, '<!-- wp:' . $name ) && ! str_contains( $content, '<!-- wp:block ' ) ) {
			return false;
		}
		$found = false;
		self::walk(
			self::parse( $content ),
			static function ( array $block ) use ( &$found, $name, $attribute ) {
				$found = $found || ( $name === $block['blockName'] && ( '' === $attribute || ! empty( $block['attrs'][ $attribute ] ) ) );
			}
		);
		return $found;
	}

	/**
	 * Visits every block, following synced patterns once each.
	 *
	 * @param array<int, array<string, mixed>> $blocks  Parsed blocks.
	 * @param callable                         $visit   Receives each block.
	 * @param int[]                            $parents Synced patterns being read.
	 * @return void
	 */
	private static function walk( array $blocks, callable $visit, array $parents = array() ): void {
		foreach ( $blocks as $block ) {
			$visit( $block );
			$ref = 'core/block' === $block['blockName'] ? (int) ( $block['attrs']['ref'] ?? 0 ) : 0;
			if ( $ref && ! in_array( $ref, $parents, true ) ) {
				$pattern = get_post( $ref );
				if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status && '' === $pattern->post_password ) {
					self::walk( parse_blocks( $pattern->post_content ), $visit, array_merge( $parents, array( $ref ) ) );
				}
			}
			self::walk( $block['innerBlocks'], $visit, $parents );
		}
	}

	/**
	 * Reads the question and answer from one accordion item.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return array{name: string, answer: string}|null
	 */
	private static function item( array $block ): ?array {
		$html = $block['innerHTML'];
		switch ( $block['blockName'] ) {
			case 'kadence/pane':
				$name   = preg_match( '/<span class="kt-blocks-accordion-title">(.*?)<\/span>\s*(?:<\/span>|<span|<svg|<\/div>|<\/button>)/s', $html, $m ) ? $m[1] : '';
				$answer = $block['innerBlocks'];
				break;
			case 'core/details':
				$name   = preg_match( '/<summary[^>]*>(.*?)<\/summary>/s', $html, $m ) ? $m[1] : '';
				$answer = $block['innerBlocks'];
				break;
			case 'core/accordion-item':
				if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'core/accordion' ) ) {
					return null;
				}
				$name   = '';
				$answer = array();
				foreach ( $block['innerBlocks'] as $inner ) {
					if ( 'core/accordion-heading' === $inner['blockName'] ) {
						$name = preg_match( '/<span class="wp-block-accordion-heading__toggle-title">(.*?)<\/span>\s*(?:<span|<\/button>)/s', $inner['innerHTML'], $m ) ? $m[1] : '';
					} elseif ( 'core/accordion-panel' === $inner['blockName'] ) {
						$answer = $inner['innerBlocks'];
					}
				}
				break;
			default:
				return null;
		}
		return array(
			'name'   => Context::plain( $name ),
			'answer' => self::clean_answer( self::static_html( $answer ) ),
		);
	}

	/**
	 * Keeps the simple formatting allowed in an answer.
	 *
	 * @param string $html Answer markup.
	 * @return string
	 */
	public static function clean_answer( string $html ): string {
		$html = preg_replace( '@<(script|style)\b[^>]*>.*?</\1\s*>@si', '', $html ) ?? '';
		$html = wp_kses( $html, self::ANSWER_TAGS, array( 'http', 'https', 'mailto', 'tel' ) );
		return trim( preg_replace( '/\s+/u', ' ', $html ) ?? '' );
	}

	/**
	 * Saved markup of a list of blocks. Blocks rendered by PHP contribute nothing.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return string
	 */
	public static function static_html( array $blocks ): string {
		$html = '';
		foreach ( $blocks as $block ) {
			$index = 0;
			foreach ( $block['innerContent'] as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : self::static_html( array( $block['innerBlocks'][ $index++ ] ) );
			}
		}
		return $html;
	}

	/**
	 * Plain text of a list of blocks, with spaces between block elements.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return string
	 */
	public static function static_text( array $blocks ): string {
		return Context::plain( preg_replace( '/<(?:\/(?:p|li|h[1-6]|div|td|th|dt|dd|figcaption|blockquote|summary)|br)\b/i', ' $0', strip_shortcodes( self::static_html( $blocks ) ) ) ?? '' );
	}
}
