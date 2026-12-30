<?php
/**
 * Fixes for the whole site.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Small repairs on every page. Each one has its own switch and changes nothing in the content.
 */
final class Fixes {

	/** Placeholder at the start of the page for the link that skips to the content. */
	private const SKIP_MARK = '<!--lfst-skip-link-->';

	/** The outline is black between two white rings, so it stands out on every background. */
	private const FOCUS_CSS = ':root [data-lfst-outline][data-lfst-outline][data-lfst-outline]{outline:2px solid #000!important;outline-offset:2px!important;box-shadow:0 0 0 6px #fff!important}';

	private const MOTION_CSS = '@media (prefers-reduced-motion:reduce){*,::before,::after{animation-duration:.01ms!important;animation-delay:0s!important;animation-iteration-count:1!important;transition-duration:.01ms!important;transition-delay:0s!important;scroll-behavior:auto!important}}';

	private const SKIP_CSS = '.lfst-skip-link{position:absolute;inset-block-start:-100vh;inset-inline-start:8px;z-index:100000;padding:12px 20px;background:#fff;color:#000;font-size:1rem;text-decoration:underline}.lfst-skip-link:focus{position:fixed;inset-block-start:8px;outline:2px solid #000;outline-offset:2px;box-shadow:0 0 0 6px #fff}';

	private const TAB_CSS = '.lfst-new-tab-text{position:absolute;width:1px;height:1px;margin:-1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}.lfst-new-tab-sign{margin-inline-start:.2em}';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'template_redirect', array( self::class, 'start_skip_link' ) );
	}

	/**
	 * Loads what the chosen fixes need. Nothing is loaded when none is switched on.
	 *
	 * @return void
	 */
	public static function assets(): void {
		$settings = Accessibility::settings();
		$css      = ( $settings['fix_focus'] ? self::FOCUS_CSS : '' ) . ( $settings['fix_motion'] ? self::MOTION_CSS : '' ) . ( $settings['fix_skip_link'] ? self::SKIP_CSS : '' ) . ( $settings['fix_new_tab'] ? self::TAB_CSS : '' );
		if ( '' === $css ) {
			return;
		}
		$asset = require LFST_DIR . 'build/accessibility-fixes/view.asset.php';
		wp_register_style( 'lfst-accessibility-fixes', false, array(), $asset['version'] );
		wp_enqueue_style( 'lfst-accessibility-fixes' );
		wp_add_inline_style( 'lfst-accessibility-fixes', $css );
		if ( ! $settings['fix_focus'] && ! $settings['fix_motion'] && ! $settings['fix_new_tab'] ) {
			return;
		}
		wp_enqueue_script(
			'lfst-accessibility-fixes',
			LFST_URL . 'build/accessibility-fixes/view.js',
			array(),
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$data = array(
			'focus'  => (bool) $settings['fix_focus'],
			'motion' => (bool) $settings['fix_motion'],
			'newTab' => $settings['fix_new_tab'] ? __( '(opens in a new tab)', 'liteforge-site-tools' ) : '',
		);
		wp_add_inline_script( 'lfst-accessibility-fixes', 'window.lfstAccessibilityFixes = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Prepares the link that skips to the content. Whether the page has one already is known only when it is complete.
	 *
	 * @return void
	 */
	public static function start_skip_link(): void {
		if ( Accessibility::settings()['fix_skip_link'] ) {
			add_action( 'wp_body_open', array( self::class, 'mark_start' ), 0 );
			add_filter( 'wp_template_enhancement_output_buffer', array( self::class, 'skip_link' ) );
		}
	}

	/**
	 * Marks the start of the page.
	 *
	 * @return void
	 */
	public static function mark_start(): void {
		echo self::SKIP_MARK; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed comment.
	}

	/**
	 * Puts the link at the start of the page, unless WordPress, the theme or a plugin has printed one.
	 *
	 * @param string $html Whole page.
	 * @return string
	 */
	public static function skip_link( $html ) {
		$html = (string) $html;
		if ( ! str_contains( $html, self::SKIP_MARK ) ) {
			return $html;
		}
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$read  = static fn( string $name ): string => is_string( $tags->get_attribute( $name ) ) ? $tags->get_attribute( $name ) : '';
		$first = true;
		$id    = '';
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'A' === $tag ) {
				// A skip link leads to a place on the same page. It is the first link, or it is named after what it does.
				$is_inside = strlen( $read( 'href' ) ) > 1 && str_starts_with( $read( 'href' ), '#' );
				if ( $is_inside && ( $first || str_contains( strtolower( $read( 'class' ) . ' ' . $read( 'id' ) ), 'skip' ) ) ) {
					$id = '';
					break;
				}
				$first = false;
			}
			if ( 'MAIN' === $tag || 'main' === strtolower( $read( 'role' ) ) ) {
				$id = $read( 'id' );
				if ( '' === $id ) {
					$id = 'lfst-content';
					$tags->set_attribute( 'id', $id );
					$html = $tags->get_updated_html();
				}
				break;
			}
		}
		// Without a marked content area there is no place to skip to.
		$link = '' === $id ? '' : '<a class="lfst-skip-link" href="' . esc_url( '#' . $id ) . '">' . esc_html__( 'Skip to content', 'liteforge-site-tools' ) . '</a>';
		return str_replace( self::SKIP_MARK, $link, $html );
	}
}
