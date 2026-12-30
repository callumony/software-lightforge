<?php
/**
 * Rules about mail servers.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Which hosts and ports may be used, and how certificates are checked.
 */
final class Server {

	/**
	 * Ports that mail providers document for sending. The list is fixed so the connection test cannot be used to look
	 * for other services on the network.
	 */
	private const PORTS = array( 25, 465, 587, 2465, 2525, 2587 );

	/**
	 * Allowed ports.
	 *
	 * @return int[]
	 */
	public static function ports(): array {
		/**
		 * Filters the ports a mail server may use. Add one only if your own mail server needs it.
		 *
		 * @param int[] $ports Port numbers.
		 */
		$ports = array_map( 'intval', (array) apply_filters( 'lfst_mail_ports', self::PORTS ) );
		return array_values( array_unique( array_filter( $ports, static fn( int $port ): bool => $port > 0 && $port < 65536 ) ) );
	}

	/**
	 * Whether text is one host name or IP address, with IPv6 in square brackets. PHPMailer reads lists, prefixes and
	 * ports from its host field, so none of these may pass.
	 *
	 * @param string $host Text in lowercase.
	 * @return bool
	 */
	public static function is_host( string $host ): bool {
		if ( preg_match( '/^\[(.+)\]$/D', $host, $match ) ) {
			return (bool) filter_var( $match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}
		// A name that ends in a number is an address. Unusual spellings such as 2130706433 are refused.
		if ( preg_match( '/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/D', $host ) ) {
			return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		}
		return (bool) preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host );
	}

	/**
	 * Whether a host is an IP address.
	 *
	 * @param string $host Valid host.
	 * @return bool
	 */
	public static function is_ip( string $host ): bool {
		return (bool) filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP );
	}

	/**
	 * Whether a host is this computer, so that messages do not cross a network on the way to it.
	 *
	 * @param string $host Valid host.
	 * @return bool
	 */
	public static function is_local( string $host ): bool {
		return 'localhost' === $host || '[::1]' === $host || ( self::is_ip( $host ) && str_starts_with( $host, '127.' ) );
	}

	/**
	 * Name this site gives when it greets a mail server.
	 *
	 * @return string
	 */
	public static function greeting(): string {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( self::is_host( $host ) && self::is_ip( $host ) ) {
			return str_starts_with( $host, '[' ) ? '[IPv6:' . substr( $host, 1 ) : "[{$host}]";
		}
		return self::is_host( $host ) && str_contains( $host, '.' ) ? $host : 'localhost.localdomain';
	}

	/**
	 * Connection options. Certificates are always checked.
	 *
	 * PHP normally uses the list of certificate authorities of the operating system. Where it has none, every secure
	 * connection would fail, so the list that comes with WordPress is used.
	 *
	 * @return array<string, array<string, bool|string>>
	 */
	public static function options(): array {
		$file = '';
		if ( '' === (string) ini_get( 'openssl.cafile' ) && '' === (string) ini_get( 'openssl.capath' ) && function_exists( 'openssl_get_cert_locations' ) ) {
			$places = openssl_get_cert_locations();
			$own    = (string) getenv( $places['default_cert_file_env'] );
			$folder = (string) getenv( $places['default_cert_dir_env'] );
			if ( ! is_readable( '' === $own ? $places['default_cert_file'] : $own ) && ! is_dir( '' === $folder ? $places['default_cert_dir'] : $folder ) ) {
				$file = ABSPATH . 'wp-includes/certificates/ca-bundle.crt';
			}
		}
		/**
		 * Filters the file with certificate authorities that a mail server's certificate is checked against. Use it for
		 * a mail server with a certificate from your own organization. Certificate checks cannot be turned off.
		 *
		 * @param string $file Path of a PEM file, or an empty string for the list of the operating system.
		 */
		$file = (string) apply_filters( 'lfst_mail_ca_file', $file );
		$ssl  = array(
			'verify_peer'       => true,
			'verify_peer_name'  => true,
			'allow_self_signed' => false,
		);
		if ( '' !== $file ) {
			$ssl['cafile'] = $file;
		}
		return array( 'ssl' => $ssl );
	}
}
