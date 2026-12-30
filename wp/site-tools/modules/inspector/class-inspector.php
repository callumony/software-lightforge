<?php
/**
 * The inspector feature.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Shows an administrator where a part of a page comes from. Nobody else gets a mark, a script or different HTML.
 */
final class Inspector implements Module {

	/**
	 * Report of the page being rendered.
	 *
	 * @var Report|null
	 */
	private ?Report $report = null;

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'inspector';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Find where this lives', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Adds “Inspect” to the admin bar while you look at the site. Point at any part of a page to see where it is stored, which plugin or theme makes it, and where to edit it.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. There is nothing to set.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_bar_menu', array( Access::class, 'admin_bar' ), 90 );
		add_action( 'admin_post_' . Access::ACTION, array( Access::class, 'handle' ) );
		add_action( 'template_redirect', array( $this, 'start' ), PHP_INT_MIN );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
	}

	/**
	 * Starts recording when the person looking at the page switched inspecting on.
	 *
	 * @return void
	 */
	public function start(): void {
		if ( is_feed() || is_embed() || is_robots() || is_favicon() || is_trackback() || is_customize_preview() || wp_doing_ajax() || wp_is_json_request() || ! Access::is_on() ) {
			return;
		}
		// Page caches read this constant. Its name is a convention shared by those plugins.
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		}
		$owners       = new Owners();
		$sources      = new Sources( $owners );
		$types        = new Types( $owners );
		$recorder     = new Recorder( $owners, $sources, $types );
		$hooks        = new Hooks( $recorder, $owners );
		$this->report = new Report( $owners, $sources, $types, $recorder );
		$recorder->register();
		$hooks->watch( 'wp_body_open' );
		$hooks->watch( 'wp_footer' );
		add_action( 'wp_footer', array( $this, 'print_script' ), PHP_INT_MAX );
	}

	/**
	 * Prints the script at the very end of the page. It is not deferred: scripts of interactive blocks run after the page
	 * has loaded and remove comments, so the marks have to be read before that.
	 *
	 * @return void
	 */
	public function print_script(): void {
		if ( ! $this->report ) {
			return;
		}
		$asset = require LFST_DIR . 'build/inspector-view/view.asset.php';
		wp_enqueue_script( 'lfst-inspector', LFST_URL . 'build/inspector-view/view.js', $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( 'lfst-inspector', 'liteforge-site-tools' );
		wp_add_inline_script( 'lfst-inspector', 'window.lfstInspector=' . wp_json_encode( $this->report->data(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . ';', 'before' );
		wp_print_scripts( 'lfst-inspector' );
	}

	/**
	 * Loads the script that selects a block when an editor was opened from the inspector.
	 *
	 * @return void
	 */
	public function editor_assets(): void {
		if ( filter_has_var( INPUT_GET, 'lfst_block' ) && Access::allowed() ) {
			Admin::enqueue( 'inspector-editor' );
		}
	}

	/**
	 * Gives the settings screen the address that opens the site with inspecting on.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		wp_add_inline_script( 'lfst-inspector-admin', 'window.lfstInspectorAdmin=' . wp_json_encode( array( 'start' => Access::url( true, home_url( '/' ) ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}
}
