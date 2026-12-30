<?php
/**
 * Protections that only the web server can enforce.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Writes rules to .htaccess on Apache and LiteSpeed, offers them for copying elsewhere, and checks what really happens.
 */
final class Server {

	public const FEATURES = array( 'block_htaccess', 'block_hotlink', 'no_upload_php' );

	private const MARKERS = array(
		'block_htaccess' => 'Liteforge file protection',
		'block_hotlink'  => 'Liteforge hotlink protection',
		'no_upload_php'  => 'Liteforge uploads protection',
	);

	/**
	 * Earlier contents of files whose new rules have not been confirmed yet. Null means there was no file.
	 *
	 * @var array<string, string|null>
	 */
	private static array $unsettled = array();

	private const RESULT  = 'lfst_security_server';
	private const IMAGES  = 'jpe?g|png|gif|webp|avif';
	private const PROGRAM = 'php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|shtml';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'catch_up' ) );
	}

	/**
	 * Which web server runs the site.
	 *
	 * @return string apache, nginx, iis, caddy or other. Apache includes LiteSpeed.
	 */
	public static function kind(): string {
		global $is_apache, $is_nginx, $is_caddy, $is_IIS; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$kind = 'other';
		if ( $is_apache ) {
			$kind = 'apache';
		} elseif ( $is_nginx ) {
			$kind = 'nginx';
		} elseif ( $is_caddy ) {
			$kind = 'caddy';
		} elseif ( $is_IIS ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$kind = 'iis';
		}
		/**
		 * Filters which web server is assumed. Use it when a proxy hides the real one.
		 *
		 * @param string $kind apache, nginx, iis, caddy or other.
		 */
		return (string) apply_filters( 'lfst_security_server_kind', $kind );
	}

	/**
	 * Folder of the site's address, with a trailing slash.
	 *
	 * @return string
	 */
	public static function home_path(): string {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return trailingslashit( wp_normalize_path( get_home_path() ) );
	}

	/**
	 * The .htaccess file that holds a feature's rules.
	 *
	 * @param string $feature Setting name.
	 * @return string
	 */
	private static function file( string $feature ): string {
		return ( 'no_upload_php' === $feature ? Files::uploads() . '/' : self::home_path() ) . '.htaccess';
	}

	/**
	 * Sites allowed to show this site's images, as patterns for the host name.
	 *
	 * @return string[]
	 */
	private static function allowed_hosts(): array {
		$own   = array_filter( array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) ) );
		$own   = array_map( static fn( $h ) => (string) preg_replace( '~^www\.~', '', $h ), $own );
		$hosts = array_merge( $own, Security::settings()['hotlink_allow'] );
		/**
		 * Filters the domains that may show this site's images. Subdomains are included. A name may end in ".*".
		 *
		 * @param string[] $hosts Domain names.
		 */
		$hosts = (array) apply_filters( 'lfst_security_hotlink_hosts', array_values( array_unique( $hosts ) ) );
		return array_values( array_filter( array_map( array( self::class, 'clean_host' ), $hosts ) ) );
	}

	/**
	 * Reduces what someone typed to a domain name.
	 *
	 * @param mixed $host Domain or address.
	 * @return string Empty when it is not a domain name.
	 */
	public static function clean_host( $host ): string {
		$host = strtolower( trim( is_string( $host ) ? $host : '' ) );
		$host = (string) preg_replace( '~^(?:https?:)?//|^www\.|^\*\.|[/:].*$~', '', $host );
		$host = (string) preg_replace( '~^www\.~', '', $host );
		return preg_match( '~^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.\*)?$~', $host ) ? $host : '';
	}

	/**
	 * Pattern that matches an allowed referring address.
	 *
	 * @return string
	 */
	private static function host_pattern(): string {
		$names = array_map(
			static fn( $h ) => str_ends_with( $h, '.*' ) ? preg_quote( substr( $h, 0, -2 ), null ) . '\.[a-z.]{2,7}' : preg_quote( $h, null ),
			self::allowed_hosts()
		);
		return '^https?://([^/]+\.)?(' . str_replace( '\-', '-', implode( '|', $names ) ) . ')(:[0-9]+)?(/|$)';
	}

	/**
	 * Rules for a feature.
	 *
	 * @param string $feature Setting name.
	 * @param string $kind    Web server.
	 * @return string
	 */
	public static function rules( string $feature, string $kind ): string {
		$uploads = '/' . trim( (string) wp_parse_url( wp_upload_dir( null, false )['baseurl'], PHP_URL_PATH ), '/' );
		$program = self::PROGRAM;
		$images  = self::IMAGES;
		$hosts   = self::host_pattern();
		$deny    = "\t<IfModule mod_authz_core.c>\n\t\tRequire all denied\n\t</IfModule>\n\t<IfModule !mod_authz_core.c>\n\t\tOrder allow,deny\n\t\tDeny from all\n\t</IfModule>";
		$rules   = array(
			'block_htaccess' => array(
				'apache' => "<FilesMatch \"^\\.([Hh][Tt]|[Uu][Ss][Ee][Rr]\\.[Ii][Nn][Ii])\">\n{$deny}\n</FilesMatch>",
				'nginx'  => "location ~ /\\.(ht|user\\.ini) {\n\tdeny all;\n}",
				'caddy'  => "@lfst_private path_regexp (?i)/\\.(ht|user\\.ini)\nrespond @lfst_private 403",
				'iis'    => "<!-- web.config, inside <system.webServer> -->\n<security>\n\t<requestFiltering>\n\t\t<fileExtensions>\n\t\t\t<add fileExtension=\".htaccess\" allowed=\"false\" />\n\t\t</fileExtensions>\n\t</requestFiltering>\n</security>",
			),
			'block_hotlink'  => array(
				'apache' => "<IfModule mod_rewrite.c>\n\tRewriteEngine On\n\tRewriteCond %{HTTP_REFERER} ^https?:// [NC]\n\tRewriteCond %{HTTP_REFERER} !{$hosts} [NC]\n\tRewriteRule \\.({$images})\$ - [F,NC,L]\n</IfModule>",
				'nginx'  => "location ~* \\.({$images})\$ {\n\tset \$lfst_block 0;\n\tif (\$http_referer ~* \"^https?://\") { set \$lfst_block 1; }\n\tif (\$http_referer ~* \"{$hosts}\") { set \$lfst_block 0; }\n\tif (\$lfst_block) { return 403; }\n}",
				'caddy'  => "@lfst_hotlink {\n\tpath_regexp (?i)\\.({$images})\$\n\theader_regexp Referer (?i)^https?://\n\tnot header_regexp Referer `(?i){$hosts}`\n}\nrespond @lfst_hotlink 403",
				'iis'    => "<!-- web.config, inside <system.webServer>. Needs the URL Rewrite extension. -->\n<rewrite>\n\t<rules>\n\t\t<rule name=\"Hotlink protection\" stopProcessing=\"true\">\n\t\t\t<match url=\"\\.({$images})\$\" />\n\t\t\t<conditions>\n\t\t\t\t<add input=\"{HTTP_REFERER}\" pattern=\"^https?://\" />\n\t\t\t\t<add input=\"{HTTP_REFERER}\" pattern=\"{$hosts}\" negate=\"true\" />\n\t\t\t</conditions>\n\t\t\t<action type=\"CustomResponse\" statusCode=\"403\" statusReason=\"Forbidden\" />\n\t\t</rule>\n\t</rules>\n</rewrite>",
			),
			'no_upload_php'  => array(
				'apache' => "<FilesMatch \"(?i)\\.({$program})(\\.|\$)\">\n{$deny}\n</FilesMatch>",
				'nginx'  => "location ~* ^{$uploads}/.*\\.({$program})(\\.|/|\$) {\n\tdeny all;\n}",
				'caddy'  => "@lfst_uploads path_regexp (?i)^{$uploads}/.*\\.({$program})(\\.|/|\$)\nrespond @lfst_uploads 403",
				'iis'    => "<!-- Save as web.config in {$uploads} -->\n<configuration>\n\t<system.webServer>\n\t\t<handlers accessPolicy=\"Read\" />\n\t</system.webServer>\n</configuration>",
			),
		);
		return $rules[ $feature ][ $kind ] ?? $rules[ $feature ]['nginx'];
	}

	/**
	 * Fingerprint of what should be in place.
	 *
	 * @return string
	 */
	private static function wanted(): string {
		$parts = array( self::kind() );
		foreach ( self::FEATURES as $feature ) {
			$parts[] = Security::settings()[ $feature ] ? self::rules( $feature, 'apache' ) : '';
		}
		return md5( implode( '|', $parts ) );
	}

	/**
	 * Stored results.
	 *
	 * @return array{hash: string, states: array<string, string>, checked: int}
	 */
	public static function results(): array {
		$stored = get_option( self::RESULT );
		return array_merge(
			array(
				'hash'    => '',
				'states'  => array(),
				'checked' => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Puts rules back after the feature was off for a while, for example after switching themes.
	 *
	 * @return void
	 */
	public static function catch_up(): void {
		if ( wp_doing_ajax() || ! Security::allowed() ) {
			return;
		}
		self::update();
	}

	/**
	 * Applies the settings when something that concerns the server has changed.
	 *
	 * @return void
	 */
	public static function update(): void {
		$hash = self::results()['hash'];
		$on   = array_filter( array_intersect_key( Security::settings(), array_flip( self::FEATURES ) ) );
		if ( ( $on || '' !== $hash ) && self::wanted() !== $hash ) {
			self::sync();
		}
	}

	/**
	 * Brings the server's rules in line with the settings and checks the result.
	 *
	 * @return void
	 */
	public static function sync(): void {
		$settings = Security::settings();
		$states   = array();
		foreach ( self::FEATURES as $feature ) {
			$problem = '';
			if ( ! $settings[ $feature ] ) {
				self::remove( $feature );
				continue;
			}
			if ( 'apache' === self::kind() ) {
				$problem = self::write( $feature );
			}
			$states[ $feature ] = '' !== $problem ? $problem : self::check( $feature );
		}
		update_option(
			self::RESULT,
			array(
				'hash'    => self::wanted(),
				'states'  => $states,
				'checked' => time(),
			),
			false
		);
	}

	/**
	 * Removes every rule this feature has written.
	 *
	 * @return void
	 */
	public static function clear(): void {
		array_map( array( self::class, 'remove' ), self::FEATURES );
		delete_option( self::RESULT );
	}

	/**
	 * Whether this server's rules may be changed from here.
	 *
	 * @return bool
	 */
	public static function may_write(): bool {
		return wp_is_file_mod_allowed( 'lfst_security_rules' );
	}

	/**
	 * Adds a feature's rules and takes them out again if the site stops answering properly.
	 *
	 * @param string $feature Setting name.
	 * @return string Empty when the rules are in place, otherwise the reason: not_allowed, not_writable, not_checked or restored.
	 */
	private static function write( string $feature ): string {
		if ( ! self::may_write() ) {
			return 'not_allowed';
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$file  = self::file( $feature );
		$rules = explode( "\n", self::rules( $feature, 'apache' ) );
		if ( extract_from_markers( $file, self::MARKERS[ $feature ] ) === $rules ) {
			return '';
		}
		if ( is_link( $file ) || ! wp_is_writable( file_exists( $file ) ? $file : dirname( $file ) ) ) {
			return 'not_writable';
		}
		$pages  = array( home_url( '/' ), includes_url( 'images/blank.gif' ), wp_upload_dir( null, false )['baseurl'] . '/' );
		$before = array();
		foreach ( $pages as $page ) {
			$before[ $page ] = Loopback::get( $page );
			if ( ! Loopback::works( $before[ $page ] ) ) {
				return 'not_checked';
			}
		}
		$earlier = file_exists( $file ) ? (string) file_get_contents( $file ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::$unsettled[ $file ] = $earlier;
		// Also runs when PHP is stopped in the middle, so a bad rule never stays behind.
		register_shutdown_function(
			static function () use ( $file ) {
				if ( array_key_exists( $file, self::$unsettled ) ) {
					self::put( $file, self::$unsettled[ $file ] );
				}
			}
		);
		if ( ! insert_with_markers( $file, self::MARKERS[ $feature ], $rules ) ) {
			self::put( $file, $earlier );
			unset( self::$unsettled[ $file ] );
			return 'not_writable';
		}
		foreach ( $pages as $page ) {
			$after = Loopback::get( $page );
			if ( ! Loopback::works( $after ) || ( $before[ $page ]['status'] < 400 && $after['status'] >= 400 ) ) {
				self::put( $file, $earlier );
				unset( self::$unsettled[ $file ] );
				return 'restored';
			}
		}
		unset( self::$unsettled[ $file ] );
		return '';
	}

	/**
	 * Takes a feature's rules out and leaves the rest of the file as it is.
	 *
	 * @param string $feature Setting name.
	 * @return void
	 */
	private static function remove( string $feature ): void {
		$file = self::file( $feature );
		if ( ! is_file( $file ) || is_link( $file ) ) {
			return;
		}
		$text   = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$marker = preg_quote( self::MARKERS[ $feature ], '~' );
		$rest   = preg_replace( '~\n?# BEGIN ' . $marker . '\r?\n.*?# END ' . $marker . '(?=\r?\n|$)~s', '', $text );
		if ( ! is_string( $rest ) || $text === $rest ) {
			return;
		}
		$empty = '' === trim( $rest );
		self::put( $file, $empty ? null : $rest );
	}

	/**
	 * Replaces a file, or deletes it when there was none.
	 *
	 * @param string      $file File.
	 * @param string|null $text Contents.
	 * @return void
	 */
	private static function put( string $file, ?string $text ): void {
		if ( null === $text ) {
			wp_delete_file( $file );
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$mode = fileperms( $file );
		( new \WP_Filesystem_Direct( null ) )->put_contents( $file, $text, $mode ? $mode & 0777 : 0644 );
	}

	/**
	 * Asks the server for something the feature should refuse.
	 *
	 * @param string $feature Setting name.
	 * @return string active, inactive, nothing or unknown.
	 */
	private static function check( string $feature ): string {
		if ( 'block_htaccess' === $feature ) {
			$status = Loopback::get( home_url( '/.htaccess' ) )['status'];
			if ( 404 === $status && ! file_exists( self::home_path() . '.htaccess' ) ) {
				return 'nothing';
			}
			$refused = in_array( $status, array( 401, 403, 404 ), true );
		} elseif ( 'block_hotlink' === $feature ) {
			$image   = includes_url( 'images/blank.gif' );
			$status  = Loopback::get( $image, array( 'Referer' => 'https://lfst-hotlink-check.invalid/' ) )['status'];
			$refused = 403 === $status && 200 === Loopback::get( $image, array( 'Referer' => home_url( '/' ) ) )['status'];
		} else {
			// The file does not exist. A server that refuses by name answers 403 before it looks for the file.
			$status  = Loopback::get( wp_upload_dir( null, false )['baseurl'] . '/lfst-check-' . wp_rand() . '.php' )['status'];
			$refused = 403 === $status;
		}
		if ( 0 === $status || $status >= 500 ) {
			return 'unknown';
		}
		return $refused ? 'active' : 'inactive';
	}
}
