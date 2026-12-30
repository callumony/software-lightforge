<?php
/**
 * Overview of the state of the site.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * Collects one line per feature: what is fine, and what needs a look. It only reports what a feature has recorded.
 */
final class Overview {

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	/**
	 * Registers the REST route.
	 *
	 * @return void
	 */
	public static function route(): void {
		register_rest_route(
			'liteforge/v1',
			'/overview',
			array(
				'methods'             => 'GET',
				'callback'            => static fn() => array( 'items' => self::items() ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			)
		);
	}

	/**
	 * All lines, the most urgent first.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	public static function items(): array {
		$items = array_merge( self::updates(), self::security(), self::backups(), self::mail(), self::forms(), self::checks(), self::missing(), self::search() );
		/**
		 * Filters the lines of the overview.
		 *
		 * @param list<array{area: string, level: string, text: string, tab?: string, url?: string}> $items Lines. The level is problem, look, good or off.
		 */
		$items = (array) apply_filters( 'lfst_overview_items', $items );
		$order = array_flip( array( 'problem', 'look', 'off', 'good' ) );
		$clean = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['area'], $item['text'], $order[ $item['level'] ?? '' ] ) ) {
				$clean[] = array(
					'area'  => (string) $item['area'],
					'level' => (string) $item['level'],
					'text'  => (string) $item['text'],
					'tab'   => (string) ( $item['tab'] ?? '' ),
					'url'   => esc_url_raw( (string) ( $item['url'] ?? '' ) ),
				);
			}
		}
		usort( $clean, static fn( $a, $b ) => $order[ $a['level'] ] <=> $order[ $b['level'] ] );
		return $clean;
	}

	/**
	 * Makes one line.
	 *
	 * @param string $area  Name of the area.
	 * @param string $level One of problem, look, good and off.
	 * @param string $text  What is the case.
	 * @param string $tab   Feature that has the details.
	 * @param string $url   Other screen that has the details.
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function line( string $area, string $level, string $text, string $tab = '', string $url = '' ): array {
		return array( compact( 'area', 'level', 'text', 'tab', 'url' ) );
	}

	/**
	 * How long ago something was.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function ago( int $time ): string {
		/* translators: %s: a length of time, such as "2 days". */
		return sprintf( __( '%s ago', 'liteforge-site-tools' ), human_time_diff( $time ) );
	}

	/**
	 * Updates that WordPress knows about.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function updates(): array {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$area  = __( 'Updates', 'liteforge-site-tools' );
		$count = (int) wp_get_update_data()['counts']['total'];
		if ( $count ) {
			/* translators: %d: number of updates. */
			return self::line( $area, 'look', sprintf( _n( '%d update is waiting.', '%d updates are waiting.', $count, 'liteforge-site-tools' ), $count ), '', admin_url( 'update-core.php' ) );
		}
		$checked = (int) ( get_site_transient( 'update_core' )->last_checked ?? 0 );
		/* translators: %s: how long ago. */
		return self::line( $area, $checked ? 'good' : 'look', $checked ? sprintf( __( 'Nothing to update. Last checked %s.', 'liteforge-site-tools' ), self::ago( $checked ) ) : __( 'WordPress has not checked for updates yet.', 'liteforge-site-tools' ), '', admin_url( 'update-core.php' ) );
	}

	/**
	 * Last security scan.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function security(): array {
		$area = __( 'Security', 'liteforge-site-tools' );
		if ( ! Plugin::is_enabled( 'security' ) || ! class_exists( 'Liteforge\SiteTools\Security\Scanner' ) ) {
			return self::line( $area, 'off', __( 'The security scan is switched off.', 'liteforge-site-tools' ), '_modules' );
		}
		$results = Security\Scanner::results();
		if ( ! $results['finished'] ) {
			return self::line( $area, 'look', __( 'No scan has finished yet.', 'liteforge-site-tools' ), 'security' );
		}
		$open  = array_diff_key( $results['found'], Security\Scanner::ignored() );
		$count = count( $open );
		$when  = self::ago( (int) $results['finished'] );
		if ( $count ) {
			/* translators: 1: number of findings, 2: how long ago. */
			return self::line( $area, 'problem', sprintf( _n( '%1$d thing to look at, scanned %2$s.', '%1$d things to look at, scanned %2$s.', $count, 'liteforge-site-tools' ), $count, $when ), 'security' );
		}
		/* translators: %s: how long ago. */
		return self::line( $area, time() - $results['finished'] > WEEK_IN_SECONDS ? 'look' : 'good', sprintf( __( 'The scan found nothing, %s.', 'liteforge-site-tools' ), $when ), 'security' );
	}

	/**
	 * Newest backup.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function backups(): array {
		$area = __( 'Backups', 'liteforge-site-tools' );
		if ( ! Plugin::is_enabled( 'backups' ) || ! class_exists( 'Liteforge\SiteTools\Backups\Records' ) ) {
			return self::line( $area, 'off', __( 'Backups are switched off here.', 'liteforge-site-tools' ), '_modules' );
		}
		try {
			$id     = Backups\Records::last_verified();
			$record = $id ? Backups\Records::get( $id ) : null;
		} catch ( \Exception $e ) {
			return self::line( $area, 'problem', $e->getMessage(), 'backups' );
		}
		if ( ! $record ) {
			return self::line( $area, 'problem', __( 'There is no backup that can be restored.', 'liteforge-site-tools' ), 'backups' );
		}
		/* translators: %s: how long ago. */
		return self::line( $area, time() - (int) $record['created'] > 8 * DAY_IN_SECONDS ? 'look' : 'good', sprintf( __( 'The newest checked backup was made %s.', 'liteforge-site-tools' ), self::ago( (int) $record['created'] ) ), 'backups' );
	}

	/**
	 * Failed email.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function mail(): array {
		if ( ! Plugin::is_enabled( 'mail' ) ) {
			return array();
		}
		$area   = __( 'Email', 'liteforge-site-tools' );
		$failed = get_option( 'lfst_mail_failures' );
		$count  = is_array( $failed ) ? (int) ( $failed['count'] ?? 0 ) : 0;
		if ( $count ) {
			/* translators: %d: number of messages. */
			return self::line( $area, 'problem', sprintf( _n( '%d message was not sent.', '%d messages were not sent.', $count, 'liteforge-site-tools' ), $count ), 'mail' );
		}
		return self::line( $area, 'good', __( 'No failed messages are recorded.', 'liteforge-site-tools' ), 'mail' );
	}

	/**
	 * Failed form deliveries.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function forms(): array {
		if ( ! Plugin::is_enabled( 'forms' ) || ! class_exists( 'Liteforge\SiteTools\Forms\Mailer' ) ) {
			return array();
		}
		$area = __( 'Forms', 'liteforge-site-tools' );
		return Forms\Mailer::last_failure() ? self::line( $area, 'problem', __( 'The last form message could not be delivered.', 'liteforge-site-tools' ), 'forms' ) : self::line( $area, 'good', __( 'No failed deliveries are recorded.', 'liteforge-site-tools' ), 'forms' );
	}

	/**
	 * Last check of all published content.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function checks(): array {
		if ( ! Plugin::is_enabled( 'checklist' ) ) {
			return array();
		}
		$area = __( 'Published content', 'liteforge-site-tools' );
		$scan = get_option( 'lfst_checklist_scan' );
		if ( ! is_array( $scan ) || empty( $scan['done'] ) ) {
			return self::line( $area, 'look', __( 'Published pages have not been checked yet.', 'liteforge-site-tools' ), 'checklist' );
		}
		$failed = (int) ( $scan['failed'] ?? 0 );
		if ( $failed ) {
			/* translators: %d: number of pages. */
			return self::line( $area, 'look', sprintf( _n( '%d page misses a must-have.', '%d pages miss a must-have.', $failed, 'liteforge-site-tools' ), $failed ), 'checklist' );
		}
		return self::line( $area, 'good', __( 'All checked pages have what they must have.', 'liteforge-site-tools' ), 'checklist' );
	}

	/**
	 * Addresses that were not found.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function missing(): array {
		if ( ! Plugin::is_enabled( 'redirects' ) || ! class_exists( 'Liteforge\SiteTools\Redirects\Missing_Log' ) ) {
			return array();
		}
		$area  = __( 'Broken addresses', 'liteforge-site-tools' );
		$count = Redirects\Missing_Log::count();
		if ( $count ) {
			/* translators: %d: number of addresses. */
			return self::line( $area, 'look', sprintf( _n( 'Visitors asked for %d address that does not exist.', 'Visitors asked for %d addresses that do not exist.', $count, 'liteforge-site-tools' ), $count ), 'redirects' );
		}
		return self::line( $area, 'good', __( 'No missing addresses are recorded.', 'liteforge-site-tools' ), 'redirects' );
	}

	/**
	 * Whether search engines may show the site.
	 *
	 * @return list<array{area: string, level: string, text: string, tab: string, url: string}>
	 */
	private static function search(): array {
		$area = __( 'Search engines', 'liteforge-site-tools' );
		return get_option( 'blog_public' ) ? self::line( $area, 'good', __( 'Search engines may show this site.', 'liteforge-site-tools' ), Plugin::is_enabled( 'seo' ) ? 'seo' : '' ) : self::line( $area, 'problem', __( 'Search engines are asked to stay away. Change this under Settings, Reading when the site is ready.', 'liteforge-site-tools' ), '', admin_url( 'options-reading.php' ) );
	}
}
