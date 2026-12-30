<?php
/**
 * Module definition.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Accessible forms built from blocks, delivered by email.
 */
final class Forms_Module implements Module {

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'forms';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Forms', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Contact and enquiry forms made from blocks, sent to you by email.', 'liteforge-site-tools' );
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
				'recipients'      => array(
					'type'        => 'array',
					'title'       => __( 'Recipients', 'liteforge-site-tools' ),
					'description' => __( 'People who receive messages. Forms refer to them by key, so addresses never appear in your pages.', 'liteforge-site-tools' ),
					'default'     => array(),
					'maxItems'    => 50,
					'items'       => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'key'   => array(
								'type'     => 'string',
								'required' => true,
							),
							'label' => array(
								'type'     => 'string',
								'required' => true,
							),
							'email' => array(
								'type'     => 'string',
								'required' => true,
							),
						),
					),
				),
				'linkLimit'       => array(
					'type'        => 'integer',
					'title'       => __( 'Links allowed in one message', 'liteforge-site-tools' ),
					'description' => __( 'Messages with more links than this are refused. Web address fields are not counted.', 'liteforge-site-tools' ),
					'default'     => 3,
					'minimum'     => 0,
					'maximum'     => 100,
				),
				'minSeconds'      => array(
					'type'        => 'integer',
					'title'       => __( 'Minimum seconds before sending', 'liteforge-site-tools' ),
					'description' => __( 'Forms sent faster than this are refused, because only scripts are that quick.', 'liteforge-site-tools' ),
					'default'     => 3,
					'minimum'     => 0,
					'maximum'     => 60,
				),
				'throttleMax'     => array(
					'type'        => 'integer',
					'title'       => __( 'Messages allowed per visitor', 'liteforge-site-tools' ),
					'description' => __( 'Counted per network address in the period below. The address is stored only as a salted hash that expires.', 'liteforge-site-tools' ),
					'default'     => 5,
					'minimum'     => 1,
					'maximum'     => 1000,
				),
				'throttleMinutes' => array(
					'type'    => 'integer',
					'title'   => __( 'Period in minutes', 'liteforge-site-tools' ),
					'default' => 10,
					'minimum' => 1,
					'maximum' => 1440,
				),
				'uploadMaxMb'     => array(
					'type'        => 'integer',
					'title'       => __( 'Largest file in megabytes', 'liteforge-site-tools' ),
					'description' => __( 'Used only by forms with a file field. Your server may set a lower limit.', 'liteforge-site-tools' ),
					'default'     => 5,
					'minimum'     => 1,
					'maximum'     => 100,
				),
				'uploadTypes'     => array(
					'type'        => 'array',
					'title'       => __( 'File types accepted', 'liteforge-site-tools' ),
					'description' => __( 'The content of each file is checked, not just its name.', 'liteforge-site-tools' ),
					'default'     => array( 'pdf', 'jpg', 'png', 'webp' ),
					'uniqueItems' => true,
					'items'       => array(
						'type' => 'string',
						'enum' => array_keys( Uploads::TYPES ),
					),
				),
				'retentionDays'   => array(
					'type'        => 'integer',
					'title'       => __( 'Days to keep stored messages', 'liteforge-site-tools' ),
					'description' => __( 'Applies to forms set to store messages. Older messages and their files are deleted daily.', 'liteforge-site-tools' ),
					'default'     => 30,
					'minimum'     => 1,
					'maximum'     => 3650,
				),
			),
		);
	}

	/**
	 * Adds the module's hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( Renderer::class, 'register_blocks' ) );
		add_action( 'init', array( Entries::class, 'schedule' ) );
		Entries::register_trash();
		Library::register();
		add_action( 'template_redirect', array( Submission::class, 'load_result' ), 1 );
		add_action( 'rest_api_init', array( Submission::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( Admin_Api::class, 'register_routes' ) );
		add_action( 'admin_post_lfst_form', array( Submission::class, 'handle_post' ) );
		add_action( 'admin_post_nopriv_lfst_form', array( Submission::class, 'handle_post' ) );
		add_action( 'admin_post_lfst_forms_export', array( Admin_Api::class, 'export_csv' ) );
		add_action( 'admin_post_lfst_forms_file', array( Admin_Api::class, 'download_file' ) );
		add_filter( 'lfst_sanitize_settings', array( self::class, 'sanitize_settings' ), 10, 2 );
		add_filter( 'lfst_consent_services', array( self::class, 'consent_service' ) );
	}

	/**
	 * Creates the message table and schedules cleanup.
	 *
	 * @return void
	 */
	public function activate(): void {
		Entries::install();
		Entries::schedule();
	}

	/**
	 * Clears the cleanup event.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Entries::CRON );
	}

	/**
	 * Current settings of this module.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		return Settings::get( Plugin::module( 'forms' ) );
	}

	/**
	 * Checks recipients, which the JSON schema cannot fully describe.
	 *
	 * @param array|\WP_Error $clean  Settings after schema validation.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public static function sanitize_settings( $clean, Module $module ) {
		if ( 'forms' !== $module->id() || is_wp_error( $clean ) ) {
			return $clean;
		}
		$seen = array();
		foreach ( $clean['recipients'] as $i => $recipient ) {
			$key   = sanitize_title( $recipient['key'] );
			$email = trim( $recipient['email'] );
			if ( ! is_email( $email ) ) {
				/* translators: %d: position in the recipient list. */
				return new \WP_Error( 'lfst_recipient_email', sprintf( __( 'Recipient %d needs a valid email address, for example name@example.com.', 'liteforge-site-tools' ), $i + 1 ), array( 'status' => 400 ) );
			}
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				/* translators: %d: position in the recipient list. */
				return new \WP_Error( 'lfst_recipient_key', sprintf( __( 'Recipient %d needs its own key, made of letters, digits and dashes.', 'liteforge-site-tools' ), $i + 1 ), array( 'status' => 400 ) );
			}
			$seen[ $key ]              = true;
			$clean['recipients'][ $i ] = array(
				'key'   => $key,
				'label' => sanitize_text_field( $recipient['label'] ),
				'email' => $email,
			);
		}
		$clean['recipients'] = array_values( $clean['recipients'] );
		return $clean;
	}

	/**
	 * Lists forms as strictly necessary, so the consent module never blocks them.
	 *
	 * @param array<int, array<string, mixed>> $services Services known so far.
	 * @return array<int, array<string, mixed>>
	 */
	public static function consent_service( array $services ): array {
		$services[] = array(
			'id'       => 'lfst-forms',
			'name'     => __( 'Forms', 'liteforge-site-tools' ),
			'provider' => get_bloginfo( 'name' ),
			'category' => 'necessary',
			'purpose'  => __( 'Sends a message when the visitor submits a form. Sets no cookies.', 'liteforge-site-tools' ),
			'cookies'  => array(),
			'duration' => '',
		);
		return $services;
	}
}
