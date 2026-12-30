<?php
/**
 * Colour contrast.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Works out text and background colours of blocks from their settings and the theme's styles. A colour that depends on
 * an image, a gradient or a custom style is unknown, and nothing is reported about it.
 */
final class Colors {

	/** Blocks that hold text of their own. */
	private const TEXT_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/button', 'core/verse', 'core/preformatted', 'core/pullquote', 'core/table', 'core/details', 'core/post-title', 'kadence/advancedheading' );

	/**
	 * Theme colours by slug.
	 *
	 * @var array<string, string>
	 */
	private array $palette = array();

	/**
	 * Global styles.
	 *
	 * @var array<string, mixed>
	 */
	private array $styles;

	/**
	 * Blocks with too little contrast.
	 *
	 * @var array<int, array{text: string, ratio: float, needed: float, block: int[]}>
	 */
	private array $problems = array();

	/**
	 * Number of blocks whose contrast was calculated.
	 *
	 * @var int
	 */
	private int $measured = 0;

	/**
	 * Reads the theme.
	 */
	public function __construct() {
		$sources = wp_get_global_settings( array( 'color', 'palette' ) );
		foreach ( array( 'default', 'theme', 'custom' ) as $origin ) {
			foreach ( is_array( $sources[ $origin ] ?? null ) ? $sources[ $origin ] : array() as $color ) {
				$this->palette[ (string) $color['slug'] ] = (string) $color['color'];
			}
		}
		$this->styles = (array) wp_get_global_styles();
	}

	/**
	 * Measures blocks.
	 *
	 * @param array[] $blocks Result of parse_blocks().
	 * @return array{measured: int, problems: array<int, array{text: string, ratio: float, needed: float, block: int[]}>}
	 */
	public function measure( array $blocks ): array {
		$this->problems = array();
		$this->measured = 0;
		$this->walk(
			$blocks,
			array(),
			array(
				'text'   => $this->rgb( $this->styles['color']['text'] ?? '' ),
				'back'   => $this->rgb( $this->styles['color']['background'] ?? '' ),
				'chosen' => false,
			)
		);
		return array(
			'measured' => $this->measured,
			'problems' => $this->problems,
		);
	}

	/**
	 * Goes through blocks that stand next to each other.
	 *
	 * @param array[]                                                     $blocks Parsed blocks.
	 * @param int[]                                                       $outer Position of the block around them.
	 * @param array{text: float[]|null, back: float[]|null, chosen: bool} $around Colours they inherit. chosen tells whether
	 *                                                                        a block on this page set one of them.
	 * @return void
	 */
	private function walk( array $blocks, array $outer, array $around ): void {
		foreach ( Markup::real_blocks( $blocks ) as $index => $block ) {
			$path   = array( ...$outer, $index );
			$colors = $this->colors( $block, $around );
			if ( $colors['chosen'] && $colors['text'] && $colors['back'] && in_array( $block['blockName'], self::TEXT_BLOCKS, true ) ) {
				$text = Markup::tidy( wp_strip_all_tags( $block['innerHTML'] ) );
				if ( '' !== $text ) {
					$this->compare( $block, $colors, $text, $path );
				}
			}
			$inherited = $colors;
			if ( $colors['own_only'] ) {
				$inherited = $around;
			}
			$this->walk( $block['innerBlocks'] ?? array(), $path, array_intersect_key( $inherited, $around ) );
		}
	}

