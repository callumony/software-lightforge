<?php
/**
 * Mail records of the sender's domain.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the SPF, DKIM and DMARC records and explains them. Looks only at the domain of the saved From address.
 */
final class Dns {

	/**
	 * Reads and explains the records.
	 *
	 * @return array{domain: string, readable: bool, note: string, records: array<int, array{id: string, name: string, state: string, value: string[], text: string[]}>}
	 *         State is ok, warning, problem, missing or unknown.
	 */
	public static function report(): array {
		$settings = Mail::settings();
		$address  = '' === $settings['from_email'] ? Transport::wordpress_address() : $settings['from_email'];
		$domain   = strtolower( substr( $address, (int) strrpos( $address, '@' ) + 1 ) );
		$result   = array(
			'domain'   => $domain,
			'readable' => false,
			'note'     => '',
			'records'  => array(),
		);
		if ( ! Server::is_host( $domain ) || Server::is_ip( $domain ) || ! preg_match( '/\.(?!(?:test|local|localhost|invalid|example|internal)$)[a-z0-9-]+$/D', $domain ) ) {
			/* translators: %s: domain name. */
			$result['note'] = sprintf( __( '%s is not a public domain, so it has no mail records. Enter a From address with your own domain.', 'liteforge-site-tools' ), $domain );
			return $result;
		}
		$id       = Providers::identify( $settings['host'] );
		$provider = '' === $id ? null : Providers::all()[ $id ];
		$spf      = self::texts( $domain );
		$dmarc    = self::dmarc( $domain );
		if ( null === $spf && null === $dmarc ) {
			$result['note'] = __( 'This website’s server could not read DNS records. Some web hosts do not allow it. This says nothing about your records: look at them where your domain is managed, or use a DNS checker.', 'liteforge-site-tools' );
			return $result;
		}
		$result['readable'] = true;
		$result['records']  = array_merge( array( self::spf( $domain, $spf, $provider ) ), self::dkim( $domain, $settings['dkim_selector'], $provider ), array( $dmarc ?? self::unreadable( 'dmarc', "_dmarc.{$domain}" ) ) );
		return $result;
	}

