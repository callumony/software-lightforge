<?php
/**
 * Follows a page while it is rendered and marks what it prints.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a record of every block, shortcode, menu and piece of content, with the place it is stored in.
 */
final class Recorder {

	/** Key added to a parsed block, so its output can be matched with the record made before it was rendered. */
	private const KEY = 'lfstInspect';

	/** A page with more parts than this is recorded up to here, so memory does not run out. */
	private const LIMIT = 5000;

	/**
	 * Open levels, the innermost last.
	 *
	 * @var Frame[]
	 */
	private array $stack = array();

	/**
	 * Records by number.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $records = array();

	/**
	 * Shortcodes that printed only text, which cannot be marked.
	 *
	 * @var array<string, bool>
	 */
	private array $loose = array();

	/**
	 * Block names whose last filter has been added.
	 *
	 * @var array<string, bool>
	 */
	private array $watched = array();

	/**
	 * Level of the block template, once it is known.
	 *
	 * @var Frame|null
	 */
	private ?Frame $template = null;

	/**
	 * Whether the theme template has been chosen.
	 *
	 * @var bool
	 */
	private bool $chosen = false;

	/**
	 * Full path of the PHP template, for themes without block templates.
	 *
	 * @var string
	 */
	private string $file = '';

	/**
	 * Creates the recorder.
	 *
	 * @param Owners  $owners  Owner lookup.
	 * @param Sources $sources Places.
	 * @param Types   $types   Block types.
	 */
	public function __construct( private Owners $owners, private Sources $sources, private Types $types ) {}

	/**
	 * Adds the hooks that follow rendering. Each one runs last, so the marks go around the final HTML.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'template_include', array( $this, 'template_chosen' ), PHP_INT_MAX );
		add_filter( 'render_block_data', array( $this, 'block_starts' ), PHP_INT_MAX, 3 );
		add_filter( 'render_block', array( $this, 'watch_block' ), PHP_INT_MAX, 3 );
		add_action( 'render_block_core_template_part_post', array( $this, 'part_opens' ), 10, 4 );
		add_action( 'render_block_core_template_part_file', array( $this, 'part_opens' ), 10, 4 );
		add_filter( 'the_content', array( $this, 'content_starts' ), PHP_INT_MIN );
		add_filter( 'the_content', array( $this, 'content_ends' ), PHP_INT_MAX );
		add_filter( 'pre_do_shortcode_tag', array( $this, 'shortcode_starts' ), PHP_INT_MAX, 2 );
		add_filter( 'do_shortcode_tag', array( $this, 'shortcode_ends' ), PHP_INT_MAX, 2 );
		add_action( 'dynamic_sidebar_before', array( $this, 'area_starts' ) );
		add_filter( 'dynamic_sidebar_params', array( $this, 'widget_starts' ), PHP_INT_MAX );
		add_filter( 'widget_block_content', array( $this, 'widget_content' ), PHP_INT_MIN );
		add_action( 'dynamic_sidebar_after', array( $this, 'area_ends' ) );
		add_filter( 'wp_nav_menu', array( $this, 'menu' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'picture' ), PHP_INT_MAX, 2 );
		add_action( 'wp_before_load_template', array( $this, 'file_starts' ), PHP_INT_MAX );
		add_action( 'wp_after_load_template', array( $this, 'file_ends' ), PHP_INT_MIN );
	}

	/**
	 * Remembers that rendering the template starts now.
	 *
	 * @param string $file Full path of the PHP template.
	 * @return string
	 */
	public function template_chosen( $file ) {
		$this->chosen = true;
		$this->file   = (string) $file;
		return $file;
	}

