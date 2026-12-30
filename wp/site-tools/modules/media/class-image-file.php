<?php
/**
 * Image file inspection.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

defined( 'ABSPATH' ) || exit;

// These functions read and write image bytes in the uploads folder, where WP_Filesystem would load whole files over FTP.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Reads what WordPress image editors do not expose: animation, colour profiles, WebP chunks and visual difference.
 */
final class Image_File {

	/** Blocks compared per axis. */
	private const GRID = 24;

	/** Width and height of a compared block in pixels. */
	private const BLOCK = 8;

	/** Lowest accepted structural similarity, averaged over the image. */
	private const MIN_AVERAGE = 0.8;

	/** Lowest accepted structural similarity of the worst twentieth of the image. */
	private const MIN_WORST = 0.45;

	/** Highest accepted colour shift (0-255) of the worst twentieth of the image. */
	private const MAX_COLOUR = 24;

	/**
	 * Whether a PNG file is animated.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	public static function is_animated_png( string $path ): bool {
		foreach ( self::png_chunks( $path, array( 'acTL' ) ) as $type => $data ) {
			return 'acTL' === $type;
		}
		return false;
	}

	/**
	 * Reads named PNG chunks that come before the image data.
	 *
	 * @param string   $path  File path.
	 * @param string[] $names Chunk types to return.
	 * @return array<string, string>
	 */
	private static function png_chunks( string $path, array $names ): array {
		$found  = array();
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return $found;
		}
		if ( "\x89PNG\r\n\x1a\n" === fread( $handle, 8 ) ) {
			while ( true ) {
				$head = (string) fread( $handle, 8 );
				if ( 8 !== strlen( $head ) ) {
					break;
				}
				$length = unpack( 'N', $head )[1];
				$type   = substr( $head, 4 );
				if ( 'IDAT' === $type || $length > 4 * MB_IN_BYTES ) {
					break;
				}
				if ( in_array( $type, $names, true ) ) {
					$found[ $type ] = $length ? (string) fread( $handle, $length ) : '';
					fseek( $handle, 4, SEEK_CUR );
				} else {
					fseek( $handle, $length + 4, SEEK_CUR );
				}
			}
		}
		fclose( $handle );
		return $found;
	}

	/**
	 * Returns an embedded RGB colour profile that is not plain sRGB, which is what browsers assume without one.
	 *
	 * @param string $path File path.
	 * @param string $mime Image type.
	 * @return string Profile bytes, or an empty string.
	 */
	public static function colour_profile( string $path, string $mime ): string {
		$profile = '';
		if ( 'image/png' === $mime ) {
			$chunk = self::png_chunks( $path, array( 'iCCP' ) )['iCCP'] ?? '';
			$start = strpos( $chunk, "\0" );
			if ( false !== $start ) {
				$profile = (string) @gzuncompress( substr( $chunk, $start + 2 ), MB_IN_BYTES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Damaged profiles are ignored.
			}
		} elseif ( 'image/jpeg' === $mime ) {
			$profile = self::jpeg_profile( $path );
		}
		$is_rgb  = strlen( $profile ) > 128 && 'RGB ' === substr( $profile, 16, 4 );
		$is_srgb = str_contains( $profile, 'sRGB' ) || str_contains( $profile, "\0s\0R\0G\0B" );
		return $is_rgb && ! $is_srgb && strlen( $profile ) <= 64 * KB_IN_BYTES ? $profile : '';
	}

	/**
	 * Joins the colour profile segments of a JPEG file.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	private static function jpeg_profile( string $path ): string {
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return '';
		}
		$parts = array();
		if ( "\xFF\xD8" === fread( $handle, 2 ) ) {
			while ( true ) {
				$head = (string) fread( $handle, 4 );
				if ( 4 !== strlen( $head ) ) {
					break;
				}
				$length = unpack( 'n', $head, 2 )[1];
				if ( "\xFF" !== $head[0] || "\xDA" === $head[1] || $length < 2 ) {
					break;
				}
				$next = ftell( $handle ) + $length - 2;
				if ( "\xE2" === $head[1] && $length > 16 ) {
					$data = (string) fread( $handle, $length - 2 );
					if ( str_starts_with( $data, "ICC_PROFILE\0" ) ) {
						$parts[ ord( $data[12] ) ] = substr( $data, 14 );
					}
				}
				fseek( $handle, $next );
			}
		}
		fclose( $handle );
		ksort( $parts );
		return implode( '', $parts );
	}

	/**
	 * Removes camera, location and editing data from a WebP file and adds a colour profile when the editor dropped it.
	 *
	 * @param string $path    WebP file path. It is rewritten in place.
	 * @param string $profile Colour profile bytes, or an empty string.
	 * @return bool Whether the file is a readable WebP file.
	 */
	public static function clean_webp( string $path, string $profile = '' ): bool {
		$bytes = (string) file_get_contents( $path );
		if ( strlen( $bytes ) < 20 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			return false;
		}
		$chunks = array();
		$offset = 12;
		$total  = strlen( $bytes );
		while ( $offset + 8 <= $total ) {
			$length = unpack( 'V', $bytes, $offset + 4 )[1];
			if ( $offset + 8 + $length > $total ) {
				return false;
			}
			$chunks[] = array( substr( $bytes, $offset, 4 ), substr( $bytes, $offset + 8, $length ) );
			$offset  += 8 + $length + ( $length % 2 );
		}
		$types   = array_column( $chunks, 0 );
		$profile = in_array( 'ICCP', $types, true ) ? '' : $profile;
		if ( '' === $profile && ! array_intersect( array( 'EXIF', 'XMP ' ), $types ) ) {
			return true;
		}
		$chunks = array_values( array_filter( $chunks, static fn( $chunk ) => ! in_array( $chunk[0], array( 'EXIF', 'XMP ' ), true ) ) );
		if ( 'VP8X' !== $chunks[0][0] ) {
			$size = wp_getimagesize( $path );
			if ( ! $size ) {
				return false;
			}
			$alpha = 'VP8L' === $chunks[0][0] && ( ord( $chunks[0][1][4] ) & 0x10 ) ? 0x10 : 0;
			array_unshift( $chunks, array( 'VP8X', chr( $alpha ) . "\0\0\0" . substr( pack( 'V', $size[0] - 1 ), 0, 3 ) . substr( pack( 'V', $size[1] - 1 ), 0, 3 ) ) );
		}
		$flags = ord( $chunks[0][1][0] ) & ~0x0C;
		if ( '' !== $profile ) {
			$flags |= 0x20;
			array_splice( $chunks, 1, 0, array( array( 'ICCP', $profile ) ) );
		}
		$chunks[0][1][0] = chr( $flags );
		$body            = 'WEBP';
		foreach ( $chunks as list( $type, $data ) ) {
			$body .= $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
		}
		return false !== file_put_contents( $path, 'RIFF' . pack( 'V', strlen( $body ) ) . $body );
	}

	/**
	 * Whether an image of this many pixels can be decoded in the memory that is left.
	 *
	 * @param int $pixels Width times height.
	 * @param int $copies Copies held at once.
	 * @return bool
	 */
	public static function fits_memory( int $pixels, int $copies = 2 ): bool {
		wp_raise_memory_limit( 'image' );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit <= 0 || $pixels * 5 * $copies < $limit - memory_get_usage( true ) - 16 * MB_IN_BYTES;
	}

	/**
	 * Writes a pixel-exact WebP copy of a PNG file. WordPress image editors cannot be asked for one.
	 *
	 * @param string $png    PNG file path.
	 * @param string $target WebP file path to write.
	 * @return bool
	 */
	public static function lossless_webp( string $png, string $target ): bool {
		if ( ! defined( 'IMG_WEBP_LOSSLESS' ) || ! function_exists( 'imagewebp' ) ) {
			return false;
		}
		$image = self::decode( $png );
		if ( ! $image ) {
			return false;
		}
		imagesavealpha( $image, true );
		return (bool) @imagewebp( $image, $target, IMG_WEBP_LOSSLESS ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- The result is checked.
	}

	/**
	 * Rewrites an indexed PNG with full colours. PHP cannot turn an indexed image into WebP.
	 *
	 * @param string $path PNG file path. It is rewritten in place.
	 * @return void
	 */
	public static function expand_palette( string $path ): void {
		// Byte 25 of a PNG file is its colour type, and 3 means indexed.
		if ( "\x03" !== file_get_contents( $path, false, null, 25, 1 ) ) {
			return;
		}
		$image = self::decode( $path );
		if ( $image ) {
			imagesavealpha( $image, true );
			imagepng( $image, $path, 1 );
		}
	}

	/**
	 * Decodes a file into a true-colour GD image.
	 *
	 * @param string $path File path.
	 * @return \GdImage|null
	 */
	private static function decode( string $path ): ?\GdImage {
		$size = wp_getimagesize( $path );
		if ( ! $size || ! function_exists( 'imagecreatefromstring' ) || ! self::fits_memory( $size[0] * $size[1], 1 ) ) {
			return null;
		}
		$image = @imagecreatefromstring( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A damaged file returns false.
		if ( ! $image ) {
			return null;
		}
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		return $image;
	}

	/**
	 * Measures how much a converted file differs from the file it would replace, on evenly spaced sample blocks.
	 *
	 * @param string $before Current file.
	 * @param string $after  Converted file.
	 * @return array{average: float, worst: float, colour: float}|null Null when the files cannot be compared.
	 */
	public static function difference( string $before, string $after ): ?array {
		$a = self::decode( $before );
		$b = $a ? self::decode( $after ) : null;
		if ( ! $a || ! $b || imagesx( $a ) !== imagesx( $b ) || imagesy( $a ) !== imagesy( $b ) ) {
			return null;
		}
		$width  = imagesx( $a );
		$height = imagesy( $a );
		if ( $width < self::BLOCK || $height < self::BLOCK ) {
			return null;
		}
		$columns = min( self::GRID, intdiv( $width, self::BLOCK ) );
		$rows    = min( self::GRID, intdiv( $height, self::BLOCK ) );
		$scores  = array();
		$colours = array();
		for ( $row = 0; $row < $rows; $row++ ) {
			$top = $rows > 1 ? intdiv( $row * ( $height - self::BLOCK ), $rows - 1 ) : 0;
			for ( $column = 0; $column < $columns; $column++ ) {
				$left                 = $columns > 1 ? intdiv( $column * ( $width - self::BLOCK ), $columns - 1 ) : 0;
				list( $score, $tint ) = self::compare_block( $a, $b, $left, $top );
				$scores[]             = $score;
				$colours[]            = $tint;
			}
		}
		sort( $scores );
		rsort( $colours );
		$worst = max( 1, intdiv( count( $scores ), 20 ) );
		return array(
			'average' => array_sum( $scores ) / count( $scores ),
			'worst'   => array_sum( array_slice( $scores, 0, $worst ) ) / $worst,
			'colour'  => array_sum( array_slice( $colours, 0, $worst ) ) / $worst,
		);
	}

	/**
	 * Whether a converted file looks the same as the file it would replace. An automatic estimate, not a promise.
	 *
	 * @param string $before Current file.
	 * @param string $after  Converted file.
	 * @return bool True as well when the files cannot be compared, for example because of their size.
	 */
	public static function looks_same( string $before, string $after ): bool {
		$difference = self::difference( $before, $after );
		return ! $difference || ( $difference['average'] >= self::MIN_AVERAGE && $difference['worst'] >= self::MIN_WORST && $difference['colour'] <= self::MAX_COLOUR );
	}

	/**
	 * Compares one block: structural similarity of brightness, and mean colour shift including transparency.
	 *
	 * @param \GdImage $a    First image.
	 * @param \GdImage $b    Second image.
	 * @param int      $left Left edge of the block.
	 * @param int      $top  Top edge of the block.
	 * @return array{0: float, 1: float}
	 */
	private static function compare_block( \GdImage $a, \GdImage $b, int $left, int $top ): array {
		$sum_a  = 0;
		$sum_b  = 0;
		$sum_aa = 0;
		$sum_bb = 0;
		$sum_ab = 0;
		$colour = 0;
		for ( $y = $top; $y < $top + self::BLOCK; $y++ ) {
			for ( $x = $left; $x < $left + self::BLOCK; $x++ ) {
				list( $luma_a, $blue_a, $red_a, $alpha_a ) = self::pixel( imagecolorat( $a, $x, $y ) );
				list( $luma_b, $blue_b, $red_b, $alpha_b ) = self::pixel( imagecolorat( $b, $x, $y ) );

				$sum_a  += $luma_a;
				$sum_b  += $luma_b;
				$sum_aa += $luma_a * $luma_a;
				$sum_bb += $luma_b * $luma_b;
				$sum_ab += $luma_a * $luma_b;
				$colour += max( abs( $blue_a - $blue_b ), abs( $red_a - $red_b ), 255 * abs( $alpha_a - $alpha_b ) );
			}
		}
		$count      = self::BLOCK * self::BLOCK;
		$mean_a     = $sum_a / $count;
		$mean_b     = $sum_b / $count;
		$variance_a = $sum_aa / $count - $mean_a * $mean_a;
		$variance_b = $sum_bb / $count - $mean_b * $mean_b;
		$covariance = $sum_ab / $count - $mean_a * $mean_b;
		$score      = ( ( 2 * $mean_a * $mean_b + 6.5025 ) * ( 2 * $covariance + 58.5225 ) ) / ( ( $mean_a ** 2 + $mean_b ** 2 + 6.5025 ) * ( $variance_a + $variance_b + 58.5225 ) );
		return array( $score, $colour / $count );
	}

	/**
	 * Splits a GD colour into brightness, two colour differences and opacity, blended onto grey.
	 *
	 * @param int $colour Colour from imagecolorat().
	 * @return array{0: float, 1: float, 2: float, 3: float}
	 */
	private static function pixel( int $colour ): array {
		$alpha = 1 - ( ( $colour >> 24 ) & 127 ) / 127;
		$red   = $colour >> 16 & 255;
		$green = $colour >> 8 & 255;
		$blue  = $colour & 255;
		$luma  = 0.299 * $red + 0.587 * $green + 0.114 * $blue;
		return array( $alpha * $luma + ( 1 - $alpha ) * 128, $alpha * 0.564 * ( $blue - $luma ), $alpha * 0.713 * ( $red - $luma ), $alpha );
	}
}
