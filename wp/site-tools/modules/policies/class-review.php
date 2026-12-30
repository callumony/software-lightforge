<?php
/**
 * Confirmed reviews.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers who read which text on what date. A review ends when the text, the answers or the site change.
 */
final class Review {

	private const OPTION = 'lfst_policies_reviews';

	/**
	 * The stored review of a policy.
	 *
	 * @param string $doc Policy.
	 * @return array{name: string, date: string, text: string, answers: string, site: array<string, array{title: string, mark: string}>}|null
	 */
	private static function stored( string $doc ): ?array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && is_array( $all[ $doc ] ?? null ) ? $all[ $doc ] : null;
	}

	/**
	 * State of a policy.
	 *
	 * @param string $doc  Policy.
	 * @param Scan   $scan Scan.
	 * @return array{status: string, name: string, date: string, reasons: string[]} The status is none (no draft yet), draft
	 *                                                                             (not reviewed), reviewed or look (needs
	 *                                                                             a look).
	 */
	public static function state( string $doc, Scan $scan ): array {
		$text   = Pages::text( $doc );
		$review = self::stored( $doc );
		$state  = array(
			'status'  => $text ? 'draft' : 'none',
			'name'    => '',
			'date'    => '',
			'reasons' => array(),
		);
		if ( ! $text || ! $review ) {
			return $state;
		}
		$reasons = array();
		if ( Scan::compare( $review['site'], $scan->snapshot( $doc ) ) ) {
			$reasons[] = __( 'The site has changed since the review.', 'liteforge-site-tools' );
		}
		if ( Answers::fingerprint( $doc ) !== $review['answers'] ) {
			$reasons[] = __( 'Your answers have changed since the review.', 'liteforge-site-tools' );
		}
		if ( Sections::fingerprint( $text->post_content ) !== $review['text'] ) {
			$reasons[] = __( 'The text has changed since the review.', 'liteforge-site-tools' );
		}
		return array(
			'status'  => $reasons ? 'look' : 'reviewed',
			'name'    => $review['name'],
			'date'    => (string) mysql2date( get_option( 'date_format' ), $review['date'] ),
			'reasons' => $reasons,
		);
	}

	/**
	 * Records a review of the current text.
	 *
	 * @param string $doc  Policy.
	 * @param string $name Who read it.
	 * @param string $date Day, as YYYY-MM-DD.
	 * @return true|\WP_Error
	 */
	public static function confirm( string $doc, string $name, string $date ) {
		$name = mb_substr( Answers::clean( $name ), 0, 200 );
		if ( '' === $name ) {
			return Answers::invalid( __( 'Enter the name of the person who read the text.', 'liteforge-site-tools' ) );
		}
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $part ) || ! checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) || $date > wp_date( 'Y-m-d' ) ) {
			return Answers::invalid( __( 'Enter the date of the review. It cannot be in the future.', 'liteforge-site-tools' ) );
		}
		$text   = Pages::text( $doc );
		$latest = Versions::latest( $doc );
		if ( ! $text || ! $latest ) {
			return Answers::invalid( __( 'Make a draft first.', 'liteforge-site-tools' ) );
		}
		$scan  = Scan::run();
		$facts = Versions::facts( $latest );
		$site  = $scan->snapshot( $doc );
		if ( Scan::compare( $facts['site'], $site ) || Answers::fingerprint( $doc ) !== $facts['answers'] ) {
			return Answers::invalid( __( 'The site or your answers have changed since this draft was made. Make a new draft and read that one.', 'liteforge-site-tools' ) );
		}
		if ( 'page' === $text->post_type && ( Pages::base( $text )->ID ?? 0 ) !== $latest->ID ) {
			return Answers::invalid( __( 'The page does not have the newest draft yet. Put the draft on the page, then read it there.', 'liteforge-site-tools' ) );
		}
		$questions = Answers::questions();
		$unsettled = array_filter( Conflicts::open( $scan ), static fn( array $one ): bool => in_array( $doc, $questions[ $one['question'] ]['docs'], true ) );
		if ( $unsettled ) {
			return Answers::invalid( __( 'Some of your answers do not match the site. Settle them under “Differences” first.', 'liteforge-site-tools' ) );
		}
		$open = Markup::count_open( $text->post_content );
		if ( $open ) {
			/* translators: %d: number of open items. */
			return Answers::invalid( sprintf( _n( 'The text still has %d open item. Fill it in or remove it, then confirm.', 'The text still has %d open items. Fill them in or remove them, then confirm.', $open, 'liteforge-site-tools' ), $open ) );
		}
		$all         = get_option( self::OPTION, array() );
		$all         = is_array( $all ) ? $all : array();
		$all[ $doc ] = array(
			'name'    => $name,
			'date'    => $date,
			'text'    => Sections::fingerprint( $text->post_content ),
			'answers' => $facts['answers'],
			'site'    => $site,
		);
		update_option( self::OPTION, $all, false );
		return true;
	}
}
