<?php
/**
 * Measurements from real visits.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Counts how often each speed range occurred per page and day. Single visits are not stored, and neither are
 * addresses of visitors, browsers, cookies or anything else that could tell visitors apart.
 */
final class Visits {

	public const CRON     = 'lfst_performance_cleanup';
	public const DAYS     = 30;
	public const MAX_ROWS = 20000;
	public const ENOUGH   = 75;

	private const PER_MINUTE = 120;
	private const RATE       = 'lfst_performance_rate';
	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_performance_db';
	private const VIEWS      = 'v';

	/**
	 * Lower limits of the ranges, in milliseconds. For CLS in thousandths.
	 */
	private const RANGES = array(
		'lcp' => array( 0, 200, 400, 600, 800, 1000, 1200, 1400, 1600, 1800, 2000, 2250, 2500, 2750, 3000, 3500, 4000, 5000, 6000, 8000, 10000, 15000, 30000, 60000 ),
		'inp' => array( 0, 25, 50, 75, 100, 125, 150, 200, 250, 300, 400, 500, 650, 800, 1000, 1500, 2500, 5000, 10000, 60000 ),
		'cls' => array( 0, 1, 10, 25, 50, 75, 100, 125, 150, 200, 250, 350, 500, 750, 1000, 2500, 10000 ),
	);

	/**
	 * Table on the current site.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_speed_visits';
	}

	/**
	 * Whether the table exists.
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Creates the table when it is first needed.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::installed() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			day date NOT NULL,
			page varchar(40) NOT NULL,
			device char(1) NOT NULL,
			metric char(3) NOT NULL,
			bucket tinyint(3) unsigned NOT NULL,
			n int(10) unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (day,page,device,metric,bucket)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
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

	/**
	 * Oldest day that is kept, or that belongs to a period.
	 *
	 * @param int $days Number of days including today.
	 * @return string Date in UTC.
	 */
	private static function since( int $days ): string {
		return gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
	}

