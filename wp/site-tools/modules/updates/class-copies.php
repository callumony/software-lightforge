<?php
/**
 * Copies of earlier theme versions.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

use Liteforge\SiteTools\Backups;
use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Writes its own private folder directly; failures are handled from return values.

/**
 * Keeps the last two versions as ZIP files in a private folder.
 */
final class Copies {

	private const LIST   = 'lfst_updates_copies';
	private const FOLDER = 'lfst_updates_folder';
	private const KEEP   = 2;

	/** File types that are already compressed. Compressing them again only takes time. */
	private const PACKED = '/\.(?:webp|avif|png|jpe?g|gif|woff2?|mp4|webm|mp3|zip|gz)$/iD';

	/**
	 * Copies whose files exist, newest first.
	 *
	 * @return array<int, array{version: string, file: string, sha256: string, time: int, bytes: int, changed: string[], kept: array<string, string>}>
	 */
	public static function all(): array {
		$saved = get_option( self::LIST );
		// A staging site made from this one has the same settings, but must not touch the files of this site.
		if ( ! is_array( $saved ) || self::owner() !== ( $saved['owner'] ?? '' ) || ! is_array( $saved['copies'] ?? null ) ) {
			return array();
		}
		return array_values( array_filter( $saved['copies'], static fn( $copy ): bool => is_array( $copy ) && @is_file( (string) ( $copy['file'] ?? '' ) ) ) );
	}

	/**
	 * Copies the owner can go back to.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function choices(): array {
		$installed = Theme::version();
		return array_values( array_filter( self::all(), static fn( array $copy ): bool => $copy['version'] !== $installed ) );
	}

	/**
	 * Finds the copy of a version.
	 *
	 * @param string $version Version.
	 * @return array<string, mixed>|null
	 */
	public static function find( string $version ): ?array {
		foreach ( self::all() as $copy ) {
			if ( $copy['version'] === $version ) {
				return $copy;
			}
		}
		return null;
	}

	/**
	 * Whether a copy is still the file that was saved.
	 *
	 * @param array<string, mixed> $copy Copy.
	 * @return bool
	 */
	public static function is_intact( array $copy ): bool {
		return hash_equals( (string) $copy['sha256'], (string) @hash_file( 'sha256', (string) $copy['file'] ) );
	}

	/**
	 * Copies the installed theme.
	 *
	 * @return array<string, mixed>|\WP_Error The copy.
	 */
	public static function make() {
		$folder = self::folder();
		$failed = new \WP_Error( 'lfst_update_copy', __( 'The current version could not be saved first, so nothing was changed. Check that the server has free disk space and may write to the wp-content folder.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
		if ( '' === $folder ) {
			return $failed;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- As WordPress does while it installs a theme.
		}
		$version = Theme::version();
		$file    = $folder . '/' . Theme::slug() . '-' . preg_replace( '/[^0-9A-Za-z.]/', '', $version ) . '-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		$changed = Theme::changed();
		if ( ! self::pack( $file ) ) {
			wp_delete_file( $file );
			return $failed;
		}
		$copy   = array(
			'version' => $version,
			'file'    => $file,
			'sha256'  => (string) hash_file( 'sha256', $file ),
			'time'    => time(),
			'bytes'   => (int) filesize( $file ),
			'changed' => array_slice( $changed, 0, 200 ),
			'kept'    => Theme::kept(),
		);
		$copies = self::all();
		foreach ( $copies as $number => $old ) {
			if ( $old['version'] === $version ) {
				wp_delete_file( $old['file'] );
				unset( $copies[ $number ] );
			}
		}
		array_unshift( $copies, $copy );
		self::save( $copies );
		return $copy;
	}

	/**
	 * Deletes copies that are not needed any more.
	 *
	 * @param string $installed Version that is installed now.
	 * @return void
	 */
	public static function prune( string $installed ): void {
		$keep = array();
		foreach ( self::all() as $copy ) {
			if ( $copy['version'] !== $installed && count( $keep ) < self::KEEP ) {
				$keep[] = $copy;
			} else {
				wp_delete_file( $copy['file'] );
			}
		}
		self::save( $keep );
	}

	/**
	 * Puts a copy in place of the theme folder without the installer of WordPress. The last resort after a failed update.
	 *
	 * @param array<string, mixed> $copy Copy.
	 * @return bool
	 */
	public static function put_back( array $copy ): bool {
		global $wp_filesystem;
		if ( ! $wp_filesystem || ! self::is_intact( $copy ) ) {
			return false;
		}
		$root = trailingslashit( (string) $wp_filesystem->find_folder( get_theme_root( Theme::slug() ) ) );
		$wp_filesystem->delete( $root . Theme::slug(), true );
		return true === unzip_file( $copy['file'], $root );
	}

	/**
	 * Saves the list.
	 *
	 * @param array<int, array<string, mixed>> $copies Copies.
	 * @return void
	 */
	private static function save( array $copies ): void {
		update_option(
			self::LIST,
			array(
				'owner'  => self::owner(),
				'copies' => array_values( $copies ),
			),
			false
		);
	}

	/**
	 * Identifies this installation.
	 *
	 * @return string
	 */
	private static function owner(): string {
		return hash( 'sha256', wp_normalize_path( ABSPATH ) . '|' . home_url() );
	}

	/**
	 * Private folder, created when there is none yet.
	 *
	 * @return string Empty when it cannot be created.
	 */
	private static function folder(): string {
		if ( Plugin::is_enabled( 'backups' ) && class_exists( 'Liteforge\SiteTools\Backups\Storage' ) ) {
			try {
				$folder = Backups\Storage::root() . '/theme-versions';
				if ( @is_dir( $folder ) || @mkdir( $folder, 0700 ) ) {
					return $folder;
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // The folder below is used instead.
			}
		}
		$name = get_option( self::FOLDER );
		if ( ! is_string( $name ) || ! preg_match( '/^lfst-theme-versions-[0-9a-f]{32}$/D', $name ) ) {
			$name = 'lfst-theme-versions-' . bin2hex( random_bytes( 16 ) );
			update_option( self::FOLDER, $name, false );
		}
		$folder = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
		if ( ! @is_dir( $folder ) && ! @mkdir( $folder, 0700 ) ) {
			return '';
		}
		// The random name keeps strangers out on servers that ignore these files.
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
		);
		foreach ( $guards as $guard => $text ) {
			if ( ! file_exists( "{$folder}/{$guard}" ) && strlen( $text ) !== @file_put_contents( "{$folder}/{$guard}", $text ) ) {
				return '';
			}
		}
		return $folder;
	}

	/**
	 * Packs the theme folder.
	 *
	 * @param string $file ZIP file to write.
	 * @return bool
	 */
	private static function pack( string $file ): bool {
		$root  = Theme::folder();
		$files = Theme::files( $root );
		if ( ! $files ) {
			return false;
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
			$zip     = new \PclZip( $file );
			$options = array( array_map( static fn( string $path ): string => "{$root}/{$path}", $files ), constant( 'PCLZIP_OPT_REMOVE_PATH' ), dirname( $root ) );
			return is_array( call_user_func_array( array( $zip, 'create' ), $options ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			return false;
		}
		foreach ( $files as $path ) {
			$name = Theme::slug() . '/' . $path;
			if ( ! $zip->addFile( "{$root}/{$path}", $name ) ) {
				$zip->close();
				return false;
			}
			if ( preg_match( self::PACKED, $path ) ) {
				$zip->setCompressionName( $name, \ZipArchive::CM_STORE );
			}
		}
		return @$zip->close();
	}
}
