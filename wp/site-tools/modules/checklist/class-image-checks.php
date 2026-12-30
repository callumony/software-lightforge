<?php
/**
 * Checks of images.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Featured image, alternative text and file size. Each method is the callback of one check.
 */
final class Image_Checks {

	/**
	 * There is a featured image.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function featured( Content $content ): array {
		if ( ! post_type_supports( $content->type(), 'thumbnail' ) || ! current_theme_supports( 'post-thumbnails', $content->type() ) ) {
			return Result::skip( __( 'This kind of content has no featured image.', 'liteforge-site-tools' ) );
		}
		return $content->thumbnail()
			? Result::pass()
			: Result::fail( __( 'There is no featured image. Choose one in the page settings.', 'liteforge-site-tools' ), array( Result::issue( '', null, 'featured' ) ) );
	}

	/**
	 * Every image has alternative text or is marked as decorative.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function alt( Content $content ): array {
		$images = $content->markup()->images;
		$issues = array();
		foreach ( $images as $image ) {
			if ( '' === (string) $image['alt'] && ! $content->is_decorative( $image ) ) {
				$issues[] = Result::issue( self::name( $image ), $image['block'], '', Content::image_key( $image ) );
			}
		}
		return Result::from(
			$issues,
			/* translators: %d: number of images. */
			sprintf( _n( '%d image has no alternative text. Select it and describe what it shows, or mark it as decorative if it adds nothing but atmosphere.', '%d images have no alternative text. Select each one and describe what it shows, or mark it as decorative if it adds nothing but atmosphere.', count( $issues ), 'liteforge-site-tools' ), count( $issues ) )
		);
	}

	/**
	 * Alternative text is written for people and not a file name.
	 *
	 * @param Content $content Content.
	 * @return array Result.
	 */
	public static function alt_filename( Content $content ): array {
		$issues = array();
		foreach ( $content->markup()->images as $image ) {
			if ( '' !== (string) $image['alt'] && self::is_file_name( (string) $image['alt'], $image['src'] ) ) {
				/* translators: %s: alternative text. */
				$issues[] = Result::issue( sprintf( __( 'Alternative text “%s”', 'liteforge-site-tools' ), Result::brief( (string) $image['alt'] ) ), $image['block'] );
			}
		}
		return Result::from( $issues, __( 'The alternative text of an image is only its file name. Replace it with a short description of what the image shows.', 'liteforge-site-tools' ) );
	}

	/**
	 * Whether a text looks like a file name. "Red bicycle" for red-bicycle.jpg is a fine description and does not count.
	 *
	 * @param string $alt Alternative text.
	 * @param string $src Address of the image.
	 * @return bool
	 */
	private static function is_file_name( string $alt, string $src ): bool {
		if ( preg_match( '/\.(?:jpe?g|png|gif|webp|avif|heic|svg|bmp|tiff?)$/i', $alt ) ) {
			return true;
		}
		// Names that cameras, phones and screenshot tools give.
		if ( preg_match( '/^(?:img|image|dsc[nf]?|dscf|pict?|photo|pxl|mvimg|screen ?shot|untitled|unnamed|whatsapp image|scan|frame|artboard)[\s_-]*[\d\s_.:-]*$/i', $alt ) || preg_match( '/^[\d\s_x-]+$/i', $alt ) ) {
			return true;
		}
		$plain = static fn( string $text ): string => trim( (string) preg_replace( '/[\s_\-+.]+/u', ' ', mb_strtolower( $text ) ) );
		$file  = rawurldecode( pathinfo( (string) wp_parse_url( $src, PHP_URL_PATH ), PATHINFO_FILENAME ) );
		$file  = (string) preg_replace( '/(?:-(?:scaled|rotated|edited)|-e\d{13}|-\d{2,5}x\d{2,5})+$/i', '', $file );
		if ( '' === $file || $plain( $alt ) !== $plain( $file ) ) {
			return false;
		}
		// The same words as the file are a problem only when they are still joined together or carry a number.
		return ( ! str_contains( $alt, ' ' ) && preg_match( '/[_-]/', $alt ) ) || preg_match( '/\d/', $alt );
	}

	/**
	 * No image is much larger than a page needs.
	 *
	 * @param Content $content Content.
	 * @param array   $options size in KB and width in pixels.
	 * @return array Result.
	 */
	public static function large( Content $content, array $options ): array {
		$issues  = array();
		$unknown = 0;
		$seen    = array();
		foreach ( $content->markup()->images as $image ) {
			if ( isset( $seen[ $image['src'] ] ) ) {
				continue;
			}
			$seen[ $image['src'] ] = true;
			$file                  = self::file( $image['src'] );
			if ( null === $file ) {
				++$unknown;
				continue;
			}
			$size  = (int) filesize( $file );
			$width = (int) ( wp_getimagesize( $file )[0] ?? 0 );
			if ( $size > $options['size'] * KB_IN_BYTES ) {
				/* translators: 1: file name, 2: file size. */
				$issues[] = Result::issue( sprintf( __( '%1$s is %2$s', 'liteforge-site-tools' ), wp_basename( $file ), size_format( $size ) ), $image['block'] );
			} elseif ( $width > $options['width'] ) {
				/* translators: 1: file name, 2: width in pixels. */
				$issues[] = Result::issue( sprintf( __( '%1$s is %2$d pixels wide', 'liteforge-site-tools' ), wp_basename( $file ), $width ), $image['block'] );
			}
		}
		if ( $issues ) {
			/* translators: 1: file size, 2: width in pixels. */
			return Result::fail( sprintf( __( 'A very large image makes the page slow. Choose a smaller size in the image settings, or upload a smaller file: up to %1$s and %2$d pixels wide.', 'liteforge-site-tools' ), size_format( $options['size'] * KB_IN_BYTES ), $options['width'] ), $issues );
		}
		/* translators: %d: number of images. */
		return Result::pass( $unknown ? sprintf( _n( '%d image is not stored on this site, so its size is not known.', '%d images are not stored on this site, so their size is not known.', $unknown, 'liteforge-site-tools' ), $unknown ) : '' );
	}

	/**
	 * File of an image in the uploads folder.
	 *
	 * @param string $src Address.
	 * @return string|null Null when the image is elsewhere or missing.
	 */
	private static function file( string $src ): ?string {
		$uploads = wp_get_upload_dir();
		$path    = rawurldecode( (string) wp_parse_url( $src, PHP_URL_PATH ) );
		$folder  = trailingslashit( rawurldecode( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) ) );
		$host    = wp_parse_url( $src, PHP_URL_HOST );
		if ( ! str_starts_with( $path, $folder ) || validate_file( $path ) || ( $host && wp_parse_url( $uploads['baseurl'], PHP_URL_HOST ) !== $host ) ) {
			return null;
		}
		$file = trailingslashit( $uploads['basedir'] ) . substr( $path, strlen( $folder ) );
		return is_file( $file ) ? $file : null;
	}

	/**
	 * Name of an image for people.
	 *
	 * @param array{src: string} $image Entry of Markup::$images.
	 * @return string
	 */
	private static function name( array $image ): string {
		$name = rawurldecode( wp_basename( (string) wp_parse_url( $image['src'], PHP_URL_PATH ) ) );
		return '' !== $name ? $name : __( 'Image without a file', 'liteforge-site-tools' );
	}
}
