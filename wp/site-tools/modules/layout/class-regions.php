<?php
/**
 * Region definitions and rendering.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Layout;

use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a region from its widget area or template part and reports which one is used.
 */
final class Regions {

	public const SIDEBARS = array( 'sidebar-primary', 'sidebar-secondary' );

	/**
	 * Regions being rendered, to stop a region from containing itself.
	 *
	 * @var array<string, bool>
	 */
	private array $rendering = array();

	/**
	 * Regions that produced output on this request.
	 *
	 * @var array<string, bool>
	 */
	private array $rendered = array();

	/**
	 * Template parts of the regions, once they are read.
	 *
	 * @var array<string, \WP_Block_Template>|null
	 */
	private ?array $parts = null;

	/**
	 * Stores collaborators.
	 *
	 * @param Layout    $module    Layout module.
	 * @param Overrides $overrides Override resolver.
	 */
	public function __construct( private Layout $module, private Overrides $overrides ) {}

	/**
	 * All regions keyed by slug, which is also the template part slug.
	 *
	 * @return array<string, array{label: string, area: string}>
	 */
	public static function all(): array {
		$regions = array(
			'header-utility'    => array(
				'label' => __( 'Header utility bar', 'liteforge-site-tools' ),
				'area'  => 'header',
			),
			'sidebar-primary'   => array(
				'label' => __( 'Primary sidebar', 'liteforge-site-tools' ),
				'area'  => 'uncategorized',
			),
			'sidebar-secondary' => array(
				'label' => __( 'Secondary sidebar', 'liteforge-site-tools' ),
				'area'  => 'uncategorized',
			),
			'content-before'    => array(
				'label' => __( 'Before content', 'liteforge-site-tools' ),
				'area'  => 'uncategorized',
			),
			'content-after'     => array(
				'label' => __( 'After content', 'liteforge-site-tools' ),
				'area'  => 'uncategorized',
			),
		);
		for ( $i = 1; $i <= 4; $i++ ) {
			$regions[ "footer-{$i}" ] = array(
				/* translators: %d: Footer column number. */
				'label' => sprintf( __( 'Footer column %d', 'liteforge-site-tools' ), $i ),
				'area'  => 'footer',
			);
		}
		return $regions;
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_action( 'widgets_init', array( $this, 'register_widget_areas' ) );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_data' ) );
	}

	/**
	 * Tells the editor which regions have no content, so that it does not ask the server for a preview of each one.
	 *
	 * @return void
	 */
	public function editor_data(): void {
		$empty = array();
		if ( ! has_filter( 'lfst_region_html' ) ) {
			foreach ( array_keys( self::all() ) as $slug ) {
				$source = $this->source( $slug );
				if ( 'none' === $source || ( 'part' === $source && '' === trim( $this->part( $slug )->content ) ) ) {
					$empty[] = $slug;
				}
			}
		}
		wp_add_inline_script( 'liteforge-region-editor-script', 'window.lfstEmptyRegions = ' . wp_json_encode( $empty ) . ';', 'before' );
	}

