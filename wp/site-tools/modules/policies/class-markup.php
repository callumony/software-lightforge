<?php
/**
 * Block markup for policy text.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Writes headings, paragraphs, lists and tables exactly as the block editor saves them. All text is escaped here.
 */
final class Markup {

	/**
	 * Marks something the owner still has to fill in. It becomes bold text in square brackets.
	 *
	 * @param string $what What is missing.
	 * @return string
	 */
	public static function open_item( string $what ): string {
		return "\x02" . $what . "\x03";
	}

	/**
	 * Text around the name of an open item.
	 *
	 * @return string
	 */
	private static function open_label(): string {
		/* translators: %s: what is missing, such as: who runs the site. Keep the square brackets. */
		return __( '[Open item: %s]', 'liteforge-site-tools' );
	}

	/**
	 * Number of open items left in saved content.
	 *
	 * @param string $content Block markup.
	 * @return int
	 */
	public static function count_open( string $content ): int {
		$content = Sections::normalize( $content );
		$starts  = array_unique( array( '[Open item:', trim( explode( '%s', self::open_label() )[0] ) ) );
		return array_sum( array_map( static fn( string $start ): int => '' === $start ? 0 : substr_count( $content, $start ), $starts ) );
	}

	/**
	 * Escapes text for a block. Square brackets are escaped too, so nobody's answer can run a shortcode.
	 *
	 * @param string $text Text, which may hold open items and line breaks.
	 * @return string
	 */
	private static function inline( string $text ): string {
		list( $before, $after ) = explode( '%s', self::open_label(), 2 ) + array( 1 => ']' );
		$text                   = htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$text                   = (string) preg_replace_callback( '/\x02([^\x02\x03]*)\x03/', static fn( array $m ): string => '<strong>' . esc_html( $before ) . $m[1] . esc_html( $after ) . '</strong>', $text );
		$text                   = str_replace( array( "\x02", "\x03" ), '', $text );
		return str_replace( array( '[', "\n" ), array( '&#91;', '<br>' ), $text );
	}

	/**
	 * Section heading.
	 *
	 * @param string $id    Section, stored with the block so a later draft can find it again.
	 * @param string $title Text.
	 * @return string
	 */
	public static function heading( string $id, string $title ): string {
		return '<!-- wp:heading {"metadata":{"lfstPolicy":"' . sanitize_key( $id ) . '"}} -->' . "\n" . '<h2 class="wp-block-heading">' . self::inline( $title ) . "</h2>\n<!-- /wp:heading -->\n\n";
	}

	/**
	 * Smaller heading.
	 *
	 * @param string $title Text.
	 * @return string
	 */
	public static function subheading( string $title ): string {
		return "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">" . self::inline( $title ) . "</h3>\n<!-- /wp:heading -->\n\n";
	}

	/**
	 * Paragraph made of sentences.
	 *
	 * @param string ...$sentences Sentences. Empty ones are left out.
	 * @return string
	 */
	public static function text( string ...$sentences ): string {
		$text = implode( ' ', array_filter( $sentences, static fn( string $one ): bool => '' !== $one ) );
		return '' === $text ? '' : "<!-- wp:paragraph -->\n<p>" . self::inline( $text ) . "</p>\n<!-- /wp:paragraph -->\n\n";
	}

	/**
	 * Bulleted list.
	 *
	 * @param string[] $items Items.
	 * @return string
	 */
	public static function bullets( array $items ): string {
		$items = array_filter( $items, static fn( string $one ): bool => '' !== $one );
		if ( ! $items ) {
			return '';
		}
		$html = array_map( static fn( string $item ): string => "<!-- wp:list-item -->\n<li>" . self::inline( $item ) . "</li>\n<!-- /wp:list-item -->", $items );
		return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode( "\n\n", $html ) . "</ul>\n<!-- /wp:list -->\n\n";
	}

	/**
	 * Table.
	 *
	 * @param string[]                  $head Column names.
	 * @param array<int, array<string>> $rows Rows.
	 * @return string
	 */
	public static function table( array $head, array $rows ): string {
		if ( ! $rows ) {
			return '';
		}
		$row  = static fn( array $cells, string $tag ): string => '<tr>' . implode( '', array_map( static fn( string $cell ): string => "<{$tag}>" . self::inline( $cell ) . "</{$tag}>", $cells ) ) . '</tr>';
		$body = implode( '', array_map( static fn( array $cells ): string => $row( $cells, 'td' ), $rows ) );
		return "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\"><thead>" . $row( $head, 'th' ) . "</thead><tbody>{$body}</tbody></table></figure>\n<!-- /wp:table -->\n\n";
	}

	/**
	 * Plain lines of saved content, for comparing versions.
	 *
	 * @param string $content Block markup.
	 * @return string[]
	 */
	public static function lines( string $content ): array {
		$html = (string) preg_replace( '/<!--.*?-->/s', '', $content );
		$html = (string) preg_replace( '#</t[dh]>\s*<t[dh][^>]*>#i', ' | ', $html );
		$html = (string) preg_replace( '#<br\s*/?>|</(?:p|h[1-6]|li|tr|div|blockquote|figcaption)>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return array_values( array_filter( array_map( 'trim', explode( "\n", $text ) ), static fn( string $line ): bool => '' !== $line ) );
	}
}
