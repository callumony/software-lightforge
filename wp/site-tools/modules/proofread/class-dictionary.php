<?php
/**
 * Site dictionary.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Proofread;

defined( 'ABSPATH' ) || exit;

/**
 * Words and rules that everybody on the site shares, and findings that were ignored on one page.
 */
final class Dictionary {

	/** Option: words added by people. */
	private const WORDS = 'lfst_proofread_words';

	/** Option: rules that are ignored on the whole site. */
	private const RULES = 'lfst_proofread_ignored_rules';

	/** Post meta: findings that are ignored on this page. */
	private const IGNORED = '_lfst_proofread_ignored';

	/** Record type in the trash bin. */
	private const TRASH = 'proofread_words';

	/** Most words in the dictionary. */
	public const MAX_WORDS = 10000;

	/** Most ignored findings kept for one page. */
	private const MAX_IGNORED = 500;

	/**
	 * Words added by people.
	 *
	 * @return string[]
	 */
	public static function words(): array {
		$words = get_option( self::WORDS, array() );
		return is_array( $words ) ? array_values( array_filter( $words, 'is_string' ) ) : array();
	}

	/**
	 * Splits text into words that can be stored. Leaves out anything without a letter.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function split( string $text ): array {
		$parts = preg_split( '/[^\p{L}\p{M}\p{N}\'’]+/u', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$words = array_map( static fn( string $word ): string => trim( $word, "'" ), is_array( $parts ) ? $parts : array() );
		return array_values( array_filter( $words, static fn( string $word ): bool => mb_strlen( $word ) > 1 && mb_strlen( $word ) <= 64 && 1 === preg_match( '/\p{L}/u', $word ) ) );
	}

	/**
	 * Cleans one submitted word.
	 *
	 * @param string $word Word.
	 * @return string The word, or an empty string when it cannot be stored.
	 */
	private static function clean( string $word ): string {
		$word = trim( wp_check_invalid_utf8( $word ) );
		return 1 === preg_match( '/^(?=.*\p{L})[\p{L}\p{N}][\p{L}\p{M}\p{N}\'’.&-]{0,63}$/u', $word ) ? $word : '';
	}

	/**
	 * Adds words.
	 *
	 * @param string[] $words Words.
	 * @return array{added: int, known: int, rejected: string[]} Number added, number that were there already, and entries
	 *         that are not a single word or did not fit.
	 */
	public static function add( array $words ): array {
		$list   = array_fill_keys( self::words(), true );
		$result = array(
			'added'    => 0,
			'known'    => 0,
			'rejected' => array(),
		);
		foreach ( $words as $entry ) {
			$word = self::clean( (string) $entry );
			if ( '' === $word || ( ! isset( $list[ $word ] ) && count( $list ) >= self::MAX_WORDS ) ) {
				$result['rejected'][] = mb_substr( sanitize_text_field( (string) $entry ), 0, 80 );
			} elseif ( isset( $list[ $word ] ) ) {
				++$result['known'];
			} else {
				$list[ $word ] = true;
				++$result['added'];
			}
		}
		if ( $result['added'] ) {
			update_option( self::WORDS, array_map( 'strval', array_keys( $list ) ), false );
		}
		$result['rejected'] = array_slice( $result['rejected'], 0, 20 );
		return $result;
	}

	/**
	 * Removes words. They go to the trash bin when it is available.
	 *
	 * @param string[] $words Words.
	 * @return void
	 */
	public static function remove( array $words ): void {
		$list = self::words();
		$gone = array_values( array_intersect( $list, array_map( 'strval', $words ) ) );
		if ( ! $gone ) {
			return;
		}
		$label = implode( ', ', array_slice( $gone, 0, 5 ) ) . ( count( $gone ) > 5 ? '…' : '' );
		/** This filter is documented in modules/redirects/class-redirects.php */
		apply_filters( 'lfst_trash_record', false, self::TRASH, crc32( implode( "\n", $gone ) ), $label, array( 'words' => $gone ) );
		update_option( self::WORDS, array_values( array_diff( $list, $gone ) ), false );
	}

