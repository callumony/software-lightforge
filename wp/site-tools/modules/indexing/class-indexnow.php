<?php
/**
 * IndexNow: tells Bing, Yandex, Seznam, Naver and others about changed pages.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Indexing;

defined( 'ABSPATH' ) || exit;

/**
 * Collects changed addresses for a few minutes and sends them together.
 */
final class Indexnow {

	public const SEND = 'lfst_indexing_send';
	public const SENT = '_lfst_indexnow_sent';

	private const KEY      = 'lfst_indexnow_key';
	private const QUEUE    = 'lfst_indexnow_queue';
	private const LOG      = 'lfst_indexnow_log';
	private const ENDPOINT = 'https://api.indexnow.org/indexnow';
	private const BATCH    = 1000;

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'parse_request', array( self::class, 'serve_key' ), 0 );
		add_action( 'transition_post_status', array( self::class, 'changed' ), 10, 3 );
		add_action( 'pre_post_update', array( self::class, 'before' ), 10, 2 );
		add_action( self::SEND, array( self::class, 'send' ) );
	}

	/**
	 * Key that proves the site sent the message. It is public by design.
	 *
	 * @return string
	 */
	public static function key(): string {
		$key = get_option( self::KEY );
		if ( ! is_string( $key ) || '' === $key ) {
			$key = strtolower( wp_generate_password( 32, false ) );
			update_option( self::KEY, $key, true );
		}
		return $key;
	}

	/**
	 * Answers requests for the key file.
	 *
	 * @param \WP $wp Current request.
	 * @return void
	 */
	public static function serve_key( \WP $wp ): void {
		if ( self::key() . '.txt' === $wp->request ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
			echo esc_html( self::key() );
			exit;
		}
	}

	/**
	 * Reports a page that was published, changed or taken away.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function changed( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || ( 'publish' !== $new_status && 'publish' !== $old_status ) ) {
			return;
		}
		// A page that is no longer public is reported by before(), while its address is still known.
		if ( Pages::is_open( $post ) ) {
			self::add( array( (string) get_permalink( $post ) => $post->ID ) );
		}
	}

	/**
	 * Reports the present address of a page that is about to move or disappear.
	 *
	 * @param int                  $id   Post.
	 * @param array<string, mixed> $data New values.
	 * @return void
	 */
	public static function before( $id, $data ): void {
		$post = get_post( $id );
		if ( $post && Pages::is_open( $post ) && ( ( $data['post_status'] ?? '' ) !== 'publish' || ( $data['post_name'] ?? '' ) !== $post->post_name || (int) ( $data['post_parent'] ?? 0 ) !== $post->post_parent ) ) {
			self::add( array( (string) get_permalink( $post ) => $post->ID ) );
		}
	}

	/**
	 * Adds addresses to the queue.
	 *
	 * @param array<string, int> $pages Post identifiers by address.
	 * @return void
	 */
	public static function add( array $pages ): void {
		if ( '' !== Pages::blocked() ) {
			return;
		}
		$queue = get_option( self::QUEUE, array() );
		update_option( self::QUEUE, array_slice( ( is_array( $queue ) ? $queue : array() ) + $pages, 0, 10000, true ), false );
		if ( ! wp_next_scheduled( self::SEND ) ) {
			wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, self::SEND );
		}
	}

	/**
	 * Sends the waiting addresses.
	 *
	 * @return void
	 */
	public static function send(): void {
		$queue = get_option( self::QUEUE, array() );
		if ( ! is_array( $queue ) || ! $queue || '' !== Pages::blocked() ) {
			return;
		}
		$batch    = array_slice( $queue, 0, self::BATCH, true );
		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'user-agent'  => 'Liteforge',
				'headers'     => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'        => wp_json_encode(
					array(
						'host'        => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
						'key'         => self::key(),
						'keyLocation' => home_url( '/' . self::key() . '.txt' ),
						'urlList'     => array_map( 'strval', array_keys( $batch ) ),
					)
				),
			)
		);
		$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$ok       = in_array( $status, array( 200, 202 ), true );
		$again    = 0 === $status || 429 === $status || $status >= 500;
		if ( $ok ) {
			foreach ( array_filter( $batch ) as $id ) {
				update_post_meta( $id, self::SENT, time() );
			}
		}
		if ( ! $again ) {
			// Read again: pages may have changed while the message was on its way.
			$queue = array_diff_key( (array) get_option( self::QUEUE, array() ), $batch );
			update_option( self::QUEUE, $queue, false );
		}
		self::log( $status, count( $batch ) );
		if ( $queue ) {
			wp_schedule_single_event( time() + ( $again ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS ), self::SEND );
		}
	}

	/**
	 * Keeps the last messages.
	 *
	 * @param int $status HTTP status, or 0 when there was no answer.
	 * @param int $count  Number of addresses.
	 * @return void
	 */
	private static function log( int $status, int $count ): void {
		$log = get_option( self::LOG, array() );
		array_unshift( $log, compact( 'status', 'count' ) + array( 'time' => time() ) );
		update_option( self::LOG, array_slice( $log, 0, 20 ), false );
	}

	/**
	 * State for the settings screen.
	 *
	 * @return array{waiting: int, key: string, log: array<int, array{time: string, ok: bool, text: string}>}
	 */
	public static function state(): array {
		$log = get_option( self::LOG, array() );
		return array(
			'waiting' => count( (array) get_option( self::QUEUE, array() ) ),
			'key'     => home_url( '/' . self::key() . '.txt' ),
			'log'     => array_map(
				static fn( array $entry ): array => array(
					'time' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry['time'] ),
					'ok'   => in_array( $entry['status'], array( 200, 202 ), true ),
					'text' => self::explain( $entry['status'], $entry['count'] ),
				),
				is_array( $log ) ? $log : array()
			),
		);
	}

	/**
	 * Explains an answer.
	 *
	 * @param int $status HTTP status.
	 * @param int $count  Number of addresses.
	 * @return string
	 */
	private static function explain( int $status, int $count ): string {
		switch ( $status ) {
			case 200:
			case 202:
				/* translators: %d: number of pages. */
				return sprintf( _n( '%d address was received.', '%d addresses were received.', $count, 'liteforge-site-tools' ), $count );
			case 403:
				return __( 'The key was refused. Open the key address below. It must show only the key.', 'liteforge-site-tools' );
			case 400:
			case 422:
				return __( 'The addresses were refused. The site address under Settings, General may not be the public one.', 'liteforge-site-tools' );
			case 429:
				return __( 'Too many messages were sent. It tries again in an hour.', 'liteforge-site-tools' );
			case 0:
				return __( 'There was no answer. It tries again in an hour.', 'liteforge-site-tools' );
		}
		/* translators: %d: HTTP status code. */
		return sprintf( __( 'The service answered with error %d.', 'liteforge-site-tools' ), $status );
	}
}
