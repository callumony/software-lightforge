<?php
/**
 * Speed module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Measures pages, explains what slows them down and offers fixes that can be undone.
 */
final class Performance implements Module {

	private const ENABLED = 'lfst_enabled_modules';

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'performance';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Speed', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Measures how fast a page loads, says what slows it down and how to fix it, and keeps earlier results to compare.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. The screen of this feature shows every setting itself.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$switches   = array(
			'no_emoji'       => array( __( 'Do not load the emoji script', 'liteforge-site-tools' ), __( 'WordPress adds a small script that draws emoji as pictures in old browsers. Without it, emoji still work in every current browser. A very old browser may show an empty box for the newest ones.', 'liteforge-site-tools' ) ),
			'no_embed'       => array( __( 'Load the embed script only where it is used', 'liteforge-site-tools' ), __( 'This script shows posts from other WordPress sites inside your pages. WordPress already loads it only where needed, but some themes and plugins load it everywhere. This removes it from pages without such a post. An embedded post that a plugin adds in an unusual way may show only a link.', 'liteforge-site-tools' ) ),
			'slow_heartbeat' => array( __( 'Slow down background requests in the dashboard', 'liteforge-site-tools' ), __( 'Open WordPress screens contact the server every 10 to 60 seconds. This makes it once a minute, which helps on a small server when several people work at once. Visitors do not notice it. You see up to a minute later that somebody else is editing the same page or that you have been signed out. Automatic drafts in the classic editor are also saved less often.', 'liteforge-site-tools' ) ),
			'lazy_pictures'  => array( __( 'Load pictures further down only when they are needed', 'liteforge-site-tools' ), __( 'The first large picture of a page always loads at once, even if a block or plugin says otherwise. From the fourth picture on, pictures wait until the visitor scrolls near them. Only pictures with a known size are changed, so the page does not jump. A slider made by a plugin may show an empty picture for a moment.', 'liteforge-site-tools' ) ),
		);
		$properties = array();
		foreach ( $switches as $key => list( $title, $description ) ) {
			$properties[ $key ] = array(
				'type'        => 'boolean',
				'title'       => $title,
				'description' => $description,
				'default'     => false,
			);
		}
		$text                        = array(
			'type'      => 'string',
			'maxLength' => 2000,
			'default'   => '',
		);
		$properties['preload']       = array(
			'type'     => 'array',
			'title'    => __( 'Files loaded early', 'liteforge-site-tools' ),
			'hidden'   => true,
			'default'  => array(),
			'maxItems' => 40,
			'items'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'page'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => Page::PATTERN,
					),
					'kind'   => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'font', 'image' ),
					),
					'url'    => array( 'required' => true ) + $text,
					'srcset' => array( 'maxLength' => 8000 ) + $text,
					'sizes'  => $text,
					'media'  => array(
						'type'    => 'string',
						'enum'    => array( '', '(max-width: 767px)', '(min-width: 768px)' ),
						'default' => '',
					),
				),
			),
		);
		$properties['visits']        = array(
			'type'        => 'boolean',
			'title'       => __( 'Measure real visits', 'liteforge-site-tools' ),
			'description' => __( 'The browsers of some visitors send three figures to this site when they leave a page: how long the largest element took to appear, how much the page jumped and how quickly it reacted to clicks. No cookies are used, and no network addresses or anything else about visitors is stored. Only counts per page and day are kept, for 30 days. Nothing goes to another company. Some countries ask you to mention this in your privacy policy.', 'liteforge-site-tools' ),
			'default'     => false,
		);
		$properties['visits_sample'] = array(
			'type'        => 'integer',
			'title'       => __( 'Visits to measure, in percent', 'liteforge-site-tools' ),
			'description' => __( 'Use 100 on a small site to have enough visits sooner. Use less on a busy site, because each measured visit is one more request to your server. At most 120 are accepted per minute.', 'liteforge-site-tools' ),
			'minimum'     => 1,
			'maximum'     => 100,
			'default'     => 25,
		);
		return array(
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Current settings. Call it from init on, because the labels are translated.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		$settings            = Settings::get( new self() );
		$settings['preload'] = array_map(
			static fn( $entry ) => $entry + array(
				'srcset' => '',
				'sizes'  => '',
				'media'  => '',
			),
			array_filter( (array) $settings['preload'], static fn( $entry ) => is_array( $entry ) && isset( $entry['page'], $entry['kind'], $entry['url'] ) )
		);
		return $settings;
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Probe::register();
		add_action( 'init', array( Fixes::class, 'start' ), 1 );
		add_action( 'wp_enqueue_scripts', array( Visits::class, 'enqueue' ) );
		add_action( Visits::CRON, array( Visits::class, 'cleanup' ) );
		add_action( 'admin_init', array( self::class, 'admin' ) );
		add_action( 'rest_api_init', array( Rest::class, 'routes' ) );
		add_filter( 'lfst_sanitize_settings', array( self::class, 'sanitize' ), 10, 2 );
		add_filter( 'lfst_restore_record', array( Checks::class, 'restore' ), 10, 4 );
		add_filter( 'lfst_trash_types', array( Checks::class, 'trash_type' ) );
		add_action( 'update_option_' . self::ENABLED, array( self::class, 'switched' ), 10, 2 );
		add_action( 'add_option_' . self::ENABLED, array( self::class, 'switched' ), 10, 2 );
	}

	/**
	 * Schedules the cleanup and suggests text for the privacy policy.
	 *
	 * @return void
	 */
	public static function admin(): void {
		$on = self::settings()['visits'];
		if ( $on || Visits::installed() ) {
			Visits::schedule();
		}
		if ( $on && function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				__( 'Speed', 'liteforge-site-tools' ),
				'<p>' . esc_html(
					sprintf(
						/* translators: %d: number of days. */
						__( 'To find slow pages, we measure for some visits how fast a page appears and reacts. We store only how often each speed occurred per page and day, for %d days. We use no cookies for this and store no network address or anything else that identifies you.', 'liteforge-site-tools' ),
						Visits::DAYS
					)
				) . '</p>'
			);
		}
	}

	/**
	 * Checks the files that are loaded early.
	 *
	 * @param array|\WP_Error $values Settings after validation.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public static function sanitize( $values, $module ) {
		if ( ! is_array( $values ) || 'performance' !== $module->id() ) {
			return $values;
		}
		$known = self::settings()['preload'];
		$list  = array();
		foreach ( $values['preload'] as $entry ) {
			$entry = array(
				'page'   => $entry['page'],
				'kind'   => $entry['kind'],
				'url'    => $entry['url'],
				'srcset' => $entry['srcset'] ?? '',
				'sizes'  => $entry['sizes'] ?? '',
				'media'  => $entry['media'] ?? '',
			);
			// An entry that was fine when it was added must not block other changes after its page is gone.
			$clean = in_array( $entry, $known, true ) ? $entry : Fixes::clean( $entry );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$list[ $clean['page'] . '|' . $clean['url'] . '|' . $clean['media'] ] = $clean;
		}
		$values['preload'] = array_values( $list );
		return $values;
	}

	/**
	 * Removes the scheduled cleanup. Settings and results stay.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Visits::CRON );
	}

	/**
	 * Cleans up when this feature is turned off in the list of features.
	 *
	 * @param mixed $before Earlier list, or the option name.
	 * @param mixed $after  New list.
	 * @return void
	 */
	public static function switched( $before, $after ): void {
		if ( is_array( $after ) && ! in_array( 'performance', $after, true ) ) {
			( new self() )->deactivate();
		}
	}
}
