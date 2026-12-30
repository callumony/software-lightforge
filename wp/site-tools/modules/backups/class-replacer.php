<?php
/**
 * Changes the site address inside stored values.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Search and replace that keeps PHP serialized data valid.
 *
 * Serialized data is read as text, token by token. It is never unserialized, so objects in it cannot run code.
 */
final class Replacer {

	/** How deep serialized text inside serialized text is followed. */
	private const DEPTH = 8;

	/**
	 * Regular expressions and what they are replaced with.
	 *
	 * @var array<string, string>
	 */
	private array $rules = array();

	/**
	 * Text that has to be present before anything else is tried.
	 *
	 * @var string[]
	 */
	private array $needles = array();

	/**
	 * Values changed so far.
	 *
	 * @var int
	 */
	public int $changed = 0;

	/**
	 * Prepares the rules.
	 *
	 * @param array<string, string> $addresses Old addresses and the new ones, with their schemes.
	 * @param array<string, string> $folders   Old server folders and the new ones.
	 */
	public function __construct( array $addresses, array $folders = array() ) {
		$pairs = array();
		foreach ( $addresses as $old => $new ) {
			$old = preg_replace( '~^https?:~i', '', untrailingslashit( $old ) );
			$new = untrailingslashit( $new );
			if ( ! str_starts_with( $old, '//' ) || strlen( $old ) < 5 ) {
				continue;
			}
			$scheme = (string) wp_parse_url( $new, PHP_URL_SCHEME );
			$rest   = substr( $new, strlen( $scheme ) + 1 );
			$pairs[ $old ] = array( $scheme, $rest );
		}
		// The longest address first, so that a shorter one does not break it.
		uksort( $pairs, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $pairs as $old => list( $scheme, $rest ) ) {
			// The address must end here: example.com must not match example.com.au, example.community or a port.
			$end = '(?![A-Za-z0-9_-]|\.[A-Za-z0-9]' . ( str_contains( substr( $old, 2 ), ':' ) || str_contains( substr( $old, 2 ), '/' ) ? '' : '|:\d' ) . ')';
			foreach ( array(
				'plain'   => static fn( string $text ): string => $text,
				'json'    => static fn( string $text ): string => str_replace( '/', '\\/', $text ),
				'encoded' => 'rawurlencode',
			) as $form => $encode ) {
				$colon = 'encoded' === $form ? '%3A' : ':';
				$safe  = static fn( string $text ): string => strtr(
					$text,
					array(
						'\\' => '\\\\',
						'$'  => '\\$',
					)
				);
				$this->rules[ '~(?<![A-Za-z0-9])https?' . $colon . preg_quote( $encode( $old ), '~' ) . $end . '~i' ] = $safe( $scheme . $colon . $encode( $rest ) );
				if ( 'encoded' !== $form ) {
					$this->rules[ '~(?<![:\w])' . preg_quote( $encode( $old ), '~' ) . $end . '~i' ] = $safe( $encode( $rest ) );
				}
			}
			$this->needles[] = (string) preg_replace( '~[:/].*$~s', '', substr( $old, 2 ) );
		}
		foreach ( $folders as $old => $new ) {
			if ( preg_match( '/^[A-Za-z]:\//', $old ) ) {
				// Windows writes the same folder in two ways.
				$folders[ str_replace( '/', '\\', $old ) ] = preg_match( '/^[A-Za-z]:\//', $new ) ? str_replace( '/', '\\', $new ) : $new;
			}
		}
		foreach ( $folders as $old => $new ) {
			if ( strlen( $old ) < 6 || $old === $new ) {
				continue;
			}
			$this->rules[ '~(?<![A-Za-z0-9_/.-])' . preg_quote( $old, '~' ) . '(?=[/\\\\"\'\s;:,)<]|$)~' ] = strtr(
				$new,
				array(
					'\\' => '\\\\',
					'$'  => '\\$',
				)
			);
			$this->needles[] = $old;
		}
	}

	/**
	 * Whether there is anything to replace.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return (bool) $this->rules;
	}

	/**
	 * Replaces inside one stored value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function value( string $value ): string {
		foreach ( $this->needles as $needle ) {
			if ( false !== stripos( $value, $needle ) ) {
				$result         = $this->any( $value, 0 );
				$this->changed += $result === $value ? 0 : 1;
				return $result;
			}
		}
		return $value;
	}

	/**
	 * Replaces in text that may be serialized.
	 *
	 * @param string $value Text.
	 * @param int    $depth Levels of serialized text around it.
	 * @return string
	 */
	private function any( string $value, int $depth ): string {
		if ( $depth < self::DEPTH && preg_match( '/^(?:[aOsCE]:\d+:|N;|[bidrR]:)/', $value ) ) {
			$result = $this->serialized( $value, $depth );
			if ( null !== $result ) {
				return $result;
			}
		}
		foreach ( $this->rules as $rule => $new ) {
			$value = preg_replace( $rule, $new, $value ) ?? $value;
		}
		return $value;
	}

	/**
	 * Rewrites serialized data with new text lengths.
	 *
	 * @param string $data  Serialized data.
	 * @param int    $depth Levels of serialized text around it.
	 * @return string|null Null when the text is not valid serialized data.
	 */
	private function serialized( string $data, int $depth ): ?string {
		$out  = '';
		$at   = 0;
		$open = 0;
		$end  = strlen( $data );
		while ( $at < $end ) {
			if ( preg_match( '/s:(\d{1,10}):"/A', $data, $found, 0, $at ) ) {
				$start = $at + strlen( $found[0] );
				$size  = (int) $found[1];
				if ( '";' !== substr( $data, $start + $size, 2 ) ) {
					return null;
				}
				$text = $this->any( substr( $data, $start, $size ), $depth + 1 );
				$out .= 's:' . strlen( $text ) . ':"' . $text . '";';
				$at   = $start + $size + 2;
			} elseif ( preg_match( '/(?:N|[bidrR]:[-+.0-9A-Za-z]{1,40});/A', $data, $found, 0, $at ) ) {
				$out .= $found[0];
				$at  += strlen( $found[0] );
			} elseif ( preg_match( '/a:\d{1,10}:\{|O:\d{1,5}:"[^"]{1,500}":\d{1,10}:\{/A', $data, $found, 0, $at ) ) {
				$out .= $found[0];
				$at  += strlen( $found[0] );
				++$open;
				continue;
			} elseif ( '}' === $data[ $at ] && $open > 0 ) {
				$out .= '}';
				++$at;
				--$open;
			} elseif ( preg_match( '/E:(\d{1,5}):"/A', $data, $found, 0, $at ) || preg_match( '/C:\d{1,5}:"[^"]{1,500}":(\d{1,10}):\{/A', $data, $found, 0, $at ) ) {
				// Data in a class's own format is kept as it is, because its inner lengths are unknown.
				$size = strlen( $found[0] ) + (int) $found[1];
				$tail = 'E' === $data[ $at ] ? '";' : '}';
				if ( substr( $data, $at + $size, strlen( $tail ) ) !== $tail ) {
					return null;
				}
				$out .= substr( $data, $at, $size + strlen( $tail ) );
				$at  += $size + strlen( $tail );
			} else {
				return null;
			}
			if ( 0 === $open && $at < $end ) {
				return null;
			}
		}
		return 0 === $open ? $out : null;
	}
}
