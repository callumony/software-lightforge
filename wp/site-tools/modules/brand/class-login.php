<?php
/**
 * Login page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Styles the WordPress login page through its own hooks. The form, its messages and everything that plugins add stay as
 * they are, on a white card with the standard colours. Only what stands outside the card is recoloured.
 */
final class Login {

	private const DEFAULTS = array(
		'enabled'    => false,
		'logo'       => '',
		'background' => '',
		'picture'    => 0,
		'button'     => '',
		'link'       => '',
		'text'       => '',
	);

	/**
	 * Schema of the login settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$color = array(
			'type'    => 'string',
			'pattern' => '^(?:#[0-9A-Fa-f]{6})?$',
		);
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'default'              => self::DEFAULTS,
			'properties'           => array(
				'enabled'    => array( 'type' => 'boolean' ),
				'logo'       => array(
					'type' => 'string',
					'enum' => array( '', 'main', ...Pictures::VERSIONS ),
				),
				'background' => $color,
				'picture'    => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'button'     => $color,
				'link'       => array(
					'type'      => 'string',
					'maxLength' => 500,
				),
				'text'       => array(
					'type'      => 'string',
					'maxLength' => 300,
				),
			),
		);
	}

	/**
	 * Settings in use.
	 *
	 * @return array{enabled: bool, logo: string, background: string, picture: int, button: string, link: string, text: string}
	 */
	public static function settings(): array {
		return array_merge( self::DEFAULTS, (array) Settings::get( Plugin::module( 'brand' ) )['login'] );
	}

	/**
	 * Cleans submitted settings.
	 *
	 * @param array<string, mixed> $login Settings that match schema().
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function clean( array $login ) {
		$login         = array_merge( self::DEFAULTS, $login );
		$login['text'] = sanitize_textarea_field( $login['text'] );
		$login['link'] = trim( $login['link'] );
		if ( '' !== $login['link'] ) {
			$link = str_starts_with( $login['link'], '/' ) && ! str_starts_with( $login['link'], '//' ) ? home_url( $login['link'] ) : $login['link'];
			// wp_http_validate_url() would also refuse local addresses, so only the form is checked.
			if ( ! preg_match( '~^https?://[^\s/"\'<>\\\\]+~i', $link ) || esc_url_raw( $link, array( 'http', 'https' ) ) !== $link ) {
				return new \WP_Error( 'lfst_brand_link', __( 'Start the link of the login logo with https:// or, for a page of this site, with /.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
		}
		if ( $login['picture'] && ! wp_attachment_is_image( $login['picture'] ) ) {
			return Pictures::not_a_picture();
		}
		return $login;
	}

	/**
	 * Adds hooks when branding is on.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'login_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_filter( 'login_headerurl', array( self::class, 'link' ) );
		add_filter( 'login_headertext', array( self::class, 'link_text' ) );
		add_filter( 'login_message', array( self::class, 'message' ) );
	}

	/**
	 * Adds the styles after those of WordPress.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$settings = self::settings();
		if ( $settings['enabled'] ) {
			wp_add_inline_style( 'login', self::css( $settings ) );
		}
	}

	/**
	 * Address behind the logo.
	 *
	 * @param string $url Address set by WordPress or another plugin.
	 * @return string
	 */
	public static function link( $url ): string {
		$settings = self::settings();
		if ( ! $settings['enabled'] || ( '' === $settings['link'] && ! self::logo( $settings ) ) ) {
			return (string) $url;
		}
		if ( '' === $settings['link'] ) {
			return home_url( '/' );
		}
		return str_starts_with( $settings['link'], '/' ) ? home_url( $settings['link'] ) : $settings['link'];
	}

	/**
	 * Name of the logo link for screen readers.
	 *
	 * @param string $text Text set by WordPress or another plugin.
	 * @return string Escaped text. WordPress prints it as it is.
	 */
	public static function link_text( $text ): string {
		$settings = self::settings();
		return $settings['enabled'] && self::logo( $settings ) ? esc_html( get_bloginfo( 'name', 'raw' ) ) : (string) $text;
	}

	/**
	 * Shows the owner's text above the form and keeps messages from WordPress and plugins.
	 *
	 * @param string $message Messages so far.
	 * @return string HTML.
	 */
	public static function message( $message ): string {
		$settings = self::settings();
		// The small login window that opens over an expired screen has no room for it.
		if ( ! $settings['enabled'] || '' === $settings['text'] || ! empty( $GLOBALS['interim_login'] ) ) {
			return (string) $message;
		}
		return '<p class="lfst-login-text">' . nl2br( esc_html( $settings['text'] ) ) . '</p>' . $message;
	}

	/**
	 * Attachment of the login logo.
	 *
	 * @param array<string, mixed> $settings Login settings.
	 * @return int Attachment ID, or 0 for the WordPress logo.
	 */
	private static function logo( array $settings ): int {
		return '' === $settings['logo'] ? 0 : Pictures::logo( $settings['logo'] );
	}

