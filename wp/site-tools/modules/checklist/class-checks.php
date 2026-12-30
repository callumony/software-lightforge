<?php
/**
 * List of checks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Knows every available check and the owner's choices for each: level per content type, limits and order.
 */
final class Checks {

	/** How much a check matters. */
	public const LEVELS = array( 'off', 'nice', 'must' );

	/** Kinds of items the owner adds. */
	public const KINDS = array( 'tick', 'contains', 'excludes' );

	/** Most items in the list. */
	public const MAX_ITEMS = 100;

	/**
	 * Every available check, keyed by identifier.
	 *
	 * @return array<string, array{title: string, help: string, levels: array<string, string>, options: array, callback: callable}>
	 */
	public static function all(): array {
		$number = static fn( string $title, int $value, int $min, int $max ): array => array(
			'type'    => 'integer',
			'title'   => $title,
			'default' => $value,
			'minimum' => $min,
			'maximum' => $max,
		);
		$list   = static fn( string $title, string $words ): array => array(
			'type'        => 'array',
			'title'       => $title,
			'description' => __( 'One per line.', 'liteforge-site-tools' ),
			'default'     => array_values( array_filter( array_map( 'trim', explode( ',', $words ) ) ) ),
			'maxItems'    => 200,
			'items'       => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
		);
		$limits = static fn( int $min, int $max ): array => array(
			'min' => $number( __( 'Fewest characters', 'liteforge-site-tools' ), $min, 0, 1000 ),
			'max' => $number( __( 'Most characters', 'liteforge-site-tools' ), $max, 1, 1000 ),
		);
		$check  = static fn( string $title, string $help, string $post, string $page, callable $callback, array $options = array() ): array => array(
			'title'    => $title,
			'help'     => $help,
			'levels'   => array(
				'post' => $post,
				'page' => $page,
			),
			'options'  => $options,
			'callback' => $callback,
		);

		$checks = array(
			'title'             => $check( __( 'Has a title', 'liteforge-site-tools' ), __( 'The title is not empty.', 'liteforge-site-tools' ), 'must', 'must', array( Text_Checks::class, 'title' ) ),
			'title_length'      => $check( __( 'Title length', 'liteforge-site-tools' ), __( 'The title is neither too short nor too long.', 'liteforge-site-tools' ), 'nice', 'nice', array( Text_Checks::class, 'title_length' ), $limits( 5, 70 ) ),
			'duplicate_title'   => $check( __( 'Title is not used twice', 'liteforge-site-tools' ), __( 'No other published page has the same title.', 'liteforge-site-tools' ), 'nice', 'nice', array( Text_Checks::class, 'duplicate_title' ) ),
			'slug'              => $check( __( 'Readable page address', 'liteforge-site-tools' ), __( 'The last part of the address uses words and is not too long.', 'liteforge-site-tools' ), 'nice', 'nice', array( Text_Checks::class, 'slug' ), array( 'max' => $number( __( 'Most characters', 'liteforge-site-tools' ), 60, 10, 200 ) ) ),
			'h1'                => $check( __( 'One main heading', 'liteforge-site-tools' ), __( 'The page and its template together have exactly one H1.', 'liteforge-site-tools' ), 'must', 'must', array( Text_Checks::class, 'main_heading' ) ),
			'heading_order'     => $check( __( 'Heading levels in order', 'liteforge-site-tools' ), __( 'No level is skipped, such as H2 followed by H4.', 'liteforge-site-tools' ), 'nice', 'nice', array( Text_Checks::class, 'heading_order' ) ),
			'min_words'         => $check( __( 'Enough text', 'liteforge-site-tools' ), __( 'The text has at least this many words. Languages without spaces count characters.', 'liteforge-site-tools' ), 'nice', 'off', array( Text_Checks::class, 'words' ), array( 'min' => $number( __( 'Fewest words', 'liteforge-site-tools' ), 300, 1, 10000 ) ) ),
			'placeholder'       => $check(
				__( 'No placeholder text', 'liteforge-site-tools' ),
				__( 'Finds filler text that was not replaced. A phrase in capitals, such as TODO, is found only in capitals.', 'liteforge-site-tools' ),
				'must',
				'must',
				array( Text_Checks::class, 'placeholder' ),
				/* translators: comma-separated list of texts that people leave on a page by mistake. */
				array( 'phrases' => $list( __( 'Phrases to find', 'liteforge-site-tools' ), __( 'lorem ipsum,dolor sit amet,TODO,TBC,TBD,FIXME,XXX,your text here,insert text here,placeholder text,replace this text,add your text', 'liteforge-site-tools' ) ) )
			),
			'image_alt'         => $check( __( 'Images have alternative text', 'liteforge-site-tools' ), __( 'Every image is described, or marked as decorative.', 'liteforge-site-tools' ), 'must', 'must', array( Image_Checks::class, 'alt' ) ),
			'alt_filename'      => $check( __( 'Alternative text is not a file name', 'liteforge-site-tools' ), __( 'Finds texts such as IMG_2041 or team-photo.jpg.', 'liteforge-site-tools' ), 'nice', 'nice', array( Image_Checks::class, 'alt_filename' ) ),
			'large_images'      => $check(
				__( 'No very large images', 'liteforge-site-tools' ),
				__( 'Looks at the size of each image file on the page.', 'liteforge-site-tools' ),
				'nice',
				'nice',
				array( Image_Checks::class, 'large' ),
				array(
					'size'  => $number( __( 'Largest file in KB', 'liteforge-site-tools' ), 500, 10, 20000 ),
					'width' => $number( __( 'Largest width in pixels', 'liteforge-site-tools' ), 2560, 100, 10000 ),
				)
			),
			'featured_image'    => $check( __( 'Has a featured image', 'liteforge-site-tools' ), __( 'Shown in lists and when the page is shared.', 'liteforge-site-tools' ), 'nice', 'off', array( Image_Checks::class, 'featured' ) ),
			'blocks'            => $check( __( 'No broken or empty blocks', 'liteforge-site-tools' ), __( 'Finds blocks without content, blocks of removed plugins and blocks the editor cannot read.', 'liteforge-site-tools' ), 'must', 'must', array( Block_Checks::class, 'working' ) ),
			'contrast'          => $check( __( 'Readable colours', 'liteforge-site-tools' ), __( 'Compares text and background colours chosen in blocks (WCAG AA). Colours on images, on gradients and from custom styles cannot be calculated and are left out.', 'liteforge-site-tools' ), 'nice', 'nice', array( Block_Checks::class, 'contrast' ) ),
			'broken_links'      => $check( __( 'Links on this site work', 'liteforge-site-tools' ), __( 'Looks up links to your own pages, files and places on a page. Links to other sites are not tested.', 'liteforge-site-tools' ), 'must', 'must', array( Link_Checks::class, 'broken' ) ),
			'unpublished_links' => $check( __( 'No links to unpublished pages', 'liteforge-site-tools' ), __( 'Finds links to drafts, scheduled, private and deleted pages.', 'liteforge-site-tools' ), 'must', 'must', array( Link_Checks::class, 'unpublished' ) ),
			'internal_link'     => $check( __( 'Links to other pages of this site', 'liteforge-site-tools' ), __( 'Helps visitors to read on.', 'liteforge-site-tools' ), 'nice', 'off', array( Link_Checks::class, 'internal' ), array( 'min' => $number( __( 'Fewest links', 'liteforge-site-tools' ), 1, 1, 50 ) ) ),
			'external_links'    => $check( __( 'Links to other sites open safely', 'liteforge-site-tools' ), __( 'A page that opens in a new tab must not get access to yours (rel="noopener").', 'liteforge-site-tools' ), 'nice', 'nice', array( Link_Checks::class, 'external' ) ),
			'link_text'         => $check(
				__( 'Links say where they lead', 'liteforge-site-tools' ),
				__( 'Finds links without text and links whose whole text is one of these phrases.', 'liteforge-site-tools' ),
				'nice',
				'nice',
				array( Link_Checks::class, 'text' ),
				/* translators: comma-separated list of link texts that say nothing about the target. */
				array( 'phrases' => $list( __( 'Phrases that say nothing', 'liteforge-site-tools' ), __( 'click here,click,here,read more,more,learn more,find out more,more info,details,link,this link,this page,this,continue,continue reading,go', 'liteforge-site-tools' ) ) )
			),
			'forms'             => $check( __( 'Forms are available', 'liteforge-site-tools' ), __( 'Saved forms on the page exist and are published. Covers the forms of this theme and Kadence forms.', 'liteforge-site-tools' ), 'must', 'must', array( Block_Checks::class, 'forms' ) ),
			'excerpt'           => $check( __( 'Has an excerpt', 'liteforge-site-tools' ), __( 'A handwritten summary for lists of posts.', 'liteforge-site-tools' ), 'nice', 'off', array( Text_Checks::class, 'excerpt' ) ),
			'category'          => $check( __( 'Has a category', 'liteforge-site-tools' ), __( 'A category other than the default one.', 'liteforge-site-tools' ), 'nice', 'off', array( Search_Checks::class, 'category' ) ),
			'tags'              => $check( __( 'Has tags', 'liteforge-site-tools' ), '', 'off', 'off', array( Search_Checks::class, 'tags' ), array( 'min' => $number( __( 'Fewest tags', 'liteforge-site-tools' ), 1, 1, 20 ) ) ),
			'seo_title'         => $check( __( 'Search result title', 'liteforge-site-tools' ), __( 'Length of the title in search results, including the site name when the template adds it.', 'liteforge-site-tools' ), 'nice', 'nice', array( Search_Checks::class, 'seo_title' ), $limits( 10, 65 ) ),
			'seo_description'   => $check(
				__( 'Search result description', 'liteforge-site-tools' ),
				__( 'Length of the description in search results.', 'liteforge-site-tools' ),
				'nice',
				'nice',
				array( Search_Checks::class, 'seo_description' ),
				$limits( 50, 160 ) + array(
					'written' => array(
						'type'    => 'boolean',
						'title'   => __( 'Must be written by hand, here or as excerpt', 'liteforge-site-tools' ),
						'default' => true,
					),
				)
			),
			'social_image'      => $check( __( 'Has an image for sharing', 'liteforge-site-tools' ), __( 'A social image, a featured image or the default share image of the site.', 'liteforge-site-tools' ), 'nice', 'nice', array( Search_Checks::class, 'social_image' ) ),
		);
		/**
		 * Filters the checks that can run before content is published. Add one entry per check.
		 *
		 * Example:
		 *
		 *     add_filter( 'lfst_checks', function ( array $checks ): array {
		 *         $checks['phone'] = array(
		 *             'title'    => __( 'Has a phone number', 'my-text-domain' ),
		 *             'help'     => __( 'Shown on the settings screen.', 'my-text-domain' ),
		 *             'levels'   => array( 'page' => 'nice' ),
		 *             'options'  => array(),
		 *             'callback' => static fn( Content $content, array $options ) =>
		 *                 str_contains( $content->text(), '+' ) ? Result::pass() : Result::fail( 'Add a phone number.' ),
		 *         );
		 *         return $checks;
		 *     } );
		 *
		 * The callback runs on the server for every way of publishing and for live results in the editor, so it must be
		 * quick, must not change anything and must not send requests. If it throws, the check is left out and
		 * publishing goes on.
		 *
		 * @param array<string, array> $checks Keyed by a unique lowercase identifier. title: name. help: what is
		 *                                     looked at. levels: starting level (off, nice or must) by post type; types
		 *                                     that are not named start as off. options: JSON schema properties of type
		 *                                     integer, boolean, string or list of strings, each with title and
		 *                                     default. callback: receives a Content object and the option values, and
		 *                                     returns Result::pass(), Result::fail() or Result::skip().
		 */
		$filtered = apply_filters( 'lfst_checks', $checks );
		$clean    = array();
		foreach ( is_array( $filtered ) ? $filtered : $checks as $id => $entry ) {
			if ( is_array( $entry ) && is_callable( $entry['callback'] ?? null ) && preg_match( '/^[a-z0-9_-]{1,60}$/', (string) $id ) ) {
				$clean[ (string) $id ] = array(
					'title'    => (string) ( $entry['title'] ?? $id ),
					'help'     => (string) ( $entry['help'] ?? '' ),
					'levels'   => array_intersect( array_filter( (array) ( $entry['levels'] ?? array() ), 'is_string' ), self::LEVELS ),
					'options'  => array_filter( (array) ( $entry['options'] ?? array() ), 'is_array' ),
					'callback' => $entry['callback'],
				);
			}
		}
		return $clean;
	}