	/**
	 * Deletes days that are too old.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		global $wpdb;
		if ( self::installed() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', self::table(), self::since( self::DAYS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Loads the small script that measures visits. Which visits count is decided in the browser, so page caches do not matter.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$settings = Performance::settings();
		// People who work on the site would distort the figures.
		if ( ! $settings['visits'] || Probe::active() || is_404() || is_preview() || is_customize_preview() || current_user_can( 'edit_posts' ) ) {
			return;
		}
		$asset = require LFST_DIR . 'build/performance-view/view.asset.php';
		wp_enqueue_script(
			'lfst-performance-view',
			LFST_URL . 'build/performance-view/view.js',
			array(),
			$asset['version'],
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		$config = array(
			'url'    => rest_url( 'liteforge/v1/performance/visit' ),
			'page'   => Page::current(),
			'sample' => (int) $settings['visits_sample'],
		);
		wp_add_inline_script( 'lfst-performance-view', 'window.lfstVisits=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Counts one request and tells whether the site has received too many in this minute.
	 *
	 * The limit is for the whole site. A limit per visitor would need something that tells visitors apart.
	 *
	 * @return bool
	 */
	public static function too_many(): bool {
		global $wpdb;
		$minute = (string) intdiv( time(), MINUTE_IN_SECONDS );
		// One statement, so that requests at the same moment are all counted.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')
				ON DUPLICATE KEY UPDATE option_value = CONCAT( %s, ':', IF( SUBSTRING_INDEX( option_value, ':', 1 ) = %s, CAST( SUBSTRING_INDEX( option_value, ':', -1 ) AS UNSIGNED ) + 1, 1 ) )",
				self::RATE,
				$minute . ':1',
				$minute,
				$minute
			)
		);
		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RATE ) );
		// phpcs:enable
		return (int) substr( strrchr( $value, ':' ) ?: ':0', 1 ) > self::PER_MINUTE;
	}

	/**
	 * Adds one visit to the counts.
	 *
	 * @param string                   $page   Page key that exists.
	 * @param string                   $device phone or desktop.
	 * @param array<string, float|int> $values Measured values by metric. CLS as the usual fraction.
	 * @return void
	 */
	public static function add( string $page, string $device, array $values ): void {
		self::install();
		self::count( $page, $device, self::VIEWS, 0 );
		foreach ( array_intersect_key( $values, self::RANGES ) as $metric => $value ) {
			$value = 'cls' === $metric ? $value * 1000 : $value;
			$range = 0;
			foreach ( self::RANGES[ $metric ] as $i => $from ) {
				if ( $value >= $from ) {
					$range = $i;
				}
			}
			self::count( $page, $device, $metric, min( $range, count( self::RANGES[ $metric ] ) - 2 ) );
		}
	}

	/**
	 * Adds one to a count. When the table is full, only existing rows still count.
	 *
	 * @param string $page   Page key.
	 * @param string $device phone or desktop.
	 * @param string $metric Metric.
	 * @param int    $range  Position of the range.
	 * @return void
	 */
	private static function count( string $page, string $device, string $metric, int $range ): void {
		global $wpdb;
		$day   = gmdate( 'Y-m-d' );
		$table = self::table();
		$size  = $device[0];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET n = n + 1 WHERE day = %s AND page = %s AND device = %s AND metric = %s AND bucket = %d', $table, $day, $page, $size, $metric, $range ) );
		if ( 0 === $updated && ! self::full() ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, page, device, metric, bucket) VALUES (%s, %s, %s, %s, %d) ON DUPLICATE KEY UPDATE n = n + 1', $table, $day, $page, $size, $metric, $range ) );
		}
		// phpcs:enable
	}

	/**
	 * Whether the table has reached its largest size.
	 *
	 * @return bool
	 */
	private static function full(): bool {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ) >= self::MAX_ROWS; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Figures per page, most visited first.
	 *
	 * @param int    $days   Period in days.
	 * @param string $device phone, desktop or an empty string for both.
	 * @return array{pages: array, views: int, full: bool, enough: int}
	 */
	public static function report( int $days, string $device ): array {
		global $wpdb;
		$report = array(
			'pages'  => array(),
			'views'  => 0,
			'full'   => false,
			'enough' => self::ENOUGH,
		);
		if ( ! self::installed() ) {
			return $report;
		}
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT page, metric, bucket, SUM(n) AS n FROM %i WHERE day >= %s AND device LIKE %s GROUP BY page, metric, bucket', self::table(), self::since( $days ), $device ? $device[0] : '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$pages = array();
		foreach ( $rows as $row ) {
			$pages[ $row->page ][ $row->metric ][ (int) $row->bucket ] = (int) $row->n;
		}
		$views = array_map( static fn( $metrics ) => $metrics[ self::VIEWS ][0] ?? 0, $pages );
		arsort( $views );
		foreach ( array_slice( $views, 0, 100, true ) as $page => $count ) {
			$item = array(
				'page'  => (string) $page,
				'views' => $count,
			) + Page::describe( (string) $page );
			foreach ( array_keys( self::RANGES ) as $metric ) {
				$ranges          = $pages[ $page ][ $metric ] ?? array();
				$item[ $metric ] = array(
					'n'     => array_sum( $ranges ),
					'value' => array_sum( $ranges ) >= self::ENOUGH ? self::percentile( $metric, $ranges ) : null,
				);
			}
			$report['pages'][] = $item;
		}
		$report['views'] = array_sum( $views );
		$report['full']  = self::full();
		return $report;
	}

	/**
	 * Value that three out of four visits stayed below. Within a range, visits are assumed to be spread evenly.
	 *
	 * @param string          $metric Metric.
	 * @param array<int, int> $ranges Number of visits by range.
	 * @return float|null
	 */
	private static function percentile( string $metric, array $ranges ): ?float {
		ksort( $ranges );
		$target = array_sum( $ranges ) * 0.75;
		$below  = 0;
		foreach ( $ranges as $i => $count ) {
			if ( $count > 0 && $below + $count >= $target ) {
				$from  = self::RANGES[ $metric ][ $i ];
				$to    = self::RANGES[ $metric ][ $i + 1 ] ?? $from;
				$value = $from + ( $to - $from ) * ( $target - $below ) / $count;
				return 'cls' === $metric ? round( $value / 1000, 3 ) : round( $value );
			}
			$below += $count;
		}
		return null;
	}
}
