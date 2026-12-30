<?php
/**
 * Privacy policy.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

use Liteforge\SiteTools\Forms\Forms_Module;

defined( 'ABSPATH' ) || exit;

/**
 * Sentences of the privacy policy.
 */
final class Privacy_Text {

	/**
	 * Creates the text.
	 *
	 * @param Writer $writer Answers and scan.
	 */
	public function __construct( private Writer $writer ) {}

	/**
	 * Sections by identifier: heading and block markup.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function sections(): array {
		return array(
			'who'        => array( __( 'Who we are', 'liteforge-site-tools' ), $this->who() ),
			'people'     => array( __( 'Who this site is for', 'liteforge-site-tools' ), $this->people() ),
			'collect'    => array( __( 'What we collect', 'liteforge-site-tools' ), $this->collect() ),
			'why'        => array( __( 'Why we use it', 'liteforge-site-tools' ), Markup::bullets( $this->writer->answers( 'purposes' ) ) ),
			'newsletter' => array( __( 'Newsletter', 'liteforge-site-tools' ), $this->newsletter() ),
			'accounts'   => array( __( 'Accounts', 'liteforge-site-tools' ), $this->accounts() ),
			'payments'   => array( __( 'Payments', 'liteforge-site-tools' ), $this->payments() ),
			'share'      => array( __( 'Who else receives it', 'liteforge-site-tools' ), $this->share() ),
			'embeds'     => array( __( 'Content from other websites', 'liteforge-site-tools' ), $this->embeds() ),
			'keep'       => array( __( 'How long we keep it', 'liteforge-site-tools' ), $this->keep() ),
			'cookies'    => array( __( 'Cookies', 'liteforge-site-tools' ), Markup::text( __( 'Our cookie policy lists the cookies on this site and what they are for.', 'liteforge-site-tools' ) ) ),
			'rights'     => array( __( 'Your choices', 'liteforge-site-tools' ), $this->rights() ),
			'changes'    => array( __( 'Changes to this policy', 'liteforge-site-tools' ), Markup::text( __( 'We update this policy when the site changes. The current version is always on this page.', 'liteforge-site-tools' ) ) ),
		);
	}

	/**
	 * Owner, address and contact.
	 *
	 * @return string
	 */
	private function who(): string {
		$w = $this->writer;
		/* translators: 1: address of the site, 2: name of the owner. */
		return Markup::text( sprintf( __( 'The website %1$s is run by %2$s. In this policy “we” means them.', 'liteforge-site-tools' ), Writer::site(), $w->answer( 'owner' ) ) )
			. Markup::text( __( 'Address:', 'liteforge-site-tools' ), $w->answer( 'address' ) )
			. Markup::text( __( 'Contact for questions about your data:', 'liteforge-site-tools' ), $w->answer( 'contact' ) )
			. Markup::text( __( 'Country we work from:', 'liteforge-site-tools' ), $w->answer( 'based' ) );
	}

	/**
	 * Audience and countries.
	 *
	 * @return string
	 */
	private function people(): string {
		return $this->writer->audience() . Markup::text( __( 'It is meant for people in:', 'liteforge-site-tools' ), $this->writer->answer( 'countries' ) );
	}

