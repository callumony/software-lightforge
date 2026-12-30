<?php
/**
 * Questions for the site owner.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * The questionnaire and the stored answers.
 */
final class Answers {

	private const OPTION = 'lfst_policies_answers';

	/**
	 * Headings of the questionnaire.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'who'      => __( 'Who runs the site', 'liteforge-site-tools' ),
			'people'   => __( 'Who it is for', 'liteforge-site-tools' ),
			'data'     => __( 'What you collect', 'liteforge-site-tools' ),
			'features' => __( 'What people can do here', 'liteforge-site-tools' ),
			'terms'    => __( 'Your terms', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Kinds of data a site can collect.
	 *
	 * @return array<string, string>
	 */
	public static function data_kinds(): array {
		return array(
			'name'    => __( 'Names', 'liteforge-site-tools' ),
			'email'   => __( 'Email addresses', 'liteforge-site-tools' ),
			'phone'   => __( 'Phone numbers', 'liteforge-site-tools' ),
			'address' => __( 'Postal addresses', 'liteforge-site-tools' ),
			'message' => __( 'Messages people write', 'liteforge-site-tools' ),
			'files'   => __( 'Files people send', 'liteforge-site-tools' ),
			'birth'   => __( 'Age or date of birth', 'liteforge-site-tools' ),
			'payment' => __( 'Payment details', 'liteforge-site-tools' ),
			'health'  => __( 'Health or other sensitive details', 'liteforge-site-tools' ),
			'visits'  => __( 'How people use the site', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Every question.
	 *
	 * Keys of each entry: group, type (text, long, number, choice or many), label, help, open (how the open item is named
	 * in a draft), docs (policies that use the answer), and optionally options and when (question and answer it depends on).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function questions(): array {
		$yes_no = array(
			'yes' => __( 'Yes', 'liteforge-site-tools' ),
			'no'  => __( 'No', 'liteforge-site-tools' ),
		);
		$all    = array( 'privacy', 'cookies', 'terms' );
		$ask    = static fn( string $group, string $type, array $docs, string $label, string $open, string $help = '', array $more = array() ): array => array(
			'group' => $group,
			'type'  => $type,
			'docs'  => $docs,
			'label' => $label,
			'open'  => $open,
			'help'  => $help,
		) + $more;
		return array(
			'owner'         => $ask( 'who', 'text', $all, __( 'Full name of the person or company', 'liteforge-site-tools' ), __( 'who runs the site', 'liteforge-site-tools' ), __( 'As it appears on your invoices or registration.', 'liteforge-site-tools' ) ),
			'address'       => $ask( 'who', 'long', array( 'privacy', 'terms' ), __( 'Postal address', 'liteforge-site-tools' ), __( 'the postal address', 'liteforge-site-tools' ), __( 'Many countries want one on the site.', 'liteforge-site-tools' ) ),
			'contact'       => $ask( 'who', 'text', $all, __( 'Contact for privacy questions', 'liteforge-site-tools' ), __( 'the contact for questions', 'liteforge-site-tools' ), __( 'An email address or a phone number. It will be public.', 'liteforge-site-tools' ) ),
			'based'         => $ask( 'who', 'text', array( 'privacy' ), __( 'Country you work from', 'liteforge-site-tools' ), __( 'the country the owner works from', 'liteforge-site-tools' ) ),
			'countries'     => $ask( 'people', 'text', array( 'privacy' ), __( 'Countries your visitors or customers are in', 'liteforge-site-tools' ), __( 'the countries the site is for', 'liteforge-site-tools' ), __( 'Their laws can apply to you as well.', 'liteforge-site-tools' ) ),
			'audience'      => $ask(
				'people',
				'choice',
				array( 'privacy', 'terms' ),
				__( 'Who the site is for', 'liteforge-site-tools' ),
				__( 'who the site is for', 'liteforge-site-tools' ),
				'',
				array(
					'options' => array(
						'everyone' => __( 'Everyone', 'liteforge-site-tools' ),
						'adults'   => __( 'Adults', 'liteforge-site-tools' ),
						'business' => __( 'Businesses', 'liteforge-site-tools' ),
						'children' => __( 'Children, or children too', 'liteforge-site-tools' ),
					),
				)
			),
			'min_age'       => $ask( 'people', 'number', array( 'privacy', 'terms' ), __( 'Minimum age', 'liteforge-site-tools' ), __( 'the minimum age', 'liteforge-site-tools' ), __( 'Enter 0 if there is none.', 'liteforge-site-tools' ), array( 'range' => array( 0, 99 ) ) ),
			'collected'     => $ask( 'data', 'many', array( 'privacy' ), __( 'What you collect about people', 'liteforge-site-tools' ), __( 'what is collected', 'liteforge-site-tools' ), __( 'Also count what reaches you by email or phone because of the site.', 'liteforge-site-tools' ), array( 'options' => self::data_kinds() + array( 'none' => __( 'Nothing', 'liteforge-site-tools' ) ) ) ),
			'purposes'      => $ask(
				'data',
				'many',
				array( 'privacy' ),
				__( 'Why you collect it', 'liteforge-site-tools' ),
				__( 'why it is collected', 'liteforge-site-tools' ),
				'',
				array(
					'options' => array(
						'reply'      => __( 'To answer questions and requests', 'liteforge-site-tools' ),
						'orders'     => __( 'To deliver orders, bookings or services', 'liteforge-site-tools' ),
						'accounts'   => __( 'To run accounts', 'liteforge-site-tools' ),
						'news'       => __( 'To send news and offers', 'liteforge-site-tools' ),
						'statistics' => __( 'To see how the site is used', 'liteforge-site-tools' ),
						'ads'        => __( 'To show or measure advertising', 'liteforge-site-tools' ),
						'security'   => __( 'To protect the site against abuse', 'liteforge-site-tools' ),
						'law'        => __( 'To keep records the law asks for', 'liteforge-site-tools' ),
					),
				)
			),
			'keep_days'     => $ask( 'data', 'number', array( 'privacy' ), __( 'Days you keep messages from people', 'liteforge-site-tools' ), __( 'how long messages are kept', 'liteforge-site-tools' ), __( 'Count your mailbox too. One year is 365.', 'liteforge-site-tools' ), array( 'range' => array( 1, 3650 ) ) ),
			'keep_other'    => $ask( 'data', 'long', array( 'privacy' ), __( 'How long you keep everything else', 'liteforge-site-tools' ), __( 'how long other data is kept', 'liteforge-site-tools' ), __( 'For example orders, invoices and accounts.', 'liteforge-site-tools' ) ),
			'recipients'    => $ask( 'data', 'long', array( 'privacy' ), __( 'Who else receives the data', 'liteforge-site-tools' ), __( 'who else receives the data', 'liteforge-site-tools' ), __( 'Companies and people by name: your email provider, bookkeeper, booking system. Write “nobody” if that is so.', 'liteforge-site-tools' ) ),
			'hosting'       => $ask( 'data', 'long', array( 'privacy' ), __( 'Who hosts the site, and how long they keep server logs', 'liteforge-site-tools' ), __( 'who hosts the site and how long server logs are kept', 'liteforge-site-tools' ), __( 'Your hosting company can tell you. It cannot be read from here.', 'liteforge-site-tools' ) ),
			'tracking'      => $ask( 'features', 'choice', array( 'privacy', 'cookies' ), __( 'Do you measure visits or advertise with outside services?', 'liteforge-site-tools' ), __( 'whether visits are measured', 'liteforge-site-tools' ), __( 'Such as Google Analytics or the Meta pixel.', 'liteforge-site-tools' ), array( 'options' => $yes_no ) ),
			'newsletter'    => $ask( 'features', 'choice', array( 'privacy' ), __( 'Do you send a newsletter?', 'liteforge-site-tools' ), __( 'whether there is a newsletter', 'liteforge-site-tools' ), '', array( 'options' => $yes_no ) ),
			'newsletter_by' => $ask( 'features', 'text', array( 'privacy' ), __( 'Service that sends the newsletter', 'liteforge-site-tools' ), __( 'which service sends the newsletter', 'liteforge-site-tools' ), '', array( 'when' => array( 'newsletter', 'yes' ) ) ),
			'accounts'      => $ask( 'features', 'choice', array( 'privacy', 'terms' ), __( 'Can visitors make an account?', 'liteforge-site-tools' ), __( 'whether visitors can have an account', 'liteforge-site-tools' ), '', array( 'options' => $yes_no ) ),
			'payments'      => $ask( 'features', 'choice', array( 'privacy', 'terms' ), __( 'Can people pay or order on this site?', 'liteforge-site-tools' ), __( 'whether people can pay here', 'liteforge-site-tools' ), '', array( 'options' => $yes_no ) ),
			'payments_by'   => $ask( 'features', 'text', array( 'privacy', 'terms' ), __( 'Who handles the payments', 'liteforge-site-tools' ), __( 'who handles payments', 'liteforge-site-tools' ), __( 'Such as Stripe, PayPal or your bank.', 'liteforge-site-tools' ), array( 'when' => array( 'payments', 'yes' ) ) ),
			'offer'         => $ask( 'terms', 'long', array( 'terms' ), __( 'What you offer through the site', 'liteforge-site-tools' ), __( 'what the site offers', 'liteforge-site-tools' ), __( 'One or two sentences.', 'liteforge-site-tools' ) ),
			'refunds'       => $ask( 'terms', 'long', array( 'terms' ), __( 'Your rules for cancelling and refunds', 'liteforge-site-tools' ), __( 'the rules for cancelling and refunds', 'liteforge-site-tools' ), '', array( 'when' => array( 'payments', 'yes' ) ) ),
			'law'           => $ask( 'terms', 'text', array( 'terms' ), __( 'Country or state whose law applies', 'liteforge-site-tools' ), __( 'which law applies', 'liteforge-site-tools' ), __( 'Usually where you are based. Customers can still be protected by their own law.', 'liteforge-site-tools' ) ),
		);
	}

	/**
	 * Stored answers. A question without an entry has not been answered.
	 *
	 * @return array<string, array{unknown: bool, value: string|string[]}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? array_intersect_key( $stored, self::questions() ) : array();
	}

	/**
	 * The answer to a question.
	 *
	 * @param string $id Question.
	 * @return string|string[]|null Null when it is unanswered, unknown or does not apply.
	 */
	public static function value( string $id ) {
		$answer = self::all()[ $id ] ?? null;
		return $answer && ! $answer['unknown'] && self::applies( $id ) ? $answer['value'] : null;
	}

	/**
	 * Whether a question matters, given the answer it depends on.
	 *
	 * @param string $id Question.
	 * @return bool
	 */
	public static function applies( string $id ): bool {
		$when = self::questions()[ $id ]['when'] ?? null;
		return ! $when || self::value( $when[0] ) === $when[1];
	}

	/**
	 * Questions that matter and have no answer.
	 *
	 * @param string $doc Policy, or an empty string for all.
	 * @return string[]
	 */
	public static function open( string $doc = '' ): array {
		$open = array();
		foreach ( self::questions() as $id => $question ) {
			if ( ( '' === $doc || in_array( $doc, $question['docs'], true ) ) && self::applies( $id ) && null === self::value( $id ) ) {
				$open[] = $id;
			}
		}
		return $open;
	}

	/**
	 * Fingerprint of the answers a policy uses.
	 *
	 * @param string $doc Policy.
	 * @return string
	 */
	public static function fingerprint( string $doc ): string {
		$used = array();
		foreach ( self::questions() as $id => $question ) {
			if ( in_array( $doc, $question['docs'], true ) ) {
				$used[ $id ] = self::value( $id );
			}
		}
		return md5( (string) wp_json_encode( $used ) );
	}

	/**
	 * Cleans text without removing anything a person can see. It is escaped wherever it is printed.
	 *
	 * @param string $text  Text.
	 * @param bool   $lines Whether line breaks are kept.
	 * @return string
	 */
	public static function clean( string $text, bool $lines = false ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", wp_check_invalid_utf8( $text, true ) );
		$text = (string) preg_replace( $lines ? '/[^\P{Cc}\n]+/u' : '/[\p{Cc}\s]+/u', $lines ? '' : ' ', $text );
		return trim( (string) preg_replace( '/\n{3,}/', "\n\n", $text ) );
	}

	/**
	 * Saves answers. Questions that are not sent keep their answer.
	 *
	 * @param array<string, mixed> $values Each is null to clear it, or an array with unknown and value.
	 * @return true|\WP_Error
	 */
	public static function save( array $values ) {
		$answers   = self::all();
		$questions = self::questions();
		foreach ( $values as $id => $given ) {
			$question = $questions[ $id ] ?? null;
			if ( ! $question ) {
				/* translators: %s: identifier of a question. */
				return self::invalid( sprintf( __( 'There is no question “%s”. Reload the page.', 'liteforge-site-tools' ), self::clean( (string) $id ) ) );
			}
			if ( ! is_array( $given ) ) {
				unset( $answers[ $id ] );
				continue;
			}
			if ( ! empty( $given['unknown'] ) ) {
				$answers[ $id ] = array(
					'unknown' => true,
					'value'   => 'many' === $question['type'] ? array() : '',
				);
				continue;
			}
			$value = self::check( $question, $given['value'] ?? '' );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			if ( '' === $value || array() === $value ) {
				unset( $answers[ $id ] );
				continue;
			}
			$answers[ $id ] = array(
				'unknown' => false,
				'value'   => $value,
			);
		}
		update_option( self::OPTION, $answers, false );
		return true;
	}

	/**
	 * Checks one answer.
	 *
	 * @param array<string, mixed> $question Question.
	 * @param mixed                $value    Answer.
	 * @return string|string[]|\WP_Error
	 */
	private static function check( array $question, $value ) {
		$label = $question['label'];
		if ( 'many' === $question['type'] ) {
			$value = is_array( $value ) ? array_values( array_intersect( array_keys( $question['options'] ), $value ) ) : array();
			return count( $value ) > 1 ? array_values( array_diff( $value, array( 'none' ) ) ) : $value;
		}
		$value = is_scalar( $value ) ? self::clean( (string) $value, 'long' === $question['type'] ) : '';
		if ( '' === $value ) {
			return '';
		}
		if ( 'choice' === $question['type'] && ! isset( $question['options'][ $value ] ) ) {
			/* translators: %s: question. */
			return self::invalid( sprintf( __( '%s: choose one of the answers in the list.', 'liteforge-site-tools' ), $label ) );
		}
		if ( 'number' === $question['type'] ) {
			list( $min, $max ) = $question['range'];
			if ( ! ctype_digit( $value ) || (int) $value < $min || (int) $value > $max ) {
				/* translators: 1: question, 2: lowest number, 3: highest number. */
				return self::invalid( sprintf( __( '%1$s: enter a whole number from %2$d to %3$d.', 'liteforge-site-tools' ), $label, $min, $max ) );
			}
			return (string) (int) $value;
		}
		$limit = 'long' === $question['type'] ? 2000 : 300;
		if ( mb_strlen( $value ) > $limit ) {
			/* translators: 1: question, 2: number of characters. */
			return self::invalid( sprintf( __( '%1$s: this is too long. Use at most %2$d characters.', 'liteforge-site-tools' ), $label, $limit ) );
		}
		return $value;
	}

	/**
	 * Validation error.
	 *
	 * @param string $message What to fix.
	 * @return \WP_Error
	 */
	public static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_policies_invalid', $message, array( 'status' => 400 ) );
	}
}
