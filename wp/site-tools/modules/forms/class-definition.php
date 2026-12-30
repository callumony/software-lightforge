<?php
/**
 * Form definitions read from saved blocks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * One form as its author saved it. Requests are checked against this and never describe the form themselves.
 */
final class Definition {

	/**
	 * Names that WordPress or this module reads from a request.
	 */
	private const RESERVED = array( 'action', 'rest_route' );

	/**
	 * Creates a definition.
	 *
	 * @param string                           $id         Form identifier.
	 * @param array<string, mixed>             $attributes Block attributes with defaults applied.
	 * @param array<int, array<string, mixed>> $fields     Attributes of each field, with a normalized name.
	 * @param int                              $page_id    Page the form was shown on, or 0 when it was not a single page.
	 */
	private function __construct(
		public readonly string $id,
		public readonly array $attributes,
		public readonly array $fields,
		public readonly int $page_id
	) {}

	/**
	 * Finds a form in the saved content it came from: a post, a saved form or a block template.
	 *
	 * @param string $form_id       Form identifier.
	 * @param int    $post_id       Post holding the form, or 0.
	 * @param string $template      Block template identifier, or an empty string.
	 * @param bool   $allow_private Whether content that is not public may be searched.
	 * @param int    $page_id       Page the form was shown on, or 0.
	 * @return self|null
	 */
	public static function locate( string $form_id, int $post_id, string $template, bool $allow_private, int $page_id ): ?self {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( $post && ( $allow_private || self::is_public( $post ) ) ) {
			$block = self::search( parse_blocks( $post->post_content ), $form_id );
			if ( $block ) {
				return self::from_block( $block, $page_id );
			}
		}
		$template = '' === $template ? null : get_block_template( $template );
		$block    = $template ? self::search( parse_blocks( $template->content ), $form_id ) : null;
		return $block ? self::from_block( $block, $page_id ) : null;
	}

	/**
	 * Whether anyone may see the forms in a post. Saved forms have no page of their own but are public once published.
	 *
	 * @param \WP_Post $post Post to check.
	 * @return bool
	 */
	public static function is_public( \WP_Post $post ): bool {
		return ( is_post_publicly_viewable( $post ) || ( Library::POST_TYPE === $post->post_type && 'publish' === $post->post_status ) ) && '' === $post->post_password;
	}

	/**
	 * Searches blocks, following synced patterns, template parts and registered patterns.
	 *
	 * @param array<int, array<string, mixed>> $blocks  Parsed blocks.
	 * @param string                           $form_id Form identifier.
	 * @param array<string, bool>              $seen    References already followed, to stop loops.
	 * @return array<string, mixed>|null
	 */
	private static function search( array $blocks, string $form_id, array &$seen = array() ): ?array {
		foreach ( $blocks as $block ) {
			if ( 'liteforge/form' === $block['blockName'] && self::form_id( $block['attrs'] ) === $form_id ) {
				return $block;
			}
			$inner = $block['innerBlocks'];
			$key   = $block['blockName'] . wp_json_encode( array( $block['attrs']['ref'] ?? '', $block['attrs']['slug'] ?? '', $block['attrs']['theme'] ?? '' ) );
			if ( ! $inner && ! isset( $seen[ $key ] ) ) {
				$content = self::referenced_content( $block );
				if ( '' !== $content ) {
					$seen[ $key ] = true;
					$inner        = parse_blocks( $content );
				}
			}
			$found = $inner ? self::search( $inner, $form_id, $seen ) : null;
			if ( $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Saved content that a block points to.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return string
	 */
	private static function referenced_content( array $block ): string {
		$attrs = $block['attrs'];
		switch ( $block['blockName'] ) {
			case 'core/block':
				$post = get_post( (int) ( $attrs['ref'] ?? 0 ) );
				return $post && 'wp_block' === $post->post_type && 'publish' === $post->post_status ? $post->post_content : '';
			case 'core/template-part':
				$part = get_block_template( ( $attrs['theme'] ?? get_stylesheet() ) . '//' . ( $attrs['slug'] ?? '' ), 'wp_template_part' );
				return $part ? (string) $part->content : '';
			case 'core/pattern':
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $attrs['slug'] ?? '' ) );
				return (string) ( $pattern['content'] ?? '' );
		}
		return '';
	}

	/**
	 * Builds a definition from a parsed form block.
	 *
	 * @param array<string, mixed> $block   Parsed block.
	 * @param int                  $page_id Page the form was shown on.
	 * @return self
	 */
	private static function from_block( array $block, int $page_id ): self {
		$fields = array();
		self::collect_fields( $block['innerBlocks'], $fields );
		return new self( self::form_id( $block['attrs'] ), self::with_defaults( 'liteforge/form', $block['attrs'] ), $fields, $page_id );
	}

	/**
	 * Gathers fields at any depth, including those in synced patterns.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, array<string, mixed>> $fields Fields found so far.
	 * @param int                              $depth  Number of references followed.
	 * @return void
	 */
	private static function collect_fields( array $blocks, array &$fields, int $depth = 0 ): void {
		foreach ( $blocks as $block ) {
			if ( 'liteforge/form-field' === $block['blockName'] ) {
				$attrs         = self::with_defaults( 'liteforge/form-field', $block['attrs'] );
				$attrs['name'] = self::field_name( $attrs );
				$fields[]      = $attrs;
				continue;
			}
			$inner = $block['innerBlocks'];
			if ( ! $inner && $depth < 5 ) {
				$content = self::referenced_content( $block );
				if ( '' !== $content ) {
					self::collect_fields( parse_blocks( $content ), $fields, $depth + 1 );
				}
			}
			self::collect_fields( $inner, $fields, $depth );
		}
	}

	/**
	 * Applies block type defaults and drops attributes of the wrong type.
	 *
	 * @param string               $name  Block name.
	 * @param array<string, mixed> $attrs Saved attributes.
	 * @return array<string, mixed>
	 */
	private static function with_defaults( string $name, array $attrs ): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		return $type ? $type->prepare_attributes_for_render( $attrs ) : $attrs;
	}

