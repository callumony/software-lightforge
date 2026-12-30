<?php
/**
 * Measuring how one page is built.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Watches one request that carries a signed token, made by the administrator who started the check.
 *
 * The page is built as a visitor would get it, without the admin bar. Every other request is left alone.
 */
final class Probe {

	public const PARAM = 'lfst_speed';

	private const TTL     = 10 * MINUTE_IN_SECONDS;
	private const RESULT  = 'lfst_speed_';
	private const SLOWEST = 5;

	/**
	 * Identifier of the running check, or an empty string.
	 *
	 * @var string
	 */
	private static string $id = '';

	/**
	 * User who started the check.
	 *
	 * @var int
	 */
	private static int $user = 0;

	/**
	 * Times at which stages ended.
	 *
	 * @var array<string, float>
	 */
	private static array $marks = array();

	/**
	 * Requests to other servers made while building the page.
	 *
	 * @var array<int, array{host: string, ms: int}>
	 */
	private static array $calls = array();

	/**
	 * Start of the running request to another server.
	 *
	 * @var float
	 */
	private static float $call = 0.0;

	/**
	 * Key of the page.
	 *
	 * @var string
	 */
	private static string $page = 'other';

	/**
	 * Creates the address of a page to test.
	 *
	 * @param string $url Page on this site.
	 * @return array{id: string, url: string}
	 */
	public static function create( string $url ): array {
		$id    = bin2hex( random_bytes( 8 ) );
		$token = get_current_user_id() . '.' . ( time() + self::TTL ) . '.' . $id;
		return array(
			'id'  => $id,
			'url' => add_query_arg( self::PARAM, $token . '.' . self::sign( $token ), $url ),
		);
	}

	/**
	 * Signature of a token.
	 *
	 * @param string $token User, expiry and identifier.
	 * @return string
	 */
	private static function sign( string $token ): string {
		return hash_hmac( 'sha256', 'lfst_speed|' . $token, wp_salt( 'nonce' ) );
	}

