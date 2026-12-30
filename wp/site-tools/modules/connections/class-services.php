<?php
/**
 * HubSpot, Mailchimp, Brevo and webhook calls.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Sends form messages to other services.
 */
final class Services {

	/**
	 * Version segment of the HubSpot addresses. HubSpot supports each version for at least 18 months.
	 */
	private const HUBSPOT = 'https://api.hubapi.com/%s/2026-09/%s';

	/**
	 * Services that receive form messages. All but the webhook need an email address.
	 */
	public const RECEIVERS = array( 'hubspot', 'mailchimp', 'brevo', 'webhook' );

	/**
	 * Sends one message.
	 *
	 * @param string               $service Service identifier.
	 * @param array<string, mixed> $payload Keys: email, fields (target => value), form, id, time.
	 * @return true|array{code: string, retry?: bool, status?: int, detail?: string, retry_after?: int}
	 */
	public static function send( string $service, array $payload ) {
		$settings = Connections::settings();
		$key      = credential( $service );
		if ( '' === $key ) {
			return array(
				'code'  => 'no-key',
				'retry' => true,
			);
		}
		switch ( $service ) {
			case 'hubspot':
				$response = self::hubspot( $key, $payload, $settings['hubspot']['update_existing'] );
				break;
			case 'mailchimp':
				$response = self::mailchimp( $key, $payload, $settings['mailchimp'] );
				break;
			case 'brevo':
				$response = self::brevo( $key, $payload, $settings['brevo'] );
				break;
			case 'webhook':
				$response = self::webhook(
					$key,
					$settings['webhook']['url'],
					'form.submitted',
					$payload['id'],
					array(
						'form'      => $payload['form'],
						'submitted' => gmdate( 'c', $payload['time'] ),
						'fields'    => (object) $payload['fields'],
					)
				);
				break;
			default:
				return array( 'code' => 'internal' );
		}
		return null === $response ? array( 'code' => 'setup' ) : self::outcome( $response, array_keys( $payload['fields'] ) );
	}

	/**
	 * Creates a contact, or updates the one with the same email address.
	 *
	 * The upsert endpoint is not used: HubSpot documents that it does not support partial updates by email address.
	 *
	 * @param string               $key     Token.
	 * @param array<string, mixed> $payload Message.
	 * @param bool                 $update  Whether to change contacts that exist.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function hubspot( string $key, array $payload, bool $update ) {
		$headers  = array( 'Authorization' => 'Bearer ' . $key );
		$filled   = array_filter( $payload['fields'], static fn( $v ) => '' !== $v );
		$response = Http::call( 'POST', sprintf( self::HUBSPOT, 'crm/objects', 'contacts' ), $headers, array( 'properties' => array( 'email' => $payload['email'] ) + $filled ) );
		if ( is_wp_error( $response ) || 409 !== $response['status'] ) {
			return $response;
		}
		if ( ! $update || ! $filled ) {
			return array( 'status' => 200 );
		}
		return Http::call( 'PATCH', sprintf( self::HUBSPOT, 'crm/objects', 'contacts/' . rawurlencode( $payload['email'] ) . '?idProperty=email' ), $headers, array( 'properties' => $filled ) );
	}

	/**
	 * Adds a member to an audience. The status of someone who is already in it does not change.
	 *
	 * @param string               $key      API key.
	 * @param array<string, mixed> $payload  Message.
	 * @param array<string, mixed> $settings Keys: list, double_opt_in.
	 * @return array<string, mixed>|\WP_Error|null Null when the setup is incomplete.
	 */
	private static function mailchimp( string $key, array $payload, array $settings ) {
		if ( '' === $settings['list'] ) {
			return null;
		}
		$body   = array(
			'email_address' => $payload['email'],
			'status_if_new' => $settings['double_opt_in'] ? 'pending' : 'subscribed',
		);
		$filled = array_filter( $payload['fields'], static fn( $v ) => '' !== $v );
		if ( $filled ) {
			$body['merge_fields'] = $filled;
		}
		// Mailchimp identifies members by this hash. It is not used for security.
		$member = md5( strtolower( $payload['email'] ) );
		return Http::call( 'PUT', self::mailchimp_url( $key, "lists/{$settings['list']}/members/{$member}?skip_merge_validation=true" ), self::mailchimp_headers( $key ), $body );
	}

	/**
	 * Address of a Mailchimp endpoint. Catalog::clean_key() has checked the server name, and it is checked again here
	 * because the key may come from wp-config.php.
	 *
	 * @param string $key  API key.
	 * @param string $path Path after the version.
	 * @return string
	 */
	private static function mailchimp_url( string $key, string $path ): string {
		$server = preg_match( '/-([a-z]{2}\d{1,3})$/D', $key, $match ) ? $match[1] : 'us1';
		return "https://{$server}.api.mailchimp.com/3.0/{$path}";
	}

