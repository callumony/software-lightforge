<?php
/**
 * What a list of blocks contains.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Reads saved blocks once and lists their headings, links, images, text and anchors, each with the position of its block.
 * Nothing is rendered, so no block code runs. Synced patterns and, in templates, template parts are followed.
 */
final class Markup {

	/** Deepest nesting of patterns inside patterns. */
	private const DEPTH = 6;

	/**
	 * Headings in reading order.
	 *
	 * @var array<int, array{level: int, text: string, block: int[], after: bool}>
	 */
	public array $headings = array();

	/**
	 * Links in reading order. href is null when the link has no address.
	 *
	 * @var array<int, array{href: string|null, target: string, rel: string, text: string, block: int[], post: int}>
	 */
	public array $links = array();

	/**
	 * Images in reading order. alt is null when the attribute is missing.
	 *
	 * @var array<int, array{src: string, alt: string|null, id: int, decorative: bool, block: int[]}>
	 */
	public array $images = array();

	/**
	 * Visible text by block.
	 *
	 * @var array<int, array{text: string, block: int[]}>
	 */
	public array $texts = array();

	/**
	 * Every anchor, as keys.
	 *
	 * @var array<string, bool>
	 */
	public array $ids = array();

	/**
	 * Every block, with its own HTML.
	 *
	 * @var array<int, array{name: string, attrs: array, html: string, children: int, block: int[], synced: bool}>
	 */
	public array $blocks = array();

	/**
	 * Whether some output is made while the page is shown and cannot be read here.
	 *
	 * @var bool
	 */
	public bool $partial = false;

	/**
	 * Whether the place of the page content was found. Templates only.
	 *
	 * @var bool
	 */
	public bool $has_content = false;

	/**
	 * HTML with position markers.
	 *
	 * @var string
	 */
	private string $html = '';

	/**
	 * Position of the block being read.
	 *
	 * @var int[]
	 */
	private array $path = array();

	/**
	 * Heading that is open while the HTML is read.
	 *
	 * @var array|null
	 */
	private ?array $heading = null;

	/**
	 * Link that is open while the HTML is read.
	 *
	 * @var array|null
	 */
	private ?array $link = null;

	/**
	 * Word that starts a position marker. Random, so content cannot contain one.
	 *
	 * @var string
	 */
	private string $marker;

	/**
	 * Patterns and parts being read now, to stop one from containing itself.
	 *
	 * @var array<string, bool>
	 */
	private array $open = array();

	/**
	 * Reads blocks.
	 *
	 * @param array[] $blocks Result of parse_blocks().
	 * @param string  $title  Title of the content, for blocks that print it.
	 */
	public function __construct( array $blocks, private string $title = '' ) {
		$this->marker = 'lfst' . wp_generate_password( 12, false );
		$this->add_list( $blocks, array(), false );
		$this->scan();
		$this->html = '';
	}

	/**
	 * All visible text.
	 *
	 * @return string
	 */
	public function text(): string {
		return trim( implode( "\n", array_column( $this->texts, 'text' ) ) );
	}

	/**
	 * Removes the empty entries that the parser adds for line breaks between blocks. The editor does not count them.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	public static function real_blocks( array $blocks ): array {
		return array_values( array_filter( $blocks, static fn( array $block ): bool => null !== $block['blockName'] || '' !== trim( $block['innerHTML'] ) ) );
	}

	/**
	 * Adds blocks that stand next to each other.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param int[]   $around Position of the block around them.
	 * @param bool    $synced Whether they belong to a pattern or part, whose position is used for all of them.
	 * @return void
	 */
	private function add_list( array $blocks, array $around, bool $synced ): void {
		foreach ( self::real_blocks( $blocks ) as $index => $block ) {
			$this->add( $block, $synced ? $around : array( ...$around, $index ), $synced );
		}
	}

