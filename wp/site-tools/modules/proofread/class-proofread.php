<?php
/**
 * Spelling and grammar module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Proofread;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Checks spelling and grammar in the browser of the person who writes. No text is sent to another service.
 */
final class Proofread implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'proofread';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Spelling and grammar', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Checks English spelling and common grammar mistakes in the editor. The check runs in your browser and no text is sent to another service.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$variants = self::variants();
		$rules    = array(
			'spelling'    => __( 'Spelling (English only)', 'liteforge-site-tools' ),
			'grammar'     => __( 'Common grammar mistakes, such as "I has" (English only)', 'liteforge-site-tools' ),
			'words'       => __( 'Wrong or confused words, such as "their" and "there" (English only)', 'liteforge-site-tools' ),
			'punctuation' => __( 'Capital letters and punctuation (English only)', 'liteforge-site-tools' ),
			'style'       => __( 'Style advice: wordy phrases (English only)', 'liteforge-site-tools' ),
			'repeated'    => __( 'Repeated words', 'liteforge-site-tools' ),
			'spaces'      => __( 'Double spaces', 'liteforge-site-tools' ),
			'pairs'       => __( 'Brackets and quotation marks without a partner', 'liteforge-site-tools' ),
			'long'        => __( 'Very long sentences', 'liteforge-site-tools' ),
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'variant'    => array(
					'type'        => 'string',
					'title'       => __( 'Language of your texts', 'liteforge-site-tools' ),
					'description' => __( 'Spelling and grammar are available for English only. For any other language, only the simple checks work: repeated words, double spaces, brackets and quotation marks, and long sentences.', 'liteforge-site-tools' ),
					'default'     => 'auto',
					'enum'        => array_keys( $variants ),
					'enumNames'   => array_values( $variants ),
				),
				'rules'      => array(
					'type'        => 'array',
					'title'       => __( 'What to check', 'liteforge-site-tools' ),
					'default'     => array_values( array_diff( array_keys( $rules ), array( 'style' ) ) ),
					'uniqueItems' => true,
					'items'       => array(
						'type'      => 'string',
						'enum'      => array_keys( $rules ),
						'enumNames' => array_values( $rules ),
					),
				),
				'long_words' => array(
					'type'        => 'integer',
					'title'       => __( 'Longest sentence, in words', 'liteforge-site-tools' ),
					'description' => __( 'Longer sentences are reported as hard to read.', 'liteforge-site-tools' ),
					'default'     => 40,
					'minimum'     => 10,
					'maximum'     => 200,
				),
				'on_open'    => array(
					'type'        => 'boolean',
					'title'       => __( 'Check as soon as the editor opens', 'liteforge-site-tools' ),
					'description' => __( 'When this is off, the check starts when somebody opens the panel "Spelling and grammar". The first check in a browser downloads about 0.2 MB from this site.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'underline'  => array(
					'type'        => 'boolean',
					'title'       => __( 'Underline problems in the editor', 'liteforge-site-tools' ),
					'description' => __( 'The lines are visible only while editing. They are not saved with the page.', 'liteforge-site-tools' ),
					'default'     => true,
				),
			),
		);
	}

	/**
	 * Choices for the language setting.
	 *
	 * @return array<string, string>
	 */
	private static function variants(): array {
		return array(
			'auto' => __( 'Same as the site language', 'liteforge-site-tools' ),
			'us'   => __( 'English (United States)', 'liteforge-site-tools' ),
			'uk'   => __( 'English (United Kingdom)', 'liteforge-site-tools' ),
			'au'   => __( 'English (Australia)', 'liteforge-site-tools' ),
			'ca'   => __( 'English (Canada)', 'liteforge-site-tools' ),
			'in'   => __( 'English (India)', 'liteforge-site-tools' ),
			'none' => __( 'Another language: simple checks only', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{variant: string, rules: string[], long_words: int, on_open: bool, underline: bool}
	 */
	public static function settings(): array {
		$module = Plugin::module( 'proofread' );
		return Settings::get( $module instanceof self ? $module : new self() );
	}

	/**
	 * Variant of English for a text.
	 *
	 * @param int $post_id Post, or 0 for the site as a whole.
	 * @return string One of us, uk, au, ca and in, or an empty string when the text is not in English.
	 */
	public static function variant( int $post_id = 0 ): string {
		$variant = self::settings()['variant'];
		if ( 'auto' === $variant ) {
			$locale  = strtolower( get_locale() );
			$known   = array(
				'en_gb' => 'uk',
				'en_nz' => 'uk',
				'en_za' => 'uk',
				'en_au' => 'au',
				'en_ca' => 'ca',
				'en_in' => 'in',
			);
			$variant = $known[ $locale ] ?? ( 'en' === $locale || str_starts_with( $locale, 'en_' ) ? 'us' : '' );
		}
		/**
		 * Filters the variant of English used to check a text. Lets a site with several languages decide for each page.
		 *
		 * @param string $variant One of us, uk, au, ca and in. An empty string means another language, for which only the
		 *                        simple checks run.
		 * @param int    $post_id Post, or 0 for the site as a whole.
		 */
		$variant = (string) apply_filters( 'lfst_proofread_variant', 'none' === $variant ? '' : $variant, $post_id );
		return in_array( $variant, array( 'us', 'uk', 'au', 'ca', 'in' ), true ) ? $variant : '';
	}

	/**
	 * Everything the checker needs to know about a text.
	 *
	 * @param int $post_id Post, or 0 for the site as a whole.
	 * @return array{variant: string, language: string, rules: string[], ignoredRules: string[], longWords: int}
	 */
	public static function options( int $post_id = 0 ): array {
		$settings = self::settings();
		return array(
			'variant'      => self::variant( $post_id ),
			'language'     => str_replace( '_', '-', get_locale() ),
			'rules'        => array_values( $settings['rules'] ),
			'ignoredRules' => Dictionary::ignored_rules(),
			'longWords'    => $settings['long_words'],
		);
	}

	/**
	 * Post types whose text can be checked.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		$types = array_filter(
			get_post_types(
				array(
					'show_ui'      => true,
					'show_in_rest' => true,
				)
			),
			static fn( string $type ): bool => 'attachment' !== $type && is_post_type_viewable( $type ) && post_type_supports( $type, 'editor' )
		);
		return array_values( array_unique( array( ...array_values( $types ), 'wp_block' ) ) );
	}

	/**
	 * Whether the current user may change the dictionary and the ignored rules, which everybody shares.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		/**
		 * Filters the capability needed to add words to the site dictionary and to ignore a rule for the whole site.
		 *
		 * @param string $capability Capability. Editors and administrators have the default.
		 */
		return current_user_can( (string) apply_filters( 'lfst_proofread_capability', 'edit_others_posts' ) );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( Api::class, 'register_routes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
		add_filter( 'block_editor_settings_all', array( $this, 'editor_styles' ) );
		add_filter( 'is_protected_meta', array( $this, 'protect_meta' ), 10, 2 );
		add_filter( 'lfst_checks', array( Publishing_Check::class, 'add' ) );
		add_filter( 'lfst_trash_types', array( Dictionary::class, 'trash_type' ) );
		add_filter( 'lfst_restore_record', array( Dictionary::class, 'restore' ), 10, 4 );
	}

	/**
	 * Address of the script that runs the check beside the page.
	 *
	 * @return string
	 */
	private static function worker_url(): string {
		$asset = require LFST_DIR . 'build/proofread-engine/worker.asset.php';
		return add_query_arg( 'ver', $asset['version'], LFST_URL . 'build/proofread-engine/worker.js' );
	}

	/**
	 * Loads the panel in the block editor. The checker itself is downloaded only when it is used.
	 *
	 * @return void
	 */
	public function editor_assets(): void {
		$screen = get_current_screen();
		$types  = self::types();
		if ( ! $screen || ! in_array( $screen->base, array( 'post', 'site-editor' ), true ) || ( 'post' === $screen->base && ! in_array( $screen->post_type, $types, true ) ) ) {
			return;
		}
		$settings = self::settings();
		Admin::enqueue( 'proofread-editor', $settings['underline'] ? array( 'wp-annotations' ) : array() );
		$data = array(
			'worker'    => self::worker_url(),
			'types'     => $types,
			'recorded'  => array_values( array_filter( $types, array( Publishing_Check::class, 'is_active' ) ) ),
			'onOpen'    => $settings['on_open'],
			'underline' => $settings['underline'],
			'canManage' => self::can_manage(),
		);
		wp_add_inline_script( 'lfst-proofread-editor', 'window.lfstProofread = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Styles the underline inside the editor.
	 *
	 * @param array<string, mixed> $settings Editor settings.
	 * @return array<string, mixed>
	 */
	public function editor_styles( $settings ): array {
		$settings = (array) $settings;
		if ( self::settings()['underline'] ) {
			$settings['styles'][] = array( 'css' => 'mark.annotation-text-lfst-proofread{background:none;color:inherit;text-decoration:underline wavy #b32d2e 1px;text-underline-offset:.2em;text-decoration-skip-ink:none}' );
		}
		return $settings;
	}

	/**
	 * Supplies data to the settings panel.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		$data = array(
			'worker'   => self::worker_url(),
			'recorded' => array_values( array_filter( self::types(), array( Publishing_Check::class, 'is_active' ) ) ),
		);
		wp_add_inline_script( 'lfst-proofread-admin', 'window.lfstProofreadAdmin = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Keeps the fields of this module out of the Custom Fields box.
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $key          Meta key.
	 * @return bool
	 */
	public function protect_meta( $is_protected, $key ): bool {
		return $is_protected || str_starts_with( (string) $key, '_lfst_proofread_' );
	}
}
