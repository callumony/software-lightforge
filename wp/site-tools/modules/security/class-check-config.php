<?php
/**
 * Looks for weak spots in how the site is set up.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Uses only what WordPress already knows and what this site answers to itself.
 */
final class Check_Config {

	private const STEPS = array( 'updates', 'neglected', 'settings', 'accounts', 'php', 'pages', 'listing', 'autoload', 'list_files', 'files' );

	// End of security fixes from php.net/supported-versions.
	private const PHP_ENDS = array(
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
		'8.5' => '2029-12-31',
	);

	// About three major versions of WordPress are released each year.
	private const TWO_YEARS = 6;

	private const RISKY = '/^\.env(\..+)?$|\.(sql|sqlite|bak|old|orig|save|swp|wpress|jpa|tar|tgz|zip|rar|7z)(\.(gz|zip|bz2))?$|\.(gz|bz2)$|~$|^wp-config(?!(-sample)?\.php$)|^(error_log|debug\.log|\.htpasswd|php_errorlog)$|^(php_?info|adminer[\w.-]*)\.php$/i';

	private const SECRET = '/^\.env|\.(sql|sqlite|wpress|jpa)\b|^wp-config|^\.htpasswd$|^\.git$/i';

	/**
	 * Runs one step.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		if ( ! $scan->cursor ) {
			$scan->cursor = array(
				'step'  => 0,
				'files' => array(),
				'blind' => false,
				'stale' => false,
			);
		}
		while ( isset( self::STEPS[ $scan->cursor['step'] ] ) ) {
			$step = self::STEPS[ $scan->cursor['step'] ];
			if ( false !== self::$step( $scan ) ) {
				++$scan->cursor['step'];
			}
			if ( $clock->over() ) {
				return false;
			}
		}
		$note = $scan->cursor['blind'] ? 'config_blind' : '';
		$note = $scan->cursor['stale'] ? ( $note ? 'config_blind_stale' : 'config_stale' ) : $note;
		$scan->check( 'config', $note ? 'partly' : 'checked', $note ? $note : 'config_read' );
		return true;
	}

	/**
	 * Available updates, as last fetched by WordPress.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function updates( Scan $scan ): void {
		$core = get_site_transient( 'update_core' );
		if ( ! is_object( $core ) || ( $core->last_checked ?? 0 ) < time() - 3 * DAY_IN_SECONDS || empty( $core->updates ) ) {
			$scan->cursor['stale'] = true;
		}
		foreach ( (array) ( $core->updates ?? array() ) as $update ) {
			if ( 'upgrade' === ( $update->response ?? '' ) && version_compare( $update->current ?? '0', wp_get_wp_version(), '>' ) ) {
				$scan->add( 'core_outdated', '', array( 'version' => sanitize_text_field( $update->current ) ), $update->current );
				break;
			}
		}
		$plugins   = self::plugins();
		$available = get_site_transient( 'update_plugins' );
		foreach ( (array) ( $available->response ?? array() ) as $file => $update ) {
			$update = (object) $update;
			if ( isset( $plugins[ $file ] ) ) {
				$scan->add(
					'plugin_outdated',
					'plugin:' . $file,
					array(
						'version' => sanitize_text_field( $update->new_version ?? '' ),
						'name'    => $plugins[ $file ]['Name'],
					),
					$update->new_version ?? ''
				);
			}
		}
		$available = get_site_transient( 'update_themes' );
		foreach ( (array) ( $available->response ?? array() ) as $slug => $update ) {
			$update = (array) $update;
			$theme  = wp_get_theme( (string) $slug );
			if ( $theme->exists() ) {
				$scan->add(
					'theme_outdated',
					'theme:' . $slug,
					array(
						'version' => sanitize_text_field( $update['new_version'] ?? '' ),
						'name'    => (string) $theme->get( 'Name' ),
					),
					$update['new_version'] ?? ''
				);
			}
		}
	}

	/**
	 * Installed plugins.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function plugins(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		return get_plugins();
	}

	/**
	 * Plugins that look abandoned or were removed from the plugin directory.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function neglected( Scan $scan ): void {
		$known = get_site_transient( 'update_plugins' );
		$asked = (array) ( $known->checked ?? array() );
		$told  = (array) ( $known->response ?? array() ) + (array) ( $known->no_update ?? array() );
		foreach ( self::plugins() as $file => $plugin ) {
			$dir    = dirname( $file );
			$readme = '.' === $dir ? '' : Files::read( WP_PLUGIN_DIR . '/' . $dir . '/readme.txt', 8 * KB_IN_BYTES );
			if ( preg_match( '~^\s*Tested up to:\s*(\d+)\.(\d+)~mi', $readme, $m ) ) {
				$now = explode( '.', wp_get_wp_version() );
				if ( ( (int) $now[0] * 10 + (int) $now[1] ) - ( (int) $m[1] * 10 + (int) $m[2] ) >= self::TWO_YEARS ) {
					$scan->add(
						'plugin_untested',
						'plugin:' . $file,
						array(
							'version' => $m[1] . '.' . $m[2],
							'name'    => $plugin['Name'],
						)
					);
				}
			}
			// Only judge plugins that WordPress has asked about and that present themselves as directory plugins.
			if ( isset( $asked[ $file ] ) && ! isset( $told[ $file ] ) && '' === ( $plugin['UpdateURI'] ?? '' ) && preg_match( '~^\s*Stable tag:~mi', $readme ) ) {
				$scan->add( 'plugin_unlisted', 'plugin:' . $file, array( 'name' => $plugin['Name'] ) );
			}
		}
	}

	/**
	 * Constants and file permissions.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function settings( Scan $scan ): void {
		$shown = ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $shown && 'production' === wp_get_environment_type() ) {
			$scan->add( 'debug_shown', 'wp-config.php' );
		}
		$config = file_exists( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
		// Windows does not report who may write in this way.
		if ( 'Windows' !== PHP_OS_FAMILY && file_exists( $config ) && ( (int) fileperms( $config ) & 0002 ) ) {
			$scan->add( 'config_writable', 'wp-config.php' );
		}
		/** This filter is documented in wp-includes/class-wp-xmlrpc-server.php */
		if ( ! Security::settings()['no_xmlrpc'] && apply_filters( 'xmlrpc_enabled', true ) && file_exists( ABSPATH . 'xmlrpc.php' ) ) {
			$scan->add( 'xmlrpc_on', 'xmlrpc.php' );
		}
	}

	/**
	 * Risky accounts and registration.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function accounts( Scan $scan ): void {
		$admin = get_user_by( 'login', 'admin' );
		if ( $admin && $admin->has_cap( 'manage_options' ) ) {
			$scan->add( 'admin_name', 'user:' . $admin->ID );
		}
		$role = get_role( (string) get_option( 'default_role' ) );
		if ( get_option( 'users_can_register' ) && $role && $role->has_cap( 'edit_posts' ) ) {
			$severity = 'medium';
			if ( $role->has_cap( 'edit_others_posts' ) ) {
				$severity = 'high';
			}
			if ( $role->has_cap( 'manage_options' ) || $role->has_cap( 'edit_users' ) || $role->has_cap( 'install_plugins' ) ) {
				$severity = 'critical';
			}
			$scan->add(
				'open_registration',
				'',
				array(
					'role'     => $role->name,
					'severity' => $severity,
				),
				$role->name
			);
		}
	}

	/**
	 * PHP version.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function php( Scan $scan ): void {
		$version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		$ends    = self::PHP_ENDS[ $version ] ?? ( version_compare( $version, '8.1', '<' ) ? '2024-12-31' : '' );
		if ( '' !== $ends && $ends < gmdate( 'Y-m-d' ) ) {
			$scan->add( 'old_php', '', array( 'version' => $version ), $version );
		}
	}

	/**
	 * HTTPS and response headers of the homepage.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function pages( Scan $scan ): void {
		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) || 'https' !== wp_parse_url( site_url(), PHP_URL_SCHEME ) ) {
			$scan->add( 'no_https', '' );
		}
		$home = Loopback::get( home_url( '/' ) );
		if ( ! Loopback::works( $home ) ) {
			$scan->cursor['blind'] = true;
			return;
		}
		$names   = array( 'x-content-type-options', 'referrer-policy', 'permissions-policy' );
		$missing = array_values( array_diff( $names, array_keys( $home['headers'] ) ) );
		if ( ! isset( $home['headers']['x-frame-options'] ) && ! str_contains( $home['headers']['content-security-policy'] ?? '', 'frame-ancestors' ) ) {
			$missing[] = 'frame-ancestors';
		}
		if ( $missing ) {
			$scan->add( 'headers_missing', '', array( 'list' => implode( ', ', $missing ) ), implode( ',', $missing ) );
		}
	}

	/**
	 * Whether visitors can list the uploads folder.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function listing( Scan $scan ): void {
		$page = Loopback::get( wp_upload_dir( null, false )['baseurl'] . '/' );
		if ( 200 === $page['status'] && preg_match( '~<title>\s*(?:Index of|Directory listing)|\[To Parent Directory\]~i', $page['body'] ) ) {
			$scan->add( 'folder_listing', Files::relative( Files::uploads() ) );
		}
	}

	/**
	 * Settings loaded on every page.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function autoload( Scan $scan ): void {
		global $wpdb;
		$loaded = "'" . implode( "', '", esc_sql( wp_autoload_values_to_autoload() ) ) . "'";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Fixed values from WordPress, escaped above.
		$total = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ({$loaded})" );
		if ( $total < 800000 ) {
			return;
		}
		$rows = $wpdb->get_results( "SELECT option_name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE autoload IN ({$loaded}) ORDER BY size DESC LIMIT 5" );
		// phpcs:enable
		$scan->add(
			'autoload_large',
			'',
			array(
				'size' => size_format( $total, 1 ),
				'list' => implode( ', ', array_map( static fn( $r ) => $r->option_name . ' (' . size_format( (int) $r->size ) . ')', $rows ) ),
			)
		);
	}

	/**
	 * Collects files that should not be in a public folder.
	 *
	 * @param Scan $scan Scan.
	 * @return void
	 */
	private static function list_files( Scan $scan ): void {
		$files = $scan->notes['exposed'] ?? array();
		foreach ( array_unique( array( Files::root(), untrailingslashit( Server::home_path() ), wp_normalize_path( WP_CONTENT_DIR ) ) ) as $dir ) {
			foreach ( is_readable( $dir ) ? (array) scandir( $dir ) : array() as $name ) {
				$path = $dir . '/' . $name;
				if ( ( '.git' === $name && is_file( $path . '/HEAD' ) ) || ( is_file( $path ) && preg_match( self::RISKY, (string) $name ) && ! preg_match( '/^\.env\.(example|sample|dist)$/i', (string) $name ) ) ) {
					$files[] = $path;
				}
			}
		}
		$scan->cursor['files'] = array_slice( array_values( array_unique( $files ) ), 0, 30 );
	}

	/**
	 * Tries to download one of the collected files, as a visitor would.
	 *
	 * @param Scan $scan Scan.
	 * @return bool Whether all files have been tried.
	 */
	private static function files( Scan $scan ): bool {
		$path = array_shift( $scan->cursor['files'] );
		if ( null === $path ) {
			return true;
		}
		$name   = basename( $path );
		$secret = (bool) preg_match( self::SECRET, $name );
		$url    = self::url( '.git' === $name ? $path . '/HEAD' : $path );
		$status = '' === $url ? 404 : Loopback::get( $url )['status'];
		$where  = Files::relative( $path );
		if ( 200 === $status || 206 === $status ) {
			$scan->add( 'exposed_file', $where, array( 'severity' => $secret ? 'critical' : 'high' ) );
		} elseif ( 0 === $status || $status >= 500 ) {
			$scan->cursor['blind'] = true;
			$scan->add( 'risky_file_unknown', $where );
		} elseif ( $secret && '.git' !== $name ) {
			$scan->add( 'risky_file', $where );
		}
		return ! $scan->cursor['files'];
	}

	/**
	 * Address of a file, or an empty string when it is outside the public folders.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	private static function url( string $path ): string {
		$uploads = wp_upload_dir( null, false );
		$bases   = array(
			Files::uploads()                         => $uploads['baseurl'],
			wp_normalize_path( WP_PLUGIN_DIR )       => plugins_url(),
			wp_normalize_path( WP_CONTENT_DIR )      => content_url(),
			Files::root()                            => site_url(),
			untrailingslashit( Server::home_path() ) => home_url(),
		);
		foreach ( $bases as $dir => $url ) {
			if ( Files::within( $path, $dir ) ) {
				return $url . implode( '/', array_map( 'rawurlencode', explode( '/', substr( $path, strlen( $dir ) ) ) ) );
			}
		}
		return '';
	}
}
