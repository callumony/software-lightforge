<?php
/**
 * Outgoing API calls.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Sends requests with a short timeout and without following redirects.
 */
final class Http {

	private const TIMEOUT  = 8;
	private const MAX_BODY = 1048576;

	/**
	 * Networks that are not on the public internet: IPv4 and, for IPv6, exceptions inside 2000::/3.
	 */
	private const PRIVATE_NETWORKS = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/3',
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'3fff::/20',
	);

	/**
	 * Sends a request to a fixed API host.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Address. The host must come from code, never from input.
	 * @param array<string,string> $headers Headers.
	 * @param array|string|null    $body    Array for JSON, string to send as it is, or null.
	 * @return array{status: int, data: array<string, mixed>, retry_after: int}|\WP_Error Any HTTP status is a result. An
	 *                                                                                    error means there was no answer.
	 */
	public static function call( string $method, string $url, array $headers = array(), $body = null ) {
		if ( is_array( $body ) ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = wp_json_encode( $body );
		}
		$response = wp_remote_request(
			$url,
			array(
				'method'              => $method,
				'headers'             => $headers + array( 'Accept' => 'application/json' ),
				'body'                => $body,
				'timeout'             => self::TIMEOUT,
				// A redirect would carry the key and the data somewhere the owner did not choose.
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BODY,
				'user-agent'          => 'Liteforge',
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		return array(
			'status'      => (int) wp_remote_retrieve_response_code( $response ),
			'data'        => is_array( $data ) ? $data : array(),
			'retry_after' => is_string( $retry ) && ctype_digit( $retry ) ? min( (int) $retry, DAY_IN_SECONDS ) : 0,
		);
	}

	/**
	 * Sends a request to an address the owner entered, after checking that it is on the public internet.
	 *
	 * The connection goes to the address that was checked. Looking the name up again would let its owner answer with a
	 * private address the second time.
	 *
	 * @param string               $url     Address.
	 * @param array<string,string> $headers Headers.
	 * @param string               $body    Body.
	 * @return array{status: int, data: array<string, mixed>, retry_after: int}|\WP_Error
	 */
	public static function call_checked( string $url, array $headers, string $body ) {
		$parts = self::check_url( $url );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		$ip = self::resolve( $parts['host'], $url );
		if ( is_wp_error( $ip ) ) {
			return $ip;
		}
		// WordPress falls back to another transport when curl cannot be used. That one cannot be tied to an address.
		if ( ! \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => true ) ) ) {
			return new \WP_Error( 'lfst_no_curl', __( 'The webhook needs the PHP curl extension. Ask your host to turn it on.', 'liteforge-site-tools' ) );
		}
		$pin = static function ( $handle ) use ( $parts, $ip ): void {
			// phpcs:disable WordPress.WP.AlternativeFunctions
			if ( $ip !== $parts['host'] ) {
				$address = str_contains( $ip, ':' ) ? "[{$ip}]" : $ip;
				curl_setopt( $handle, CURLOPT_RESOLVE, array( "{$parts['host']}:{$parts['port']}:{$address}" ) );
			}
			// A proxy would look the name up itself.
			curl_setopt( $handle, CURLOPT_PROXY, '' );
			// phpcs:enable
		};
		add_action( 'http_api_curl', $pin, PHP_INT_MAX );
		$result = self::call( 'POST', $url, $headers, $body );
		remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		return $result;
	}

	/**
	 * Checks the form of an address, without looking its host up.
	 *
	 * @param string $url Address.
	 * @return array{host: string, port: int}|\WP_Error
	 */
	public static function check_url( string $url ) {
		$fail  = static fn( string $message ) => new \WP_Error( 'lfst_webhook_url', $message, array( 'status' => 400 ) );
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 2000 || preg_match( '/[^\x21-\x7E]|[\\\\"<>^`{|}]/', $url ) || empty( $parts['host'] ) || isset( $parts['fragment'] ) ) {
			return $fail( __( 'Enter the full webhook address, starting with https://.', 'liteforge-site-tools' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $fail( __( 'Remove the user name and password from the webhook address. The signature shows who sent the message.', 'liteforge-site-tools' ) );
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) && ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/D', $host ) ) {
			return $fail( __( 'The webhook address needs a full host name, such as hooks.example.com.', 'liteforge-site-tools' ) );
		}
		$scheme = strtolower( $parts['scheme'] ?? '' );
		$port   = $parts['port'] ?? ( 'http' === $scheme ? 80 : 443 );
		if ( ( 'https' !== $scheme || ! in_array( $port, array( 443, 8443 ), true ) ) && ! ( 'http' === $scheme && self::is_allowed( $host, $url ) ) ) {
			return $fail( __( 'The webhook address must start with https:// and use port 443 or 8443.', 'liteforge-site-tools' ) );
		}
		return array(
			'host' => $host,
			'port' => $port,
		);
	}

	/**
	 * Finds the network address of a host and refuses private ones.
	 *
	 * @param string $host Host name or address.
	 * @param string $url  Full address, for the filter.
	 * @return string|\WP_Error Address to connect to.
	 */
	private static function resolve( string $host, string $url ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$found = array( $host );
		} else {
			$found = gethostbynamel( $host );
			if ( ! $found ) {
				$found = array_column( (array) @dns_get_record( $host, DNS_AAAA ), 'ipv6' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup is reported below.
			}
		}
		if ( ! $found ) {
			return new \WP_Error( 'lfst_webhook_dns', __( 'The host of the webhook address was not found.', 'liteforge-site-tools' ) );
		}
		if ( ! self::is_allowed( $host, $url ) ) {
			foreach ( $found as $ip ) {
				if ( ! self::is_public_ip( $ip ) ) {
					return new \WP_Error( 'lfst_webhook_private', __( 'The webhook address points to a private network, so nothing was sent.', 'liteforge-site-tools' ), array( 'permanent' => true ) );
				}
			}
		}
		return $found[0];
	}

	/**
	 * Whether a developer allowed a host on a private network, for example an automation tool in the same office.
	 * WordPress has a similar filter, but it always allows the site's own host, which often leads to the server itself.
	 *
	 * @param string $host Host.
	 * @param string $url  Full address.
	 * @return bool
	 */
	private static function is_allowed( string $host, string $url ): bool {
		/**
		 * Filters whether the webhook may use a host on a private network, and http:// with any port for that host.
		 *
		 * @param bool   $allowed Whether to allow it. Default false.
		 * @param string $host    Host name or IP address.
		 * @param string $url     Full webhook address.
		 */
		return (bool) apply_filters( 'lfst_webhook_allow_private', false, $host, $url );
	}

	/**
	 * Whether an address is on the public internet.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return bool
	 */
	public static function is_public_ip( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		// Only 2000::/3 is public. This also refuses loopback, link-local, unique local, mapped and NAT64 addresses.
		if ( 16 === strlen( $packed ) && 0x20 !== ( ord( $packed[0] ) & 0xE0 ) ) {
			return false;
		}
		foreach ( self::PRIVATE_NETWORKS as $network ) {
			list( $base, $bits ) = explode( '/', $network );
			$base                = inet_pton( $base );
			if ( strlen( $base ) !== strlen( $packed ) ) {
				continue;
			}
			$bytes = intdiv( (int) $bits, 8 );
			$mask  = ( 0xFF << ( 8 - (int) $bits % 8 ) ) & 0xFF;
			if ( substr( $packed, 0, $bytes ) === substr( $base, 0, $bytes ) && ( ! ( (int) $bits % 8 ) || ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask ) ) ) {
				return false;
			}
		}
		return true;
	}
}