	/**
	 * Adds one block and everything in it.
	 *
	 * @param array $block  Parsed block.
	 * @param int[] $path   Position.
	 * @param bool  $synced Whether it belongs to a pattern or part.
	 * @return void
	 */
	private function add( array $block, array $path, bool $synced ): void {
		$name  = $block['blockName'] ?? 'core/freeform';
		$attrs = is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$inner = $block['innerBlocks'] ?? array();

		$this->blocks[] = array(
			'name'     => $name,
			'attrs'    => $attrs,
			'html'     => $block['innerHTML'],
			'children' => count( $inner ),
			'block'    => $path,
			'synced'   => $synced,
		);
		if ( is_string( $attrs['anchor'] ?? null ) ) {
			$this->ids[ $attrs['anchor'] ] = true;
		}
		$this->mark( $path, ! empty( $attrs['isDecorative'] ) );

		$level = static fn( int $usual ): int => (int) ( $attrs['level'] ?? $usual );
		switch ( $name ) {
			case 'core/post-content':
				$this->has_content = true;
				$this->html       .= "<!--{$this->marker} content-->";
				return;
			case 'core/post-title':
				$this->add_heading( $level( 2 ), $this->title );
				return;
			case 'core/site-title':
				$this->add_heading( $level( 1 ), (string) get_bloginfo( 'name' ) );
				return;
			case 'core/block':
				$pattern = get_post( absint( $attrs['ref'] ?? 0 ) );
				if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status ) {
					$this->add_nested( "block:{$pattern->ID}", $pattern->post_content, $path );
				}
				return;
			case 'core/template-part':
				$slug = (string) ( $attrs['slug'] ?? '' );
				$part = '' === $slug ? null : get_block_template( ( $attrs['theme'] ?? get_stylesheet() ) . '//' . $slug, 'wp_template_part' );
				if ( $part ) {
					$this->add_nested( "part:{$slug}", (string) $part->content, $path );
				}
				return;
			case 'core/pattern':
				$slug    = (string) ( $attrs['slug'] ?? '' );
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
				if ( $pattern ) {
					$this->add_nested( "pattern:{$slug}", (string) $pattern['content'], $path );
				}
				return;
		}

		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( 'core/shortcode' === $name || 'core/html' === $name || ( $type && $type->is_dynamic() && ! $inner && '' === trim( $block['innerHTML'] ) && ! str_starts_with( $name, 'core/' ) ) ) {
			$this->partial = true;
		}