	/**
	 * Form identifier for a block, with a fixed fallback for hand-written markup.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return string
	 */
	public static function form_id( array $attrs ): string {
		$id = $attrs['formId'] ?? '';
		$id = is_string( $id ) ? preg_replace( '/[^A-Za-z0-9_-]+/', '-', $id ) : '';
		return '' === $id ? 'form' : $id;
	}

	/**
	 * Request-safe field name. PHP rewrites dots, spaces and brackets, so both sides use this form.
	 *
	 * @param array<string, mixed> $attrs Field attributes.
	 * @return string
	 */
	public static function field_name( array $attrs ): string {
		$name = trim( (string) preg_replace( '/[^A-Za-z0-9_-]+/', '_', (string) ( $attrs['name'] ?? '' ) ), '_' );
		if ( '' === $name ) {
			$name = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( wp_strip_all_tags( (string) ( $attrs['label'] ?? '' ) ) ) ) ), '-' );
		}
		if ( '' === $name ) {
			$name = (string) ( $attrs['fieldType'] ?? 'text' );
		}
		return in_array( strtolower( $name ), self::RESERVED, true ) || str_starts_with( strtolower( $name ), 'lfst_' ) ? 'field-' . $name : $name;
	}

	/**
	 * Plain-text label of a field, falling back to its name.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @return string
	 */
	public static function label( array $field ): string {
		$label = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $field['label'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return '' === $label ? $field['name'] : $label;
	}

	/**
	 * Options of a field as clean string pairs.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @return array<int, array{label: string, value: string, selected: bool}>
	 */
	public static function options( array $field ): array {
		$options = array();
		foreach ( is_array( $field['options'] ?? null ) ? $field['options'] : array() as $option ) {
			if ( is_array( $option ) ) {
				$label     = (string) ( $option['label'] ?? $option['value'] ?? '' );
				$options[] = array(
					'label'    => $label,
					'value'    => (string) ( $option['value'] ?? $label ),
					'selected' => ! empty( $option['selected'] ),
				);
			}
		}
		return $options;
	}

	/**
	 * Value a single checkbox submits when ticked.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @return string
	 */
	public static function checkbox_value( array $field ): string {
		return '' === $field['defaultValue'] ? 'on' : $field['defaultValue'];
	}

	/**
	 * Element id of the form, used for the redirect back without JavaScript.
	 *
	 * @return string
	 */
	public function dom_id(): string {
		return empty( $this->attributes['anchor'] ) ? $this->id : $this->attributes['anchor'];
	}

	/**
	 * Message shown after delivery.
	 *
	 * @return string
	 */
	public function success_message(): string {
		$message = trim( wp_strip_all_tags( $this->attributes['successMessage'] ) );
		return '' === $message ? __( 'Thank you. Your message has been sent.', 'liteforge-site-tools' ) : $message;
	}

	/**
	 * Message shown when a message could not be delivered.
	 *
	 * @return string
	 */
	public function error_message(): string {
		$message = trim( wp_strip_all_tags( $this->attributes['errorMessage'] ) );
		return '' === $message ? __( 'We could not send your message. Please try again later.', 'liteforge-site-tools' ) : $message;
	}

	/**
	 * Address to open after success. Anything outside this site is ignored.
	 *
	 * @return string Address, or an empty string.
	 */
	public function redirect(): string {
		$url = trim( $this->attributes['redirect'] );
		if ( '' === $url ) {
			return '';
		}
		if ( ! preg_match( '#^(https?:)?/#i', $url ) ) {
			$url = home_url( '/' . $url );
		}
		return wp_validate_redirect( sanitize_url( $url, array( 'http', 'https' ) ), '' );
	}
}
