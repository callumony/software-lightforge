<?php
/**
 * Media module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Folders, WebP conversion, default alt text and file tools for the Media Library.
 */
final class Media implements Module {

	/** Slug of the screen below Media. */
	private const PAGE = 'lfst-media-tools';

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'media';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Media library', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Folders for files, smaller WebP images and a default alt text for every upload.', 'liteforge-site-tools' );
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
				'optimize'      => array(
					'type'        => 'boolean',
					'title'       => __( 'Convert new JPEG and PNG images to WebP', 'liteforge-site-tools' ),
					'description' => __( 'Every size is converted. A file is only replaced when the WebP version is smaller and looks the same in an automatic comparison.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'quality'       => array(
					'type'        => 'integer',
					'title'       => __( 'WebP quality', 'liteforge-site-tools' ),
					'description' => __( 'From 40 to 100. Around 82 suits most photos; higher values make larger files.', 'liteforge-site-tools' ),
					'default'     => 82,
					'minimum'     => 40,
					'maximum'     => 100,
				),
				'max_dimension' => array(
					'type'        => 'integer',
					'title'       => __( 'Largest width or height in pixels', 'liteforge-site-tools' ),
					'description' => __( 'Larger images are scaled down. Smaller images are never enlarged. Use 0 for no limit.', 'liteforge-site-tools' ),
					'default'     => 2560,
					'minimum'     => 0,
					'maximum'     => 20000,
				),
				'keep_original' => array(
					'type'        => 'boolean',
					'title'       => __( 'Keep the uploaded original', 'liteforge-site-tools' ),
					'description' => __( 'Needed to restore an image later. It uses extra disk space, and it still contains camera and location data. Anyone who guesses its address can open it.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'alt_auto'      => array(
					'type'        => 'boolean',
					'title'       => __( 'Give every new image an alt text', 'liteforge-site-tools' ),
					'description' => __( 'Used only when none is supplied. Existing alt text is never changed.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'alt_template'  => array(
					'type'        => 'string',
					'title'       => __( 'Alt text template', 'liteforge-site-tools' ),
					// translators: The words between percent signs are typed exactly like this and must not be translated.
					'description' => __( 'Variables: %title%, %1$filename%, %page% (page the image was uploaded to) and %2$sitename%.', 'liteforge-site-tools' ),
					'default'     => '%title%',
					'maxLength'   => 200,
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
		Folders::register();
		Optimizer::register();
		Alt_Text::register();
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize_settings' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'page_assets' ) );
		add_action( 'lfst_admin_assets', array( $this, 'settings_assets' ) );
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_details_link' ), 20, 2 );
		add_filter( 'media_row_actions', array( $this, 'add_row_action' ), 10, 2 );
	}

	/**
	 * Checks values that depend on each other.
	 *
	 * @param array|\WP_Error $settings Settings after schema validation.
	 * @param Module          $module   Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize_settings( $settings, Module $module ) {
		if ( $module->id() !== $this->id() || is_wp_error( $settings ) ) {
			return $settings;
		}
		if ( $settings['max_dimension'] > 0 && $settings['max_dimension'] < 320 ) {
			return new \WP_Error( 'lfst_max_dimension', __( 'Set the largest width or height to at least 320 pixels, or to 0 for no limit.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		// WordPress would read "%fi" as an encoded character and remove it.
		$template = trim( wp_strip_all_tags( $settings['alt_template'], true ) );
		preg_match_all( '/%([a-z_]+)%/i', $template, $used );
		$unknown = array_diff( $used[1], Alt_Text::VARIABLES );
		if ( $unknown ) {
			return new \WP_Error(
				'lfst_unknown_variable',
				sprintf(
					/* translators: 1: unknown variable, 2: list of valid variables. */
					__( '%1$s is not a variable. Use one of these: %2$s.', 'liteforge-site-tools' ),
					'%' . reset( $unknown ) . '%',
					'%' . implode( '%, %', Alt_Text::VARIABLES ) . '%'
				),
				array( 'status' => 400 )
			);
		}
		if ( $settings['alt_auto'] && '' === $template ) {
			return new \WP_Error( 'lfst_empty_template', __( 'Enter an alt text template, for example %title%, or turn default alt text off.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$settings['alt_template'] = $template;
		return $settings;
	}

	/**
	 * Adds the screen below Media.
	 *
	 * @return void
	 */
	public function menu(): void {
		add_media_page(
			__( 'Alt text and files', 'liteforge-site-tools' ),
			__( 'Alt text and files', 'liteforge-site-tools' ),
			'upload_files',
			self::PAGE,
			static function () {
				echo '<div class="wrap"><h1>' . esc_html__( 'Alt text and files', 'liteforge-site-tools' ) . '</h1><div id="lfst-media-tools"></div></div>';
			}
		);
	}

	/**
	 * Address of the screen below Media.
	 *
	 * @param int $id Attachment to show, or 0.
	 * @return string
	 */
	public static function page_url( int $id = 0 ): string {
		return add_query_arg(
			array_filter(
				array(
					'page' => self::PAGE,
					'item' => $id,
				)
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Loads the screen below Media.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public function page_assets( $hook ): void {
		if ( 'media_page_' . self::PAGE !== $hook ) {
			return;
		}
		Admin::enqueue( 'media-tools' );
		$data = array(
			'item'       => absint( $_GET['item'] ?? 0 ), // phpcs:ignore WordPress.Security.NonceVerification -- Selects what to show.
			'pageUrl'    => self::page_url(),
			'canScan'    => current_user_can( 'manage_options' ),
			'canList'    => current_user_can( 'edit_others_posts' ),
			'places'     => Usage::places(),
			'blindSpots' => Usage::blind_spots(),
		);
		wp_add_inline_script( 'lfst-media-tools', 'window.lfstMediaTools = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Passes server facts to the settings screen.
	 *
	 * @return void
	 */
	public function settings_assets(): void {
		$data = array(
			'supported' => Optimizer::supported(),
			'toolsUrl'  => self::page_url(),
			'job'       => Job::get(),
			'totals'    => Optimizer::totals(),
		);
		wp_add_inline_script( 'lfst-media-admin', 'window.lfstMedia = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Links from the attachment details to the file tools.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @param \WP_Post             $post   Attachment.
	 * @return array<string, mixed>
	 */
	public function add_details_link( $fields, $post ) {
		if ( current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $post->ID ) ) {
			$fields['lfst_media_tools'] = array(
				'label' => __( 'File', 'liteforge-site-tools' ),
				'input' => 'html',
				'html'  => '<a href="' . esc_url( self::page_url( $post->ID ) ) . '">' . esc_html__( 'See where it is used, or replace it', 'liteforge-site-tools' ) . '</a>',
			);
		}
		return $fields;
	}

	/**
	 * Links from the list view to the file tools.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param \WP_Post              $post    Attachment.
	 * @return array<string, string>
	 */
	public function add_row_action( $actions, $post ) {
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			$actions['lfst_media'] = '<a href="' . esc_url( self::page_url( $post->ID ) ) . '">' . esc_html__( 'Uses and replace', 'liteforge-site-tools' ) . '</a>';
		}
		return $actions;
	}
}
