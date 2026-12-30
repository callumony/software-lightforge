<?php
/**
 * Fixes that can be switched on and off.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Adds hooks only for the fixes that are on. No content is changed, so switching a fix off undoes it completely.
 */
final class Fixes {

	public const SWITCHES = array( 'no_emoji', 'no_embed', 'slow_heartbeat', 'lazy_pictures' );

	// Pictures narrower than this are taken for logos and icons.
	private const SMALL = 150;

	/**
	 * Whether the page being built holds an embedded WordPress post.
	 *
	 * @var bool
	 */
	private static bool $embeds = false;

	/**
	 * Adds the hooks of the active fixes.
	 *
	 * @return void
	 */
	public static function start(): void {
		$on = Performance::settings();
		if ( $on['slow_heartbeat'] ) {
			add_filter( 'heartbeat_settings', array( self::class, 'heartbeat' ), 99 );
		}
		if ( is_admin() ) {
			return;
		}
		if ( $on['no_emoji'] ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'embed_head', 'print_emoji_detection_script' );
			remove_action( 'enqueue_embed_scripts', 'wp_enqueue_emoji_styles' );
		}
		if ( $on['no_embed'] ) {
			add_filter( 'embed_oembed_html', array( self::class, 'notice_embed' ), 99 );
			add_filter( 'the_content', array( self::class, 'notice_embed' ), 99 );
			add_action( 'wp_enqueue_scripts', array( self::class, 'embed_in_footer' ), PHP_INT_MAX );
			// WordPress prints footer scripts at 20.
			add_action( 'wp_footer', array( self::class, 'drop_embed' ), 19 );
		}
		if ( $on['lazy_pictures'] ) {
			add_filter( 'wp_template_enhancement_output_buffer', array( self::class, 'pictures' ) );
		}
		if ( $on['preload'] ) {
			add_filter( 'wp_preload_resources', array( self::class, 'preload' ) );
		}
	}

	/**
	 * Makes the regular background request run once a minute at most.
	 *
	 * @param array $settings Settings of the background request.
	 * @return array
	 */
	public static function heartbeat( $settings ): array {
		return array(
			'interval'        => 60,
			'minimalInterval' => 60,
		) + (array) $settings;
	}

	/**
	 * Remembers that the page needs the script for embedded posts.
	 *
	 * @param mixed $html Markup.
	 * @return mixed The same markup.
	 */
	public static function notice_embed( $html ) {
		if ( is_string( $html ) && str_contains( $html, 'wp-embedded-content' ) ) {
			self::$embeds = true;
		}
		return $html;
	}

	/**
	 * Moves the script for embedded posts to the end of the page, where it is known whether it is needed.
	 *
	 * @return void
	 */
	public static function embed_in_footer(): void {
		wp_scripts()->add_data( 'wp-embed', 'group', 1 );
	}

	/**
	 * Leaves the script for embedded posts out of pages without one.
	 *
	 * @return void
	 */
	public static function drop_embed(): void {
		if ( ! self::$embeds ) {
			wp_dequeue_script( 'wp-embed' );
		}
	}

	/**
	 * Lets the first picture load at once and pictures further down only when they are needed.
	 *
	 * @param string $html Finished page.
	 * @return string
	 */
	public static function pictures( $html ) {
		if ( ! is_string( $html ) || is_feed() ) {
			return $html;
		}
		$tags   = new \WP_HTML_Tag_Processor( $html );
		$hidden = false;
		$seen   = 0;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'NOSCRIPT' === $tags->get_tag() ) {
				$hidden = ! $tags->is_tag_closer();
			}
			if ( $hidden || 'IMG' !== $tags->get_tag() ) {
				continue;
			}
			$width    = $tags->get_attribute( 'width' );
			$loading  = $tags->get_attribute( 'loading' );
			$priority = $tags->get_attribute( 'fetchpriority' );
			// WordPress marks pictures that may be hidden, for example in a menu, with "low" or "auto".
			if ( in_array( $priority, array( 'low', 'auto' ), true ) || ( is_numeric( $width ) && (int) $width < self::SMALL ) ) {
				continue;
			}
			++$seen;
			if ( 1 === $seen ) {
				if ( is_string( $loading ) && 'lazy' === strtolower( $loading ) ) {
					$tags->remove_attribute( 'loading' );
				}
				continue;
			}
			// Without a size the page would jump when a late picture arrives.
			if ( $seen > 3 && null === $loading && null === $priority && is_numeric( $width ) && is_numeric( $tags->get_attribute( 'height' ) ) ) {
				$tags->set_attribute( 'loading', 'lazy' );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Entries for one page.
	 *
	 * @param string $page Page key.
	 * @return array<int, array<string, string>>
	 */
	public static function preloads( string $page ): array {
		return array_values( array_filter( Performance::settings()['preload'], static fn( $entry ) => $page === $entry['page'] ) );
	}

	/**
	 * Asks browsers to load the chosen font or picture early.
	 *
	 * @param mixed $resources Files announced so far.
	 * @return array
	 */
	public static function preload( $resources ): array {
		$resources = is_array( $resources ) ? $resources : array();
		$own       = array();
		foreach ( self::preloads( Page::current() ) as $entry ) {
			$url = $entry['url'];
			if ( isset( $own[ $url ] ) ) {
				// Chosen for phones and for large screens: WordPress prints an address once, so it has to be for both.
				unset( $own[ $url ]['media'] );
				continue;
			}
			$own[ $url ] = array(
				'href' => $url,
				'as'   => $entry['kind'],
			);
			if ( 'font' === $entry['kind'] ) {
				$own[ $url ] += array(
					'type'        => 'font/' . strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ),
					'crossorigin' => 'anonymous',
				);
				continue;
			}
			$own[ $url ] += array_filter(
				array(
					'imagesrcset'   => $entry['srcset'],
					'imagesizes'    => $entry['sizes'],
					'media'         => $entry['media'],
					'fetchpriority' => 'high',
				)
			);
		}
		return array_merge( $resources, array_values( $own ) );
	}

	/**
	 * Checks an entry before it is saved.
	 *
	 * @param array<string, string> $entry Entry after schema validation.
	 * @return array<string, string>|\WP_Error
	 */
	public static function clean( array $entry ) {
		$url = sanitize_url( $entry['url'], array( 'http', 'https' ) );
		if ( ! Page::is_own_file( $url ) ) {
			return new \WP_Error( 'lfst_preload_foreign', __( 'Only files on this site can be loaded early. This one comes from another server.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( ! preg_match( 'font' === $entry['kind'] ? '/\.woff2?$/i' : '/\.(?:jpe?g|png|gif|webp|avif)$/i', $path ) ) {
			return new \WP_Error( 'lfst_preload_type', __( 'This file cannot be loaded early. Fonts must be WOFF or WOFF2, and pictures JPEG, PNG, GIF, WebP or AVIF.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		if ( 'other' === $entry['page'] || ! Page::exists( $entry['page'] ) ) {
			return new \WP_Error( 'lfst_preload_page', __( 'This page no longer exists or cannot be told apart from other pages, so nothing can be loaded early on it.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		$srcset = array();
		foreach ( 'image' === $entry['kind'] ? preg_split( '/,\s+/', trim( $entry['srcset'] ), -1, PREG_SPLIT_NO_EMPTY ) : array() as $candidate ) {
			$parts = preg_split( '/\s+/', trim( $candidate ) );
			$file  = sanitize_url( $parts[0], array( 'http', 'https' ) );
			if ( Page::is_own_file( $file ) && preg_match( '/^\d{1,5}(?:\.\d{1,3})?[wx]$/', $parts[1] ?? '' ) ) {
				$srcset[] = $file . ' ' . $parts[1];
			}
		}
		return array(
			'page'   => $entry['page'],
			'kind'   => $entry['kind'],
			'url'    => $url,
			'srcset' => implode( ', ', $srcset ),
			'sizes'  => $srcset ? sanitize_text_field( $entry['sizes'] ) : '',
			'media'  => 'image' === $entry['kind'] ? $entry['media'] : '',
		);
	}
}
