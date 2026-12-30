<?php
/**
 * Finds content from other websites.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Finds videos, maps, scripts and other things in published content that make the visitor's browser contact another
 * website.
 */
final class Embed_Scan {

	/**
	 * Known websites: end of the host name, optionally with the start of the path, then the name and the company.
	 */
	private const KNOWN = array(
		'youtube.com'             => array( 'YouTube', 'Google' ),
		'youtube-nocookie.com'    => array( 'YouTube', 'Google' ),
		'youtu.be'                => array( 'YouTube', 'Google' ),
		'vimeo.com'               => array( 'Vimeo', 'Vimeo' ),
		'dailymotion.com'         => array( 'Dailymotion', 'Dailymotion' ),
		'google.com/maps'         => array( 'Google Maps', 'Google' ),
		'maps.google.com'         => array( 'Google Maps', 'Google' ),
		'maps.googleapis.com'     => array( 'Google Maps', 'Google' ),
		'google.com/recaptcha'    => array( 'Google reCAPTCHA', 'Google' ),
		'calendar.google.com'     => array( 'Google Calendar', 'Google' ),
		'docs.google.com'         => array( 'Google Docs', 'Google' ),
		'openstreetmap.org'       => array( 'OpenStreetMap', 'OpenStreetMap Foundation' ),
		'spotify.com'             => array( 'Spotify', 'Spotify' ),
		'soundcloud.com'          => array( 'SoundCloud', 'SoundCloud' ),
		'twitter.com'             => array( 'X', 'X Corp.' ),
		'x.com'                   => array( 'X', 'X Corp.' ),
		'instagram.com'           => array( 'Instagram', 'Meta' ),
		'facebook.com'            => array( 'Facebook', 'Meta' ),
		'facebook.net'            => array( 'Facebook', 'Meta' ),
		'tiktok.com'              => array( 'TikTok', 'TikTok' ),
		'pinterest.com'           => array( 'Pinterest', 'Pinterest' ),
		'linkedin.com'            => array( 'LinkedIn', 'Microsoft' ),
		'calendly.com'            => array( 'Calendly', 'Calendly' ),
		'typeform.com'            => array( 'Typeform', 'Typeform' ),
		'hsforms.net'             => array( 'HubSpot forms', 'HubSpot' ),
		'hsforms.com'             => array( 'HubSpot forms', 'HubSpot' ),
		'list-manage.com'         => array( 'Mailchimp', 'Intuit Mailchimp' ),
		'hcaptcha.com'            => array( 'hCaptcha', 'Intuition Machines' ),
		'challenges.cloudflare.com' => array( 'Cloudflare Turnstile', 'Cloudflare' ),
	);

	private const LINE = "(^|[\n>])[[:space:]]*https?://[^[:space:]<>\"]+[[:space:]]*($|[\n<])";

	/**
	 * Content worth reading. The search for an address on a line of its own is slow, so a quick pattern comes first.
	 */
	private const PATTERNS = array(
		array( '<(iframe|script|embed|object|form)|wp:(embed |core-embed|kadence/(googlemaps|videopopup))' ),
		array( "[\n>][[:space:]]*https?://", self::LINE ),
		array( '^[[:space:]]*https?://', self::LINE ),
	);

	/**
	 * Embeds found so far, by name.
	 *
	 * @var array<string, array{name: string, provider: string, where: array<int, array{label: string, url: string}>}>
	 */
	private array $found = array();

	/**
	 * Creates the scan.
	 *
	 * @param Sources $sources Content to read.
	 */
	public function __construct( private Sources $sources ) {}

