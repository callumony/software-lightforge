<?php
/**
 * Field values: storage format, cleaning and resolving.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * A stored field is one of: { value }, { bind, arg }, { ref }, { props } for a nested item, or { items } for a repeated field.
 */
final class Fields {

	private const MAX_ITEMS = 50;

	/**
	 * Problems found while resolving.
	 *
	 * @var array<int, array<string, string>>
	 */
	public array $issues = array();

	/**
	 * Prepares a resolver for one page.
	 *
	 * @param Context               $context Page being described.
	 * @param array<string, string> $refs    Identifiers of site items keyed by their short name.
	 */
	public function __construct( private Context $context, private array $refs ) {}

	/**
	 * The rules table.
	 *
	 * @return array<string, mixed>
	 */
	public static function rules(): array {
		static $rules = array();
		$locale       = determine_locale();
		$rules[ $locale ] ??= require __DIR__ . '/rules.php';
		return $rules[ $locale ];
	}

	/**
	 * JSON schema for a set of stored fields, nested as deep as the rules table needs.
	 *
	 * @param int $depth Remaining nesting levels.
	 * @return array<string, mixed>
	 */
	public static function json_schema( int $depth = 4 ): array {
		$node = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'value' => array(
					'type'      => 'string',
					'maxLength' => 5000,
				),
				'bind'  => array(
					'type'      => 'string',
					'maxLength' => 40,
				),
				'arg'   => array(
					'type'      => 'string',
					'maxLength' => 255,
				),
				'ref'   => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9-]{1,40}$',
				),
			),
		);
		if ( $depth > 1 ) {
			$inner                       = self::json_schema( $depth - 1 );
			$node['properties']['props'] = $inner;
			$node['properties']['items'] = array(
				'type'     => 'array',
				'maxItems' => self::MAX_ITEMS,
				'items'    => $inner['additionalProperties'],
			);
		}
		return array(
			'type'                 => 'object',
			'additionalProperties' => $node,
		);
	}

	/**
	 * Removes unknown fields and unsafe text from stored fields. Wrong formats are kept so the checks can explain them.
	 *
	 * @param array<string, array<string, mixed>> $definitions Field definitions.
	 * @param mixed                               $fields      Stored fields.
	 * @return array<string, array<string, mixed>>
	 */
	public static function clean( array $definitions, $fields ): array {
		$clean = array();
		foreach ( is_array( $fields ) ? $fields : array() as $key => $node ) {
			$node = isset( $definitions[ $key ] ) ? self::clean_node( $definitions[ $key ], $node ) : null;
			if ( null !== $node ) {
				$clean[ $key ] = $node;
			}
		}
		return $clean;
	}

	/**
	 * Cleans one stored field.
	 *
	 * @param array<string, mixed> $definition Field definition.
	 * @param mixed                $node       Stored field.
	 * @return array<string, mixed>|null
	 */
	private static function clean_node( array $definition, $node ): ?array {
		if ( ! is_array( $node ) ) {
			return null;
		}
		$nested = in_array( $definition['kind'], array( 'group', 'entity' ), true );
		if ( isset( $node['items'] ) && is_array( $node['items'] ) ) {
			if ( empty( $definition['repeat'] ) ) {
				return null;
			}
			$single = array( 'repeat' => false ) + $definition;
			return array( 'items' => array_values( array_filter( array_map( static fn( $item ) => self::clean_node( $single, $item ), array_slice( $node['items'], 0, self::MAX_ITEMS ) ), 'is_array' ) ) );
		}
		if ( isset( $node['props'] ) && $nested ) {
			return array( 'props' => self::clean( $definition['fields'], $node['props'] ) );
		}
		if ( isset( $node['ref'] ) && 'entity' === $definition['kind'] ) {
			return array( 'ref' => sanitize_key( $node['ref'] ) );
		}
		if ( isset( $node['bind'] ) && ! $nested && Bindings::suits( (string) $node['bind'], $definition['kind'] ) ) {
			$clean = array( 'bind' => $node['bind'] );
			if ( 'post_meta' === $node['bind'] ) {
				$clean['arg'] = sanitize_text_field( $node['arg'] ?? '' );
			}
			return $clean;
		}
		if ( ! isset( $node['value'] ) || ! is_scalar( $node['value'] ) ) {
			return null;
		}
		$value = (string) $node['value'];
		if ( '' !== $value && ( $nested || ! empty( $definition['bind_only'] ) ) ) {
			return null;
		}
		return array(
			'value' => match ( $definition['kind'] ) {
				'longtext' => sanitize_textarea_field( $value ),
				'html'     => Faq::clean_answer( $value ),
				'url'      => esc_url_raw( trim( $value ) ) ?: sanitize_text_field( $value ),
				default    => sanitize_text_field( $value ),
			},
		);
	}

	/**
	 * Resolves a set of fields to structured data properties and records problems.
	 *
	 * @param array<string, mixed>                $definition Type or group definition with "fields".
	 * @param array<string, array<string, mixed>> $fields     Stored fields.
	 * @param string                              $type       Type key used in messages.
	 * @param string                              $path       Label of the parent field.
	 * @return array<string, mixed>|null Null when nothing is set, or when a value that the item needs is missing.
	 */
	public function group( array $definition, array $fields, string $type, string $path = '' ): ?array {
		$out     = array();
		$missing = array();
		$drop    = false;
		foreach ( $definition['fields'] as $key => $field ) {
			$label = ( '' === $path ? '' : $path . ' › ' ) . $field['label'];
			$count = count( $this->issues );
			$value = isset( $fields[ $key ] ) ? $this->value( $field, $fields[ $key ], $type, $label ) : null;
			if ( null !== $value && array() !== $value ) {
				$out[ $key ] = $value;
			} elseif ( count( $this->issues ) === $count ) {
				$missing[ $key ] = array( $field, $label );
			} elseif ( 'required' === $field['level'] ) {
				$drop = true;
			}
		}
		if ( ! $out && '' !== $path ) {
			return null;
		}
		$one_of = $definition['one_of'] ?? array();
		if ( $one_of && ! array_intersect( $one_of, array_keys( $out ) ) ) {
			$labels = array_map( static fn( $key ) => $definition['fields'][ $key ]['label'], $one_of );
			/* translators: %s: list of field names. */
			$this->issue( 'error', 'missing', $type, $path, sprintf( __( 'Add at least one of these: %s.', 'liteforge-site-tools' ), implode( ', ', $labels ) ) );
			$drop = true;
		}
		foreach ( $missing as [ $field, $label ] ) {
			if ( 'required' === $field['level'] ) {
				/* translators: %s: field name. */
				$this->issue( 'error', 'missing', $type, $label, sprintf( __( '%s is required. Add a value or connect it to a source that has one.', 'liteforge-site-tools' ), $field['label'] ) );
				$drop = true;
			} elseif ( 'recommended' === $field['level'] ) {
				/* translators: %s: field name. */
				$this->issue( 'recommendation', 'missing', $type, $label, $field['advice'] ?? sprintf( __( '%s is recommended if it applies.', 'liteforge-site-tools' ), $field['label'] ) );
			}
		}
		return $drop && ( '' === $path || ! empty( $definition['drop'] ) ) ? null : $out;
	}

	/**
	 * Resolves one stored field.
	 *
	 * @param array<string, mixed> $definition Field definition.
	 * @param array<string, mixed> $node       Stored field.
	 * @param string               $type       Type key used in messages.
	 * @param string               $label      Field label used in messages.
	 * @return mixed Null when empty.
	 */
	private function value( array $definition, array $node, string $type, string $label ) {
		if ( ! empty( $definition['repeat'] ) ) {
			$single = array( 'repeat' => false ) + $definition;
			$items  = $node['items'] ?? array( $node );
			$values = array();
			foreach ( $items as $index => $item ) {
				$value = $this->value( $single, $item, $type, count( $items ) > 1 ? $label . ' ' . ( $index + 1 ) : $label );
				if ( null !== $value && ! in_array( $value, $values, true ) ) {
					$values[] = $value;
				}
			}
			return 1 === count( $values ) && ! in_array( $definition['type'] ?? '', array( 'ListItem', 'Question' ), true ) ? $values[0] : $values;
		}
		if ( isset( $node['ref'] ) ) {
			return isset( $this->refs[ $node['ref'] ] ) ? array( '@id' => $this->refs[ $node['ref'] ] ) : null;
		}
		if ( isset( $node['props'] ) ) {
			$props = $this->group( $definition, $node['props'], $type, $label );
			return $props ? array( '@type' => $definition['type'] ) + $props : null;
		}
		$bound = isset( $node['bind'] );
		if ( ! $bound && ! empty( $definition['bind_only'] ) ) {
			return null;
		}
		$raw = trim( $bound ? Bindings::read( $node['bind'], $node['arg'] ?? '', $this->context ) : (string) ( $node['value'] ?? '' ) );
		if ( '' === $raw ) {
			return null;
		}
		$value = $this->normalize( $definition, $raw, $type, $label );
		if ( $value instanceof \WP_Error ) {
			$this->issue( 'error', 'format', $type, $label, $definition['label'] . ': ' . $value->get_error_message() );
			return null;
		}
		return $value;
	}

	/**
	 * Converts a raw value to its structured data form.
	 *
	 * @param array<string, mixed> $definition Field definition.
	 * @param string               $raw        Raw value.
	 * @param string               $type       Type key used in messages.
	 * @param string               $label      Field label used in messages.
	 * @return mixed|\WP_Error Null when the value counts as empty.
	 */
	private function normalize( array $definition, string $raw, string $type, string $label ) {
		$bad = static fn( string $message ) => new \WP_Error( 'lfst_schema_format', $message );
		switch ( $definition['kind'] ) {
			case 'url':
				return self::is_url( $raw ) ? esc_url_raw( $raw ) : $bad( __( 'enter a full address that starts with http:// or https://.', 'liteforge-site-tools' ) );
			case 'image':
				return $this->image( $raw, $type, $label );
			case 'email':
				return is_email( $raw ) ? $raw : $bad( __( 'enter one email address, such as name@example.com.', 'liteforge-site-tools' ) );
			case 'phone':
				if ( strlen( preg_replace( '/\D/', '', $raw ) ) < 5 ) {
					return $bad( __( 'enter a phone number.', 'liteforge-site-tools' ) );
				}
				if ( ! str_starts_with( $raw, '+' ) ) {
					$this->issue( 'recommendation', 'format', $type, $label, __( 'Start the phone number with + and the country code.', 'liteforge-site-tools' ) );
				}
				return $raw;
			case 'date':
				return self::is_date( $raw ) ? $raw : $bad( __( 'use the format 2026-01-31.', 'liteforge-site-tools' ) );
			case 'time':
				return preg_match( '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $raw ) ? $raw : $bad( __( 'use a 24-hour time, such as 09:00.', 'liteforge-site-tools' ) );
			case 'price':
				return preg_match( '/^\d+(\.\d+)?$/', $raw ) ? $raw : $bad( __( 'use digits with a dot for decimals, such as 1299.00.', 'liteforge-site-tools' ) );
			case 'currency':
				return preg_match( '/^[A-Z]{3}$/', strtoupper( $raw ) ) ? strtoupper( $raw ) : $bad( __( 'use a three-letter code, such as USD.', 'liteforge-site-tools' ) );
			case 'country':
				return preg_match( '/^[A-Z]{2}$/', strtoupper( $raw ) ) ? strtoupper( $raw ) : $bad( __( 'use a two-letter code, such as US.', 'liteforge-site-tools' ) );
			case 'enum':
				return isset( $definition['options'][ $raw ] ) ? ( $definition['prefix'] ?? '' ) . $raw : $bad( __( 'choose one of the listed values.', 'liteforge-site-tools' ) );
			case 'coordinate':
				if ( ! is_numeric( $raw ) || abs( (float) $raw ) > $definition['max'] ) {
					/* translators: %d: largest allowed number. */
					return $bad( sprintf( __( 'enter a number between -%1$d and %1$d.', 'liteforge-site-tools' ), $definition['max'] ) );
				}
				if ( ! preg_match( '/\.\d{5,}$/', $raw ) ) {
					$this->issue( 'recommendation', 'format', $type, $label, __( 'Use at least 5 decimal places so the position is accurate.', 'liteforge-site-tools' ) );
				}
				return (float) $raw;
			case 'count':
				if ( ! is_numeric( $raw ) || (float) $raw < 0 || ( ! empty( $definition['whole'] ) && ! ctype_digit( $raw ) ) ) {
					return $bad( __( 'the connected source does not hold a valid number.', 'liteforge-site-tools' ) );
				}
				return 0.0 === (float) $raw ? null : $raw + 0;
			case 'html':
				return Faq::clean_answer( $raw );
			default:
				$text = Context::plain( $raw );
				if ( isset( $definition['max'] ) && mb_strlen( $text ) > $definition['max'] ) {
					/* translators: %d: number of characters. */
					return $bad( sprintf( __( 'use %d characters or fewer.', 'liteforge-site-tools' ), $definition['max'] ) );
				}
				return '' === $text ? null : $text;
		}
	}

	/**
	 * Builds an image object from a media library ID or an address.
	 *
	 * @param string $raw   Attachment ID or URL.
	 * @param string $type  Type key used in messages.
	 * @param string $label Field label used in messages.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function image( string $raw, string $type, string $label ) {
		if ( ! ctype_digit( $raw ) ) {
			return self::is_url( $raw ) ? array(
				'@type' => 'ImageObject',
				'url'   => esc_url_raw( $raw ),
			) : new \WP_Error( 'lfst_schema_format', __( 'choose an image from the media library or enter its full address.', 'liteforge-site-tools' ) );
		}
		$source = wp_get_attachment_image_src( (int) $raw, 'full' );
		if ( ! $source ) {
			return new \WP_Error( 'lfst_schema_format', __( 'the chosen image is no longer in the media library.', 'liteforge-site-tools' ) );
		}
		$image = array(
			'@type' => 'ImageObject',
			'url'   => $source[0],
		);
		if ( $source[1] > 0 && $source[2] > 0 ) {
			$image['width']  = (int) $source[1];
			$image['height'] = (int) $source[2];
			if ( 'Organization' === $type && min( $source[1], $source[2] ) < 112 ) {
				$this->issue( 'recommendation', 'format', $type, $label, __( 'Use a logo of at least 112 by 112 pixels.', 'liteforge-site-tools' ) );
			}
		}
		return $image;
	}

	/**
	 * Whether text is a full web address.
	 *
	 * @param string $value Text to test.
	 * @return bool
	 */
	private static function is_url( string $value ): bool {
		return (bool) preg_match( '#^https?://[^\s/?\#]+\S*$#i', $value ) && '' !== esc_url_raw( $value );
	}

	/**
	 * Whether text is an ISO 8601 date, with or without a time.
	 *
	 * @param string $value Text to test.
	 * @return bool
	 */
	private static function is_date( string $value ): bool {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})(T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?(Z|[+-]\d{2}:\d{2})?)?$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Records a problem.
	 *
	 * @param string $level   One of error, warning, recommendation.
	 * @param string $code    Machine-readable reason.
	 * @param string $type    Type key.
	 * @param string $field   Field label.
	 * @param string $message Message for the editor.
	 * @return void
	 */
	public function issue( string $level, string $code, string $type, string $field, string $message ): void {
		$this->issues[] = compact( 'level', 'code', 'type', 'field', 'message' );
	}
}
