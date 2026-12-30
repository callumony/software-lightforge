<?php
/**
 * Activity log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Activity;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who changed what, and when.
 */
final class Activity implements Module {

	private const CRON = 'lfst_activity_cleanup';
	private const PAGE = 50;

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'activity';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Activity log', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Records who changed content, plugins, users and settings, and when. It stores names of things, not their content, and no IP addresses.', 'liteforge-site-tools' );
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
				'days' => array(
					'type'        => 'integer',
					'title'       => __( 'Days to keep', 'liteforge-site-tools' ),
					/* translators: %s: number of events. */
					'description' => sprintf( __( 'At most %s events are kept; the oldest go first.', 'liteforge-site-tools' ), number_format_i18n( Log::MAX_ROWS ) ),
					'minimum'     => 7,
					'maximum'     => 730,
					'default'     => 90,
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
		Recorder::register();
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::CRON, fn() => Log::cleanup( (int) Settings::get( $this )['days'] ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'eraser' ) );
	}

	/**
	 * Schedules the daily cleanup.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Removes the scheduled cleanup.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	/**
	 * Registers the REST route.
	 *
	 * @return void
	 */
	public function routes(): void {
		register_rest_route(
			'liteforge/v1',
			'/activity',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => array( $this, 'find' ),
				'args'                => array(
					'event'  => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), array_keys( Recorder::events() ) ),
						'default' => '',
					),
					'user'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'search' => array(
						'type'      => 'string',
						'maxLength' => 200,
						'default'   => '',
					),
					'page'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			)
		);
	}

	/**
	 * One page of the log.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public function find( \WP_REST_Request $request ): array {
		$found  = Log::find( $request->get_params(), self::PAGE, ( $request['page'] - 1 ) * self::PAGE );
		$events = Recorder::events();
		$posts  = array_filter( array_column( $found['rows'], 'object' ), static fn( string $about ): bool => str_starts_with( $about, 'post:' ) );
		_prime_post_caches( array_unique( array_map( static fn( string $about ): int => (int) substr( $about, 5 ), $posts ) ), false, false );
		cache_users( array_unique( array_map( 'intval', array_column( $found['rows'], 'user_id' ) ) ) );
		$people = get_users(
			array(
				'capability' => 'edit_posts',
				'fields'     => array( 'ID', 'display_name' ),
				'number'     => 200,
			)
		);
		return array(
			'pages'  => (int) ceil( $found['total'] / self::PAGE ),
			'total'  => $found['total'],
			'events' => $events,
			'people' => array_map(
				static fn( $user ): array => array(
					'id'   => (int) $user->ID,
					'name' => $user->display_name,
				),
				$people
			),
			'items'  => array_map( fn( array $row ): array => $this->row( $row, $events ), $found['rows'] ),
		);
	}

	/**
	 * Prepares one event for the screen.
	 *
	 * @param array<string, string> $row    Stored event.
	 * @param array<string, string> $events Names of the events.
	 * @return array<string, mixed>
	 */
	private function row( array $row, array $events ): array {
		$user = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : false;
		$name = $user ? $user->display_name : __( 'Deleted user', 'liteforge-site-tools' );
		$link = '';
		if ( str_starts_with( $row['object'], 'post:' ) ) {
			$link = (string) get_edit_post_link( (int) substr( $row['object'], 5 ), 'raw' );
		}
		return array(
			'id'    => (int) $row['id'],
			'time'  => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row['time'] ),
			'user'  => (int) $row['user_id'] ? $name : __( 'The site', 'liteforge-site-tools' ),
			'event' => $events[ $row['event'] ] ?? $row['event'],
			'label' => $row['label'],
			'link'  => $link,
		);
	}

	/**
	 * Adds the log to WordPress's tool that erases personal data.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function eraser( $erasers ) {
		$erasers['lfst-activity'] = array(
			'eraser_friendly_name' => $this->title(),
			'callback'             => static function ( $email ): array {
				$user = get_user_by( 'email', $email );
				return array(
					'items_removed'  => $user && Log::forget( $user->ID ) > 0,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => true,
				);
			},
		);
		return $erasers;
	}
}