	/**
	 * Post types that can be checked.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array_values( array_diff( array_filter( get_post_types( array( 'show_ui' => true ) ), 'is_post_type_viewable' ), array( 'attachment' ) ) );
	}

	/**
	 * The owner's list, completed with new checks and default values.
	 *
	 * @param array|null $saved Saved list. Defaults to the stored one.
	 * @return array<int, array{id: string, kind: string, label: string, text: string, levels: array<string, string>, options: array}>
	 */
	public static function items( ?array $saved = null ): array {
		$checks = self::all();
		$items  = array();
		foreach ( $saved ?? Checklist::settings()['checks'] as $item ) {
			$id    = (string) ( $item['id'] ?? '' );
			$check = $checks[ $id ] ?? null;
			$kind  = (string) ( $item['kind'] ?? 'check' );
			if ( '' === $id || isset( $items[ $id ] ) ) {
				continue;
			}
			$items[ $id ] = array(
				'id'      => $id,
				'kind'    => $kind,
				'label'   => (string) ( $item['label'] ?? '' ),
				'text'    => (string) ( $item['text'] ?? '' ),
				'levels'  => (array) ( $item['levels'] ?? array() ) + ( $check['levels'] ?? array() ),
				'options' => $check ? self::options( $check, (array) ( $item['options'] ?? array() ) ) : (array) ( $item['options'] ?? array() ),
			);
		}
		foreach ( $checks as $id => $check ) {
			$items[ $id ] ??= array(
				'id'      => (string) $id,
				'kind'    => 'check',
				'label'   => '',
				'text'    => '',
				'levels'  => $check['levels'],
				'options' => self::options( $check, array() ),
			);
		}
		return array_values( $items );
	}

