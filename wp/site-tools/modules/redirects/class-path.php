<?php
/**
 * Addresses.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Converts addresses between the form visitors request, the form that is stored and the form that is sent back.
 *
 * Stored paths are relative to the home address, start with a slash and are readable UTF-8. Characters that would
 * change the meaning of an address, such as an encoded slash or line break, stay percent-encoded.
 */
final class Path {

	private const MAX_REQUEST = 4096;

	/**
	 * Home address without a trailing slash. Read from the option because translation plugins filter home_url().
	 *
	 * @return string
	 */
	public static function base(): string {
		return untrailingslashit( set_url_scheme( (string) get_option( 'home' ) ) );
	}

	/**
	 * Path of the home address in stored form, or an empty string when the site is at the root of its host.
	 *
	 * @return string
	 */
	public static function home(): string {
		return rtrim( self::canonical( (string) wp_parse_url( self::base(), PHP_URL_PATH ) ), '/' );
	}

	/**
	 * Converts a path to its stored form. Two spellings of the same path give the same result.
	 *
	 * @param string $path Path without query or fragment.
	 * @return string
	 */
	public static function canonical( string $path ): string {
		$path = (string) preg_replace_callback(
			'/%([0-9a-f]{2})|[%\\\\\x00-\x1F\x7F]/i',
			static function ( array $m ): string {
				$char = isset( $m[1] ) ? chr( (int) hexdec( $m[1] ) ) : $m[0];
				return preg_match( '/[\x00-\x1F\x7F%\/\\\\?#]/', $char ) ? rawurlencode( $char ) : $char;
			},
			$path
		);
		if ( preg_match( '//u', $path ) ) {
			// Invisible formatting characters could disguise an address in the rule list.
			$path = (string) preg_replace_callback( '/[\x{80}-\x{9F}\p{Cf}\p{Zl}\p{Zp}]/u', static fn( array $m ): string => rawurlencode( $m[0] ), $path );
		} else {
			$path = (string) preg_replace_callback( '/[\x80-\xFF]/', static fn( array $m ): string => rawurlencode( $m[0] ), $path );
		}
		return '/' . ltrim( (string) preg_replace( '#/{2,}#', '/', $path ), '/' );
	}

	/**
	 * Lower-cases text one character at a time, so positions stay the same.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	public static function fold( string $text ): string {
		return function_exists( 'mb_convert_case' ) ? mb_convert_case( $text, MB_CASE_LOWER_SIMPLE, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Removes trailing slashes, except from the home page.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function slashless( string $path ): string {
		$path = rtrim( $path, '/' );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Encodes a stored path for use in an address.
	 *
	 * @param string $path Path in stored form.
	 * @return string
	 */
	public static function encode( string $path ): string {
		return (string) preg_replace_callback( '/[^A-Za-z0-9\-._~!*(),;:@&=+\/%]/', static fn( array $m ): string => rawurlencode( $m[0] ), $path );
	}

	/**
	 * Encodes only characters that are never valid in an address. Used for text the owner typed as an address.
	 *
	 * @param string $text Query, fragment or external path.
	 * @return string
	 */
	public static function encode_loose( string $text ): string {
		$text = (string) preg_replace( '/%(?![0-9A-Fa-f]{2})/', '%25', $text );
		return (string) preg_replace_callback( '/[^A-Za-z0-9\-._~!*(),;:@&=+\/%?\[\]#$]/', static fn( array $m ): string => rawurlencode( $m[0] ), $text );
	}

	/**
	 * Encodes captured text for use as one query value.
	 *
	 * @param string $text Text in stored form.
	 * @return string
	 */
	public static function encode_value( string $text ): string {
		return (string) preg_replace_callback( '/[^A-Za-z0-9\-._~%]/', static fn( array $m ): string => rawurlencode( $m[0] ), $text );
	}

	/**
	 * Splits an address without scheme and host into path, query and fragment.
	 *
	 * @param string $address Address.
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function split( string $address ): array {
		$fragment = explode( '#', $address, 2 );
		$query    = explode( '?', $fragment[0], 2 );
		return array( $query[0], $query[1] ?? '', $fragment[1] ?? '' );
	}

	/**
	 * Removes the home path from the start of a full path.
	 *
	 * @param string $path Path in stored form.
	 * @return string|null Relative path, or null when the path is outside this site.
	 */
	public static function relative( string $path ): ?string {
		$home = self::home();
		if ( '' === $home ) {
			return $path;
		}
		if ( 0 !== strncasecmp( $path . '/', $home . '/', strlen( $home ) + 1 ) ) {
			return null;
		}
		return '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
	}

