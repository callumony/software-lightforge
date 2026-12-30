<?php
/**
 * Pairs of text and background colours.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Finds which text colours stand on which background colours, in the styles of the site and in its pages. The screen
 * calculates the contrast, because only a browser can work out every form of CSS colour.
 */
final class Pairs {

	/** Number of recently changed pages and posts to read. */
	private const PAGES = 200;

	/** Blocks that hold text of their own. */
	private const TEXT_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/button', 'core/verse', 'core/preformatted', 'core/pullquote', 'core/table', 'core/details', 'core/site-title', 'core/post-title', 'core/navigation' );

	/**
	 * Pairs found, keyed by their two colours.
	 *
	 * @var array<string, array{text: string, background: string, large: bool, places: string[], count: int}>
	 */
	private array $pairs = array();

	/**
	 * Merged global styles.
	 *
	 * @var array<string, mixed>
	 */
	private array $styles;

	/**
	 * Reads the styles in use.
	 */
	public function __construct() {
		$this->styles = Styles::merged( 'styles' );
	}

	/**
	 * Colours and fonts of the main parts of a page, for the preview.
	 *
	 * @return array<string, string> CSS values. Empty when the theme sets none.
	 */
	public function basics(): array {
		$text = $this->value( array( 'color', 'text' ) );
		$back = $this->value( array( 'color', 'background' ) );
		return array(
			// A page without colours of its own is black on white in every browser.
			'text'             => '' !== $text ? $text : '#000000',
			'background'       => '' !== $back ? $back : '#ffffff',
			'heading'          => $this->value( array( 'elements', 'heading', 'color', 'text' ) ),
			'link'             => $this->value( array( 'elements', 'link', 'color', 'text' ) ),
			'buttonText'       => $this->button( 'text' ),
			'buttonBackground' => $this->button( 'background' ),
			'font'             => $this->value( array( 'typography', 'fontFamily' ) ),
			'headingFont'      => $this->value( array( 'elements', 'heading', 'typography', 'fontFamily' ) ),
		);
	}

	/**
	 * Colour of buttons.
	 *
	 * @param string $part text or background.
	 * @return string
	 */
	private function button( string $part ): string {
		$block = $this->value( array( 'blocks', 'core/button', 'color', $part ) );
		return '' !== $block ? $block : $this->value( array( 'elements', 'button', 'color', $part ) );
	}

	/**
	 * Reads one style as CSS.
	 *
	 * @param string[] $path Path below styles.
	 * @return string
	 */
	private function value( array $path ): string {
		return Styles::css( _wp_array_get( $this->styles, $path, '' ), $this->styles );
	}

	/**
	 * Finds all pairs.
	 *
	 * @return array<int, array{text: string, background: string, large: bool, places: string[], count: int}>
	 */
	public function find(): array {
		$this->pairs = array();
		$basics      = $this->basics();
		$back        = $basics['background'];
		$this->add( $basics['text'], $back, false, __( 'Text on every page', 'liteforge-site-tools' ) );
		$this->add( $basics['heading'], $back, true, __( 'Headings', 'liteforge-site-tools' ) );
		$this->add( $basics['link'], $back, false, __( 'Links', 'liteforge-site-tools' ) );
		$this->add( $this->value( array( 'elements', 'link', ':hover', 'color', 'text' ) ), $back, false, __( 'Links under the pointer', 'liteforge-site-tools' ) );
		$this->add( $basics['buttonText'], $basics['buttonBackground'], false, __( 'Buttons', 'liteforge-site-tools' ) );
		$hover = array( 'elements', 'button', ':hover', 'color' );
		$over  = array( $this->value( array_merge( $hover, array( 'text' ) ) ), $this->value( array_merge( $hover, array( 'background' ) ) ) );
		if ( array_filter( $over ) ) {
			$this->add( '' !== $over[0] ? $over[0] : $basics['buttonText'], '' !== $over[1] ? $over[1] : $basics['buttonBackground'], false, __( 'Buttons under the pointer', 'liteforge-site-tools' ) );
		}
		foreach ( range( 1, 6 ) as $level ) {
			/* translators: %d: heading level. */
			$this->add( $this->value( array( 'elements', "h{$level}", 'color', 'text' ) ), $back, true, sprintf( __( 'Headings of level %d', 'liteforge-site-tools' ), $level ) );
		}
		foreach ( array_keys( (array) ( $this->styles['blocks'] ?? array() ) ) as $name ) {
			$text  = $this->value( array( 'blocks', $name, 'color', 'text' ) );
			$own   = $this->value( array( 'blocks', $name, 'color', 'background' ) );
			$block = \WP_Block_Type_Registry::get_instance()->get_registered( (string) $name );
			if ( 'core/button' !== $name && $block && ( '' !== $text || '' !== $own ) && 'core/separator' !== $name ) {
				/* translators: %s: name of a block. */
				$this->add( '' !== $text ? $text : $basics['text'], '' !== $own ? $own : $back, false, sprintf( __( 'Block “%s”', 'liteforge-site-tools' ), $block->title ) );
			}
		}
		$start = array(
			'text'    => $basics['text'],
			'back'    => $back,
			'heading' => $basics['heading'],
			'chosen'  => false,
		);
		foreach ( $this->contents() as $title => $content ) {
			$this->walk( parse_blocks( $content ), $start, (string) $title );
		}
		return array_values( $this->pairs );
	}