	/**
	 * Records a block before it is rendered and opens its level.
	 *
	 * @param array          $parsed       Parsed block, possibly changed by other code.
	 * @param array          $source       Parsed block as it was saved.
	 * @param \WP_Block|null $parent_block Block that contains it.
	 * @return array
	 */
	public function block_starts( $parsed, $source, $parent_block = null ) {
		$name = is_array( $parsed ) ? ( $parsed['blockName'] ?? null ) : null;
		if ( null === $name || 'core/null' === $name || $this->is_full() ) {
			return $parsed;
		}
		list( $container, $path ) = $this->locate( (array) $source, $parent_block );
		$id                       = $this->add_block( $name, $container, $path );
		$parsed[ self::KEY ]      = $id;
		$this->stack[]            = $this->block_frame( $id, $name, (array) ( $parsed['attrs'] ?? array() ), (array) ( $parsed['innerBlocks'] ?? array() ), $container, $path );
		return $parsed;
	}

	/**
	 * Adds a filter for this block name that runs after every other filter on its HTML.
	 *
	 * @param string    $html   HTML.
	 * @param array     $parsed Parsed block.
	 * @param \WP_Block $block  Block.
	 * @return string
	 */
	public function watch_block( $html, $parsed, $block ) {
		$name = (string) $block->name;
		if ( '' !== $name && ! isset( $this->watched[ $name ] ) ) {
			$this->watched[ $name ] = true;
			add_filter( "render_block_{$name}", array( $this, 'block_ends' ), PHP_INT_MAX, 3 );
		}
		return $html;
	}

	/**
	 * Closes the level of a block and marks its HTML.
	 *
	 * @param string    $html   HTML.
	 * @param array     $parsed Parsed block.
	 * @param \WP_Block $block  Block.
	 * @return string
	 */
	public function block_ends( $html, $parsed, $block ) {
		$name = $parsed['blockName'] ?? null;
		if ( null === $name || 'core/null' === $name ) {
			return $html;
		}
		$id = $parsed[ self::KEY ] ?? null;
		if ( null !== $id && ( $this->records[ $id ]['n'] ?? '' ) !== $name ) {
			return $html;
		}
		if ( null === $id ) {
			// The parent printed this block itself, so it was not announced.
			if ( $this->is_full() ) {
				return $html;
			}
			list( $container, $path ) = $this->locate_direct( $parsed );
			$id                       = $this->add_block( $name, $container, $path );
		} else {
			$this->close( static fn( Frame $frame ) => 'block' === $frame->kind && $frame->id === $id );
		}
		$this->records[ $id ] += $this->details( $name, $parsed, $block );
		return Marker::wrap( (string) $html, $id );
	}

	/**
	 * Gives the open template part block the place its content comes from, which is the database or a theme file.
	 *
	 * @param string          $id         Template part identifier.
	 * @param array           $attributes Block attributes.
	 * @param \WP_Post|string $origin     Saved template part or full path of the file.
	 * @param string          $content    Content.
	 * @return void
	 */
	public function part_opens( $id, $attributes, $origin, $content ): void {
		$top = $this->top();
		if ( 'core/template-part' !== $top->name ) {
			return;
		}
		$top->container = $this->sources->part( (string) $id, (string) $content );
		$top->path      = array();
		$top->tree      = parse_blocks( (string) $content );
	}

	/**
	 * Opens a level for the text of a page or post.
	 *
	 * @param string $content Text before it is processed.
	 * @return string
	 */
	public function content_starts( $content ) {
		$post = get_post();
		$text = trim( (string) $content );
		if ( ! $post instanceof \WP_Post ) {
			$place = $this->sources->code();
			$tree  = null;
		} else {
			$saved = trim( str_replace( ']]>', ']]&gt;', $post->post_content ) );
			$whole = $text === $saved || trim( $post->post_content ) === $text;
			$place = $this->sources->post( $post, $whole || ( '' !== $text && str_contains( $saved, $text ) ) );
			$tree  = $whole ? parse_blocks( (string) $content ) : array();
		}
		$id            = $this->add( array( 'c' => $place ) );
		$this->stack[] = new Frame( 'content', $id, $place, array(), $tree );
		return $content;
	}

