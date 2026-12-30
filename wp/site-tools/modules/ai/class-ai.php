<?php
/**
 * Writing help module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the owner's own account at an AI provider and offers suggestions in the block editor.
 */
final class Ai implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'ai';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Writing help (AI)', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Suggests wording, headlines, search descriptions and image descriptions in the editor, using your own account at an AI provider. Does nothing until you save a key.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$ids    = array( 'anthropic', 'openai', 'google', 'mistral', 'custom' );
		$models = array_fill_keys( $ids, '' );
		return array(
			'type'       => 'object',
			'properties' => array(
				'provider'      => array(
					'type'    => 'string',
					'title'   => __( 'Provider', 'liteforge-site-tools' ),
					'hidden'  => true,
					'default' => '',
					'enum'    => array_merge( array( '' ), $ids ),
				),
				'models'        => array(
					'type'                 => 'object',
					'title'                => __( 'Models', 'liteforge-site-tools' ),
					'hidden'               => true,
					'default'              => $models,
					'additionalProperties' => false,
					'properties'           => array_map(
						static fn() => array(
							'type'      => 'string',
							'maxLength' => 200,
						),
						$models
					),
				),
				'address'       => array(
					'type'      => 'string',
					'title'     => __( 'Address of the service', 'liteforge-site-tools' ),
					'hidden'    => true,
					'default'   => '',
					'maxLength' => 500,
				),
				'roles'         => array(
					'type'    => 'array',
					'title'   => __( 'Who may use writing help', 'liteforge-site-tools' ),
					'hidden'  => true,
					'default' => array( 'administrator', 'editor' ),
					'items'   => array( 'type' => 'string' ),
				),
				'monthly_limit' => array(
					'type'        => 'integer',
					'title'       => __( 'Requests per month', 'liteforge-site-tools' ),
					'description' => __( 'For everyone on this site together. When it is reached, writing help stops until the next month. Requests that fail at the provider count too, because they may cost money.', 'liteforge-site-tools' ),
					'default'     => 500,
					'minimum'     => 0,
					'maximum'     => 1000000,
				),
				'max_tokens'    => array(
					'type'        => 'integer',
					'title'       => __( 'Longest answer in tokens', 'liteforge-site-tools' ),
					'description' => __( 'A token is about four letters. This limits what one answer can cost. Many models think before they answer, and that counts too. If answers are cut off, raise this.', 'liteforge-site-tools' ),
					'default'     => 4000,
					'minimum'     => 100,
					'maximum'     => 32000,
				),
			),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{provider: string, models: array<string, string>, address: string, roles: string[], monthly_limit: int, max_tokens: int}
	 */
	public static function settings(): array {
		$module = Plugin::module( 'ai' );
		return Settings::get( $module instanceof self ? $module : new self() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
		add_action( 'deleted_user', array( Usage::class, 'forget_user' ) );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
	}

	/**
	 * Roles that can edit content.
	 *
	 * @return array<int, array{id: string, name: string}>
	 */
	public static function roles(): array {
		$roles = array();
		foreach ( wp_roles()->roles as $id => $role ) {
			if ( ! empty( $role['capabilities']['edit_posts'] ) ) {
				$roles[] = array(
					'id'   => $id,
					'name' => translate_user_role( $role['name'] ),
				);
			}
		}
		return $roles;
	}

	/**
	 * Whether a person has one of the chosen roles.
	 *
	 * @param \WP_User|false $user Person.
	 * @return bool
	 */
	public static function allows( $user ): bool {
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		$roles = $user->roles;
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			$roles[] = 'administrator';
		}
		return (bool) array_intersect( $roles, self::settings()['roles'] );
	}

	/**
	 * Checks what the schema cannot describe.
	 *
	 * @param array|\WP_Error $clean  Settings that passed the schema.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize( $clean, Module $module ) {
		if ( ! $module instanceof self || is_wp_error( $clean ) ) {
			return $clean;
		}
		$before = self::settings();
		if ( '' !== trim( $clean['address'] ) && $clean['address'] !== $before['address'] ) {
			$address = Providers::clean_address( $clean['address'] );
			if ( is_wp_error( $address ) ) {
				return $address;
			}
			$clean['address'] = $address;
		}
		$clean['address'] = trim( $clean['address'] );
		foreach ( $clean['models'] as $id => $model ) {
			$model = trim( $model );
			if ( '' !== $model && ! Models::is_name( $model ) ) {
				/* translators: %s: text that was entered. */
				return new \WP_Error( 'lfst_ai_model_name', sprintf( __( '"%s" is not a valid model name. Choose one from the list, or copy it from the documentation of the provider.', 'liteforge-site-tools' ), $model ), array( 'status' => 400 ) );
			}
			$clean['models'][ $id ] = $model;
		}
		// The list belongs to the old address.
		if ( $clean['address'] !== $before['address'] ) {
			Models::forget( 'custom' );
		}
		$clean['roles'] = array_values( array_intersect( array_column( self::roles(), 'id' ), $clean['roles'] ) );
		return $clean;
	}

	/**
	 * Loads the editor tools for people who may use them, once everything is set up.
	 *
	 * @return void
	 */
	public function editor_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! can_use() ) {
			return;
		}
		$connection = Client::connection();
		if ( is_wp_error( $connection ) ) {
			return;
		}
		Admin::enqueue( 'ai-editor' );
		$data = array(
			'provider' => Providers::name( $connection['id'] ),
			'host'     => Providers::host( $connection['id'] ),
			'seo'      => Plugin::is_enabled( 'seo' ),
			'tones'    => array_map( static fn( array $tone ): string => $tone['label'], Tasks::tones() ),
		);
		wp_add_inline_script( 'lfst-ai-editor', 'window.lfstAi = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Suggests text for the site's privacy policy.
	 *
	 * @return void
	 */
	public function policy_text(): void {
		$connection = Client::connection();
		if ( is_wp_error( $connection ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			$this->title(),
			/* translators: %s: provider name. */
			'<p>' . esc_html( sprintf( __( 'People who write for this site can send text and images from its pages to %s to get suggestions. The site counts how many requests each of them makes in a month, and does not store the texts or the answers.', 'liteforge-site-tools' ), Providers::name( $connection['id'] ) ) ) . '</p>'
		);
	}
}