	/**
	 * Reads the text records of a name.
	 *
	 * @param string $name Full name.
	 * @return string[]|null Null when the lookup failed, which is not the same as "no record".
	 */
	private static function texts( string $name ): ?array {
		/**
		 * Supplies text records from somewhere else, for servers that cannot read DNS themselves.
		 *
		 * @param string[]|null $records Text records, an empty array for "no record", or null to ask the server's own
		 *                               DNS.
		 * @param string        $name    Full name, such as _dmarc.example.com.
		 */
		$records = apply_filters( 'lfst_mail_dns_records', null, $name );
		if ( is_array( $records ) ) {
			return array_values( array_map( 'strval', $records ) );
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		$found = @dns_get_record( "{$name}.", DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup is shown on screen.
		return is_array( $found ) ? array_map( 'strval', array_column( $found, 'txt' ) ) : null;
	}

	/**
	 * Puts a result together.
	 *
	 * @param string   $id    Kind of record.
	 * @param string   $name  Full name.
	 * @param string   $state State.
	 * @param string[] $value Records found.
	 * @param string[] $text  Explanation.
	 * @return array{id: string, name: string, state: string, value: string[], text: string[]}
	 */
	private static function result( string $id, string $name, string $state, array $value, array $text ): array {
		$value = array_map( static fn( string $record ): string => mb_substr( sanitize_text_field( wp_scrub_utf8( $record ) ), 0, 600 ), $value );
		return array(
			'id'    => $id,
			'name'  => $name,
			'state' => $state,
			'value' => $value,
			'text'  => $text,
		);
	}

	/**
	 * Result for a record that could not be read.
	 *
	 * @param string $id   Kind of record.
	 * @param string $name Full name.
	 * @return array{id: string, name: string, state: string, value: string[], text: string[]}
	 */
	private static function unreadable( string $id, string $name ): array {
		return self::result( $id, $name, 'unknown', array(), array( __( 'This record could not be read just now, so nothing can be said about it. Try again later.', 'liteforge-site-tools' ) ) );
	}

	/**
	 * Explains the SPF record.
	 *
	 * @param string                    $domain   Domain.
	 * @param string[]|null             $texts    Text records of the domain.
	 * @param array<string, mixed>|null $provider Provider in use.
	 * @return array{id: string, name: string, state: string, value: string[], text: string[]}
	 */
	private static function spf( string $domain, ?array $texts, ?array $provider ): array {
		if ( null === $texts ) {
			return self::unreadable( 'spf', $domain );
		}
		$records = array_values( array_filter( $texts, static fn( string $text ): bool => (bool) preg_match( '/^v=spf1(?: |$)/i', $text ) ) );
		$include = $provider['spf'] ?? '';
		if ( ! $records ) {
			$text = array( __( 'There is no SPF record. It lists the servers that may send mail for your domain, and many receivers look for it.', 'liteforge-site-tools' ) );
			if ( '' !== $include ) {
				/* translators: 1: provider name, 2: record text. */
				$text[] = sprintf( __( 'For %1$s alone the record would be: %2$s. If other services also send mail for your domain, they must be in the same record.', 'liteforge-site-tools' ), $provider['name'], "v=spf1 include:{$include} ~all" );
			} elseif ( $provider ) {
				/* translators: %s: provider name. */
				$text[] = sprintf( __( '%s can send with its own return address, for which it has its own SPF record. Follow the DNS instructions in your account there.', 'liteforge-site-tools' ), $provider['name'] );
			} else {
				$text[] = __( 'Ask your mail provider which record to add.', 'liteforge-site-tools' );
			}
			return self::result( 'spf', $domain, 'missing', array(), $text );
		}
		if ( count( $records ) > 1 ) {
			return self::result( 'spf', $domain, 'problem', $records, array( __( 'There is more than one SPF record. Receivers then ignore all of them. Combine them into one that starts with v=spf1 and ends with one “all”.', 'liteforge-site-tools' ) ) );
		}
		$terms   = (array) preg_split( '/\s+/', strtolower( trim( $records[0] ) ) );
		$lookups = count( (array) preg_grep( '/^[+?~-]?(?:include:|exists:|a(?:$|[:\/])|mx(?:$|[:\/])|ptr(?:$|:))|^redirect=/', $terms ) );
		$ending  = array_values( (array) preg_grep( '/^[+?~-]?all$/', $terms ) )[0] ?? '';
		$onward  = (bool) preg_grep( '/^redirect=/', $terms );
		$state   = 'ok';
		$text    = array();
		switch ( $ending ) {
			case '-all':
				$text[] = __( 'Only the listed servers may send mail for your domain. Receivers are asked to refuse mail from others.', 'liteforge-site-tools' );
				break;
			case '~all':
				$text[] = __( 'The listed servers may send mail for your domain. Mail from others should be treated with suspicion.', 'liteforge-site-tools' );
				break;
			case '?all':
				$state  = 'warning';
				$text[] = __( 'The record lists servers but says nothing about others, so it protects little. End it with ~all when the list is complete.', 'liteforge-site-tools' );
				break;
			case 'all':
			case '+all':
				$state  = 'problem';
				$text[] = __( 'The record allows every server in the world to send mail for your domain. Replace its ending with ~all.', 'liteforge-site-tools' );
				break;
			default:
				if ( $onward ) {
					$text[] = __( 'The record refers to the record of another domain, which was not looked at.', 'liteforge-site-tools' );
				} else {
					$state  = 'warning';
					$text[] = __( 'The record has no ending such as ~all, so it says nothing about servers that are not listed.', 'liteforge-site-tools' );
				}
		}
		if ( $lookups > 10 ) {
			$state  = 'problem';
			$text[] = __( 'The record needs more than 10 further lookups. Receivers stop at 10 and then treat it as broken. Remove services you no longer use.', 'liteforge-site-tools' );
		}
		if ( '' !== $include && ! preg_grep( '/^\+?include:' . preg_quote( $include, '/' ) . '$/', $terms ) ) {
			$state = 'problem' === $state ? $state : 'warning';
			/* translators: 1: record part, 2: provider name. */
			$text[] = sprintf( __( 'It does not contain %1$s, which %2$s asks for. Unless another part of the record already covers it, add it before the ending.', 'liteforge-site-tools' ), "include:{$include}", $provider['name'] );
		} elseif ( '' === $include ) {
			$text[] = $provider
				/* translators: %s: provider name. */
				? sprintf( __( 'Whether %s has to be in this record depends on how it was set up there. Its DNS instructions say so.', 'liteforge-site-tools' ), $provider['name'] )
				: __( 'Check with your mail provider that its servers are listed. This screen cannot tell.', 'liteforge-site-tools' );
		}
		return self::result( 'spf', $domain, $state, $records, $text );
	}

	/**
	 * Explains the DKIM records.
	 *
	 * @param string                    $domain   Domain.
	 * @param string                    $selector Selector the owner entered, or an empty string.
	 * @param array<string, mixed>|null $provider Provider in use.
	 * @return array<int, array{id: string, name: string, state: string, value: string[], text: string[]}>
	 */
	private static function dkim( string $domain, string $selector, ?array $provider ): array {
		$selectors = '' === $selector ? ( $provider['selectors'] ?? array() ) : array( $selector );
		if ( ! $selectors ) {
			return array( self::result( 'dkim', "…._domainkey.{$domain}", 'unknown', array(), array( __( 'A DKIM record can only be found by its selector, and yours is not known. Your provider’s DNS instructions show it: it is the word before ._domainkey. Enter it below to check the record.', 'liteforge-site-tools' ) ) ) );
		}
		$found   = array();
		$missing = 0;
		foreach ( $selectors as $name ) {
			$name  = strtolower( $name ) . "._domainkey.{$domain}";
			$texts = self::texts( $name );
			if ( null === $texts ) {
				$found[] = self::unreadable( 'dkim', $name );
				continue;
			}
			$records = array_values( array_filter( $texts, static fn( string $text ): bool => (bool) preg_match( '/(?:^|;)\s*(?:v\s*=\s*DKIM1|p\s*=)/i', $text ) ) );
			if ( ! $records ) {
				++$missing;
				$found[] = self::result( 'dkim', $name, 'missing', array(), array( __( 'There is no DKIM record with this name. Without DKIM, receivers cannot check that a message really comes from your domain. Your provider shows the record to add.', 'liteforge-site-tools' ) ) );
			} elseif ( ! preg_match( '/(?:^|;)\s*p\s*=\s*[a-z0-9+\/]/i', $records[0] ) ) {
				$found[] = self::result( 'dkim', $name, 'problem', $records, array( __( 'The record contains no key, which means that this key has been withdrawn. Copy the record from your provider again.', 'liteforge-site-tools' ) ) );
			} else {
				$found[] = self::result( 'dkim', $name, 'ok', $records, array( __( 'A key is published. Whether your provider signs messages with it can only be seen in a message that has arrived.', 'liteforge-site-tools' ) ) );
			}
		}
		if ( '' === $selector && count( $selectors ) === $missing ) {
			// The usual names are a guess, so nothing found is not proof that nothing is there.
			return array( self::result( 'dkim', implode( ', ', array_column( $found, 'name' ) ), 'unknown', array(), array( __( 'No DKIM record was found under your provider’s usual names. It may have another name. Your provider’s DNS instructions show it: enter the word before ._domainkey below.', 'liteforge-site-tools' ) ) ) );
		}
		return $found;
	}

	/**
	 * Finds and explains the DMARC record. Without one of its own, a domain follows that of the domain above it.
	 *
	 * @param string $domain Domain.
	 * @return array{id: string, name: string, state: string, value: string[], text: string[]}|null Null when it could
	 *                                                                                              not be read.
	 */
	private static function dmarc( string $domain ): ?array {
		$labels = explode( '.', $domain );
		$steps  = min( 4, count( $labels ) - 1 );
		for ( $i = 0; $i < $steps; $i++ ) {
			$name  = '_dmarc.' . implode( '.', array_slice( $labels, $i ) );
			$texts = self::texts( $name );
			if ( null === $texts ) {
				return null;
			}
			$records = array_values( array_filter( $texts, static fn( string $text ): bool => (bool) preg_match( '/^v\s*=\s*DMARC1\s*(?:;|$)/', $text ) ) );
			if ( $records ) {
				return self::dmarc_policy( $name, $records, $i > 0 );
			}
		}
		return self::result( 'dmarc', "_dmarc.{$domain}", 'missing', array(), array( __( 'There is no DMARC record. It tells receivers what to do with mail that only pretends to come from your domain. Large providers such as Gmail and Yahoo expect one from senders of many messages.', 'liteforge-site-tools' ), __( 'A careful start is v=DMARC1; p=none. It changes nothing about delivery.', 'liteforge-site-tools' ) ) );
	}

	/**
	 * Explains a DMARC policy.
	 *
	 * @param string   $name      Name of the record.
	 * @param string[] $records   Records found.
	 * @param bool     $inherited Whether it belongs to a domain above the sender's.
	 * @return array{id: string, name: string, state: string, value: string[], text: string[]}
	 */
	private static function dmarc_policy( string $name, array $records, bool $inherited ): array {
		if ( count( $records ) > 1 ) {
			return self::result( 'dmarc', $name, 'problem', $records, array( __( 'There is more than one DMARC record. Receivers then ignore all of them. Keep one.', 'liteforge-site-tools' ) ) );
		}
		$tags = array();
		foreach ( explode( ';', $records[0] ) as $part ) {
			$pair                                   = explode( '=', $part, 2 );
			$tags[ strtolower( trim( $pair[0] ) ) ] = strtolower( trim( $pair[1] ?? '' ) );
		}
		$text   = $inherited ? array( __( 'This record belongs to the main domain and also covers yours.', 'liteforge-site-tools' ) ) : array();
		$policy = $inherited && isset( $tags['sp'] ) ? $tags['sp'] : ( $tags['p'] ?? '' );
		$state  = 'ok';
		switch ( $policy ) {
			case 'reject':
				$text[] = __( 'Receivers are asked to refuse messages that fail the check. A message passes when SPF or DKIM matches your domain, so make sure one of them does before you rely on this.', 'liteforge-site-tools' );
				break;
			case 'quarantine':
				$text[] = __( 'Receivers are asked to put messages that fail the check in the spam folder. A message passes when SPF or DKIM matches your domain.', 'liteforge-site-tools' );
				break;
			case 'none':
				$text[] = __( 'Receivers only watch and report. That is a good start, but it does not stop others from using your domain.', 'liteforge-site-tools' );
				break;
			default:
				$state  = 'problem';
				$text[] = __( 'The record has no valid policy. It needs p=none, p=quarantine or p=reject.', 'liteforge-site-tools' );
		}
		if ( 'none' === $policy && empty( $tags['rua'] ) ) {
			$text[] = __( 'It has no address for reports (rua), so you will not learn who uses your domain.', 'liteforge-site-tools' );
		}
		return self::result( 'dmarc', $name, $state, $records, $text );
	}
}
