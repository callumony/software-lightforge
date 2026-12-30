<?php
/**
 * Comparison of structured data with visible text.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Warns when a fact in the graph cannot be found in the text that visitors see.
 */
final class Visibility {

	/**
	 * Page text reduced to lowercase letters and digits.
	 *
	 * @var string
	 */
	private string $plain;

	/**
	 * Digits of each phone-like sequence in the text.
	 *
	 * @var string[]
	 */
	private array $phones = array();

	/**
	 * Numbers in the text, read with either decimal separator.
	 *
	 * @var array<string, true>
	 */
	private array $numbers = array();

	/**
	 * Warnings.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $issues = array();

	/**
	 * Indexes the page text.
	 *
	 * @param string $text Visible text.
	 */
	public function __construct( string $text ) {
		$text        = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$this->plain = self::reduce( $text );
		preg_match_all( '/[+(\d][\d\s().\/\-\x{2010}-\x{2015}\x{00A0}]{4,}\d/u', $text, $phones );
		foreach ( $phones[0] as $phone ) {
			$this->phones[] = self::digits( $phone );
		}
		preg_match_all( '/\d+(?:[.,\'\x{2019}\x{00A0}\x{202F} ]\d+)*/u', $text, $numbers );
		foreach ( $numbers[0] as $number ) {
			// A space may separate thousands or two different numbers, so both readings count.
			foreach ( array_merge( array( $number ), preg_split( '/[\s\x{00A0}\x{202F}]+/u', $number ) ) as $part ) {
				$part = preg_replace( '/[\s\'\x{2019}\x{00A0}\x{202F}]/u', '', $part );
				foreach ( array( str_replace( ',', '', $part ), str_replace( ',', '.', str_replace( '.', '', $part ) ) ) as $reading ) {
					if ( is_numeric( $reading ) ) {
						$this->numbers[ self::number( $reading ) ] = true;
					}
				}
			}
		}
	}

	/**
	 * Checks every item in a graph.
	 *
	 * @param array<int, array<string, mixed>> $nodes Items.
	 * @return array<int, array<string, string>> Warnings.
	 */
	public function check( array $nodes ): array {
		$rules = Fields::rules()['types'];
		foreach ( $nodes as $node ) {
			$type = (string) ( (array) ( $node['@type'] ?? '' ) )[0];
			if ( in_array( $type, array_merge( $rules['LocalBusiness']['subtypes'], $rules['Organization']['subtypes'] ), true ) ) {
				$this->business( $node, in_array( $type, $rules['LocalBusiness']['subtypes'], true ) ? 'LocalBusiness' : 'Organization' );
			}
			if ( 'Product' === $type ) {
				$this->product( $node );
			}
			foreach ( self::rows( $node['mainEntity'] ?? null ) as $question ) {
				if ( 'Question' === ( $question['@type'] ?? '' ) ) {
					$this->question( $question );
				}
			}
		}
		return $this->issues;
	}

	/**
	 * Checks phone numbers and the address of a business.
	 *
	 * @param array<string, mixed> $node Item.
	 * @param string               $type Type key.
	 * @return void
	 */
	private function business( array $node, string $type ): void {
		$phones = array_merge( array( $node['telephone'] ?? '' ), array_column( self::rows( $node['contactPoint'] ?? null ), 'telephone' ) );
		foreach ( array_filter( $phones, 'is_string' ) as $phone ) {
			if ( '' !== $phone && ! $this->has_phone( $phone ) ) {
				/* translators: %s: phone number. */
				$this->warn( $type, __( 'Phone', 'liteforge-site-tools' ), sprintf( __( 'The phone number %s is not in the visible text of this page.', 'liteforge-site-tools' ), $phone ) );
			}
		}
		$address = is_array( $node['address'] ?? null ) ? $node['address'] : array();
		foreach ( array( 'streetAddress', 'addressLocality', 'postalCode' ) as $key ) {
			$value = $address[ $key ] ?? '';
			if ( is_string( $value ) && '' !== $value && ! $this->has_address( $value ) ) {
				/* translators: %s: part of an address. */
				$this->warn( $type, __( 'Address', 'liteforge-site-tools' ), sprintf( __( 'The address part "%s" is not in the visible text of this page.', 'liteforge-site-tools' ), $value ) );
			}
		}
	}

	/**
	 * Checks the price and rating of a product.
	 *
	 * @param array<string, mixed> $node Item.
	 * @return void
	 */
	private function product( array $node ): void {
		foreach ( self::rows( $node['offers'] ?? null ) as $offer ) {
			$price = $offer['price'] ?? '';
			if ( is_scalar( $price ) && is_numeric( $price ) && ! isset( $this->numbers[ self::number( $price ) ] ) && (float) $price > 0 ) {
				/* translators: %s: price. */
				$this->warn( 'Product', __( 'Price', 'liteforge-site-tools' ), sprintf( __( 'The price %s is not in the visible text of this page. Correct the price or show it on the page.', 'liteforge-site-tools' ), $price ) );
			}
		}
		$rating = is_array( $node['aggregateRating'] ?? null ) ? $node['aggregateRating'] : array();
		if ( isset( $rating['ratingValue'] ) && is_numeric( $rating['ratingValue'] ) && ! isset( $this->numbers[ self::number( $rating['ratingValue'] ) ] ) && ! isset( $this->numbers[ self::number( round( (float) $rating['ratingValue'], 1 ) ) ] ) ) {
			/* translators: %s: average rating. */
			$this->warn( 'Product', __( 'Average rating', 'liteforge-site-tools' ), sprintf( __( 'The average rating %s is not in the visible text of this page.', 'liteforge-site-tools' ), $rating['ratingValue'] ) );
		}
		$count = $rating['reviewCount'] ?? $rating['ratingCount'] ?? null;
		if ( is_numeric( $count ) && ! isset( $this->numbers[ self::number( $count ) ] ) ) {
			/* translators: %s: number of ratings. */
			$this->warn( 'Product', __( 'Average rating', 'liteforge-site-tools' ), sprintf( __( 'The number of ratings, %s, is not in the visible text of this page.', 'liteforge-site-tools' ), $count ) );
		}
	}

