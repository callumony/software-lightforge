<?php
/**
 * Search indexing.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Indexing;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reports changed pages to search engines and checks whether Google has indexed them.
 */
final class Indexing implements Module {

	private const DAILY    = 'lfst_indexing_daily';
	private const STEP     = 'lfst_indexing_step';
	private const STATE    = 'lfst_indexing_state';
	private const PER_STEP = 5;

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'indexing';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Search indexing', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Tells search engines about new and changed pages, submits the sitemap to Google and shows which pages Google has indexed.', 'liteforge-site-tools' );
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
				'indexnow' => array(
					'type'        => 'boolean',
					'title'       => __( 'Report changed pages with IndexNow', 'liteforge-site-tools' ),
					'description' => __( 'Bing, Yandex, Naver, Seznam and others get the address of each page you publish, change or remove. Google does not take part. No account is needed.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'google'   => array(
					'type'        => 'boolean',
					'title'       => __( 'Check every day which pages Google has indexed', 'liteforge-site-tools' ),
					'description' => __( 'Needs the Google key and a Search Console property under Connections. The sitemap is submitted too.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'daily'    => array(
					'type'        => 'integer',
					'title'       => __( 'Pages to check per day', 'liteforge-site-tools' ),
					'description' => __( 'The pages checked longest ago come first. Google allows 2,000 per day.', 'liteforge-site-tools' ),
					'minimum'     => 5,
					'maximum'     => 2000,
					'default'     => 50,
				),
				'sitemap'  => array(
					'type'        => 'string',
					'title'       => __( 'Sitemap address', 'liteforge-site-tools' ),
					'description' => __( 'Fill this in only when another plugin makes the sitemap.', 'liteforge-site-tools' ),
					'maxLength'   => 500,
					'default'     => '',
				),
			),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$settings = Settings::get( $this );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( self::DAILY, array( $this, 'daily' ) );
		add_action( self::STEP, array( $this, 'step' ) );
		if ( $settings['indexnow'] ) {
			Indexnow::register();
		}
		if ( $settings['google'] ) {
			add_action( 'init', array( $this, 'schedule' ) );
			add_filter( 'lfst_overview_items', array( $this, 'overview' ) );
		}
	}

	/**
	 * Schedules the daily check.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', self::DAILY );
		}
	}

	/**
	 * Removes scheduled events.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		foreach ( array( self::DAILY, self::STEP, Indexnow::SEND ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Accepts only a sitemap on this site.
	 *
	 * @param mixed  $clean  Settings.
	 * @param Module $module Module being saved.
	 * @return mixed
	 */
	public function sanitize( $clean, $module ) {
		if ( ! $module instanceof self || ! is_array( $clean ) ) {
			return $clean;
		}
		$clean['sitemap'] = sanitize_url( trim( $clean['sitemap'] ), array( 'http', 'https' ) );
		if ( '' !== $clean['sitemap'] && wp_parse_url( $clean['sitemap'], PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return new \WP_Error( 'lfst_sitemap', __( 'Enter the full address of a sitemap on this site.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		if ( ! $clean['google'] ) {
			wp_clear_scheduled_hook( self::DAILY );
			wp_clear_scheduled_hook( self::STEP );
		}
		return $clean;
	}

	/**
	 * Starts the daily check. The sitemap is submitted once; after that Google reads it again on its own.
	 *
	 * @return void
	 */
	public function daily(): void {
		if ( ! Settings::get( $this )['google'] || '' !== Pages::blocked() || '' === Search_Console::property() ) {
			return;
		}
		$state   = (array) get_option( self::STATE, array() );
		$sitemap = Pages::sitemap( Settings::get( $this )['sitemap'] );
		if ( '' !== $sitemap && ( $state['sitemap'] ?? '' ) !== $sitemap && true === Search_Console::submit( $sitemap ) ) {
			$state['sitemap'] = $sitemap;
		}
		$state['left'] = (int) Settings::get( $this )['daily'];
		update_option( self::STATE, $state, false );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP );
	}

	/**
	 * Checks a few pages and plans the next few.
	 *
	 * @return void
	 */
	public function step(): void {
		$state = (array) get_option( self::STATE, array() );
		$left  = (int) ( $state['left'] ?? 0 );
		if ( $left < 1 || ! Settings::get( $this )['google'] || '' === Search_Console::property() ) {
			return;
		}
		$posts          = $this->oldest( min( $left, self::PER_STEP ) );
		$state['error'] = '';
		foreach ( $posts as $post ) {
			$result = Search_Console::check( $post );
			if ( is_wp_error( $result ) ) {
				// The next page would fail in the same way. Tomorrow's check tries again.
				$state['error'] = $result->get_error_message();
				$posts          = array();
				break;
			}
			--$left;
		}
		$state['left'] = $posts ? $left : 0;
		$state['time'] = time();
		update_option( self::STATE, $state, false );
		if ( $state['left'] > 0 ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP );
		}
	}

	/**
	 * Pages that were never checked, then those checked longest ago, but not within a day.
	 *
	 * @param int $limit Number of pages.
	 * @return \WP_Post[]
	 */
	private function oldest( int $limit ): array {
		$base  = array(
			'post_type'      => Pages::types(),
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => 50,
			'no_found_rows'  => true,
		);
		$never = get_posts(
			$base + array(
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- Runs in the background.
					array(
						'key'     => Search_Console::CHECKED,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		$never = array_slice( array_filter( $never, array( Pages::class, 'is_open' ) ), 0, $limit );
		if ( count( $never ) === $limit ) {
			return $never;
		}
		$old = get_posts(
			$base + array(
				'orderby'    => 'meta_value_num',
				'order'      => 'ASC',
				'meta_key'   => Search_Console::CHECKED, // phpcs:ignore WordPress.DB.SlowDBQuery -- Runs in the background.
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- Runs in the background.
					array(
						'key'     => Search_Console::CHECKED,
						'value'   => time() - 20 * HOUR_IN_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		return array_slice( array_merge( $never, array_filter( $old, array( Pages::class, 'is_open' ) ) ), 0, $limit );
	}

	/**
	 * Adds one line to the overview.
	 *
	 * @param array $items Lines.
	 * @return array
	 */
	public function overview( $items ) {
		$state = (array) get_option( self::STATE, array() );
		if ( '' !== ( $state['error'] ?? '' ) ) {
			$items[] = array(
				'area'  => __( 'Google index', 'liteforge-site-tools' ),
				'level' => 'problem',
				'text'  => $state['error'],
				'tab'   => 'indexing',
			);
		}
		return $items;
	}

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public function routes(): void {
		$route = static fn( string $path, string $method, callable $callback, array $args = array() ) => register_rest_route(
			'liteforge/v1',
			$path,
			array(
				'methods'             => $method,
				'callback'            => $callback,
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => $args,
			)
		);
		$post  = array(
			'type'     => 'integer',
			'minimum'  => 0,
			'required' => true,
		);
		$route(
			'/indexing',
			'GET',
			array( $this, 'state' ),
			array(
				'page'   => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'search' => array(
					'type'      => 'string',
					'maxLength' => 200,
					'default'   => '',
				),
			)
		);
		$route( '/indexing/report', 'POST', array( $this, 'report' ), array( 'post' => $post ) );
		$route( '/indexing/check', 'POST', array( $this, 'check' ), array( 'post' => array( 'minimum' => 1 ) + $post ) );
		$route( '/indexing/sitemap', 'GET', array( $this, 'sitemap' ) );
		$route( '/indexing/sitemap', 'POST', array( $this, 'submit' ) );
	}

	/**
	 * Everything the screen shows.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public function state( \WP_REST_Request $request ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => Pages::types(),
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'paged'          => $request['page'],
				's'              => $request['search'],
				'orderby'        => 'modified',
			)
		);
		$date  = static fn( $time ): string => $time ? (string) wp_date( get_option( 'date_format' ), (int) $time ) : '';
		$state = (array) get_option( self::STATE, array() );
		return array(
			'blocked'  => Pages::blocked(),
			'property' => Search_Console::property(),
			'sitemap'  => Pages::sitemap( Settings::get( $this )['sitemap'] ),
			'error'    => (string) ( $state['error'] ?? '' ),
			'indexnow' => Indexnow::state(),
			'pages'    => (int) $query->max_num_pages,
			'items'    => array_map(
				static function ( \WP_Post $post ) use ( $date ): array {
					$google = get_post_meta( $post->ID, Search_Console::RESULT, true );
					$google = is_array( $google ) ? $google : array();
					$url    = (string) get_permalink( $post );
					return array(
						'id'        => $post->ID,
						'title'     => get_the_title( $post ),
						'url'       => $url,
						'open'      => Pages::is_open( $post ),
						'sent'      => $date( get_post_meta( $post->ID, Indexnow::SENT, true ) ),
						'checked'   => $date( get_post_meta( $post->ID, Search_Console::CHECKED, true ) ),
						'verdict'   => $google['verdict'] ?? '',
						'state'     => $google['state'] ?? '',
						'crawled'   => $date( $google['crawled'] ?? 0 ),
						'canonical' => ( $google['canonical'] ?? '' ) !== $url ? ( $google['canonical'] ?? '' ) : '',
						'link'      => $google['link'] ?? '',
					);
				},
				$query->posts
			),
		);
	}

	/**
	 * Reports one page, or all of them, with IndexNow.
	 *
	 * @param \WP_REST_Request $request Request. Post 0 means all pages.
	 * @return array{message: string}|\WP_Error
	 */
	public function report( \WP_REST_Request $request ) {
		$blocked = Pages::blocked();
		if ( '' !== $blocked || ! Settings::get( $this )['indexnow'] ) {
			return new \WP_Error( 'lfst_indexnow_off', '' !== $blocked ? $blocked : __( 'Switch IndexNow on and save first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$posts = $request['post'] ? array_filter( array( get_post( $request['post'] ) ) ) : get_posts(
			array(
				'post_type'      => Pages::types(),
				'post_status'    => 'publish',
				'posts_per_page' => 10000,
			)
		);
		$pages = array();
		foreach ( array_filter( $posts, array( Pages::class, 'is_open' ) ) as $post ) {
			$pages[ (string) get_permalink( $post ) ] = $post->ID;
		}
		if ( ! $pages ) {
			return new \WP_Error( 'lfst_indexnow_none', __( 'There is no public page to report.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		Indexnow::add( $pages );
		$count = count( $pages );
		/* translators: %d: number of pages. */
		return array( 'message' => sprintf( _n( '%d page will be reported in about two minutes.', '%d pages will be reported in about two minutes.', $count, 'liteforge-site-tools' ), $count ) );
	}

	/**
	 * Asks Google about one page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{message: string}|\WP_Error
	 */
	public function check( \WP_REST_Request $request ) {
		$post = get_post( $request['post'] );
		if ( ! $post || ! Pages::is_open( $post ) ) {
			return new \WP_Error( 'lfst_indexing_page', __( 'This page is not public, or search engines are asked not to index it.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$ready = $this->ready();
		$done  = is_wp_error( $ready ) ? $ready : Search_Console::check( $post );
		return is_wp_error( $done ) ? $done : array( 'message' => __( 'Google answered.', 'liteforge-site-tools' ) );
	}

	/**
	 * Whether Google can be asked.
	 *
	 * @return true|\WP_Error
	 */
	private function ready() {
		return '' !== Search_Console::property() ? true : new \WP_Error( 'lfst_indexing_google', __( 'Save a Google key and choose a Search Console property under Connections first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
	}

	/**
	 * What Google knows about the sitemap.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function sitemap() {
		$ready   = $this->ready();
		$sitemap = Pages::sitemap( Settings::get( $this )['sitemap'] );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		return '' !== $sitemap ? Search_Console::sitemap( $sitemap ) : new \WP_Error( 'lfst_sitemap', __( 'This site has no sitemap.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
	}

	/**
	 * Submits the sitemap to Google.
	 *
	 * @return array{message: string}|\WP_Error
	 */
	public function submit() {
		$ready   = $this->ready();
		$sitemap = Pages::sitemap( Settings::get( $this )['sitemap'] );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( '' === $sitemap || '' !== Pages::blocked() ) {
			return new \WP_Error( 'lfst_sitemap', '' === $sitemap ? __( 'This site has no sitemap.', 'liteforge-site-tools' ) : Pages::blocked(), array( 'status' => 409 ) );
		}
		$done = Search_Console::submit( $sitemap );
		return is_wp_error( $done ) ? $done : array( 'message' => __( 'Google received the sitemap. It decides when to read it.', 'liteforge-site-tools' ) );
	}
}
