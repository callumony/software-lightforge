<?php
/**
 * Publishing checks module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Checks content against the owner's list of must-haves before it is published, and keeps a log.
 */
final class Checklist implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'checklist';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Publishing checks', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Checks posts and pages against your list of must-haves before they are published, and keeps a log.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$routes = array_diff_key( Log::routes(), array( 'scan' => 1 ) );
		$flag   = static fn( string $title, string $description, bool $value ): array => array(
			'type'        => 'boolean',
			'title'       => $title,
			'description' => $description,
			'default'     => $value,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'checks'          => array(
					'type'    => 'array',
					'title'   => __( 'Checks', 'liteforge-site-tools' ),
					'hidden'  => true,
					'default' => array(),
					'items'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'id'      => array(
								'type'      => 'string',
								'maxLength' => 60,
							),
							'kind'    => array(
								'type' => 'string',
								'enum' => array( 'check', ...Checks::KINDS ),
							),
							'label'   => array( 'type' => 'string' ),
							'text'    => array( 'type' => 'string' ),
							'levels'  => array(
								'type'                 => 'object',
								'additionalProperties' => array(
									'type' => 'string',
									'enum' => Checks::LEVELS,
								),
							),
							'options' => array( 'type' => 'object' ),
						),
					),
				),
				'on_publish'      => $flag( __( 'Check when content is published', 'liteforge-site-tools' ), __( 'Also covers scheduled content at the moment it goes live.', 'liteforge-site-tools' ), true ),
				'on_schedule'     => $flag( __( 'Check when content is scheduled', 'liteforge-site-tools' ), __( 'So the author can still fix problems.', 'liteforge-site-tools' ), true ),
				'on_update'       => $flag( __( 'Check when published content is updated', 'liteforge-site-tools' ), __( 'The block editor asks before saving. Published content is never taken offline and can always be updated.', 'liteforge-site-tools' ), false ),
				'hold'            => array(
					'type'        => 'array',
					'title'       => __( 'Stop publishing when a must-have is missing', 'liteforge-site-tools' ),
					'description' => __( 'The content is then kept as a draft, unless somebody chooses to publish anyway. Ways that are not ticked publish as usual, and the missing must-haves are only recorded in the log. Apps and commands cannot always show why something was not published, so the dashboard shows a message instead.', 'liteforge-site-tools' ),
					'default'     => array( 'editor', 'classic', 'quick', 'bulk' ),
					'uniqueItems' => true,
					'items'       => array(
						'type'      => 'string',
						'enum'      => array_keys( $routes ),
						'enumNames' => array_values( $routes ),
					),
				),
				'reason_required' => $flag( __( 'Ask for a reason to publish anyway', 'liteforge-site-tools' ), __( 'When this is off, the author can leave the reason empty.', 'liteforge-site-tools' ), false ),
				'log_days'        => array(
					'type'        => 'integer',
					'title'       => __( 'Days to keep the audit log', 'liteforge-site-tools' ),
					'description' => __( 'Older entries are deleted once a day. The log holds the name of the person who published.', 'liteforge-site-tools' ),
					'default'     => 365,
					'minimum'     => 1,
					'maximum'     => 3650,
				),
			),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{checks: array, on_publish: bool, on_schedule: bool, on_update: bool, hold: string[], reason_required: bool, log_days: int}
	 */
	public static function settings(): array {
		$module = Plugin::module( 'checklist' );
		return Settings::get( $module instanceof self ? $module : new self() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Gate::register();
		Screens::register();
		add_action( 'init', array( Log::class, 'schedule' ) );
		add_action( 'rest_api_init', array( Api::class, 'register_routes' ) );
		add_action( 'admin_post_lfst_checklist_export', array( Csv::class, 'export' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
		add_filter( 'is_protected_meta', array( $this, 'protect_meta' ), 10, 2 );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize_settings' ), 10, 2 );
		add_filter( 'lfst_restore_record', array( $this, 'restore' ), 10, 4 );
		add_filter( 'lfst_trash_types', array( $this, 'trash_type' ) );
	}

	/**
	 * Creates the log table.
	 *
	 * @return void
	 */
	public function activate(): void {
		Log::install();
	}

	/**
	 * Removes the scheduled clean-up.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Log::CRON );
	}

	/**
	 * Keeps the fields of this module out of the Custom Fields box.
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $key          Meta key.
	 * @return bool
	 */
	public function protect_meta( $is_protected, $key ): bool {
		return $is_protected || str_starts_with( (string) $key, '_lfst_checklist_' );
	}

	/**
	 * Cleans the list of checks. Own checks that were removed go to the trash bin when it is available.
	 *
	 * @param array|\WP_Error $settings Settings after schema validation.
	 * @param Module          $module   Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize_settings( $settings, Module $module ) {
		if ( $module->id() !== $this->id() || is_wp_error( $settings ) ) {
			return $settings;
		}
		$checks = Checks::sanitize( $settings['checks'] );
		if ( is_wp_error( $checks ) ) {
			return $checks;
		}
		$settings['checks'] = $checks;
		$kept               = array_column( $checks, 'id' );
		foreach ( self::settings()['checks'] as $item ) {
			if ( 'check' !== $item['kind'] && ! in_array( $item['id'], $kept, true ) ) {
				/** This filter is documented in modules/redirects/class-redirects.php */
				apply_filters( 'lfst_trash_record', false, 'checklist_item', $item['id'], $item['label'], $item );
			}
		}
		return $settings;
	}

	/**
	 * Names own checks in the trash bin.
	 *
	 * @param array<string, array{label?: string, capability?: string}> $types Record types.
	 * @return array<string, array{label?: string, capability?: string}>
	 */
	public function trash_type( $types ): array {
		return array( 'checklist_item' => array( 'label' => __( 'Publishing check', 'liteforge-site-tools' ) ) ) + (array) $types;
	}

	/**
	 * Restores an own check from the trash bin.
	 *
	 * @param bool|\WP_Error       $restored Result so far.
	 * @param string               $type     Record type.
	 * @param int|string           $id       Item identifier.
	 * @param array<string, mixed> $data     Data given to the bin.
	 * @return bool|\WP_Error
	 */
	public function restore( $restored, $type, $id, $data ) {
		if ( 'checklist_item' !== $type || true === $restored ) {
			return $restored;
		}
		$checks   = self::settings()['checks'];
		$checks[] = array( 'id' => (string) $id ) + (array) $data;
		$saved    = Settings::update( $this, array( 'checks' => $checks ) );
		return is_wp_error( $saved ) ? $saved : true;
	}

	/**
	 * Supplies data to the settings panel.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		$types = array();
		foreach ( Checks::types() as $type ) {
			$types[] = array(
				'value' => $type,
				'label' => get_post_type_object( $type )->labels->name,
			);
		}
		// Posts and pages first, as they matter to every site.
		usort( $types, static fn( array $a, array $b ): int => (int) in_array( $b['value'], array( 'post', 'page' ), true ) <=> (int) in_array( $a['value'], array( 'post', 'page' ), true ) );
		$data = array(
			'checks'    => array_map( static fn( array $check ): array => array_diff_key( $check, array( 'callback' => 1 ) ), Checks::all() ),
			'types'     => $types,
			'outcomes'  => Log::outcomes(),
			'routes'    => Log::routes(),
			'statuses'  => Csv::statuses(),
			'exportUrl' => add_query_arg(
				array(
					'action'   => 'lfst_checklist_export',
					'_wpnonce' => wp_create_nonce( 'lfst_checklist_export' ),
				),
				admin_url( 'admin-post.php' )
			),
		);
		wp_add_inline_script( 'lfst-checklist-admin', 'window.lfstChecklistAdmin = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
