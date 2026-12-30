<?php
/**
 * Differences between the owner's answers and the scan.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Finds answers that do not match what the site does, and remembers how the owner settled each one.
 */
final class Conflicts {

	private const OPTION = 'lfst_policies_settled';

	/**
	 * All differences.
	 *
	 * Keys of each: id, text, where, fix (label and answers, when the answer can be changed to match the site), mark
	 * (changes when the answer or the finding changes) and settled (null, or note, name and date).
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( Scan $scan ): array {
		$list = array_merge( self::newsletter( $scan ), self::tracking( $scan ), self::accounts( $scan ), self::payments( $scan ), self::collected( $scan ), self::retention( $scan ), self::recipients( $scan ) );
		$kept = (array) get_option( self::OPTION, array() );
		foreach ( $list as $i => $conflict ) {
			$one                   = $kept[ $conflict['id'] ] ?? null;
			$list[ $i ]['settled'] = is_array( $one ) && $one['mark'] === $conflict['mark'] ? array_diff_key( $one, array( 'mark' => 1 ) ) : null;
		}
		return $list;
	}

	/**
	 * Differences nobody has settled.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	public static function open( Scan $scan ): array {
		return array_values( array_filter( self::all( $scan ), static fn( array $one ): bool => ! $one['settled'] ) );
	}

	/**
	 * Settles a difference.
	 *
	 * @param string $id     Difference.
	 * @param string $choice fix to change the answer, keep to stand by it, or reopen.
	 * @param string $note   Why the answer is right.
	 * @return true|\WP_Error
	 */
	public static function settle( string $id, string $choice, string $note ) {
		$found = null;
		foreach ( self::all( Scan::run() ) as $conflict ) {
			$found = $id === $conflict['id'] ? $conflict : $found;
		}
		if ( ! $found ) {
			return new \WP_Error( 'lfst_policies_gone', __( 'This difference no longer exists. The site or your answers have changed.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		if ( 'fix' === $choice ) {
			if ( ! $found['fix'] ) {
				return Answers::invalid( __( 'This answer cannot be changed for you. Change it under “Your answers”.', 'liteforge-site-tools' ) );
			}
			return Answers::save(
				array_map(
					static fn( $value ): array => array(
						'unknown' => false,
						'value'   => $value,
					),
					$found['fix']['answers']
				)
			);
		}
		$kept = (array) get_option( self::OPTION, array() );
		unset( $kept[ $id ] );
		if ( 'keep' === $choice ) {
			$kept[ $id ] = array(
				'mark' => $found['mark'],
				'note' => mb_substr( Answers::clean( $note ), 0, 500 ),
				'name' => wp_get_current_user()->display_name,
				'date' => time(),
			);
		}
		update_option( self::OPTION, $kept, false );
		return true;
	}

	/**
	 * Describes a difference.
	 *
	 * @param string                           $id       Identifier.
	 * @param string                           $question Question the answer belongs to.
	 * @param string                           $text     What does not match.
	 * @param array<int, array<string, mixed>> $findings Findings it is about.
	 * @param array<string, mixed>             $fix      Answers that match the site, by question. Empty when there are none.
	 * @param string                           $label    Text of the button that changes the answer.
	 * @return array<string, mixed>
	 */
	private static function make( string $id, string $question, string $text, array $findings, array $fix, string $label ): array {
		$where = array_merge( array(), ...array_column( $findings, 'where' ) );
		return array(
			'id'       => $id,
			'question' => $question,
			'text'     => $text,
			'where'    => array_values( array_unique( $where, SORT_REGULAR ) ),
			'fix'      => $fix ? array(
				'label'   => $label,
				'answers' => $fix,
			) : null,
			'mark'     => md5( (string) wp_json_encode( array( Answers::value( $question ), array_column( $findings, 'mark', 'id' ) ) ) ),
		);
	}

	/**
	 * Checks a question that is answered with yes or no.
	 *
	 * @param string                           $question Question.
	 * @param array<int, array<string, mixed>> $findings Findings that mean yes.
	 * @param string                           $but      Text for an answer of no. %s is the list of findings.
	 * @param string                           $none     Text for an answer of yes without any finding.
	 * @return array<int, array<string, mixed>>
	 */
	private static function yes_no( string $question, array $findings, string $but, string $none ): array {
		$answer = Answers::value( $question );
		if ( 'no' === $answer && $findings ) {
			$names = implode( ', ', array_unique( array_column( $findings, 'title' ) ) );
			return array( self::make( $question, $question, sprintf( $but, $names ), $findings, array( $question => 'yes' ), __( 'Change my answer to yes', 'liteforge-site-tools' ) ) );
		}
		if ( 'yes' === $answer && ! $findings ) {
			return array( self::make( $question, $question, $none, array(), array( $question => 'no' ), __( 'Change my answer to no', 'liteforge-site-tools' ) ) );
		}
		return array();
	}

	/**
	 * Newsletter.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function newsletter( Scan $scan ): array {
		$forms = array_values( array_filter( $scan->findings( 'form' ), static fn( array $one ): bool => $one['data']['signup'] || array_intersect( $one['data']['sent_to'], array( 'Mailchimp', 'Brevo' ) ) ) );
		return self::yes_no(
			'newsletter',
			$forms,
			/* translators: %s: names of forms. */
			__( 'You said there is no newsletter, but these forms look like a newsletter sign-up: %s.', 'liteforge-site-tools' ),
			__( 'You said there is a newsletter, but no sign-up form was found on this site. That is right if people sign up somewhere else.', 'liteforge-site-tools' )
		);
	}