	/**
	 * Closes the level of a page or post and marks its text.
	 *
	 * @param string $content HTML.
	 * @return string
	 */
	public function content_ends( $content ) {
		$frame = $this->close( static fn( Frame $frame ) => 'content' === $frame->kind );
		return $frame && $frame->id ? Marker::wrap( (string) $content, $frame->id ) : $content;
	}

	/**
	 * Opens a level for a shortcode.
	 *
	 * @param false|string $output Output that replaces the shortcode, or false.
	 * @param string       $tag    Shortcode tag.
	 * @return false|string
	 */
	public function shortcode_starts( $output, $tag ) {
		if ( false === $output ) {
			global $shortcode_tags;
			$place         = $this->top()->container;
			$id            = $this->add(
				array(
					'c'  => $place,
					'sc' => (string) $tag,
				) + array_diff_key( $this->owners->of_callback( $shortcode_tags[ $tag ] ?? null ), array( 'n' => 1 ) )
			);
			$this->stack[] = new Frame( 'shortcode', $id, $place, null, null, (string) $tag );
		}
		return $output;
	}

	/**
	 * Closes the level of a shortcode and marks its elements.
	 *
	 * @param string $output HTML.
	 * @param string $tag    Shortcode tag.
	 * @return string
	 */
	public function shortcode_ends( $output, $tag ) {
		$frame = $this->close( static fn( Frame $frame ) => 'shortcode' === $frame->kind && $frame->name === $tag );
		if ( ! $frame || ! $frame->id || '' === trim( (string) $output ) ) {
			return $output;
		}
		$marked = Marker::tag( (string) $output, $frame->id );
		if ( null === $marked ) {
			// A mark in plain text could end up inside an attribute and break the page.
			$this->loose[ $frame->name ] = true;
			return $output;
		}
		return $marked;
	}

	/**
	 * Opens a level for a widget area.
	 *
	 * @return void
	 */
	public function area_starts(): void {
		$this->stack[] = new Frame( 'area', 0, $this->top()->container );
	}

	/**
	 * Opens a level for the next widget and marks what is printed around it.
	 *
	 * @param array $params Parameters of the widget.
	 * @return array
	 */
	public function widget_starts( $params ) {
		$this->close( static fn( Frame $frame ) => 'area' === $frame->kind );
		$this->area_starts();
		if ( isset( $params[0]['widget_id'] ) && ! $this->is_full() ) {
			$place         = $this->sources->widget( (string) $params[0]['widget_id'], (string) ( $params[0]['widget_name'] ?? '' ), (string) ( $params[0]['name'] ?? '' ) );
			$id            = $this->add( array( 'c' => $place ) );
			$this->stack[] = new Frame( 'widget', $id, $place, array(), array() );

			$params[0]['before_widget'] = Marker::open( $id ) . ( $params[0]['before_widget'] ?? '' );
			$params[0]['after_widget']  = ( $params[0]['after_widget'] ?? '' ) . Marker::close( $id );
		}
		return $params;
	}

	/**
	 * Remembers the blocks of a block widget.
	 *
	 * @param string $content Saved blocks.
	 * @return string
	 */
	public function widget_content( $content ) {
		$top = $this->top();
		if ( 'widget' === $top->kind ) {
			$top->tree = parse_blocks( (string) $content );
		}
		return $content;
	}

	/**
	 * Closes the level of a widget area.
	 *
	 * @return void
	 */
	public function area_ends(): void {
		$this->close( static fn( Frame $frame ) => 'area' === $frame->kind );
	}

	/**
	 * Marks a classic menu.
	 *
	 * @param string    $html HTML.
	 * @param \stdClass $args Menu arguments.
	 * @return string
	 */
	public function menu( $html, $args ) {
		$menu = $args->menu ?? null;
		$menu = $menu instanceof \WP_Term ? $menu : ( $menu ? wp_get_nav_menu_object( $menu ) : null );
		$id   = $this->add( array( 'c' => $this->sources->menu( $menu instanceof \WP_Term ? $menu : null, (string) ( $args->theme_location ?? '' ) ) ) );
		return $id ? ( Marker::tag( (string) $html, $id ) ?? $html ) : $html;
	}

