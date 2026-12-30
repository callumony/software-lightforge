<?php
/**
 * Places that content is stored in, with the screen where each is edited.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Describes templates, template parts, patterns, menus, widgets, content and PHP code. Each place is listed once.
 */
final class Sources {

	/**
	 * Places by key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $places = array();

	/**
	 * Theme and plugin files with the blocks rendered from them, keyed by place number.
	 *
	 * @var array<int, array{0: string, 1: array}>
	 */
	private array $files = array();

	/**
	 * Creates the list.
	 *
	 * @param Owners $owners Owner lookup.
	 */
	public function __construct( private Owners $owners ) {}

	/**
	 * All places in the order of their numbers.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return array_values( $this->places );
	}

	/**
	 * Line numbers of the blocks of a place that comes from a file, keyed by position.
	 *
	 * @param int $place Place number.
	 * @return array<string, int>
	 */
	public function lines( int $place ): array {
		return isset( $this->files[ $place ] ) ? Tree::lines( $this->files[ $place ][0], $this->files[ $place ][1] ) : array();
	}

	/**
	 * The template of the page.
	 *
	 * @param string $id   Template identifier: theme//slug.
	 * @param array  $tree Parsed blocks.
	 * @return int Place number.
	 */
	public function template( string $id, array $tree ): int {
		$key = 'template:' . $id;
		if ( isset( $this->places[ $key ] ) ) {
			return $this->number( $key );
		}
		$template = '' === $id ? null : get_block_template( $id );
		if ( ! $template ) {
			return $this->add(
				$key,
				array(
					'kind'  => 'template',
					'label' => '' === $id ? __( 'Unknown template', 'liteforge-site-tools' ) : $id,
				)
			);
		}
		return $this->block_template( $key, 'template', $template, $tree );
	}

	/**
	 * A template part.
	 *
	 * @param string $id      Template part identifier: theme//slug.
	 * @param string $content Content that is rendered.
	 * @return int Place number.
	 */
	public function part( string $id, string $content ): int {
		$key  = 'part:' . $id;
		$part = isset( $this->places[ $key ] ) ? null : get_block_template( $id, 'wp_template_part' );
		if ( ! $part ) {
			return $this->add(
				$key,
				array(
					'kind'  => 'part',
					'label' => $id,
				)
			);
		}
		return $this->block_template( $key, 'part', $part, parse_blocks( $content ) );
	}

	/**
	 * A pattern registered by a theme or plugin.
	 *
	 * @param string $slug Pattern name.
	 * @return array{0: int, 1: array} Place number and parsed blocks.
	 */
	public function pattern( string $slug ): array {
		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
		$tree    = parse_blocks( (string) ( $pattern['content'] ?? '' ) );
		$file    = (string) ( $pattern['filePath'] ?? '' );
		$number  = $this->add(
			'pattern:' . $slug,
			array_merge(
				array(
					'kind'  => 'pattern',
					'label' => self::text( $pattern['title'] ?? $slug ),
					'note'  => __( 'This pattern is part of a theme or plugin. It is edited in its file, or by replacing it where it is used.', 'liteforge-site-tools' ),
				),
				$this->owners->of_file( $file )
			)
		);
		if ( '' !== $file ) {
			$this->files[ $number ] = array( $file, $tree );
		}
		return array( $number, $tree );
	}

	/**
	 * A synced pattern.
	 *
	 * @param int $id Post ID of the pattern.
	 * @return int Place number.
	 */
	public function synced( int $id ): int {
		return $this->add(
			'post:' . $id,
			array(
				'kind'   => 'synced',
				'label'  => self::text( get_the_title( $id ) ),
				'note'   => __( 'A synced pattern. A change shows everywhere it is used.', 'liteforge-site-tools' ),
				'edit'   => (string) get_edit_post_link( $id, 'raw' ),
				'select' => true,
			)
		);
	}