	/**
	 * Forms, comments and what the server sees.
	 *
	 * @return string
	 */
	private function collect(): string {
		$scan  = $this->writer->scan;
		$out   = array( 'none' ) === Answers::value( 'collected' )
			? Markup::text( __( 'We do not ask for personal data ourselves.', 'liteforge-site-tools' ) )
			: Markup::text( __( 'Depending on what you do here, we collect:', 'liteforge-site-tools' ) ) . Markup::bullets( $this->writer->answers( 'collected' ) );
		$forms = $scan->findings( 'form' );
		if ( $forms ) {
			$rows = array();
			foreach ( $forms as $form ) {
				$data   = $form['data'];
				$labels = array_column( $data['fields'], 'label' );
				$rows[] = array(
					$form['title'],
					$labels ? implode( ', ', $labels ) : Markup::open_item( __( 'what this form asks for', 'liteforge-site-tools' ) ),
					$this->fate( $data ),
				);
			}
			$out .= Markup::subheading( __( 'Forms on this site', 'liteforge-site-tools' ) )
				. Markup::table( array( __( 'Form', 'liteforge-site-tools' ), __( 'What it asks for', 'liteforge-site-tools' ), __( 'What happens to it', 'liteforge-site-tools' ) ), $rows );
			if ( array_filter( $forms, static fn( array $form ): bool => isset( $form['data']['form'] ) ) ) {
				$minutes = (int) Forms_Module::settings()['throttleMinutes'];
				/* translators: %d: number of minutes. */
				$out .= Markup::text( sprintf( _n( 'To stop abuse, the site remembers a scrambled form of your network address for about %d minute after you send a form.', 'To stop abuse, the site remembers a scrambled form of your network address for about %d minutes after you send a form.', $minutes, 'liteforge-site-tools' ), $minutes ) );
			}
		}
		foreach ( $scan->findings( 'comments' ) as $comments ) {
			$out .= Markup::subheading( __( 'Comments', 'liteforge-site-tools' ) ) . Markup::text(
				__( 'If you leave a comment, we store what you enter, your network address and the name of your browser.', 'liteforge-site-tools' ),
				__( 'Your name and comment are public.', 'liteforge-site-tools' ),
				$comments['data']['avatars'] ? __( 'A scrambled form of your email address is sent to Gravatar, a service of Automattic, to look for your picture.', 'liteforge-site-tools' ) : '',
				$comments['data']['akismet'] ? __( 'Comments are sent to Akismet, a service of Automattic, to check them for spam.', 'liteforge-site-tools' ) : ''
			);
		}
		return $out . Markup::subheading( __( 'When you visit', 'liteforge-site-tools' ) ) . Markup::text( __( 'The server that delivers this site receives your network address, the page you ask for and the name of your browser. Without them it cannot answer.', 'liteforge-site-tools' ) );
	}

