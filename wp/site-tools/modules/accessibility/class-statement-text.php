<?php
/**
 * Text of the accessibility statement.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the statement as headings, paragraphs and lists exactly as the block editor saves them. It repeats what the
 * owner answered and what the checks recorded, and never says that the site meets a standard.
 */
final class Statement_Text {

	/**
	 * Escapes text for a block. Square brackets are escaped too, so an answer cannot run a shortcode.
	 *
	 * @param string $text Text, which may have line breaks.
	 * @return string
	 */
	private static function inline( string $text ): string {
		return str_replace( array( '[', "\n" ), array( '&#91;', '<br>' ), htmlspecialchars( trim( $text ), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ) );
	}

	/**
	 * Heading.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function heading( string $text ): string {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . self::inline( $text ) . "</h2>\n<!-- /wp:heading -->\n\n";
	}

	/**
	 * Paragraph.
	 *
	 * @param string $html Escaped text.
	 * @return string
	 */
	private static function paragraph( string $html ): string {
		return '' === $html ? '' : "<!-- wp:paragraph -->\n<p>{$html}</p>\n<!-- /wp:paragraph -->\n\n";
	}

	/**
	 * Bulleted list.
	 *
	 * @param string[] $items Items as escaped text.
	 * @return string
	 */
	private static function bullets( array $items ): string {
		$html = array_map( static fn( string $item ): string => "<!-- wp:list-item -->\n<li>{$item}</li>\n<!-- /wp:list-item -->", $items );
		return $html ? "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode( "\n\n", $html ) . "</ul>\n<!-- /wp:list -->\n\n" : '';
	}

	/**
	 * What was checked, in sentences.
	 *
	 * @param array $results Results::summary().
	 * @param array $manual  Manual::summary().
	 * @return string[]
	 */
	private static function checks( array $results, array $manual ): array {
		$day  = static fn( int $time ): string => (string) wp_date( get_option( 'date_format' ), $time );
		$text = array();
		if ( $results['checked'] ) {
			$text[] = sprintf(
				/* translators: 1: number of pages, 2: number of pages, 3: date, 4: date. */
				__( 'We checked %1$d of %2$d published pages with an automatic checker, at the width of a computer and of a phone. The oldest of these checks is from %3$s and the newest from %4$s.', 'liteforge-site-tools' ),
				$results['checked'],
				$results['total'],
				$day( $results['first'] ),
				$day( $results['last'] )
			);
			$stale = $results['stale'];
			if ( $stale ) {
				/* translators: %d: number of pages. */
				$text[] = sprintf( _n( '%d of these pages has changed since it was checked.', '%d of these pages have changed since they were checked.', $stale, 'liteforge-site-tools' ), $stale );
			}
			$text[] = __( 'An automatic checker finds only a part of all problems.', 'liteforge-site-tools' );
		} else {
			$text[] = __( 'We have not checked the pages of this site with an automatic checker yet.', 'liteforge-site-tools' );
		}
		if ( $manual['done'] ) {
			/* translators: 1: number of checks, 2: number of checks. */
			$text[] = sprintf( __( 'A person has also gone through %1$d of %2$d checks by hand.', 'liteforge-site-tools' ), $manual['done'], $manual['total'] );
		} else {
			$text[] = __( 'The checks that a person has to do are not done yet.', 'liteforge-site-tools' );
		}
		return $text;
	}

	/**
	 * Known limits as list items: open problems of the automatic checks, failures of the checks by hand and the owner's own list.
	 *
	 * @param array    $results Results::summary().
	 * @param array    $manual  Manual::summary().
	 * @param string[] $own     Limits the owner knows about.
	 * @return string[] Plain text.
	 */
	public static function limits( array $results, array $manual, array $own ): array {
		$items = array();
		foreach ( $results['rules'] as $rule => $pages ) {
			$items[ Rules::get( (string) $rule )['title'] ][] = (int) $pages;
		}
		$list = array();
		foreach ( $items as $title => $counts ) {
			// Rules that share a title may be about the same pages, so their numbers are not added up.
			$count = max( $counts );
			/* translators: 1: kind of problem, 2: number of pages. */
			$list[] = sprintf( _n( '%1$s (on %2$d page or more)', '%1$s (on %2$d pages or more)', $count, 'liteforge-site-tools' ), $title, $count );
		}
		return array( ...$list, ...$manual['limits'], ...array_values( array_filter( array_map( 'trim', $own ) ) ) );
	}

