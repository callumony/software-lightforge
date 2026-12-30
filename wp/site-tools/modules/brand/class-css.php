<?php
/**
 * Checks for values that end up in CSS.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts only complete, known forms of colours. Anything else is refused instead of being repaired.
 */
final class Css {

	/** Characters that colour functions need, and nothing that could end a declaration. */
	private const FUNCTION_COLOR = '(?:rgb|hsl|hwb|lab|lch|oklab|oklch)a?\([0-9a-z.,%\/ +-]{1,80}\)';

	/** Colour words found in converted themes. */
	private const WORDS = 'white|black|red|green|blue|gray|grey|silver|maroon|navy|teal|orange|purple|yellow|pink|brown|beige|ivory|gold|tomato|coral|salmon|crimson|indigo|violet|transparent|currentcolor';

	/**
	 * Whether a value is a colour and only a colour.
	 *
	 * @param string $value CSS colour.
	 * @return bool
	 */
	public static function is_color( string $value ): bool {
		$plain = '(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|' . self::FUNCTION_COLOR . '|' . self::WORDS . ')';
		$part  = '(?:' . $plain . '|var\(--wp--preset--color--[a-z0-9-]{1,80}\))(?: \d{1,3}(?:\.\d{1,3})?%)?';
		$mix   = 'color-mix\(in [a-z0-9-]{2,20}(?: [a-z]{2,12} hue)?, ?' . $part . ', ?' . $part . '\)';
		return 1 === preg_match( '/^(?:' . $plain . '|' . $mix . ')$/Di', $value );
	}

	/**
	 * Address for use inside url("").
	 *
	 * @param string $url Address.
	 * @return string Address without characters that have a meaning in CSS or HTML.
	 */
	public static function url( string $url ): string {
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		return (string) preg_replace_callback( '/["\'()\\\\<>\s]/', static fn( array $found ): string => rawurlencode( $found[0] ), $url );
	}

	/**
	 * Contrast ratio as defined by WCAG.
	 *
	 * @param string $first  Colour as #rrggbb.
	 * @param string $second Colour as #rrggbb.
	 * @return float From 1 to 21.
	 */
	public static function contrast( string $first, string $second ): float {
		$a = self::luminance( $first );
		$b = self::luminance( $second );
		return ( max( $a, $b ) + 0.05 ) / ( min( $a, $b ) + 0.05 );
	}

	/**
	 * Relative luminance of a colour.
	 *
	 * @param string $color Colour as #rrggbb.
	 * @return float From 0 to 1.
	 */
	private static function luminance( string $color ): float {
		$parts = array_map(
			static function ( string $hex ): float {
				$value = hexdec( $hex ) / 255;
				return $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
			},
			str_split( substr( $color, 1 ), 2 )
		);
		return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
	}

	/**
	 * Text colour that is readable on a background. One of these always reaches 4.5 to 1.
	 *
	 * @param string $background Colour as #rrggbb.
	 * @return string Colour as #rrggbb.
	 */
	public static function text_on( string $background ): string {
		foreach ( array( '#ffffff', '#1d2327' ) as $color ) {
			if ( self::contrast( $color, $background ) >= 4.5 ) {
				return $color;
			}
		}
		return '#000000';
	}

	/**
	 * Mixes 15% of another colour into a colour.
	 *
	 * @param string $color Colour as #rrggbb.
	 * @param string $other Colour as #rrggbb.
	 * @return string Colour as #rrggbb.
	 */
	public static function mix( string $color, string $other ): string {
		$from = str_split( substr( $color, 1 ), 2 );
		$to   = str_split( substr( $other, 1 ), 2 );
		$hex  = '#';
		foreach ( $from as $index => $part ) {
			$hex .= str_pad( dechex( (int) round( hexdec( $part ) * 0.85 + hexdec( $to[ $index ] ) * 0.15 ) ), 2, '0', STR_PAD_LEFT );
		}
		return $hex;
	}
}