	/**
	 * Adds the media library number to a picture, because not every picture has it in a class.
	 *
	 * @param array    $attributes Image attributes.
	 * @param \WP_Post $attachment Picture.
	 * @return array
	 */
	public function picture( $attributes, $attachment ) {
		$attributes['data-lfst-media'] = (string) $attachment->ID;
		return $attributes;
	}

	/**
	 * Opens a level for a PHP template file. Nothing is printed before the page body starts.
	 *
	 * @param string $file Full path.
	 * @return void
	 */
	public function file_starts( $file ): void {
		if ( ! did_action( 'wp_body_open' ) || $this->is_full() ) {
			return;
		}
		$place         = $this->sources->file( (string) $file );
		$id            = $this->add( array( 'c' => $place ) );
		$this->stack[] = new Frame( 'file', $id, $place, null, null, (string) $file );
		echo Marker::open( $id ); // phpcs:ignore WordPress.Security.EscapeOutput -- A comment with a number.
	}

	/**
	 * Closes the level of a PHP template file.
	 *
	 * @param string $file Full path.
	 * @return void
	 */
	public function file_ends( $file ): void {
		$frame = $this->close( static fn( Frame $frame ) => 'file' === $frame->kind && $frame->name === $file );
		if ( $frame ) {
			echo Marker::close( $frame->id ); // phpcs:ignore WordPress.Security.EscapeOutput -- A comment with a number.
		}
	}

	/**
	 * Opens a level for the output of a hook.
	 *
	 * @param string                           $hook      Hook name.
	 * @param int                              $priority  Priority.
	 * @param array<int, array<string, mixed>> $callbacks Functions that run at this priority.
	 * @return string Mark to print.
	 */
	public function hook_starts( string $hook, int $priority, array $callbacks ): string {
		$place         = $this->sources->hook( $hook, $priority, $callbacks );
		$id            = $this->add( array( 'c' => $place ) );
		$this->stack[] = new Frame( 'hook', $id, $place, null, null, $hook );
		return $id ? Marker::open( $id ) : '';
	}

	/**
	 * Closes the level of a hook.
	 *
	 * @param string $hook Hook name.
	 * @return string Mark to print.
	 */
	public function hook_ends( string $hook ): string {
		$frame = $this->close( static fn( Frame $frame ) => 'hook' === $frame->kind && $frame->name === $hook );
		return $frame && $frame->id ? Marker::close( $frame->id ) : '';
	}

	/**
	 * Everything that was recorded.
	 *
	 * @return array{records: array<int, array<string, mixed>>, loose: string[], full: bool, file: string}
	 */
	public function result(): array {
		$lines = array();
		foreach ( $this->records as $id => $record ) {
			if ( isset( $record['p'] ) ) {
				$lines[ $record['c'] ] ??= $this->sources->lines( $record['c'] );
				if ( isset( $lines[ $record['c'] ][ $record['p'] ] ) ) {
					$this->records[ $id ]['l'] = $lines[ $record['c'] ][ $record['p'] ];
				}
			}
		}
		return array(
			'records' => $this->records,
			'loose'   => array_map( 'strval', array_keys( $this->loose ) ),
			'full'    => $this->is_full(),
			// Block templates are shown through a file of WordPress, which says nothing.
			'file'    => $this->template ? '' : $this->file,
		);
	}

	/**
	 * Whether no more parts are recorded.
	 *
	 * @return bool
	 */
	private function is_full(): bool {
		return count( $this->records ) >= self::LIMIT;
	}

	/**
	 * Adds a record.
	 *
	 * @param array<string, mixed> $record Record: c place, n block name, p position, sc shortcode.
	 * @return int Record number, or 0 when the list is full.
	 */
	private function add( array $record ): int {
		if ( $this->is_full() ) {
			return 0;
		}
		$id                   = count( $this->records ) + 1;
		$this->records[ $id ] = $record;
		return $id;
	}

