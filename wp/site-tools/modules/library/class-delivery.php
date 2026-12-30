<?php
/**
 * Delivery of files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput -- Streams files; failures are handled from return values; the only text for people goes through esc_html().

/**
 * The only way to a file. Every request is checked, and nothing that was uploaded is ever sent as a page of this site.
 */
final class Delivery {

	public const FILE   = 'lfst_library_file';
	public const EXPORT = 'lfst_library_export';
	public const PAGE   = 'lfst_library_page';

	/** Policy for everything except pages: whatever it is, it can do nothing. */
	private const POLICY = "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox";

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::FILE, array( self::class, 'file' ) );
		add_action( 'wp_ajax_' . self::EXPORT, array( self::class, 'export' ) );
		// A sandbox sends no cookies, so these requests come from nobody. Their signature is checked instead.
		add_action( 'wp_ajax_' . self::PAGE, array( self::class, 'page' ) );
		add_action( 'wp_ajax_nopriv_' . self::PAGE, array( self::class, 'page' ) );
	}

	/**
	 * Address for the current user, to which the screen adds what it wants.
	 *
	 * @param string $action Either FILE or EXPORT.
	 * @return string
	 */
	public static function url( string $action ): string {
		return add_query_arg(
			array(
				'action'   => $action,
				'_wpnonce' => wp_create_nonce( Access::NONCE ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Stops everyone who may not use the library.
	 *
	 * @return void
	 */
	private static function guard(): void {
		if ( ! Access::can() || ! check_ajax_referer( Access::NONCE, '_wpnonce', false ) ) {
			self::stop( __( 'You may not open this file, or the page was open for too long. Reload the library and try again.', 'liteforge-site-tools' ), 403 );
		}
	}

	/**
	 * Ends the request with a message.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return never
	 */
	private static function stop( string $message, int $status ): never {
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Security-Policy: ' . self::POLICY );
		wp_die( esc_html( $message ), '', array( 'response' => $status ) );
	}

	/**
	 * Reads a number from the address.
	 *
	 * @param string $name Parameter.
	 * @return int
	 */
	private static function number( string $name ): int {
		return isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? absint( $_GET[ $name ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers check the nonce or signature.
	}

	/**
	 * Sends a file or a cover to somebody who is signed in.
	 *
	 * @return void
	 */
	public static function file(): void {
		self::guard();
		try {
			$item = self::number( 'cover' );
			if ( $item ) {
				$row = Items::get( $item );
				if ( '' === $row->cover ) {
					self::stop( __( 'This item has no cover.', 'liteforge-site-tools' ), 404 );
				}
				self::send( Storage::path( $row->cover ), 'cover', $row->cover_type, 'inline', self::POLICY );
			}
			$file = Files::get( self::number( 'file' ) );
			$type = self::number( 'view' ) ? Types::inline( $file->path ) : '';
			// The PDF viewers of browsers do not work in a sandbox. A PDF cannot reach the page around it anyway.
			$policy = 'application/pdf' === $type ? "frame-ancestors 'self'" : self::POLICY;
			self::send( Storage::path( $file->stored ), Paths::name( $file->path ), '' === $type ? 'application/octet-stream' : $type, '' === $type ? 'attachment' : 'inline', $policy );
		} catch ( Problem $problem ) {
			self::stop( $problem->getMessage(), 404 );
		}
	}

	/**
	 * Sends a whole item as a ZIP.
	 *
	 * @return void
	 */
	public static function export(): void {
		self::guard();
		try {
			$item = Items::get( self::number( 'item' ) );
			$plan = Exporter::plan( (int) $item->id );
		} catch ( Problem $problem ) {
			self::stop( $problem->getMessage(), 404 );
		}
		if ( ! $plan['entries'] ) {
			self::stop( __( 'This item has no files yet.', 'liteforge-site-tools' ), 404 );
		}
		$name = trim( (string) preg_replace( '~[\\\\/:*?"<>|\x00-\x1f]+~', ' ', $item->title ), ' .' );
		self::headers( 'application/zip', self::POLICY );
		header( 'Content-Disposition: ' . Paths::disposition( 'attachment', ( '' === $name ? 'library' : $name ) . '.zip' ) );
		header( 'Content-Length: ' . $plan['length'] );
		self::open();
		if ( ! self::is_head() ) {
			Exporter::send( $plan['entries'] );
		}
		exit;
	}

	/**
	 * Sends a page of an item, or a file that such a page uses, to a sandbox.
	 *
	 * @return void
	 */
	public static function page(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The signature takes the place of a nonce.
		$key    = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$signed = array(
			'item'    => self::number( 'item' ),
			'user'    => self::number( 'user' ),
			'expires' => self::number( 'expires' ),
			'key'     => $key,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! Access::verify( $signed['item'], $signed['user'], $signed['expires'], $key ) ) {
			self::stop( __( 'This page was open for too long. Choose it again in the contents list.', 'liteforge-site-tools' ), 403 );
		}
		try {
			$item = Items::get( $signed['item'] );
			$file = Files::get( self::number( 'file' ) );
			if ( $file->item_id !== $signed['item'] ) {
				self::stop( __( 'This file does not belong to the item.', 'liteforge-site-tools' ), 404 );
			}
			$path = Storage::path( $file->stored );
			$type = Types::mime( $file->path );
			// Fonts and modules are refused by browsers without this. The signature is what protects the file.
			header( 'Access-Control-Allow-Origin: *' );
			$is_html = 'text/html' === $type;
			if ( ( $is_html || 'text/css' === $type ) && Page::fits( $file ) && is_file( $path ) ) {
				$page = new Page( $file, $signed );
				$text = (string) file_get_contents( $path );
				$text = $is_html ? $page->html( $text ) : $page->css( $text );
				self::headers( $type . '; charset=utf-8', $is_html ? Page::policy( (bool) $item->scripts ) : self::POLICY );
				header( 'Content-Length: ' . strlen( $text ) );
				self::open();
				echo self::is_head() ? '' : $text;
				exit;
			}
			$policy = match ( $type ) {
				'text/html'       => Page::policy( (bool) $item->scripts ),
				'application/pdf' => "frame-ancestors 'none'",
				default           => self::POLICY,
			};
			self::send( $path, Paths::name( $file->path ), $type, 'application/octet-stream' === $type ? 'attachment' : 'inline', $policy );
		} catch ( Problem $problem ) {
			self::stop( $problem->getMessage(), 404 );
		}
	}

	/**
	 * Headers that every answer has.
	 *
	 * @param string $type   Content type.
	 * @param string $policy Content security policy.
	 * @return void
	 */
	private static function headers( string $type, string $policy ): void {
		header( 'Content-Type: ' . $type );
		header( 'Content-Security-Policy: ' . $policy );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Whether the browser wants the headers only.
	 *
	 * @return bool
	 */
	private static function is_head(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === $_SERVER['REQUEST_METHOD'];
	}

	/**
	 * Makes PHP send data as it comes, without a time limit and without compressing it.
	 *
	 * @return void
	 */
	private static function open(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet -- The length was announced, so the server must not compress.
		while ( ob_get_level() && @ob_end_clean() ) {
			continue;
		}
	}

	/**
	 * Sends a file or the part of it that was asked for. Players ask for parts to jump to another position.
	 *
	 * @param string $path        File on disk.
	 * @param string $name        Name for the browser.
	 * @param string $type        Content type.
	 * @param string $disposition Either inline or attachment.
	 * @param string $policy      Content security policy.
	 * @return never
	 * @throws Problem When the file is gone.
	 */
	private static function send( string $path, string $name, string $type, string $disposition, string $policy ): never {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new Problem( __( 'This file is missing on the server. Restore the folder of the library from a server backup, or upload the file again.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
		}
		$size  = (int) filesize( $path );
		$tag   = '"' . substr( hash( 'sha256', basename( $path ) . '|' . $size ), 0, 32 ) . '"';
		$range = self::range( isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '', $size );
		if ( isset( $_SERVER['HTTP_IF_RANGE'] ) && sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_RANGE'] ) ) !== $tag ) {
			$range = null;
		}
		self::headers( $type, $policy );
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
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Content-Disposition: ' . Paths::disposition( $disposition, $name ) );
		header( 'ETag: ' . $tag );
		self::open();
		if ( ! self::is_head() ) {
			self::copy( $path, $start, $end - $start + 1 );
		}
		exit;
	}

	/**
	 * Copies part of a file to the browser.
	 *
	 * @param string $path   File on disk.
	 * @param int    $start  First byte.
	 * @param int    $length Number of bytes.
	 * @return bool Whether everything was sent.
	 */
	public static function copy( string $path, int $start, int $length ): bool {
		$handle = @fopen( $path, 'rb' );
		if ( ! $handle || 0 !== fseek( $handle, $start ) ) {
			return false;
		}
		while ( $length > 0 && ! connection_aborted() ) {
			$data = fread( $handle, min( $length, 512 * KB_IN_BYTES ) );
			if ( false === $data || '' === $data ) {
				break;
			}
			$length -= strlen( $data );
			echo $data;
			flush();
		}
		fclose( $handle );
		return 0 === $length;
	}

	/**
	 * Reads a Range header with a single range.
	 *
	 * @param string $header Header.
	 * @param int    $size   File size.
	 * @return array{0?: int, 1?: int}|null First and last byte, an empty array when the range is outside the file, or
	 *                                      null to send everything.
	 */
	private static function range( string $header, int $size ): ?array {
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
