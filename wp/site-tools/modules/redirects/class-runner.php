<?php
/**
 * Front end.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Answers requests for redirected addresses.
 */
final class Runner {

	/**
	 * Whether this request is answered with 410 Gone.
	 *
	 * @var bool
	 */
	private static bool $gone = false;

	/**
	 * Redirects the current request when a redirect matches.
	 *
	 * Runs on do_parse_request. WordPress applies that filter only when it is about to look up a page, so the
	 * dashboard, the login screen, Ajax and cron never get here.
	 *
	 * @param bool $parse Whether WordPress parses the request.
	 * @return bool Unchanged.
	 */
	public static function handle( $parse ) {
		// phpcs:disable WordPress.Security.NonceVerification -- Reads a public address and changes nothing.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || is_admin() || wp_doing_ajax() || wp_doing_cron() || is_customize_preview() || isset( $_GET['rest_route'] ) || isset( $_GET['preview'] ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return $parse;
		}
		// phpcs:enable
		$source  = new Database_Source();
		$request = $source->is_empty() ? null : Path::request();
		if ( ! $request ) {
			return $parse;
		}
		$trace = Matcher::trace( $source, $request['path'], $request['query'] );
		if ( ! $trace['steps'] || 'loop' === $trace['end'] || Path::is_protected( $request['path'] ) ) {
			return $parse;
		}
		$found = $trace['steps'][0];
		if ( 410 === $found['rule']->status ) {
			self::$gone = true;
			Store::hit( $found['rule']->id );
			add_filter( 'request', static fn(): array => array( 'error' => '404' ), PHP_INT_MAX );
			remove_action( 'template_redirect', 'redirect_canonical' );
			add_action( 'send_headers', static fn() => status_header( 410 ) );
			return $parse;
		}
		self::send( $found['rule'], $found['url'] );
		return $parse;
	}

	/**
	 * Sends the visitor to the new address and stops.
	 *
	 * @param Rule   $rule Redirect.
	 * @param string $url  New address.
	 * @return void
	 */
	private static function send( Rule $rule, string $url ): void {
		if ( headers_sent() ) {
			return;
		}
		if ( in_array( $rule->status, array( 301, 308 ), true ) ) {
			// Browsers otherwise remember a permanent redirect for good, even after the owner corrects it.
			header( 'Cache-Control: max-age=3600' );
		} else {
			nocache_headers();
		}
		// phpcs:ignore WordPress.Security.SafeRedirect -- The host is this site or was entered by an administrator, see Rule::resolve().
		if ( ! wp_redirect( $url, $rule->status, 'Liteforge' ) ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		Store::hit( $rule->id );
		exit;
	}

	/**
	 * Whether this request is answered with 410 Gone.
	 *
	 * @return bool
	 */
	public static function is_gone(): bool {
		return self::$gone;
	}
}
