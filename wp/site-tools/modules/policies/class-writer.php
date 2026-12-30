<?php
/**
 * Writes policy drafts.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Turns answers and a scan into a draft. Each policy has a class of its own with the sentences.
 */
final class Writer {

	/**
	 * Creates a writer.
	 *
	 * @param Scan $scan Scan the draft is based on.
	 */
	public function __construct( public readonly Scan $scan ) {}

	/**
	 * The three policies.
	 *
	 * @return array<string, array{title: string, file: string}>
	 */
	public static function policies(): array {
		return array(
			'privacy' => array(
				'title' => __( 'Privacy policy', 'liteforge-site-tools' ),
				'file'  => 'privacy-policy.html',
			),
			'cookies' => array(
				'title' => __( 'Cookie policy', 'liteforge-site-tools' ),
				'file'  => 'cookie-policy.html',
			),
			'terms'   => array(
				'title' => __( 'Terms of service', 'liteforge-site-tools' ),
				'file'  => 'terms-of-service.html',
			),
		);
	}

	/**
	 * Runs a function in the language of the site. The person at the screen may use another one.
	 *
	 * @template T
	 * @param callable(): T $callback Function.
	 * @return T
	 */
	public static function in_site_language( callable $callback ) {
		$switched = switch_to_locale( get_locale() );
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Writes one policy.
	 *
	 * @param string $doc Policy.
	 * @return string Block markup.
	 */
	public function draft( string $doc ): string {
		$sections = array( Sections::NOTE => array( __( 'Read this before you publish', 'liteforge-site-tools' ), $this->note( $doc ) ) );
		if ( 'privacy' === $doc ) {
			$sections += ( new Privacy_Text( $this ) )->sections();
		} elseif ( 'cookies' === $doc ) {
			$sections += ( new Cookie_Text( $this ) )->sections();
		} else {
			$sections += ( new Terms_Text( $this ) )->sections();
		}
		/**
		 * Filters the sections of a policy draft.
		 *
		 * @param array<string, array{0: string, 1: string}> $sections Heading and block markup by identifier. The
		 *                                                             identifier must stay the same between drafts.
		 * @param string                                     $doc      Policy: privacy, cookies or terms.
		 */
		$filtered = apply_filters( 'lfst_policy_sections', $sections, $doc );
		$sections = is_array( $filtered ) ? $filtered : $sections;
		$content  = '';
		foreach ( $sections as $id => $section ) {
			if ( '' !== $section[1] ) {
				$content .= Markup::heading( (string) $id, $section[0] ) . $section[1];
			}
		}
		// Goes through the same steps as saved text, so later comparisons see no false differences.
		return trim( serialize_blocks( parse_blocks( trim( $content ) ) ) );
	}

	/**
	 * An answer as text, or an open item.
	 *
	 * @param string $id Question.
	 * @return string
	 */
	public function answer( string $id ): string {
		$value    = Answers::value( $id );
		$question = Answers::questions()[ $id ];
		if ( null === $value ) {
			return Markup::open_item( $question['open'] );
		}
		if ( is_array( $value ) ) {
			return implode( ', ', array_intersect_key( $question['options'], array_flip( $value ) ) );
		}
		return $question['options'][ $value ] ?? $value;
	}

	/**
	 * An answer as list items, or one open item.
	 *
	 * @param string $id Question with several answers.
	 * @return string[]
	 */
	public function answers( string $id ): array {
		$value    = Answers::value( $id );
		$question = Answers::questions()[ $id ];
		return is_array( $value ) ? array_values( array_intersect_key( $question['options'], array_flip( $value ) ) ) : array( Markup::open_item( $question['open'] ) );
	}

	/**
	 * Address of the site as people write it.
	 *
	 * @return string
	 */
	public static function site(): string {
		return (string) preg_replace( '#^https?://|/$#', '', home_url( '/' ) );
	}

	/**
	 * Who the site is for, and from what age.
	 *
	 * @return string
	 */
	public function audience(): string {
		$sentences = array(
			'everyone' => __( 'This site is for everyone.', 'liteforge-site-tools' ),
			'adults'   => __( 'This site is for adults.', 'liteforge-site-tools' ),
			'business' => __( 'This site is for businesses.', 'liteforge-site-tools' ),
			'children' => __( 'This site is also for children.', 'liteforge-site-tools' ),
		);
		$audience  = Answers::value( 'audience' );
		$age       = Answers::value( 'min_age' );
		if ( null === $age ) {
			$limit = $this->answer( 'min_age' );
		} else {
			/* translators: %d: age in years. */
			$limit = (int) $age > 0 ? sprintf( __( 'You must be at least %d years old to use it.', 'liteforge-site-tools' ), (int) $age ) : __( 'There is no minimum age.', 'liteforge-site-tools' );
		}
		return Markup::text( is_string( $audience ) ? $sentences[ $audience ] : $this->answer( 'audience' ), $limit );
	}

	/**
	 * Note for the owner at the start of every draft.
	 *
	 * @param string $doc Policy.
	 * @return string
	 */
	private function note( string $doc ): string {
		$out  = Markup::text(
			__( 'This is a draft and not legal advice.', 'liteforge-site-tools' ),
			__( 'It was put together from your answers and from what could be read on this site.', 'liteforge-site-tools' ),
			__( 'Nobody has checked it against the laws that apply to you.', 'liteforge-site-tools' )
		);
		$out .= Markup::text( __( 'Read every sentence, correct what is wrong, add the date it starts to apply, and ask a lawyer if you are not sure. Then delete this part, up to the next large heading.', 'liteforge-site-tools' ) );

		$questions = Answers::questions();
		$open      = array_map( static fn( string $id ): string => $questions[ $id ]['label'], Answers::open( $doc ) );
		if ( $open ) {
			$out .= Markup::subheading( __( 'Questions without an answer', 'liteforge-site-tools' ) ) . Markup::bullets( $open );
		}
		$differences = array();
		foreach ( Conflicts::all( $this->scan ) as $conflict ) {
			if ( ! in_array( $doc, $questions[ $conflict['question'] ]['docs'], true ) ) {
				continue;
			}
			$settled = $conflict['settled'];
			if ( ! $settled ) {
				$differences[] = $conflict['text'] . ' ' . __( 'This is not settled yet.', 'liteforge-site-tools' );
			} elseif ( '' === $settled['note'] ) {
				/* translators: 1: what does not match, 2: name of a person. */
				$differences[] = sprintf( __( '%1$s %2$s decided that the answer is right.', 'liteforge-site-tools' ), $conflict['text'], $settled['name'] );
			} else {
				/* translators: 1: what does not match, 2: name of a person, 3: reason. */
				$differences[] = sprintf( __( '%1$s %2$s decided that the answer is right: %3$s', 'liteforge-site-tools' ), $conflict['text'], $settled['name'], $settled['note'] );
			}
		}
		if ( $differences ) {
			$out .= Markup::subheading( __( 'Where your answers and the site differ', 'liteforge-site-tools' ) ) . Markup::bullets( $differences );
		}
		return $out . Markup::subheading( __( 'What could not be read from the site', 'liteforge-site-tools' ) ) . Markup::bullets( array_values( $this->scan->unknown() ) );
	}
}