		$position = 0;
		foreach ( $block['innerContent'] ?? array( $block['innerHTML'] ) as $piece ) {
			if ( is_string( $piece ) ) {
				$this->html .= $piece;
				continue;
			}
			// Space keeps the words of neighbouring blocks apart.
			$this->html .= ' ';
			$child       = $inner[ $position ] ?? null;
			if ( $child ) {
				$this->add( $child, $synced ? $path : array( ...$path, $position ), $synced );
				$this->mark( $path );
			}
			++$position;
		}
		$this->html .= "\n";
	}

	/**
	 * Adds blocks saved elsewhere.
	 *
	 * @param string $key     Identifies the source.
	 * @param string $content Saved blocks.
	 * @param int[]  $path    Position of the block that shows them.
	 * @return void
	 */
	private function add_nested( string $key, string $content, array $path ): void {
		if ( isset( $this->open[ $key ] ) || count( $this->open ) >= self::DEPTH ) {
			return;
		}
		$this->open[ $key ] = true;
		$this->add_list( parse_blocks( $content ), $path, true );
		unset( $this->open[ $key ] );
	}

	/**
	 * Adds a heading that a block prints while the page is shown.
	 *
	 * @param int    $level Heading level. 0 is a paragraph.
	 * @param string $text  Text.
	 * @return void
	 */
	private function add_heading( int $level, string $text ): void {
		$tag         = $level > 0 ? 'h' . min( 6, $level ) : 'p';
		$this->html .= "<{$tag}>" . esc_html( $text ) . "</{$tag}>";
	}

	/**
	 * Notes that the following HTML belongs to a block.
	 *
	 * @param int[] $path       Position.
	 * @param bool  $decorative Whether the block is marked as decorative.
	 * @return void
	 */
	private function mark( array $path, bool $decorative = false ): void {
		$this->html .= "<!--{$this->marker} " . implode( '.', $path ) . ( $decorative ? ' d' : '' ) . '-->';
	}

	/**
	 * Goes through the HTML once.
	 *
	 * @return void
	 */
	private function scan(): void {
		$tags       = new \WP_HTML_Tag_Processor( $this->html );
		$decorative = false;
		$after      = false;
		while ( $tags->next_token() ) {
			$type = $tags->get_token_type();
			if ( '#comment' === $type ) {
				$words = explode( ' ', $tags->get_modifiable_text() );
				if ( $words[0] === $this->marker ) {
					if ( 'content' === ( $words[1] ?? '' ) ) {
						$after = true;
						continue;
					}
					$this->path = array_map( 'intval', explode( '.', $words[1] ?? '' ) );
					$decorative = 'd' === ( $words[2] ?? '' );
				}
				continue;
			}
			if ( '#text' === $type ) {
				$this->add_text( $tags->get_modifiable_text(), true );
				continue;
			}
			if ( '#tag' !== $type ) {
				continue;
			}
			$name = (string) $tags->get_tag();
			if ( $tags->is_tag_closer() ) {
				if ( 'A' === $name ) {
					$this->close_link();
				} elseif ( $this->heading && preg_match( '/^H[1-6]$/', $name ) ) {
					$this->heading['text'] = self::tidy( $this->heading['text'] );
					$this->headings[]      = $this->heading;
					$this->heading         = null;
				}
				if ( preg_match( '/^(P|H[1-6]|LI|DIV|TD|TH|FIGCAPTION|DT|DD|BLOCKQUOTE|PRE)$/', $name ) ) {
					$this->add_text( ' ', false );
					$last = array_key_last( $this->texts );
					if ( null !== $last ) {
						$this->texts[ $last ]['text'] .= ' ';
					}
				}
				continue;
			}
			$get = static function ( string $attribute ) use ( $tags ): string {
				$value = $tags->get_attribute( $attribute );
				return is_string( $value ) ? trim( $value ) : '';
			};
			if ( '' !== $get( 'id' ) ) {
				$this->ids[ $get( 'id' ) ] = true;
			}
			switch ( $name ) {
				case 'A':
					$this->close_link();
					if ( '' !== $get( 'name' ) ) {
						$this->ids[ $get( 'name' ) ] = true;
					}
					$this->link = array(
						'href'   => null === $tags->get_attribute( 'href' ) ? null : $get( 'href' ),
						'target' => strtolower( $get( 'target' ) ),
						'rel'    => strtolower( $get( 'rel' ) ),
						'text'   => '',
						'block'  => $this->path,
						'post'   => absint( $get( 'data-id' ) ),
						'label'  => $get( 'aria-label' ),
						'title'  => $get( 'title' ),
					);
					break;
				case 'H1':
				case 'H2':
				case 'H3':
				case 'H4':
				case 'H5':
				case 'H6':
					$this->heading = array(
						'level' => (int) $name[1],
						'text'  => '',
						'block' => $this->path,
						'after' => $after,
					);
					break;
				case 'IMG':
					$alt            = $tags->get_attribute( 'alt' );
					$hidden         = in_array( $get( 'role' ), array( 'none', 'presentation' ), true ) || 'true' === $get( 'aria-hidden' );
					$this->images[] = array(
						'src'        => $get( 'src' ),
						'alt'        => null === $alt ? null : ( is_string( $alt ) ? trim( $alt ) : '' ),
						'id'         => preg_match( '/\bwp-image-(\d+)/', $get( 'class' ), $m ) ? (int) $m[1] : absint( $get( 'data-id' ) ),
						'decorative' => $decorative || $hidden,
						'block'      => $this->path,
					);
					$this->add_text( ' ' . ( is_string( $alt ) ? $alt : '' ) . ' ', false );
					break;
				case 'BR':
					$this->add_text( ' ', false );
					break;
				case 'TITLE':
					// Name of an SVG icon.
					$this->add_text( $tags->get_modifiable_text(), false );
					break;
			}
		}
		$this->close_link();
		foreach ( $this->texts as $i => $entry ) {
			$this->texts[ $i ]['text'] = self::tidy( $this->without_shortcodes( $entry['text'] ) );
		}
		$this->texts = array_values( array_filter( $this->texts, static fn( array $entry ): bool => '' !== $entry['text'] ) );
	}

	/**
	 * Adds text to everything that is open at this point.
	 *
	 * @param string $text    Text.
	 * @param bool   $visible Whether visitors see it as text of the page.
	 * @return void
	 */
	private function add_text( string $text, bool $visible ): void {
		if ( $this->heading ) {
			$this->heading['text'] .= $text;
		}
		if ( $this->link ) {
			$this->link['text'] .= $text;
		}
		if ( ! $visible || '' === trim( $text ) ) {
			return;
		}
		$last = array_key_last( $this->texts );
		if ( null !== $last && $this->texts[ $last ]['block'] === $this->path ) {
			$this->texts[ $last ]['text'] .= $text;
		} else {
			$this->texts[] = array(
				'text'  => $text,
				'block' => $this->path,
			);
		}
	}

	/**
	 * Finishes the open link. Its name is the label, the text with image descriptions, or the title, as in a browser.
	 *
	 * @return void
	 */
	private function close_link(): void {
		if ( ! $this->link ) {
			return;
		}
		$link = $this->link;
		if ( '' !== $link['label'] ) {
			$link['text'] = $link['label'];
		} elseif ( '' === self::tidy( $link['text'] ) ) {
			$link['text'] = $link['title'];
		}
		$link['text']  = self::tidy( $link['text'] );
		$this->links[] = array_diff_key( $link, array_flip( array( 'label', 'title' ) ) );
		$this->link    = null;
	}

	/**
	 * Puts text on one line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function tidy( string $text ): string {
		return trim( (string) preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text ) );
	}

	/**
	 * Removes shortcode tags. Text between them stays.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function without_shortcodes( string $text ): string {
		if ( ! str_contains( $text, '[' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\[\/?([a-z][\w-]*)[^\]]*\]/i',
			function ( array $m ): string {
				if ( ! shortcode_exists( $m[1] ) ) {
					return $m[0];
				}
				$this->partial = true;
				return ' ';
			},
			$text
		);
	}
}
