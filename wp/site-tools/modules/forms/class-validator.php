<?php
/**
 * Field validation.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Checks submitted values against a form definition.
 */
final class Validator {

	/**
	 * Longest accepted answer when the author sets no limit.
	 */
	private const MAX_TEXT = 2000;
	private const MAX_AREA = 50000;

	/**
	 * Validates a whole submission. Fields that are not in the definition are never looked at.
	 *
	 * @param Definition           $form  Form definition.
	 * @param array<string, mixed> $input Unslashed request values.
	 * @param array<string, mixed> $files Request files.
	 * @return array{values: array<string, string|string[]>, files: array<string, array<string, mixed>>, errors: array<string, string>}
	 */
	public static function validate( Definition $form, array $input, array $files ): array {
		$result = array(
			'values' => array(),
			'files'  => array(),
			'errors' => array(),
		);
		foreach ( $form->fields as $field ) {
			$name = $field['name'];
			if ( 'file' === $field['fieldType'] ) {
				$file = is_array( $files[ $name ] ?? null ) ? $files[ $name ] : array();
				if ( UPLOAD_ERR_NO_FILE === ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
					if ( $field['required'] ) {
						$result['errors'][ $name ] = __( 'Choose a file.', 'liteforge-site-tools' );
					}
					continue;
				}
				$checked = Uploads::check( $file, $field );
				if ( is_wp_error( $checked ) ) {
					$result['errors'][ $name ] = $checked->get_error_message();
				} else {
					$result['files'][ $name ] = $checked;
				}
				continue;
			}
			$value                     = self::clean( $field, $input[ $name ] ?? null );
			$result['values'][ $name ] = $value ?? '';
			$error                     = null === $value ? __( 'This answer contains characters we cannot read. Type it again.', 'liteforge-site-tools' ) : self::error( $field, $value );
			if ( '' !== $error ) {
				$result['errors'][ $name ] = $error;
			}
		}
		return $result;
	}

