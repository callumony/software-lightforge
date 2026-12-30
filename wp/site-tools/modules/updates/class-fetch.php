<?php
/**
 * Requests to the update address.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads over https only. Each redirect is checked like a new address, and WordPress refuses private addresses.
 */
final class Fetch {

	private const MAX_TEXT = 512 * KB_IN_BYTES;

	/** The only host that ever receives the GitHub token. */
	private const TOKEN_HOST = 'api.github.com';

	/**
	 * Reads a small text file.
	 *
	 * @param string $url    Address.
	 * @param string $token  GitHub token, or an empty string.
	 * @param string $accept Accepted type.
	 * @return string|\WP_Error
	 */
	public static function text( string $url, string $token = '', string $accept = '*/*' ) {
		$response = self::get( $url, $token, $accept, array( 'limit_response_size' => self::MAX_TEXT ) );
		return is_wp_error( $response ) ? $response : wp_remote_retrieve_body( $response );
	}

	/**
	 * Downloads a package to a temporary file.
	 *
	 * @param string $url   Address.
	 * @param string $token GitHub token, or an empty string.
	 * @param int    $bytes Size that is expected. One byte more is read, so a larger file does not match.
	 * @return string|\WP_Error Path of the file. The caller deletes it.
	 */
	public static function file( string $url, string $token, int $bytes ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = wp_tempnam( 'theme-update' );
		if ( ! $file ) {
			return new \WP_Error( 'lfst_update_temp', __( 'The server could not store the download. Check that its temporary folder is writable.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
		}
		$response = self::get(
			$url,
			$token,
			'application/octet-stream',
			array(
				'timeout'             => 300,
				'stream'              => true,
				'filename'            => $file,
				'limit_response_size' => $bytes + 1,
			)
		);
		if ( is_wp_error( $response ) ) {
			wp_delete_file( $file );
			return $response;
		}
		return $file;
	}

	/**
	 * Requests an address and follows its redirects.
	 *
	 * @param string               $url    Address.
	 * @param string               $token  GitHub token, or an empty string.
	 * @param string               $accept Accepted type.
	 * @param array<string, mixed> $more   More request options.
	 * @return array<string, mixed>|\WP_Error Response with status 200.
	 */
	private static function get( string $url, string $token, string $accept, array $more ) {
		$host = '';
		for ( $hop = 0; $hop <= 5; $hop++ ) {
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return self::failed( __( 'Updates are only read from addresses that start with https://, and the server sent this site to another kind of address.', 'liteforge-site-tools' ) );
			}
			$host    = strtolower( $parts['host'] );
			$headers = array(
				'Accept'        => $accept,
				'Cache-Control' => 'no-cache',
			);
			if ( '' !== $token && self::TOKEN_HOST === $host ) {
				$headers['Authorization'] = 'Bearer ' . $token;
			}
			$response = wp_safe_remote_get(
				$url,
				$more + array(
					'timeout'     => 12,
					'redirection' => 0,
					'headers'     => $headers,
					// WordPress would add the address of this site.
					'user-agent'  => 'WordPress',
				)
			);
			if ( is_wp_error( $response ) ) {
				/* translators: 1: host name, 2: technical error message. */
				return self::failed( sprintf( __( '%1$s could not be reached: %2$s', 'liteforge-site-tools' ), $host, $response->get_error_message() ) );
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $status ) {
				return $response;
			}
			if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				return self::failed( self::explain( $status, $host ) );
			}
			$location = wp_remote_retrieve_header( $response, 'location' );
			$location = is_array( $location ) ? (string) end( $location ) : $location;
			$url      = '' === $location ? '' : \WP_Http::make_absolute_url( $location, $url );
		}
		/* translators: %s: host name. */
		return self::failed( sprintf( __( '%s redirects too many times.', 'liteforge-site-tools' ), $host ) );
	}

	/**
	 * Says what a status means for the owner.
	 *
	 * @param int    $status HTTP status.
	 * @param string $host   Host name.
	 * @return string
	 */
	private static function explain( int $status, string $host ): string {
		if ( 404 === $status ) {
			/* translators: %s: host name. */
			return sprintf( __( 'There is no update file at this address on %s. Check the address, and that both files are uploaded. A private GitHub repository also needs a token.', 'liteforge-site-tools' ), $host );
		}
		if ( in_array( $status, array( 401, 403, 429 ), true ) ) {
			/* translators: 1: host name, 2: HTTP status code. */
			return sprintf( __( '%1$s refused the request (status %2$d). The token may have expired, or there were too many requests. Try again later.', 'liteforge-site-tools' ), $host, $status );
		}
		/* translators: 1: host name, 2: HTTP status code. */
		return sprintf( __( '%1$s answered with status %2$d. Try again later.', 'liteforge-site-tools' ), $host, $status );
	}

	/**
	 * Makes an error.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function failed( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_update_fetch', $message, array( 'status' => 502 ) );
	}
}
