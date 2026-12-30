<?php
/**
 * Figures from Google, and access to Search Console for the indexing feature.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Signs in with a service account key that the owner created.
 */
final class Google {

	private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	private const SCOPES    = 'https://www.googleapis.com/auth/webmasters https://www.googleapis.com/auth/analytics.readonly';
	public const SEARCH     = 'https://www.googleapis.com/webmasters/v3/sites';
	private const CACHE     = 'lfst_connections_google';

	/**
	 * Reads a key file. Only what is needed is kept. The addresses in the file are ignored, so an altered file cannot
	 * send a signed request elsewhere.
	 *
	 * @param string $json File content.
	 * @return array{client_email: string, private_key: string, private_key_id: string}|\WP_Error
	 */
	public static function parse_key( string $json ) {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return Catalog::invalid( __( 'That is not a JSON key file. Open the downloaded file in a text editor and paste all of it.', 'liteforge-site-tools' ) );
		}
		$email = $data['client_email'] ?? '';
		$pem   = $data['private_key'] ?? '';
		if ( isset( $data['installed'] ) || isset( $data['web'] ) ) {
			return Catalog::invalid( __( 'That file belongs to an OAuth client. Create a key for a service account instead.', 'liteforge-site-tools' ) );
		}
		if ( ! is_string( $email ) || ! preg_match( '/^[a-z0-9.-]{1,100}@[a-z0-9.-]{1,100}\.gserviceaccount\.com$/D', $email ) || ! is_string( $pem ) || ! str_contains( $pem, 'PRIVATE KEY' ) ) {
			return Catalog::invalid( __( 'That file is not the key of a service account. It needs client_email and private_key.', 'liteforge-site-tools' ) );
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return Catalog::invalid( __( 'This needs the PHP openssl extension. Ask your host to turn it on.', 'liteforge-site-tools' ) );
		}
		$key     = openssl_pkey_get_private( $pem );
		$details = $key ? openssl_pkey_get_details( $key ) : false;
		if ( ! $details || OPENSSL_KEYTYPE_RSA !== $details['type'] || $details['bits'] < 2048 ) {
			return Catalog::invalid( __( 'The private key in that file cannot be read. Download a new key and paste the whole file.', 'liteforge-site-tools' ) );
		}
		$id = $data['private_key_id'] ?? '';
		return array(
			'client_email'   => $email,
			'private_key'    => $pem,
			'private_key_id' => is_string( $id ) && preg_match( '/^[a-f0-9]{8,64}$/D', $id ) ? $id : '',
		);
	}

	/**
	 * Email address of the service account.
	 *
	 * @return string
	 */
	public static function account(): string {
		$key = self::parse_key( credential( 'google' ) );
		return is_wp_error( $key ) ? '' : $key['client_email'];
	}

	/**
	 * Gets a token that is valid for an hour. It is not stored.
	 *
	 * @return string|\WP_Error
	 */
	private static function token() {
		$json = credential( 'google' );
		if ( '' === $json ) {
			return Catalog::invalid( __( 'Save a key first.', 'liteforge-site-tools' ) );
		}
		$key = self::parse_key( $json );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$encode = static fn( string $raw ) => rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- JSON Web Token format.
		$header = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		if ( '' !== $key['private_key_id'] ) {
			$header['kid'] = $key['private_key_id'];
		}
		$claims = array(
			'iss'   => $key['client_email'],
			'scope' => self::SCOPES,
			'aud'   => self::TOKEN_URL,
			'iat'   => time(),
			'exp'   => time() + HOUR_IN_SECONDS,
		);
		$input  = $encode( (string) wp_json_encode( $header ) ) . '.' . $encode( (string) wp_json_encode( $claims, JSON_UNESCAPED_SLASHES ) );
		if ( ! openssl_sign( $input, $signature, $key['private_key'], OPENSSL_ALGO_SHA256 ) ) {
			return Catalog::invalid( __( 'The private key could not be used to sign in. Save a new key.', 'liteforge-site-tools' ) );
		}
		$body     = http_build_query(
			array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $input . '.' . $encode( $signature ),
			),
			'',
			'&'
		);
		$response = Http::call( 'POST', self::TOKEN_URL, array( 'Content-Type' => 'application/x-www-form-urlencoded' ), $body );
		if ( is_wp_error( $response ) ) {
			return self::error( $response );
		}
		$token = $response['data']['access_token'] ?? '';
		if ( 200 !== $response['status'] || ! is_string( $token ) || ! preg_match( '/^[\x21-\x7E]+$/D', $token ) ) {
			return $response['status'] >= 500
				? self::error( $response )
				: new \WP_Error( 'lfst_google_signin', __( 'Google did not accept the key. It may have been deleted, or the clock of this server is wrong. Create a new key and paste it here.', 'liteforge-site-tools' ), array( 'status' => 502 ) );
		}
		return $token;
	}

	/**
	 * Calls a Google API.
	 *
	 * @param string                    $token  Access token.
	 * @param string                    $method HTTP method.
	 * @param string                    $url    Address.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @return array<string, mixed>|\WP_Error Decoded answer.
	 */
	private static function api( string $token, string $method, string $url, ?array $body = null ) {
		$response = Http::call( $method, $url, array( 'Authorization' => 'Bearer ' . $token ), $body );
		return ! is_wp_error( $response ) && in_array( $response['status'], array( 200, 204 ), true ) ? $response['data'] : self::error( $response );
	}

	/**
	 * Signs in once per page load and calls a Google API. For other features.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $url    Address on a Google API host. It must come from code, never from input.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @return array<string, mixed>|\WP_Error Decoded answer.
	 */
	public static function request( string $method, string $url, ?array $body = null ) {
		static $token = null;
		if ( ! is_string( $token ) ) {
			$token = self::token();
		}
		return is_wp_error( $token ) ? $token : self::api( $token, $method, $url, $body );
	}

	/**
	 * Explains why Google did not answer as hoped.
	 *
	 * @param array<string, mixed>|\WP_Error $response Result of Http::call().
	 * @return \WP_Error
	 */
	private static function error( $response ): \WP_Error {
		$status = is_wp_error( $response ) ? 0 : $response['status'];
		$text   = is_wp_error( $response ) ? '' : (string) wp_json_encode( $response['data'] );
		if ( 403 === $status && preg_match( '/SERVICE_DISABLED|accessNotConfigured/', $text ) ) {
			$message = __( 'The API is off in your Google Cloud project. Turn on the Google Search Console API and the Google Analytics Data API, wait a few minutes and try again.', 'liteforge-site-tools' );
		} elseif ( 403 === $status || 404 === $status ) {
			$message = __( 'The service account has no access to this property. Add its email address as a user there, then try again.', 'liteforge-site-tools' );
		} else {
			$outcome = Services::outcome( $response );
			$message = Status::problem( true === $outcome ? 'busy' : $outcome['code'], $status );
		}
		return new \WP_Error( 'lfst_google', $message, array( 'status' => 502 ) );
	}

	/**
	 * Signs in and lists the Search Console properties the account can see.
	 *
	 * @return array{message: string, choices: array<int, array{value: string, label: string}>}|\WP_Error
	 */
	public static function test() {
		$token = self::token();
		$sites = is_wp_error( $token ) ? $token : self::api( $token, 'GET', self::SEARCH );
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}
		$choices = array();
		foreach ( (array) ( $sites['siteEntry'] ?? array() ) as $site ) {
			if ( is_array( $site ) && self::is_property( $site['siteUrl'] ?? '' ) && 'siteUnverifiedUser' !== ( $site['permissionLevel'] ?? '' ) ) {
				$choices[] = array(
					'value' => $site['siteUrl'],
					'label' => $site['siteUrl'],
				);
			}
		}
		return array(
			'message' => $choices
				? __( 'Google accepted the key. Choose your Search Console property below.', 'liteforge-site-tools' )
				: __( 'Google accepted the key, but the account sees no Search Console property yet. Add its email address as a user in Search Console, then test again.', 'liteforge-site-tools' ),
			'choices' => $choices,
		);
	}

	/**
	 * Whether a value is a Search Console property.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_property( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '#^(?:sc-domain:[a-z0-9.-]{3,253}|https?://[a-z0-9.:-]{3,253}/[\x21-\x7E]{0,500})$#D', $value );
	}

	/**
	 * Figures of the last 28 days. Each part has its own error, so one missing permission does not hide the rest.
	 *
	 * @param bool $refresh Whether to ask Google again.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function report( bool $refresh ) {
		$settings = Connections::settings()['google'];
		$cached   = get_transient( self::CACHE );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		if ( '' === $settings['site'] && '' === $settings['property'] ) {
			return Catalog::invalid( __( 'Choose a Search Console property or enter an Analytics property ID, then save.', 'liteforge-site-tools' ) );
		}
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$report = array( 'time' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
		if ( '' !== $settings['site'] ) {
			$report['search'] = self::part( static fn() => self::search( $token, $settings['site'] ) );
		}
		if ( '' !== $settings['property'] ) {
			$report['visits'] = self::part( static fn() => self::visits( $token, $settings['property'] ) );
		}
		$failed = array_filter( $report, static fn( $part ) => is_array( $part ) && isset( $part['error'] ) );
		if ( ! $failed ) {
			set_transient( self::CACHE, $report, 6 * HOUR_IN_SECONDS );
		}
		return $report;
	}

	/**
	 * Runs one part of the report.
	 *
	 * @param callable $load Returns the part or an error.
	 * @return array<string, mixed>
	 */
	private static function part( callable $load ): array {
		$result = $load();
		return is_wp_error( $result ) ? array( 'error' => $result->get_error_message() ) : $result;
	}

	/**
	 * Forgets loaded figures.
	 *
	 * @return void
	 */
	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Search Console figures.
	 *
	 * @param string $token Access token.
	 * @param string $site  Property.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function search( string $token, string $site ) {
		$base = self::SEARCH . '/' . rawurlencode( $site );
		// Search Console counts days in Pacific time.
		$zone   = new \DateTimeZone( 'America/Los_Angeles' );
		$range  = array(
			'startDate' => wp_date( 'Y-m-d', time() - 28 * DAY_IN_SECONDS, $zone ),
			'endDate'   => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS, $zone ),
		);
		$totals = self::api( $token, 'POST', "{$base}/searchAnalytics/query", $range );
		if ( is_wp_error( $totals ) ) {
			return $totals;
		}
		$queries  = self::api( $token, 'POST', "{$base}/searchAnalytics/query", $range + array( 'dimensions' => array( 'query' ), 'rowLimit' => 10 ) );
		$sitemaps = self::api( $token, 'GET', "{$base}/sitemaps" );
		$number   = static fn( $value ) => is_numeric( $value ) ? (int) $value : 0;
		$rows     = static fn( $data, string $key ) => is_wp_error( $data ) ? array() : array_filter( (array) ( $data[ $key ] ?? array() ), 'is_array' );
		$total    = array_values( $rows( $totals, 'rows' ) )[0] ?? array();
		return array(
			'clicks'      => $number( $total['clicks'] ?? 0 ),
			'impressions' => $number( $total['impressions'] ?? 0 ),
			'queries'     => array_values(
				array_map(
					static fn( array $row ) => array(
						'query'       => is_string( $row['keys'][0] ?? null ) ? $row['keys'][0] : '',
						'clicks'      => $number( $row['clicks'] ?? 0 ),
						'impressions' => $number( $row['impressions'] ?? 0 ),
					),
					$rows( $queries, 'rows' )
				)
			),
			'sitemaps'    => array_values(
				array_map(
					static fn( array $row ) => array(
						'path'     => is_string( $row['path'] ?? null ) ? $row['path'] : '',
						'pending'  => ! empty( $row['isPending'] ),
						'errors'   => $number( $row['errors'] ?? 0 ),
						'warnings' => $number( $row['warnings'] ?? 0 ),
					),
					$rows( $sitemaps, 'sitemap' )
				)
			),
		);
	}

	/**
	 * Analytics figures.
	 *
	 * @param string $token    Access token.
	 * @param string $property Numeric property ID.
	 * @return array<string, int>|\WP_Error
	 */
	private static function visits( string $token, string $property ) {
		$metrics = array(
			'users'    => 'activeUsers',
			'sessions' => 'sessions',
			'views'    => 'screenPageViews',
		);
		$data    = self::api(
			$token,
			'POST',
			"https://analyticsdata.googleapis.com/v1beta/properties/{$property}:runReport",
			array(
				'dateRanges' => array(
					array(
						'startDate' => '28daysAgo',
						'endDate'   => 'yesterday',
					),
				),
				'metrics'    => array_map( static fn( string $name ) => array( 'name' => $name ), array_values( $metrics ) ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$result = array();
		foreach ( array_keys( $metrics ) as $index => $name ) {
			// Google leaves the row out when there were no visits.
			$value           = $data['rows'][0]['metricValues'][ $index ]['value'] ?? 0;
			$result[ $name ] = is_numeric( $value ) ? (int) $value : 0;
		}
		return $result;
	}
}
