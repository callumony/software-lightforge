<?php
/**
 * Signed form tokens.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Records, without cookies or sessions, that this site showed a form, where, and when.
 *
 * There are two kinds. A "page" token is printed in the HTML. A full-page cache may give the same one to many visitors
 * for days, so it cannot be single use. A "live" token is fetched by the script when a visitor starts the form and can
 * be used once.
 */
final class Token {

	private const PAGE_AGE = 30 * DAY_IN_SECONDS;
	private const LIVE_AGE = DAY_IN_SECONDS;

	/**
	 * Creates a token.
	 *
	 * @param string $form_id    Form identifier.
	 * @param int    $post_id    Post holding the form, or 0.
	 * @param string $template   Block template identifier.
	 * @param bool   $is_private Whether the viewer was shown content that is not public.
	 * @param int    $page_id    Page being displayed, or 0.
	 * @param bool   $live       Whether the token is single use.
	 * @return string
	 */
	public static function issue( string $form_id, int $post_id, string $template, bool $is_private, int $page_id, bool $live ): string {
		$payload = self::encode(
			(string) wp_json_encode(
				array(
					'f' => $form_id,
					'p' => $post_id,
					't' => $template,
					'v' => (int) $is_private,
					'g' => $page_id,
					'l' => (int) $live,
					'i' => time(),
					'n' => bin2hex( random_bytes( 8 ) ),
				)
			)
		);
		return $payload . '.' . self::sign( $payload );
	}

	/**
	 * Reads a token this site signed.
	 *
	 * @param string $token Token from a request.
	 * @return array<string, mixed>|null Contents plus "expired", or null when the signature is wrong.
	 */
	public static function read( string $token ): ?array {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! hash_equals( self::sign( $parts[0] ), $parts[1] ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! is_array( $data ) ) {
			return null;
		}
		// Access to private content is granted for one day at most, whichever kind of token carries it.
		$data['expired'] = time() - $data['i'] > ( $data['l'] || $data['v'] ? self::LIVE_AGE : self::PAGE_AGE );
		return $data;
	}

	/**
	 * Claims a token for one delivery.
	 *
	 * A live token works once. A page token may be shared through a cache, so only a repeat of the same message from
	 * the same address within the hour is refused; different messages are limited by the throttle.
	 *
	 * @param array<string, mixed> $data        Token contents.
	 * @param string               $fingerprint Visitor address and message content.
	 * @return string|null Key for Counter::clear(), or null when already used.
	 */
	public static function claim( array $data, string $fingerprint ): ?string {
		$key = $data['l'] ? 'live|' . $data['n'] : 'page|' . $data['n'] . '|' . intdiv( time(), HOUR_IN_SECONDS ) . '|' . $fingerprint;
		$ttl = $data['l'] ? self::LIVE_AGE + HOUR_IN_SECONDS : HOUR_IN_SECONDS;
		return 1 === Counter::hit( $key, $ttl ) ? $key : null;
	}

	/**
	 * Signs a payload.
	 *
	 * @param string $payload Encoded payload.
	 * @return string
	 */
	private static function sign( string $payload ): string {
		return self::encode( hash_hmac( 'sha256', 'lfst_form|' . $payload, wp_salt( 'nonce' ), true ) );
	}

	/**
	 * URL-safe base64.
	 *
	 * @param string $data Data to encode.
	 * @return string
	 */
	private static function encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}
}
