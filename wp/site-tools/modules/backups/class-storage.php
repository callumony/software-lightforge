<?php
/**
 * Where backups are kept.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Finds a folder outside the public part of the server when it can, and checks from the outside when it cannot.
 */
final class Storage {

	/** Option with the chosen folder. */
	public const OPTION = 'lfst_backups_dir';

	/** Option with the result of the last check from the outside. */
	private const CHECK = 'lfst_backups_exposure';

	/** Folder names that web servers usually publish. */
	private const PUBLIC_NAMES = array( 'public_html', 'htdocs', 'httpdocs', 'www', 'wwwroot', 'html', 'web', 'public', 'webroot', 'docroot' );

	/** Names of folders this module makes. */
	public const NAME = '/^lfst-(?:backups|restore)-[0-9a-f]{32}$/D';

	/**
	 * The folder that passed every check in this request. Checking again for each file would be slow.
	 *
	 * @var string
	 */
	private static string $found = '';

	/**
	 * The folder, created when there is none yet.
	 *
	 * @return string
	 * @throws Problem When no folder can be written to.
	 */
	public static function root(): string {
		$root = self::find();
		if ( '' !== $root ) {
			return $root;
		}
		$places = defined( 'LFST_BACKUPS_DIR' ) ? array( (string) LFST_BACKUPS_DIR ) : array_filter( array( self::outside(), Files::normal( WP_CONTENT_DIR ) ) );
		foreach ( $places as $place ) {
			$root = Files::normal( $place ) . '/lfst-backups-' . bin2hex( random_bytes( 16 ) );
			if ( @is_dir( $place ) && @mkdir( $root, 0700 ) && self::guard( $root ) && self::write_json( "{$root}/owner.json", array( 'site' => self::owner() ) ) ) {
				update_option( self::OPTION, $root, false );
				delete_option( self::CHECK );
				return $root;
			}
		}
		throw new Problem( __( 'There is no folder where backups can be stored. Give the web server write access to the wp-content folder, then try again.', 'liteforge-site-tools' ), 'lfst_backup_folder' );
	}

	/**
	 * The folder when it already exists and belongs to this site.
	 *
	 * A copy of a site, such as a staging site, holds the same setting. The owner check stops it from deleting the
	 * original site's backups.
	 *
	 * @return string Empty when there is none.
	 */
	public static function find(): string {
		$root = get_option( self::OPTION, '' );
		if ( '' !== $root && $root === self::$found ) {
			return $root;
		}
		if ( ! is_string( $root ) || ! preg_match( self::NAME, basename( $root ) ) || ! @is_dir( $root ) || is_link( $root ) || ! wp_is_writable( $root ) ) {
			return '';
		}
		$owner = self::read_json( "{$root}/owner.json" );
		if ( ! $owner || self::owner() !== ( $owner['site'] ?? '' ) ) {
			return '';
		}
		self::$found = $root;
		return $root;
	}

	/**
	 * Identifies this installation.
	 *
	 * @return string
	 */
	private static function owner(): string {
		global $wpdb;
		return hash( 'sha256', Files::normal( ABSPATH ) . '|' . DB_NAME . '|' . $wpdb->base_prefix );
	}

