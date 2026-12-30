<?php
/**
 * Output on the public site.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Prints ownership tags and loads the script that starts tags after consent.
 */
final class Front {

	/**
	 * Output buffer level before the head was captured.
	 *
	 * @var int
	 */
	private static int $level = 0;

	/**
	 * Tags this site loads itself, with a valid identifier.
	 *
	 * @return array<string, string> Identifiers by platform.
	 */
	public static function tags(): array {
		$tags = array();
		foreach ( Connections::settings()['tags'] as $platform => $tag ) {
			if ( isset( Catalog::tags()[ $platform ] ) && 'gtm' !== $tag['via'] && Catalog::is_tag( $platform, $tag['id'] ) ) {
				$tags[ $platform ] = $tag['id'];
			}
		}
		return $tags;
	}

	/**
	 * Whether the Google Tag Manager feature loads a container.
	 *
	 * @return bool
	 */
	public static function has_gtm(): bool {
		$gtm = Plugin::is_enabled( 'gtm' ) ? Plugin::module( 'gtm' ) : null;
		return $gtm && method_exists( $gtm, 'diagnostics' ) && ! empty( $gtm->diagnostics()['loads'] );
	}

	/**
	 * Why tags cannot load.
	 *
	 * @return string Explanation, or an empty string when they can.
	 */
	public static function blocker(): string {
		if ( ! Plugin::is_enabled( 'consent' ) ) {
			return __( 'The Consent feature is off, so visitors cannot be asked and no tag loads. Switch Consent on under Features.', 'liteforge-site-tools' );
		}
		$consent = Plugin::module( 'consent' );
		if ( $consent instanceof \Liteforge\SiteTools\Consent\Consent && ! $consent->can_ask() ) {
			return __( 'Consent is set to show only a notice or nothing, so visitors cannot agree and no tag loads. Under Consent, set "What visitors see" to Automatic.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Lists the tags in the consent dialog. Without this entry nobody could agree to them.
	 *
	 * @param array $services Services registered so far.
	 * @return array
	 */
	public static function consent_services( $services ) {
		$services = is_array( $services ) ? $services : array();
		$catalog  = Catalog::tags();
		foreach ( array_keys( self::tags() ) as $platform ) {
			$tag        = $catalog[ $platform ];
			$services[] = array(
				'id'       => 'connection-' . str_replace( '_', '-', $platform ),
				'name'     => $tag['name'],
				'provider' => $tag['provider'],
				'category' => $tag['category'],
				'purpose'  => $tag['what'],
				'cookies'  => $tag['cookies'],
				'duration' => $tag['duration'],
			);
		}
		return $services;
	}

	/**
	 * Prints Google's consent defaults before any Google tag. The Google Tag Manager feature prints the same ones when
	 * it is in use. This makes no request.
	 *
	 * @return void
	 */
	public static function print_defaults(): void {
		if ( ! array_intersect_key( self::tags(), array_flip( array( 'ga4', 'google_ads' ) ) ) || '' !== self::blocker() || self::has_gtm() ) {
			return;
		}
		$defaults                     = array_fill_keys( array( 'ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage', 'functionality_storage', 'personalization_storage' ), 'denied' );
		$defaults['security_storage'] = 'granted';
		wp_print_inline_script_tag(
			'window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){dataLayer.push(arguments)};'
			. 'gtag("consent","default",' . wp_json_encode( $defaults ) . ');gtag("set","ads_data_redaction",true);',
			array( 'id' => 'lfst-connections-default' )
		);
	}

	/**
	 * Loads the script that waits for consent.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$tags = self::tags();
		if ( ! $tags || '' !== self::blocker() ) {
			return;
		}
		$catalog = Catalog::tags();
		$config  = array(
			'tags'    => array(),
			'events'  => array(),
			// The Google Tag Manager feature already reports consent changes to Google.
			'signals' => ! self::has_gtm(),
		);
		foreach ( $tags as $platform => $id ) {
			$config['tags'][ $platform ] = array( $id, $catalog[ $platform ]['category'] );
		}
		foreach ( Connections::settings()['events'] as $event ) {
			if ( isset( $tags[ $event['platform'] ] ) && Catalog::is_target( $event['platform'], $event['target'] ) ) {
				$config['events'][] = $event;
			}
		}
		$asset = require LFST_DIR . 'build/connections-view/view.asset.php';
		wp_enqueue_script( 'lfst-connections', LFST_URL . 'build/connections-view/view.js', array( 'lfst-consent' ), $asset['version'], array( 'strategy' => 'defer' ) );
		wp_add_inline_script( 'lfst-connections', 'window.lfstConnections=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Valid ownership codes by service.
	 *
	 * @return array<string, string[]>
	 */
	public static function verifications(): array {
		$result = array();
		foreach ( Catalog::verifications() as $service => $info ) {
			$valid = array_filter( (array) ( Connections::settings()['verification'][ $service ] ?? array() ), static fn( $token ) => is_string( $token ) && preg_match( $info['pattern'], $token ) );
			if ( $valid ) {
				$result[ $service ] = array_values( $valid );
			}
		}
		return $result;
	}

	/**
	 * Watches the head of the home page, which is where these services look for their tags.
	 *
	 * @return void
	 */
	public static function capture_head(): void {
		if ( is_front_page() && self::verifications() ) {
			// Inside the buffer of the SEO feature, which uses the first and last priority.
			add_action( 'wp_head', array( self::class, 'start' ), PHP_INT_MIN + 1 );
			add_action( 'wp_head', array( self::class, 'finish' ), PHP_INT_MAX - 1 );
		}
	}

	/**
	 * Starts capturing the head.
	 *
	 * @return void
	 */
	public static function start(): void {
		self::$level = ob_get_level();
		ob_start();
	}

	/**
	 * Prints the ownership tags that nothing else has printed, then the captured head.
	 *
	 * @return void
	 */
	public static function finish(): void {
		$head = '';
		while ( ob_get_level() > self::$level ) {
			$head = ob_get_clean() . $head;
		}
		$catalog = Catalog::verifications();
		foreach ( self::verifications() as $service => $tokens ) {
			$printed = self::find_tokens( $head, $catalog[ $service ]['meta'] );
			// Several people can each verify the same site, so a different code is not a duplicate.
			foreach ( array_diff( $tokens, $printed ) as $token ) {
				printf( '<meta name="%s" content="%s">' . "\n", esc_attr( $catalog[ $service ]['meta'] ), esc_attr( $token ) );
			}
		}
		echo $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output already printed by wp_head callbacks.
	}

	/**
	 * Contents of the meta tags with a name.
	 *
	 * @param string $html Markup.
	 * @param string $name Name in lower case.
	 * @return string[]
	 */
	public static function find_tokens( string $html, string $name ): array {
		$found = array();
		$tag   = new \WP_HTML_Tag_Processor( $html );
		while ( $tag->next_tag( 'META' ) ) {
			if ( strtolower( (string) $tag->get_attribute( 'name' ) ) === $name ) {
				$found[] = trim( (string) $tag->get_attribute( 'content' ) );
			}
		}
		return $found;
	}
}
