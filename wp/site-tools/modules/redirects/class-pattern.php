<?php
/**
 * Owner-supplied patterns.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and runs regular expressions with a hard limit on the work one match may do.
 */
final class Pattern {

	public const MAX_RULES = 50;

	private const MAX_LENGTH  = 200;
	private const MAX_SUBJECT = 1000;

	/**
	 * Adds delimiters and limits. The compiler can ignore the match limit, so it is switched off.
	 *
	 * @param string $pattern     Pattern without delimiters.
	 * @param bool   $ignore_case Whether capital letters are ignored.
	 * @return string
	 */
	private static function compile( string $pattern, bool $ignore_case ): string {
		return "\x01(*NO_JIT)(*LIMIT_MATCH=20000)" . $pattern . "\x01uD" . ( $ignore_case ? 'i' : '' );
	}

	/**
	 * Matches a path.
	 *
	 * @param string $pattern     Pattern without delimiters.
	 * @param bool   $ignore_case Whether capital letters are ignored.
	 * @param string $path        Path in stored form.
	 * @return string[]|null Captured parts, or null when the path does not match or takes too long to check.
	 */
	public static function run( string $pattern, bool $ignore_case, string $path ): ?array {
		if ( strlen( $path ) > self::MAX_SUBJECT || 1 !== preg_match( self::compile( $pattern, $ignore_case ), $path, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		return array_map( 'strval', array_slice( $m, 1 ) );
	}

	/**
	 * Number of captured parts in a valid pattern.
	 *
	 * @param string $pattern Pattern without delimiters.
	 * @return int
	 */
	public static function groups( string $pattern ): int {
		preg_match( self::compile( "(?:{$pattern})|", false ), '', $m, PREG_UNMATCHED_AS_NULL );
		return max( 0, count( $m ) - 1 );
	}

	/**
	 * Explains why a pattern cannot be used.
	 *
	 * @param string $pattern Pattern without delimiters.
	 * @return string Translated message, or an empty string when the pattern is accepted.
	 */
	public static function problem( string $pattern ): string {
		if ( strlen( $pattern ) > self::MAX_LENGTH ) {
			/* translators: %d: number of characters. */
			return sprintf( __( 'The pattern is too long. Use at most %d characters.', 'liteforge-site-tools' ), self::MAX_LENGTH );
		}
		if ( ! str_starts_with( $pattern, '^/' ) ) {
			return __( 'Start the pattern with ^/ so it cannot match the middle of an address.', 'liteforge-site-tools' );
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $pattern ) || ! preg_match( '//u', $pattern ) ) {
			return __( 'The pattern contains control characters. Type it again instead of pasting it.', 'liteforge-site-tools' );
		}
		if ( preg_match( '/\\\\(?:[1-9gkCKEQ])/', (string) preg_replace( '/\\\\\\\\/', '', $pattern ) ) ) {
			return __( 'Back-references and \\Q, \\K or \\C are not supported in patterns.', 'liteforge-site-tools' );
		}
		// Escapes and character sets cannot repeat by themselves, so they count as one plain character.
		$plain = (string) preg_replace( array( '/\\\\./su', '/\[\^?\]?[^\]]*\]/u' ), 'a', $pattern );
		if ( preg_match( '/\((?:\*|\?(?!:|=|!))/', $plain ) ) {
			return __( 'Only plain groups ( ), (?: ), (?= ) and (?! ) are supported in patterns.', 'liteforge-site-tools' );
		}
		set_error_handler( '__return_true' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- An invalid pattern raises a warning.
		$valid = false !== preg_match( self::compile( $pattern, true ), '/' );
		restore_error_handler();
		if ( ! $valid ) {
			return __( 'The pattern is not valid. Check that every bracket is closed and that special characters are escaped with a backslash.', 'liteforge-site-tools' );
		}
		if ( self::nests_repeats( $plain ) || self::is_slow( $pattern ) ) {
			return __( 'The pattern could take too long to check. Do not repeat a group that already contains + or *, and use fewer .* parts.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Whether a repeated group contains another repeat, as in (a+)+.
	 *
	 * @param string $plain Pattern with escapes and character sets replaced.
	 * @return bool
	 */
	private static function nests_repeats( string $plain ): bool {
		$repeat = '/\G(?:[*+]|\{\d+,\d*\})/';
		$stack  = array( false );
		$length = strlen( $plain );
		for ( $i = 0; $i < $length; $i++ ) {
			if ( '(' === $plain[ $i ] ) {
				$stack[] = false;
			} elseif ( ')' === $plain[ $i ] && count( $stack ) > 1 ) {
				$inner = array_pop( $stack );
				if ( preg_match( $repeat, $plain, $m, 0, $i + 1 ) && $inner ) {
					return true;
				}
				$stack[ count( $stack ) - 1 ] = end( $stack ) || $inner;
			} elseif ( preg_match( $repeat, $plain, $m, 0, $i ) ) {
				$stack[ count( $stack ) - 1 ] = true;
			}
		}
		return false;
	}

	/**
	 * Tries the pattern on long repetitive addresses.
	 *
	 * @param string $pattern Pattern without delimiters.
	 * @return bool
	 */
	private static function is_slow( string $pattern ): bool {
		// Fixed text in the pattern is needed to get past its start.
		$start = preg_match( '#^\^((?:[^\\\\\[\](){}.*+?|$^]|\\\\[^a-zA-Z0-9])*)#', $pattern, $m ) ? stripslashes( $m[1] ) : '/';
		// PCRE gives up at once when a required letter is missing, which would hide a slow pattern.
		$letters = (string) preg_replace( '/[^a-zA-Z0-9]/', '', (string) preg_replace( '/\\\\./s', '', $pattern ) );
		foreach ( array( 'a', '1', '-', 'a/', 'a-', '1/', 'aA1-' ) as $part ) {
			foreach ( array( '!', $letters . '!' ) as $ending ) {
				preg_match( self::compile( $pattern, true ), $start . substr( str_repeat( $part, 500 ), 0, 500 ) . $ending );
				if ( PREG_NO_ERROR !== preg_last_error() ) {
					return true;
				}
			}
		}
		return false;
	}
}