	/**
	 * Option values of a check. A value that does not fit is replaced by the default.
	 *
	 * @param array $check Definition.
	 * @param array $saved Saved values.
	 * @return array<string, mixed>
	 */
	private static function options( array $check, array $saved ): array {
		$values = array();
		foreach ( $check['options'] as $name => $schema ) {
			$values[ $name ] = $schema['default'] ?? null;
			if ( isset( $saved[ $name ] ) && true === rest_validate_value_from_schema( $saved[ $name ], $schema, (string) $name ) ) {
				$values[ $name ] = rest_sanitize_value_from_schema( $saved[ $name ], $schema, (string) $name );
			}
		}
		return $values;
	}

	/**
	 * Items that are on for a content type, in the owner's order.
	 *
	 * @param string $type Post type.
	 * @return array<int, array{id: string, kind: string, title: string, level: string, options: array, text: string, callback: callable}>
	 */
	public static function active( string $type ): array {
		$saved  = Checklist::settings()['checks'];
		$active = array();
		if ( in_array( $type, self::types(), true ) ) {
			$checks = self::all();
			foreach ( self::items( $saved ) as $item ) {
				$level = $item['levels'][ $type ] ?? 'off';
				$check = $checks[ $item['id'] ] ?? null;
				if ( 'off' === $level || ( 'check' === $item['kind'] && ! $check ) ) {
					// A check of a feature that is off now keeps its place in the list, but cannot run.
					continue;
				}
				$active[] = array(
					'id'       => $item['id'],
					'kind'     => $item['kind'],
					'title'    => $check ? $check['title'] : $item['label'],
					'level'    => $level,
					'options'  => $item['options'],
					'text'     => $item['text'],
					'callback' => $check ? $check['callback'] : array( Text_Checks::class, 'tick' === $item['kind'] ? 'tick' : 'rule' ),
				);
			}
		}
		return $active;
	}

