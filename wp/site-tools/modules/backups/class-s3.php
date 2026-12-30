<?php
/**
 * S3-compatible storage.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reads pieces of a local file; messages are escaped where they are shown.

/**
 * Sends backups to Amazon S3 or a service with the same interface, signed with AWS Signature Version 4.
 */
final class S3 implements Destination {

	/** Size of one piece. Services refuse smaller ones, except for the last. */
	private const PIECE = 5 * MB_IN_BYTES;

	/** Attempts for one request before giving up. */
	private const TRIES = 4;

	/** Hash of an empty body. */
	private const NOTHING = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/**
	 * Module settings.
	 *
	 * @var array<string, mixed>
	 */
	private array $settings;

	/**
	 * Uses the owner's settings.
	 *
	 * @param array<string, mixed> $settings Module settings.
	 */
	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Name shown to the owner.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'S3 storage', 'liteforge-site-tools' );
	}

	/**
	 * Whether everything that is needed has been filled in.
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		return $this->settings['s3_enabled'] && '' === $this->missing();
	}

	/**
	 * What still has to be filled in.
	 *
	 * @return string Empty when nothing is missing.
	 */
	private function missing(): string {
		if ( '' === self::check_endpoint( $this->settings['s3_endpoint'] ) ) {
			return __( 'Enter the address of the storage service, starting with https://.', 'liteforge-site-tools' );
		}
		if ( '' === $this->settings['s3_bucket'] || '' === $this->settings['s3_region'] || '' === $this->settings['s3_key'] ) {
			return __( 'Enter the bucket, the region and the access key ID.', 'liteforge-site-tools' );
		}
		if ( '' === Secrets::get( 's3' ) ) {
			return 'locked' === Secrets::state( 's3' ) ? __( 'The saved secret key can no longer be read, because the security keys in wp-config.php changed. Enter it again.', 'liteforge-site-tools' ) : __( 'Save the secret access key.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Checks the address of a service.
	 *
	 * @param string $url Address.
	 * @return string Address without a trailing slash, or an empty string when it is not usable.
	 */
	public static function check_endpoint( string $url ): string {
		$url   = untrailingslashit( trim( $url ) );
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) || array_diff_key( $parts, array_flip( array( 'scheme', 'host', 'port' ) ) ) || preg_match( '/[^A-Za-z0-9.:\/\[\]-]/', $url ) ) {
			return '';
		}
		if ( 'https' === ( $parts['scheme'] ?? '' ) ) {
			return $url;
		}
		/**
		 * Filters whether a storage service may be used without encryption, for example one on the same machine.
		 *
		 * @param bool   $allowed Whether to allow http. Default false.
		 * @param string $host    Host name.
		 */
		return 'http' === ( $parts['scheme'] ?? '' ) && apply_filters( 'lfst_backup_s3_allow_http', false, $parts['host'] ) ? $url : '';
	}

	/**
	 * Sends the next piece of a file.
	 *
	 * @param string               $file  Full path of the file.
	 * @param string               $name  Name for the copy.
	 * @param array<string, mixed> $state State, updated in place.
	 * @return bool Whether the file has arrived complete.
	 * @throws Problem When the service refuses it.
	 */
	public function send( string $file, string $name, array &$state ): bool {
		$size = (int) filesize( $file );
		if ( $size <= self::PIECE ) {
			$this->request( 'PUT', $name, array(), (string) file_get_contents( $file ) );
			return $this->has_arrived( $name, $size );
		}
		if ( empty( $state['upload'] ) ) {
			$reply = $this->request( 'POST', $name, array( 'uploads' => '' ) );
			if ( ! preg_match( '~<UploadId>([^<]+)</UploadId>~', $reply['body'], $found ) ) {
				throw new Problem( __( 'The storage service gave an answer that does not follow the S3 rules. Check its address.', 'liteforge-site-tools' ), 'lfst_backup_s3' );
			}
			$state = array(
				'upload' => html_entity_decode( $found[1], ENT_QUOTES | ENT_XML1 ),
				'tags'   => array(),
			);
			return false;
		}
		$number = count( $state['tags'] ) + 1;
		$offset = ( $number - 1 ) * self::PIECE;
		if ( $offset < $size ) {
			$reply           = $this->request(
				'PUT',
				$name,
				array(
					'partNumber' => (string) $number,
					'uploadId'   => $state['upload'],
				),
				(string) file_get_contents( $file, false, null, $offset, self::PIECE )
			);
			$state['tags'][] = $reply['tag'];
			return false;
		}
		$xml = '<CompleteMultipartUpload xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		foreach ( $state['tags'] as $i => $tag ) {
			$xml .= '<Part><PartNumber>' . ( $i + 1 ) . '</PartNumber><ETag>' . esc_xml( $tag ) . '</ETag></Part>';
		}
		$reply = $this->request( 'POST', $name, array( 'uploadId' => $state['upload'] ), $xml . '</CompleteMultipartUpload>' );
		// This request can fail after the service has already answered with "200 OK".
		if ( str_contains( $reply['body'], '<Error>' ) ) {
			throw $this->refused( 200, $reply['body'] );
		}
		return $this->has_arrived( $name, $size );
	}

	/**
	 * Checks the size of a copy.
	 *
	 * @param string $name Name of the copy.
	 * @param int    $size Expected size.
	 * @return bool
	 * @throws Problem When it differs.
	 */
	private function has_arrived( string $name, int $size ): bool {
		$reply = $this->request( 'HEAD', $name );
		if ( $reply['size'] !== $size ) {
			throw new Problem( __( 'The copy at the storage service does not have the right size. It will be sent again next time.', 'liteforge-site-tools' ), 'lfst_backup_s3' );
		}
		return true;
	}

	/**
	 * Drops an unfinished transfer, because services charge for stored pieces.
	 *
	 * @param string               $name  Name for the copy.
	 * @param array<string, mixed> $state State from send().
	 * @return void
	 */
	public function abandon( string $name, array $state ): void {
		if ( ! empty( $state['upload'] ) ) {
			$this->request( 'DELETE', $name, array( 'uploadId' => $state['upload'] ) );
		}
	}

	/**
	 * Deletes a copy.
	 *
	 * @param string $name Name of the copy.
	 * @return void
	 */
	public function delete( string $name ): void {
		$this->request( 'DELETE', $name );
	}

	/**
	 * Writes and deletes a small file.
	 *
	 * @return void
	 * @throws Problem When something is missing or refused.
	 */
	public function test(): void {
		$missing = $this->missing();
		if ( '' !== $missing ) {
			throw new Problem( $missing, 'lfst_backup_s3', 400 );
		}
		$name = 'lfst-connection-test-' . bin2hex( random_bytes( 4 ) ) . '.txt';
		$this->request( 'PUT', $name, array(), 'This file tests the connection and can be deleted.' );
		$this->request( 'DELETE', $name );
	}

	/**
	 * Sends one signed request, again after a passing error.
	 *
	 * @param string                $method HTTP method.
	 * @param string                $name   Name of the copy, without the folder from the settings.
	 * @param array<string, string> $query  Query parameters.
	 * @param string                $body   Body.
	 * @return array{body: string, tag: string, size: int}
	 * @throws Problem When there is no answer or the service refuses.
	 */
	private function request( string $method, string $name, array $query = array(), string $body = '' ): array {
		$endpoint = self::check_endpoint( $this->settings['s3_endpoint'] );
		$secret   = Secrets::get( 's3' );
		if ( '' === $endpoint || '' === $secret ) {
			throw new Problem( $this->missing(), 'lfst_backup_s3' );
		}
		$path = '/' . $this->settings['s3_bucket'] . '/' . ltrim( trim( $this->settings['s3_folder'], '/' ) . '/' . $name, '/' );
		$path = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		ksort( $query );
		$pairs = array();
		foreach ( $query as $key => $value ) {
			$pairs[] = rawurlencode( $key ) . '=' . rawurlencode( $value );
		}
		$query = implode( '&', $pairs );
		for ( $try = 1; ; $try++ ) {
			$response = wp_remote_request(
				$endpoint . $path . ( '' === $query ? '' : '?' . $query ),
				array(
					'method'              => $method,
					'headers'             => $this->sign( $method, (string) preg_replace( '~^https?://~', '', $endpoint ), $path, $query, $body, $secret ),
					'body'                => '' === $body ? null : $body,
					'timeout'             => 60,
					// A redirect would need a new signature, and would send the backup somewhere the owner did not choose.
					'redirection'         => 0,
					'limit_response_size' => MB_IN_BYTES,
					'user-agent'          => 'Liteforge',
				)
			);
			$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( ( $status >= 200 && $status < 300 ) || ( 'DELETE' === $method && 404 === $status ) ) {
				return array(
					'body' => (string) wp_remote_retrieve_body( $response ),
					'tag'  => (string) wp_remote_retrieve_header( $response, 'etag' ),
					'size' => (int) wp_remote_retrieve_header( $response, 'content-length' ),
				);
			}
			if ( $try >= self::TRIES || ( $status && $status < 500 && 429 !== $status ) ) {
				if ( ! $status ) {
					throw new Problem( __( 'The storage service did not answer. Check its address, and ask your host whether outgoing connections are allowed.', 'liteforge-site-tools' ), 'lfst_backup_s3' );
				}
				throw $this->refused( $status, (string) wp_remote_retrieve_body( $response ) );
			}
			sleep( $try );
		}
	}

	/**
	 * Explains why the service refused a request. Only the error code is used, because the rest of the answer can repeat
	 * parts of the request.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Answer.
	 * @return Problem
	 */
	private function refused( int $status, string $body ): Problem {
		$code  = preg_match( '~<Code>([A-Za-z0-9]{1,60})</Code>~', $body, $found ) ? $found[1] : (string) $status;
		$texts = array(
			'InvalidAccessKeyId'    => __( 'The storage service does not know this access key ID.', 'liteforge-site-tools' ),
			'SignatureDoesNotMatch' => __( 'The storage service says the secret key is wrong. Save it again.', 'liteforge-site-tools' ),
			'AccessDenied'          => __( 'The access key may not write to this bucket. Allow it to read, write and delete objects.', 'liteforge-site-tools' ),
			'NoSuchBucket'          => __( 'The bucket does not exist. Create it at the storage service, or correct its name.', 'liteforge-site-tools' ),
			'RequestTimeTooSkewed'  => __( 'The clock of this server is wrong, so the storage service refuses its requests. Ask your host to correct it.', 'liteforge-site-tools' ),
			'PermanentRedirect'     => __( 'The bucket is in another region. Correct the address and the region.', 'liteforge-site-tools' ),
		);
		$text  = $texts[ $code ] ?? __( 'The storage service refused the request.', 'liteforge-site-tools' );
		return new Problem( "{$text} ({$code})", 'lfst_backup_s3' );
	}

	/**
	 * Headers with an AWS Signature Version 4.
	 *
	 * @param string $method HTTP method.
	 * @param string $host   Host, with its port when it is not the usual one.
	 * @param string $path   Encoded path.
	 * @param string $query  Encoded query, sorted by name.
	 * @param string $body   Body.
	 * @param string $secret Secret access key.
	 * @return array<string, string>
	 */
	private function sign( string $method, string $host, string $path, string $query, string $body, string $secret ): array {
		$time    = gmdate( 'Ymd\THis\Z' );
		$day     = substr( $time, 0, 8 );
		$scope   = "{$day}/{$this->settings['s3_region']}/s3/aws4_request";
		$hash    = '' === $body ? self::NOTHING : hash( 'sha256', $body );
		$names   = 'host;x-amz-content-sha256;x-amz-date';
		$request = implode( "\n", array( $method, $path, $query, "host:{$host}", "x-amz-content-sha256:{$hash}", "x-amz-date:{$time}", '', $names, $hash ) );
		$text    = implode( "\n", array( 'AWS4-HMAC-SHA256', $time, $scope, hash( 'sha256', $request ) ) );
		$key     = 'AWS4' . $secret;
		foreach ( array( $day, $this->settings['s3_region'], 's3', 'aws4_request' ) as $part ) {
			$key = hash_hmac( 'sha256', $part, $key, true );
		}
		$signature = hash_hmac( 'sha256', $text, $key );
		return array(
			'x-amz-content-sha256' => $hash,
			'x-amz-date'           => $time,
			'Content-Type'         => 'application/octet-stream',
			'Authorization'        => "AWS4-HMAC-SHA256 Credential={$this->settings['s3_key']}/{$scope}, SignedHeaders={$names}, Signature={$signature}",
		);
	}
}
