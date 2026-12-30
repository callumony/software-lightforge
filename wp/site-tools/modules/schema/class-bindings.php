<?php
/**
 * Dynamic values.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Values read from the site or the current page each time a graph is built.
 */
final class Bindings {

	/**
	 * Available bindings with the field kinds they suit. An empty list suits every kind.
	 *
	 * @return array<string, array{label: string, kinds: string[]}>
	 */
	public static function all(): array {
		$text = array( 'text', 'longtext' );
		$list = array(
			'site_name'        => array( __( 'Site name', 'liteforge-site-tools' ), $text ),
			'site_description' => array( __( 'Site tagline', 'liteforge-site-tools' ), $text ),
			'site_url'         => array( __( 'Site URL', 'liteforge-site-tools' ), array( 'url' ) ),
			'site_language'    => array( __( 'Site language', 'liteforge-site-tools' ), array( 'text' ) ),
			'site_logo'        => array( __( 'Site logo', 'liteforge-site-tools' ), array( 'image' ) ),
			'site_icon'        => array( __( 'Site icon', 'liteforge-site-tools' ), array( 'image' ) ),
			'post_title'       => array( __( 'Page title', 'liteforge-site-tools' ), $text ),
			'post_excerpt'     => array( __( 'Excerpt', 'liteforge-site-tools' ), $text ),
			'featured_image'   => array( __( 'Featured image', 'liteforge-site-tools' ), array( 'image' ) ),
			'author_name'      => array( __( 'Author name', 'liteforge-site-tools' ), $text ),
			'author_url'       => array( __( 'Author page', 'liteforge-site-tools' ), array( 'url' ) ),
			'date_published'   => array( __( 'Date published', 'liteforge-site-tools' ), array( 'date' ) ),
			'date_modified'    => array( __( 'Date modified', 'liteforge-site-tools' ), array( 'date' ) ),
			'permalink'        => array( __( 'Page URL', 'liteforge-site-tools' ), array( 'url' ) ),
			'post_meta'        => array( __( 'Custom field', 'liteforge-site-tools' ), array() ),
		);
		if ( function_exists( 'wc_get_product' ) ) {
			$list += array(
				'woo_price'        => array( __( 'WooCommerce price', 'liteforge-site-tools' ), array( 'price' ) ),
				'woo_currency'     => array( __( 'WooCommerce currency', 'liteforge-site-tools' ), array( 'currency' ) ),
				'woo_stock'        => array( __( 'WooCommerce stock status', 'liteforge-site-tools' ), array( 'enum' ) ),
				'woo_sku'          => array( __( 'WooCommerce SKU', 'liteforge-site-tools' ), array( 'text' ) ),
				'woo_rating'       => array( __( 'WooCommerce average rating', 'liteforge-site-tools' ), array( 'count' ) ),
				'woo_review_count' => array( __( 'WooCommerce review count', 'liteforge-site-tools' ), array( 'count' ) ),
			);
		}
		return array_map(
			static fn( array $item ) => array(
				'label' => $item[0],
				'kinds' => $item[1],
			),
			$list
		);
	}

	/**
	 * Whether a binding exists and suits a field kind.
	 *
	 * @param string $name Binding name.
	 * @param string $kind Field kind.
	 * @return bool
	 */
	public static function suits( string $name, string $kind ): bool {
		$binding = self::all()[ $name ] ?? null;
		return $binding && ( ! $binding['kinds'] || in_array( $kind, $binding['kinds'], true ) );
	}

	/**
	 * Reads a binding.
	 *
	 * @param string  $name    Binding name.
	 * @param string  $arg     Custom field name for post_meta.
	 * @param Context $context Current page.
	 * @return string Raw value, or an empty string.
	 */
	public static function read( string $name, string $arg, Context $context ): string {
		$post = $context->post;
		switch ( $name ) {
			case 'site_name':
				return Context::plain( get_bloginfo( 'name' ) );
			case 'site_description':
				return Context::plain( get_bloginfo( 'description' ) );
			case 'site_url':
				return Context::home_url();
			case 'site_language':
				return get_bloginfo( 'language' );
			case 'site_logo':
				return (string) ( (int) get_theme_mod( 'custom_logo' ) ?: '' );
			case 'site_icon':
				return (string) ( (int) get_option( 'site_icon' ) ?: '' );
			case 'post_title':
				return $context->title;
			case 'permalink':
				return $context->url;
		}
		if ( ! $post ) {
			return '';
		}
		switch ( $name ) {
			case 'post_excerpt':
				if ( ! $context->has_public_content() ) {
					return '';
				}
				return Context::plain( '' !== $post->post_excerpt ? $post->post_excerpt : wp_trim_words( Faq::static_text( Faq::parse( $post->post_content ) ), 30 ) );
			case 'featured_image':
				return (string) ( (int) get_post_thumbnail_id( $post ) ?: '' );
			case 'author_name':
				return (string) get_the_author_meta( 'display_name', (int) $post->post_author );
			case 'author_url':
				return $post->post_author ? get_author_posts_url( (int) $post->post_author ) : '';
			case 'date_published':
				return '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : (string) get_post_time( DATE_W3C, false, $post );
			case 'date_modified':
				return '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : (string) get_post_modified_time( DATE_W3C, false, $post );
			case 'post_meta':
				return self::meta( $post->ID, $arg );
		}
		return self::woocommerce( $name, $post->ID );
	}

	/**
	 * Reads a custom field. Hidden fields are refused because plugins keep private data in them.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Custom field name.
	 * @return string
	 */
	private static function meta( int $post_id, string $key ): string {
		/**
		 * Filters whether structured data may read a custom field. Fields whose name starts with an underscore are refused by default.
		 *
		 * @param bool   $allowed Whether the field may be read.
		 * @param string $key     Custom field name.
		 * @param int    $post_id Post ID.
		 */
		if ( '' === $key || ! apply_filters( 'lfst_schema_allowed_meta_key', ! is_protected_meta( $key, 'post' ), $key, $post_id ) ) {
			return '';
		}
		$value = get_post_meta( $post_id, $key, true );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Reads a value from a WooCommerce product.
	 *
	 * @param string $name    Binding name.
	 * @param int    $post_id Product ID.
	 * @return string
	 */
	private static function woocommerce( string $name, int $post_id ): string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( ! $product ) {
			return '';
		}
		$stock = array(
			'instock'     => 'InStock',
			'outofstock'  => 'OutOfStock',
			'onbackorder' => 'BackOrder',
		);
		return (string) match ( $name ) {
			'woo_price'        => $product->get_price(),
			'woo_currency'     => get_woocommerce_currency(),
			'woo_stock'        => $stock[ $product->get_stock_status() ] ?? '',
			'woo_sku'          => $product->get_sku(),
			'woo_rating'       => $product->get_average_rating(),
			'woo_review_count' => $product->get_review_count(),
			default            => '',
		};
	}
}
