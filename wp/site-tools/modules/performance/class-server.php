<?php
/**
 * Facts about the server.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what WordPress and PHP know about themselves. Makes no request and changes nothing.
 */
final class Server {

	// Last day with security fixes, from php.net/supported-versions.
	private const PHP_END = array(
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
		'8.5' => '2029-12-31',
	);

	/**
	 * Everything the screen shows about the server.
	 *
	 * @return array<string, mixed>
	 */
	public static function facts(): array {
		global $wpdb;
		$branch = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		$end    = self::PHP_END[ $branch ] ?? '';
		$kind   = self::kind();
		return array(
			'php'         => array(
				'version' => PHP_VERSION,
				'end'     => $end ? (int) strtotime( $end . ' 23:59:59 UTC' ) : 0,
				'ended'   => $end && strtotime( $end . ' 23:59:59 UTC' ) < time(),
				'memory'  => (string) ini_get( 'memory_limit' ),
			),
			'database'    => array(
				'name'    => false !== stripos( (string) $wpdb->db_server_info(), 'mariadb' ) ? 'MariaDB' : 'MySQL',
				'version' => (string) $wpdb->db_version(),
			),
			'objectCache' => array(
				'on'       => (bool) wp_using_ext_object_cache(),
				'possible' => array_values( array_filter( array( 'redis', 'memcached', 'apcu' ), 'extension_loaded' ) ),
			),
			'opcache'     => self::opcache(),
			'pageCache'   => defined( 'WP_CACHE' ) && WP_CACHE && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ),
			'autoload'    => self::autoload(),
			'plugins'     => count( (array) get_option( 'active_plugins', array() ) ),
			'debug'       => array_values( array_filter( array( 'WP_DEBUG', 'SCRIPT_DEBUG', 'SAVEQUERIES' ), static fn( $name ) => defined( $name ) && constant( $name ) ) ),
			'kind'        => $kind,
			'rules'       => self::rules( $kind ),
			'links'       => self::links(),
		);
	}

	/**
	 * State of the memory in which PHP keeps compiled code.
	 *
	 * @return array{state: string, full: bool} State is on, off or unknown.
	 */
	private static function opcache(): array {
		$result = array(
			'state' => 'off',
			'full'  => false,
		);
		if ( ! function_exists( 'opcache_get_status' ) || ! filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ) ) {
			// Some hosts hide the function although the memory is in use.
			$result['state'] = extension_loaded( 'Zend OPcache' ) && filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ) ? 'on' : 'off';
			return $result;
		}
		if ( '' !== (string) ini_get( 'opcache.restrict_api' ) ) {
			$result['state'] = 'unknown';
			return $result;
		}
		$status = opcache_get_status( false );
		if ( is_array( $status ) ) {
			$result['state'] = $status['opcache_enabled'] ? 'on' : 'off';
			$result['full']  = ! empty( $status['cache_full'] );
		}
		return $result;
	}

	/**
	 * Size of the settings that WordPress reads on every page.
	 *
	 * @return array{bytes: int, count: int, limit: int, largest: array}
	 */
	private static function autoload(): array {
		global $wpdb;
		$values = array_values( wp_autoload_values_to_autoload() );
		$slots  = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		// phpcs:disable WordPress.DB
		$sum  = $values ? $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(LENGTH(option_value)) AS bytes FROM {$wpdb->options} WHERE autoload IN ({$slots})", $values ) ) : null;
		$rows = $values ? $wpdb->get_results( $wpdb->prepare( "SELECT option_name AS name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ({$slots}) ORDER BY LENGTH(option_value) DESC LIMIT 10", $values ) ) : array();
		// phpcs:enable
		return array(
			'bytes'   => $sum ? (int) $sum->bytes : 0,
			'count'   => $sum ? (int) $sum->n : 0,
			/** This filter is documented in wp-admin/includes/class-wp-site-health.php */
			'limit'   => (int) apply_filters( 'site_status_autoloaded_options_size_limit', 800000 ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
			'largest' => array_map(
				static fn( $row ) => array(
					'name'  => (string) $row->name,
					'bytes' => (int) $row->bytes,
				),
				(array) $rows
			),
		);
	}

	/**
	 * Which web server runs the site.
	 *
	 * @return string apache, nginx, iis, caddy or other. Apache includes LiteSpeed.
	 */
	private static function kind(): string {
		global $is_apache, $is_nginx;
		if ( class_exists( \Liteforge\SiteTools\Security\Server::class ) ) {
			return \Liteforge\SiteTools\Security\Server::kind();
		}
		return $is_apache ? 'apache' : ( $is_nginx ? 'nginx' : 'other' );
	}

	/**
	 * Rules that let browsers keep files. They are only shown, because this feature does not change server files.
	 *
	 * @param string $kind Web server.
	 * @return string
	 */
	private static function rules( string $kind ): string {
		$rules = array(
			'apache' => "<IfModule mod_expires.c>\n\tExpiresActive On\n"
				. "\tExpiresByType text/css \"access plus 1 month\"\n\tExpiresByType text/javascript \"access plus 1 month\"\n\tExpiresByType application/javascript \"access plus 1 month\"\n"
				. "\tExpiresByType image/jpeg \"access plus 1 month\"\n\tExpiresByType image/png \"access plus 1 month\"\n\tExpiresByType image/gif \"access plus 1 month\"\n\tExpiresByType image/webp \"access plus 1 month\"\n\tExpiresByType image/avif \"access plus 1 month\"\n\tExpiresByType image/svg+xml \"access plus 1 month\"\n"
				. "\tExpiresByType font/woff2 \"access plus 1 year\"\n\tExpiresByType font/woff \"access plus 1 year\"\n</IfModule>",
			'nginx'  => "# Outside the server block\nmap \$sent_http_content_type \$lfst_expires {\n\tdefault off;\n\t~^text/css 30d;\n\t~javascript 30d;\n\t~^image/ 30d;\n\t~^font/ 365d;\n}\n\n# Inside the server block\nexpires \$lfst_expires;",
			'caddy'  => "@lfst_files path *.css *.js *.jpg *.jpeg *.png *.gif *.webp *.avif *.svg\nheader @lfst_files Cache-Control \"public, max-age=2592000\"\n@lfst_fonts path *.woff2 *.woff\nheader @lfst_fonts Cache-Control \"public, max-age=31536000\"",
			'iis'    => "<!-- web.config, inside <system.webServer> -->\n<staticContent>\n\t<clientCache cacheControlMode=\"UseMaxAge\" cacheControlMaxAge=\"30.00:00:00\" />\n</staticContent>",
		);
		return $rules[ $kind ] ?? $rules['nginx'];
	}

	/**
	 * Screens on which something can be fixed. Features that are switched off are left out.
	 *
	 * @return array<string, string>
	 */
	private static function links(): array {
		$links = array(
			'library'    => admin_url( 'upload.php' ),
			'pluginList' => admin_url( 'plugins.php' ),
			'updates'    => admin_url( 'update-core.php' ),
			'health'     => admin_url( 'site-health.php' ),
		);
		foreach ( array( 'media', 'plugins', 'brand', 'security', 'redirects' ) as $id ) {
			if ( Plugin::is_enabled( $id ) ) {
				$links[ $id ] = admin_url( 'admin.php?page=liteforge-site-tools&tab=' . $id );
			}
		}
		return $links;
	}
}
