<?php
/**
 * One open level while a page is being rendered.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Says where the blocks printed at this level are stored.
 */
final class Frame {

	/**
	 * Key of the sibling that was rendered last.
	 *
	 * @var int
	 */
	public int $last = -1;

	/**
	 * Positions already given to blocks that their parent prints itself.
	 *
	 * @var array<string, bool>
	 */
	public array $used = array();

	/**
	 * Parsed blocks inside a block that does not start a new place.
	 *
	 * @var array
	 */
	public array $inner = array();

	/**
	 * Creates a level.
	 *
	 * @param string     $kind      One of block, shortcode, content, area, widget, file, hook, template or code.
	 * @param int        $id        Record number, or 0.
	 * @param int        $container Number of the place that stores what is inside.
	 * @param int[]|null $path      Position of this level in that place, or null when unknown.
	 * @param array|null $tree      Parsed blocks of the place when this level starts a new one.
	 * @param string     $name      Block name, shortcode tag or file.
	 */
	public function __construct( public string $kind, public int $id, public int $container, public ?array $path = null, public ?array $tree = null, public string $name = '' ) {}
}
