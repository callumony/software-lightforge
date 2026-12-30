<?php
/**
 * Module definition.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Helps the owner write a privacy policy, a cookie policy and terms that match what the site does.
 */
final class Policies implements Module {

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'policies';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Privacy, cookie and terms pages', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Drafts a privacy policy, a cookie policy and terms from your answers and from what this site does. You check and publish them yourself.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. There are no switches: answers, drafts and reviews are stored on their own.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}

	/**
	 * Address of this screen.
	 *
	 * @return string
	 */
	public static function screen_url(): string {
		return admin_url( 'admin.php?page=liteforge-site-tools&tab=policies' );
	}

	/**
	 * Adds the module's hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( Versions::class, 'register' ) );
		Watch::register();
		add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
		add_action( 'admin_post_' . Download::ACTION, array( Download::class, 'send' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
	}

	/**
	 * Removes planned checks. Answers, drafts and pages stay.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		Watch::unschedule();
	}

	/**
	 * Text that WordPress and other plugins suggest for the privacy policy. Plugins offer it only on admin screens, so it
	 * is read here and not in a REST route.
	 *
	 * @return array<int, array{name: string, lines: string[]}>
	 */
	private static function suggestions(): array {
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		// Without a privacy page WordPress only returns the texts. With one it would also mark them as seen by the owner.
		add_filter( 'pre_option_wp_page_for_privacy_policy', '__return_zero' );
		$found = \WP_Privacy_Policy_Content::get_suggested_policy_text();
		remove_filter( 'pre_option_wp_page_for_privacy_policy', '__return_zero' );
		$list = array();
		foreach ( $found as $one ) {
			if ( empty( $one['removed'] ) ) {
				$list[] = array(
					'name'  => wp_strip_all_tags( (string) $one['plugin_name'] ),
					'lines' => Markup::lines( (string) $one['policy_text'] ),
				);
			}
		}
		return $list;
	}

	/**
	 * Supplies data to the settings panel.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		$data = array(
			'suggestions' => self::suggestions(),
			'today'       => wp_date( 'Y-m-d' ),
			'user'        => wp_get_current_user()->display_name,
		);
		wp_add_inline_script( 'lfst-policies-admin', 'window.lfstPolicies = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
