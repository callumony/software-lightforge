<?php
/**
 * Not found log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Counts requests for pages that do not exist. One row per address; no IP address, browser or query is stored.
 */
final class Missing_Log {

	public const CRON     = 'lfst_redirects_cleanup';
	public const MAX_ROWS = 1000;

	private const MAX_PATH = 500;

	/**
	 * Programs that scan or copy sites. Search engine crawlers are not listed, because the old addresses they ask for
	 * are the ones worth redirecting.
	 */
	private const NOISE_AGENTS = '/curl|wget|python|java\/|go-http|okhttp|libwww|perl|ruby|scrapy|httpclient|headless|phantom|nmap|nikto|sqlmap|masscan|zgrab|nuclei|semrush|ahrefs|mj12|dotbot|dataforseo|petalbot|bytespider|gptbot|claudebot|ccbot|uptime|monitor|crawler4j|scan/i';

	/**
	 * Addresses that attack tools and browsers ask for without being linked.
	 */
	private const NOISE_PATHS = '#/\.(?!well-known/)|/\.well-known/|/wp-(?:admin|includes|content/(?:plugins|themes))/|/wp-[a-z0-9-]*\.(?:php|txt)|/(?:xmlrpc|shell|adminer|phpinfo|info|config|install|setup|eval-stdin)\.php|phpmyadmin|/(?:cgi-bin|vendor|node_modules)/|\.(?:env|sql|bak|old|swp|log|ini|yml|sh|tar|gz|rar|7z)$|/(?:favicon\.ico|apple-touch-icon[^/]*|browserconfig\.xml|ads\.txt|app-ads\.txt|autodiscover[^/]*)#i';

	/**
	 * Log table on the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_missing';
	}

	/**
	 * Records the current request when it ended in "not found". Runs after WordPress had its chance to redirect.
	 *
	 * @return void
	 */
	public static function record(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! is_404() || Runner::is_gone() || 'get' !== $method || is_preview() ) {
			return;
		}
		$request = Path::request();
		$agent   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		// Addresses with an email address in them would store personal data.
		if ( ! $request || strlen( $request['path'] ) > self::MAX_PATH || preg_match( '/[^\/]@[^\/]+\.[a-z]/i', $request['path'] ) ) {
			return;
		}
		if ( Redirects::settings()['log_noise_filter'] && ( '' === $agent || preg_match( self::NOISE_AGENTS, $agent ) || preg_match( self::NOISE_PATHS, $request['path'] ) ) ) {
			return;
		}
		list( $referrer, $external ) = self::referrer();
		self::add( $request['path'], $referrer, $external );
	}

	/**
	 * Path of the page that links to the missing address.
	 *
	 * @return array{0: string, 1: bool} Path without query, and whether it is on another site.
	 */
	private static function referrer(): array {
		$url = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ), array( 'http', 'https' ) ) : '';
		if ( '' === $url || strlen( $url ) > 2000 ) {
			return array( '', false );
		}
		$local = Path::local( $url );
		$path  = $local ? $local['path'] : Path::canonical( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		return strlen( $path ) > 255 || str_contains( $path, '@' ) ? array( '', false ) : array( $path, ! $local );
	}

	/**
	 * Adds one to the count of an address.
	 *
	 * @param string $path     Path in stored form.
	 * @param string $referrer Path of the linking page, or an empty string.
	 * @param bool   $external Whether the linking page is on another site.
	 * @return void
	 */
	private static function add( string $path, string $referrer, bool $external ): void {
		global $wpdb;
		Store::install();
		$now = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (path_hash, path, first_seen, last_seen, referrer, referrer_external) VALUES (%s, %s, %s, %s, %s, %d)
				ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = VALUES(last_seen),
				referrer_external = IF( VALUES(referrer) = '', referrer_external, VALUES(referrer_external) ), referrer = IF( VALUES(referrer) = '', referrer, VALUES(referrer) )",
				self::table(),
				self::hash( $path ),
				$path,
				$now,
				$now,
				$referrer,
				$external
			)
		);
		if ( 1 === $result ) {
			// Only a new address can make the table grow, so only then is the size checked.
			$over = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ) - self::MAX_ROWS;
			if ( $over > 0 ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY hits, last_seen, id LIMIT %d', self::table(), $over ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * Row key of an address.
	 *
	 * @param string $path Path in stored form.
	 * @return string
	 */
	private static function hash( string $path ): string {
		return md5( Path::slashless( Path::fold( $path ) ) );
	}

	/**
	 * Lists missing addresses within the retention period.
	 *
	 * @param string $search  Part of an address.
	 * @param string $orderby hits or recent.
	 * @param int    $limit   Largest number of rows.
	 * @param int    $offset  Rows to skip.
	 * @return array{rows: array<int, array<string, string>>, total: int}
	 */
	public static function find( string $search, string $orderby, int $limit, int $offset ): array {
		global $wpdb;
		if ( ! Store::installed() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		$like  = '%' . $wpdb->esc_like( $search ) . '%';
		$order = 'hits' === $orderby ? 'hits DESC, last_seen DESC' : 'last_seen DESC, id DESC';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'rows'  => (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE last_seen >= %s AND path LIKE %s ORDER BY {$order} LIMIT %d OFFSET %d", self::table(), self::cutoff(), $like, $limit, $offset ), ARRAY_A ),
			'total' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_seen >= %s AND path LIKE %s', self::table(), self::cutoff(), $like ) ),
		);
		// phpcs:enable
	}

	/**
	 * Number of addresses in the log.
	 *
	 * @return int
	 */
	public static function count(): int {
		return self::find( '', 'recent', 0, 0 )['total'];
	}

	/**
	 * Deletes one row, or every row.
	 *
	 * @param int $id Row, or 0 for all.
	 * @return int Number deleted.
	 */
	public static function delete( int $id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return Store::installed() ? (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE %d = 0 OR id = %d', self::table(), $id, $id ) ) : 0;
	}

	/**
	 * Removes an address that now has a redirect.
	 *
	 * @param Rule $rule Saved redirect.
	 * @return void
	 */
	public static function resolve( Rule $rule ): void {
		global $wpdb;
		if ( 'exact' === $rule->kind && '' === $rule->query() && $rule->enabled && Store::installed() ) {
			$wpdb->delete( self::table(), array( 'path_hash' => self::hash( $rule->path() ) ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Earliest time that is kept.
	 *
	 * @return string UTC date and time.
	 */
	private static function cutoff(): string {
		return gmdate( 'Y-m-d H:i:s', time() - (int) Redirects::settings()['log_days'] * DAY_IN_SECONDS );
	}

	/**
	 * Deletes rows older than the retention period.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		global $wpdb;
		if ( Store::installed() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', self::table(), self::cutoff() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Schedules the daily cleanup.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}
}
