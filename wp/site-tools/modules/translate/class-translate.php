<?php
/**
 * Google Translate for visitors.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Translate;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a language menu. Nothing is requested from Google before a visitor chooses to translate.
 */
final class Translate implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'translate';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Google Translate', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Lets visitors translate pages with Google Translate. Place the Translate block or the shortcode [lfst_translate], or show it on every page.', 'liteforge-site-tools' );
	}

	/**
	 * Languages by Google's code, each with its own name.
	 *
	 * @return array<string, string>
	 */
	public static function languages(): array {
		return array(
			'ar'    => 'العربية',
			'bn'    => 'বাংলা',
			'zh-CN' => '简体中文',
			'zh-TW' => '繁體中文',
			'cs'    => 'Čeština',
			'da'    => 'Dansk',
			'nl'    => 'Nederlands',
			'en'    => 'English',
			'tl'    => 'Filipino',
			'fi'    => 'Suomi',
			'fr'    => 'Français',
			'de'    => 'Deutsch',
			'el'    => 'Ελληνικά',
			'ht'    => 'Kreyòl ayisyen',
			'iw'    => 'עברית',
			'hi'    => 'हिन्दी',
			'hu'    => 'Magyar',
			'id'    => 'Bahasa Indonesia',
			'it'    => 'Italiano',
			'ja'    => '日本語',
			'ko'    => '한국어',
			'no'    => 'Norsk',
			'fa'    => 'فارسی',
			'pl'    => 'Polski',
			'pt'    => 'Português',
			'pa'    => 'ਪੰਜਾਬੀ',
			'ro'    => 'Română',
			'ru'    => 'Русский',
			'es'    => 'Español',
			'sv'    => 'Svenska',
			'th'    => 'ไทย',
			'tr'    => 'Türkçe',
			'uk'    => 'Українська',
			'ur'    => 'اردو',
			'vi'    => 'Tiếng Việt',
		);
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
				'method'    => array(
					'type'        => 'string',
					'title'       => __( 'How pages are translated', 'liteforge-site-tools' ),
					'description' => __( 'A link works on every public site and sets no cookies here. Translating on the page loads a script from Google after the visitor agrees. Google offers that script for non-commercial sites only and may show its own bar.', 'liteforge-site-tools' ),
					'enum'        => array( 'link', 'page' ),
					'enumNames'   => array( __( 'Open the translated page at Google', 'liteforge-site-tools' ), __( 'Translate on the page', 'liteforge-site-tools' ) ),
					'default'     => 'link',
				),
				'placement' => array(
					'type'      => 'string',
					'title'     => __( 'Where the menu appears', 'liteforge-site-tools' ),
					'enum'      => array( 'manual', 'corner' ),
					'enumNames' => array( __( 'Only where I place the block or shortcode', 'liteforge-site-tools' ), __( 'In the bottom corner of every page', 'liteforge-site-tools' ) ),
					'default'   => 'manual',
				),
				'label'     => array(
					'type'        => 'string',
					'title'       => __( 'Text on the button', 'liteforge-site-tools' ),
					'description' => __( 'Leave empty for "Translate".', 'liteforge-site-tools' ),
					'maxLength'   => 60,
					'default'     => '',
				),
				'languages' => array(
					'type'        => 'array',
					'title'       => __( 'Languages', 'liteforge-site-tools' ),
					'uniqueItems' => true,
					'items'       => array(
						'type'      => 'string',
						'enum'      => array_keys( self::languages() ),
						'enumNames' => array_values( self::languages() ),
					),
					'default'     => array( 'es', 'fr', 'de', 'zh-CN' ),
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
		add_action( 'init', array( $this, 'init' ) );
		add_filter( 'lfst_consent_services', array( $this, 'consent_services' ) );
		add_action( 'wp_footer', array( $this, 'corner' ) );
	}

	/**
	 * Registers the block and the shortcode.
	 *
	 * @return void
	 */
	public function init(): void {
		register_block_type( LFST_DIR . 'build/translate-block' );
		add_shortcode(
			'lfst_translate',
			function (): string {
				wp_enqueue_style( 'liteforge-translate-style' );
				return $this->render( 'class="wp-block-liteforge-translate"' );
			}
		);
	}

	/**
	 * Lists the script in the consent dialog when it is used.
	 *
	 * @param array $services Services registered so far.
	 * @return array
	 */
	public function consent_services( $services ) {
		$services = is_array( $services ) ? $services : array();
		if ( 'page' === Settings::get( $this )['method'] ) {
			$services[] = array(
				'id'       => 'google-translate',
				'name'     => 'Google Translate',
				'provider' => 'Google',
				'category' => 'functional',
				'purpose'  => __( 'Translates pages when you ask for it. The text of the page is sent to Google.', 'liteforge-site-tools' ),
				'cookies'  => array( 'googtrans' ),
				'duration' => __( 'Until you close the browser', 'liteforge-site-tools' ),
			);
		}
		return $services;
	}

	/**
	 * Address of the current page, without preview keys.
	 *
	 * @return string
	 */
	private static function address(): string {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		return remove_query_arg( array( 'preview', 'preview_id', 'preview_nonce', '_wpnonce' ), "{$home['scheme']}://{$home['host']}" . ( isset( $home['port'] ) ? ":{$home['port']}" : '' ) . '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Language menu.
	 *
	 * @param string $attributes Escaped attributes of the wrapper.
	 * @return string HTML.
	 */
	public function render( string $attributes ): string {
		$settings  = Settings::get( $this );
		$own       = strtolower( substr( get_bloginfo( 'language' ), 0, 2 ) );
		$languages = array_diff_key( array_intersect_key( self::languages(), array_flip( $settings['languages'] ) ), array( $own => 1 ) );
		if ( ! $languages ) {
			return '';
		}
		$label = '' !== $settings['label'] ? $settings['label'] : __( 'Translate', 'liteforge-site-tools' );
		if ( 'page' === $settings['method'] ) {
			$asset = require LFST_DIR . 'build/translate-block/view.asset.php';
			wp_enqueue_script(
				'lfst-translate',
				LFST_URL . 'build/translate-block/view.js',
				array(),
				$asset['version'],
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			$consent = Plugin::is_enabled( 'consent' ) ? Plugin::module( 'consent' ) : null;
			return sprintf(
				'<div %1$s data-lfst-translate="%2$s" data-from="%3$s" data-asks="%7$s"><button type="button" class="lfst-translate-button">%4$s</button><p class="lfst-translate-note" role="status" data-failed="%5$s" data-loading="%6$s"></p></div>',
				$attributes,
				esc_attr( implode( ',', array_keys( $languages ) ) ),
				esc_attr( $own ),
				esc_html( $label ),
				esc_attr__( 'Google Translate could not be loaded. A blocker in your browser may be stopping it.', 'liteforge-site-tools' ),
				esc_attr__( 'Loading the languages.', 'liteforge-site-tools' ),
				$consent instanceof \Liteforge\SiteTools\Consent\Consent && $consent->can_ask() ? '1' : ''
			);
		}
		$address = self::address();
		$links   = '';
		foreach ( $languages as $code => $name ) {
			$url    = 'https://translate.google.com/translate?sl=' . rawurlencode( $own ) . '&tl=' . rawurlencode( $code ) . '&u=' . rawurlencode( $address );
			$links .= sprintf( '<li><a href="%1$s" hreflang="%2$s" lang="%2$s" rel="nofollow noopener">%3$s</a></li>', esc_url( $url ), esc_attr( 'iw' === $code ? 'he' : $code ), esc_html( $name ) );
		}
		return sprintf( '<details %1$s><summary>%2$s</summary><ul>%3$s</ul></details>', $attributes, esc_html( $label ), $links );
	}

	/**
	 * Prints the menu in the corner of every page.
	 *
	 * @return void
	 */
	public function corner(): void {
		if ( 'corner' !== Settings::get( $this )['placement'] ) {
			return;
		}
		wp_enqueue_style( 'liteforge-translate-style' );
		echo $this->render( 'class="wp-block-liteforge-translate is-corner"' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render().
	}
}