	/**
	 * Adds the record of a block.
	 *
	 * @param string     $name      Block name.
	 * @param int        $container Place number.
	 * @param int[]|null $path      Position, or null when unknown.
	 * @return int Record number.
	 */
	private function add_block( string $name, int $container, ?array $path ): int {
		$this->types->get( $name );
		$record = array(
			'c' => $container,
			'n' => $name,
		);
		if ( null !== $path ) {
			$record['p'] = implode( '.', $path );
		}
		return $this->add( $record );
	}

	/**
	 * Level of a block. Some blocks show something that is stored elsewhere.
	 *
	 * @param int                  $id         Record number.
	 * @param string               $name       Block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param array                $inner      Parsed blocks inside it.
	 * @param int                  $container  Place the block itself is stored in.
	 * @param int[]|null           $path       Position of the block, or null when unknown.
	 * @return Frame
	 */
	private function block_frame( int $id, string $name, array $attributes, array $inner, int $container, ?array $path ): Frame {
		if ( 'core/block' === $name && ! empty( $attributes['ref'] ) ) {
			return new Frame( 'block', $id, $this->sources->synced( (int) $attributes['ref'] ), array(), array(), $name );
		}
		if ( 'core/pattern' === $name && ! empty( $attributes['slug'] ) ) {
			list( $place, $tree ) = $this->sources->pattern( (string) $attributes['slug'] );
			return new Frame( 'block', $id, $place, array(), $tree, $name );
		}
		if ( 'core/navigation' === $name && ( ! empty( $attributes['ref'] ) || ! $inner ) ) {
			list( $place, $tree ) = $this->sources->navigation( (int) ( $attributes['ref'] ?? 0 ) );
			return new Frame( 'block', $id, $place, array(), $tree, $name );
		}
		$frame        = new Frame( 'block', $id, $container, $path, null, $name );
		$frame->inner = $inner;
		return $frame;
	}

	/**
	 * Finds where an announced block is stored and its position there.
	 *
	 * @param array          $source       Parsed block as it was saved.
	 * @param \WP_Block|null $parent_block Block that contains it.
	 * @return array{0: int, 1: int[]|null} Place number and position.
	 */
	private function locate( array $source, $parent_block ): array {
		$top = $this->top();
		if ( $parent_block instanceof \WP_Block ) {
			if ( 'block' !== $top->kind || ( $parent_block->parsed_block[ self::KEY ] ?? null ) !== $top->id ) {
				return $this->locate_direct( $source );
			}
			$list = (array) ( $parent_block->parsed_block['innerBlocks'] ?? array() );
		} elseif ( null !== $top->tree ) {
			$list = $top->tree;
		} elseif ( in_array( $top->kind, array( 'file', 'hook', 'code' ), true ) ) {
			return array( $top->container, null );
		} else {
			return array( $this->printed_by( $top ), null );
		}
		$found = null === $top->path ? null : Tree::among( $list, $source, $top->last );
		if ( null === $found ) {
			return array( $top->container, null );
		}
		$top->last = $found[0];
		return array( $top->container, array_merge( (array) $top->path, array( $found[1] ) ) );
	}

	/**
	 * Finds where a block is stored that its parent printed itself.
	 *
	 * @param array $parsed Parsed block.
	 * @return array{0: int, 1: int[]|null} Place number and position.
	 */
	private function locate_direct( array $parsed ): array {
		$top  = $this->top();
		$tree = $top->tree ?? $top->inner;
		$path = Tree::deep( $tree, $parsed, $top->used );
		if ( null === $path && $top->used ) {
			// A list that repeats, such as the posts of a query, starts again.
			$top->used = array();
			$path      = Tree::deep( $tree, $parsed, $top->used );
		}
		if ( null === $path && array() === $top->tree ) {
			return array( $top->container, null );
		}
		if ( null === $path ) {
			$place = in_array( $top->kind, array( 'block', 'shortcode' ), true ) ? $this->printed_by( $top ) : $top->container;
			return array( $place, null );
		}
		$top->used[ implode( '.', $path ) ] = true;
		return array( $top->container, null === $top->path ? null : array_merge( $top->path, $path ) );
	}