	/**
	 * A navigation menu made in the site editor.
	 *
	 * @param int $id Post ID of the menu, or 0 when WordPress picks one.
	 * @return array{0: int, 1: array} Place number and parsed blocks.
	 */
	public function navigation( int $id ): array {
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'wp_navigation' !== $post->post_type ) {
			$number = $this->add(
				'navigation:0',
				array(
					'kind'  => 'navigation',
					'label' => __( 'Menu chosen by WordPress', 'liteforge-site-tools' ),
					'note'  => __( 'No menu is set for this Navigation block, so WordPress shows one it finds or makes a list of pages. Choose a menu in the block to control it.', 'liteforge-site-tools' ),
					'edit'  => self::site_editor( '/navigation', false ),
				)
			);
			return array( $number, array() );
		}
		$number = $this->add(
			'post:' . $id,
			array(
				'kind'   => 'navigation',
				'label'  => self::text( get_the_title( $post ) ),
				'edit'   => self::site_editor( '/wp_navigation/' . $id ),
				'select' => true,
			)
		);
		return array( $number, parse_blocks( $post->post_content ) );
	}

	/**
	 * A page, post or other content.
	 *
	 * @param \WP_Post $post Content.
	 * @param bool     $sure Whether the text really is the saved text of this content.
	 * @return int Place number.
	 */
	public function post( \WP_Post $post, bool $sure ): int {
		$type  = get_post_type_object( $post->post_type );
		$place = array(
			'kind'   => 'post',
			'type'   => $type ? $type->labels->singular_name : $post->post_type,
			'label'  => self::text( get_the_title( $post ) ),
			'edit'   => (string) get_edit_post_link( $post, 'raw' ),
			'select' => $sure,
		);
		if ( ! $sure ) {
			$place['note'] = __( 'This text was shown as part of this content, but it differs from the saved text. A plugin or theme may have added or changed it.', 'liteforge-site-tools' );
		}
		return $this->add( 'post:' . $post->ID . ( $sure ? '' : ':unsure' ), $place );
	}

	/**
	 * A widget.
	 *
	 * @param string $id   Widget identifier.
	 * @param string $name Widget name.
	 * @param string $area Name of the widget area.
	 * @return int Place number.
	 */
	public function widget( string $id, string $name, string $area ): int {
		global $wp_registered_widgets;
		$callback = $wp_registered_widgets[ $id ]['callback'] ?? null;
		// The callback of a widget object is inherited from WordPress, so its class says whose it is.
		$file = is_array( $callback ) && is_object( $callback[0] ?? null ) ? (string) ( new \ReflectionClass( $callback[0] ) )->getFileName() : '';
		return $this->add(
			'widget:' . $id,
			array_merge(
				array(
					'kind'  => 'widget',
					'label' => self::text( $name ),
					/* translators: %s: Widget area name. */
					'note'  => sprintf( __( 'In the widget area “%s”.', 'liteforge-site-tools' ), self::text( $area ) ),
					'edit'  => admin_url( 'widgets.php' ),
				),
				'' !== $file ? $this->owners->of_file( $file ) : array_diff_key( $this->owners->of_callback( $callback ), array( 'n' => 1 ) )
			)
		);
	}

	/**
	 * A classic menu.
	 *
	 * @param \WP_Term|null $menu     Menu.
	 * @param string        $location Theme location it is shown in.
	 * @return int Place number.
	 */
	public function menu( ?\WP_Term $menu, string $location ): int {
		$names = get_registered_nav_menus();
		$place = array(
			'kind'  => 'menu',
			'label' => $menu ? self::text( $menu->name ) : __( 'Unknown menu', 'liteforge-site-tools' ),
			'edit'  => $menu ? add_query_arg(
				array(
					'action' => 'edit',
					'menu'   => $menu->term_id,
				),
				admin_url( 'nav-menus.php' )
			) : admin_url( 'nav-menus.php' ),
		);
		if ( isset( $names[ $location ] ) ) {
			/* translators: %s: Menu location name. */
			$place['note'] = sprintf( __( 'In the menu location “%s”.', 'liteforge-site-tools' ), self::text( $names[ $location ] ) );
		}
		return $this->add( 'menu:' . ( $menu ? $menu->term_id : 0 ) . ':' . $location, $place );
	}

	/**
	 * A PHP file of a theme or plugin.
	 *
	 * @param string $path Full path.
	 * @return int Place number.
	 */
	public function file( string $path ): int {
		$found = $this->owners->of_file( $path );
		return $this->add(
			'file:' . $path,
			array_merge(
				array(
					'kind'  => 'file',
					'label' => '' === $found['f'] ? __( 'PHP file', 'liteforge-site-tools' ) : basename( $found['f'] ),
				),
				$found
			)
		);
	}

	/**
	 * Output of a WordPress hook.
	 *
	 * @param string                           $hook      Hook name.
	 * @param int                              $priority  Priority.
	 * @param array<int, array<string, mixed>> $callbacks Functions that ran at this priority.
	 * @return int Place number.
	 */
	public function hook( string $hook, int $priority, array $callbacks ): int {
		$place = array(
			'kind'  => 'hook',
			'label' => $hook,
			'by'    => $callbacks,
		);
		if ( 1 === count( $callbacks ) ) {
			$place = array_merge( $place, array_diff_key( $callbacks[0], array( 'n' => 1 ) ) );
		} else {
			$place['note'] = __( 'Several functions print here at the same moment, so it is unknown which of them made this element.', 'liteforge-site-tools' );
		}
		return $this->add( "hook:{$hook}:{$priority}", $place );
	}

	/**
	 * Blocks that PHP code prints, so no editor holds them.
	 *
	 * @param string               $label What prints them, or an empty string when unknown.
	 * @param array<string, mixed> $owner Owner, file and line when known.
	 * @return int Place number.
	 */
	public function code( string $label = '', array $owner = array() ): int {
		return $this->add(
			'code:' . $label,
			array_merge(
				array(
					'kind'  => 'code',
					'label' => '' === $label ? __( 'PHP code', 'liteforge-site-tools' ) : $label,
					'note'  => '' === $label ? __( 'Printed by PHP code. The exact source is unknown.', 'liteforge-site-tools' ) : __( 'Printed by PHP code, not saved in an editor.', 'liteforge-site-tools' ),
				),
				array_intersect_key(
					$owner,
					array(
						'o' => 1,
						'f' => 1,
						'l' => 1,
					)
				)
			)
		);
	}

	/**
	 * Describes a template or template part and remembers its file when that is what is shown.
	 *
	 * @param string             $key      Key of the place.
	 * @param string             $kind     Either template or part.
	 * @param \WP_Block_Template $template Template.
	 * @param array              $tree     Parsed blocks.
	 * @return int Place number.
	 */
	private function block_template( string $key, string $kind, \WP_Block_Template $template, array $tree ): int {
		$folders = get_block_theme_folders();
		$path    = get_theme_file_path( $folders[ 'part' === $kind ? 'wp_template_part' : 'wp_template' ] . '/' . $template->slug . '.html' );
		$place   = array(
			'kind'   => $kind,
			'label'  => self::text( $template->title ? $template->title : $template->slug ),
			'edit'   => self::site_editor( '/' . ( 'part' === $kind ? 'wp_template_part' : 'wp_template' ) . '/' . $template->id ),
			'select' => true,
		);
		$file    = 'theme' === $template->source && is_readable( $path ) ? $path : '';
		if ( '' !== $file ) {
			$place = array_merge( $place, $this->owners->of_file( $file ) );
		} elseif ( 'custom' === $template->source ) {
			$place['note'] = $template->has_theme_file
				? __( 'Changed in the site editor. The changed version is in the database, and the file in the theme is not used.', 'liteforge-site-tools' )
				: __( 'Made in the site editor and saved in the database.', 'liteforge-site-tools' );
		} elseif ( 'plugin' === $template->source && ! empty( $template->plugin ) ) {
			$place['o'] = $this->owners->number( 'plugin', (string) $template->plugin );
		}
		$number = $this->add( $key, $place );
		if ( '' !== $file ) {
			$this->files[ $number ] = array( $file, $tree );
		}
		return $number;
	}

	/**
	 * Address of a screen in the site editor.
	 *
	 * @param string $path   Path inside the site editor.
	 * @param bool   $canvas Whether to open the item for editing.
	 * @return string Empty when the theme has no site editor.
	 */
	private static function site_editor( string $path, bool $canvas = true ): string {
		if ( ! current_user_can( 'edit_theme_options' ) || ( ! wp_is_block_theme() && ! current_theme_supports( 'block-template-parts' ) ) ) {
			return '';
		}
		$args = array( 'p' => rawurlencode( $path ) );
		if ( $canvas ) {
			$args['canvas'] = 'edit';
		}
		return add_query_arg( $args, admin_url( 'site-editor.php' ) );
	}

	/**
	 * Plain text of a title.
	 *
	 * @param mixed $title Title that may contain HTML.
	 * @return string
	 */
	public static function text( $title ): string {
		$text = trim( html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return '' === $text ? __( '(no title)', 'liteforge-site-tools' ) : $text;
	}

	/**
	 * Adds a place unless it is listed already.
	 *
	 * @param string               $key   Key.
	 * @param array<string, mixed> $place Description.
	 * @return int Place number.
	 */
	private function add( string $key, array $place ): int {
		$this->places[ $key ] ??= $place;
		return $this->number( $key );
	}

	/**
	 * Number of a listed place.
	 *
	 * @param string $key Key.
	 * @return int
	 */
	private function number( string $key ): int {
		return (int) array_search( $key, array_keys( $this->places ), true );
	}
}
