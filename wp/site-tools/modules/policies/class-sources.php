<?php
/**
 * Published content that can hold forms and embeds.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Finds published posts and templates with something worth reading, and walks through their blocks.
 */
final class Sources {

	public const LIMIT = 1000;

	/**
	 * Whether more content matched than was read.
	 *
	 * @var bool
	 */
	private bool $cut = false;

	/**
	 * Tells whether more content matched than was read.
	 *
	 * @return bool
	 */
	public function is_cut(): bool {
		return $this->cut;
	}

	/**
	 * Post types whose published entries people can see, and synced patterns.
	 *
	 * @return string[]
	 */
	private static function types(): array {
		$types = array_filter( get_post_types(), 'is_post_type_viewable' );
		return array_values( array_diff( array_merge( $types, array( 'wp_block' ) ), array( 'attachment' ) ) );
	}

	/**
	 * Published content that matches patterns.
	 *
	 * @param array<int, string[]> $patterns Lists of regular expressions that both MySQL and MariaDB understand. All of
	 *                                       at least one list must match; put the quickest one of a list first.
	 * @param string[]             $types    Post types, or an empty list for all that people can see.
	 * @return \Generator<int, \WP_Post>
	 */
	public function posts( array $patterns, array $types = array() ): \Generator {
		global $wpdb;
		$types = $types ? $types : self::types();
		$slots = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$tests = implode( ' OR ', array_map( static fn( array $all ): string => '( ' . implode( ' AND ', array_fill( 0, count( $all ), 'post_content REGEXP %s' ) ) . ' )', $patterns ) );
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$slots}) AND ( {$tests} ) ORDER BY ID LIMIT %d", array( ...$types, ...array_merge( ...$patterns ), self::LIMIT + 1 ) ) );
		if ( count( $ids ) > self::LIMIT ) {
			$this->cut = true;
			array_pop( $ids );
		}
		foreach ( $ids as $i => $id ) {
			if ( 0 === $i % 50 ) {
				_prime_post_caches( array_slice( $ids, $i, 50 ), false, false );
			}
			$post = get_post( (int) $id );
			if ( $post ) {
				yield $post;
			}
		}
	}

	/**
	 * Templates and template parts of the active theme, with the owner's changes.
	 *
	 * @return array<int, \WP_Block_Template>
	 */
	public static function templates(): array {
		static $templates = null;
		$templates        = $templates ?? array_merge( get_block_templates(), get_block_templates( array(), 'wp_template_part' ) );
		return $templates;
	}

	/**
	 * Goes through blocks at any depth. Registered patterns are followed. Synced patterns and template parts are not,
	 * because they are read as content of their own.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param int                              $depth  Number of patterns followed so far.
	 * @return \Generator<int, array<string, mixed>>
	 */
	public static function walk( array $blocks, int $depth = 0 ): \Generator {
		foreach ( $blocks as $block ) {
			yield $block;
			yield from self::walk( $block['innerBlocks'], $depth );
			if ( 'core/pattern' === $block['blockName'] && $depth < 5 ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $block['attrs']['slug'] ?? '' ) );
				yield from self::walk( parse_blocks( (string) ( $pattern['content'] ?? '' ) ), $depth + 1 );
			}
		}
	}

	/**
	 * Says where something was found: in a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{label: string, url: string}
	 */
	public static function post_place( \WP_Post $post ): array {
		$type  = get_post_type_object( $post->post_type );
		$title = trim( html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' ) );
		return array(
			/* translators: 1: kind of content, such as Page, 2: title. */
			'label' => sprintf( __( '%1$s: %2$s', 'liteforge-site-tools' ), $type ? $type->labels->singular_name : $post->post_type, '' === $title ? __( '(no title)', 'liteforge-site-tools' ) : $title ),
			'url'   => (string) get_edit_post_link( $post, 'raw' ),
		);
	}

	/**
	 * Says where something was found: in a template or template part.
	 *
	 * @param \WP_Block_Template $template Template.
	 * @return array{label: string, url: string}
	 */
	public static function template_place( \WP_Block_Template $template ): array {
		$title = '' === (string) $template->title ? $template->slug : (string) $template->title;
		return array(
			'label' => 'wp_template_part' === $template->type
				/* translators: %s: name of a template part. */
				? sprintf( __( 'Template part: %s', 'liteforge-site-tools' ), $title )
				/* translators: %s: name of a template. */
				: sprintf( __( 'Template: %s', 'liteforge-site-tools' ), $title ),
			'url'   => current_user_can( 'edit_theme_options' ) ? add_query_arg(
				array(
					'postType' => $template->type,
					'postId'   => rawurlencode( $template->id ),
					'canvas'   => 'edit',
				),
				admin_url( 'site-editor.php' )
			) : '',
		);
	}

	/**
	 * Says where something was found: on an admin screen.
	 *
	 * @param string $label Name of the screen.
	 * @param string $path  Address below wp-admin.
	 * @return array{label: string, url: string}
	 */
	public static function screen_place( string $label, string $path ): array {
		return array(
			'label' => $label,
			'url'   => admin_url( $path ),
		);
	}

	/**
	 * Says where something was found: on the screen of a feature.
	 *
	 * @param \Liteforge\SiteTools\Module $module Feature.
	 * @return array{label: string, url: string}
	 */
	public static function module_place( \Liteforge\SiteTools\Module $module ): array {
		return self::screen_place( $module->title(), 'admin.php?page=liteforge-site-tools&tab=' . $module->id() );
	}
}
