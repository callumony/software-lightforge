<?php
/**
 * Where the files of the library are kept.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Finds a folder outside the public part of the server when it can, and checks from the outside when it cannot.
 *
 * Every file has a random name without an extension, so no server sees it as a program, whatever it holds.
 */
final class Storage {

	/** Option with the chosen folder. */
	private const OPTION = 'lfst_library_dir';

	/** Option with the result of the last check from the outside. */
	private const CHECK = 'lfst_library_exposure';

	/** Folder names that web servers usually publish. */
	private const PUBLIC_NAMES = array( 'public_html', 'htdocs', 'httpdocs', 'www', 'wwwroot', 'html', 'web', 'public', 'webroot', 'docroot' );

	/** Space left free for the site itself. */
	private const RESERVE = 50 * MB_IN_BYTES;

	/**
	 * The folder that passed every check in this request.
	 *
	 * @var string
	 */
	private static string $found = '';

	/**
	 * The folder, created on first use.
	 *
	 * @return string
	 * @throws Problem When it cannot be used.
	 */
	public static function root(): string {
		if ( '' !== self::$found ) {
			return self::$found;
		}
		$state = self::state();
		if ( 'new' === $state['state'] ) {
			return self::create();
		}
		if ( 'ready' !== $state['state'] ) {
			throw new Problem( self::explain( $state['state'] ), 'lfst_library_folder_' . $state['state'], 500 );
		}
		self::$found = $state['folder'];
		return self::$found;
	}

	/**
	 * Looks for the folder without changing anything.
	 *
	 * @return array{state: string, folder: string} State is "new", "ready", "missing", "foreign" or "locked".
	 */
	public static function state(): array {
		$folder = get_option( self::OPTION, '' );
		if ( ! is_string( $folder ) || ! preg_match( '/^lfst-library-[0-9a-f]{32}$/D', basename( $folder ) ) ) {
			return array(
				'state'  => 'new',
				'folder' => '',
			);
		}
		if ( ! @is_dir( $folder ) ) {
			// The site has moved, and the folder may have moved with it.
			foreach ( self::places() as $place ) {
				if ( @is_dir( $place . '/' . basename( $folder ) ) ) {
					$folder = $place . '/' . basename( $folder );
					break;
				}
			}
		}
		if ( ! @is_dir( $folder ) || is_link( $folder ) ) {
			$state = 'missing';
		} elseif ( self::owner() !== (string) @file_get_contents( "{$folder}/owner.txt" ) ) {
			$state = 'foreign';
		} else {
			$state = wp_is_writable( $folder ) ? 'ready' : 'locked';
		}
		return compact( 'state', 'folder' );
	}

	/**
	 * What a state means and what to do.
	 *
	 * @param string $state State from state().
	 * @return string
	 */
	public static function explain( string $state ): string {
		return match ( $state ) {
			'missing' => __( 'The folder with the files of this library is gone. Ask your host to put it back from a server backup, or continue with a new, empty folder.', 'liteforge-site-tools' ),
			'foreign' => __( 'The folder with the files of this library was made by another installation of WordPress. Use it only if this site was moved here. If this is a copy of a site that is still in use, both would change and delete the same files.', 'liteforge-site-tools' ),
			'locked'  => __( 'The web server may not write to the folder of this library. Ask your host to give it write access.', 'liteforge-site-tools' ),
			default   => '',
		};
	}

	/**
	 * Settles a missing folder, or one from another installation.
	 *
	 * @param string $choice Either "adopt" to use the folder that was found, or "new" to start with an empty one.
	 * @return void
	 * @throws Problem When the choice does not fit the situation.
	 */
	public static function settle( string $choice ): void {
		$state = self::state();
		if ( 'new' === $choice && in_array( $state['state'], array( 'missing', 'foreign' ), true ) ) {
			self::create();
			return;
		}
		if ( 'adopt' !== $choice || 'foreign' !== $state['state'] || ! self::write( $state['folder'] . '/owner.txt', self::owner() ) ) {
			throw new Problem( __( 'The folder could not be changed. Reload this screen to see its current state.', 'liteforge-site-tools' ), 'lfst_library_folder' );
		}
		update_option( self::OPTION, $state['folder'], false );
		delete_option( self::CHECK );
	}

