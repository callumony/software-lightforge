<?php
/**
 * Default alternative text.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

/**
 * Gives new images a starting alt text, remembers which texts were generated, and lists images that need attention.
 */
final class Alt_Text {

	/** Meta key WordPress uses for alternative text. */
	private const ALT = '_wp_attachment_image_alt';

	/** Attachment meta: the generated text, for as long as nobody has changed it. */
	public const GENERATED = '_lfst_media_alt_generated';

	/** Attachment meta: the image is decoration and has no text on purpose. */
	public const DECORATIVE = '_lfst_media_decorative';

	/** Variables of the template. */
	public const VARIABLES = array( 'title', 'filename', 'page', 'sitename' );

	/**
	 * Whether this class is writing alt text itself.
	 *
	 * @var bool
	 */
	private static bool $writing = false;

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_attachment', array( self::class, 'set_default' ) );
		add_action( 'added_post_meta', array( self::class, 'text_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( self::class, 'text_changed' ), 10, 4 );
	}

	/**
	 * Gives a new image its default alt text.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public static function set_default( $id ): void {
		$settings = Optimizer::settings();
		if ( ! $settings['alt_auto'] || ! str_starts_with( (string) get_post_mime_type( $id ), 'image/' ) || metadata_exists( 'post', $id, self::ALT ) ) {
			return;
		}
		$text = self::build( (int) $id, $settings['alt_template'] );
		if ( '' === $text ) {
			return;
		}
		self::$writing = true;
		update_post_meta( $id, self::ALT, wp_slash( $text ) );
		update_post_meta( $id, self::GENERATED, wp_slash( $text ) );
		self::$writing = false;
	}

	/**
	 * Fills in the template.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $template Template.
	 * @return string
	 */
	public static function build( int $id, string $template ): string {
		$post     = get_post( $id );
		$file     = pathinfo( (string) get_attached_file( $id, true ), PATHINFO_FILENAME );
		$filename = self::clean_name( $file );
		// WordPress uses the file name as title when there is no better one.
		$title  = trim( $post->post_title );
		$slug   = sanitize_file_name( $title );
		$title  = '' !== $slug && preg_match( '/^' . preg_quote( $slug, '/' ) . '(-\d+)?$/i', $file ) ? self::clean_name( $title ) : $title;
		$values = array(
			'%title%'    => '' !== $title ? $title : $filename,
			'%filename%' => $filename,
			'%page%'     => $post->post_parent ? get_the_title( $post->post_parent ) : '',
			'%sitename%' => get_bloginfo( 'name', 'raw' ),
		);
		$text = html_entity_decode( wp_strip_all_tags( strtr( $template, $values ) ), ENT_QUOTES, 'UTF-8' );
		$text = sanitize_text_field( $text );
		// An empty variable leaves two separators next to each other.
		$text = (string) preg_replace( '/(\s+[\-–—|:,])(?:\s+[\-–—|:,])+(?=\s)/u', '$1', $text );
		return trim( (string) preg_replace( '/^[\s\-–—|:,]+|[\s\-–—|:,]+$/u', '', $text ) );
	}

	/**
	 * Turns a file name into words.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function clean_name( string $name ): string {
		$name = (string) preg_replace( '/\.(jpe?g|jfif|png|gif|webp|avif|heic|heif|svg|bmp|tiff?|ico)$/i', '', $name );
		$name = (string) preg_replace( '/(-(scaled|rotated|edited)|-e\d{13}|[-_]?\d{2,5}x\d{2,5}|@\dx)+$/i', '', $name );
		$name = (string) preg_replace( '/(\s*\(\d+\)|[\s_-]+(copy|kopie)(\s*\d+)?)$/i', '', $name );
		$name = trim( (string) preg_replace( '/[\s_\-+.]+/u', ' ', $name ) );
		return '' === $name ? '' : mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 );
	}

	/**
	 * Stops treating a text as generated once somebody or something else writes it.
	 *
	 * @param int    $meta_id Row ID.
	 * @param int    $id      Attachment ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   New value.
	 * @return void
	 */
	public static function text_changed( $meta_id, $id, $key, $value ): void {
		if ( self::ALT !== $key || self::$writing ) {
			return;
		}
		if ( metadata_exists( 'post', $id, self::GENERATED ) ) {
			delete_post_meta( $id, self::GENERATED );
			// Importers add a second row instead of replacing the first, and WordPress would show the first.
			if ( 'added_post_meta' === current_action() ) {
				foreach ( get_post_meta( $id, self::ALT ) as $existing ) {
					if ( $existing !== $value ) {
						delete_post_meta( $id, self::ALT, wp_slash( $existing ) );
					}
				}
			}
		}
		if ( '' !== trim( (string) $value ) ) {
			delete_post_meta( $id, self::DECORATIVE );
		}
	}

	/**
	 * Saves a person's decision about an image.
	 *
	 * @param int    $id         Attachment ID.
	 * @param string $text       Alt text. Ignored for decorative images.
	 * @param bool   $decorative Whether the image is decoration.
	 * @return void
	 */
	public static function save( int $id, string $text, bool $decorative ): void {
		$text          = $decorative ? '' : sanitize_text_field( $text );
		self::$writing = true;
		update_post_meta( $id, self::ALT, wp_slash( $text ) );
		self::$writing = false;
		delete_post_meta( $id, self::GENERATED );
		if ( $decorative ) {
			update_post_meta( $id, self::DECORATIVE, 1 );
		} else {
			delete_post_meta( $id, self::DECORATIVE );
		}
	}

	/**
	 * Describes one image for the alt text screen.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	public static function describe( int $id ): array {
		$text       = (string) get_post_meta( $id, self::ALT, true );
		$decorative = (bool) get_post_meta( $id, self::DECORATIVE, true );
		$state      = metadata_exists( 'post', $id, self::GENERATED ) ? 'generated' : ( '' === trim( $text ) ? 'missing' : 'written' );
		$image      = wp_get_attachment_image_src( $id, 'medium' );
		return array(
			'id'         => $id,
			'title'      => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'file'       => wp_basename( (string) get_attached_file( $id, true ) ),
			'image'      => $image ? $image[0] : (string) wp_get_attachment_url( $id ),
			'alt'        => $text,
			'decorative' => $decorative,
			'state'      => $decorative ? 'decorative' : $state,
		);
	}

	/**
	 * Query condition for a group of images.
	 *
	 * @param string $group One of generated, missing, decorative, all.
	 * @return array<mixed>
	 */
	private static function condition( string $group ): array {
		switch ( $group ) {
			case 'generated':
				return array( array( 'key' => self::GENERATED ) );
			case 'decorative':
				return array( array( 'key' => self::DECORATIVE ) );
			case 'missing':
				return array(
					array(
						'key'     => self::DECORATIVE,
						'compare' => 'NOT EXISTS',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => self::ALT,
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'   => self::ALT,
							'value' => '',
						),
					),
				);
		}
		return array();
	}

	/**
	 * Lists images the current user may edit.
	 *
	 * @param string $group  One of generated, missing, decorative, all.
	 * @param string $search Search words.
	 * @param int    $page   Page number.
	 * @param int    $number Images per page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public static function find( string $group, string $search, int $page, int $number = 20 ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $number,
				'paged'          => $page,
				's'              => $search,
				'author'         => current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id(),
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'meta_query'     => self::condition( $group ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return array(
			'items' => array_map( static fn( $post ) => self::describe( $post->ID ), $query->posts ),
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
		);
	}
}