	/**
	 * Notes a pair.
	 *
	 * @param string $text  Text colour.
	 * @param string $back  Background colour.
	 * @param bool   $large Whether the text is usually large.
	 * @param string $place Where it is used.
	 * @return void
	 */
	private function add( string $text, string $back, bool $large, string $place ): void {
		if ( '' === $text || '' === $back || 'transparent' === $back || str_contains( $back, 'gradient(' ) ) {
			return;
		}
		$key  = "{$text}|{$back}";
		$pair = $this->pairs[ $key ] ?? array(
			'text'       => $text,
			'background' => $back,
			'large'      => true,
			'places'     => array(),
			'count'      => 0,
		);
		$pair['large'] = $pair['large'] && $large;
		if ( ! in_array( $place, $pair['places'], true ) ) {
			++$pair['count'];
			if ( count( $pair['places'] ) < 4 ) {
				$pair['places'][] = $place;
			}
		}
		$this->pairs[ $key ] = $pair;
	}

	/**
	 * Content to look through: templates, template parts and recent pages and posts.
	 *
	 * @return array<string, string> Content keyed by title.
	 */
	private function contents(): array {
		$found = array();
		foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
			foreach ( get_block_templates( array(), $type ) as $template ) {
				/* translators: %s: template name. */
				$found[ sprintf( __( 'Template “%s”', 'liteforge-site-tools' ), $template->title ) ] = (string) $template->content;
			}
		}
		$posts = get_posts(
			array(
				'post_type'   => array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) ),
				'post_status' => 'publish',
				'numberposts' => self::PAGES,
				'orderby'     => 'modified',
			)
		);
		foreach ( $posts as $post ) {
			$title           = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
			$title           = '' !== $title ? $title : "#{$post->ID}";
			$found[ $title ] = ( $found[ $title ] ?? '' ) . $post->post_content;
		}
		return $found;
	}

	/**
	 * Goes through blocks and notes the colours that a person chose for them.
	 *
	 * @param array[]                                                          $blocks Parsed blocks.
	 * @param array{text: string, back: string, heading: string, chosen: bool} $around Colours they inherit. chosen tells
	 *                                                                                 whether a block set one of them.
	 * @param string                                                           $place  Title of the page.
	 * @return void
	 */
	private function walk( array $blocks, array $around, string $place ): void {
		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$attrs  = (array) $block['attrs'];
			$text   = $this->chosen( $attrs, 'textColor', 'text' );
			$back   = $this->chosen( $attrs, 'backgroundColor', 'background' );
			$colors = $around;
			$button = 'core/button' === $name;
			if ( $button ) {
				$colors['text'] = $this->button( 'text' );
				$colors['back'] = $this->button( 'background' );
			}
			if ( '' !== $text ) {
				$colors['text']    = $text;
				$colors['heading'] = '';
			}
			if ( '' !== $back ) {
				$colors['back'] = $back;
			}
			$colors['chosen'] = ( ! $button && $around['chosen'] ) || '' !== $text . $back;
			$outline          = str_contains( (string) ( $attrs['className'] ?? '' ), 'is-style-' );
			// A gradient, a picture or a block style can hide the background colour, so nothing is said about it.
			if ( ! empty( $attrs['gradient'] ) || ! empty( $attrs['style']['color']['gradient'] ) || ! empty( $attrs['style']['background'] ) || 'core/cover' === $name || $outline ) {
				$colors['back'] = '';
			}
			$heading = in_array( $name, array( 'core/heading', 'core/post-title' ), true );
			if ( $colors['chosen'] && in_array( $name, self::TEXT_BLOCKS, true ) ) {
				/* translators: %s: page title. */
				$this->add( $heading && '' !== $colors['heading'] ? $colors['heading'] : $colors['text'], $colors['back'], $heading, sprintf( __( 'In “%s”', 'liteforge-site-tools' ), $place ) );
			}
			$this->walk( (array) $block['innerBlocks'], $button ? $around : $colors, $place );
		}
	}

	/**
	 * Colour chosen in the settings of a block.
	 *
	 * @param array<string, mixed> $attrs  Block attributes.
	 * @param string               $preset Attribute that names a theme colour.
	 * @param string               $style  Key of a colour that is not from the theme.
	 * @return string CSS value, or empty.
	 */
	private function chosen( array $attrs, string $preset, string $style ): string {
		if ( is_string( $attrs[ $preset ] ?? null ) && '' !== $attrs[ $preset ] ) {
			return 'var(--wp--preset--color--' . _wp_to_kebab_case( $attrs[ $preset ] ) . ')';
		}
		return Styles::css( $attrs['style']['color'][ $style ] ?? '', $this->styles );
	}
}
