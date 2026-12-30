<?php
/**
 * Redirects module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sends visitors from old addresses to new ones and lists addresses that were not found.
 */
final class Redirects implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'redirects';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Redirects', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Sends visitors from old addresses to new ones, and lists addresses that were not found.', 'liteforge-site-tools' );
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
				'auto_redirect'    => array(
					'type'        => 'boolean',
					'title'       => __( 'Redirect pages when their address changes', 'liteforge-site-tools' ),
					'description' => __( 'Includes the pages below them. WordPress already does this for posts.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'log_404'          => array(
					'type'        => 'boolean',
					'title'       => __( 'Record addresses that were not found', 'liteforge-site-tools' ),
					'description' => __( 'Stores the address, a count, the dates and the path of the linking page. IP addresses, browsers and search terms are not stored.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'log_days'         => array(
					'type'        => 'integer',
					'title'       => __( 'Days to keep a recorded address', 'liteforge-site-tools' ),
					/* translators: %s: number of addresses. */
					'description' => sprintf( __( 'Counted from the last visit. At most %s addresses are kept; the least used go first.', 'liteforge-site-tools' ), number_format_i18n( Missing_Log::MAX_ROWS ) ),
					'default'     => 30,
					'minimum'     => 1,
					'maximum'     => 365,
				),
				'log_noise_filter' => array(
					'type'        => 'boolean',
					'title'       => __( 'Leave out scanners and automatic requests', 'liteforge-site-tools' ),
					'description' => __( 'Skips known tools and addresses that attackers try. Search engines are still recorded, because they show which old addresses matter.', 'liteforge-site-tools' ),
					'default'     => true,
				),
			),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{auto_redirect: bool, log_404: bool, log_days: int, log_noise_filter: bool}
	 */
	public static function settings(): array {
		$module = Plugin::module( 'redirects' );
		return Settings::get( $module instanceof self ? $module : new self() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'do_parse_request', array( Runner::class, 'handle' ), 1 );
		add_action( 'init', array( $this, 'setup' ), 1 );
		add_action( Missing_Log::CRON, array( Missing_Log::class, 'cleanup' ) );
		add_action( 'rest_api_init', array( Api::class, 'register_routes' ) );
		add_action( 'admin_post_lfst_redirects_export', array( Csv::class, 'export' ) );
		add_action( 'admin_notices', array( Watcher::class, 'notice' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
		add_action(
			'lfst_import_redirects',
			function ( $redirects ): void {
				$this->import( $redirects );
			}
		);
		add_filter( 'lfst_restore_record', array( $this, 'restore' ), 10, 4 );
		add_filter( 'lfst_trash_types', array( $this, 'trash_type' ) );
	}

	/**
	 * Adds the hooks that depend on settings. Runs on init, because settings labels are translated.
	 *
	 * @return void
	 */
	public function setup(): void {
		$settings = self::settings();
		Watcher::register( $settings['auto_redirect'] );
		if ( $settings['log_404'] ) {
			// After every redirect WordPress makes itself, the last of which runs at 1000.
			add_action( 'template_redirect', array( Missing_Log::class, 'record' ), 1001 );
		}
		Missing_Log::schedule();
	}

	/**
	 * Creates the tables.
	 *
	 * @return void
	 */
	public function activate(): void {
		Store::install();
		Store::rebuild();
	}

	/**
	 * Removes the scheduled cleanup.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Missing_Log::CRON );
	}

	/**
	 * Address of the redirects tab.
	 *
	 * @param array<string, string> $args Extra query arguments, such as from.
	 * @return string
	 */
	public static function screen_url( array $args = array() ): string {
		return add_query_arg( array_map( 'rawurlencode', array( 'tab' => 'redirects' ) + $args ), admin_url( 'admin.php?page=liteforge-site-tools' ) );
	}

	/**
	 * Supplies data to the settings panel.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		$data = array(
			'home'      => Path::base(),
			'exportUrl' => add_query_arg(
				array(
					'action'   => 'lfst_redirects_export',
					'_wpnonce' => wp_create_nonce( 'lfst_redirects_export' ),
				),
				admin_url( 'admin-post.php' )
			),
			'pretty'    => (bool) get_option( 'permalink_structure' ),
		);
		wp_add_inline_script( 'lfst-redirects-admin', 'window.lfstRedirects = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Adds redirects found while converting a site. Old addresses that already have a redirect are left alone, so
	 * running this twice changes nothing.
	 *
	 * Runs on the lfst_import_redirects action. The caller is responsible for permission checks. Targets on another
	 * site are refused, because only the owner may add those.
	 *
	 * @param array<int, array{from: string, to: string, status?: int}> $redirects Paths relative to the home address.
	 * @return array{created: int, skipped: int, errors: array<string, string>} Errors by old address.
	 */
	public function import( $redirects ): array {
		$result = array(
			'created' => 0,
			'skipped' => 0,
			'errors'  => array(),
		);
		$known  = Store::all();
		$hashes = array_flip( array_map( static fn( Rule $rule ): string => $rule->hash(), $known ) );
		$new    = array();
		foreach ( is_array( $redirects ) ? $redirects : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['from'] ?? null ) || ! is_string( $entry['to'] ?? null ) ) {
				continue;
			}
			$rule = Rule::make(
				array(
					'source' => $entry['from'],
					'target' => $entry['to'],
					'status' => $entry['status'] ?? 301,
				),
				'setup'
			);
			if ( is_wp_error( $rule ) ) {
				$result['errors'][ $entry['from'] ] = $rule->get_error_message();
				continue;
			}
			if ( isset( $hashes[ $rule->hash() ] ) || count( $known ) + count( $new ) >= Store::MAX_RULES ) {
				++$result['skipped'];
				continue;
			}
			$rule->origin            = 'setup';
			$hashes[ $rule->hash() ] = true;
			if ( '' !== $rule->target && ! preg_match( '/[?#]/', $rule->target ) ) {
				$post_id = url_to_postid( Path::url( $rule->target ) );
				if ( $post_id && is_post_publicly_viewable( $post_id ) ) {
					$rule->post_id = $post_id;
					$rule->target  = '';
				}
			}
			$new[] = $rule;
		}
		$source = new Memory_Source( array_merge( $known, $new ) );
		foreach ( $new as $i => $rule ) {
			$issue = Checker::path_issue( $rule, $source, false );
			if ( $issue && 'error' === $issue['level'] ) {
				$result['errors'][ $rule->source ] = $issue['message'];
				unset( $new[ $i ] );
			}
		}
		$result['created'] = $new ? Store::insert( array_values( $new ) ) : 0;
		return $result;
	}

	/**
	 * Deletes redirects. Those made by a person go to the trash bin when it is available.
	 *
	 * @param int[] $ids Identifiers.
	 * @return int Number deleted.
	 */
	public static function remove( array $ids ): int {
		$rules = array_filter( array_map( array( Store::class, 'get' ), array_unique( $ids ) ) );
		foreach ( $rules as $rule ) {
			/**
			 * Offers a record to the trash bin before it is deleted.
			 *
			 * @param bool   $stored Whether the bin has kept a copy.
			 * @param string $type   Record type.
			 * @param int    $id     Record identifier.
			 * @param string $label  Description shown in the bin.
			 * @param array  $data   Everything needed to restore the record.
			 */
			apply_filters( 'lfst_trash_record', false, 'redirect', $rule->id, $rule->label(), $rule->to_row() );
		}
		Store::delete( array_map( static fn( Rule $rule ): int => $rule->id, $rules ) );
		return count( $rules );
	}

	/**
	 * Names redirects in the trash bin.
	 *
	 * @param array<string, array{label?: string, capability?: string}> $types Record types.
	 * @return array<string, array{label?: string, capability?: string}>
	 */
	public function trash_type( $types ): array {
		return array( 'redirect' => array( 'label' => __( 'Redirect', 'liteforge-site-tools' ) ) ) + (array) $types;
	}

	/**
	 * Restores a redirect from the trash bin.
	 *
	 * @param bool|\WP_Error       $restored Result so far.
	 * @param string               $type     Record type.
	 * @param int|string           $id       Record identifier.
	 * @param array<string, mixed> $data     Data given to the bin.
	 * @return bool|\WP_Error
	 */
	public function restore( $restored, $type, $id, $data ) {
		if ( 'redirect' !== $type || true === $restored ) {
			return $restored;
		}
		$old  = Rule::from_row( is_array( $data ) ? $data : array() );
		$rule = Rule::make( $old->to_row(), 'stored' );
		if ( is_wp_error( $rule ) && $old->post_id && ! get_post( $old->post_id ) ) {
			return new \WP_Error( 'lfst_redirect_target_missing', __( 'The page this redirect leads to no longer exists. Restore the page first, or add a new redirect.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$rule->id        = (int) $id;
		$rule->hits      = $old->hits;
		$rule->last_used = preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $old->last_used ) ? $old->last_used : '';
		$rule->origin    = in_array( $old->origin, array( 'manual', 'auto', 'import', 'setup' ), true ) ? $old->origin : 'manual';
		foreach ( Checker::issues( $rule, Store::all() ) as $issue ) {
			if ( 'error' === $issue['level'] ) {
				return new \WP_Error( 'lfst_redirect_' . $issue['code'], $issue['message'], array( 'status' => 409 ) );
			}
		}
		return Store::restore( $rule ) ? true : new \WP_Error( 'lfst_redirect_not_saved', __( 'The redirect could not be saved. Try again.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
	}
}
