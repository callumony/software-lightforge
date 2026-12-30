<?php
/**
 * Checks of details for search engines, sharing and lists.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Seo\Document;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Search title and description, share image, categories and tags. Each method is the callback of one check.
 */
final class Search_Checks {

	/**
	 * Text of the search title or description, as the search engine receives it.
	 *
	 * @param Content $content Content.
	 * @param string  $field   title or description.
	 * @return array{text: string, own: bool}|null Null when the SEO feature is off.
	 */
	private static function seo( Content $content, string $field ): ?array {
		if ( ! Content::feature( 'seo' ) || ! class_exists( Document::class ) ) {
			return null;
		}
		$own = $content->meta( "lfst_seo_{$field}" );
		$own = is_string( $own ) ? trim( $own ) : '';
		if ( '' !== $own ) {
			return array(
				'text' => $own,
				'own'  => true,
			);
		}
		$context = array(
			'key'    => $content->is_front_page() ? 'home' : 'post_type:' . $content->type(),
			'object' => $content->post(),
		);
		return array(
			'text' => Document::render( Document::template( $context['key'], $field ), Document::variables( $context ) ),
			'own'  => false,
		);
	}

	/**
	 * The search title has a good length.
	 *
	 * @param Content $content Content.
	 * @param array   $options min and max characters.
	 * @return array Result.
	 */
	public static function seo_title( Content $content, array $options ): array {
		$title = self::seo( $content, 'title' );
		if ( ! $title ) {
			return Result::skip( __( 'The SEO feature is turned off, so there is no search title to check.', 'liteforge-site-tools' ) );
		}
		return Text_Checks::length(
			mb_strlen( $title['text'] ),
			$options,
			/* translators: 1: number of characters, 2: smallest number. */
			__( 'The search result title has %1$d characters. Use at least %2$d.', 'liteforge-site-tools' ),
			/* translators: 1: number of characters, 2: largest number. */
			__( 'The search result title has %1$d characters, including the site name. Search engines cut it off after about %2$d.', 'liteforge-site-tools' ),
			'seo'
		);
	}

	/**
	 * There is a search description with a good length.
	 *
	 * @param Content $content Content.
	 * @param array   $options min and max characters, and written.
	 * @return array Result.
	 */
	public static function seo_description( Content $content, array $options ): array {
		$description = self::seo( $content, 'description' );
		if ( ! $description ) {
			return Result::skip( __( 'The SEO feature is turned off, so there is no search description to check.', 'liteforge-site-tools' ) );
		}
		if ( ! $description['own'] && ( '' === $description['text'] || ( $options['written'] && '' === $content->excerpt() ) ) ) {
			return Result::fail( __( 'There is no search description. Write one or two sentences under Search appearance. Without it, search engines pick text from the page.', 'liteforge-site-tools' ), array( Result::issue( '', null, 'seo' ) ) );
		}
		return Text_Checks::length(
			mb_strlen( $description['text'] ),
			$options,
			/* translators: 1: number of characters, 2: smallest number. */
			__( 'The search description has %1$d characters. Use at least %2$d.', 'liteforge-site-tools' ),
			/* translators: 1: number of characters, 2: largest number. */
			__( 'The search description has %1$d characters. Search engines cut it off after about %2$d.', 'liteforge-site-tools' ),
			'seo'
		);
	}

	/**
	 * There is an image for sharing.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function social_image( Content $content ): array {
		$own = Content::feature( 'seo' ) ? absint( $content->meta( 'lfst_seo_social_image_id' ) ) : 0;
		if ( $own && wp_attachment_is_image( $own ) ) {
			return Result::pass( __( 'Uses its own social image.', 'liteforge-site-tools' ) );
		}
		if ( $content->thumbnail() ) {
			return Result::pass( __( 'Uses the featured image.', 'liteforge-site-tools' ) );
		}
		$social = Content::feature( 'social' ) ? Plugin::module( 'social' ) : null;
		if ( $social && wp_attachment_is_image( absint( Settings::get( $social )['default_image'] ?? 0 ) ) ) {
			return Result::pass( __( 'Uses the default share image of the site.', 'liteforge-site-tools' ) );
		}
		return Result::fail( __( 'There is no image for when the page is shared. Choose a social image or a featured image.', 'liteforge-site-tools' ), array( Result::issue( '', null, Content::feature( 'seo' ) && $social ? 'social' : 'featured' ) ) );
	}

	/**
	 * There is a category other than the default one.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function category( Content $content ): array {
		if ( ! is_object_in_taxonomy( $content->type(), 'category' ) ) {
			return Result::skip( __( 'This kind of content has no categories.', 'liteforge-site-tools' ) );
		}
		$default = (int) get_option( 'default_category' );
		$chosen  = array_filter( $content->terms( 'category' ), static fn( $term ): bool => (int) $term !== $default );
		if ( $chosen ) {
			return Result::pass();
		}
		$name = get_term_field( 'name', $default, 'category', 'raw' );
		/* translators: %s: name of the default category. */
		return Result::fail( sprintf( __( 'Only the default category “%s” is used. Choose a category that fits.', 'liteforge-site-tools' ), is_string( $name ) ? $name : '' ), array( Result::issue( '', null, 'category' ) ) );
	}

	/**
	 * There are enough tags.
	 *
	 * @param Content $content Content.
	 * @param array   $options min tags.
	 * @return array Result.
	 */
	public static function tags( Content $content, array $options ): array {
		if ( ! is_object_in_taxonomy( $content->type(), 'post_tag' ) ) {
			return Result::skip( __( 'This kind of content has no tags.', 'liteforge-site-tools' ) );
		}
		$count = count( $content->terms( 'post_tag' ) );
		return $count < $options['min']
			/* translators: 1: number of tags, 2: smallest number. */
			? Result::fail( sprintf( __( 'Tags: %1$d. Add at least %2$d.', 'liteforge-site-tools' ), $count, $options['min'] ), array( Result::issue( '', null, 'tags' ) ) )
			: Result::pass();
	}
}
