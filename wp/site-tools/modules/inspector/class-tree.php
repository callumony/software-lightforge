<?php
/**
 * Positions of blocks in saved content and in files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Finds a rendered block in the list it was rendered from.
 *
 * Positions are counted as the editor counts them: blank text between blocks is left out.
 */
final class Tree {

	/**
	 * Finds a block among its siblings. Equal blocks are told apart by their order.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $block Parsed block to find.
	 * @param int   $after Key of the block that was found last, or -1.
	 * @return array{0: int, 1: int}|null Key in the list and position in the editor.
	 */
	public static function among( array $blocks, array $block, int $after ): ?array {
		foreach ( array( true, false ) as $strict ) {
			$first = null;
			foreach ( $blocks as $key => $item ) {
				if ( ! is_array( $item ) || ! self::same( $item, $block, $strict ) ) {
					continue;
				}
				if ( $key > $after ) {
					return array( $key, self::position( $blocks, $key ) );
				}
				$first ??= $key;
			}
			// A list that repeats, such as the posts of a query, starts again.
			if ( null !== $first ) {
				return array( $first, self::position( $blocks, $first ) );
			}
		}
		return null;
	}

	/**
	 * Finds a block at any depth. Used for blocks that their parent prints itself, such as menu items.
	 *
	 * @param array               $blocks  Parsed blocks.
	 * @param array               $block Parsed block to find.
	 * @param array<string, bool> $used  Positions already given to an equal block.
	 * @param int[]               $path  Position of the list.
	 * @return int[]|null
	 */
	public static function deep( array $blocks, array $block, array $used, array $path = array() ): ?array {
		foreach ( $blocks as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$here = array_merge( $path, array( self::position( $blocks, $key ) ) );
			if ( self::same( $item, $block, true ) && ! isset( $used[ implode( '.', $here ) ] ) ) {
				return $here;
			}
			$inner = self::deep( $item['innerBlocks'] ?? array(), $block, $used, $here );
			if ( null !== $inner ) {
				return $inner;
			}
		}
		return null;
	}

	/**
	 * Line of every block in a file, keyed by position. Empty when the file does not match what was rendered.
	 *
	 * @param string $file    Full path of a template, template part or pattern.
	 * @param array  $rendered Parsed blocks that were rendered from it.
	 * @return array<string, int>
	 */
	public static function lines( string $file, array $rendered ): array {
		$source = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A theme or plugin file on this server, not an address.
		if ( ! is_string( $source ) ) {
			return array();
		}
		preg_match_all( '/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s/', $source, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER );
		$names = array();
		foreach ( $found as $match ) {
			$names[] = ( '' === $match[1][0] ? 'core/' : $match[1][0] ) . $match[2][0];
		}
		$flat = self::flat( $rendered );
		if ( array_values( $flat ) !== $names ) {
			return array();
		}
		$lines = array();
		foreach ( array_keys( $flat ) as $i => $path ) {
			$lines[ (string) $path ] = substr_count( $source, "\n", 0, $found[ $i ][0][1] ) + 1;
		}
		return $lines;
	}

	/**
	 * Names of all blocks in document order, keyed by position.
	 *
	 * @param array  $blocks   Parsed blocks.
	 * @param string $prefix Position of the list with a trailing dot.
	 * @return array<string, string>
	 */
	private static function flat( array $blocks, string $prefix = '' ): array {
		$names = array();
		foreach ( $blocks as $key => $item ) {
			if ( null === ( $item['blockName'] ?? null ) ) {
				continue;
			}
			$path            = $prefix . self::position( $blocks, $key );
			$names[ $path ]  = $item['blockName'];
			$names          += self::flat( $item['innerBlocks'] ?? array(), $path . '.' );
		}
		return $names;
	}

	/**
	 * Position of a list item without the blank text between blocks.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param int   $key  Key of the item.
	 * @return int
	 */
	private static function position( array $blocks, int $key ): int {
		$position = 0;
		foreach ( $blocks as $i => $item ) {
			if ( $i === $key ) {
				break;
			}
			$position += self::width( $item );
		}
		return $position;
	}

	/**
	 * How many blocks an item is in the editor: none for blank text, and all blocks of a theme pattern, because
	 * WordPress replaces a pattern with its blocks when a template is opened.
	 *
	 * @param array $item Parsed block.
	 * @return int
	 */
	private static function width( array $item ): int {
		static $widths = array();
		$name = $item['blockName'] ?? null;
		if ( null === $name ) {
			return '' === trim( (string) ( $item['innerHTML'] ?? '' ) ) ? 0 : 1;
		}
		$slug = 'core/pattern' === $name ? ( $item['attrs']['slug'] ?? '' ) : '';
		if ( ! is_string( $slug ) || '' === $slug ) {
			return 1;
		}
		if ( ! isset( $widths[ $slug ] ) ) {
			// Set first, so a pattern that contains itself ends here.
			$widths[ $slug ] = 0;
			$pattern         = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
			$widths[ $slug ] = $pattern ? array_sum( array_map( array( self::class, 'width' ), parse_blocks( trim( (string) $pattern['content'] ) ) ) ) : 1;
		}
		return $widths[ $slug ];
	}

	/**
	 * Whether two parsed blocks are the same.
	 *
	 * @param array $a      Parsed block.
	 * @param array $b      Parsed block.
	 * @param bool  $strict Whether the content must match too. Embeds change it before they are rendered.
	 * @return bool
	 */
	private static function same( array $a, array $b, bool $strict ): bool {
		if ( ( $a['blockName'] ?? null ) !== ( $b['blockName'] ?? null ) || ( $a['attrs'] ?? array() ) !== ( $b['attrs'] ?? array() ) ) {
			return false;
		}
		return ! $strict || ( ( $a['innerHTML'] ?? '' ) === ( $b['innerHTML'] ?? '' ) && ( $a['innerBlocks'] ?? array() ) === ( $b['innerBlocks'] ?? array() ) );
	}
}