	/**
	 * A writable folder that no web address leads to, as far as this can be known.
	 *
	 * @return string Empty when there is none.
	 */
	private static function outside(): string {
		$place = dirname( Files::normal( ABSPATH ) );
		$depth = count( array_filter( explode( '/', (string) wp_parse_url( site_url(), PHP_URL_PATH ) ) ) );
		for ( $i = 0; $i < $depth; $i++ ) {
			$place = dirname( $place );
		}
		$document = isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) : '';
		$document = '' === $document ? '' : Files::normal( $document );
		for ( $i = 0; $i < 4; $i++ ) {
			$is_public = in_array( strtolower( basename( $place ) ), self::PUBLIC_NAMES, true ) || ( '' !== $document && Files::within( $place, $document ) );
			if ( ! $is_public ) {
				return dirname( $place ) !== $place && @is_dir( $place ) && @wp_is_writable( $place ) ? $place : '';
			}
			$place = dirname( $place );
		}
		return '';
	}

	/**
	 * Adds files that keep Apache and IIS from publishing a folder.
	 *
	 * @param string $directory Directory.
	 * @return bool
	 */
	public static function guard( string $directory ): bool {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $text ) {
			if ( ! file_exists( "{$directory}/{$name}" ) && strlen( $text ) !== @file_put_contents( "{$directory}/{$name}", $text ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Web address of the folder.
	 *
	 * @return string Empty when it is outside every folder that WordPress publishes.
	 */
	private static function url(): string {
		$root = self::find();
		foreach ( array(
			WP_CONTENT_DIR => content_url(),
			ABSPATH        => site_url(),
		) as $directory => $url ) {
			if ( '' !== $root && Files::within( $root, Files::normal( $directory ) ) ) {
				return $url . substr( $root, strlen( Files::normal( $directory ) ) );
			}
		}
		return '';
	}

	/**
	 * Whether strangers can download from the folder.
	 *
	 * @param bool $again Check now instead of using the last result.
	 * @return array{state: string, checked: int} State is "outside", "blocked", "open" or "unknown".
	 */
	public static function exposure( bool $again = false ): array {
		$url = self::url();
		if ( '' === $url ) {
			return array(
				'state'   => '' === self::find() ? 'unknown' : 'outside',
				'checked' => 0,
			);
		}
		$last = get_option( self::CHECK );
		if ( ! $again && is_array( $last ) && time() - ( $last['checked'] ?? 0 ) < WEEK_IN_SECONDS ) {
			return $last;
		}
		// Servers often treat file types differently, so the test file has the same type as a backup.
		$name = 'check-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		$text = 'lfst-' . wp_generate_password( 24, false );
		$file = self::find() . '/' . $name;
		file_put_contents( $file, $text );
		$reply = self::visit( "{$url}/{$name}" );
		wp_delete_file( $file );
		$result = array(
			'state'   => 0 === $reply['status'] ? 'unknown' : ( str_contains( $reply['body'], $text ) ? 'open' : 'blocked' ),
			'checked' => time(),
		);
		update_option( self::CHECK, $result, false );
		return $result;
	}

	/**
	 * Requests an address of this site the way a visitor would.
	 *
	 * @param string $url    Address on this site.
	 * @param string $cookie Cookie header, if any.
	 * @return array{status: int, body: string} Status 0 means that the site cannot reach itself.
	 */
	public static function visit( string $url, string $cookie = '' ): array {
		$headers = array_filter(
			array(
				'Cache-Control' => 'no-cache',
				'Cookie'        => $cookie,
			)
		);
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.PHP.DiscouragedPHPFunctions -- The site's own password prompt, repeated unchanged as Site Health does.
		}
		$response = wp_remote_get(
			add_query_arg( 'lfst_check', wp_rand(), $url ),
			array(
				'timeout'             => 10,
				'redirection'         => 2,
				'limit_response_size' => 64 * KB_IN_BYTES,
				'headers'             => $headers,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		return array(
			'status' => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response ),
		);
	}

	/**
	 * Server rules that close the folder.
	 *
	 * @return array{nginx: string, caddy: string}
	 */
	public static function rules(): array {
		$path = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		return array(
			'nginx' => "location ^~ {$path}/lfst-backups- {\n    deny all;\n}",
			'caddy' => "@backups path {$path}/lfst-backups-*\nrespond @backups 403",
		);
	}

	/**
	 * Free disk space.
	 *
	 * @param string $directory Directory on the disk to check.
	 * @return int|null Null when the host does not say.
	 */
	public static function free( string $directory ): ?int {
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $directory ) : false;
		return is_float( $free ) ? (int) min( $free, PHP_INT_MAX ) : null;
	}

	/**
	 * Refuses to start work that would fill the disk.
	 *
	 * @param string $directory Directory on the disk that will be used.
	 * @param int    $bytes     Bytes needed.
	 * @return void
	 * @throws Problem When there is too little space.
	 */
	public static function need( string $directory, int $bytes ): void {
		$free = self::free( $directory );
		// A little is left for the site itself.
		$bytes += 50 * MB_IN_BYTES;
		if ( null !== $free && $free < $bytes ) {
			/* translators: 1: size needed, 2: size available. */
			throw new Problem( sprintf( __( 'There is not enough disk space. This can need up to %1$s, and %2$s is free. Delete old backups or other files, or choose fewer parts, then try again.', 'liteforge-site-tools' ), size_format( $bytes ), size_format( $free ) ), 'lfst_backup_space' );
		}
	}

	/**
	 * Replaces a small JSON file in one move, so readers never see half of it.
	 *
	 * @param string               $file File.
	 * @param array<string, mixed> $data Data.
	 * @return bool
	 */
	public static function write_json( string $file, array $data ): bool {
		$json    = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		$partial = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( ! is_string( $json ) || strlen( $json ) !== @file_put_contents( $partial, $json ) ) {
			wp_delete_file( $partial );
			return false;
		}
		for ( $try = 0; $try < 20; $try++ ) {
			if ( @rename( $partial, $file ) ) {
				return true;
			}
			// Windows refuses while another request is reading the file.
			usleep( 20000 );
		}
		wp_delete_file( $partial );
		return false;
	}

	/**
	 * Reads a JSON file.
	 *
	 * @param string $file File.
	 * @return array<string, mixed>|null
	 */
	public static function read_json( string $file ): ?array {
		$json = is_file( $file ) ? @file_get_contents( $file ) : false;
		$data = false === $json ? null : json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}
}
