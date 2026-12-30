<?php
/**
 * Other sources of structured data.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Detects plugins that already output structured data, so no type is printed twice.
 */
final class Providers {

	/**
	 * Plugins that output structured data on a page, whether or not the owner chose to ignore them.
	 *
	 * @param Context $context Page being described.
	 * @return array<string, array{label: string, types: string[]}>
	 */
	public static function active( Context $context ): array {
		$base      = array( 'Organization', 'Person', 'WebSite', 'WebPage', 'Article', 'BreadcrumbList' );
		$content   = $context->has_public_content() ? $context->post->post_content : '';
		$providers = array();
		if ( defined( 'WPSEO_VERSION' ) ) {
			$providers['yoast'] = array(
				'label' => 'Yoast SEO',
				'types' => array_merge( $base, Faq::has_block( $content, 'yoast/faq-block' ) ? array( 'FAQPage' ) : array() ),
			);
		}
		if ( defined( 'RANK_MATH_VERSION' ) && ( ! is_callable( array( '\RankMath\Helper', 'is_module_active' ) ) || \RankMath\Helper::is_module_active( 'rich-snippet' ) ) ) {
			$providers['rank-math'] = array(
				'label' => 'Rank Math SEO',
				'types' => array_merge( $base, Faq::has_block( $content, 'rank-math/faq-block' ) ? array( 'FAQPage' ) : array() ),
			);
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			$providers['aioseo'] = array(
				'label' => 'All in One SEO',
				'types' => array_merge( $base, Faq::has_block( $content, 'aioseo/faq' ) ? array( 'FAQPage' ) : array() ),
			);
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$providers['seopress'] = array(
				'label' => 'SEOPress',
				'types' => array_merge( array( 'Organization', 'Person', 'WebSite' ), defined( 'SEOPRESS_PRO_VERSION' ) ? array( 'BreadcrumbList' ) : array() ),
			);
		}
		if ( class_exists( 'WooCommerce', false ) && $context->post && 'product' === $context->post->post_type ) {
			$providers['woocommerce'] = array(
				'label' => 'WooCommerce',
				'types' => array( 'Product', 'BreadcrumbList' ),
			);
		}
		if ( self::kadence_faq( $content ) ) {
			$providers['kadence'] = array(
				'label' => 'Kadence Accordion',
				'types' => array( 'FAQPage' ),
			);
		}
		/**
		 * Filters the plugins known to output structured data on a page.
		 *
		 * @param array   $providers Provider ID mapped to its label and the types it outputs.
		 * @param Context $context   Page being described.
		 */
		return (array) apply_filters( 'lfst_schema_providers', $providers, $context );
	}

	/**
	 * Whether Kadence prints its own FAQ data: an accordion in the content, or one it has already collected from a template.
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	public static function kadence_faq( string $content ): bool {
		if ( ! class_exists( 'Kadence_Blocks_Frontend', false ) ) {
			return false;
		}
		return Faq::has_block( $content, 'kadence/accordion', 'faqSchema' ) || ( property_exists( 'Kadence_Blocks_Frontend', 'faq_schema' ) && null !== \Kadence_Blocks_Frontend::$faq_schema );
	}

	/**
	 * Which provider owns each type on a page.
	 *
	 * @param Context              $context  Page being described.
	 * @param array<string, mixed> $settings Module settings.
	 * @return array<string, string> Type mapped to the owner's label.
	 */
	public static function owners( Context $context, array $settings ): array {
		$owners = array();
		foreach ( $settings['skipTypes'] as $type ) {
			$owners[ $type ] = __( 'another tool, as set under Structured data', 'liteforge-site-tools' );
		}
		foreach ( self::active( $context ) as $id => $provider ) {
			if ( in_array( $id, $settings['ignoreProviders'], true ) || ( 'kadence' === $id && $settings['replaceKadenceFaq'] ) ) {
				continue;
			}
			foreach ( $provider['types'] as $type ) {
				$owners[ $type ] ??= $provider['label'];
			}
		}
		return $owners;
	}
}
