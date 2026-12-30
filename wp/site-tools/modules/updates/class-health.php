<?php
/**
 * Checks that the site still opens.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Visits this site as a stranger before and after an update. It uses the same method as WordPress does for plugins.
 */
final class Health {

	/** Name of a request that only answers "yes". It also loads the part of WordPress that runs the admin area. */
	private const PING = 'lfst_updates_ping';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_nopriv_' . self::PING, static fn() => wp_send_json_success() );
	}

	/**
	 * Visits the home page and the admin area.
	 *
	 * @return array{state: string, text: string} State is "ok", "broken", or "unknown" when the site cannot reach itself.
	 */
	public static function check(): array {
		foreach ( array( home_url( '/' ), add_query_arg( 'action', self::PING, admin_url( 'admin-ajax.php' ) ) ) as $url ) {
			$result = self::visit( $url );
			if ( 'ok' !== $result['state'] ) {
				return $result;
			}
		}
		return array(
			'state' => 'ok',
			'text'  => '',
		);
	}

	/**
	 * Checks again after a pause, because a server that was just busy often answers the second time.
	 *
	 * @return array{state: string, text: string}
	 */
	public static function check_twice(): array {
		// PHP can keep using the old files for two seconds.
		sleep( 2 );
		$result = self::check();
		if ( 'ok' !== $result['state'] ) {
			sleep( 3 );
			$result = self::check();
		}
		return $result;
	}

	/**
	 * Requests one address and asks WordPress to report a fatal error in it.
	 *
	 * @param string $url Address on this site.
	 * @return array{state: string, text: string}
	 */
	private static function visit( string $url ): array {
		// During an update only a request with the time from the maintenance file gets through.
		$file  = ABSPATH . '.maintenance';
		$nonce = is_file( $file ) && preg_match( '/\$upgrading\s*=\s*(\d+)/', (string) file_get_contents( $file ), $match ) ? $match[1] : (string) wp_rand( 1000000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$key   = md5( $nonce );
		set_transient( 'scrape_key_' . $key, $nonce, 60 );
		$headers = array( 'Cache-Control' => 'no-cache' );
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$headers['Authorization'] = 'Basic ' . sodium_bin2base64( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ), SODIUM_BASE64_VARIANT_ORIGINAL ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The site's own password prompt, repeated unchanged as Site Health does.
		}
		$response = wp_remote_get(
			add_query_arg(
				array(
					'wp_scrape_key'   => $key,
					'wp_scrape_nonce' => $nonce,
					'lfst_check'      => wp_rand(),
				),
				$url
			),
			array(
				'timeout'             => 30,
				'redirection'         => 2,
				'limit_response_size' => 5 * MB_IN_BYTES,
				'headers'             => $headers,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		delete_transient( 'scrape_key_' . $key );
		if ( is_wp_error( $response ) ) {
			return array(
				'state' => 'unknown',
				'text'  => $response->get_error_message(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$report = array();
		if ( preg_match( "/wp_scraping_result_start:{$key} ######(.*?)###### wp_scraping_result_end:{$key}/s", wp_remote_retrieve_body( $response ), $match ) ) {
			$report = json_decode( trim( $match[1] ), true );
		}
		if ( is_array( $report ) && isset( $report['type'] ) ) {
			$text = strtok( (string) ( $report['message'] ?? '' ), "\n" ) . ' (' . basename( (string) ( $report['file'] ?? '' ) ) . ':' . (int) ( $report['line'] ?? 0 ) . ')';
			return array(
				'state' => 'broken',
				'text'  => sanitize_text_field( substr( $text, 0, 400 ) ),
			);
		}
		if ( $status >= 500 ) {
			return array(
				'state' => 503 === $status ? 'unknown' : 'broken',
				/* translators: %d: HTTP status code. */
				'text'  => sprintf( __( 'The site answered with status %d.', 'liteforge-site-tools' ), $status ),
			);
		}
		return array(
			'state' => 'ok',
			'text'  => '',
		);
	}
}