	/**
	 * Host of an address on another website.
	 *
	 * @param string $url Address.
	 * @return string Empty for this website, a relative address or anything that is not a web address.
	 */
	public static function host( string $url ): string {
		$url = trim( $url );
		$url = str_starts_with( $url, '//' ) ? 'https:' . $url : $url;
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === $host ? '' : (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Name and company behind an address.
	 *
	 * @param string $url Address.
	 * @return array{0: string, 1: string} Both are the host when the website is not known.
	 */
	private static function identify( string $url ): array {
		$host = self::host( $url );
		$full = $host . wp_parse_url( str_starts_with( $url, '//' ) ? 'https:' . $url : $url, PHP_URL_PATH );
		foreach ( self::KNOWN as $match => $names ) {
			list( $domain, $path ) = explode( '/', $match, 2 ) + array( 1 => '' );
			$is_host               = $host === $domain || str_ends_with( $host, '.' . $domain );
			if ( $is_host && ( '' === $path || str_contains( $full, '/' . $path ) ) ) {
				return $names;
			}
		}
		return array( $host, $host );
	}

	/**
	 * Everything found.
	 *
	 * @param array<string, array<string, mixed>> $forms Forms from Form_Scan, which can use an outside check for robots.
	 * @return array<string, array{name: string, provider: string, where: array<int, array{label: string, url: string}>}>
	 */
	public function run( array $forms ): array {
		foreach ( $this->sources->posts( self::PATTERNS ) as $post ) {
			$this->read( $post->post_content, Sources::post_place( $post ) );
		}
		foreach ( Sources::templates() as $template ) {
			$this->read( (string) $template->content, Sources::template_place( $template ) );
		}
		$checks = array(
			'googlev2'  => 'https://www.google.com/recaptcha/',
			'googlev3'  => 'https://www.google.com/recaptcha/',
			'hcaptcha'  => 'https://hcaptcha.com/',
			'turnstile' => 'https://challenges.cloudflare.com/',
		);
		foreach ( $forms as $form ) {
			foreach ( '' === $form['captcha'] ? array() : $form['where'] as $place ) {
				$this->add( $checks[ $form['captcha'] ] ?? '', $place );
			}
		}
		return $this->found;
	}

	/**
	 * Records an address.
	 *
	 * @param string                            $url   Address.
	 * @param array{label: string, url: string} $place Where it was found.
	 * @return void
	 */
	private function add( string $url, array $place ): void {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === self::host( $url ) ) {
			return;
		}
		list( $name, $provider ) = self::identify( $url );
		$this->found[ $name ]    = $this->found[ $name ] ?? array(
			'name'     => $name,
			'provider' => $provider,
			'where'    => array(),
		);
		if ( ! in_array( $place, $this->found[ $name ]['where'], true ) ) {
			$this->found[ $name ]['where'][] = $place;
		}
	}

	/**
	 * Reads one piece of content.
	 *
	 * @param string                            $content Block markup or HTML.
	 * @param array{label: string, url: string} $place   Where it is.
	 * @return void
	 */
	private function read( string $content, array $place ): void {
		foreach ( Sources::walk( parse_blocks( $content ) ) as $block ) {
			$name  = (string) $block['blockName'];
			$attrs = $block['attrs'];
			if ( 'core/embed' === $name || str_starts_with( $name, 'core-embed/' ) ) {
				$this->add( (string) ( $attrs['url'] ?? '' ), $place );
				continue;
			}
			if ( 'kadence/googlemaps' === $name ) {
				$this->add( 'https://www.google.com/maps/', $place );
			}
			if ( 'kadence/videopopup' === $name ) {
				$this->add( (string) ( $attrs['url'] ?? '' ), $place );
				$this->add( (string) ( $attrs['media'][0]['url'] ?? '' ), $place );
			}
			$html = $block['innerHTML'];
			if ( str_contains( $html, '<' ) ) {
				$this->tags( $html, $place );
			}
			// WordPress turns an address on a line of its own into an embed, if it knows the website.
			if ( str_contains( $html, 'http' ) && preg_match_all( '#(?:^|\n|<p>)\s*(https?://[^\s<>"]+)\s*(?=$|\n|</p>)#', $html, $lines ) ) {
				foreach ( $lines[1] as $url ) {
					if ( _wp_oembed_get_object()->get_provider( $url, array( 'discover' => false ) ) ) {
						$this->add( $url, $place );
					}
				}
			}
		}
	}

	/**
	 * Reads tags that load something from another website, and forms that send answers there.
	 *
	 * @param string                            $html  HTML.
	 * @param array{label: string, url: string} $place Where it is.
	 * @return void
	 */
	private function tags( string $html, array $place ): void {
		$sources = array(
			'IFRAME' => array( 'src', 'data-src' ),
			'SCRIPT' => array( 'src' ),
			'EMBED'  => array( 'src' ),
			'OBJECT' => array( 'data' ),
			'FORM'   => array( 'action' ),
		);
		$tags    = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( $sources[ $tags->get_tag() ] ?? array() as $attribute ) {
				$value = $tags->get_attribute( $attribute );
				if ( is_string( $value ) ) {
					$this->add( $value, $place );
				}
			}
		}
	}
}
