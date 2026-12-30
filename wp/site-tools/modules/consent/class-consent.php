<?php
/**
 * Consent banner, cookie notice, preferences dialog and shared service list.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Consent;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Asks visitors before nonessential services run.
 *
 * PHP output is the same for every visitor, so pages can be cached. The choice is read and applied in the browser.
 */
final class Consent implements Module {

	public const COOKIE     = 'lfst_consent';
	public const CATEGORIES = array( 'necessary', 'functional', 'analytics', 'marketing' );

	/**
	 * Whether a consent settings button was printed on this page.
	 *
	 * @var bool
	 */
	private bool $button_printed = false;

	/**
	 * Adds the settings check. It runs even while the module is off, because its settings can still be saved then.
	 */
	public function __construct() {
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
	}

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'consent';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Consent', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Asks visitors before analytics, marketing and other optional services run, and lets them change their mind.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. Wording fields are empty by default and fall back to their placeholder.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$text = static fn( string $title, string $placeholder, bool $multiline = false ) => array(
			'type'        => 'string',
			'title'       => $title,
			'default'     => '',
			'maxLength'   => $multiline ? 1000 : 120,
			'multiline'   => $multiline,
			'placeholder' => $placeholder,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'mode'               => array(
					'type'        => 'string',
					'title'       => __( 'What visitors see', 'liteforge-site-tools' ),
					'description' => __( 'Automatic shows the consent banner when an optional service is listed, and otherwise the cookie notice if you switch it on below.', 'liteforge-site-tools' ),
					'enum'        => array( 'auto', 'consent', 'notice', 'off' ),
					'enumNames'   => array(
						__( 'Automatic (recommended)', 'liteforge-site-tools' ),
						__( 'Always the consent banner', 'liteforge-site-tools' ),
						__( 'Only the cookie notice', 'liteforge-site-tools' ),
						__( 'Nothing', 'liteforge-site-tools' ),
					),
					'default'     => 'auto',
				),
				'notice_enabled'     => array(
					'type'        => 'boolean',
					'title'       => __( 'Show a cookie notice when only necessary cookies are used', 'liteforge-site-tools' ),
					'description' => __( 'A small message visitors can dismiss. Used by the automatic setting.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'respect_gpc'        => array(
					'type'        => 'boolean',
					'title'       => __( 'Respect Global Privacy Control', 'liteforge-site-tools' ),
					'description' => __( 'When a browser sends this signal, marketing stays off and cannot be switched on.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'reload_on_withdraw' => array(
					'type'        => 'boolean',
					'title'       => __( 'Reload the page when consent is withdrawn', 'liteforge-site-tools' ),
					'description' => __( 'A script that has already run cannot be unloaded. Reloading is the only way to stop it straight away.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'footer_link'        => array(
					'type'        => 'boolean',
					'title'       => __( 'Add a settings link at the end of every page', 'liteforge-site-tools' ),
					'description' => __( 'Skipped on pages that already contain the Consent settings block. Visitors need one of the two to change their choice.', 'liteforge-site-tools' ),
					'default'     => true,
				),
				'position'           => array(
					'type'      => 'string',
					'title'     => __( 'Banner position', 'liteforge-site-tools' ),
					'enum'      => array( 'bar', 'corner' ),
					'enumNames' => array( __( 'Across the bottom', 'liteforge-site-tools' ), __( 'Bottom corner', 'liteforge-site-tools' ) ),
					'default'   => 'bar',
				),
				'policy_version'     => array(
					'type'        => 'string',
					'title'       => __( 'Policy version', 'liteforge-site-tools' ),
					'description' => __( 'Change this after adding a service or changing your policy. Every visitor is then asked again.', 'liteforge-site-tools' ),
					'default'     => '1',
					'maxLength'   => 20,
				),
				'reprompt_days'      => array(
					'type'        => 'integer',
					'title'       => __( 'Ask again after (days)', 'liteforge-site-tools' ),
					'description' => __( 'From 1 to 390. Browsers limit how long a cookie can last.', 'liteforge-site-tools' ),
					'default'     => 180,
					'minimum'     => 1,
					'maximum'     => 390,
				),
				'policy_url'         => array(
					'type'        => 'string',
					'format'      => 'uri',
					'title'       => __( 'Privacy or cookie policy URL', 'liteforge-site-tools' ),
					'description' => __( 'Leave empty to use the privacy policy page chosen in WordPress settings.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'color_background'   => array(
					'type'        => 'string',
					'title'       => __( 'Background colour', 'liteforge-site-tools' ),
					'description' => __( 'A hex colour such as #ffffff. Leave both colours empty to use the theme.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'color_text'         => array(
					'type'        => 'string',
					'title'       => __( 'Text colour', 'liteforge-site-tools' ),
					'description' => __( 'Also used for the buttons.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'banner_title'       => $text( __( 'Banner heading', 'liteforge-site-tools' ), __( 'Your privacy choices', 'liteforge-site-tools' ) ),
				'banner_text'        => $text( __( 'Banner text', 'liteforge-site-tools' ), __( 'We would like to use optional services on this site. They stay off unless you allow them, and you can change your choice at any time.', 'liteforge-site-tools' ), true ),
				'accept_label'       => $text( __( 'Accept button', 'liteforge-site-tools' ), __( 'Accept all', 'liteforge-site-tools' ) ),
				'reject_label'       => $text( __( 'Reject button', 'liteforge-site-tools' ), __( 'Reject all', 'liteforge-site-tools' ) ),
				'customize_label'    => $text( __( 'Customize button', 'liteforge-site-tools' ), __( 'Customize', 'liteforge-site-tools' ) ),
				'save_label'         => $text( __( 'Save button', 'liteforge-site-tools' ), __( 'Save choices', 'liteforge-site-tools' ) ),
				'reopen_label'       => $text( __( 'Settings link', 'liteforge-site-tools' ), __( 'Privacy settings', 'liteforge-site-tools' ) ),
				'notice_text'        => $text( __( 'Cookie notice text', 'liteforge-site-tools' ), __( 'This site uses only essential cookies.', 'liteforge-site-tools' ), true ),
				'notice_label'       => $text( __( 'Cookie notice button', 'liteforge-site-tools' ), __( 'OK', 'liteforge-site-tools' ) ),
				'necessary_text'     => $text( __( 'Necessary: description', 'liteforge-site-tools' ), __( 'Needed for the site to work. Always on.', 'liteforge-site-tools' ), true ),
				'functional_text'    => $text( __( 'Functional: description', 'liteforge-site-tools' ), __( 'Extra features, such as remembering preferences or showing embedded content.', 'liteforge-site-tools' ), true ),
				'analytics_text'     => $text( __( 'Analytics: description', 'liteforge-site-tools' ), __( 'Measures how the site is used.', 'liteforge-site-tools' ), true ),
				'marketing_text'     => $text( __( 'Marketing: description', 'liteforge-site-tools' ), __( 'Shows or measures advertising, and may follow visits across sites.', 'liteforge-site-tools' ), true ),
				'services'           => array(
					'type'    => 'array',
					'title'   => __( 'Your services', 'liteforge-site-tools' ),
					'hidden'  => true,
					'default' => array(),
					'items'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'name'     => array(
								'type'      => 'string',
								'maxLength' => 120,
							),
							'provider' => array(
								'type'      => 'string',
								'maxLength' => 120,
							),
							'category' => array(
								'type' => 'string',
								'enum' => self::CATEGORIES,
							),
							'purpose'  => array(
								'type'      => 'string',
								'maxLength' => 500,
							),
							'cookies'  => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'duration' => array(
								'type'      => 'string',
								'maxLength' => 120,
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Adds front-end, block and REST hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'footer' ), 5 );
	}

	/**
	 * Checks consent settings that the schema cannot describe.
	 *
	 * @param array|\WP_Error $clean  Settings that passed the schema.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize( $clean, Module $module ) {
		if ( 'consent' !== $module->id() || is_wp_error( $clean ) ) {
			return $clean;
		}
		$fail = static fn( string $message ) => new \WP_Error( 'lfst_consent_invalid', $message, array( 'status' => 400 ) );
		foreach ( $this->schema()['properties'] as $key => $property ) {
			if ( isset( $property['placeholder'] ) ) {
				$clean[ $key ] = $property['multiline'] ? sanitize_textarea_field( $clean[ $key ] ) : sanitize_text_field( $clean[ $key ] );
			}
		}
		$clean['policy_version'] = sanitize_text_field( $clean['policy_version'] );
		if ( '' === $clean['policy_version'] ) {
			return $fail( __( 'Enter a policy version, for example 1.', 'liteforge-site-tools' ) );
		}
		$background = trim( $clean['color_background'] );
		$text       = trim( $clean['color_text'] );
		if ( '' !== $background || '' !== $text ) {
			if ( ! sanitize_hex_color( $background ) || ! sanitize_hex_color( $text ) ) {
				return $fail( __( 'Enter both banner colours as hex values such as #ffffff, or leave both empty.', 'liteforge-site-tools' ) );
			}
			$ratio = self::contrast( $background, $text );
			if ( $ratio < 4.5 ) {
				/* translators: %s: contrast ratio, such as 2.1. */
				return $fail( sprintf( __( 'The banner colours have a contrast of %s:1. Choose colours with at least 4.5:1 so the text can be read.', 'liteforge-site-tools' ), number_format_i18n( $ratio, 1 ) ) );
			}
		}
		$clean['color_background'] = $background;
		$clean['color_text']       = $text;
		$services                  = array();
		foreach ( $clean['services'] as $index => $service ) {
			$service = array_merge( array_diff_key( self::blank_service(), array( 'id' => '' ) ), $service );
			foreach ( array( 'name', 'provider', 'purpose', 'duration' ) as $key ) {
				$service[ $key ] = sanitize_text_field( $service[ $key ] );
			}
			if ( '' === $service['name'] ) {
				/* translators: %d: position of the service in the list. */
				return $fail( sprintf( __( 'Service %d has no name. Enter one or remove the service.', 'liteforge-site-tools' ), $index + 1 ) );
			}
			$service['cookies'] = array_values( array_unique( array_filter( array_map( 'trim', $service['cookies'] ) ) ) );
			foreach ( $service['cookies'] as $cookie ) {
				if ( ! self::is_cookie_pattern( $cookie ) ) {
					/* translators: 1: cookie name, 2: service name. */
					return $fail( sprintf( __( '"%1$s" in %2$s is not a usable cookie name. Enter one name per line. A * is allowed at the end only, after at least two characters.', 'liteforge-site-tools' ), sanitize_text_field( $cookie ), $service['name'] ) );
				}
			}
			$services[] = $service;
		}
		$clean['services'] = $services;
		return $clean;
	}

	/**
	 * Empty service with every key.
	 *
	 * @return array<string, mixed>
	 */
	private static function blank_service(): array {
		return array(
			'id'       => '',
			'name'     => '',
			'provider' => '',
			'category' => 'marketing',
			'purpose'  => '',
			'cookies'  => array(),
			'duration' => '',
		);
	}

	/**
	 * Whether a string is a cookie name, optionally ending in *.
	 *
	 * @param mixed $name Candidate.
	 * @return bool
	 */
	public static function is_cookie_pattern( $name ): bool {
		return is_string( $name ) && strlen( $name ) <= 128 && (bool) preg_match( "/^(?:[A-Za-z0-9!#$%&'+.^_`|~-]+|[A-Za-z0-9!#$%&'+.^_`|~-]{2,}\\*)$/D", $name );
	}

	/**
	 * WCAG contrast ratio of two hex colours.
	 *
	 * @param string $a First colour.
	 * @param string $b Second colour.
	 * @return float
	 */
	private static function contrast( string $a, string $b ): float {
		$luminance = static function ( string $hex ): float {
			$hex = ltrim( $hex, '#' );
			if ( 3 === strlen( $hex ) ) {
				$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
			}
			$channels = array_map(
				static function ( string $pair ): float {
					$v = hexdec( $pair ) / 255;
					return $v <= 0.04045 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
				},
				str_split( $hex, 2 )
			);
			return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
		};
		$x = $luminance( $a );
		$y = $luminance( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}

	/**
	 * Every service on the site: the owner's list, this module's own cookie and services registered by other modules.
	 *
	 * @return array<int, array<string, mixed>> Keys: id, name, provider, category, purpose, cookies, duration.
	 */
	public function services(): array {
		$services = array();
		if ( Plugin::is_enabled( 'consent' ) ) {
			$services[] = array(
				'id'       => 'lfst-consent',
				'name'     => __( 'Privacy choices', 'liteforge-site-tools' ),
				'provider' => get_bloginfo( 'name' ),
				'category' => 'necessary',
				'purpose'  => __( 'Remembers the choice made in the privacy settings.', 'liteforge-site-tools' ),
				'cookies'  => array( self::COOKIE ),
				/* translators: %d: number of days. */
				'duration' => sprintf( __( '%d days', 'liteforge-site-tools' ), (int) Settings::get( $this )['reprompt_days'] ),
			);
		}
		foreach ( Settings::get( $this )['services'] as $index => $service ) {
			$services[] = array_merge( $service, array( 'id' => 'custom-' . ( $index + 1 ) ) );
		}
		/**
		 * Filters the services shown in the consent dialog and in generated policies.
		 *
		 * @param array $services List of arrays with the keys id, name, provider, category (necessary, functional,
		 *                        analytics or marketing), purpose, cookies (names, * allowed at the end) and duration.
		 */
		$services = apply_filters( 'lfst_consent_services', $services );
		$clean    = array();
		foreach ( is_array( $services ) ? $services : array() as $service ) {
			if ( ! is_array( $service ) ) {
				continue;
			}
			$service = array_merge( self::blank_service(), array_intersect_key( $service, self::blank_service() ) );
			$id      = sanitize_key( $service['id'] );
			if ( '' === $id || '' === trim( (string) $service['name'] ) ) {
				continue;
			}
			foreach ( array( 'name', 'provider', 'purpose', 'duration' ) as $key ) {
				$service[ $key ] = sanitize_text_field( (string) $service[ $key ] );
			}
			$service['id'] = $id;
			// An unknown category is treated as the most restricted one, so a mistake never runs something without consent.
			$service['category'] = in_array( $service['category'], self::CATEGORIES, true ) ? $service['category'] : 'marketing';
			$service['cookies']  = array_values( array_filter( (array) $service['cookies'], array( self::class, 'is_cookie_pattern' ) ) );
			$clean[ $id ]        = $service;
		}
		// Without a banner or notice, the cookie is never set.
		if ( ! array_diff( array_column( $clean, 'category' ), array( 'necessary' ) ) && ! $this->shows_without_services() ) {
			unset( $clean['lfst-consent'] );
		}
		return array_values( $clean );
	}

	/**
	 * Whether visitors see something even when no optional service is listed.
	 *
	 * @return bool
	 */
	private function shows_without_services(): bool {
		$settings = Settings::get( $this );
		return in_array( $settings['mode'], array( 'consent', 'notice' ), true ) || ( 'auto' === $settings['mode'] && $settings['notice_enabled'] );
	}

	/**
	 * Optional categories visitors are asked about: those with a service, or all of them when the banner is always shown.
	 *
	 * @return string[]
	 */
	public function asked_categories(): array {
		$used     = array_column( $this->services(), 'category' );
		$optional = array_slice( self::CATEGORIES, 1 );
		$asked    = array_values( array_intersect( $optional, $used ) );
		return ! $asked && 'consent' === Settings::get( $this )['mode'] ? $optional : $asked;
	}

	/**
	 * Whether visitors can give consent. When they cannot, optional services must not run.
	 *
	 * @return bool
	 */
	public function can_ask(): bool {
		return Plugin::is_enabled( 'consent' ) && in_array( Settings::get( $this )['mode'], array( 'auto', 'consent' ), true );
	}

	/**
	 * What loads on the front end.
	 *
	 * @return string 'consent' for the banner and dialog, 'notice' for the acknowledgement, or an empty string.
	 */
	public function view(): string {
		if ( $this->can_ask() && $this->asked_categories() ) {
			return 'consent';
		}
		return Plugin::is_enabled( 'consent' ) && $this->shows_without_services() ? 'notice' : '';
	}

	/**
	 * Returns the owner's wording, or the translated default.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public function text( string $key ): string {
		$value = (string) Settings::get( $this )[ $key ];
		return '' !== $value ? $value : $this->schema()['properties'][ $key ]['placeholder'];
	}

	/**
	 * Registers the consent settings block.
	 *
	 * @return void
	 */
	public function register_block(): void {
		register_block_type( LFST_DIR . 'build/consent-settings' );
	}

	/**
	 * Registers the REST route used by the admin panel.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'liteforge/v1',
			'/consent/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'callback'            => fn() => rest_ensure_response(
					array(
						'view'       => $this->view(),
						'canAsk'     => $this->can_ask(),
						'categories' => $this->asked_categories(),
						'services'   => $this->services(),
						'policyUrl'  => $this->policy_url(),
					)
				),
			)
		);
	}

	/**
	 * Loads the consent script.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( '' === $this->view() ) {
			return;
		}
		$asset    = require LFST_DIR . 'build/consent-banner/view.asset.php';
		$settings = Settings::get( $this );
		$cookies  = array();
		foreach ( $this->asked_categories() as $category ) {
			$listed               = array_filter( $this->services(), static fn( array $s ) => $s['category'] === $category );
			$cookies[ $category ] = array_values( array_unique( array_merge( array(), ...array_column( $listed, 'cookies' ) ) ) );
		}
		$config = array(
			'view'       => $this->view(),
			'cookie'     => self::COOKIE,
			'path'       => COOKIEPATH ? COOKIEPATH : '/',
			'version'    => $settings['policy_version'],
			'days'       => (int) $settings['reprompt_days'],
			'gpc'        => (bool) $settings['respect_gpc'],
			'reload'     => (bool) $settings['reload_on_withdraw'],
			'categories' => $cookies,
			'saved'      => __( 'Your privacy choices are saved.', 'liteforge-site-tools' ),
		);
		wp_enqueue_script( 'lfst-consent', LFST_URL . 'build/consent-banner/view.js', array(), $asset['version'], array( 'strategy' => 'defer' ) );
		wp_add_inline_script( 'lfst-consent', 'window.lfstConsentConfig=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Policy link shown in the banner.
	 *
	 * @return string
	 */
	private function policy_url(): string {
		$url = Settings::get( $this )['policy_url'];
		return $url ? $url : get_privacy_policy_url();
	}

	/**
	 * Colour custom properties. Buttons reuse the pair reversed, so their contrast equals that of the text.
	 *
	 * @return string
	 */
	private function colors(): string {
		$settings   = Settings::get( $this );
		$background = $settings['color_background'];
		$text       = $settings['color_text'];
		if ( ! $background || ! $text ) {
			$styles     = wp_get_global_styles( array( 'color' ), array( 'transforms' => array( 'resolve-variables' ) ) );
			$background = $styles['background'] ?? '';
			$text       = $styles['text'] ?? '';
		}
		$usable = static fn( $color ) => is_string( $color ) && preg_match( '/^[#a-zA-Z0-9(),.%\s\/_-]+$/D', $color );
		return $usable( $background ) && $usable( $text ) ? "--lfst-consent-bg:{$background};--lfst-consent-fg:{$text}" : '';
	}

	/**
	 * Prints a button that opens the preferences dialog.
	 *
	 * @param string $label      Button text, or an empty string for the default.
	 * @param string $attributes Escaped wrapper attributes.
	 * @return string
	 */
	public function button( string $label = '', string $attributes = 'class="lfst-consent-footer"' ): string {
		if ( 'consent' !== $this->view() ) {
			return '';
		}
		$this->button_printed = true;
		return '<div ' . $attributes . '><button type="button" class="lfst-consent-open" data-lfst-consent-open aria-haspopup="dialog">' . esc_html( '' !== $label ? $label : $this->text( 'reopen_label' ) ) . '</button></div>';
	}

	/**
	 * Prints the optional footer link and the banner template. The script inserts the template only when it is needed.
	 *
	 * @return void
	 */
	public function footer(): void {
		$view = $this->view();
		if ( '' === $view ) {
			return;
		}
		if ( Settings::get( $this )['footer_link'] && ! $this->button_printed ) {
			echo $this->button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
		}
		// Loaded here and not in the head, so the banner's styles never hold up the page.
		wp_enqueue_style( 'lfst-consent', LFST_URL . 'build/consent-banner/style.css', array(), md5_file( LFST_DIR . 'build/consent-banner/style.css' ) );
		$style      = $this->colors();
		$position   = Settings::get( $this )['position'];
		$policy     = $this->policy_url();
		$categories = array_merge( array( 'necessary' ), $this->asked_categories() );
		$services   = $this->services();
		$names      = array(
			'necessary'  => __( 'Necessary', 'liteforge-site-tools' ),
			'functional' => __( 'Functional', 'liteforge-site-tools' ),
			'analytics'  => __( 'Analytics', 'liteforge-site-tools' ),
			'marketing'  => __( 'Marketing', 'liteforge-site-tools' ),
		);
		require __DIR__ . '/template.php';
	}
}