	/**
	 * Builds the styles. Every value is either a checked colour, a number or an encoded address.
	 *
	 * @param array<string, mixed> $settings Login settings.
	 * @return string CSS.
	 */
	public static function css( array $settings ): string {
		$css  = '';
		$logo = Pictures::describe( self::logo( $settings ) );
		if ( $logo && $logo['width'] && $logo['height'] ) {
			$scale = min( 1, 320 / $logo['width'], 120 / $logo['height'] );
			$css  .= sprintf(
				'.login h1.wp-login-logo a,.login #login>h1:not(.screen-reader-text) a{background-image:url("%s");background-size:contain;background-position:center;width:%dpx;max-width:100%%;height:%dpx}',
				Css::url( $logo['url'] ),
				max( 1, (int) round( $logo['width'] * $scale ) ),
				max( 1, (int) round( $logo['height'] * $scale ) )
			);
		}

		$picture = Pictures::describe( $settings['picture'] );
		$back    = self::color( $settings['background'] );
		if ( '' !== $back || $picture ) {
			$back = '' !== $back ? $back : '#f0f0f1';
			$css .= self::page_css( $back, $picture ? Css::url( $picture['url'] ) : '' );
		}

		$button = self::color( $settings['button'] );
		if ( '' !== $button ) {
			$css .= self::button_css( $button );
		}
		if ( '' !== $settings['text'] ) {
			$css .= '.login .lfst-login-text{font-size:14px;text-align:center;margin:0 0 20px;overflow-wrap:anywhere}';
		}
		return $css;
	}

	/**
	 * Returns a colour only when it has the one form that is safe to calculate with and to print.
	 *
	 * @param string $color Stored colour.
	 * @return string Colour as #rrggbb, or empty.
	 */
	private static function color( string $color ): string {
		return preg_match( '/^#[0-9a-f]{6}$/Di', $color ) ? strtolower( $color ) : '';
	}

	/**
	 * Styles for the page around the form.
	 *
	 * @param string $back    Background colour.
	 * @param string $picture Encoded address of the background picture, or empty.
	 * @return string CSS.
	 */
	private static function page_css( string $back, string $picture ): string {
		$text = Css::text_on( $back );
		// The window that opens over an expired screen keeps its own look.
		$page  = 'body.login:not(.interim-login)';
		$css   = "{$page}{background-color:{$back};color:{$text}}";
		$css  .= "{$page} #login a,{$page} .privacy-policy-page-link a,{$page} #login>a{color:{$text};text-decoration:underline}";
		$css  .= "{$page} #login a:focus-visible,{$page} #login>.button-link:focus-visible{color:{$text};box-shadow:none;outline:2px solid {$text};outline-offset:2px}";
		// The card and the messages are white, so everything in them goes back to the standard colours.
		$cards = ':is(form,.message,.notice,.success,#login_error)';
		$css  .= "{$page} #login {$cards}{color:#3c434a}";
		$css  .= "{$page} #login {$cards} a{color:#135e96}";
		$css  .= "{$page} #login {$cards} a:focus-visible{color:#043959;outline-color:#043959}";
		$css  .= "{$page} #login {$cards} a.button{text-decoration:none}";
		if ( '' !== $picture ) {
			// Text on a picture cannot be guaranteed to be readable, so it stands on a plain panel.
			$css .= "{$page}{background-image:url(\"{$picture}\");background-size:cover;background-position:center;height:auto;min-height:100%}";
			$css .= "{$page} #login{box-sizing:border-box;margin:5vh auto 24px;padding:24px;background-color:{$back}}";
			$css .= "{$page}:not(.login-action-confirm_admin_email) #login{width:min(100%,368px)}";
			$css .= "{$page} .language-switcher{box-sizing:border-box;width:fit-content;max-width:100%;padding:16px 24px;margin-bottom:24px;background-color:{$back}}";
		}
		return $css;
	}

	/**
	 * Styles for the main button.
	 *
	 * @param string $color Button colour.
	 * @return string CSS.
	 */
	private static function button_css( string $color ): string {
		$text  = Css::text_on( $color );
		$hover = Css::mix( $color, '#ffffff' === $text ? '#000000' : '#ffffff' );
		// A pale button would disappear on the white card without an edge.
		$edge   = Css::contrast( $color, '#ffffff' ) >= 3 ? $color : '#50575e';
		$button = '.login #login .button-primary';
		return "{$button},{$button}:visited{background:{$color};border-color:{$edge};color:{$text};text-shadow:none}"
			. "{$button}:hover,{$button}:focus,{$button}:active{background:{$hover};border-color:{$edge};color:{$text}}"
			. "{$button}:focus-visible{box-shadow:none;outline:2px solid {$edge};outline-offset:2px}";
	}
}