	/**
	 * What happens to the answers of a form.
	 *
	 * @param array<string, mixed> $form Data of the finding.
	 * @return string
	 */
	private function fate( array $form ): string {
		$parts = array();
		if ( ! empty( $form['target'] ) ) {
			/* translators: %s: address of a website. */
			$parts[] = sprintf( __( 'Goes straight to %s.', 'liteforge-site-tools' ), $form['target'] );
		} elseif ( null === $form['stored'] ) {
			$parts[] = Markup::open_item( __( 'whether answers are stored, and for how long', 'liteforge-site-tools' ) );
		} elseif ( $form['stored'] ) {
			/* translators: %s: period, such as 30 days. */
			$parts[] = sprintf( __( 'Sent to us by email and stored on this site for %s.', 'liteforge-site-tools' ), Scan::days( $form['days'] ) );
		} else {
			$parts[] = __( 'Sent to us by email. Not stored on this site.', 'liteforge-site-tools' );
		}
		if ( $form['sent_to'] ) {
			/* translators: %s: names of companies. */
			$parts[] = sprintf( __( 'Passed on to %s.', 'liteforge-site-tools' ), implode( ', ', array_unique( $form['sent_to'] ) ) );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Newsletter, when there is one or nobody knows.
	 *
	 * @return string
	 */
	private function newsletter(): string {
		$answer = Answers::value( 'newsletter' );
		if ( 'no' === $answer ) {
			return '';
		}
		if ( null === $answer ) {
			return Markup::text( $this->writer->answer( 'newsletter' ) );
		}
		/* translators: 1: name of a service, 2: contact. */
		return Markup::text( __( 'If you sign up for our newsletter, we use your email address to send it.', 'liteforge-site-tools' ), sprintf( __( 'It is sent with: %1$s. To stop it, write to us: %2$s', 'liteforge-site-tools' ), $this->writer->answer( 'newsletter_by' ), $this->writer->answer( 'contact' ) ) );
	}

	/**
	 * Accounts.
	 *
	 * @return string
	 */
	private function accounts(): string {
		$answer = Answers::value( 'accounts' );
		if ( 'no' === $answer ) {
			return '';
		}
		return null === $answer
			? Markup::text( $this->writer->answer( 'accounts' ) )
			: Markup::text( __( 'If you make an account, we store your user name, your email address and what you add to your profile. Ask us if you want the account deleted.', 'liteforge-site-tools' ) );
	}

	/**
	 * Payments.
	 *
	 * @return string
	 */
	private function payments(): string {
		$answer = Answers::value( 'payments' );
		if ( 'no' === $answer ) {
			return '';
		}
		return null === $answer
			? Markup::text( $this->writer->answer( 'payments' ) )
			/* translators: %s: name of a payment service. */
			: Markup::text( __( 'If you order or pay here, we use your details to handle the order.', 'liteforge-site-tools' ), sprintf( __( 'Payments are handled by: %s', 'liteforge-site-tools' ), $this->writer->answer( 'payments_by' ) ) );
	}

	/**
	 * Hosting, services and other recipients.
	 *
	 * @return string
	 */
	private function share(): string {
		$scan = $this->writer->scan;
		$rows = array();
		foreach ( $scan->running_services() as $service ) {
			$data = $service['data'];
			if ( Scan::site_name() !== $data['provider'] ) {
				$rows[] = array( $data['name'], '' === $data['provider'] ? Markup::open_item( __( 'the company behind it', 'liteforge-site-tools' ) ) : $data['provider'], '' === $data['purpose'] ? Markup::open_item( __( 'what it is for', 'liteforge-site-tools' ) ) : $data['purpose'] );
			}
		}
		foreach ( $scan->findings( 'connect' ) as $connection ) {
			$rows[] = array( $connection['title'], $connection['data']['name'], implode( ' ', $connection['facts'] ) );
		}
		return Markup::text( __( 'Hosting and server logs:', 'liteforge-site-tools' ), $this->writer->answer( 'hosting' ) )
			. Markup::text( __( 'Others who receive data from us:', 'liteforge-site-tools' ), $this->writer->answer( 'recipients' ) )
			. ( $rows ? Markup::subheading( __( 'Services this site uses', 'liteforge-site-tools' ) ) . Markup::table( array( __( 'Service', 'liteforge-site-tools' ), __( 'Company', 'liteforge-site-tools' ), __( 'What for', 'liteforge-site-tools' ) ), $rows ) : '' );
	}

	/**
	 * Embeds.
	 *
	 * @return string
	 */
	private function embeds(): string {
		$items = array();
		foreach ( $this->writer->scan->findings( 'embed' ) as $embed ) {
			$name     = $embed['data']['name'];
			$provider = $embed['data']['provider'];
			/* translators: 1: name of a service, such as YouTube, 2: company. */
			$items[] = $name === $provider ? $name : sprintf( __( '%1$s, from %2$s', 'liteforge-site-tools' ), $name, $provider );
		}
		return $items ? Markup::text( __( 'Some pages show content that comes from other websites. When it loads, your browser contacts them. They receive your network address, can see which page you are on, and may set cookies of their own.', 'liteforge-site-tools' ) ) . Markup::bullets( $items ) . Markup::text( __( 'Their own privacy policies apply to that.', 'liteforge-site-tools' ) ) : '';
	}

	/**
	 * Retention.
	 *
	 * @return string
	 */
	private function keep(): string {
		$days  = Answers::value( 'keep_days' );
		$items = array(
			__( 'Messages you send us:', 'liteforge-site-tools' ) . ' ' . ( null === $days ? $this->writer->answer( 'keep_days' ) : Scan::days( (int) $days ) ),
			__( 'Everything else:', 'liteforge-site-tools' ) . ' ' . $this->writer->answer( 'keep_other' ),
		);
		$scan  = $this->writer->scan;
		if ( $scan->findings( 'comments' ) ) {
			$items[] = __( 'Comments: until you or we delete them.', 'liteforge-site-tools' );
		}
		foreach ( $scan->findings( 'mail_log' ) as $log ) {
			if ( isset( $log['data']['days'] ) ) {
				/* translators: %s: period, such as 30 days. */
				$items[] = sprintf( __( 'A record that we sent you an email, with the subject and a shortened form of your address: %s', 'liteforge-site-tools' ), Scan::days( $log['data']['days'] ) );
			}
		}
		return Markup::bullets( $items );
	}

	/**
	 * What people can ask for.
	 *
	 * @return string
	 */
	private function rights(): string {
		return Markup::text( __( 'You can ask us which data we have about you, ask for a copy, and ask us to correct or delete it.', 'liteforge-site-tools' ), __( 'Write to us:', 'liteforge-site-tools' ), $this->writer->answer( 'contact' ) )
			. Markup::text( __( 'The law where you live may give you more rights, such as objecting to a use of your data or complaining to an authority.', 'liteforge-site-tools' ) );
	}
}