	/**
	 * Registers the region block and the patterns that arrange regions.
	 *
	 * @return void
	 */
	public function register_blocks(): void {
		register_block_type( LFST_DIR . 'build/region', array( 'render_callback' => array( $this, 'render_block' ) ) );
		register_block_pattern(
			'liteforge/content-with-sidebars',
			array(
				'title'       => __( 'Content with sidebars', 'liteforge-site-tools' ),
				'description' => __( 'Post content between two sidebar regions. Side, width and order follow the layout settings.', 'liteforge-site-tools' ),
				'categories'  => array( 'columns' ),
				'inserter'    => true,
				'content'     => '<!-- wp:group {"className":"lfst-layout","align":"wide","layout":{"type":"default"}} --><div class="wp-block-group alignwide lfst-layout"><!-- wp:group {"layout":{"type":"default"}} --><div class="wp-block-group"><!-- wp:liteforge/region {"region":"content-before"} /--><!-- wp:post-content /--><!-- wp:liteforge/region {"region":"content-after"} /--></div><!-- /wp:group --><!-- wp:liteforge/region {"region":"sidebar-primary"} /--><!-- wp:liteforge/region {"region":"sidebar-secondary"} /--></div><!-- /wp:group -->',
			)
		);
		register_block_pattern(
			'liteforge/footer-columns',
			array(
				'title'       => __( 'Footer columns', 'liteforge-site-tools' ),
				'description' => __( 'The four footer regions side by side. Empty columns take no space.', 'liteforge-site-tools' ),
				'categories'  => array( 'footer' ),
				'inserter'    => true,
				'content'     => '<!-- wp:group {"className":"lfst-footer-columns","align":"wide","layout":{"type":"default"}} --><div class="wp-block-group alignwide lfst-footer-columns"><!-- wp:liteforge/region {"region":"footer-1"} /--><!-- wp:liteforge/region {"region":"footer-2"} /--><!-- wp:liteforge/region {"region":"footer-3"} /--><!-- wp:liteforge/region {"region":"footer-4"} /--></div><!-- /wp:group -->',
			)
		);
	}

	/**
	 * Registers a widget area per region when the legacy setting is on.
	 *
	 * @return void
	 */
	public function register_widget_areas(): void {
		if ( ! Settings::get( $this->module )['legacyWidgets'] ) {
			return;
		}
		foreach ( self::all() as $slug => $region ) {
			register_sidebar(
				array(
					'id'            => self::sidebar_id( $slug ),
					'name'          => $region['label'],
					'description'   => __( 'Shown instead of the template part with the same name while it contains widgets.', 'liteforge-site-tools' ),
					'before_widget' => '<div id="%1$s" class="widget %2$s">',
					'after_widget'  => '</div>',
					'before_title'  => '<h2 class="widget-title">',
					'after_title'   => '</h2>',
				)
			);
		}
	}

	/**
	 * Widget area identifier for a region.
	 *
	 * @param string $slug Region slug.
	 * @return string
	 */
	public static function sidebar_id( string $slug ): string {
		return 'lfst-' . $slug;
	}

	/**
	 * Which editor's content a region shows.
	 *
	 * @param string $slug Region slug.
	 * @return string One of widgets, part or none.
	 */
	public function source( string $slug ): string {
		if ( Settings::get( $this->module )['legacyWidgets'] && is_active_sidebar( self::sidebar_id( $slug ) ) ) {
			return 'widgets';
		}
		return $this->part( $slug ) ? 'part' : 'none';
	}

	/**
	 * Finds the template part for a region: a part edited or created in the Site Editor, otherwise the theme's file. All
	 * regions are read with one query, because every page asks for most of them.
	 *
	 * @param string $slug Region slug.
	 * @return \WP_Block_Template|null
	 */
	private function part( string $slug ): ?\WP_Block_Template {
		if ( null === $this->parts ) {
			$this->parts = array();
			foreach ( get_block_templates( array( 'slug__in' => array_keys( self::all() ) ), 'wp_template_part' ) as $part ) {
				$this->parts[ $part->slug ] ??= $part;
			}
		}
		return $this->parts[ $slug ] ?? null;
	}

	/**
	 * Renders the region block. Hidden and empty regions produce no markup at all.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_block( array $attributes ): string {
		$slug     = $attributes['region'] ?? '';
		$regions  = self::all();
		$settings = $this->overrides->current();
		if ( ! isset( $regions[ $slug ] ) || empty( $settings['visible'][ $slug ] ) || isset( $this->rendering[ $slug ] ) ) {
			return '';
		}
		$this->rendering[ $slug ] = true;
		$html                     = $this->content( $slug );
		unset( $this->rendering[ $slug ] );
		/**
		 * Filters a region's inner HTML. Return an empty string to collapse the region.
		 *
		 * @param string $html Rendered widgets or template part.
		 * @param string $slug Region slug.
		 */
		$html = (string) apply_filters( 'lfst_region_html', $html, $slug );
		if ( self::is_blank( $html ) ) {
			return '';
		}
		$this->rendered[ $slug ] = true;