	/**
	 * Creates the folder in the best place that works.
	 *
	 * @return string
	 * @throws Problem When no place can be written to.
	 */
	private static function create(): string {
		foreach ( self::places() as $place ) {
			$folder = $place . '/lfst-library-' . bin2hex( random_bytes( 16 ) );
			if ( ( @is_dir( $place ) || wp_mkdir_p( $place ) ) && @mkdir( $folder, 0700 ) && self::guard( $folder ) && self::write( "{$folder}/owner.txt", self::owner() ) ) {
				update_option( self::OPTION, $folder, false );
				delete_option( self::CHECK );
				self::$found = $folder;
				return $folder;
			}
		}
		throw new Problem( __( 'There is no folder where the library can be stored. Give the web server write access to the uploads folder, then try again.', 'liteforge-site-tools' ), 'lfst_library_folder', 500 );
	}

	/**
	 * Places to try, best first.
	 *
	 * @return string[]
	 */
	private static function places(): array {
		if ( defined( 'LFST_LIBRARY_DIR' ) ) {
			return array( self::normal( (string) constant( 'LFST_LIBRARY_DIR' ) ) );
		}
		return array_values( array_filter( array( self::outside(), self::normal( (string) wp_upload_dir( null, false )['basedir'] ) ) ) );
	}

