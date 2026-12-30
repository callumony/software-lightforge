<?php
/**
 * Installs the plugins chosen for this theme through WordPress's own installer.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin status, installation and activation.
 */
final class Plugins {

	/**
	 * Lists the theme's plugins with their current state.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function status(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$out = array();
		foreach ( Manifest::get()['plugins'] ?? array() as $plugin ) {
			$file    = self::file( $plugin['slug'] );
			$data    = $file ? get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false ) : array();
			$version = $data['Version'] ?? '';
			$out[]   = array(
				'slug'       => $plugin['slug'],
				'name'       => $plugin['name'],
				'required'   => ! empty( $plugin['required'] ),
				'purpose'    => $plugin['purpose'] ?? '',
				'source'     => $plugin['source'],
				'installed'  => (bool) $file,
				'active'     => $file && is_plugin_active( $file ),
				'version'    => $version,
				'minVersion' => $plugin['minVersion'] ?? '',
				'outdated'   => $version && ! empty( $plugin['minVersion'] ) && version_compare( $version, $plugin['minVersion'], '<' ),
			);
		}
		return $out;
	}

	/**
	 * Finds the main file of an installed plugin.
	 *
	 * @param string $slug Plugin directory name.
	 * @return string Path relative to the plugins directory, or an empty string.
	 */
	private static function file( string $slug ): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( str_starts_with( $file, $slug . '/' ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Installs a listed plugin if needed and activates it.
	 *
	 * @param string $slug Plugin slug from the manifest.
	 * @return true|\WP_Error
	 */
	public static function ensure( string $slug ) {
		$plugin = null;
		foreach ( Manifest::get()['plugins'] ?? array() as $item ) {
			if ( $item['slug'] === $slug ) {
				$plugin = $item;
			}
		}
		if ( ! $plugin ) {
			return new \WP_Error( 'lftheme_plugin', __( 'That plugin is not part of this theme.', 'lf-theme' ) );
		}
		$file = self::file( $slug );
		if ( ! $file ) {
			if ( ! current_user_can( 'install_plugins' ) ) {
				return new \WP_Error( 'lftheme_plugin_cap', sprintf( /* translators: %s: plugin name */ __( 'Your account cannot install plugins. Ask an administrator to install %s.', 'lf-theme' ), $plugin['name'] ) );
			}
			$result = self::install( $plugin );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			wp_clean_plugins_cache();
			$file = self::file( $slug );
		}
		if ( ! $file ) {
			return new \WP_Error( 'lftheme_plugin', sprintf( /* translators: %s: plugin name */ __( '%s was installed but could not be found.', 'lf-theme' ), $plugin['name'] ) );
		}
		$version = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false )['Version'];
		if ( ! empty( $plugin['minVersion'] ) && version_compare( $version, $plugin['minVersion'], '<' ) ) {
			return new \WP_Error( 'lftheme_plugin_old', sprintf( /* translators: 1: plugin name, 2: required version, 3: installed version */ __( '%1$s must be version %2$s or newer. This site has %3$s. Update it in Plugins, then continue.', 'lf-theme' ), $plugin['name'], $plugin['minVersion'], $version ) );
		}
		if ( ! is_plugin_active( $file ) ) {
			if ( ! current_user_can( 'activate_plugin', $file ) ) {
				return new \WP_Error( 'lftheme_plugin_cap', sprintf( /* translators: %s: plugin name */ __( 'Your account cannot activate %s.', 'lf-theme' ), $plugin['name'] ) );
			}
			$active = activate_plugin( $file );
			if ( is_wp_error( $active ) ) {
				return $active;
			}
		}
		return true;
	}

	/**
	 * Installs from WordPress.org or from a ZIP packaged with the theme.
	 *
	 * @param array<string, mixed> $plugin Manifest entry.
	 * @return true|\WP_Error
	 */
	private static function install( array $plugin ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( 'bundled' === $plugin['source'] ) {
			$content = Manifest::read( $plugin['zip'], $plugin['sha256'] );
			if ( is_wp_error( $content ) ) {
				return $content;
			}
			$package = get_template_directory() . '/' . $plugin['zip'];
		} else {
			$info = plugins_api( 'plugin_information', array( 'slug' => $plugin['slug'], 'fields' => array( 'sections' => false ) ) );
			if ( is_wp_error( $info ) ) {
				return new \WP_Error( 'lftheme_plugin_dir', sprintf( /* translators: 1: plugin name, 2: error */ __( '%1$s could not be downloaded from WordPress.org: %2$s Install it from Plugins, then continue.', 'lf-theme' ), $plugin['name'], $info->get_error_message() ) );
			}
			if ( ! is_object( $info ) || empty( $info->download_link ) ) {
				return new \WP_Error( 'lftheme_plugin_dir', sprintf( /* translators: %s: plugin name */ __( 'WordPress.org did not offer a download for %s. Install it from Plugins, then continue.', 'lf-theme' ), $plugin['name'] ) );
			}
			$package = $info->download_link;
		}
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return $skin->get_errors();
		}
		return $result ? true : new \WP_Error( 'lftheme_plugin', sprintf( /* translators: %s: plugin name */ __( '%s could not be installed. Check that WordPress can write to the plugins folder.', 'lf-theme' ), $plugin['name'] ) );
	}
}