	/**
	 * Form of a stored address that gives the same address when it is entered again.
	 *
	 * In a site at /blog, the stored path /blog/a means /blog/blog/a. Shown as a path it would be read as /blog/a.
	 *
	 * @param string $address Stored address.
	 * @return string
	 */
	public static function shown( string $address ): string {
		return '' !== self::home() && str_starts_with( $address, '/' ) && null !== self::relative( self::split( $address )[0] ) ? self::base() . $address : $address;
	}

	/**
	 * Full address for a stored path.
	 *
	 * @param string $path  Path in stored form.
	 * @param string $query Encoded query without question mark.
	 * @return string
	 */
	public static function url( string $path, string $query = '' ): string {
		return self::base() . self::encode( $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Splits a full address on this site. The www prefix is optional, as it is in WordPress.
	 *
	 * @param string $url Address.
	 * @return array{path: string, query: string, fragment: string}|null Null when the address is on another site.
	 */
	public static function local( string $url ): ?array {
		if ( ! preg_match( '#^https?://([^/?\#]*)(.*)$#is', $url, $m ) ) {
			return null;
		}
		$host = static fn( string $name ): string => (string) preg_replace( array( '/^www\./', '/:(?:80|443)$/' ), '', strtolower( $name ) );
		preg_match( '#^https?://([^/?\#]*)#i', self::base(), $own );
		if ( $host( $m[1] ) !== $host( $own[1] ?? '' ) ) {
			return null;
		}
		list( $path, $query, $fragment ) = self::split( $m[2] );
		$path                            = self::relative( self::canonical( $path ) );
		return null === $path ? null : array(
			'path'     => $path,
			'query'    => $query,
			'fragment' => $fragment,
		);
	}

	/**
	 * Path and query of the current request.
	 *
	 * @return array{path: string, query: string}|null Null when the request cannot be matched safely.
	 */
	public static function request(): ?array {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned by canonical().
		if ( strlen( $uri ) > self::MAX_REQUEST ) {
			return null;
		}
		$uri                 = (string) preg_replace( '#^https?://[^/?\#]*#i', '', $uri );
		list( $path, $query ) = self::split( $uri );
		$path                = self::relative( self::canonical( $path ) );
		if ( null === $path || self::has_dots( $path ) ) {
			return null;
		}
		return array(
			'path'  => $path,
			'query' => $query,
		);
	}

	/**
	 * Whether a path contains . or .. segments.
	 *
	 * @param string $path Path in stored form.
	 * @return bool
	 */
	public static function has_dots( string $path ): bool {
		return (bool) preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $path );
	}

	/**
	 * Splits a query into encoded pairs. Longer queries than any real page uses are cut off.
	 *
	 * @param string $query Query without question mark.
	 * @return string[]
	 */
	public static function pairs( string $query ): array {
		return array_slice( array_values( array_filter( explode( '&', $query ), static fn( string $pair ): bool => '' !== $pair ) ), 0, 50 );
	}

	/**
	 * Splits a query into decoded pairs.
	 *
	 * @param string $query Query without question mark.
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function params( string $query ): array {
		$pairs = array();
		foreach ( self::pairs( $query ) as $pair ) {
			$pair    = explode( '=', $pair, 2 );
			$pairs[] = array( urldecode( $pair[0] ), urldecode( $pair[1] ?? '' ) );
		}
		return $pairs;
	}

	/**
	 * Whether a path belongs to WordPress itself and must never be redirected.
	 *
	 * @param string $path Path in stored form.
	 * @return bool
	 */
	public static function is_protected( string $path ): bool {
		$names = array( '/' . trim( rest_get_url_prefix(), '/' ), '/wp-admin', '/wp-login.php', '/wp-cron.php', '/xmlrpc.php', '/wp-signup.php', '/wp-activate.php', '/wp-comments-post.php', '/wp-trackback.php' );
		// WordPress may live in its own directory below the home address, and a plugin may move the login page.
		foreach ( array( site_url( '/' ), wp_login_url() ) as $i => $url ) {
			$own = self::local( $url );
			if ( null === $own || '/' === $own['path'] ) {
				continue;
			}
			$own = self::slashless( $own['path'] );
			if ( 0 === $i ) {
				$names = array_merge( $names, array_map( static fn( string $name ): string => $own . $name, $names ) );
			} else {
				$names[] = $own;
			}
		}
		$path = self::fold( (string) preg_replace( '#^/index\.php(?=/)#i', '', $path ) );
		foreach ( $names as $name ) {
			if ( str_starts_with( $path . '/', self::fold( $name ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}
}