		$attrs = array( 'class' => "lfst-region lfst-region-{$slug}" );
		$tag   = 'div';
		if ( in_array( $slug, self::SIDEBARS, true ) ) {
			$tag             = 'aside';
			$opposite        = 'left' === $settings['side'] ? 'right' : 'left';
			$side            = 'sidebar-primary' === $slug ? $settings['side'] : $opposite;
			$attrs['class'] .= " is-sidebar is-side-{$side} is-mobile-{$settings['mobile']}" . ( $settings['sticky'] ? ' is-sticky' : '' );
			$attrs['style']  = '--lfst-sidebar-width:' . $settings['width'];

			$attrs['aria-label'] = $regions[ $slug ]['label'];
		}
		return sprintf( '<%1$s %2$s>%3$s</%1$s>', $tag, get_block_wrapper_attributes( $attrs ), $html );
	}

	/**
	 * Renders the widgets or template part of a region.
	 *
	 * @param string $slug Region slug.
	 * @return string
	 */
	private function content( string $slug ): string {
		$source = $this->source( $slug );
		if ( 'widgets' === $source ) {
			ob_start();
			dynamic_sidebar( self::sidebar_id( $slug ) );
			return (string) ob_get_clean();
		}
		if ( 'part' === $source && '' !== trim( $this->part( $slug )->content ) ) {
			return render_block(
				array(
					'blockName'    => 'core/template-part',
					'attrs'        => array(
						'slug'    => $slug,
						'theme'   => get_stylesheet(),
						'tagName' => 'div',
					),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				)
			);
		}
		return '';
	}

	/**
	 * Whether HTML has nothing to show: no text, media, form control or rule.
	 *
	 * @param string $html Rendered HTML.
	 * @return bool
	 */
	public static function is_blank( string $html ): bool {
		if ( preg_match( '/<(img|picture|svg|video|audio|iframe|canvas|object|embed|input|button|select|textarea|hr|math)\b|background(-image)?\s*:[^;"]*url\(/i', $html ) ) {
			return false;
		}
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '' === preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $text );
	}

	/**
	 * Adds the resolved layout to the body classes. Block templates render before the body tag is printed, so regions
	 * with content are known here.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public function body_class( array $classes ): array {
		$settings  = $this->overrides->current();
		$sidebars  = array_filter( array_intersect_key( $settings['visible'], array_flip( self::SIDEBARS ) ) );
		$classes[] = 'lfst-sidebar-' . ( $sidebars ? $settings['side'] : 'none' );
		if ( $sidebars ) {
			$classes[] = 'lfst-sidebar-mobile-' . $settings['mobile'];
			if ( $settings['sticky'] ) {
				$classes[] = 'lfst-sidebar-sticky';
			}
		}
		foreach ( array_keys( $this->rendered ) as $slug ) {
			$classes[] = 'has-lfst-' . $slug;
		}
		return $classes;
	}

	/**
	 * Describes every region for the settings screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function status(): array {
		$widgets = wp_get_sidebars_widgets();
		$out     = array();
		foreach ( self::all() as $slug => $region ) {
			$part  = $this->part( $slug );
			$out[] = array(
				'slug'    => $slug,
				'label'   => $region['label'],
				'area'    => $region['area'],
				'source'  => $this->source( $slug ),
				'widgets' => count( $widgets[ self::sidebar_id( $slug ) ] ?? array() ),
				'part'    => $part ? array(
					'origin'  => $part->source,
					'empty'   => '' === trim( $part->content ),
					'editUrl' => add_query_arg(
						array(
							'p'      => rawurlencode( '/wp_template_part/' . $part->id ),
							'canvas' => 'edit',
						),
						admin_url( 'site-editor.php' )
					),
				) : null,
			);
		}
		return $out;
	}
}
