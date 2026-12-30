<?php
/**
 * The installed theme and its signed file list.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the theme that carries the site. With a child theme this is the parent, because the parent gets the updates.
 */
final class Theme {

	/** Files from earlier versions that the content of this site still uses, by theme. The security scan reads it too. */
	private const KEPT = 'lfst_theme_kept';

	/**
	 * Folder name.
	 *
	 * @return string
	 */
	public static function slug(): string {
		return get_template();
	}

	/**
	 * Full path without a trailing slash.
	 *
	 * @return string
	 */
	public static function folder(): string {
		return untrailingslashit( wp_normalize_path( get_template_directory() ) );
	}

	/**
	 * Installed version.
	 *
	 * @return string
	 */
	public static function version(): string {
		return (string) wp_get_theme( self::slug() )->get( 'Version' );
	}

	/**
	 * Whether the active theme can be updated from here. With the standalone plugin any theme can be active, and one
	 * from somewhere else must keep the updates it has.
	 *
	 * @return bool
	 */
	public static function is_ours(): bool {
		return LFST_IN_THEME || ( is_file( self::folder() . '/integrity.json' ) && '' !== self::update_uri() );
	}

	/**
	 * Address in the "Update URI" line of style.css.
	 *
	 * @return string
	 */
	public static function update_uri(): string {
		return (string) wp_get_theme( self::slug() )->get( 'UpdateURI' );
	}

	/**
	 * Public key of the maker. Only packages signed with it are installed.
	 *
	 * @return string Empty when the theme has no valid file list.
	 */
	public static function key(): string {
		return self::listing( self::folder() )['key'] ?? '';
	}

	/**
	 * Reads the file list of a theme folder and checks its signature.
	 *
	 * @param string $folder Theme folder.
	 * @return array{version: string, key: string, files: array<string, string>}|null Null when it is missing or not genuine.
	 */
	public static function listing( string $folder ): ?array {
		$file = $folder . '/integrity.json';
		$data = is_file( $file ) ? wp_json_file_decode( $file, array( 'associative' => true ) ) : null;
		if ( ! is_array( $data ) || ! is_array( $data['files'] ?? null ) || 'ed25519-sha256' !== ( $data['algorithm'] ?? '' ) || ! is_string( $data['version'] ?? null ) || ! is_string( $data['publicKey'] ?? null ) || ! is_string( $data['signature'] ?? null ) ) {
			return null;
		}
		$text = $data['version'] . "\n" . wp_json_encode( $data['files'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! Manifest::is_signed( $text, $data['signature'], $data['publicKey'] ) ) {
			return null;
		}
		return array(
			'version' => $data['version'],
			'key'     => $data['publicKey'],
			'files'   => array_map( 'strval', $data['files'] ),
		);
	}

	/**
	 * Files in a folder, as paths relative to the theme. Links are left out.
	 *
	 * @param string $root  Theme folder.
	 * @param string $below Folder inside it, or an empty string for everything.
	 * @return string[]
	 */
	public static function files( string $root, string $below = '' ): array {
		$start = '' === $below ? $root : "{$root}/{$below}";
		if ( ! is_dir( $start ) ) {
			return array();
		}
		$found = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $start, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() && ! $file->isLink() ) {
				$found[] = substr( wp_normalize_path( $file->getPathname() ), strlen( $root ) + 1 );
			}
		}
		sort( $found );
		return $found;
	}

	/**
	 * Packaged files that somebody has edited on the server. An update replaces them.
	 *
	 * @return string[]
	 */
	public static function changed(): array {
		$folder  = self::folder();
		$changed = array();
		foreach ( self::listing( $folder )['files'] ?? array() as $path => $hash ) {
			if ( is_file( "{$folder}/{$path}" ) && ! hash_equals( $hash, (string) hash_file( 'sha256', "{$folder}/{$path}" ) ) ) {
				$changed[] = (string) $path;
			}
		}
		return $changed;
	}

	/**
	 * Files that were carried over from an earlier version, with their hashes.
	 *
	 * @return array<string, string>
	 */
	public static function kept(): array {
		$all = get_option( self::KEPT );
		return is_array( $all ) && is_array( $all[ self::slug() ] ?? null ) ? $all[ self::slug() ] : array();
	}

	/**
	 * Remembers the files that were carried over.
	 *
	 * @param array<string, string> $files Hashes by path.
	 * @return void
	 */
	public static function keep( array $files ): void {
		$all                 = get_option( self::KEPT );
		$all                 = is_array( $all ) ? $all : array();
		$all[ self::slug() ] = $files;
		update_option( self::KEPT, array_filter( $all ), false );
	}
}
