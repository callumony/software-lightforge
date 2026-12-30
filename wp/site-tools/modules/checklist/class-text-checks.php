<?php
/**
 * Checks of the title and the text.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Title, address, headings and text. Each method is the callback of one check: see Checks::all().
 */
final class Text_Checks {

	/**
	 * There is a title.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function title( Content $content ): array {
		return '' === $content->title()
			? Result::fail( __( 'There is no title. Add one at the top of the page.', 'liteforge-site-tools' ), array( Result::issue( __( 'Title is empty', 'liteforge-site-tools' ), null, 'title' ) ) )
			: Result::pass();
	}

	/**
	 * The title is neither too short nor too long.
	 *
	 * @param Content $content Content.
	 * @param array   $options min and max characters.
	 * @return array Result.
	 */
	public static function title_length( Content $content, array $options ): array {
		$length = mb_strlen( $content->title() );
		if ( ! $length ) {
			return Result::skip( __( 'There is no title to measure.', 'liteforge-site-tools' ) );
		}
		return self::length(
			$length,
			$options,
			/* translators: 1: number of characters, 2: smallest number. */
			__( 'The title has %1$d characters. Use at least %2$d, so people know what the page is about.', 'liteforge-site-tools' ),
			/* translators: 1: number of characters, 2: largest number. */
			__( 'The title has %1$d characters. Shorten it to %2$d or fewer, so it is not cut off in lists and search results.', 'liteforge-site-tools' ),
			'title'
		);
	}

	/**
	 * Compares a length with its limits.
	 *
	 * @param int    $length   Measured length.
	 * @param array  $options  min and max.
	 * @param string $too_short Message with the length and the limit.
	 * @param string $too_long  Message with the length and the limit.
	 * @param string $target    Place to fix it.
	 * @return array Result.
	 */
	public static function length( int $length, array $options, string $too_short, string $too_long, string $target ): array {
		$message = '';
		if ( $length < $options['min'] ) {
			$message = sprintf( $too_short, $length, $options['min'] );
		} elseif ( $options['max'] && $length > $options['max'] ) {
			$message = sprintf( $too_long, $length, $options['max'] );
		}
		return '' === $message
			/* translators: %d: number of characters. */
			? Result::pass( sprintf( _n( '%d character', '%d characters', $length, 'liteforge-site-tools' ), $length ) )
			: Result::fail( $message, array( Result::issue( '', null, $target ) ) );
	}

