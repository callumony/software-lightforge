<?php
/**
 * Theme updates module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the theme receive updates from its maker through the update screens of WordPress.
 */
final class Updates implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'updates';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Theme updates', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Installs new versions of this theme through WordPress, checks who made them, and puts the old version back if the site stops working.', 'liteforge-site-tools' );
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
				'source'     => array(
					'type'    => 'string',
					'title'   => __( 'Where updates come from', 'liteforge-site-tools' ),
					'enum'    => array( 'theme', 'manifest', 'github', 'none' ),
					'default' => 'theme',
				),
				'address'    => array(
					'type'      => 'string',
					'title'     => __( 'Address of update.json', 'liteforge-site-tools' ),
					'maxLength' => 500,
					'default'   => '',
				),
				'repository' => array(
					'type'      => 'string',
					'title'     => __( 'GitHub repository', 'liteforge-site-tools' ),
					'maxLength' => 160,
					'default'   => '',
				),
				'scope'      => array(
					'type'    => 'string',
					'title'   => __( 'Versions that install automatically', 'liteforge-site-tools' ),
					'enum'    => array( 'all', 'minor' ),
					'default' => 'all',
				),
			),
		);
	}

	/**
	 * Settings, also before the module is registered.
	 *
	 * @return array{source: string, address: string, repository: string, scope: string}
	 */
	public static function settings(): array {
		return Settings::get( Plugin::module( 'updates' ) ?? new self() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
		if ( ! Theme::is_ours() ) {
			return;
		}
		Checker::register();
		Automatic::register();
		Health::register();
		Installer::register();
		add_action( 'lfst_settings_saved', array( $this, 'saved' ) );
		add_filter( 'lfst_overview_items', array( $this, 'overview' ) );
	}

	/**
	 * Takes the offer out of the update list. WordPress makes a new list without it.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		delete_site_transient( 'update_themes' );
	}

	/**
	 * Checks the source before it is saved.
	 *
	 * @param array|\WP_Error $clean  Settings.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize( $clean, $module ) {
		if ( $module->id() !== $this->id() || is_wp_error( $clean ) ) {
			return $clean;
		}
		$clean['address']    = trim( $clean['address'] );
		$clean['repository'] = trim( $clean['repository'] );
		if ( 'manifest' === $clean['source'] ) {
			$found = Source::parse( $clean['address'] );
			if ( ! $found || 'manifest' !== $found['kind'] ) {
				return new \WP_Error( 'lfst_update_address', __( 'Enter the full address of the update file. It starts with https:// and ends with .json.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
		}
		if ( 'github' === $clean['source'] ) {
			// People often paste the address of the page.
			$found = Source::parse( str_contains( $clean['repository'], '://' ) ? $clean['repository'] : 'https://github.com/' . $clean['repository'] );
			if ( ! $found || 'github' !== $found['kind'] ) {
				return new \WP_Error( 'lfst_update_repository', __( 'Enter the GitHub repository as owner/name.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
			$clean['repository'] = $found['address'];
		}
		return $clean;
	}

	/**
	 * Tells WordPress at once when the source was changed.
	 *
	 * @param string $id Module that was saved.
	 * @return void
	 */
	public function saved( $id ): void {
		if ( $id === $this->id() ) {
			Automatic::prepare();
			Checker::publish();
		}
	}

	/**
	 * Adds a line to the overview.
	 *
	 * @param array[] $items Lines.
	 * @return array[]
	 */
	public function overview( $items ) {
		$state   = Checker::state();
		$release = Checker::available();
		$mode    = Automatic::mode();
		$item    = array(
			'area'  => __( 'Theme updates', 'liteforge-site-tools' ),
			'level' => 'good',
			/* translators: %s: version. */
			'text'  => sprintf( __( 'Version %s is the newest.', 'liteforge-site-tools' ), Theme::version() ),
			'tab'   => $this->id(),
		);
		if ( 'none' === Source::current()['kind'] ) {
			$item['level'] = 'off';
			$item['text']  = __( 'No update address is set, so this theme gets no updates.', 'liteforge-site-tools' );
		} elseif ( $state['last'] && in_array( $state['last']['result'], array( 'restored', 'failed' ), true ) && $release ) {
			$item['level'] = 'problem';
			/* translators: %s: version. */
			$item['text'] = sprintf( __( 'The last update to version %s did not work.', 'liteforge-site-tools' ), $state['last']['to'] ? $state['last']['to'] : $release['version'] );
		} elseif ( $release ) {
			$item['level'] = 'look';
			/* translators: %s: version. */
			$item['text'] = sprintf( 'notify' === $mode ? __( 'Version %s is ready to install.', 'liteforge-site-tools' ) : __( 'Version %s is available.', 'liteforge-site-tools' ), $release['version'] );
		} elseif ( '' !== $state['error'] ) {
			$item['level'] = 'look';
			$item['text']  = __( 'The last look for updates did not work.', 'liteforge-site-tools' );
		} elseif ( ! $state['checked'] ) {
			$item['text'] = __( 'WordPress will look for updates soon.', 'liteforge-site-tools' );
		}
		$items[] = $item;
		return $items;
	}
}