	/**
	 * Names the PHP code that prints blocks inside a block or shortcode.
	 *
	 * @param Frame $frame Level.
	 * @return int Place number.
	 */
	private function printed_by( Frame $frame ): int {
		if ( 'shortcode' === $frame->kind ) {
			/* translators: %s: Shortcode tag. */
			return $this->sources->code( sprintf( __( 'Shortcode [%s]', 'liteforge-site-tools' ), $frame->name ), $this->records[ $frame->id ] ?? array() );
		}
		if ( 'block' === $frame->kind ) {
			$type = $this->types->get( $frame->name );
			/* translators: %s: Block title. */
			return $this->sources->code( sprintf( __( 'Block “%s”', 'liteforge-site-tools' ), $type['t'] ), $type );
		}
		return $this->sources->code();
	}

	/**
	 * Extra facts about a block: its own name, the pattern it started from and whose details it shows.
	 *
	 * @param string    $name   Block name.
	 * @param array     $parsed Parsed block.
	 * @param \WP_Block $block  Block.
	 * @return array<string, mixed>
	 */
	private function details( string $name, array $parsed, \WP_Block $block ): array {
		$details = array();
		$meta    = $parsed['attrs']['metadata'] ?? array();
		if ( ! empty( $meta['name'] ) && is_string( $meta['name'] ) ) {
			$details['label'] = Sources::text( $meta['name'] );
		}
		if ( ! empty( $meta['patternName'] ) && is_string( $meta['patternName'] ) ) {
			$pattern        = \WP_Block_Patterns_Registry::get_instance()->get_registered( $meta['patternName'] );
			$details['pat'] = Sources::text( $pattern['title'] ?? $meta['patternName'] );
		}
		if ( in_array( $name, array( 'core/site-title', 'core/site-tagline' ), true ) ) {
			$details['shows'] = array( __( 'Site title and tagline (Settings > General)', 'liteforge-site-tools' ), admin_url( 'options-general.php' ) );
		} elseif ( preg_match( '#^core/(post-(?!content|template|navigation|comments)|read-more)#', $name ) && ! empty( $block->context['postId'] ) ) {
			$post = get_post( (int) $block->context['postId'] );
			if ( $post ) {
				$details['shows'] = array( Sources::text( get_the_title( $post ) ), (string) get_edit_post_link( $post, 'raw' ) );
			}
		}
		return $details;
	}

	/**
	 * The innermost open level, or the page itself.
	 *
	 * @return Frame
	 */
	private function top(): Frame {
		$count = count( $this->stack );
		if ( $count ) {
			return $this->stack[ $count - 1 ];
		}
		global $_wp_current_template_id, $_wp_current_template_content;
		// WordPress renders a block template after it was chosen and before the head is printed.
		if ( $this->chosen && $_wp_current_template_content && ! did_action( 'wp_head' ) ) {
			if ( ! $this->template ) {
				$tree           = parse_blocks( (string) $_wp_current_template_content );
				$this->template = new Frame( 'template', 0, $this->sources->template( (string) $_wp_current_template_id, $tree ), array(), $tree );
			}
			return $this->template;
		}
		if ( $this->file && ! $_wp_current_template_content && did_action( 'wp_body_open' ) ) {
			return new Frame( 'file', 0, $this->sources->file( $this->file ) );
		}
		return new Frame( 'code', 0, $this->sources->code() );
	}

	/**
	 * Closes the innermost level that matches, together with levels inside it that were left open.
	 *
	 * @param callable(Frame): bool $matches Test for a level.
	 * @return Frame|null The closed level.
	 */
	private function close( callable $matches ): ?Frame {
		for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
			if ( $matches( $this->stack[ $i ] ) ) {
				$frame = $this->stack[ $i ];
				array_splice( $this->stack, $i );
				return $frame;
			}
		}
		return null;
	}
}
