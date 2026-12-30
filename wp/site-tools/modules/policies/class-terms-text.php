<?php
/**
 * Terms of service.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Sentences of the terms of service.
 */
final class Terms_Text {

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
		$w      = $this->writer;
		$scan   = $w->scan;
		$sends  = $scan->findings( 'form' ) || $scan->findings( 'comments' ) || $scan->findings( 'uploads' );
		$others = array_column( $scan->findings( 'embed' ), 'title' );
		return array(
			'who'      => array(
				__( 'Who we are', 'liteforge-site-tools' ),
				/* translators: 1: address of the site, 2: name of the owner. */
				Markup::text( sprintf( __( 'The website %1$s is run by %2$s. In these terms “we” means them, and “you” means anyone who uses the site.', 'liteforge-site-tools' ), Writer::site(), $w->answer( 'owner' ) ) )
				. Markup::text( __( 'Address:', 'liteforge-site-tools' ), $w->answer( 'address' ) )
				. Markup::text( __( 'Contact:', 'liteforge-site-tools' ), $w->answer( 'contact' ) ),
			),
			'offer'    => array( __( 'What we offer', 'liteforge-site-tools' ), Markup::text( __( 'Through this site we offer:', 'liteforge-site-tools' ), $w->answer( 'offer' ) ) . $w->audience() ),
			'accounts' => array( __( 'Accounts', 'liteforge-site-tools' ), $this->accounts() ),
			'orders'   => array( __( 'Orders and payments', 'liteforge-site-tools' ), $this->orders() ),
			'yours'    => array( __( 'What you send us', 'liteforge-site-tools' ), $sends ? Markup::text( __( 'What you write or upload stays yours. Send only what you are allowed to share, and nothing that is unlawful, harmful or meant to break the site. We may remove it if it is.', 'liteforge-site-tools' ) ) : '' ),
			'ours'     => array( __( 'What is on this site', 'liteforge-site-tools' ), Markup::text( __( 'The text, pictures and design of this site belong to us or to people who let us use them. Ask us before you use them somewhere else.', 'liteforge-site-tools' ) ) ),
			/* translators: %s: names of websites. */
			'others'   => array( __( 'Other websites', 'liteforge-site-tools' ), $others ? Markup::text( sprintf( __( 'Some pages show content from: %s. Their own terms apply to it.', 'liteforge-site-tools' ), implode( ', ', $others ) ) ) : '' ),
			'service'  => array( __( 'If something is wrong', 'liteforge-site-tools' ), Markup::text( __( 'We try to keep the site correct and available, but mistakes and interruptions can happen. Tell us if you find one.', 'liteforge-site-tools' ) ) . Markup::text( Markup::open_item( __( 'what you are liable for and what not, ask a lawyer', 'liteforge-site-tools' ) ) ) ),
			'law'      => array( __( 'Which law applies', 'liteforge-site-tools' ), Markup::text( __( 'These terms follow the law of:', 'liteforge-site-tools' ), $w->answer( 'law' ) ) . Markup::text( __( 'If you are a consumer, rules that protect you where you live may apply as well.', 'liteforge-site-tools' ) ) ),
			'changes'  => array( __( 'Changes to these terms', 'liteforge-site-tools' ), Markup::text( __( 'We may change these terms. The current version is always on this page.', 'liteforge-site-tools' ) ) ),
		);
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
			: Markup::text( __( 'You can make an account. Keep your password to yourself, and tell us if you think someone else uses your account. We may close an account that is used against these terms.', 'liteforge-site-tools' ) );
	}

	/**
	 * Orders and refunds.
	 *
	 * @return string
	 */
	private function orders(): string {
		$answer = Answers::value( 'payments' );
		if ( 'no' === $answer ) {
			return '';
		}
		return null === $answer
			? Markup::text( $this->writer->answer( 'payments' ) )
			: Markup::text( __( 'Payments are handled by:', 'liteforge-site-tools' ), $this->writer->answer( 'payments_by' ) ) . Markup::text( __( 'Cancelling and refunds:', 'liteforge-site-tools' ), $this->writer->answer( 'refunds' ) );
	}
}