	/**
	 * Colours of one block.
	 *
	 * @param array $block  Parsed block.
	 * @param array $around Colours it inherits.
	 * @return array{text: float[]|null, back: float[]|null, chosen: bool, own_only: bool}
	 */
	private function colors( array $block, array $around ): array {
		$name  = (string) $block['blockName'];
		$attrs = is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$style = is_array( $attrs['style'] ?? null ) ? $attrs['style'] : array();
		$text  = $around['text'];
		$back  = $around['back'];
		$own   = false;

		$theme_block = $this->styles['blocks'][ $name ]['color'] ?? array();
		$text        = isset( $theme_block['text'] ) ? $this->rgb( $theme_block['text'] ) : $text;
		$back        = isset( $theme_block['background'] ) ? $this->rgb( $theme_block['background'] ) : $back;
		if ( in_array( $name, array( 'core/heading', 'core/post-title', 'kadence/advancedheading' ), true ) && ! isset( $theme_block['text'] ) ) {
			$level    = 'h' . (int) ( $attrs['level'] ?? 2 );
			$elements = $this->styles['elements'] ?? array();
			$theme    = $elements[ $level ]['color']['text'] ?? $elements['heading']['color']['text'] ?? '';
			$text     = '' !== $theme ? $this->rgb( $theme ) : $text;
		}
		if ( 'core/button' === $name ) {
			$button = array_replace_recursive( $this->styles['elements']['button']['color'] ?? array(), $this->styles['blocks']['core/button']['color'] ?? array() );
			$text   = $this->rgb( $button['text'] ?? '' );
			$back   = isset( $button['gradient'] ) ? null : $this->rgb( $button['background'] ?? '' );
			if ( str_contains( (string) ( $attrs['className'] ?? '' ), 'is-style-outline' ) ) {
				$text = null;
				$back = null;
			}
		}
		// A custom class can change any colour that the block does not set itself.
		$custom = array_filter( explode( ' ', (string) ( $attrs['className'] ?? '' ) ), static fn( string $part ): bool => '' !== $part && ! preg_match( '/^(?:has-|wp-|align|is-style-default$|is-layout)/', $part ) );
		if ( $custom ) {
			$text = null;
			$back = null;
		}
		$set_text = $style['color']['text'] ?? $attrs['textColor'] ?? null;
		if ( is_string( $set_text ) && str_starts_with( $name, 'core/' ) ) {
			$text = isset( $style['color']['text'] ) ? $this->rgb( $set_text ) : $this->rgb( $this->palette[ $set_text ] ?? '' );
			$own  = true;
		}
		$set_back = $style['color']['background'] ?? $attrs['backgroundColor'] ?? null;
		if ( is_string( $set_back ) && str_starts_with( $name, 'core/' ) ) {
			$back = self::blend( isset( $style['color']['background'] ) ? $this->rgb( $set_back ) : $this->rgb( $this->palette[ $set_back ] ?? '' ), $around['back'] );
			$own  = true;
		}
		if ( ! empty( $attrs['gradient'] ) || ! empty( $style['color']['gradient'] ) || ! empty( $style['background'] ) ) {
			$back = null;
		}
		if ( 'core/cover' === $name ) {
			$solid = empty( $attrs['url'] ) && empty( $attrs['useFeaturedImage'] ) && 100 === (int) ( $attrs['dimRatio'] ?? 100 ) && empty( $attrs['gradient'] ) && empty( $attrs['customGradient'] );
			$color = $attrs['customOverlayColor'] ?? $this->palette[ $attrs['overlayColor'] ?? '' ] ?? '';
			$back  = $solid ? $this->rgb( (string) $color ) : null;
			$own   = true;
			// The cover block picks light or dark text itself.
			$text = is_string( $set_text ) ? $text : null;
		}
		if ( ! str_starts_with( $name, 'core/' ) ) {
			foreach ( $attrs as $key => $value ) {
				if ( ! $value || str_contains( strtolower( $key ), 'hover' ) ) {
					continue;
				}
				if ( preg_match( '/^(?:background|backgroundColor|bgColor)$/', $key ) && is_string( $value ) ) {
					$back = $this->rgb( $value );
					$own  = true;
				} elseif ( preg_match( '/^(?:color|textColor)$/', $key ) && is_string( $value ) ) {
					$text = $this->rgb( $value );
					$own  = true;
				} elseif ( preg_match( '/background|bgImg|overlay|gradient|opacity/i', $key ) ) {
					$back = null;
				}
			}
		}
		return array(
			'text'     => $text,
			'back'     => $back,
			'chosen'   => $around['chosen'] || $own,
			'own_only' => 'core/button' === $name,
		);
	}

