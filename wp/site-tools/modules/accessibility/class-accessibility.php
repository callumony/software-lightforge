<?php
/**
 * Accessibility module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Finds barriers for people with a disability, keeps track of the checks by hand and repairs a few things on every page.
 */
final class Accessibility implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'accessibility';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Accessibility', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Checks pages for things that shut out people with a disability, lists what you have to check by hand, and writes a draft of an accessibility statement.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$flag = static fn( string $title, string $description ): array => array(
			'type'        => 'boolean',
			'title'       => $title,
			'description' => $description,
			'default'     => false,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'fix_focus'     => $flag( __( 'Show which link or button is selected', 'liteforge-site-tools' ), __( 'For people who move through the page with the Tab key. Adds a black and white outline to the selected link, button or field when the design has removed the outline. People who use a mouse see no difference on links and buttons. If the design marks the selection in another way, both show.', 'liteforge-site-tools' ) ),
				'fix_motion'    => $flag( __( 'Respect “reduce motion”', 'liteforge-site-tools' ), __( 'Visitors who have asked their device for less movement get no animations, and videos do not start by themselves. Everyone else sees the site as before.', 'liteforge-site-tools' ) ),
				'fix_skip_link' => $flag( __( 'Add a link that skips to the content', 'liteforge-site-tools' ), __( 'It appears when somebody presses Tab at the top of a page. WordPress adds this link to most block themes. This one is added only to pages that have none.', 'liteforge-site-tools' ) ),
				'fix_new_tab'   => $flag( __( 'Warn before a link opens a new tab', 'liteforge-site-tools' ), __( 'Adds a small arrow to these links, and the words “opens in a new tab” for screen readers. Links around pictures and icons get only the words.', 'liteforge-site-tools' ) ),
				'tools'         => $flag( __( 'Offer display options to visitors', 'liteforge-site-tools' ), __( 'Adds a button to the corner of every page. Visitors can enlarge text, add space between lines, strengthen contrast, underline links, highlight the selection, stop movement and hide pictures. Their choices stay in their own browser. This does not make your site meet accessibility rules or laws, and it does not repair problems in your pages. Most people who need such help already have it on their device. Fix the problems under “Check pages” first. Strong contrast replaces your colours, and largest text can make a tightly built page look crowded, so try the options before you leave this on.', 'liteforge-site-tools' ) ),
				'tools_corner'  => array(
					'type'        => 'string',
					'title'       => __( 'Corner for the display options', 'liteforge-site-tools' ),
					'description' => __( 'Choose the corner that is free. A chat button or the translate menu may use the other one.', 'liteforge-site-tools' ),
					'enum'        => array( 'end', 'start' ),
					'enumNames'   => array( __( 'Bottom right (left in languages that run from right to left)', 'liteforge-site-tools' ), __( 'Bottom left (right in languages that run from right to left)', 'liteforge-site-tools' ) ),
					'default'     => 'end',
				),
			),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{fix_focus: bool, fix_motion: bool, fix_skip_link: bool, fix_new_tab: bool, tools: bool, tools_corner: string}
	 */
	public static function settings(): array {
		$module = Plugin::module( 'accessibility' );
		return Settings::get( $module instanceof self ? $module : new self() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Frame::register();
		Fixes::register();
		// Settings have translated texts, which WordPress loads from init on.
		add_action( 'init', array( Display::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'deleted_post', array( Results::class, 'forget' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
		add_filter( 'lfst_overview_items', array( $this, 'overview' ) );
	}

	/**
	 * Creates the results table.
	 *
	 * @return void
	 */
	public function activate(): void {
		Results::install();
	}

	/**
	 * Supplies data to the settings panel.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		$asset     = require LFST_DIR . 'build/accessibility-axe/view.asset.php';
		$standards = array();
		foreach ( Statement::standards() as $value => $label ) {
			$standards[] = compact( 'value', 'label' );
		}
		$data = array(
			'axe'       => add_query_arg( 'ver', $asset['version'], LFST_URL . 'build/accessibility-axe/view.js' ),
			'standards' => $standards,
		);
		wp_add_inline_script( 'lfst-accessibility-admin', 'window.lfstAccessibility = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Adds a line about open problems to the overview.
	 *
	 * @param array $items Lines.
	 * @return array
	 */
	public function overview( $items ): array {
		$items   = (array) $items;
		$results = Results::summary();
		$manual  = Manual::summary();
		$failing = $results['failing'];
		$fails   = count( $manual['limits'] );
		$waiting = $results['total'] - $results['checked'] + $results['stale'];
		$texts   = array();
		$level   = 'good';
		if ( $failing ) {
			/* translators: %d: number of pages. */
			$texts[] = sprintf( _n( '%d page has open problems.', '%d pages have open problems.', $failing, 'liteforge-site-tools' ), $failing );
			$level   = 'problem';
		}
		if ( $fails ) {
			/* translators: %d: number of checks. */
			$texts[] = sprintf( _n( '%d check by hand has failed.', '%d checks by hand have failed.', $fails, 'liteforge-site-tools' ), $fails );
			$level   = 'problem';
		}
		if ( ! $results['checked'] ) {
			$texts[] = __( 'No page has been checked yet.', 'liteforge-site-tools' );
			$level   = 'good' === $level ? 'look' : $level;
		} elseif ( $waiting > 0 ) {
			/* translators: %d: number of pages. */
			$texts[] = sprintf( _n( '%d page has no check that is up to date.', '%d pages have no check that is up to date.', $waiting, 'liteforge-site-tools' ), $waiting );
			$level   = 'good' === $level ? 'look' : $level;
		}
		$open = $manual['total'] - $manual['done'];
		if ( 'good' === $level && $open ) {
			/* translators: %d: number of checks. */
			$texts[] = sprintf( _n( 'The automatic checks found no open problem. %d check by hand is left.', 'The automatic checks found no open problem. %d checks by hand are left.', $open, 'liteforge-site-tools' ), $open );
			$level   = 'look';
		}
		$items[] = array(
			'area'  => __( 'Accessibility', 'liteforge-site-tools' ),
			'level' => $level,
			'text'  => $texts ? implode( ' ', $texts ) : __( 'No open problems are recorded. This does not prove that everyone can use the site.', 'liteforge-site-tools' ),
			'tab'   => 'accessibility',
			'url'   => '',
		);
		return $items;
	}
}