	/**
	 * A writable folder that no web address leads to, as far as this can be known.
	 *
	 * @return string Empty when there is none.
	 */
	private static function outside(): string {
		$place = dirname( self::normal( ABSPATH ) );
		$depth = count( array_filter( explode( '/', (string) wp_parse_url( site_url(), PHP_URL_PATH ) ) ) );
		for ( $i = 0; $i < $depth; $i++ ) {
			$place = dirname( $place );
		}
		$document = isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) @realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) : '';
		$document = '' === $document ? '' : self::normal( $document );
		for ( $i = 0; $i < 4; $i++ ) {
			$is_public = in_array( strtolower( basename( $place ) ), self::PUBLIC_NAMES, true ) || ( '' !== $document && self::within( $place, $document ) );
			if ( ! $is_public ) {
				return dirname( $place ) !== $place && @is_dir( $place ) && @wp_is_writable( $place ) ? $place : '';
			}
			$place = dirname( $place );
		}
		return '';
	}

	/**
	 * Adds files that keep Apache and IIS from publishing the folder.
	 *
	 * @param string $folder Folder.
	 * @return bool
	 */
	private static function guard( string $folder ): bool {
		return self::write( "{$folder}/index.php", "<?php\n// Silence is golden.\n" )
			&& self::write( "{$folder}/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" )
			&& self::write( "{$folder}/web.config", "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n" );
	}

	/**
	 * Identifies this site.
	 *
	 * @return string
	 */
	private static function owner(): string {
		return hash( 'sha256', self::normal( ABSPATH ) . '|' . constant( 'DB_NAME' ) . '|' . $GLOBALS['wpdb']->prefix );
	}

	/**
	 * Path with forward slashes and without a trailing slash.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function normal( string $path ): string {
		return untrailingslashit( wp_normalize_path( $path ) );
	}

	/**
	 * Whether a path is a folder or lies inside it.
	 *
	 * @param string $path   Path.
	 * @param string $folder Folder.
	 * @return bool
	 */
	private static function within( string $path, string $folder ): bool {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$path   = strtolower( $path );
			$folder = strtolower( $folder );
		}
		return $path === $folder || str_starts_with( $path, $folder . '/' );
	}

	/**
	 * Web address of the folder.
	 *
	 * @return string Empty when it is outside every folder that WordPress publishes.
	 */
	private static function url(): string {
		$folder  = self::state()['folder'];
		$uploads = wp_upload_dir( null, false );
		foreach ( array(
			$uploads['basedir'] => $uploads['baseurl'],
			WP_CONTENT_DIR      => content_url(),
			ABSPATH             => site_url(),
		) as $directory => $url ) {
			$directory = self::normal( $directory );
			if ( '' !== $folder && self::within( $folder, $directory ) ) {
				return $url . substr( $folder, strlen( $directory ) );
			}
		}
		return '';
	}

	/**
	 * Last known answer to whether strangers can download from the folder.
	 *
	 * @return array{state: string, stale: bool} State is "outside", "blocked", "open" or "unknown". Stale means that
	 *                                           check() should run again.
	 */
	public static function exposure(): array {
		if ( '' === self::url() ) {
			return array(
				'state' => '' === self::state()['folder'] ? 'unknown' : 'outside',
				'stale' => false,
			);
		}
		$last = get_option( self::CHECK );
		return array(
			'state' => is_array( $last ) ? (string) $last['state'] : 'unknown',
			'stale' => ! is_array( $last ) || time() - (int) $last['checked'] > WEEK_IN_SECONDS,
		);
	}

	/**
	 * Tries to open a file in the folder the way a stranger would.
	 *
	 * @return void
	 */
	public static function check(): void {
		$root = self::root();
		$url  = self::url();
		if ( '' === $url ) {
			return;
		}
		// The test file looks exactly like a stored one.
		$name = 'files/' . bin2hex( random_bytes( 16 ) );
		$text = 'lfst-' . wp_generate_password( 24, false );
		self::make( "{$root}/files" );
		if ( ! self::write( "{$root}/{$name}", $text ) ) {
			return;
		}
		$response = wp_remote_get(
			"{$url}/{$name}?lfst_check=" . wp_rand(),
			array(
				'timeout'             => 10,
				'redirection'         => 2,
				'limit_response_size' => 64 * KB_IN_BYTES,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		wp_delete_file( "{$root}/{$name}" );
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $status && str_contains( (string) wp_remote_retrieve_body( $response ), $text ) ) {
			$state = 'open';
		} else {
			// A password prompt or a server error says nothing about the folder itself.
			$state = in_array( $status, array( 403, 404, 410 ), true ) ? 'blocked' : 'unknown';
		}
		update_option(
			self::CHECK,
			array(
				'state'   => $state,
				'checked' => time(),
			),
			false
		);
	}

	/**
	 * Server rules that close the folder.
	 *
	 * @return array{nginx: string, caddy: string}
	 */
	public static function rules(): array {
		$path = dirname( (string) wp_parse_url( self::url(), PHP_URL_PATH ) );
		return array(
			'nginx' => "location ^~ {$path}/lfst-library- {\n    deny all;\n}",
			'caddy' => "@library path {$path}/lfst-library-*\nrespond @library 403",
		);
	}

	/**
	 * Free disk space.
	 *
	 * @return int|null Null when the host does not say.
	 */
	public static function free(): ?int {
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( self::root() ) : false;
		return false === $free ? null : (int) min( $free, PHP_INT_MAX );
	}

	/**
	 * Refuses work that would fill the disk or go over the owner's limit.
	 *
	 * @param int $bytes  Bytes that will be added for good.
	 * @param int $during Bytes needed on top of that while working.
	 * @return void
	 * @throws Problem When there is too little space.
	 */
	public static function need( int $bytes, int $during = 0 ): void {
		$free = self::free();
		if ( null !== $free && $free - self::RESERVE < $bytes + $during ) {
			/* translators: 1: size needed, 2: size available. */
			throw new Problem( sprintf( __( 'The disk of this server is too full. This needs %1$s, and %2$s can be used. Delete files you no longer need, or ask your host for more space.', 'liteforge-site-tools' ), size_format( $bytes + $during ), size_format( max( 0, $free - self::RESERVE ) ) ), 'lfst_library_disk', 507 );
		}
		$limit = Library::settings()['maxTotalMb'] * MB_IN_BYTES;
		$used  = Files::used()['bytes'];
		if ( $limit && $used + $bytes > $limit ) {
			/* translators: 1: size needed, 2: size that is left, 3: limit. */
			throw new Problem( sprintf( __( 'The library is full. This needs %1$s, and %2$s of %3$s is left. Files in the trash count until they are deleted for good. Raise the limit in the settings of this feature, or delete files.', 'liteforge-site-tools' ), size_format( $bytes ), size_format( max( 0, $limit - $used ) ), size_format( $limit ) ), 'lfst_library_full', 507 );
		}
	}

	/**
	 * Path of a stored file.
	 *
	 * @param string $stored Random name.
	 * @return string
	 * @throws Problem When the name is not one of ours.
	 */
	public static function path( string $stored ): string {
		if ( ! preg_match( '/^[0-9a-f]{32}$/D', $stored ) ) {
			throw new Problem( __( 'This file does not exist.', 'liteforge-site-tools' ), 'lfst_library_not_found', 404 );
		}
		return self::root() . '/files/' . substr( $stored, 0, 2 ) . '/' . $stored;
	}

	/**
	 * Moves a finished file into the library under a random name.
	 *
	 * @param string $source File.
	 * @return string Random name.
	 * @throws Problem When it cannot be moved.
	 */
	public static function store( string $source ): string {
		$stored = bin2hex( random_bytes( 16 ) );
		$path   = self::path( $stored );
		self::make( dirname( $path ) );
		if ( ! @rename( $source, $path ) ) {
			self::fail();
		}
		return $stored;
	}

	/**
	 * Deletes a stored file.
	 *
	 * @param string $stored Random name.
	 * @return bool Whether it is gone.
	 */
	public static function forget( string $stored ): bool {
		$path = self::path( $stored );
		clearstatcache( true, $path );
		return ! file_exists( $path ) || @unlink( $path );
	}

	/**
	 * Creates a folder.
	 *
	 * @param string $folder Folder.
	 * @return void
	 * @throws Problem When it cannot be created.
	 */
	private static function make( string $folder ): void {
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			self::fail();
		}
	}

	/**
	 * Writes a small file.
	 *
	 * @param string $file File.
	 * @param string $text Contents.
	 * @return bool
	 */
	public static function write( string $file, string $text ): bool {
		return strlen( $text ) === @file_put_contents( $file, $text );
	}

	/**
	 * Stops because a file could not be written.
	 *
	 * @return never
	 * @throws Problem Always.
	 */
	public static function fail(): never {
		throw new Problem( __( 'A file could not be stored. The disk or your hosting plan may be full, or the web server may not write to the folder of the library.', 'liteforge-site-tools' ), 'lfst_library_write', 507 );
	}

	/**
	 * Starts a piece of work that takes several requests.
	 *
	 * @param array<string, mixed> $plan What to do.
	 * @return string Token.
	 * @throws Problem When it cannot be stored.
	 */
	public static function begin( array $plan ): string {
		self::sweep();
		$token  = bin2hex( random_bytes( 16 ) );
		$folder = self::root() . "/work/{$token}";
		self::make( $folder );
		if ( ! self::write( "{$folder}/plan.json", (string) wp_json_encode( array( 'user' => get_current_user_id() ) + $plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ) {
			self::fail();
		}
		return $token;
	}

	/**
	 * Reads the plan of a piece of work that the current user started.
	 *
	 * @param string $token Token.
	 * @param string $kind  Expected kind.
	 * @return array{0: string, 1: array<string, mixed>} Folder and plan.
	 * @throws Problem When there is none.
	 */
	public static function resume( string $token, string $kind ): array {
		$folder = self::root() . "/work/{$token}";
		$plan   = preg_match( '/^[0-9a-f]{32}$/D', $token ) ? json_decode( (string) @file_get_contents( "{$folder}/plan.json" ), true ) : null;
		if ( ! is_array( $plan ) || ( $plan['kind'] ?? '' ) !== $kind || get_current_user_id() !== $plan['user'] ) {
			throw new Problem( __( 'This was cancelled or has waited for too long. Start it again.', 'liteforge-site-tools' ), 'lfst_library_expired', 404 );
		}
		return array( $folder, $plan );
	}

	/**
	 * Ends a piece of work and deletes its temporary files.
	 *
	 * @param string $token Token.
	 * @return void
	 */
	public static function finish( string $token ): void {
		if ( preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
			self::clear( self::root() . "/work/{$token}" );
		}
	}

	/**
	 * Deletes a work folder. Such folders hold files only.
	 *
	 * @param string $folder Folder.
	 * @return void
	 */
	private static function clear( string $folder ): void {
		foreach ( (array) @scandir( $folder ) as $name ) {
			if ( is_string( $name ) && '.' !== $name && '..' !== $name ) {
				@unlink( "{$folder}/{$name}" );
			}
		}
		@rmdir( $folder );
	}

	/**
	 * Deletes what cancelled and broken uploads left behind.
	 *
	 * @return void
	 */
	private static function sweep(): void {
		$work = self::root() . '/work';
		foreach ( (array) @scandir( $work ) as $name ) {
			$folder = "{$work}/{$name}";
			if ( is_string( $name ) && preg_match( '/^[0-9a-f]{32}$/D', $name ) && (int) @filemtime( $folder ) < time() - DAY_IN_SECONDS ) {
				self::clear( $folder );
			}
		}
	}
}
