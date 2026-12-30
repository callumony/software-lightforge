<?php
/**
 * Private library module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Files, folders and pages that only administrators can open.
 */
final class Library implements Module {

	/** Address of the screen. */
	private const PAGE = 'lfst-library';

	/**
	 * Hook name of the screen.
	 *
	 * @var string
	 */
	private static string $screen = '';

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'library';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Private library', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Keeps files, folders, ZIP files and web pages for administrators only, and shows them as cards like a course catalogue.', 'liteforge-site-tools' );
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
				'maxFileMb'  => array(
					'type'        => 'integer',
					'title'       => __( 'Largest file, in MB', 'liteforge-site-tools' ),
					'description' => __( 'Files are sent in small parts, so this can be higher than the upload limit of your host.', 'liteforge-site-tools' ),
					'default'     => 1024,
					'minimum'     => 1,
					'maximum'     => 51200,
				),
				'maxTotalMb' => array(
					'type'        => 'integer',
					'title'       => __( 'Space for the whole library, in MB', 'liteforge-site-tools' ),
					'description' => __( 'Uploads stop when the library reaches this size. Use 0 for no limit. A full hosting plan can stop the whole site from working, so set a limit if your plan is small.', 'liteforge-site-tools' ),
					'default'     => 0,
					'minimum'     => 0,
					'maximum'     => 10485760,
				),
			),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{maxFileMb: int, maxTotalMb: int}
	 */
	public static function settings(): array {
		$module = Plugin::module( 'library' );
		$values = $module ? Settings::get( $module ) : array();
		return array(
			'maxFileMb'  => max( 1, (int) ( $values['maxFileMb'] ?? 1024 ) ),
			'maxTotalMb' => max( 0, (int) ( $values['maxTotalMb'] ?? 0 ) ),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Bin::register();
		Delivery::register();
		Rest::register();
		add_action( 'admin_menu', array( self::class, 'menu' ), 25 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'deleted_user', array( Progress::class, 'forget_user' ) );
		add_filter( 'wpmu_drop_tables', array( Tables::class, 'drop' ) );
	}

	/**
	 * Creates the tables.
	 *
	 * @return void
	 */
	public function activate(): void {
		Tables::install();
	}

	/**
	 * Adds the screen.
	 *
	 * @return void
	 */
	public static function menu(): void {
		self::$screen = (string) add_submenu_page(
			'liteforge-site-tools',
			__( 'Library', 'liteforge-site-tools' ),
			__( 'Library', 'liteforge-site-tools' ),
			Access::capability(),
			self::PAGE,
			static function () {
				echo '<div class="wrap"><h1>' . esc_html__( 'Library', 'liteforge-site-tools' ) . '</h1><div id="lfst-library"></div></div>';
			}
		);
	}

	/**
	 * Loads the screen.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( string $hook ): void {
		if ( '' !== self::$screen && self::$screen === $hook ) {
			Admin::enqueue( 'library-screen' );
			wp_enqueue_style( 'wp-components' );
		}
	}
}
