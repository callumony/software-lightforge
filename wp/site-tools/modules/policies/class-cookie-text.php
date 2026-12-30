<?php
/**
 * Cookie policy.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

use Liteforge\SiteTools\Consent\Consent;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sentences of the cookie policy.
 */
final class Cookie_Text {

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
			'what'    => array( __( 'What cookies are', 'liteforge-site-tools' ), Markup::text( __( 'Cookies are small pieces of text that a website keeps in your browser. This page lists the ones on this site.', 'liteforge-site-tools' ) ) ),
			'list'    => array( __( 'Cookies on this site', 'liteforge-site-tools' ), $this->cookies() ),
			'embeds'  => array( __( 'Cookies from other websites', 'liteforge-site-tools' ), $this->embeds() ),
			'choices' => array( __( 'Your choices', 'liteforge-site-tools' ), $this->choices() ),
			/* translators: 1: address of the site, 2: name of the owner. */
			'who'     => array( __( 'Who to ask', 'liteforge-site-tools' ), Markup::text( sprintf( __( 'The website %1$s is run by %2$s.', 'liteforge-site-tools' ), Writer::site(), $this->writer->answer( 'owner' ) ), __( 'Contact:', 'liteforge-site-tools' ), $this->writer->answer( 'contact' ) ) ),
		);
	}

	/**
	 * A table for each category.
	 *
	 * @return string
	 */
	private function cookies(): string {
		$names  = array(
			'necessary'  => __( 'Necessary', 'liteforge-site-tools' ),
			'functional' => __( 'Functional', 'liteforge-site-tools' ),
			'analytics'  => __( 'Analytics', 'liteforge-site-tools' ),
			'marketing'  => __( 'Marketing', 'liteforge-site-tools' ),
		);
		$tables = array();
		foreach ( $this->writer->scan->running_services() as $service ) {
			$data = $service['data'];
			// The site's own services without cookies have nothing to list. For others the owner has to find out.
			if ( ! $data['cookies'] && 'necessary' === $data['category'] ) {
				continue;
			}
			$tables[ $data['category'] ][] = array(
				$data['cookies'] ? implode( ', ', $data['cookies'] ) : Markup::open_item( __( 'its cookies', 'liteforge-site-tools' ) ),
				'' === $data['provider'] || $data['provider'] === $data['name'] ? $data['name'] : $data['name'] . ' (' . $data['provider'] . ')',
				'' === $data['purpose'] ? Markup::open_item( __( 'what it is for', 'liteforge-site-tools' ) ) : $data['purpose'],
				'' === $data['duration'] ? Markup::open_item( __( 'how long it stays', 'liteforge-site-tools' ) ) : $data['duration'],
			);
		}
		$out = '';
		foreach ( $names as $category => $name ) {
			if ( isset( $tables[ $category ] ) ) {
				$out .= Markup::subheading( $name ) . Markup::table( array( __( 'Cookies', 'liteforge-site-tools' ), __( 'Set by', 'liteforge-site-tools' ), __( 'What for', 'liteforge-site-tools' ), __( 'How long', 'liteforge-site-tools' ) ), $tables[ $category ] );
			}
		}
		$plugins = array_merge( $this->writer->scan->findings( 'plugin' ), $this->writer->scan->findings( 'shop' ) );
		if ( $plugins ) {
			/* translators: %s: names of plugins. */
			$out .= Markup::text( Markup::open_item( sprintf( __( 'cookies set by %s, if any', 'liteforge-site-tools' ), implode( ', ', array_column( $plugins, 'title' ) ) ) ) );
		}
		if ( null === Answers::value( 'tracking' ) ) {
			$out .= Markup::text( $this->writer->answer( 'tracking' ) );
		}
		return $out . Markup::text( __( 'A * stands for a part of the name that differs.', 'liteforge-site-tools' ) );
	}

	/**
	 * Embeds.
	 *
	 * @return string
	 */
	private function embeds(): string {
		$names = array_column( $this->writer->scan->findings( 'embed' ), 'title' );
		return $names ? Markup::text( __( 'Some pages show content from these websites, which may set cookies of their own when it loads:', 'liteforge-site-tools' ) ) . Markup::bullets( $names ) . Markup::text( __( 'We do not control those cookies. Their own policies describe them.', 'liteforge-site-tools' ) ) : '';
	}

	/**
	 * What visitors are asked, as the Consent feature is set now.
	 *
	 * @return string
	 */
	private function choices(): string {
		$consent  = Plugin::module( 'consent' );
		$view     = $consent instanceof Consent ? $consent->view() : '';
		$services = $this->writer->scan->running_services();
		$optional = array_filter( $services, static fn( array $one ): bool => 'necessary' !== $one['data']['category'] );
		$early    = array_unique( array_column( array_filter( $services, static fn( array $one ): bool => $one['data']['before'] ), 'title' ) );
		$out      = '';
		if ( 'consent' === $view && $consent instanceof Consent ) {
			$out .= Markup::text(
				__( 'On your first visit we ask which optional services you allow.', 'liteforge-site-tools' ),
				$early
					/* translators: %s: names of services. */
					? sprintf( __( 'Until you choose, optional cookies stay off, but %s already receives a request from your browser.', 'liteforge-site-tools' ), implode( ', ', $early ) )
					: __( 'Until you choose, they stay off.', 'liteforge-site-tools' ),
				Settings::get( $consent )['footer_link']
					/* translators: %s: text of a button on the site. */
					? sprintf( __( 'You can change your choice at any time with “%s” at the end of every page.', 'liteforge-site-tools' ), $consent->text( 'reopen_label' ) )
					: Markup::open_item( __( 'where visitors can change their choice', 'liteforge-site-tools' ) )
			);
		} elseif ( $optional ) {
			$out .= Markup::text( Markup::open_item( __( 'how visitors can refuse optional cookies, because the site does not ask them', 'liteforge-site-tools' ) ) );
		} elseif ( 'notice' === $view ) {
			$out .= Markup::text( __( 'We show a notice about cookies. Closing it changes nothing about them.', 'liteforge-site-tools' ) );
		}
		return $out . Markup::text( __( 'You can also delete or block cookies in the settings of your browser. Parts of the site, such as signing in, may then stop working.', 'liteforge-site-tools' ) );
	}
}
