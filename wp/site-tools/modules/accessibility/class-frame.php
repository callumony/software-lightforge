<?php
/**
 * View of a page for the checker.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Shows a published page to the checker as a visitor sees it: signed out and without the toolbar. It also marks which
 * block, template part or menu each element comes from, so that a problem can link to the right editor.
 */
final class Frame {

	private const ARG    = 'lfst_accessibility';
	private const ACTION = 'lfst_accessibility_frame';

	/**
	 * Whether this request comes from the checker.
	 *
	 * @var bool
	 */
	private static bool $active = false;

	/**
	 * Address that opens a page for the checker. It works only for the current administrator and for a limited time.
	 *
	 * @param string $url Page.
	 * @return string
	 */
	public static function address( string $url ): string {
		return add_query_arg( self::ARG, wp_create_nonce( self::ACTION ), $url );
	}

	/**
	 * Whether this request comes from the checker.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::$active;
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'start' ), 0 );
	}

	/**
	 * Prepares the request when an administrator's checker asks for the page.
	 *
	 * @return void
	 */
	public static function start(): void {
		$nonce = isset( $_GET[ self::ARG ] ) && is_string( $_GET[ self::ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::ARG ] ) ) : '';
		if ( '' === $nonce || is_admin() || ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return;
		}
		self::$active = true;
		if ( ! defined( 'IFRAME_REQUEST' ) ) {
			// WordPress leaves the toolbar out of requests for a frame.
			define( 'IFRAME_REQUEST', true );
		}
		// From here on the page is what a visitor gets, without links and notices for administrators.
		wp_set_current_user( 0 );
		nocache_headers();
		add_action( 'wp_head', array( self::class, 'describe' ), 0 );
		add_filter( 'render_block', array( self::class, 'mark' ), 99, 3 );
		/**
		 * Fires when a page is opened by the accessibility checker, before it is drawn. Code that counts visits can stop itself here.
		 */
		do_action( 'lfst_accessibility_frame' );
	}

	/**
	 * Tells the checker which page this is and in which state.
	 *
	 * @return void
	 */
	public static function describe(): void {
		global $_wp_current_template_id;
		$target = -1;
		if ( is_front_page() && is_home() ) {
			$target = 0;
		} elseif ( is_singular() || is_home() ) {
			$target = get_queried_object_id();
		}
		$about = array(
			'target'   => $target,
			'page'     => $target < 0 ? '' : Pages::page_stamp( $target ),
			'design'   => Pages::design_stamp(),
			'template' => is_string( $_wp_current_template_id ) ? $_wp_current_template_id : '',
		);
		echo '<meta name="lfst-accessibility" content="' . esc_attr( (string) wp_json_encode( $about ) ) . "\">\n";
	}

	/**
	 * Marks the first element of a block with the block's name, and the wrapper of content, template parts and menus
	 * with what they are. Attributes and comments do not change the layout.
	 *
	 * @param string    $html     Block content.
	 * @param array     $block    Parsed block.
	 * @param \WP_Block $instance Block.
	 * @return string
	 */
	public static function mark( $html, $block, $instance = null ) {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( '' === $name || '' === trim( (string) $html ) ) {
			return $html;
		}
		$attributes = (array) ( $block['attrs'] ?? array() );
		if ( 'core/block' === $name ) {
			$ref = (int) ( $attributes['ref'] ?? 0 );
			return $ref ? "<!--lfst-pattern:{$ref}-->{$html}<!--/lfst-pattern-->" : $html;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		do {
			if ( ! $tags->next_tag() ) {
				return $html;
			}
		} while ( in_array( $tags->get_tag(), array( 'STYLE', 'SCRIPT', 'LINK' ), true ) );
		if ( null === $tags->get_attribute( 'data-lfst-block' ) ) {
			$tags->set_attribute( 'data-lfst-block', $name );
		}
		if ( 'core/post-content' === $name ) {
			$tags->set_attribute( 'data-lfst-place', 'content:' . (int) ( $instance->context['postId'] ?? get_the_ID() ) );
		} elseif ( 'core/template-part' === $name && ! empty( $attributes['slug'] ) ) {
			$tags->set_attribute( 'data-lfst-place', 'part:' . ( $attributes['theme'] ?? get_stylesheet() ) . '//' . $attributes['slug'] );
		} elseif ( 'core/navigation' === $name && ! empty( $attributes['ref'] ) ) {
			$tags->set_attribute( 'data-lfst-place', 'menu:' . (int) $attributes['ref'] );
		}
		return $tags->get_updated_html();
	}
}