	/**
	 * Cleans the list before it is saved.
	 *
	 * @param array[] $items Submitted items.
	 * @return array[]|\WP_Error
	 */
	public static function sanitize( array $items ) {
		$fail   = static fn( string $message ): \WP_Error => new \WP_Error( 'lfst_checklist_item', $message, array( 'status' => 400 ) );
		$checks = self::all();
		$clean  = array();
		if ( count( $items ) > self::MAX_ITEMS ) {
			/* translators: %d: number. */
			return $fail( sprintf( __( 'The list can have at most %d checks.', 'liteforge-site-tools' ), self::MAX_ITEMS ) );
		}
		foreach ( $items as $item ) {
			$id    = (string) ( $item['id'] ?? '' );
			$kind  = (string) ( $item['kind'] ?? 'check' );
			$check = $checks[ $id ] ?? null;
			if ( 'check' !== $kind && ( $check || ! str_starts_with( $id, 'own-' ) || isset( $clean[ $id ] ) ) ) {
				$id = 'own-' . strtolower( wp_generate_password( 10, false ) );
			}
			if ( '' === $id || isset( $clean[ $id ] ) ) {
				continue;
			}
			$entry = array(
				'id'     => $id,
				'kind'   => $kind,
				'levels' => array_intersect( (array) ( $item['levels'] ?? array() ), self::LEVELS ),
			);
			if ( 'check' === $kind ) {
				$entry['options'] = (array) ( $item['options'] ?? array() );
				foreach ( $check['options'] ?? array() as $name => $schema ) {
					$value = $entry['options'][ $name ] ?? $schema['default'] ?? null;
					$value = is_array( $value ) ? array_values( array_filter( array_map( static fn( $line ) => is_string( $line ) ? sanitize_text_field( $line ) : '', $value ) ) ) : $value;
					$valid = rest_validate_value_from_schema( $value, $schema, (string) ( $schema['title'] ?? $name ) );
					if ( is_wp_error( $valid ) ) {
						return $fail( $check['title'] . ': ' . $valid->get_error_message() );
					}
					$entry['options'][ $name ] = rest_sanitize_value_from_schema( $value, $schema, (string) $name );
				}
				if ( isset( $check['options']['min'], $check['options']['max'] ) && $entry['options']['min'] > $entry['options']['max'] ) {
					/* translators: %s: name of a check. */
					return $fail( sprintf( __( '%s: the smallest number is larger than the largest one.', 'liteforge-site-tools' ), $check['title'] ) );
				}
			} else {
				$entry['label'] = Result::brief( sanitize_text_field( (string) ( $item['label'] ?? '' ) ), 200 );
				$entry['text']  = 'tick' === $kind ? '' : Result::brief( Markup::tidy( wp_strip_all_tags( (string) ( $item['text'] ?? '' ) ) ), 200 );
				if ( '' === $entry['label'] ) {
					return $fail( __( 'Give your own check a name.', 'liteforge-site-tools' ) );
				}
				if ( 'tick' !== $kind && '' === $entry['text'] ) {
					/* translators: %s: name of a check. */
					return $fail( sprintf( __( '%s: enter the text to look for.', 'liteforge-site-tools' ), $entry['label'] ) );
				}
			}
			$clean[ $id ] = $entry;
		}
		return array_values( $clean );
	}
}
