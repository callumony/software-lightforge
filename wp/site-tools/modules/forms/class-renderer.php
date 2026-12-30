<?php
/**
 * Block output.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the form blocks and prints them.
 */
final class Renderer {

	/**
	 * Inline markup allowed in labels, options and the submit button.
	 */
	private const INLINE = array(
		'a'      => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'br'     => array(),
		'span'   => array( 'class' => true ),
	);

	private const TEXT_TYPES = array( 'text', 'email', 'tel', 'url' );

	/**
	 * Registers the blocks.
	 *
	 * @return void
	 */
	public static function register_blocks(): void {
		register_block_type( LFST_DIR . 'build/form', array( 'render_callback' => array( self::class, 'form' ) ) );
		register_block_type( LFST_DIR . 'build/form-field', array( 'render_callback' => array( self::class, 'field' ) ) );
		register_block_type( LFST_DIR . 'build/form-submit', array( 'render_callback' => array( self::class, 'submit' ) ) );
		register_block_type( LFST_DIR . 'build/form-embed', array( 'render_callback' => array( Library::class, 'render_block' ) ) );
	}

	/**
	 * Prints a form.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Rendered inner blocks.
	 * @param \WP_Block            $block      Block instance.
	 * @return string
	 */
	public static function form( array $attributes, string $content, \WP_Block $block ): string {
		if ( is_feed() ) {
			return '';
		}
		global $_wp_current_template_id;
		$form_id = Definition::form_id( $attributes );
		$post    = get_post( $block->context['postId'] ?? null );
		$page_id = is_singular() ? get_queried_object_id() : 0;
		$token   = Token::issue( $form_id, $post ? $post->ID : 0, (string) $_wp_current_template_id, $post && ! Definition::is_public( $post ), $page_id, false );
		$result  = Submission::result( $form_id );
		$error   = trim( wp_strip_all_tags( $attributes['errorMessage'] ) );
		$config  = array(
			'formId'   => $form_id,
			'submit'   => rest_url( 'liteforge/v1/forms/submit' ),
			'token'    => rest_url( 'liteforge/v1/forms/token' ),
			'maxBytes' => Uploads::max_bytes(),
			'sending'  => __( 'Sending…', 'liteforge-site-tools' ),
			'error'    => '' === $error ? __( 'We could not send your message. Please try again later.', 'liteforge-site-tools' ) : $error,
			/* translators: %s: file size, for example 5 MB. */
			'tooLarge' => sprintf( __( 'Choose a file smaller than %s.', 'liteforge-site-tools' ), size_format( Uploads::max_bytes() ) ),
		);
		$extra   = array(
			'action'         => admin_url( 'admin-post.php?action=lfst_form' ),
			'method'         => 'post',
			'data-lfst-form' => (string) wp_json_encode( $config ),
		);
		if ( empty( $attributes['anchor'] ) ) {
			$extra['id'] = $form_id;
		}
		if ( str_contains( $content, 'type="file"' ) ) {
			$extra['enctype'] = 'multipart/form-data';
		}
		return sprintf(
			'<form %1$s>%2$s<div class="lfst-form-check" aria-hidden="true"><label>%3$s<input type="text" name="%4$s" value="" tabindex="-1" autocomplete="off"></label><input type="hidden" name="%5$s" value="%6$s"></div><p class="lfst-form-status" role="status" aria-live="polite"%7$s>%8$s</p></form>',
			get_block_wrapper_attributes( $extra ),
			$content,
			esc_html__( 'Leave this field empty', 'liteforge-site-tools' ),
			esc_attr( Submission::HONEYPOT_FIELD ),
			esc_attr( Submission::TOKEN_FIELD ),
			esc_attr( $token ),
			$result ? ' data-state="' . ( 'sent' === $result['code'] ? 'success' : 'error' ) . '"' : '',
			self::inert( esc_html( $result['message'] ?? '' ) )
		);
	}