	/**
	 * Writes the whole statement.
	 *
	 * @param array{name: string, standard: string, email: string, phone: string, address: string, days: int, measures: string, limits: string} $answers Answers of the owner.
	 * @return string Block markup.
	 */
	public static function write( array $answers ): string {
		$results = Results::summary();
		$manual  = Manual::summary();
		$limits  = self::limits( $results, $manual, explode( "\n", $answers['limits'] ) );
		$text    = '';

		/* translators: 1: name of the organization, 2: name of the website. */
		$text .= self::paragraph( self::inline( sprintf( __( '%1$s wants everyone to be able to use %2$s, including people with a disability.', 'liteforge-site-tools' ), $answers['name'], html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );

		$text .= self::heading( __( 'Our goal', 'liteforge-site-tools' ) );
		/* translators: %s: name of a standard, such as WCAG 2.2, level AA. */
		$text .= self::paragraph( self::inline( sprintf( __( 'We work towards the Web Content Accessibility Guidelines, %s. This is our goal. We do not claim that every page meets it.', 'liteforge-site-tools' ), Statement::standards()[ $answers['standard'] ] ) ) );
		$text .= self::paragraph( self::inline( $answers['measures'] ) );

		$text .= self::heading( __( 'What we have checked', 'liteforge-site-tools' ) );
		$text .= self::paragraph( self::inline( implode( ' ', self::checks( $results, $manual ) ) ) );

		$text .= self::heading( __( 'Known limits', 'liteforge-site-tools' ) );
		if ( $limits ) {
			$text .= self::paragraph( self::inline( __( 'We know about these problems:', 'liteforge-site-tools' ) ) );
			$text .= self::bullets( array_map( array( self::class, 'inline' ), $limits ) );
		} elseif ( $results['checked'] || $manual['done'] ) {
			$text .= self::paragraph( self::inline( __( 'Our checks so far have no open problems on record. There may be problems that we do not know about.', 'liteforge-site-tools' ) ) );
		} else {
			$text .= self::paragraph( self::inline( __( 'We cannot list the limits of this site yet, because it has not been checked.', 'liteforge-site-tools' ) ) );
		}

		$text .= self::heading( __( 'Tell us about a problem', 'liteforge-site-tools' ) );
		$text .= self::paragraph( self::inline( __( 'If you cannot use a part of this site, or need something in another form, please contact us. Tell us the page and what went wrong.', 'liteforge-site-tools' ) ) );
		$ways  = array();
		if ( '' !== $answers['email'] ) {
			$ways[] = self::inline( __( 'Email:', 'liteforge-site-tools' ) ) . ' <a href="' . esc_url( 'mailto:' . $answers['email'] ) . '">' . self::inline( $answers['email'] ) . '</a>';
		}
		if ( '' !== $answers['phone'] ) {
			$ways[] = self::inline( __( 'Phone:', 'liteforge-site-tools' ) ) . ' <a href="' . esc_url( 'tel:' . preg_replace( '/(?!^\+)[^\d]/', '', $answers['phone'] ), array( 'tel' ) ) . '">' . self::inline( $answers['phone'] ) . '</a>';
		}
		if ( '' !== $answers['address'] ) {
			$ways[] = self::inline( __( 'Address:', 'liteforge-site-tools' ) ) . ' ' . self::inline( $answers['address'] );
		}
		$text .= self::bullets( $ways );
		$days  = $answers['days'];
		if ( $days ) {
			/* translators: %d: number of working days. */
			$text .= self::paragraph( self::inline( sprintf( _n( 'We aim to answer within %d working day.', 'We aim to answer within %d working days.', $days, 'liteforge-site-tools' ), $days ) ) );
		}

		/* translators: %s: date. */
		$text .= self::paragraph( self::inline( sprintf( __( 'This statement was written on %s.', 'liteforge-site-tools' ), wp_date( get_option( 'date_format' ) ) ) ) );
		return trim( $text );
	}
}
