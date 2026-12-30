<?php
/**
 * Requests this site makes to itself.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Checks what a visitor would really get. Only ever contacts this site's own addresses.
 */
final class Loopback {

	/**
	 * Requests a page or file as an anonymous visitor.
	 *
	 * @param string                $url     Address on this site.
	 * @param array<string, string> $headers Extra request headers.
	 * @return array{status: int, headers: array<string, string>, body: string} Status 0 means the request failed.
	 */
	public static function get( string $url, array $headers = array() ): array {
		// A site behind a password prompt can only reach itself with the same password, as WordPress's own Site Health does.
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$headers['Authorization'] = 'Basic ' . sodium_bin2base64( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ), SODIUM_BASE64_VARIANT_ORIGINAL ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		$response = wp_remote_get(
			add_query_arg( 'lfst_check', wp_rand(), $url ),
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 32 * KB_IN_BYTES,
				'headers'             => $headers + array( 'Cache-Control' => 'no-cache' ),
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 0,
				'headers' => array(),
				'body'    => '',
			);
		}
		$found = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$found[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $found,
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);
	}

	/**
	 * Whether a request reached the site and did not end in a server error.
	 *
	 * @param array{status: int} $result Result of get().
	 * @return bool
	 */
	public static function works( array $result ): bool {
		return $result['status'] > 0 && $result['status'] < 500;
	}
}