	/**
	 * Names removed words in the trash bin.
	 *
	 * @param array<string, array{label?: string, capability?: string}> $types Record types.
	 * @return array<string, array{label?: string, capability?: string}>
	 */
	public static function trash_type( $types ): array {
		return array( self::TRASH => array( 'label' => __( 'Dictionary words', 'liteforge-site-tools' ) ) ) + (array) $types;
	}

	/**
	 * Puts removed words back.
	 *
	 * @param bool|\WP_Error       $restored Result so far.
	 * @param string               $type     Record type.
	 * @param int|string           $id       Identifier.
	 * @param array<string, mixed> $data     Data given to the bin.
	 * @return bool|\WP_Error
	 */
	public static function restore( $restored, $type, $id, $data ) {
		if ( self::TRASH !== $type || true === $restored ) {
			return $restored;
		}
		$result = self::add( is_array( $data['words'] ?? null ) ? $data['words'] : array() );
		return $result['rejected'] ? new \WP_Error( 'lfst_proofread_full', __( 'The dictionary is full. Remove words you no longer need, then restore this again.', 'liteforge-site-tools' ) ) : true;
	}

	/**
	 * Words that are correct without being added: the site name, the texts in menus and the names of authors.
	 *
	 * @return string[]
	 */
	public static function known(): array {
		$texts = array( get_bloginfo( 'name' ) );
		foreach ( wp_get_nav_menus() as $menu ) {
			$texts[] = $menu->name;
			$items   = wp_get_nav_menu_items( $menu->term_id );
			foreach ( is_array( $items ) ? $items : array() as $item ) {
				$texts[] = (string) $item->title;
			}
		}
		$menus = get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
			)
		);
		foreach ( $menus as $menu ) {
			array_push( $texts, ...self::labels( parse_blocks( $menu->post_content ) ) );
		}
		$authors = get_users(
			array(
				'has_published_posts' => true,
				'fields'              => array( 'ID', 'display_name' ),
				'number'              => 500,
			)
		);
		foreach ( $authors as $author ) {
			$texts[] = (string) $author->display_name;
		}
		return array_values( array_unique( self::split( implode( "\n", $texts ) ) ) );
	}

	/**
	 * Labels of menu blocks.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function labels( array $blocks ): array {
		$labels = array();
		foreach ( $blocks as $block ) {
			if ( is_string( $block['attrs']['label'] ?? null ) ) {
				$labels[] = $block['attrs']['label'];
			}
			array_push( $labels, ...self::labels( $block['innerBlocks'] ) );
		}
		return $labels;
	}

	/**
	 * Rules that are ignored on the whole site.
	 *
	 * @return string[]
	 */
	public static function ignored_rules(): array {
		$rules = get_option( self::RULES, array() );
		return is_array( $rules ) ? array_values( array_filter( $rules, 'is_string' ) ) : array();
	}

	/**
	 * Ignores a rule on the whole site, or uses it again.
	 *
	 * @param string $rule    Rule.
	 * @param bool   $ignored Whether to ignore it.
	 * @return void
	 */
	public static function ignore_rule( string $rule, bool $ignored ): void {
		$rules = array_diff( self::ignored_rules(), array( $rule ) );
		if ( $ignored ) {
			$rules[] = $rule;
		}
		update_option( self::RULES, array_slice( array_values( $rules ), -1000 ), false );
	}

	/**
	 * Findings that are ignored on a page.
	 *
	 * @param int $post_id Post.
	 * @return string[]
	 */
	public static function ignored( int $post_id ): array {
		$keys = get_post_meta( $post_id, self::IGNORED, true );
		return is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();
	}

	/**
	 * Ignores one finding on a page.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Key of the finding. An empty string stops ignoring all findings on the page.
	 * @return void
	 */
	public static function ignore( int $post_id, string $key ): void {
		if ( '' === $key ) {
			delete_post_meta( $post_id, self::IGNORED );
			return;
		}
		update_post_meta( $post_id, self::IGNORED, array_slice( array_values( array_unique( array( ...self::ignored( $post_id ), $key ) ) ), -self::MAX_IGNORED ) );
	}
}