	/**
	 * No other published content has the same title.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function duplicate_title( Content $content ): array {
		global $wpdb;
		$title = trim( $content->post()->post_title );
		if ( '' === $title ) {
			return Result::skip( __( 'There is no title to compare.', 'liteforge-site-tools' ) );
		}
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$marks = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$other = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_status = 'publish' AND ID <> %d AND post_type IN ( {$marks} ) LIMIT 1", $title, $content->id(), ...$types ) ); // phpcs:ignore WordPress.DB
		if ( ! $other ) {
			return Result::pass();
		}
		return Result::fail(
			/* translators: %s: address of a page. */
			sprintf( __( 'Another published page has this title: %s. Give each page its own title, so visitors and search engines can tell them apart.', 'liteforge-site-tools' ), rawurldecode( wp_make_link_relative( (string) get_permalink( $other ) ) ) ),
			array( Result::issue( '', null, 'title' ) )
		);
	}

	/**
	 * The last part of the address is readable and not too long.
	 *
	 * @param Content $content Content.
	 * @param array   $options max characters.
	 * @return array Result.
	 */
	public static function slug( Content $content, array $options ): array {
		if ( $content->is_front_page() ) {
			return Result::skip( __( 'The home page uses the address of the site.', 'liteforge-site-tools' ) );
		}
		$slug   = rawurldecode( $content->slug() );
		$length = mb_strlen( $slug );
		$issue  = array( Result::issue( '', null, 'slug' ) );
		if ( '' === $slug ) {
			return Result::skip( __( 'The address is made from the title, which is still empty.', 'liteforge-site-tools' ) );
		}
		if ( preg_match( '/^[\d\W_]+$/u', $slug ) || preg_match( '/^(?:untitled|no-title|auto-draft|page|post|draft|new-page|new-post)(?:-\d+)?$/', $slug ) ) {
			/* translators: %s: last part of an address. */
			return Result::fail( sprintf( __( 'The address ends in “%s”, which says nothing about the page. Use a few words that describe it.', 'liteforge-site-tools' ), $slug ), $issue );
		}
		if ( preg_match( '/-(?:copy|kopie|__trashed)(?:-\d+)?$|__trashed$/', $slug ) ) {
			/* translators: %s: last part of an address. */
			return Result::fail( sprintf( __( 'The address ends in “%s”, which looks like a leftover from a copy. Choose a new one.', 'liteforge-site-tools' ), $slug ), $issue );
		}
		if ( $length > $options['max'] ) {
			/* translators: 1: number of characters, 2: largest number. */
			return Result::fail( sprintf( __( 'The last part of the address has %1$d characters. Shorten it to %2$d or fewer.', 'liteforge-site-tools' ), $length, $options['max'] ), $issue );
		}
		return Result::pass( $slug );
	}

	/**
	 * The page, including its template, has exactly one main heading.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function main_heading( Content $content ): array {
		$inside   = array_values( array_filter( $content->markup()->headings, static fn( array $heading ): bool => 1 === $heading['level'] ) );
		$template = $content->template();
		if ( ! $template ) {
			return count( $inside ) > 1
				? Result::fail( __( 'The page has more than one main heading (H1). Keep one and change the others to H2.', 'liteforge-site-tools' ), self::heading_issues( array_slice( $inside, 1 ) ) )
				: Result::pass( __( 'The template of this theme cannot be read, so only the headings on the page itself were counted.', 'liteforge-site-tools' ) );
		}
		$outside = array_filter( $template->headings, static fn( array $heading ): bool => 1 === $heading['level'] && '' !== $heading['text'] );
		$total   = count( $inside ) + count( $outside );
		if ( 1 === $total || ( ! $inside && ! $outside && '' === $content->title() ) ) {
			return $total ? Result::pass() : Result::skip( __( 'The title is empty, so the main heading cannot be judged yet.', 'liteforge-site-tools' ) );
		}
		if ( ! $total ) {
			return Result::fail( __( 'The page has no main heading (H1), and its template does not add one. Set the first heading to H1.', 'liteforge-site-tools' ), self::heading_issues( array_slice( $content->markup()->headings, 0, 1 ) ) );
		}
		if ( ! $inside ) {
			return Result::fail( __( 'The template of this page has more than one main heading (H1). Change it in the site editor.', 'liteforge-site-tools' ) );
		}
		return $outside
			? Result::fail( __( 'The template already shows a main heading (H1). Change the H1 on the page to H2.', 'liteforge-site-tools' ), self::heading_issues( $inside ) )
			: Result::fail( __( 'The page has more than one main heading (H1). Keep one and change the others to H2.', 'liteforge-site-tools' ), self::heading_issues( array_slice( $inside, 1 ) ) );
	}

	/**
	 * Lists headings as places to fix.
	 *
	 * @param array $headings Entries of Markup::$headings.
	 * @return array
	 */
	private static function heading_issues( array $headings ): array {
		return array_map(
			/* translators: 1: heading level, 2: heading text. */
			static fn( array $heading ): array => Result::issue( sprintf( __( 'H%1$d: %2$s', 'liteforge-site-tools' ), $heading['level'], '' !== $heading['text'] ? Result::brief( $heading['text'] ) : __( 'empty heading', 'liteforge-site-tools' ) ), $heading['block'] ),
			$headings
		);
	}

	/**
	 * Heading levels go down one step at a time.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function heading_order( Content $content ): array {
		$headings = $content->markup()->headings;
		if ( ! $headings ) {
			return Result::pass( __( 'There are no headings on the page.', 'liteforge-site-tools' ) );
		}
		$template = $content->template();
		$before   = $template ? array_filter( $template->headings, static fn( array $heading ): bool => ! $heading['after'] ) : array();
		$last     = $before ? end( $before )['level'] : ( $template ? 0 : 1 );
		$issues   = array();
		foreach ( $headings as $heading ) {
			// A page that starts below H1 is the business of the main heading check.
			$allowed = $last ? $last + 1 : 2;
			if ( $heading['level'] > $allowed ) {
				$issues[] = Result::issue(
					sprintf(
						/* translators: 1: heading level, 2: heading text, 3: suggested level. */
						__( 'H%1$d “%2$s” should be H%3$d or higher', 'liteforge-site-tools' ),
						$heading['level'],
						Result::brief( $heading['text'] ),
						$allowed
					),
					$heading['block']
				);
			}
			$last = $heading['level'];
		}
		return Result::from( $issues, __( 'A heading level is skipped. People who use a screen reader move from heading to heading, so go down one level at a time: H2, then H3.', 'liteforge-site-tools' ) );
	}

	/**
	 * There is enough text.
	 *
	 * @param Content $content Content.
	 * @param array   $options min words.
	 * @return array Result.
	 */
	public static function words( Content $content, array $options ): array {
		$text  = $content->text();
		$words = 'words' === wp_get_word_count_type()
			? (int) preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'’.-]*/u', $text )
			: mb_strlen( (string) preg_replace( '/\s+/u', '', $text ) );
		/* translators: 1: number of words, 2: smallest number. */
		$message = __( 'The page has %1$d words. Write at least %2$d.', 'liteforge-site-tools' );
		return $words < $options['min']
			? Result::fail( sprintf( $message, $words, $options['min'] ) )
			/* translators: %d: number of words. */
			: Result::pass( sprintf( _n( '%d word', '%d words', $words, 'liteforge-site-tools' ), $words ) );
	}

	/**
	 * There is a handwritten excerpt.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function excerpt( Content $content ): array {
		if ( ! post_type_supports( $content->type(), 'excerpt' ) ) {
			return Result::skip( __( 'This kind of content has no excerpt.', 'liteforge-site-tools' ) );
		}
		return '' === $content->excerpt()
			? Result::fail( __( 'There is no excerpt. Add a short summary, which lists of posts show below the title.', 'liteforge-site-tools' ), array( Result::issue( '', null, 'excerpt' ) ) )
			: Result::pass();
	}

	/**
	 * No filler text was left behind.
	 *
	 * @param Content $content Content.
	 * @param array   $options phrases.
	 * @return array Result.
	 */
	public static function placeholder( Content $content, array $options ): array {
		$places = array(
			array( $content->title(), null, 'title' ),
			array( $content->excerpt(), null, 'excerpt' ),
		);
		foreach ( $content->markup()->texts as $entry ) {
			$places[] = array( $entry['text'], $entry['block'], '' );
		}
		$issues = array();
		foreach ( $places as list( $text, $block, $target ) ) {
			foreach ( $options['phrases'] as $phrase ) {
				if ( '' !== trim( $phrase ) && self::contains_word( $text, trim( $phrase ) ) ) {
					/* translators: 1: phrase, 2: text around it. */
					$issues[] = Result::issue( sprintf( __( '“%1$s” in: %2$s', 'liteforge-site-tools' ), $phrase, self::around( $text, trim( $phrase ) ) ), $block, $target );
					break;
				}
			}
		}
		return Result::from( $issues, __( 'Placeholder text was left on the page. Replace it with the real text or remove it.', 'liteforge-site-tools' ) );
	}

	/**
	 * Whether text has a phrase as separate words. A phrase in capitals, such as TODO, matches only in capitals, because
	 * the same letters can be a normal word in another language.
	 *
	 * @param string $text   Text.
	 * @param string $phrase Phrase.
	 * @return bool
	 */
	private static function contains_word( string $text, string $phrase ): bool {
		$capitals = mb_strtoupper( $phrase ) === $phrase && mb_strtolower( $phrase ) !== $phrase;
		$pattern  = str_replace( ' ', '\s+', preg_quote( $phrase, '/' ) );
		return (bool) preg_match( '/(?<![\p{L}\p{N}])' . $pattern . '(?![\p{L}\p{N}])/u' . ( $capitals ? '' : 'i' ), $text );
	}

	/**
	 * Cuts out the text around a phrase.
	 *
	 * @param string $text   Text.
	 * @param string $phrase Phrase.
	 * @return string
	 */
	private static function around( string $text, string $phrase ): string {
		$start = max( 0, (int) mb_stripos( $text, $phrase ) - 20 );
		return ( $start ? '…' : '' ) . Result::brief( mb_substr( $text, $start ), 70 );
	}

	/**
	 * A rule the owner added: the page must, or must not, contain a text.
	 *
	 * @param Content $content Content.
	 * @param array   $item    Item with kind and text.
	 * @return array Result.
	 */
	public static function rule( Content $content, array $item ): array {
		$needle = Markup::tidy( $item['text'] );
		$has    = static fn( string $text ): bool => false !== mb_stripos( Markup::tidy( $text ), $needle );
		if ( 'contains' === $item['kind'] ) {
			// Joined, because a phrase can continue in the next block.
			return $has( $content->title() . "\n" . $content->excerpt() . "\n" . $content->text() )
				? Result::pass()
				/* translators: %s: text. */
				: Result::fail( sprintf( __( 'The page does not contain “%s”. Add this text.', 'liteforge-site-tools' ), $needle ) );
		}
		$issues = array();
		foreach ( array(
			'title'   => $content->title(),
			'excerpt' => $content->excerpt(),
		) as $target => $text ) {
			if ( $has( $text ) ) {
				$issues[] = Result::issue( Result::brief( $text ), null, $target );
			}
		}
		foreach ( $content->markup()->texts as $entry ) {
			if ( $has( $entry['text'] ) ) {
				$issues[] = Result::issue( self::around( $entry['text'], $needle ), $entry['block'] );
			}
		}
		/* translators: %s: text. */
		return Result::from( $issues, sprintf( __( 'The page contains “%s”. Remove this text.', 'liteforge-site-tools' ), $needle ) );
	}

	/**
	 * An item a person ticks by hand.
	 *
	 * @param Content $content Content.
	 * @param array   $item    Item with id.
	 * @return array Result.
	 */
	public static function tick( Content $content, array $item ): array {
		$tick = $content->tick( $item['id'] );
		if ( ! $tick ) {
			return Result::fail( __( 'Not ticked yet. Do this by hand, then tick it.', 'liteforge-site-tools' ), array( Result::issue( '', null, 'item' ) ) );
		}
		$user = get_userdata( (int) $tick['user'] );
		return Result::pass(
			sprintf(
				/* translators: 1: person, 2: date and time. */
				__( 'Ticked by %1$s on %2$s', 'liteforge-site-tools' ),
				$user ? $user->display_name : __( 'someone whose account was removed', 'liteforge-site-tools' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $tick['time'] )
			)
		);
	}
}
