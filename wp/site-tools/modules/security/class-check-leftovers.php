<?php
/**
 * Lists what is no longer used.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Finds unused plugins and themes, and data that no installed code mentions. It only lists; it never deletes.
 *
 * Names of tables, events and settings are collected before the files are read. Every file then crosses off the names
 * it mentions. What remains was probably left by something that has been removed.
 */
final class Check_Leftovers {

	/**
	 * Settings of widely used plugins. Other plugins mention these names too, so the folder decides.
	 *
	 * @var array<string, array{string, string[]}>
	 */
	private const KNOWN = array(
		'wpseo'         => array( 'Yoast SEO', array( 'wordpress-seo', 'wordpress-seo-premium' ) ),
		'rank_math'     => array( 'Rank Math SEO', array( 'seo-by-rank-math', 'seo-by-rank-math-pro' ) ),
		'rank-math'     => array( 'Rank Math SEO', array( 'seo-by-rank-math', 'seo-by-rank-math-pro' ) ),
		'aioseo_'       => array( 'All in One SEO', array( 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro' ) ),
		'elementor_'    => array( 'Elementor', array( 'elementor' ) ),
		'woocommerce_'  => array( 'WooCommerce', array( 'woocommerce' ) ),
		'wpforms_'      => array( 'WPForms', array( 'wpforms-lite', 'wpforms' ) ),
		'wp_mail_smtp'  => array( 'WP Mail SMTP', array( 'wp-mail-smtp', 'wp-mail-smtp-pro' ) ),
		'updraft_'      => array( 'UpdraftPlus', array( 'updraftplus' ) ),
		'litespeed.'    => array( 'LiteSpeed Cache', array( 'litespeed-cache' ) ),
		'ninja_forms_'  => array( 'Ninja Forms', array( 'ninja-forms' ) ),
		'monsterinsights_' => array( 'MonsterInsights', array( 'google-analytics-for-wordpress', 'google-analytics-premium' ) ),
		'revslider'     => array( 'Slider Revolution', array( 'revslider' ) ),
		'wordfence'     => array( 'Wordfence', array( 'wordfence' ) ),
		'itsec'         => array( 'Solid Security', array( 'better-wp-security', 'ithemes-security-pro' ) ),
	);

	/**
	 * Names to look for while files are read.
	 *
	 * @return array<string, string> Text to look for, keyed by kind and full name.
	 */
	public static function candidates(): array {
		global $wpdb;
		$names = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- WordPress has no function that lists every table or setting.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		foreach ( array_diff( $tables, $wpdb->tables( 'all' ) ) as $table ) {
			$name = substr( $table, strlen( $wpdb->prefix ) );
			// On a network, the main site's prefix also matches the tables of the other sites.
			if ( ! preg_match( '~^\d+_~', $name ) && strlen( $name ) > 3 ) {
				$names[ 'table:' . $table ] = $name;
			}
		}
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( ! has_action( $hook ) && strlen( $hook ) > 3 ) {
					$names[ 'event:' . $hook ] = $hook;
				}
			}
		}
		$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_id LIMIT 5000", $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', $wpdb->esc_like( 'theme_mods_' ) . '%' ) );
		// phpcs:enable
		foreach ( $options as $option ) {
			$prefix = preg_match( '~^_*[A-Za-z0-9]{2,}[_.:-]~', $option, $m ) ? $m[0] : $option;
			if ( strlen( $prefix ) > 3 && $wpdb->prefix . 'user_roles' !== $option && count( $names ) < 300 ) {
				$names[ 'options:' . $prefix ] = $prefix;
			}
		}
		return $names;
	}

	/**
	 * Crosses off the names a file mentions.
	 *
	 * @param Scan   $scan    Scan.
	 * @param string $content Source of a PHP file.
	 * @return void
	 */
	public static function mark( Scan $scan, string $content ): void {
		if ( '' === $content ) {
			return;
		}
		foreach ( $scan->notes['names'] ?? array() as $key => $name ) {
			if ( str_contains( $content, $name ) ) {
				unset( $scan->notes['names'][ $key ] );
			}
		}
	}

	/**
	 * Runs the check in one go.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		unset( $clock );
		self::packages( $scan );
		self::known_settings( $scan );
		foreach ( $scan->notes['names'] ?? array() as $key => $name ) {
			list( $kind, $full ) = explode( ':', (string) $key, 2 );
			if ( 'options' === $kind ) {
				$scan->add( 'left_settings', 'options:' . $full, array( 'count' => self::count_settings( $full ) ) );
			} else {
				$scan->add( 'table' === $kind ? 'left_table' : 'left_event', $kind . ':' . $full );
			}
		}
		foreach ( $scan->notes['gone'] ?? array() as $code => $names ) {
			foreach ( $names as $name => $posts ) {
				$scan->add( $code, 'name:' . $name, array( 'posts' => $posts ) );
			}
		}
		$scan->check( 'leftovers', 'checked', 'leftovers_read' );
		return true;
	}

	/**
	 * Plugins and themes that are installed and not in use.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function packages( Scan $scan ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( get_plugins() as $file => $plugin ) {
			if ( ! is_plugin_active( $file ) ) {
				$scan->add( 'unused_plugin', 'plugin:' . $file, array( 'name' => $plugin['Name'] ) );
			}
		}
		$themes = wp_get_themes();
		foreach ( $themes as $slug => $theme ) {
			if ( ! in_array( $slug, array( get_template(), get_stylesheet() ), true ) ) {
				$scan->add( 'unused_theme', 'theme:' . $slug, array( 'name' => (string) $theme->get( 'Name' ) ) );
			}
		}
		foreach ( self::theme_settings() as $slug ) {
			if ( ! isset( $themes[ $slug ] ) ) {
				$scan->add( 'left_theme_settings', 'option:theme_mods_' . $slug );
			}
		}
	}

	/**
	 * Themes that have saved settings.
	 *
	 * @return string[]
	 */
	private static function theme_settings(): array {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 100", $wpdb->esc_like( 'theme_mods_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( static fn( $n ) => substr( $n, 11 ), $names );
	}

	/**
	 * Settings of well-known plugins whose folder is gone.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function known_settings( Scan $scan ): void {
		foreach ( self::KNOWN as $prefix => list( $name, $folders ) ) {
			foreach ( $folders as $folder ) {
				if ( is_dir( WP_PLUGIN_DIR . '/' . $folder ) || is_dir( WPMU_PLUGIN_DIR . '/' . $folder ) ) {
					continue 2;
				}
			}
			$count = self::count_settings( $prefix );
			if ( $count ) {
				unset( $scan->notes['names'][ 'options:' . $prefix ] );
				$scan->add(
					'left_settings_known',
					'options:' . $prefix,
					array(
						'count' => $count,
						'name'  => $name,
					)
				);
			}
		}
	}

	/**
	 * Number of settings that start with a name.
	 *
	 * @param string $prefix Start of the name.
	 * @return int
	 */
	private static function count_settings( string $prefix ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
