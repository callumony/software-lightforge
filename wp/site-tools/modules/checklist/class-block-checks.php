<?php
/**
 * Checks of blocks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Broken and empty blocks, colours and embedded forms. Each method is the callback of one check.
 */
final class Block_Checks {

	/** Blocks that are pointless without text. */
	private const TEXT_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/button', 'core/verse', 'core/preformatted', 'core/code', 'core/pullquote', 'core/html', 'core/shortcode', 'kadence/advancedheading' );

	/** Blocks that need a file or address, with the tag that shows it. */
	private const MEDIA_BLOCKS = array(
		'core/image' => 'img',
		'core/video' => 'video',
		'core/audio' => 'audio',
		'core/file'  => 'a',
		'core/embed' => 'div',
	);

	/**
	 * Every block works and has content.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function working( Content $content ): array {
		$registry = \WP_Block_Type_Registry::get_instance();
		$families = array();
		foreach ( array_keys( $registry->get_all_registered() ) as $name ) {
			$families[ (string) strtok( $name, '/' ) ] = true;
		}
		$broken = $content->broken_blocks();
		$issues = array();
		$listed = array();
		$names  = array();
		foreach ( $content->markup()->blocks as $block ) {
			$position = implode( '.', $block['block'] );
			$label    = self::label( $block['name'] );
			$listed[] = $position;
			if ( ! $block['synced'] ) {
				$names[ $position ] = $label;
			}
			// Without the editor, only a block whose whole family is gone is surely missing. Some are known to the editor alone.
			$is_missing = 'core/missing' === $block['name'] || ( ( null === $broken || $block['synced'] ) && ! $registry->is_registered( $block['name'] ) && ! isset( $families[ strtok( $block['name'], '/' ) ] ) );
			if ( $is_missing ) {
				/* translators: %s: name of a block. */
				$issues[] = Result::issue( sprintf( __( '%s: the plugin or theme that made this block is not active', 'liteforge-site-tools' ), $label ), $block['block'] );
			} elseif ( 'core/block' === $block['name'] && 'publish' !== get_post_status( absint( $block['attrs']['ref'] ?? 0 ) ) ) {
				$issues[] = Result::issue( __( 'A synced pattern that no longer exists', 'liteforge-site-tools' ), $block['block'] );
			} elseif ( self::is_empty( $block ) ) {
				/* translators: %s: name of a block. */
				$issues[] = Result::issue( sprintf( __( '%s is empty', 'liteforge-site-tools' ), $label ), $block['block'] );
			}
		}
		$known = array_map( static fn( array $issue ): string => implode( '.', (array) $issue['block'] ), $issues );
		foreach ( $broken ?? array() as $path ) {
			$position = implode( '.', $path );
			if ( in_array( $position, $listed, true ) && ! in_array( $position, $known, true ) ) {
				/* translators: %s: name of a block. */
				$issues[] = Result::issue( sprintf( __( '%s has content the editor cannot read', 'liteforge-site-tools' ), $names[ $position ] ?? __( 'Block', 'liteforge-site-tools' ) ), $path );
			}
		}
		if ( $issues ) {
			return Result::fail( __( 'A block is empty or does not work. Remove it, fill it in, or use “Attempt recovery” in the block.', 'liteforge-site-tools' ), $issues );
		}
		return Result::pass( null === $broken ? __( 'Blocks with damaged content are found only when the page is opened in the editor.', 'liteforge-site-tools' ) : '' );
	}

	/**
	 * Name of a block for people.
	 *
	 * @param string $name Block name.
	 * @return string
	 */
	private static function label( string $name ): string {
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		$title = $type ? (string) $type->title : '';
		return '' !== $title ? $title : $name;
	}

	/**
	 * Whether a block shows nothing because nothing was entered.
	 *
	 * @param array $block Entry of Markup::$blocks.
	 * @return bool
	 */
	private static function is_empty( array $block ): bool {
		// Bound blocks get their content from elsewhere.
		if ( $block['children'] || ! empty( $block['attrs']['metadata']['bindings'] ) ) {
			return false;
		}
		$name = $block['name'];
		$html = $block['html'];
		if ( 'core/gallery' === $name || 'core/quote' === $name || 'core/list' === $name || 'core/buttons' === $name ) {
			return '' === Markup::tidy( wp_strip_all_tags( $html ) ) && ! str_contains( $html, '<img' );
		}
		if ( isset( self::MEDIA_BLOCKS[ $name ] ) ) {
			$tags = new \WP_HTML_Tag_Processor( $html );
			if ( 'core/embed' === $name ) {
				return empty( $block['attrs']['url'] );
			}
			if ( ! $tags->next_tag( self::MEDIA_BLOCKS[ $name ] ) ) {
				return true;
			}
			return '' === trim( (string) $tags->get_attribute( 'core/file' === $name ? 'href' : 'src' ) );
		}
		if ( ! in_array( $name, self::TEXT_BLOCKS, true ) || ! empty( $block['attrs']['content'] ) || ! empty( $block['attrs']['dynamicContent'] ) ) {
			return false;
		}
		if ( 'core/html' === $name || 'core/shortcode' === $name ) {
			return '' === trim( $html );
		}
		return '' === Markup::tidy( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) && ! preg_match( '/<(?:img|svg|video|iframe|input)\b/i', $html );
	}

	/**
	 * Text stands out from its background.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function contrast( Content $content ): array {
		$found  = ( new Colors() )->measure( parse_blocks( $content->html() ) );
		$issues = array();
		foreach ( $found['problems'] as $problem ) {
			$issues[] = Result::issue(
				sprintf(
					/* translators: 1: text, 2: contrast, 3: needed contrast. */
					__( '“%1$s”: contrast %2$s to 1, needs %3$s to 1', 'liteforge-site-tools' ),
					Result::brief( $problem['text'], 40 ),
					number_format_i18n( $problem['ratio'], 2 ),
					number_format_i18n( $problem['needed'], 1 )
				),
				$problem['block']
			);
		}
		if ( $issues ) {
			return Result::fail( __( 'Some text is hard to read against its background. Select the block and choose a darker or lighter colour.', 'liteforge-site-tools' ), $issues );
		}
		$measured = (int) $found['measured'];
		return $measured
			/* translators: %d: number of blocks. */
			? Result::pass( sprintf( _n( '%d block with its own colours was measured.', '%d blocks with their own colours were measured.', $measured, 'liteforge-site-tools' ), $measured ) )
			: Result::pass( __( 'No block on this page sets colours that can be measured. Text on images and gradients has to be judged by eye.', 'liteforge-site-tools' ) );
	}

	/**
	 * Embedded forms exist and can be shown.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function forms( Content $content ): array {
		$issues = array();
		$count  = 0;
		$own    = Content::feature( 'forms' );
		$test   = static function ( ?\WP_Post $form, string $type, array $path ) use ( &$issues, &$count ): void {
			++$count;
			if ( ! $form || $type !== $form->post_type ) {
				$issues[] = Result::issue( __( 'The form no longer exists', 'liteforge-site-tools' ), $path );
			} elseif ( 'publish' !== $form->post_status ) {
				$issues[] = Result::issue( __( 'The form is not published', 'liteforge-site-tools' ), $path );
			}
		};
		foreach ( $content->markup()->blocks as $block ) {
			$is_own    = 'liteforge/form-embed' === $block['name'];
			$shortcode = preg_match_all( '/(?<!\[)\[liteforge_form\b([^\]]*)\]/', $block['html'], $codes ) ? $codes[1] : array();
			if ( ( $is_own || $shortcode || 'liteforge/form' === $block['name'] ) && ! $own ) {
				++$count;
				$issues[] = Result::issue( __( 'The Forms feature is turned off, so this form is not shown', 'liteforge-site-tools' ), $block['block'] );
				continue;
			}
			if ( $is_own ) {
				$ref = absint( $block['attrs']['ref'] ?? 0 );
				if ( $ref ) {
					$test( get_post( $ref ), 'lfst_form', $block['block'] );
				} else {
					++$count;
					$issues[] = Result::issue( __( 'No form is chosen in the Saved form block', 'liteforge-site-tools' ), $block['block'] );
				}
			}
			foreach ( $shortcode as $attributes ) {
				$slug = (string) ( ( (array) shortcode_parse_atts( $attributes ) )['id'] ?? '' );
				$form = is_numeric( $slug ) ? get_post( (int) $slug ) : ( '' === $slug ? null : get_page_by_path( $slug, OBJECT, 'lfst_form' ) );
				$test( $form instanceof \WP_Post ? $form : null, 'lfst_form', $block['block'] );
			}
			if ( 'kadence/advanced-form' === $block['name'] ) {
				$test( get_post( absint( $block['attrs']['id'] ?? 0 ) ? absint( $block['attrs']['id'] ) : -1 ), 'kadence_form', $block['block'] );
			}
		}
		return $issues || $count
			? Result::from( $issues, __( 'A form on this page is not shown to visitors. Select the block and choose another form, or publish the form.', 'liteforge-site-tools' ) )
			: Result::pass( __( 'There are no saved forms on the page.', 'liteforge-site-tools' ) );
	}
}