	/**
	 * Checks one question and its answer.
	 *
	 * @param array<string, mixed> $question Question item.
	 * @return void
	 */
	private function question( array $question ): void {
		$name   = (string) ( $question['name'] ?? '' );
		$answer = Context::plain( (string) ( $question['acceptedAnswer']['text'] ?? '' ) );
		if ( ! $this->has_text( $name ) ) {
			/* translators: %s: question. */
			$this->warn( 'FAQPage', __( 'Question', 'liteforge-site-tools' ), sprintf( __( 'The question "%s" is not in the visible text of this page.', 'liteforge-site-tools' ), $name ) );
		} elseif ( ! $this->has_text( $answer ) ) {
			/* translators: %s: question. */
			$this->warn( 'FAQPage', __( 'Answer', 'liteforge-site-tools' ), sprintf( __( 'The answer to "%s" is not in the visible text of this page.', 'liteforge-site-tools' ), $name ) );
		}
	}

	/**
	 * Whether the page shows a text, ignoring case, spacing and punctuation.
	 *
	 * @param string $value Text to find.
	 * @return bool
	 */
	private function has_text( string $value ): bool {
		$value = self::reduce( $value );
		return '' === $value || str_contains( $this->plain, $value );
	}

	/**
	 * Whether the page shows part of an address, allowing common street abbreviations.
	 *
	 * @param string $value Address part.
	 * @return bool
	 */
	private function has_address( string $value ): bool {
		$pairs = array(
			'street'    => 'st',
			'road'      => 'rd',
			'avenue'    => 'ave',
			'boulevard' => 'blvd',
			'drive'     => 'dr',
			'lane'      => 'ln',
			'suite'     => 'ste',
			'highway'   => 'hwy',
		);
		$value = self::lower( $value );
		$long  = preg_replace_callback( '/\b(' . implode( '|', $pairs ) . ')\b\.?/u', static fn( $m ) => (string) array_search( $m[1], $pairs, true ), $value );
		$short = preg_replace_callback( '/\b(' . implode( '|', array_keys( $pairs ) ) . ')\b/u', static fn( $m ) => $pairs[ $m[1] ], $value );
		return $this->has_text( $value ) || $this->has_text( $long ) || $this->has_text( $short );
	}

	/**
	 * Whether the page shows a phone number, with or without its country code.
	 *
	 * @param string $phone Phone number.
	 * @return bool
	 */
	private function has_phone( string $phone ): bool {
		$digits   = self::digits( $phone );
		$versions = array( $digits );
		if ( str_starts_with( $phone, '+' ) ) {
			// Country codes have one to three digits and are often left out on the page.
			foreach ( array( 1, 2, 3 ) as $length ) {
				$versions[] = substr( $digits, $length );
			}
		}
		foreach ( $this->phones as $shown ) {
			if ( strlen( $shown ) >= 7 && str_ends_with( $digits, $shown ) ) {
				return true;
			}
			foreach ( $versions as $version ) {
				if ( $shown === $version || ( strlen( $version ) >= 7 && str_contains( $shown, $version ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Digits of a phone number without a national trunk prefix.
	 *
	 * @param string $phone Phone number.
	 * @return string
	 */
	private static function digits( string $phone ): string {
		return ltrim( preg_replace( '/\D/', '', str_replace( '(0)', '', $phone ) ), '0' );
	}

	/**
	 * Lowercase letters and digits only.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function reduce( string $text ): string {
		return preg_replace( '/[^\p{L}\p{N}]+/u', '', self::lower( $text ) ) ?? '';
	}

	/**
	 * Lowercases text, also on servers without the mbstring extension.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Comparable form of a number.
	 *
	 * @param string|int|float $value Number.
	 * @return string
	 */
	private static function number( $value ): string {
		return number_format( (float) $value, 4, '.', '' );
	}

	/**
	 * Treats a single item and a list of items alike.
	 *
	 * @param mixed $value Item, list or nothing.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( $value ): array {
		if ( ! is_array( $value ) || ! $value ) {
			return array();
		}
		return array_filter( array_is_list( $value ) ? $value : array( $value ), 'is_array' );
	}

	/**
	 * Records a warning.
	 *
	 * @param string $type    Type key.
	 * @param string $field   Field label.
	 * @param string $message Message for the editor.
	 * @return void
	 */
	private function warn( string $type, string $field, string $message ): void {
		$this->issues[] = array(
			'level'   => 'warning',
			'code'    => 'not_visible',
			'type'    => $type,
			'field'   => $field,
			'message' => $message,
		);
	}
}
