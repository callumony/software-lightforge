<?php
/**
 * AI providers and their keys.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Knows where each provider is and which key belongs to it.
 */
final class Providers {

	/** API version sent with every request. */
	private const ANTHROPIC_VERSION = '2026-10-21';

	/**
	 * Every provider. "connector" is the identifier WordPress uses on its Connectors screen.
	 *
	 * @return array<string, array{name: string, base: string, dialect: string, connector: string, keys: string}>
	 */
	public static function all(): array {
		return array(
			'anthropic' => array(
				'name'      => 'Anthropic Claude',
				'base'      => 'https://api.anthropic.com/v1',
				'dialect'   => 'anthropic',
				'connector' => 'anthropic',
				'keys'      => 'https://platform.claude.com/settings/keys',
			),
			'openai'    => array(
				'name'      => 'OpenAI',
				'base'      => 'https://api.openai.com/v1',
				'dialect'   => 'openai',
				'connector' => 'openai',
				'keys'      => 'https://platform.openai.com/api-keys',
			),
			'google'    => array(
				'name'      => 'Google Gemini',
				'base'      => 'https://generativelanguage.googleapis.com/v1',
				'dialect'   => 'google',
				'connector' => 'google',
				'keys'      => 'https://aistudio.google.com/api-keys',
			),
			'mistral'   => array(
				'name'      => 'Mistral',
				'base'      => 'https://api.mistral.ai/v1',
				'dialect'   => 'chat',
				'connector' => 'mistral',
				'keys'      => 'https://console.mistral.ai/api-keys',
			),
			'custom'    => array(
				'name'      => __( 'Another service', 'liteforge-site-tools' ),
				'base'      => (string) Ai::settings()['address'],
				'dialect'   => 'chat',
				'connector' => '',
				'keys'      => '',
			),
		);
	}

	/**
	 * Name for messages. The owner's own service is named by its host.
	 *
	 * @param string $id Provider.
	 * @return string
	 */
	public static function name( string $id ): string {
		$provider = self::all()[ $id ];
		return 'custom' === $id && '' !== $provider['base'] ? self::host( $id ) : $provider['name'];
	}

	/**
	 * Host that receives the requests.
	 *
	 * @param string $id Provider.
	 * @return string
	 */
	public static function host( string $id ): string {
		return strtolower( (string) wp_parse_url( self::all()[ $id ]['base'], PHP_URL_HOST ) );
	}

	/**
	 * Name of a provider's key in the shared key store.
	 *
	 * @param string $id Provider.
	 * @return string
	 */
	public static function credential_id( string $id ): string {
		return 'ai-' . $id;
	}

	/**
	 * Whether the key store is part of this copy.
	 *
	 * @return bool
	 */
	public static function has_store(): bool {
		return function_exists( 'Liteforge\SiteTools\Connections\credential' ) && class_exists( Connections\Http::class );
	}

	/**
	 * Finds the key of a provider. A key saved here wins over one WordPress has for the same provider.
	 *
	 * Never print the result, return it from REST or write it to a log.
	 *
	 * @param string $id Provider.
	 * @return string Empty when there is none.
	 */
	public static function key( string $id ): string {
		$state = self::key_state( $id )['state'];
		if ( 'saved' === $state || 'constant' === $state ) {
			return Connections\credential( self::credential_id( $id ) );
		}
		return 'core' === $state ? self::core_key( $id ) : '';
	}

	/**
	 * Describes a key without revealing it.
	 *
	 * @param string $id Provider.
	 * @return array{state: string, last4: string, constant: string} State is none, saved, constant, locked (enter it
	 *                                                               again), moved (it was saved for another address) or
	 *                                                               core (WordPress has one).
	 */
	public static function key_state( string $id ): array {
		$result = array(
			'state'    => 'none',
			'last4'    => '',
			'constant' => '',
		);
		if ( self::has_store() ) {
			$status = Connections\credential_status( self::credential_id( $id ) );
			$result = array_intersect_key( $status, $result );
			// The key was meant for the host that was set at the time. Another host must not receive it.
			if ( 'custom' === $id && 'saved' === $status['state'] && self::host( $id ) !== $status['note'] ) {
				$result['state'] = 'moved';
			}
		}
		if ( 'none' === $result['state'] && '' !== self::core_key( $id ) ) {
			$result['state'] = 'core';
		}
		return $result;
	}

