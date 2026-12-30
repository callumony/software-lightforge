<?php
/**
 * Share block.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Social;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Seo\Document;

defined( 'ABSPATH' ) || exit;

/**
 * Builds share links. They are plain links: nothing loads from a network until a visitor follows one.
 */
final class Share {

	/**
	 * Icon paths drawn for this block on a 24 by 24 grid, as strokes.
	 */
	private const ICONS = array(
		'facebook'  => 'M15 4h-1.5A3.5 3.5 0 0 0 10 7.5V20M7 11.5h7',
		'x'         => 'M5 5l14 14M19 5L5 19',
		'linkedin'  => 'M6 10v8M6 6v.01M11 18v-8M11 13.5a3.5 3.5 0 0 1 7 0V18',
		'pinterest' => 'M9 20l3-10M8 13.5A4.75 4.75 0 1 1 12.5 15.5c-1 0-1.8-.4-2.2-1',
		'reddit'    => 'M4 14a8 5.5 0 1 0 16 0a8 5.5 0 1 0-16 0M9 13v.01M15 13v.01M9.5 16.5q2.5 1.5 5 0M12 8.5l1-4.5 4 1',
		'whatsapp'  => 'M4 20l1.3-4A8 8 0 1 1 8.2 18.900zM9 9.5c0 3 2.5 5.5 5.5 5.5',
		'bluesky'   => 'M12 11C10.5 8 7.5 5 4.5 5c0 4 .5 7 4.5 7-3 .5-3.5 3-1.5 5S11 17 12 14c1 3 2.5 5 4.5 3s1.5-4.5-1.5-5c4 0 4.5-3 4.5-7-3 0-6 3-7.5 6z',
		'mastodon'  => 'M8 15V9.5a2 2 0 0 1 4 0V12M12 9.5a2 2 0 0 1 4 0V15M9 20c-3.5-.5-5-3-5-7V8q0-4 4-4h8q4 0 4 4v4q0 5-5 5.5',
		'email'     => 'M4 6h16v12H4zM4 7l8 6 8-6',
		'copy'      => 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.700l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.700l1-1',
		'native'    => 'M12 15V4M8 7.5L12 3.5l4 4M6 11v9h12v-9',
	);

