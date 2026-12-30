<?php
/**
 * Sections of a policy, and how a new draft is combined with edited text.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Splits policy text at its main headings. Text that the owner has changed always wins over a new draft.
 */
final class Sections {

	/**
	 * Review note at the start of every draft.
	 */
	public const NOTE = 'note';

	/**
	 * Splits content into sections.
	 *
	 * @param string $content Block markup.
	 * @return array<int, array{id: string, title: string, content: string}> The id is empty for sections the owner added.
	 */
	public static function split( string $content ): array {
		$sections = array();
		$seen     = array();
		foreach ( parse_blocks( $content ) as $block ) {
			if ( null === $block['blockName'] && '' === trim( $block['innerHTML'] ) ) {
				continue;
			}
			$id    = $block['attrs']['metadata']['lfstPolicy'] ?? '';
			$id    = is_string( $id ) && ! isset( $seen[ $id ] ) ? $id : '';
			$start = 'core/heading' === $block['blockName'] && ( '' !== $id || 2 === ( $block['attrs']['level'] ?? 2 ) );
			if ( $start || ! $sections ) {
				$sections[] = array(
					'id'      => $start ? $id : '',
					'title'   => $start ? trim( html_entity_decode( wp_strip_all_tags( $block['innerHTML'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '',
					'content' => '',
				);
				if ( $start && '' !== $id ) {
					$seen[ $id ] = true;
				}
			}
			$sections[ count( $sections ) - 1 ]['content'] .= serialize_block( $block ) . "\n\n";
		}
		return $sections;
	}

	/**
	 * Joins sections.
	 *
	 * @param array<int, array{id: string, title: string, content: string}> $sections Sections.
	 * @return string
	 */
	private static function join( array $sections ): string {
		return trim( implode( '', array_column( $sections, 'content' ) ) );
	}

	/**
	 * Evens out spellings that mean the same. The editor and this feature escape some characters differently.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function normalize( string $content ): string {
		$content = str_replace( array( '&gt;', '&quot;', '&#039;', '&#39;', '&#91;', '&#091;', '&nbsp;', "\u{a0}", '<br/>', '<br />' ), array( '>', '"', "'", "'", '[', '[', ' ', ' ', '<br>', '<br>' ), $content );
		$content = (string) preg_replace( '/\s+/u', ' ', $content );
		return trim( (string) preg_replace( '/ ?(<!-- .*? -->) ?/', '$1', $content ) );
	}

	/**
	 * Fingerprint of the text without the review note, which is meant to be deleted before publishing.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function fingerprint( string $content ): string {
		return md5( self::normalize( self::join( array_filter( self::split( $content ), static fn( array $one ): bool => self::NOTE !== $one['id'] ) ) ) );
	}

	/**
	 * Whether the review note is still there.
	 *
	 * @param string $content Block markup.
	 * @return bool
	 */
	public static function has_note( string $content ): bool {
		return in_array( self::NOTE, array_column( self::split( $content ), 'id' ), true );
	}

	/**
	 * Sections by identifier.
	 *
	 * @param array<int, array{id: string, title: string, content: string}> $sections Sections.
	 * @return array<string, array{id: string, title: string, content: string}>
	 */
	private static function by_id( array $sections ): array {
		return array_column( array_filter( $sections, static fn( array $one ): bool => '' !== $one['id'] ), null, 'id' );
	}

	/**
	 * Names of the sections a person has changed, added or removed.
	 *
	 * @param string $base Draft the page was made from.
	 * @param string $page Text of the page.
	 * @return string[]
	 */
	public static function edited( string $base, string $page ): array {
		$drafted = self::by_id( self::split( $base ) );
		$current = self::split( $page );
		$titles  = array();
		foreach ( $current as $section ) {
			if ( self::NOTE !== $section['id'] && ( ! isset( $drafted[ $section['id'] ] ) || self::normalize( $drafted[ $section['id'] ]['content'] ) !== self::normalize( $section['content'] ) ) ) {
				$titles[] = '' === $section['title'] ? __( 'Text before the first heading', 'liteforge-site-tools' ) : $section['title'];
			}
		}
		foreach ( array_diff_key( $drafted, self::by_id( $current ), array( self::NOTE => 1 ) ) as $section ) {
			/* translators: %s: heading. */
			$titles[] = sprintf( __( '%s (deleted by you)', 'liteforge-site-tools' ), $section['title'] );
		}
		return $titles;
	}

	/**
	 * Puts a new draft into a page. Sections the owner changed, added or deleted stay as the owner left them.
	 *
	 * @param string $base  Draft the page was made from. Without it, everything on the page counts as changed.
	 * @param string $page  Text of the page.
	 * @param string $draft New draft.
	 * @return string
	 */
	public static function merge( string $base, string $page, string $draft ): string {
		$old  = self::by_id( self::split( $base ) );
		$new  = self::split( $draft );
		$next = self::by_id( $new );
		$out  = array();
		foreach ( self::split( $page ) as $section ) {
			$id        = $section['id'];
			$untouched = isset( $old[ $id ] ) && self::normalize( $old[ $id ]['content'] ) === self::normalize( $section['content'] );
			if ( ! $untouched ) {
				$out[] = $section;
			} elseif ( isset( $next[ $id ] ) ) {
				$out[] = $next[ $id ];
			}
		}
		$after = -1;
		foreach ( $new as $section ) {
			$at = array_search( $section['id'], array_column( $out, 'id' ), true );
			if ( false !== $at ) {
				$after = $at;
			} elseif ( self::NOTE === $section['id'] || ! isset( $old[ $section['id'] ] ) ) {
				// New in this draft. The review note returns with every new draft, all other deleted sections stay away.
				array_splice( $out, ++$after, 0, array( $section ) );
			}
		}
		return self::join( $out );
	}
}