	/**
	 * Starts watching when the request carries a valid token. The user is checked as soon as WordPress knows who it is.
	 *
	 * @return void
	 */
	public static function register(): void {
		$given = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- The signature below is checked instead.
		if ( '' === $given || is_admin() || ! preg_match( '/^(([1-9]\d{0,18})\.(\d{10,12})\.([a-f0-9]{16}))\.([a-f0-9]{64})$/D', $given, $parts ) ) {
			return;
		}
		if ( ! hash_equals( self::sign( $parts[1] ), $parts[5] ) || (int) $parts[3] < time() ) {
			return;
		}
		self::$user = (int) $parts[2];
		self::$id   = $parts[4];
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core constant.
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Page cache plugins agree on this name.
		}
		self::mark( 'boot' );
		add_action( 'init', array( self::class, 'become_visitor' ), PHP_INT_MIN );
		add_action( 'init', array( self::class, 'mark_init' ), PHP_INT_MAX );
		add_action( 'wp', array( self::class, 'mark_query' ), PHP_INT_MAX );
		add_action( 'send_headers', array( self::class, 'headers' ), PHP_INT_MAX );
		add_filter( 'pre_http_request', array( self::class, 'call_starts' ), PHP_INT_MAX );
		add_action( 'http_api_debug', array( self::class, 'call_ends' ), 10, 5 );
		// WordPress sends the finished page at priority 1.
		add_action( 'shutdown', array( self::class, 'finish' ), 2 );
	}

	/**
	 * Whether this request is being measured.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return '' !== self::$id;
	}

	/**
	 * Checks who is asking, then builds the rest of the page for a visitor.
	 *
	 * @return void
	 */
	public static function become_visitor(): void {
		if ( get_current_user_id() !== self::$user || ! current_user_can( 'manage_options' ) ) {
			self::$id = '';
			return;
		}
		wp_set_current_user( 0 );
		add_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		// A shop may start a new cart for this "visitor". The administrator's own cookies must stay as they are.
		header_register_callback(
			static function () {
				header_remove( 'Set-Cookie' );
			}
		);
	}

	/**
	 * Keeps the tested page out of caches and search engines.
	 *
	 * @return void
	 */
	public static function headers(): void {
		if ( self::active() && ! headers_sent() ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex' );
		}
	}

	/**
	 * Remembers when a stage ended.
	 *
	 * @param string $stage Stage name.
	 * @return void
	 */
	private static function mark( string $stage ): void {
		self::$marks[ $stage ] = microtime( true );
	}

	/**
	 * Marks the end of the setup.
	 *
	 * @return void
	 */
	public static function mark_init(): void {
		self::mark( 'init' );
	}

	/**
	 * Marks the end of the main query and remembers which page it is.
	 *
	 * @return void
	 */
	public static function mark_query(): void {
		self::mark( 'query' );
		self::$page = Page::current();
	}

	/**
	 * Notes the start of a request to another server.
	 *
	 * @param mixed $response Answer given in advance, or false.
	 * @return mixed
	 */
	public static function call_starts( $response ) {
		self::$call = false === $response ? microtime( true ) : 0.0;
		return $response;
	}

	/**
	 * Notes the end of a request to another server. Only the host is kept, because addresses can contain keys.
	 *
	 * @param mixed  $response  Answer.
	 * @param string $context   Always "response".
	 * @param string $transport Class that made the request.
	 * @param array  $args      Request options.
	 * @param string $url       Address.
	 * @return void
	 */
	public static function call_ends( $response, $context, $transport, $args, $url ): void {
		$time = self::ms( microtime( true ) - self::$call );
		// WordPress starts its scheduled tasks with a request that it does not wait for.
		$short = is_array( $args ) && empty( $args['blocking'] ) && $time < 50;
		if ( self::$call > 0 && ! $short && count( self::$calls ) < 50 ) {
			self::$calls[] = array(
				'host' => (string) wp_parse_url( (string) $url, PHP_URL_HOST ),
				'ms'   => $time,
			);
		}
		self::$call = 0.0;
	}

	/**
	 * Seconds as whole milliseconds.
	 *
	 * @param float $seconds Seconds.
	 * @return int
	 */
	private static function ms( float $seconds ): int {
		return (int) round( max( 0, $seconds ) * 1000 );
	}

	/**
	 * Stores the result for the administrator who started the check.
	 *
	 * @return void
	 */
	public static function finish(): void {
		if ( ! self::active() ) {
			return;
		}
		$end     = microtime( true );
		$request = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::$marks['boot'];
		$stages  = array();
		$last    = $request;
		foreach ( array( 'boot', 'init', 'query' ) as $stage ) {
			if ( isset( self::$marks[ $stage ] ) ) {
				$stages[ $stage ] = self::ms( self::$marks[ $stage ] - $last );
				$last             = self::$marks[ $stage ];
			}
		}
		$stages['build'] = self::ms( $end - $last );
		$status          = http_response_code();
		set_transient(
			self::RESULT . self::$id,
			array(
				'user'     => self::$user,
				'page'     => self::$page,
				'status'   => is_int( $status ) ? $status : 0,
				'ms'       => self::ms( $end - $request ),
				'stages'   => $stages,
				'memory'   => memory_get_peak_usage( true ),
				'calls'    => self::$calls,
				'database' => self::database(),
			),
			self::TTL
		);
	}

	/**
	 * Number of queries and the slowest and most repeated ones. Values in the queries are replaced with question marks.
	 *
	 * @return array{queries: int, logged: int, ms: int, slowest: array, repeated: array}
	 */
	private static function database(): array {
		global $wpdb;
		$queries = $wpdb->num_queries;
		$total   = 0.0;
		$slowest = array();
		$counts  = array();
		$log     = array_values( array_filter( (array) $wpdb->queries, 'is_array' ) );
		foreach ( $log as $entry ) {
			$total         += (float) $entry[1];
			$sql            = self::mask( (string) $entry[0] );
			$counts[ $sql ] = ( $counts[ $sql ] ?? 0 ) + 1;
			$slowest[]      = array(
				'sql' => $sql,
				'ms'  => round( (float) $entry[1] * 1000, 1 ),
				'by'  => self::caller( (string) ( $entry[2] ?? '' ) ),
			);
		}
		usort( $slowest, static fn( $a, $b ) => $b['ms'] <=> $a['ms'] );
		arsort( $counts );
		$repeated = array();
		foreach ( array_slice( array_filter( $counts, static fn( $n ) => $n >= 10 ), 0, self::SLOWEST, true ) as $sql => $count ) {
			$repeated[] = array(
				'sql'   => (string) $sql,
				'count' => $count,
			);
		}
		return array(
			'queries'  => $queries,
			'logged'   => count( $log ),
			'ms'       => self::ms( $total ),
			'slowest'  => array_slice( $slowest, 0, self::SLOWEST ),
			'repeated' => $repeated,
		);
	}

	/**
	 * Shortens a query and hides the values in it.
	 *
	 * @param string $sql Query.
	 * @return string
	 */
	private static function mask( string $sql ): string {
		$sql = (string) preg_replace( array( "/'(?:[^'\\\\]|\\\\.|'')*+'/s", '/"(?:[^"\\\\]|\\\\.)*+"/s', '/\b\d+(?:\.\d+)?\b/', '/\?(?:\s*,\s*\?)+/', '/\s+/' ), array( '?', '?', '?', '?', ' ' ), substr( $sql, 0, 20000 ) );
		return mb_strimwidth( trim( wp_check_invalid_utf8( $sql, true ) ), 0, 200, '…' );
	}

	/**
	 * Last functions that led to a query.
	 *
	 * @param string $trace Comma separated list of functions.
	 * @return string
	 */
	private static function caller( string $trace ): string {
		$steps = array_filter( array_map( 'trim', explode( ',', $trace ) ), static fn( $step ) => ! preg_match( '/^(?:require|include|wpdb->|do_action|apply_filters|WP_Hook->|call_user_func)/', $step ) );
		return mb_strimwidth( implode( ' > ', array_slice( $steps, -3 ) ), 0, 200, '…' );
	}

	/**
	 * Result of a check.
	 *
	 * @param string $id Identifier from create().
	 * @return array<string, mixed>|null Null when there is none or it belongs to someone else.
	 */
	public static function result( string $id ): ?array {
		$result = get_transient( self::RESULT . $id );
		if ( ! is_array( $result ) || get_current_user_id() !== $result['user'] ) {
			return null;
		}
		unset( $result['user'] );
		return $result;
	}
}