	/**
	 * Normalizes a raw value for its field type.
	 *
	 * Text is kept exactly as typed apart from control characters. sanitize_text_field() would silently remove parts of
	 * ordinary answers such as "100%ab" or "a<b". Every place that prints these values escapes them.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param mixed                $raw   Submitted value.
	 * @return string|string[]|null Null when the text is not valid UTF-8.
	 */
	private static function clean( array $field, $raw ) {
		if ( 'hidden' === $field['fieldType'] ) {
			return $field['defaultValue'];
		}
		if ( 'checkbox-group' === $field['fieldType'] ) {
			$list = array_values( array_unique( array_map( 'strval', array_filter( (array) $raw, 'is_scalar' ) ) ) );
			return wp_is_valid_utf8( implode( '', $list ) ) ? $list : null;
		}
		$value = is_scalar( $raw ) ? (string) $raw : '';
		if ( ! wp_is_valid_utf8( $value ) ) {
			return null;
		}
		if ( in_array( $field['fieldType'], array( 'select', 'radio', 'checkbox' ), true ) ) {
			return $value;
		}
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		if ( 'textarea' !== $field['fieldType'] ) {
			$value = str_replace( array( "\n", "\t" ), ' ', $value );
		}
		return trim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]/', '', $value ) );
	}

	/**
	 * Explains what is wrong with a value.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param string|string[]      $value Clean value.
	 * @return string Error text, or an empty string.
	 */
	private static function error( array $field, $value ): string {
		$type = $field['fieldType'];
		if ( 'hidden' === $type ) {
			return '';
		}
		$is_choice = in_array( $type, array( 'select', 'radio', 'checkbox-group' ), true );
		if ( '' === $value || array() === $value ) {
			if ( ! $field['required'] ) {
				return '';
			}
			if ( 'checkbox' === $type ) {
				return __( 'Tick this box to continue.', 'liteforge-site-tools' );
			}
			return $is_choice ? __( 'Choose an option.', 'liteforge-site-tools' ) : __( 'Fill in this field.', 'liteforge-site-tools' );
		}
		if ( $is_choice || 'checkbox' === $type ) {
			$known = 'checkbox' === $type ? array( Definition::checkbox_value( $field ) ) : array_column( Definition::options( $field ), 'value' );
			return array_diff( (array) $value, $known ) ? __( 'Choose one of the listed options.', 'liteforge-site-tools' ) : '';
		}
		$error = self::length_error( $field, $value );
		if ( '' === $error ) {
			$error = self::format_error( $field, $value );
		}
		if ( '' === $error && in_array( $type, array( 'text', 'email', 'tel', 'url' ), true ) && '' !== $field['pattern'] ) {
			$regex = '~^(?:' . str_replace( '~', '\~', $field['pattern'] ) . ')$~Du';
			// An invalid pattern is the author's mistake, so it must not block visitors. Browsers ignore it too.
			if ( 0 === @preg_match( $regex, $value ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$error = '' === $field['help'] ? __( 'Use the requested format.', 'liteforge-site-tools' ) : wp_strip_all_tags( $field['help'] );
			}
		}
		return $error;
	}

	/**
	 * Checks length limits.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param string               $value Clean value.
	 * @return string
	 */
	private static function length_error( array $field, string $value ): string {
		if ( ! in_array( $field['fieldType'], array( 'text', 'email', 'tel', 'url', 'textarea' ), true ) ) {
			return mb_strlen( $value ) > 100 ? __( 'Enter a shorter value.', 'liteforge-site-tools' ) : '';
		}
		// Browsers count UTF-16 units.
		$length = (int) ( strlen( mb_convert_encoding( $value, 'UTF-16LE', 'UTF-8' ) ) / 2 );
		$min    = (int) ( $field['minLength'] ?? 0 );
		$max    = (int) ( $field['maxLength'] ?? 0 );
		$max    = $max > 0 ? $max : ( 'textarea' === $field['fieldType'] ? self::MAX_AREA : self::MAX_TEXT );
		if ( $length < $min ) {
			/* translators: 1: required number of characters, 2: number entered. */
			return sprintf( __( 'Enter at least %1$d characters. You have entered %2$d.', 'liteforge-site-tools' ), $min, $length );
		}
		if ( $length > $max ) {
			/* translators: 1: allowed number of characters, 2: number entered. */
			return sprintf( __( 'Enter no more than %1$d characters. You have entered %2$d.', 'liteforge-site-tools' ), $max, $length );
		}
		return '';
	}

	/**
	 * Checks the format required by the field type.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param string               $value Clean value.
	 * @return string
	 */
	private static function format_error( array $field, string $value ): string {
		switch ( $field['fieldType'] ) {
			case 'email':
				return is_email( $value ) ? '' : __( 'Enter an email address like name@example.com.', 'liteforge-site-tools' );
			case 'tel':
				return preg_match( '~^[0-9+(][0-9+().\-/\s#*,]*((x|ext\.?)\s*[0-9]+)?$~i', $value ) && preg_match_all( '/[0-9]/', $value ) >= 3 ? '' : __( 'Enter a phone number using digits, for example 01632 960123.', 'liteforge-site-tools' );
			case 'url':
				$parts = wp_parse_url( $value );
				return in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) && ! empty( $parts['host'] ) && ! preg_match( '/[\s<>"]/', $value ) ? '' : __( 'Enter a full web address that starts with https://', 'liteforge-site-tools' );
			case 'number':
				return self::number_error( $field, $value );
			case 'date':
				$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
				if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
					return __( 'Enter a date as year-month-day, for example 2027-03-25.', 'liteforge-site-tools' );
				}
				return self::range_error( $field, $value );
			case 'time':
				if ( ! preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $value ) ) {
					return __( 'Enter a time in 24-hour form, for example 14:30.', 'liteforge-site-tools' );
				}
				return self::range_error( $field, $value );
		}
		return '';
	}

	/**
	 * Checks a number the way a browser does.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param string               $value Clean value.
	 * @return string
	 */
	private static function number_error( array $field, string $value ): string {
		if ( ! preg_match( '/^-?([0-9]+(\.[0-9]+)?|\.[0-9]+)(e[+-]?[0-9]{1,2})?$/i', $value ) ) {
			return __( 'Enter a number.', 'liteforge-site-tools' );
		}
		$number = (float) $value;
		$min    = is_numeric( $field['min'] ) ? (float) $field['min'] : null;
		$max    = is_numeric( $field['max'] ) ? (float) $field['max'] : null;
		if ( null !== $min && $number < $min ) {
			/* translators: %s: smallest accepted value. */
			return sprintf( __( 'Enter %s or more.', 'liteforge-site-tools' ), $field['min'] );
		}
		if ( null !== $max && $number > $max ) {
			/* translators: %s: largest accepted value. */
			return sprintf( __( 'Enter %s or less.', 'liteforge-site-tools' ), $field['max'] );
		}
		if ( 'any' === strtolower( $field['step'] ) ) {
			return '';
		}
		$step  = is_numeric( $field['step'] ) && (float) $field['step'] > 0 ? (float) $field['step'] : 1.0;
		$base  = $min ?? ( is_numeric( $field['defaultValue'] ) ? (float) $field['defaultValue'] : 0.0 );
		$steps = ( $number - $base ) / $step;
		if ( abs( $steps - round( $steps ) ) > 1e-6 ) {
			/* translators: %s: step between accepted values. */
			return 1.0 === $step ? __( 'Enter a whole number.', 'liteforge-site-tools' ) : sprintf( __( 'Enter a value in steps of %s.', 'liteforge-site-tools' ), (string) $step );
		}
		return '';
	}

	/**
	 * Checks date and time limits, which compare correctly as text.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param string               $value Clean value.
	 * @return string
	 */
	private static function range_error( array $field, string $value ): string {
		// Times may come with or without seconds.
		$pad   = static fn( string $v ): string => 5 === strlen( $v ) ? $v . ':00' : $v;
		$value = $pad( $value );
		if ( '' !== $field['min'] && $value < $pad( $field['min'] ) ) {
			/* translators: %s: earliest accepted date or time. */
			return sprintf( __( 'Choose %s or later.', 'liteforge-site-tools' ), $field['min'] );
		}
		if ( '' !== $field['max'] && $value > $pad( $field['max'] ) ) {
			/* translators: %s: latest accepted date or time. */
			return sprintf( __( 'Choose %s or earlier.', 'liteforge-site-tools' ), $field['max'] );
		}
		return '';
	}

	/**
	 * Counts links in free-text answers.
	 *
	 * @param Definition                     $form   Form definition.
	 * @param array<string, string|string[]> $values Clean values.
	 * @return int
	 */
	public static function count_links( Definition $form, array $values ): int {
		$count = 0;
		foreach ( $form->fields as $field ) {
			if ( in_array( $field['fieldType'], array( 'text', 'textarea' ), true ) ) {
				$count += (int) preg_match_all( '~https?://|\bwww\.|\[url|<a\s~i', $values[ $field['name'] ] );
			}
		}
		return $count;
	}

	/**
	 * Turns valid answers into labelled rows for email and storage.
	 *
	 * @param Definition                          $form   Form definition.
	 * @param array<string, string|string[]>      $values Clean values.
	 * @param array<string, array<string, mixed>> $files  Checked files.
	 * @return array<int, array{name: string, label: string, type: string, value: string}>
	 */
	public static function rows( Definition $form, array $values, array $files ): array {
		$rows = array();
		foreach ( $form->fields as $field ) {
			$name  = $field['name'];
			$value = $values[ $name ] ?? '';
			switch ( $field['fieldType'] ) {
				case 'file':
					$text = $files[ $name ]['name'] ?? '';
					break;
				case 'checkbox':
					$text = '' === $value ? __( 'No', 'liteforge-site-tools' ) : __( 'Yes', 'liteforge-site-tools' );
					break;
				case 'select':
				case 'radio':
				case 'checkbox-group':
					$labels = array_column( Definition::options( $field ), 'label', 'value' );
					$text   = implode( ', ', array_map( static fn( $v ) => wp_strip_all_tags( (string) ( $labels[ $v ] ?? $v ) ), array_filter( (array) $value, static fn( $v ) => '' !== $v ) ) );
					break;
				default:
					$text = $value;
			}
			if ( '' !== $text ) {
				$rows[] = array(
					'name'  => $name,
					'label' => Definition::label( $field ),
					'type'  => $field['fieldType'],
					'value' => $text,
				);
			}
		}
		return $rows;
	}
}
