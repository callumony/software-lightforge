<?php
/**
 * REST routes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the email screen. Every route needs the manage_options capability, and none returns the password.
 */
final class Rest {

	private const PER_PAGE = 25;

	/** Seconds after which a message without a result will not get one any more. */
	private const LOST = 10 * MINUTE_IN_SECONDS;

	/**
	 * Registers one route.
	 *
	 * @param string               $path     Path below /mail/.
	 * @param string               $method   HTTP method.
	 * @param callable             $callback Returns data or an error.
	 * @param array<string, mixed> $args     Argument schemas.
	 * @return void
	 */
	private static function route( string $path, string $method, callable $callback, array $args = array() ): void {
		register_rest_route(
			'liteforge/v1',
			'/mail/' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static fn( \WP_REST_Request $request ) => rest_ensure_response( $callback( $request ) ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Registers all routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$text = static fn( int $max ): array => array(
			'type'      => 'string',
			'required'  => true,
			'maxLength' => $max,
		);
		self::route( 'status', 'GET', array( self::class, 'status' ) );
		self::route(
			'password',
			'POST',
			static function ( \WP_REST_Request $request ) {
				$saved = Password::save( $request['value'], $request['host'] );
				return is_wp_error( $saved ) ? $saved : self::status();
			},
			array(
				'value' => $text( 1024 ),
				'host'  => $text( 253 ),
			)
		);
		self::route(
			'password',
			'DELETE',
			static function (): array {
				Password::delete();
				return self::status();
			}
		);
		self::route( 'test', 'POST', static fn() => Tester::run() );
		self::route( 'send', 'POST', static fn( \WP_REST_Request $request ) => Tester::send( $request['to'] ), array( 'to' => $text( 254 ) ) );
		self::route( 'dns', 'GET', static fn() => Dns::report() );
		self::route(
			'failures',
			'DELETE',
			static function (): array {
				Failures::clear();
				return self::status();
			}
		);
		self::route(
			'log',
			'GET',
			array( self::class, 'log' ),
			array(
				'result' => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array( '', 'sent', 'failed', 'handed', 'open' ),
				),
				'page'   => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
					'maximum' => 10000,
				),
			)
		);
		self::route(
			'log',
			'DELETE',
			static function (): array {
				Log::clear();
				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * Everything the screen needs besides the settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$settings = Mail::settings();
		$failures = Failures::get();
		return array(
			'password'  => Password::describe( $settings['host'] ),
			'provider'  => Providers::identify( $settings['host'] ),
			'providers' => Providers::describe(),
			'ports'     => Server::ports(),
			'local'     => Server::is_host( $settings['host'] ) && Server::is_local( $settings['host'] ),
			'others'    => Source::others(),
			'failures'  => $failures ? array(
				'summary' => Failures::summary( $failures ),
				'reason'  => $failures['reason'],
			) : null,
			'email'     => wp_get_current_user()->user_email,
			'cronOff'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}

	/**
	 * Lists log entries.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	public static function log( \WP_REST_Request $request ): array {
		$found  = Log::find( $request['result'], self::PER_PAGE, ( $request['page'] - 1 ) * self::PER_PAGE );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$labels = array();
		$items  = array();
		foreach ( $found['rows'] as $row ) {
			$time                      = (int) strtotime( $row['sent_at'] . ' UTC' );
			$labels[ $row['source'] ] ??= Source::label( $row['source'] );
			$items[]                   = array(
				'id'        => (int) $row['id'],
				'time'      => wp_date( $format, $time ),
				'recipient' => $row['recipient'],
				'subject'   => $row['subject'],
				'source'    => $labels[ $row['source'] ],
				'caller'    => $row['caller'],
				'result'    => 'open' === $row['result'] && $time < time() - self::LOST ? 'lost' : $row['result'],
				'error'     => $row['error'],
			);
		}
		return array(
			'items' => $items,
			'total' => $found['total'],
			'pages' => (int) ceil( $found['total'] / self::PER_PAGE ),
		);
	}
}