	/**
	 * Prints a field.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Unused inner content.
	 * @param \WP_Block            $block      Block instance.
	 * @return string
	 */
	public static function field( array $attributes, string $content, \WP_Block $block ): string {
		unset( $content );
		$form_id = Definition::form_id( array( 'formId' => $block->context['liteforge/formId'] ?? '' ) );
		$field   = $attributes;
		$type    = $field['fieldType'];
		$name    = Definition::field_name( $field );
		if ( 'hidden' === $type ) {
			return sprintf( '<div %s hidden><input type="hidden" name="%s" value="%s"></div>', get_block_wrapper_attributes(), esc_attr( $name ), esc_attr( $field['defaultValue'] ) );
		}
		$result = Submission::result( $form_id );
		$id     = (string) preg_replace( '/\s+/', '-', trim( $field['fieldId'] ) );
		$id     = '' === $id ? $form_id . '-' . $name : $id;
		$error  = $result['errors'][ $name ] ?? '';
		$is_set = 'radio' === $type || 'checkbox-group' === $type;
		$common = array( 'name' => 'checkbox-group' === $type ? $name . '[]' : $name );
		$value  = $result && 'sent' !== $result['code'] ? ( $result['values'][ $name ] ?? '' ) : self::initial_value( $field, $name );

		$describedby = trim( ( '' === $field['help'] ? '' : $id . '-help ' ) . ( '' === $error ? '' : $id . '-error' ) );
		if ( '' !== $describedby ) {
			$common['aria-describedby'] = $describedby;
		}
		if ( '' !== $error ) {
			$common['aria-invalid'] = 'true';
			// Without JavaScript this is what moves focus to the first error.
			if ( array_key_first( $result['errors'] ) === $name ) {
				$common['autofocus'] = true;
			}
		}
		if ( $field['required'] && 'checkbox-group' !== $type ) {
			$common['required'] = true;
		}
		if ( '' !== $field['autocomplete'] && ! $is_set ) {
			$common['autocomplete'] = $field['autocomplete'];
		}

		$label = wp_kses( $field['label'], self::INLINE );
		$class = $field['hideLabel'] ? ' class="lfst-visually-hidden"' : '';
		$html  = $is_set
			? '<fieldset><legend' . $class . '>' . $label . '</legend>' . self::choices( $field, $id, $common, (array) $value ) . '</fieldset>'
			: '<label for="' . esc_attr( $id ) . '"' . $class . '>' . $label . '</label>' . self::control( $field, array( 'id' => $id ) + $common, (string) $value );
		if ( '' !== $field['help'] ) {
			$html .= '<p class="lfst-field-help" id="' . esc_attr( $id ) . '-help">' . wp_kses( $field['help'], self::INLINE ) . '</p>';
		}
		if ( '' !== $error ) {
			$html .= '<p class="lfst-field-error" id="' . esc_attr( $id ) . '-error">' . self::inert( esc_html( $error ) ) . '</p>';
		}
		return '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * Prints the submit button.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function submit( array $attributes ): string {
		$text = trim( $attributes['text'] );
		return '<button ' . get_block_wrapper_attributes( array( 'type' => 'submit' ) ) . '>' . ( '' === $text ? esc_html__( 'Send', 'liteforge-site-tools' ) : wp_kses( $text, self::INLINE ) ) . '</button>';
	}

	/**
	 * Value shown before the visitor types anything.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @param string               $name  Normalized name.
	 * @return string|string[]
	 */
	private static function initial_value( array $field, string $name ) {
		$type     = $field['fieldType'];
		$options  = Definition::options( $field );
		$selected = array_column( array_filter( $options, static fn( array $o ) => $o['selected'] ), 'value' );
		if ( 'checkbox' === $type ) {
			return $selected ? Definition::checkbox_value( $field ) : '';
		}
		if ( 'checkbox-group' === $type || 'radio' === $type ) {
			return $selected ? $selected : ( '' === (string) $field['defaultValue'] ? array() : array( $field['defaultValue'] ) );
		}
		if ( $field['allowPrefill'] && 'file' !== $type ) {
			// WordPress uses addresses such as ?name=x itself, so a prefixed form is accepted too.
			$query = $_GET[ 'lfst_' . $name ] ?? $_GET[ $name ] ?? null; // phpcs:ignore WordPress.Security
			$query = is_string( $query ) ? mb_substr( wp_check_invalid_utf8( wp_unslash( $query ) ), 0, 500 ) : '';
			if ( '' !== $query && ( 'select' !== $type || in_array( $query, array_column( $options, 'value' ), true ) ) ) {
				return $query;
			}
		}
		return 'select' === $type && $selected ? $selected[0] : $field['defaultValue'];
	}

