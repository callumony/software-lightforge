<?php
/**
 * Checks of links.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Where links lead and what they say. Each method is the callback of one check.
 */
final class Link_Checks {

	/**
	 * The page links to other pages of the site.
	 *
	 * @param Content $content Content.
	 * @param array   $options min links.
	 * @return array Result.
	 */
	public static function internal( Content $content, array $options ): array {
		$found = array();
		foreach ( $content->markup()->links as $link ) {
			$address = $content->address( (string) $link['href'] );
			if ( in_array( $address['status'], array( 'found', 'hidden' ), true ) && ( ! $address['post'] || $address['post'] !== $content->id() ) && '#' !== ( $link['href'][0] ?? '#' ) ) {
				$found[ (string) strtok( (string) $link['href'], '#' ) ] = true;
			}
		}
		return count( $found ) < $options['min']
			/* translators: 1: number of links, 2: smallest number. */
			? Result::fail( sprintf( __( 'Links to other pages of this site: %1$d. Add at least %2$d, so visitors can read on.', 'liteforge-site-tools' ), count( $found ), $options['min'] ) )
			: Result::pass();
	}

	/**
	 * Links to this site lead somewhere.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function broken( Content $content ): array {
		$issues = array();
		foreach ( $content->markup()->links as $link ) {
			$address = $content->address( (string) $link['href'] );
			$name    = self::name( $link );
			if ( 'empty' === $address['status'] ) {
				/* translators: %s: link text. */
				$issues[] = Result::issue( sprintf( __( '“%s” has no address', 'liteforge-site-tools' ), $name ), $link['block'] );
			} elseif ( 'missing' === $address['status'] ) {
				/* translators: 1: link text, 2: address. */
				$issues[] = Result::issue( sprintf( __( '“%1$s” leads to %2$s, which does not exist', 'liteforge-site-tools' ), $name, Result::brief( rawurldecode( (string) $link['href'] ), 80 ) ), $link['block'] );
			} elseif ( 'found' === $address['status'] && '' !== $address['fragment'] && false === self::has_anchor( $content, $address ) ) {
				/* translators: 1: link text, 2: anchor. */
				$issues[] = Result::issue( sprintf( __( '“%1$s” leads to the place #%2$s, which is not on that page', 'liteforge-site-tools' ), $name, Result::brief( $address['fragment'] ) ), $link['block'] );
			}
		}
		return Result::from( $issues, __( 'A link on this page does not work. Select it and choose another address, or remove it.', 'liteforge-site-tools' ) );
	}

	/**
	 * Whether the target page has an anchor.
	 *
	 * @param Content                            $content Content with the link.
	 * @param array{post: int, fragment: string} $address Result of Content::address().
	 * @return bool|null Null when it cannot be known.
	 */
	private static function has_anchor( Content $content, array $address ): ?bool {
		$name = $address['fragment'];
		// Browsers scroll up for #top. The skip link target is added by WordPress. The last kind selects text.
		if ( 'top' === strtolower( $name ) || 'wp--skip-link--target' === $name || str_starts_with( $name, ':~:' ) ) {
			return true;
		}
		$target = $content;
		if ( $address['post'] !== $content->id() ) {
			$post = $address['post'] ? get_post( $address['post'] ) : null;
			if ( ! $post ) {
				return null;
			}
			$target = new Content( $post );
		}
		$template = $target->template();
		if ( isset( $target->markup()->ids[ $name ] ) || isset( $template->ids[ $name ] ) ) {
			return true;
		}
		return ! $template || $template->partial || $target->markup()->partial ? null : false;
	}

	/**
	 * No link leads to content that visitors cannot open.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function unpublished( Content $content ): array {
		$issues = array();
		foreach ( $content->markup()->links as $link ) {
			$address = $content->address( (string) $link['href'] );
			if ( 'hidden' === $address['status'] && $address['post'] !== $content->id() ) {
				/* translators: 1: link text, 2: address. */
				$issues[] = Result::issue( sprintf( __( '“%1$s” leads to %2$s', 'liteforge-site-tools' ), self::name( $link ), Result::brief( rawurldecode( (string) $link['href'] ), 80 ) ), $link['block'] );
			}
		}
		return Result::from( $issues, __( 'A link leads to a page that is not published, so visitors see an error. Publish that page first, or remove the link.', 'liteforge-site-tools' ) );
	}

	/**
	 * Links to other sites are safe to open.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function external( Content $content ): array {
		$issues = array();
		foreach ( $content->markup()->links as $link ) {
			$status = $content->address( (string) $link['href'] )['status'];
			if ( 'script' === $status ) {
				/* translators: %s: link text. */
				$issues[] = Result::issue( sprintf( __( '“%s” runs code instead of opening a page', 'liteforge-site-tools' ), self::name( $link ) ), $link['block'] );
			} elseif ( 'external' === $status && '_blank' === $link['target'] && ! preg_match( '/\b(?:noopener|noreferrer)\b/', $link['rel'] ) ) {
				/* translators: %s: link text. */
				$issues[] = Result::issue( sprintf( __( '“%s” opens a new tab without protection', 'liteforge-site-tools' ), self::name( $link ) ), $link['block'] );
			}
		}
		return Result::from( $issues, __( 'A link to another site is not set up safely. Select it, turn “Open in new tab” off and on again, and save. WordPress then adds the protection (rel="noopener").', 'liteforge-site-tools' ) );
	}

	/**
	 * Link texts say where the link leads.
	 *
	 * @param Content $content Content.
	 * @param array   $options phrases that say nothing.
	 * @return array Result.
	 */
	public static function text( Content $content, array $options ): array {
		$plain  = static fn( string $text ): string => trim( mb_strtolower( Markup::tidy( $text ) ), " \t.…:;,!?»›→>-–" );
		$vague  = array_flip( array_map( $plain, $options['phrases'] ) );
		$issues = array();
		foreach ( $content->markup()->links as $link ) {
			if ( null === $link['href'] ) {
				continue;
			}
			if ( '' === $link['text'] ) {
				/* translators: %s: address. */
				$issues[] = Result::issue( sprintf( __( 'The link to %s has no text', 'liteforge-site-tools' ), Result::brief( rawurldecode( $link['href'] ), 80 ) ), $link['block'] );
			} elseif ( isset( $vague[ $plain( $link['text'] ) ] ) || preg_match( '#^(?:https?://|www\.)\S+$#i', $link['text'] ) ) {
				/* translators: %s: link text. */
				$issues[] = Result::issue( sprintf( __( '“%s”', 'liteforge-site-tools' ), Result::brief( $link['text'] ) ), $link['block'] );
			}
		}
		return Result::from( $issues, __( 'The text of a link does not say where it leads. Use words that make sense on their own, such as “See our prices” instead of “Click here”.', 'liteforge-site-tools' ) );
	}

	/**
	 * Name of a link for people.
	 *
	 * @param array{text: string} $link Entry of Markup::$links.
	 * @return string
	 */
	private static function name( array $link ): string {
		return '' !== $link['text'] ? Result::brief( $link['text'] ) : __( 'Link without text', 'liteforge-site-tools' );
	}
}
