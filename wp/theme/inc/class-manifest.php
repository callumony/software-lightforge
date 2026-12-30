<?php
/**
 * Read access to the packaged content.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

/**
 * Loads content/manifest.json and the page files it lists.
 */
final class Manifest {

	private const HOST = 'https://liteforge.invalid';

	/**
	 * Decoded manifest.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $data = null;

	/**
	 * Returns the manifest.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		if ( null === self::$data ) {
			$file       = get_template_directory() . '/content/manifest.json';
			$json       = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local theme file.
			$data       = $json ? json_decode( $json, true ) : null;
			self::$data = is_array( $data ) && 1 === ( $data['version'] ?? 0 ) ? $data : array();
		}
		return self::$data;
	}

	/**
	 * Reads one packaged file listed in the manifest and checks its hash.
	 *
	 * @param string $path Path relative to the theme.
	 * @param string $hash Expected SHA-256.
	 * @return string|\WP_Error File contents.
	 */
	public static function read( string $path, string $hash ) {
		$base = wp_normalize_path( (string) realpath( get_template_directory() ) );
		$file = wp_normalize_path( (string) realpath( get_template_directory() . '/' . $path ) );
		if ( '' === $file || ! str_starts_with( $file, $base . '/' ) ) {
			return new \WP_Error( 'lftheme_missing', sprintf( /* translators: %s: file name */ __( 'A packaged file is missing: %s. Upload the theme again.', 'lf-theme' ), basename( $path ) ) );
		}
		$content = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local theme file.
		if ( ! hash_equals( $hash, hash( 'sha256', $content ) ) ) {
			return new \WP_Error( 'lftheme_changed', sprintf( /* translators: %s: file name */ __( 'A packaged file was changed: %s. Upload the theme again.', 'lf-theme' ), basename( $path ) ) );
		}
		return $content;
	}

	/**
	 * Gives Kadence blocks IDs that belong to the page, so opening the page does not change it.
	 *
	 * @param array<int, array<string, mixed>> $blocks  Parsed blocks.
	 * @param int                              $post_id Page ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function own_ids( array $blocks, int $post_id ): array {
		foreach ( $blocks as &$block ) {
			$old = $block['attrs']['uniqueID'] ?? '';
			if ( is_string( $old ) && preg_match( '/^1_[0-9a-f]{6}-[0-9a-f]{2}$/', $old ) ) {
				$new                        = $post_id . substr( $old, 1 );
				$block['attrs']['uniqueID'] = $new;
				$block['innerHTML']         = str_replace( $old, $new, $block['innerHTML'] );
				$block['innerContent']      = array_map( static fn( $chunk ) => is_string( $chunk ) ? str_replace( $old, $new, $chunk ) : $chunk, $block['innerContent'] );
			}
			$block['innerBlocks'] = self::own_ids( $block['innerBlocks'], $post_id );
		}
		return $blocks;
	}

	/**
	 * Replaces packaged placeholders in every attribute and in the saved HTML of a block tree.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<string, mixed>             $map    Lookup with `media`, `pages` and `ids`.
	 * @return array<int, array<string, mixed>>
	 */
	public static function resolve( array $blocks, array $map ): array {
		foreach ( $blocks as &$block ) {
			$block['attrs']     = self::resolve_value( $block['attrs'], $map );
			$block['innerHTML'] = self::resolve_text( $block['innerHTML'], $map );
			foreach ( $block['innerContent'] as &$chunk ) {
				if ( is_string( $chunk ) ) {
					$chunk = self::resolve_text( $chunk, $map );
				}
			}
			unset( $chunk );
			$block['innerBlocks'] = self::resolve( $block['innerBlocks'], $map );
		}
		return $blocks;
	}

	/**
	 * Resolves one attribute value.
	 *
	 * @param mixed                $value Attribute value.
	 * @param array<string, mixed> $map   Lookup.
	 * @return mixed
	 */
	private static function resolve_value( $value, array $map ) {
		if ( is_array( $value ) ) {
			return array_map( static fn( $v ) => self::resolve_value( $v, $map ), $value );
		}
		if ( is_int( $value ) && isset( $map['ids'][ $value ] ) ) {
			return $map['ids'][ $value ];
		}
		return is_string( $value ) ? self::resolve_text( $value, $map ) : $value;
	}

	/**
	 * Resolves placeholders in text.
	 *
	 * @param string               $text Text or HTML.
	 * @param array<string, mixed> $map  Lookup.
	 * @return string
	 */
	public static function resolve_text( string $text, array $map ): string {
		if ( ! str_contains( $text, self::HOST ) && ! str_contains( $text, 'wp-image-9' ) ) {
			return $text;
		}
		$text = (string) preg_replace_callback(
			'~' . preg_quote( self::HOST, '~' ) . '/(media|page)/([a-z0-9-]+)~',
			static fn( $m ) => 'media' === $m[1] ? ( $map['media'][ $m[2] ] ?? '' ) : ( $map['pages'][ $m[2] ] ?? home_url( '/' ) ),
			$text
		);
		return (string) preg_replace_callback( '/\bwp-image-(9\d{7})\b/', static fn( $m ) => 'wp-image-' . ( $map['ids'][ (int) $m[1] ] ?? $m[1] ), $text );
	}
}
