<?php
/**
 * Downloads.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Streams a large file; failures are handled from return values.

/**
 * Streams a backup file to an administrator. A browser can continue a broken download, and no public address exists.
 */
final class Download {

	public const ACTION = 'lfst_backup_download';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'send' ) );
	}

	/**
	 * Address for the current user.
	 *
	 * @return string Without the id and file parameters, which the screen adds.
	 */
	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Sends a file or a part of it.
	 *
	 * @return void
	 */
	public static function send(): void {
		if ( ! Access::manage() || ! check_ajax_referer( self::ACTION, '_wpnonce', false ) ) {
			wp_die( esc_html__( 'You may not download this backup, or the page was open for too long. Reload the Backups screen and try again.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		$id     = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$number = isset( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
		try {
			$record = Records::get( $id );
			$file   = isset( $record['volumes'][ $number - 1 ] ) ? Records::volume( $record, $number ) : '';
		} catch ( Problem $problem ) {
			$file = '';
		}
		$handle = '' !== $file && is_file( $file ) ? @fopen( $file, 'rb' ) : false;
		if ( ! $handle ) {
			wp_die( esc_html__( 'This backup file no longer exists.', 'liteforge-site-tools' ), '', array( 'response' => 404 ) );
		}
		$size  = (int) filesize( $file );
		$range = self::range( isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '', $size );
		$tag   = '"' . $record['volumes'][ $number - 1 ]['hash'] . '"';
		if ( isset( $_SERVER['HTTP_IF_RANGE'] ) && sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_RANGE'] ) ) !== $tag ) {
			$range = null;
		}
		nocache_headers();
		header( 'Accept-Ranges: bytes' );
		if ( array() === $range ) {
			status_header( 416 );
			header( "Content-Range: bytes */{$size}" );
			exit;
		}
		list( $start, $end ) = $range ?? array( 0, $size - 1 );
		status_header( $range ? 206 : 200 );
		if ( $range ) {
			header( "Content-Range: bytes {$start}-{$end}/{$size}" );
		}
		$host  = sanitize_file_name( (string) wp_parse_url( $record['manifest']['site']['home'], PHP_URL_HOST ) );
		$count = count( $record['volumes'] );
		$name  = "backup-{$host}-" . gmdate( 'Y-m-d-Hi', $record['created'] ) . ( $count > 1 ? "-{$number}-of-{$count}" : '' ) . '.zip';
		header( 'Content-Type: application/zip' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( "Content-Disposition: attachment; filename=\"{$name}\"" );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		header( 'ETag: ' . $tag );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet -- The length was announced, so the server must not compress.
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		fseek( $handle, $start );
		$left = isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === $_SERVER['REQUEST_METHOD'] ? 0 : $end - $start + 1;
		while ( $left > 0 && ! connection_aborted() ) {
			$data = fread( $handle, min( $left, MB_IN_BYTES / 2 ) );
			if ( false === $data || '' === $data ) {
				break;
			}
			$left -= strlen( $data );
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput -- A ZIP file.
			flush();
		}
		fclose( $handle );
		exit;
	}

	/**
	 * Reads a Range header with a single range.
	 *
	 * @param string $header Header.
	 * @param int    $size   File size.
	 * @return array{0?: int, 1?: int}|null First and last byte, an empty array when the range is outside the file, or
	 *                                      null to send everything.
	 */
	public static function range( string $header, int $size ): ?array {
		if ( ! preg_match( '/^bytes=(\d{0,18})-(\d{0,18})$/D', $header, $found ) || '-' === substr( $header, 6 ) ) {
			return null;
		}
		if ( '' === $found[1] ) {
			$start = max( 0, $size - (int) $found[2] );
			$end   = $size - 1;
		} else {
			$start = (int) $found[1];
			$end   = '' === $found[2] ? $size - 1 : min( (int) $found[2], $size - 1 );
		}
		return $start > $end || $start >= $size ? array() : array( $start, $end );
	}
}