	/**
	 * Key that WordPress has for a provider: environment variable, constant or the Connectors screen, in that order.
	 *
	 * @param string $id Provider.
	 * @return string
	 */
	private static function core_key( string $id ): string {
		$connector = self::all()[ $id ]['connector'];
		if ( '' === $connector || ! function_exists( 'wp_is_connector_registered' ) || ! wp_is_connector_registered( $connector ) ) {
			return '';
		}
		$auth = wp_get_connector( $connector )['authentication'] ?? array();
		if ( 'api_key' !== ( $auth['method'] ?? '' ) ) {
			return '';
		}
		$env      = $auth['env_var_name'] ?? '';
		$constant = $auth['constant_name'] ?? '';
		$setting  = $auth['setting_name'] ?? '';
		$values   = array(
			$env ? getenv( $env ) : '',
			$constant && defined( $constant ) ? constant( $constant ) : '',
			$setting ? get_option( $setting, '' ) : '',
		);
		foreach ( $values as $value ) {
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/**
	 * Headers that identify the owner's account.
	 *
	 * @param string $id  Provider.
	 * @param string $key Key.
	 * @return array<string, string>
	 */
	public static function headers( string $id, string $key ): array {
		if ( 'google' === $id ) {
			return array( 'x-goog-api-key' => $key );
		}
		$headers = array( 'Authorization' => 'Bearer ' . $key );
		if ( 'anthropic' === $id ) {
			$headers['anthropic-version'] = self::ANTHROPIC_VERSION;
		}
		return $headers;
	}

	/**
	 * Checks a key before it is stored.
	 *
	 * @param string $key Key as entered.
	 * @return string|\WP_Error
	 */
	public static function clean_key( string $key ) {
		$key = trim( $key );
		// A line break would let a key add headers of its own.
		return preg_match( '/^[\x21-\x7E]{1,1000}$/D', $key ) ? $key : new \WP_Error( 'lfst_ai_key_form', __( 'This does not look like a key. Copy it again without spaces or line breaks.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
	}

	/**
	 * Checks the form of the owner's own address, without looking its host up. That happens on every request.
	 *
	 * @param string $url Address.
	 * @return string|\WP_Error Address without a slash at the end.
	 */
	public static function clean_address( string $url ) {
		$fail  = static fn( string $message ) => new \WP_Error( 'lfst_ai_address_form', $message, array( 'status' => 400 ) );
		$url   = untrailingslashit( trim( $url ) );
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 500 || preg_match( '/[^\x21-\x7E]|[\\\\"<>^`{|}]/', $url ) || empty( $parts['host'] ) || isset( $parts['fragment'] ) || isset( $parts['query'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $fail( __( 'Enter the address of the service as its documentation gives it, such as https://openrouter.ai/api/v1. Leave out keys, passwords and anything after a question mark.', 'liteforge-site-tools' ) );
		}
		$host    = strtolower( trim( $parts['host'], '[]' ) );
		$is_ip   = (bool) filter_var( $host, FILTER_VALIDATE_IP );
		$private = self::may_be_private( $host, $url );
		if ( ! $is_ip && ! $private && ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/D', $host ) ) {
			return $fail( __( 'The address needs a full host name, such as openrouter.ai.', 'liteforge-site-tools' ) );
		}
		if ( $is_ip && ! $private && self::has_store() && ! Connections\Http::is_public_ip( $host ) ) {
			return $fail( __( 'This address is on a private network. A developer has to allow that with the filter lfst_ai_allow_private_address.', 'liteforge-site-tools' ) );
		}
		$scheme = strtolower( $parts['scheme'] ?? '' );
		if ( ! ( 'https' === $scheme && ( $private || in_array( $parts['port'] ?? 443, array( 443, 8443 ), true ) ) ) && ! ( 'http' === $scheme && $private ) ) {
			return $fail( __( 'The address must start with https:// and use port 443 or 8443.', 'liteforge-site-tools' ) );
		}
		return $url;
	}

	/**
	 * Whether a developer allowed a host on a private network, for example a model that runs in the same office.
	 *
	 * @param string $host Host name or IP address.
	 * @param string $url  Full address.
	 * @return bool
	 */
	public static function may_be_private( string $host, string $url ): bool {
		/**
		 * Filters whether the owner's own AI address may be on a private network, and use http:// or any port.
		 *
		 * @param bool   $allowed Whether to allow it. Default false.
		 * @param string $host    Host name or IP address.
		 * @param string $url     Full address.
		 */
		return (bool) apply_filters( 'lfst_ai_allow_private_address', false, $host, $url );
	}
}