	/**
	 * Names of the available share methods, in display order.
	 *
	 * @return array<string, string>
	 */
	public static function networks(): array {
		return array(
			'facebook'  => __( 'Facebook', 'liteforge-site-tools' ),
			'x'         => __( 'X', 'liteforge-site-tools' ),
			'linkedin'  => __( 'LinkedIn', 'liteforge-site-tools' ),
			'pinterest' => __( 'Pinterest', 'liteforge-site-tools' ),
			'reddit'    => __( 'Reddit', 'liteforge-site-tools' ),
			'whatsapp'  => __( 'WhatsApp', 'liteforge-site-tools' ),
			'bluesky'   => __( 'Bluesky', 'liteforge-site-tools' ),
			'mastodon'  => __( 'Mastodon', 'liteforge-site-tools' ),
			'email'     => __( 'Email', 'liteforge-site-tools' ),
			'copy'      => __( 'Copy link', 'liteforge-site-tools' ),
			'native'    => __( 'Share', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Builds the address that opens a network's share form.
	 *
	 * @param string $network Network identifier.
	 * @param string $url     Address to share.
	 * @param string $title   Plain text title.
	 * @param string $image   Image address, used by Pinterest.
	 * @param string $server  Mastodon server name.
	 * @return string Unescaped address, or an empty string for methods that are not links.
	 */
	public static function link( string $network, string $url, string $title, string $image = '', string $server = '' ): string {
		$u    = rawurlencode( $url );
		$t    = rawurlencode( $title );
		$both = rawurlencode( trim( "{$title} {$url}" ) );
		switch ( $network ) {
			case 'facebook':
				return "https://www.facebook.com/sharer/sharer.php?u={$u}";
			case 'x':
				return "https://x.com/intent/post?url={$u}&text={$t}";
			case 'linkedin':
				return "https://www.linkedin.com/sharing/share-offsite/?url={$u}";
			case 'pinterest':
				return "https://www.pinterest.com/pin/create/button/?url={$u}&description={$t}" . ( '' !== $image ? '&media=' . rawurlencode( $image ) : '' );
			case 'reddit':
				return "https://www.reddit.com/submit?url={$u}&title={$t}";
			case 'whatsapp':
				return "https://wa.me/?text={$both}";
			case 'bluesky':
				return "https://bsky.app/intent/compose?text={$both}";
			case 'mastodon':
				$server = strtolower( trim( $server ) );
				$server = preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $server ) ? $server : 'mastodon.social';
				return "https://{$server}/share?text={$both}";
			case 'email':
				return "mailto:?subject={$t}&body={$both}";
		}
		return '';
	}

	/**
	 * Finds what the block shares: the post it belongs to inside a query loop, otherwise the page being shown.
	 *
	 * @param \WP_Block $block Block instance.
	 * @return array{url: string, title: string, image: string}|null
	 */
	private static function target( \WP_Block $block ): ?array {
		$post    = get_post( $block->context['postId'] ?? null );
		$rest    = wp_is_serving_rest_request();
		$is_page = ! $rest && ( ! isset( $block->context['postId'] ) || get_queried_object_id() === (int) $block->context['postId'] );
		if ( $is_page ) {
			$context = Document::context();
			$url     = Document::canonical( $context );
		} elseif ( $post ) {
			$context = array(
				'key'    => 'post_type:' . $post->post_type,
				'object' => $post,
			);
			$url     = (string) ( wp_get_canonical_url( $post ) ?: get_permalink( $post ) );
		} else {
			return null;
		}
		if ( '' === $url ) {
			return null;
		}
		$social = Plugin::module( 'social' );
		if ( ! $social instanceof Social ) {
			return null;
		}
		return array(
			'url'   => $url,
			'title' => $social->page_title( $context ),
			'image' => $social->page_image( $context['object'] )['url'] ?? '',
		);
	}

	/**
	 * Renders the block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param \WP_Block            $block      Block instance.
	 * @return string Escaped HTML, empty when there is no public address to share.
	 */
	public static function render( array $attributes, \WP_Block $block ): string {
		$target   = self::target( $block );
		$networks = array_intersect_key( self::networks(), array_flip( array_filter( $attributes['networks'], 'is_string' ) ) );
		if ( ! $target || ! $networks ) {
			return '';
		}
		$style  = in_array( $attributes['display'], array( 'icon', 'text' ), true ) ? $attributes['display'] : 'both';
		$items  = '';
		$script = false;
		foreach ( $networks as $id => $name ) {
			$icon   = 'text' === $style ? '' : '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' . esc_attr( self::ICONS[ $id ] ) . '"/></svg>';
			$hidden = 'icon' === $style ? ' lfst-share__hidden' : '';
			if ( 'copy' === $id || 'native' === $id ) {
				// Buttons need JavaScript, so the script reveals them. It does not run in the editor preview.
				$script = true;
				$items .= '<li' . ( wp_is_serving_rest_request() ? '' : ' hidden' ) . '>';
				$items .= sprintf( '<button type="button" class="lfst-share__item" data-lfst-share="%1$s">%2$s<span class="lfst-share__name%3$s">%4$s</span></button>', esc_attr( $id ), $icon, $hidden, esc_html( $name ) ) . '</li>';
				continue;
			}
			$href = self::link( $id, $target['url'], $target['title'], $target['image'], $attributes['mastodonServer'] );
			if ( 'email' === $id ) {
				$prefix = __( 'Share by', 'liteforge-site-tools' );
				$suffix = '';
				$extra  = '';
			} else {
				$prefix = __( 'Share on', 'liteforge-site-tools' );
				$suffix = __( '(opens in a new tab)', 'liteforge-site-tools' );
				$extra  = ' target="_blank" rel="noopener noreferrer nofollow"';
			}
			$items .= sprintf(
				'<li><a class="lfst-share__item" href="%1$s"%2$s>%3$s<span class="lfst-share__hidden">%4$s </span><span class="lfst-share__name%5$s">%6$s</span>%7$s</a></li>',
				esc_url( $href ),
				$extra,
				$icon,
				esc_html( $prefix ),
				$hidden,
				esc_html( $name ),
				'' === $suffix ? '' : '<span class="lfst-share__hidden"> ' . esc_html( $suffix ) . '</span>'
			);
		}
		$label   = trim( $attributes['label'] );
		$heading = '' !== $label ? '<p class="lfst-share__label">' . esc_html( $label ) . '</p>' : '';
		$wrapper = array(
			'role'       => 'group',
			'aria-label' => '' !== $label ? $label : __( 'Share this page', 'liteforge-site-tools' ),
		);
		if ( $script ) {
			$wrapper += array(
				'data-url'    => $target['url'],
				'data-title'  => $target['title'],
				'data-copy'   => __( 'Copy link', 'liteforge-site-tools' ),
				'data-copied' => __( 'Link copied.', 'liteforge-site-tools' ),
				/* translators: %s: page address. */
				'data-failed' => __( 'The link could not be copied. Copy this address: %s', 'liteforge-site-tools' ),
			);
		}
		return sprintf(
			'<div %1$s>%2$s<ul>%3$s</ul>%4$s</div>',
			get_block_wrapper_attributes( $wrapper ),
			$heading,
			$items,
			$script ? '<p class="lfst-share__status" role="status"></p>' : ''
		);
	}
}
