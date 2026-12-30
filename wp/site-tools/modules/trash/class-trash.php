<?php
/**
 * Trash module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One bin for everything deleted in WordPress.
 */
final class Trash implements Module {

	private const PAGE = 'lfst-trash';

	/**
	 * Hook suffix of the Trash screen.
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
		return 'trash';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Trash', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Keeps deleted pages, media, categories, menus, comments, plugins, themes and other records so you can restore them.', 'liteforge-site-tools' );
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
				'days'     => array(
					'type'        => 'integer',
					'title'       => __( 'Days to keep deleted items', 'liteforge-site-tools' ),
					'description' => __( 'After this, items are deleted permanently. A shorter time also applies to items already in the trash.', 'liteforge-site-tools' ),
					'default'     => 30,
					'minimum'     => 1,
					'maximum'     => 365,
				),
				'packages' => array(
					'type'        => 'boolean',
					'title'       => __( 'Keep deleted plugins and themes', 'liteforge-site-tools' ),
					'description' => __( 'When this is off, WordPress deletes their files at once and plugins remove their own data.', 'liteforge-site-tools' ),
					'default'     => true,
				),
			),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{days: int, packages: bool}
	 */
	public static function settings(): array {
		return Settings::get( new self() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Bin::register();
		Posts::register();
		Comments::register();
		Terms::register();
		Packages::register();
		Modules::register();
		Rest::register();
		Screens::register();
		add_action( 'admin_menu', array( self::class, 'menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_table' ) );
	}

	/**
	 * Creates the table and schedule.
	 *
	 * @return void
	 */
	public function activate(): void {
		Store::install();
		Bin::schedule();
	}

	/**
	 * Clears the schedule. Items stay in the bin.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Bin::CRON );
		wp_clear_scheduled_hook( Bin::MORE );
	}

	/**
	 * Adds the screen for everyone who can delete content, not only administrators.
	 *
	 * @return void
	 */
	public static function menu(): void {
		self::$screen = (string) add_submenu_page(
			'liteforge-site-tools',
			__( 'Trash', 'liteforge-site-tools' ),
			__( 'Trash', 'liteforge-site-tools' ),
			'edit_posts',
			self::PAGE,
			static function () {
				echo '<div class="wrap"><h1>' . esc_html__( 'Trash', 'liteforge-site-tools' ) . '</h1><div id="lfst-trash"></div></div>';
			}
		);
	}

	/**
	 * Loads the list on its own screen. The settings screen loads the same bundle by its name.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( string $hook ): void {
		if ( '' !== self::$screen && self::$screen === $hook ) {
			Admin::enqueue( 'trash-admin' );
			wp_enqueue_style( 'wp-components' );
		}
	}

	/**
	 * Deletes the table together with its site on a network.
	 *
	 * @param string[] $tables Tables to drop.
	 * @return string[]
	 */
	public static function drop_table( $tables ): array {
		$tables[] = Store::table();
		return $tables;
	}
}
