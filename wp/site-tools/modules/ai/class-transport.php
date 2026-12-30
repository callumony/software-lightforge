<?php
/**
 * Connection to AI providers.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use Liteforge\SiteTools\Connections;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A failure only carries the name of a reason. It is never printed.

/**
 * Sends requests for the AI client of WordPress. The one in WordPress follows redirects, has no size limit and does
 * not hold on to the address it checked, so it is not used for requests that carry the owner's key.
 */
final class Transport implements HttpTransporterInterface {

	/** Largest answer in bytes. Lists of models can be long. */
	private const MAX_ANSWER = 2097152;
	private const MAX_LIST   = 8388608;

	/**
	 * Whether the last request was handed to the network, so the provider may charge for it.
	 *
	 * @var bool
	 */
	private bool $sent = false;

	/**
	 * Constructor.
	 *
	 * @param bool $is_custom Whether the address was entered by the owner and has to be checked.
	 */
	public function __construct( private bool $is_custom ) {}

	/**
	 * Whether a request was handed to the network.
	 *
	 * @return bool
	 */
	public function was_sent(): bool {
		return $this->sent;
	}

	/**
	 * Sends a request.
	 *
	 * @param Request             $request Request.
	 * @param RequestOptions|null $options Not used: the limits of this class always apply.
	 * @return Response Successful answer.
	 * @throws Failure When there is no usable answer.
	 */
	public function send( Request $request, ?RequestOptions $options = null ): Response {
		unset( $options );
		$url   = $request->getUri();
		$limit = $request->getMethod()->isGet() ? self::MAX_LIST : self::MAX_ANSWER;
		$pin   = $this->is_custom ? $this->pin( $url ) : null;
		if ( $pin ) {
			add_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}
		$this->sent = true;
		$response   = wp_remote_request(
			$url,
			array(
				'method'              => $request->getMethod()->value,
				'headers'             => array_map( static fn( array $values ): string => implode( ', ', $values ), $request->getHeaders() ),
				'body'                => $request->getBody(),
				'timeout'             => self::timeout(),
				// A redirect would carry the key and the text somewhere the owner did not choose.
				'redirection'         => 0,
				'limit_response_size' => $limit + 1,
				'user-agent'          => 'Liteforge',
			)
		);
		if ( $pin ) {
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}
		if ( is_wp_error( $response ) ) {
			throw Failure::because( preg_match( '/cURL error 28|timed? ?out/i', $response->get_error_message() ) ? 'timeout' : 'unreachable' );
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > $limit ) {
			throw Failure::because( 'too_big' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$answer = new Response( $status >= 100 && $status < 600 ? $status : 500, array(), $body );
		if ( ! $answer->isSuccessful() ) {
			$wait = wp_remote_retrieve_header( $response, 'retry-after' );
			$wait = is_string( $wait ) && ctype_digit( $wait ) ? min( (int) $wait, DAY_IN_SECONDS ) : 0;
			throw Failure::because( Reasons::of( $status, $answer->getData() ?? array(), str_contains( (string) $request->getBody(), ';base64,' ) || str_contains( (string) $request->getBody(), '"type":"image"' ) ), $wait );
		}
		return $answer;
	}

	/**
	 * Seconds to wait for an answer. Models can need a while for a long text.
	 *
	 * @return int
	 */
	private static function timeout(): int {
		/**
		 * Filters how many seconds to wait for an AI provider. Values from 1 to 300 are used.
		 *
		 * @param int $seconds Seconds. Default 60.
		 */
		return max( 1, min( 300, (int) apply_filters( 'lfst_ai_timeout', 60 ) ) );
	}

	/**
	 * Checks the owner's own address and ties the connection to the network address that was checked. Looking the name
	 * up again would let its owner answer with a private address the second time.
	 *
	 * @param string $url Address of the request.
	 * @return callable Callback for http_api_curl.
	 * @throws Failure When the address must not be used.
	 */
	private function pin( string $url ): callable {
		$parts = wp_parse_url( $url );
		$host  = strtolower( trim( $parts['host'] ?? '', '[]' ) );
		if ( '' === $host || is_wp_error( Providers::clean_address( $url ) ) ) {
			throw Failure::because( 'address' );
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$found = array( $host );
		} else {
			$found = gethostbynamel( $host );
			if ( ! $found ) {
				$found = array_column( (array) @dns_get_record( $host, DNS_AAAA ), 'ipv6' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup is reported below.
			}
		}
		if ( ! $found ) {
			throw Failure::because( 'address' );
		}
		if ( ! Providers::may_be_private( $host, $url ) ) {
			foreach ( $found as $ip ) {
				if ( ! Connections\Http::is_public_ip( $ip ) ) {
					throw Failure::because( 'address' );
				}
			}
		}
		// WordPress falls back to another transport when curl cannot be used. That one cannot be tied to an address.
		if ( ! \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => true ) ) ) {
			throw Failure::because( 'no_curl' );
		}
		$port = $parts['port'] ?? ( 'http' === strtolower( $parts['scheme'] ) ? 80 : 443 );
		$ip   = $found[0];
		return static function ( $handle ) use ( $host, $port, $ip ): void {
			// phpcs:disable WordPress.WP.AlternativeFunctions
			if ( $ip !== $host ) {
				$address = str_contains( $ip, ':' ) ? "[{$ip}]" : $ip;
				curl_setopt( $handle, CURLOPT_RESOLVE, array( "{$host}:{$port}:{$address}" ) );
			}
			// A proxy would look the name up itself.
			curl_setopt( $handle, CURLOPT_PROXY, '' );
			// phpcs:enable
		};
	}
}