	/**
	 * Prints an input, select or textarea.
	 *
	 * @param array<string, mixed>       $field Field attributes.
	 * @param array<string, string|true> $atts  Shared HTML attributes.
	 * @param string                     $value Current value.
	 * @return string
	 */
	private static function control( array $field, array $atts, string $value ): string {
		$type = $field['fieldType'];
		if ( 'select' === $type ) {
			$html = '';
			foreach ( Definition::options( $field ) as $option ) {
				$html .= '<option value="' . esc_attr( $option['value'] ) . '"' . ( $option['value'] === $value ? ' selected' : '' ) . '>' . esc_html( wp_strip_all_tags( $option['label'] ) ) . '</option>';
			}
			return '<select' . self::attributes( $atts ) . '>' . $html . '</select>';
		}
		if ( '' !== $field['placeholder'] && in_array( $type, array( 'text', 'email', 'tel', 'url', 'number', 'textarea' ), true ) ) {
			$atts['placeholder'] = $field['placeholder'];
		}
		if ( 'textarea' === $type || in_array( $type, self::TEXT_TYPES, true ) ) {
			foreach ( array( 'minLength', 'maxLength' ) as $key ) {
				if ( ! empty( $field[ $key ] ) ) {
					$atts[ strtolower( $key ) ] = (string) (int) $field[ $key ];
				}
			}
		}
		if ( 'textarea' === $type ) {
			if ( ! empty( $field['rows'] ) ) {
				$atts['rows'] = (string) (int) $field['rows'];
			}
			// The first line break after the tag is ignored by browsers, so one is added to protect the visitor's own.
			return '<textarea' . self::attributes( $atts ) . '>' . ( str_starts_with( $value, "\n" ) ? "\n" : '' ) . self::inert( esc_textarea( $value ) ) . '</textarea>';
		}
		if ( in_array( $type, self::TEXT_TYPES, true ) && '' !== $field['pattern'] ) {
			$atts['pattern'] = $field['pattern'];
		}
		if ( in_array( $type, array( 'number', 'date', 'time' ), true ) ) {
			foreach ( array( 'min', 'max', 'step' ) as $key ) {
				if ( '' !== $field[ $key ] ) {
					$atts[ $key ] = $field[ $key ];
				}
			}
		}
		if ( 'file' === $type ) {
			$atts['accept'] = '' === $field['accept'] ? '.' . implode( ',.', Uploads::allowed( $field ) ) : $field['accept'];
		} elseif ( 'checkbox' === $type ) {
			$atts['value'] = Definition::checkbox_value( $field );
			if ( '' !== $value ) {
				$atts['checked'] = true;
			}
		} elseif ( '' !== $value ) {
			$atts['value'] = $value;
		}
		return '<input type="' . esc_attr( $type ) . '"' . self::attributes( $atts ) . '>';
	}

	/**
	 * Prints radio buttons or a group of checkboxes.
	 *
	 * @param array<string, mixed>       $field Field attributes.
	 * @param string                     $id    Base id.
	 * @param array<string, string|true> $atts  Shared HTML attributes.
	 * @param string[]                   $value Selected values.
	 * @return string
	 */
	private static function choices( array $field, string $id, array $atts, array $value ): string {
		$html = '';
		foreach ( Definition::options( $field ) as $i => $option ) {
			$own = array(
				'id'    => $id . '-' . ( $i + 1 ),
				'value' => $option['value'],
			) + $atts;
			if ( $i > 0 ) {
				unset( $own['autofocus'] );
			}
			if ( in_array( $option['value'], $value, true ) ) {
				$own['checked'] = true;
			}
			$html .= '<div class="lfst-option"><input type="' . ( 'radio' === $field['fieldType'] ? 'radio' : 'checkbox' ) . '"' . self::attributes( $own ) . '><label for="' . esc_attr( $own['id'] ) . '">' . wp_kses( $option['label'], self::INLINE ) . '</label></div>';
		}
		return $html;
	}

	/**
	 * Builds an HTML attribute string.
	 *
	 * @param array<string, string|true> $atts Attributes; true prints the name only.
	 * @return string
	 */
	private static function attributes( array $atts ): string {
		$html = '';
		foreach ( $atts as $name => $value ) {
			$html .= ' ' . $name . ( true === $value ? '' : '="' . ( 'name' === $name ? esc_attr( $value ) : self::inert( esc_attr( $value ) ) ) . '"' );
		}
		return $html;
	}

	/**
	 * Protects visitor text from the filters WordPress applies to finished content.
	 *
	 * Shortcodes run after blocks are rendered, so a visitor could otherwise run one by typing it into a form. Dots and
	 * dashes are encoded so that they are not turned into typographic characters.
	 *
	 * @param string $escaped Escaped HTML text.
	 * @return string
	 */
	private static function inert( string $escaped ): string {
		return strtr(
			$escaped,
			array(
				'['  => '&#91;',
				']'  => '&#93;',
				'--' => '&#45;&#45;',
				'..' => '&#46;&#46;',
			)
		);
	}
}