	/**
	 * Analytics and advertising.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function tracking( Scan $scan ): array {
		$found = array_values( array_filter( $scan->running_services(), static fn( array $one ): bool => in_array( $one['data']['category'], array( 'analytics', 'marketing' ), true ) ) );
		return self::yes_no(
			'tracking',
			$found,
			/* translators: %s: names of services. */
			__( 'You said you do not measure visits or advertise with outside services, but these are switched on: %s.', 'liteforge-site-tools' ),
			__( 'You said you measure visits or advertise, but no such service is switched on in the features of this screen. A plugin or the theme may add one.', 'liteforge-site-tools' )
		);
	}

	/**
	 * Accounts.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function accounts( Scan $scan ): array {
		return self::yes_no(
			'accounts',
			$scan->findings( 'accounts' ),
			/* translators: %s: where accounts can be made. */
			__( 'You said visitors cannot make an account, but this is switched on: %s.', 'liteforge-site-tools' ),
			__( 'You said visitors can make an account, but registration is switched off in WordPress.', 'liteforge-site-tools' )
		);
	}

	/**
	 * Payments.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function payments( Scan $scan ): array {
		return self::yes_no(
			'payments',
			$scan->findings( 'shop' ),
			/* translators: %s: names of plugins. */
			__( 'You said people cannot pay or order here, but this is active: %s.', 'liteforge-site-tools' ),
			__( 'You said people can pay or order here, but no shop or payment plugin that this screen knows is active. That is right if you use a payment link or another plugin.', 'liteforge-site-tools' )
		);
	}

	/**
	 * Data that forms ask for and the owner did not list.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function collected( Scan $scan ): array {
		$answer = Answers::value( 'collected' );
		if ( ! is_array( $answer ) ) {
			return array();
		}
		$missing = array();
		foreach ( $scan->findings( 'form' ) as $form ) {
			foreach ( array_diff( array_unique( array_column( $form['data']['fields'], 'kind' ) ), $answer, array( '' ) ) as $kind ) {
				$missing[ $kind ][] = $form;
			}
		}
		$list  = array();
		$names = Answers::data_kinds();
		foreach ( $missing as $kind => $forms ) {
			$list[] = self::make(
				'collected-' . $kind,
				'collected',
				/* translators: 1: kind of data, such as Phone numbers, 2: names of forms. */
				sprintf( __( '“%1$s” is not in your list of what you collect, but these forms ask for it: %2$s.', 'liteforge-site-tools' ), $names[ $kind ], implode( ', ', array_column( $forms, 'title' ) ) ),
				$forms,
				array( 'collected' => array( ...array_diff( $answer, array( 'none' ) ), $kind ) ),
				__( 'Add it to my answer', 'liteforge-site-tools' )
			);
		}
		return $list;
	}

	/**
	 * Messages that stay on the site longer than the owner said.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function retention( Scan $scan ): array {
		$answer = Answers::value( 'keep_days' );
		$forms  = array_values( array_filter( $scan->findings( 'form' ), static fn( array $one ): bool => $one['data']['days'] > (int) $answer ) );
		if ( null === $answer || ! $forms ) {
			return array();
		}
		$days = max( array_column( array_column( $forms, 'data' ), 'days' ) );
		return array(
			self::make(
				'keep_days',
				'keep_days',
				/* translators: 1: period, such as 30 days, 2: longer period, 3: names of forms. */
				sprintf( __( 'You said messages are kept for %1$s, but this site stores them for %2$s: %3$s. You can also shorten that under Forms.', 'liteforge-site-tools' ), Scan::days( (int) $answer ), Scan::days( $days ), implode( ', ', array_column( $forms, 'title' ) ) ),
				$forms,
				array( 'keep_days' => (string) $days ),
				/* translators: %s: period, such as 30 days. */
				sprintf( __( 'Change my answer to %s', 'liteforge-site-tools' ), Scan::days( $days ) )
			),
		);
	}

	/**
	 * Companies that receive data and the owner did not name.
	 *
	 * @param Scan $scan Scan.
	 * @return array<int, array<string, mixed>>
	 */
	private static function recipients( Scan $scan ): array {
		$answer = Answers::value( 'recipients' );
		if ( ! is_string( $answer ) ) {
			return array();
		}
		$own   = Scan::site_name();
		$found = array();
		foreach ( $scan->running_services() as $one ) {
			$found[ $one['data']['provider'] ][] = $one;
		}
		foreach ( $scan->findings( 'connect' ) as $one ) {
			$found[ $one['data']['name'] ][] = $one;
		}
		foreach ( $scan->findings( 'embed' ) as $one ) {
			$found[ $one['data']['provider'] ][] = $one;
		}
		$missing  = array_filter( $found, static fn( string $name ): bool => '' !== $name && $own !== $name && false === mb_stripos( $answer, $name ), ARRAY_FILTER_USE_KEY );
		$names    = array_keys( $missing );
		$findings = array_merge( array(), ...array_values( $missing ) );
		if ( ! $names ) {
			return array();
		}
		// “Nobody” would contradict the names, so it makes way for them. Any other answer is kept in full.
		$nobody = array( 'nobody', 'no one', 'none', mb_strtolower( __( 'nobody', 'liteforge-site-tools' ) ) );
		$start  = in_array( mb_strtolower( rtrim( $answer, ' .' ) ), $nobody, true ) ? '' : rtrim( $answer, " \n,;." ) . ', ';
		return array(
			self::make(
				'recipients',
				'recipients',
				/* translators: %s: names of companies. */
				sprintf( __( 'Your answer about who else receives data does not name: %s. This site sends them data, or visitors’ browsers do.', 'liteforge-site-tools' ), implode( ', ', $names ) ),
				$findings,
				array( 'recipients' => $start . implode( ', ', $names ) ),
				__( 'Add them to my answer', 'liteforge-site-tools' )
			),
		);
	}
}