	/**
	 * Mailchimp sign-in header.
	 *
	 * @param string $key API key.
	 * @return array<string, string>
	 */
	private static function mailchimp_headers( string $key ): array {
		return array( 'Authorization' => 'Basic ' . base64_encode( 'key:' . $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- HTTP basic authentication.
	}

	/**
	 * Adds a contact to a list, directly or after the person confirms by email.
	 *
	 * @param string               $key      API key.
	 * @param array<string, mixed> $payload  Message.
	 * @param array<string, mixed> $settings Keys: list, double_opt_in, template, redirect.
	 * @return array<string, mixed>|\WP_Error|null Null when the setup is incomplete.
	 */
	private static function brevo( string $key, array $payload, array $settings ) {
		if ( ! $settings['list'] || ( $settings['double_opt_in'] && ( ! $settings['template'] || '' === $settings['redirect'] ) ) ) {
			return null;
		}
		$body   = array( 'email' => $payload['email'] );
		$filled = array_filter( $payload['fields'], static fn( $v ) => '' !== $v );
		if ( $filled ) {
			$body['attributes'] = $filled;
		}
		if ( $settings['double_opt_in'] ) {
			$path                   = 'contacts/doubleOptinConfirmation';
			$body['includeListIds'] = array( $settings['list'] );
			$body['templateId']     = $settings['template'];
			$body['redirectionUrl'] = $settings['redirect'];
		} else {
			$path                  = 'contacts';
			$body['listIds']       = array( $settings['list'] );
			$body['updateEnabled'] = true;
		}
		return Http::call( 'POST', 'https://api.brevo.com/v3/' . $path, array( 'api-key' => $key ), $body );
	}

	/**
	 * Sends a signed message to the webhook.
	 *
	 * @param string               $secret Signing secret.
	 * @param string               $url    Address.
	 * @param string               $event  Event name.
	 * @param string               $id     Delivery identifier. It stays the same when a delivery is repeated.
	 * @param array<string, mixed> $data   Event data.
	 * @return array<string, mixed>|\WP_Error|null Null when the setup is incomplete.
	 */
	private static function webhook( string $secret, string $url, string $event, string $id, array $data ) {
		if ( '' === $url ) {
			return null;
		}
		$body = (string) wp_json_encode(
			array(
				'id'    => $id,
				'event' => $event,
				'site'  => home_url( '/' ),
				'data'  => (object) $data,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		$time = time();
		return Http::call_checked(
			$url,
			array(
				'Content-Type'          => 'application/json',
				'X-Liteforge-Event'     => $event,
				'X-Liteforge-Delivery'  => $id,
				'X-Liteforge-Signature' => "t={$time},v1=" . hash_hmac( 'sha256', "{$time}.{$body}", $secret ),
			),
			$body
		);
	}

	/**
	 * Turns an answer into an outcome. Text from the answer is never kept, because services repeat what was sent to them.
	 *
	 * @param array<string, mixed>|\WP_Error $response Result of Http::call().
	 * @param string[]                       $targets  Names of the fields that were sent.
	 * @return true|array{code: string, retry: bool, status: int, detail: string, retry_after: int}
	 */
	public static function outcome( $response, array $targets = array() ) {
		if ( is_wp_error( $response ) ) {
			$code    = $response->get_error_code();
			$private = 'lfst_webhook_private' === $code || 'lfst_webhook_url' === $code;
			return array(
				'code'        => $private ? 'private' : 'network',
				'retry'       => ! $private,
				'status'      => 0,
				'detail'      => preg_match( '/^[a-z_]{1,40}$/D', (string) $code ) ? (string) $code : '',
				'retry_after' => 0,
			);
		}
		$status = $response['status'];
		if ( $status >= 200 && $status < 300 ) {
			return true;
		}
		$codes = array(
			401 => 'refused',
			403 => 'refused',
			404 => 'missing',
			410 => 'missing',
			408 => 'busy',
			425 => 'busy',
			429 => 'busy',
		);
		$code  = $codes[ $status ] ?? ( $status >= 500 ? 'busy' : ( $status >= 300 && $status < 400 ? 'redirect' : 'rejected' ) );
		return array(
			'code'        => $code,
			// A refused key can be replaced while messages wait.
			'retry'       => in_array( $code, array( 'busy', 'refused' ), true ),
			'status'      => $status,
			'detail'      => self::reason( $response['data'] ?? array(), $targets ),
			'retry_after' => $response['retry_after'] ?? 0,
		);
	}

	/**
	 * Machine-readable reason, followed by the names of the fields that were refused.
	 *
	 * @param array<string, mixed> $data    Decoded answer.
	 * @param string[]             $targets Names of the fields that were sent.
	 * @return string
	 */
	private static function reason( array $data, array $targets ): string {
		$reason = '';
		// HubSpot, Brevo and Mailchimp in this order. Each allows only the form of its own codes.
		foreach ( array( 'category' => '/^[A-Z_]{3,60}$/D', 'code' => '/^[a-z_]{3,60}$/D', 'title' => '/^(?:[A-Z][a-z]+ ?){1,5}$/D' ) as $key => $pattern ) {
			if ( is_string( $data[ $key ] ?? null ) && preg_match( $pattern, $data[ $key ] ) ) {
				$reason = $data[ $key ];
				break;
			}
		}
		$names = array_filter( array_column( array_filter( (array) ( $data['errors'] ?? array() ), 'is_array' ), 'field' ), 'is_string' );
		if ( is_string( $data['message'] ?? null ) && preg_match_all( '/"name":"([a-z0-9_]+)"/', $data['message'], $found ) ) {
			$names = array_merge( $names, $found[1] );
		}
		$names = array_unique( array_intersect( $names, array_map( 'strval', $targets ) ) );
		return trim( $reason . ( $names ? ': ' . implode( ', ', $names ) : '' ), ': ' );
	}

	/**
	 * Checks a connection with a real call.
	 *
	 * @param string $service Service identifier.
	 * @return array{message: string, choices?: array<int, array{value: string, label: string}>}|\WP_Error
	 */
	public static function test( string $service ) {
		$key = credential( $service );
		if ( '' === $key ) {
			return Catalog::invalid( __( 'Save a key first.', 'liteforge-site-tools' ) );
		}
		switch ( $service ) {
			case 'hubspot':
				$response = Http::call( 'GET', sprintf( self::HUBSPOT, 'account-info', 'details' ), array( 'Authorization' => 'Bearer ' . $key ) );
				break;
			case 'mailchimp':
				$response = Http::call( 'GET', self::mailchimp_url( $key, 'lists?fields=lists.id,lists.name&count=100' ), self::mailchimp_headers( $key ) );
				break;
			case 'brevo':
				$response = Http::call( 'GET', 'https://api.brevo.com/v3/contacts/lists?limit=50', array( 'api-key' => $key ) );
				break;
			default:
				$response = self::webhook( $key, Connections::settings()['webhook']['url'], 'test', wp_generate_uuid4(), array( 'message' => 'Test' ) );
				if ( null === $response ) {
					return Catalog::invalid( __( 'Save the webhook address first.', 'liteforge-site-tools' ) );
				}
		}
		$result = self::outcome( $response );
		if ( true !== $result ) {
			// This text comes from this site or from WordPress and may name the address, which only the owner sees here.
			$own = is_wp_error( $response ) && str_starts_with( (string) $response->get_error_code(), 'lfst_' ) ? $response->get_error_message() : '';
			return new \WP_Error( 'lfst_connections_test', '' === $own ? Status::problem( $result['code'], $result['status'], $result['detail'] ) : $own, array( 'status' => 502 ) );
		}
		if ( 'hubspot' === $service ) {
			$account = $response['data']['portalId'] ?? '';
			/* translators: %s: account number. */
			return array( 'message' => sprintf( __( 'HubSpot accepted the key for account %s. Whether it may save contacts shows when the first form is sent, because testing that would create a contact.', 'liteforge-site-tools' ), is_scalar( $account ) ? sanitize_text_field( (string) $account ) : '' ) );
		}
		if ( 'webhook' === $service ) {
			/* translators: %d: HTTP status code. */
			return array( 'message' => sprintf( __( 'The webhook accepted a test message (status %d).', 'liteforge-site-tools' ), $response['status'] ) );
		}
		$choices = array();
		foreach ( (array) ( $response['data']['lists'] ?? array() ) as $list ) {
			if ( is_array( $list ) && is_scalar( $list['id'] ?? null ) ) {
				$choices[] = array(
					'value' => (string) $list['id'],
					'label' => is_string( $list['name'] ?? null ) ? sanitize_text_field( $list['name'] ) : (string) $list['id'],
				);
			}
		}
		return array(
			'message' => $choices
				? __( 'The key works. Choose a list below.', 'liteforge-site-tools' )
				: __( 'The key works, but the account has no list yet. Create one there, then test again.', 'liteforge-site-tools' ),
			'choices' => $choices,
		);
	}
}
