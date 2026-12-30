<?php
/**
 * Mega menu module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MegaMenu;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds dropdown and panel menu items to the core Navigation block.
 */
final class Mega_Menu implements Module {

	private const ITEM = 'liteforge/mega-menu-item';

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'mega-menu';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Mega menu', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Adds menu items with a dropdown or a wide panel of blocks. To insert one, select a link inside a Navigation block, open the block inserter and search for “menu”.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'openOnHover' => array(
					'type'        => 'boolean',
					'default'     => true,
					'title'       => __( 'Open panels when the mouse rests on a menu item', 'liteforge-site-tools' ),
					'description' => __( 'Applies to mouse users only. Touch and keyboard always use the arrow button. A Navigation block set to open submenus on click ignores this setting.', 'liteforge-site-tools' ),
				),
				'hoverDelay'  => array(
					'type'        => 'integer',
					'default'     => 120,
					'minimum'     => 0,
					'maximum'     => 1000,
					'title'       => __( 'Hover delay in milliseconds', 'liteforge-site-tools' ),
					'description' => __( 'How long the mouse must rest before a panel opens.', 'liteforge-site-tools' ),
				),
			),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'block_type_metadata', array( $this, 'allow_in_navigation' ) );
		add_action( 'init', array( $this, 'register_blocks' ) );
	}

	/**
	 * Lets the Navigation block accept mega menu items. The editor bundle does the same for the client-side definition.
	 *
	 * @param array<string, mixed> $metadata Block metadata read from block.json.
	 * @return array<string, mixed>
	 */
	public function allow_in_navigation( array $metadata ): array {
		if ( 'core/navigation' === ( $metadata['name'] ?? '' ) && is_array( $metadata['allowedBlocks'] ?? null ) ) {
			$metadata['allowedBlocks'][] = self::ITEM;
		}
		return $metadata;
	}

	/**
	 * Registers both blocks. Their scripts and styles load only on pages that render them.
	 *
	 * @return void
	 */
	public function register_blocks(): void {
		register_block_type( LFST_DIR . 'build/mega-menu-item', array( 'render_callback' => array( $this, 'render_item' ) ) );
		register_block_type( LFST_DIR . 'build/mega-menu-links', array( 'render_callback' => array( $this, 'render_links' ) ) );
	}

	/**
	 * Renders a menu item with its disclosure button and panel.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Rendered inner blocks.
	 * @param \WP_Block            $block      Block instance, with context from the Navigation block.
	 * @return string
	 */
	public function render_item( array $attributes, string $content, \WP_Block $block ): string {
		$label = wp_kses_post( $attributes['label'] );
		$name  = trim( wp_strip_all_tags( $label ) );
		$url   = esc_url( $attributes['url'] );
		$panel = trim( $content );
		if ( '' === $name || ( '' === $url && '' === $panel ) ) {
			return '';
		}

		$label_html = '<span class="wp-block-navigation-item__label">' . $label . '</span>';
		$link       = '';
		$current    = '' !== $url && $this->is_current( $attributes['url'] );
		if ( '' !== $url ) {
			$link = sprintf(
				'<a class="wp-block-navigation-item__content lfst-mega__link" href="%1$s"%2$s%3$s>%4$s</a>',
				$url,
				$current ? ' aria-current="page"' : '',
				$attributes['opensInNewTab'] ? ' target="_blank" rel="noopener"' : '',
				$label_html
			);
		}

		$classes = array( 'wp-block-navigation-item', 'lfst-mega' );
		if ( $current ) {
			$classes[] = 'current-menu-item';
		}
		if ( '' === $panel ) {
			return sprintf( '<li %1$s><div class="lfst-mega__bar">%2$s</div></li>', get_block_wrapper_attributes( array( 'class' => implode( ' ', $classes ) ) ), $link );
		}

		$is_panel  = 'panel' === $attributes['mode'];
		$classes[] = $is_panel ? 'is-mode-panel' : 'is-mode-dropdown';
		if ( $is_panel ) {
			$classes[] = 'is-width-' . $attributes['panelWidth'];
		}
		$wrapper = array(
			'class'           => implode( ' ', $classes ),
			'data-lfst-align' => $attributes['panelAlign'],
		);
		$options = Settings::get( $this );
		if ( $options['openOnHover'] && 'click' !== ( $block->context['submenuVisibility'] ?? 'hover' ) ) {
			$wrapper['data-lfst-hover'] = (string) $options['hoverDelay'];
		}

		$id     = wp_unique_id( 'lfst-mega-' );
		$icon   = '<svg class="lfst-mega__icon" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false"><path d="M1.5 4 6 8l4.5-4" stroke="currentColor" stroke-width="1.5"/></svg>';
		$button = '' !== $url
			/* translators: %s: Menu item label. */
			? sprintf( '<button type="button" class="lfst-mega__toggle" aria-expanded="false" aria-controls="%1$s" aria-label="%2$s">%3$s</button>', $id, esc_attr( sprintf( __( '%s submenu', 'liteforge-site-tools' ), $name ) ), $icon )
			: sprintf( '<button type="button" class="wp-block-navigation-item__content lfst-mega__toggle has-label" aria-expanded="false" aria-controls="%1$s">%2$s%3$s</button>', $id, $label_html, $icon );

		return sprintf(
			'<li %1$s><div class="lfst-mega__bar">%2$s%3$s</div><div id="%4$s" class="%5$s" style="%6$s">%7$s</div></li>',
			get_block_wrapper_attributes( $wrapper ),
			$link,
			$button,
			$id,
			esc_attr( implode( ' ', array_merge( array( 'lfst-mega__panel' ), $this->color_classes( $block->context ) ) ) ),
			esc_attr( $this->panel_style( $attributes, $block->context ) ),
			$panel
		);
	}

	/**
	 * Renders the link list used inside panels.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Rendered navigation links.
	 * @return string
	 */
	public function render_links( array $attributes, string $content ): string {
		$content = trim( $content );
		return '' === $content ? '' : sprintf( '<ul %1$s>%2$s</ul>', get_block_wrapper_attributes( array( 'class' => 'lfst-mega-links' ) ), $content );
	}

	/**
	 * Whether a URL points to the page being viewed.
	 *
	 * @param string $url Link target.
	 * @return bool
	 */
	private function is_current( string $url ): bool {
		if ( is_front_page() ) {
			$here = home_url( '/' );
		} elseif ( is_singular() ) {
			$here = (string) get_permalink( get_queried_object_id() );
		} else {
			return false;
		}
		$url = str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ? home_url( $url ) : $url;
		return untrailingslashit( $url ) === untrailingslashit( $here );
	}

	/**
	 * Preset colour classes taken from the Navigation block's submenu colours.
	 *
	 * @param array<string, mixed> $context Block context.
	 * @return string[]
	 */
	private function color_classes( array $context ): array {
		$classes = array();
		if ( ! empty( $context['overlayTextColor'] ) ) {
			$classes[] = 'has-text-color has-' . _wp_to_kebab_case( $context['overlayTextColor'] ) . '-color';
		}
		if ( ! empty( $context['overlayBackgroundColor'] ) ) {
			$classes[] = 'has-background has-' . _wp_to_kebab_case( $context['overlayBackgroundColor'] ) . '-background-color';
		}
		return $classes;
	}

	/**
	 * Inline style for a panel: column count, custom width and custom submenu colours.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param array<string, mixed> $context    Block context.
	 * @return string
	 */
	private function panel_style( array $attributes, array $context ): string {
		$style = '--lfst-mm-columns:' . ( 'panel' === $attributes['mode'] ? max( 1, min( 6, (int) $attributes['columns'] ) ) : 1 );
		if ( 'panel' === $attributes['mode'] && 'custom' === $attributes['panelWidth'] && preg_match( '/^\d{1,4}(\.\d+)?(px|rem|em|vw|%)$/', $attributes['customWidth'] ) ) {
			$style .= ';--lfst-mm-width:' . str_replace( '%', 'vw', $attributes['customWidth'] );
		}
		$colors = array(
			'customOverlayTextColor'       => 'color',
			'customOverlayBackgroundColor' => 'background-color',
		);
		foreach ( $colors as $key => $property ) {
			if ( ! empty( $context[ $key ] ) && is_string( $context[ $key ] ) ) {
				$safe   = safecss_filter_attr( $property . ':' . $context[ $key ] );
				$style .= $safe ? ';' . $safe : '';
			}
		}
		return $style;
	}
}

return new Mega_Menu();