	/**
	 * Compares the colours of a block and notes a problem.
	 *
	 * @param array  $block  Parsed block.
	 * @param array  $colors Colours.
	 * @param string $text   Text of the block.
	 * @param int[]  $path   Position.
	 * @return void
	 */
	private function compare( array $block, array $colors, string $text, array $path ): void {
		++$this->measured;
		$ratio  = self::ratio( (array) self::blend( $colors['text'], $colors['back'] ), $colors['back'] );
		$needed = self::is_large( $block ) ? 3.0 : 4.5;
		// Rounded down, so a value just below the limit is not shown as the limit.
		$ratio = floor( $ratio * 100 ) / 100;
		if ( $ratio < $needed ) {
			$this->problems[] = array(
				'text'   => $text,
				'ratio'  => $ratio,
				'needed' => $needed,
				'block'  => $path,
			);
		}
	}

	/**
	 * Whether text counts as large, for which less contrast is enough.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_large( array $block ): bool {
		$size = (string) ( $block['attrs']['style']['typography']['fontSize'] ?? '' );
		if ( preg_match( '/^([\d.]+)(px|rem|em)$/', $size, $m ) ) {
			return (float) $m[1] * ( 'px' === $m[2] ? 1 : 16 ) >= 24;
		}
		return 'core/heading' === $block['blockName'] && (int) ( $block['attrs']['level'] ?? 2 ) <= 2 && empty( $block['attrs']['fontSize'] );
	}

	/**
	 * Reads a CSS colour.
	 *
	 * @param mixed $value Colour, or a reference to a theme colour.
	 * @return float[]|null Red, green and blue from 0 to 255 and opacity from 0 to 1, or null when unknown.
	 */
	private function rgb( $value ): ?array {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( preg_match( '/^var\(--wp--preset--color--([a-z0-9-]+)\)$|^var:preset\|color\|([a-z0-9-]+)$/', $value, $m ) ) {
			$value = strtolower( trim( $this->palette[ $m[2] ?? $m[1] ] ?? '' ) );
		}
		if ( preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m ) ) {
			$hex = strlen( $m[1] ) < 6 ? (string) preg_replace( '/./', '$0$0', $m[1] ) : $m[1];
			$hex = str_pad( $hex, 8, 'f' );
			return array( (float) hexdec( substr( $hex, 0, 2 ) ), (float) hexdec( substr( $hex, 2, 2 ) ), (float) hexdec( substr( $hex, 4, 2 ) ), hexdec( substr( $hex, 6, 2 ) ) / 255 );
		}
		if ( preg_match( '/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:\s*[,\/]\s*([\d.]+)(%?))?\s*\)$/', $value, $m ) ) {
			$alpha = isset( $m[4] ) ? (float) $m[4] / ( '%' === $m[5] ? 100 : 1 ) : 1.0;
			return array( min( 255.0, (float) $m[1] ), min( 255.0, (float) $m[2] ), min( 255.0, (float) $m[3] ), min( 1.0, $alpha ) );
		}
		return null;
	}

	/**
	 * Puts a see-through colour on a background.
	 *
	 * @param float[]|null $top    Colour.
	 * @param float[]|null $bottom Background.
	 * @return float[]|null Null when the result cannot be known.
	 */
	private static function blend( ?array $top, ?array $bottom ): ?array {
		if ( ! $top || $top[3] >= 1 ) {
			return $top;
		}
		if ( ! $bottom ) {
			return null;
		}
		$mixed = array_map( static fn( int $i ): float => $top[ $i ] * $top[3] + $bottom[ $i ] * ( 1 - $top[3] ), array( 0, 1, 2 ) );
		return array( ...$mixed, 1.0 );
	}

	/**
	 * Contrast ratio as defined by WCAG.
	 *
	 * @param float[] $a First colour.
	 * @param float[] $b Second colour.
	 * @return float From 1 to 21.
	 */
	public static function ratio( array $a, array $b ): float {
		$light = static function ( array $color ): float {
			$parts = array_map(
				static function ( float $value ): float {
					$value /= 255;
					return $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
				},
				array_slice( $color, 0, 3 )
			);
			return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
		};
		$x     = $light( $a );
		$y     = $light( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}
}
