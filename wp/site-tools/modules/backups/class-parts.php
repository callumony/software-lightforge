<?php
/**
 * The parts of a site and the files in them.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Needs direct file access; failures are handled from return values.

/**
 * Knows where each part lives and which files are not worth keeping.
 */
final class Parts {

	/** Every part. */
	public const ALL = array( 'database', 'uploads', 'themes', 'plugins', 'other', 'library', 'config' );

	/** Parts whose folders are replaced as a whole. Mixing two versions of a plugin or theme would break it. */
	public const WHOLE = array( 'plugins', 'themes' );

	/** Version control folders, left out at every level. */
	private const VERSION_CONTROL = array( '.git', '.svn', '.hg' );

	/** Caches, leftovers and other backup tools, relative to wp-content. */
	private const CONTENT = array( 'cache', 'et-cache', 'litespeed', 'upgrade', 'upgrade-temp-backup', 'debug.log', 'wflogs', 'updraft', 'ai1wm-backups', 'backups-dup-lite', 'backups-dup-pro', 'backuply', 'wpvivid*backups', 'backup-migration', 'backup-guard', 'backwpup*', 'wp-clone', 'wp-staging', 'wpstg', 'mwp-download', 'jetbackup', 'lfst-theme-versions-*' );

	/** The same, relative to the uploads folder. */
	private const UPLOADS = array( 'cache', 'backwpup*', 'backup-guard', 'backupbuddy_*', 'pb_backupbuddy', 'snapshots', 'wp-clone', 'wp-staging', 'wp-migrate-db', 'duplicator', 'xcloner*', 'aiowps_backups', 'wpvivid*', 'updraft', 'ai1wm-backups' );

	/**
	 * Names shown to people.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'database' => __( 'Database (pages, posts, settings, users)', 'liteforge-site-tools' ),
			'uploads'  => __( 'Uploads (images and other media)', 'liteforge-site-tools' ),
			'themes'   => __( 'Themes', 'liteforge-site-tools' ),
			'plugins'  => __( 'Plugins', 'liteforge-site-tools' ),
			'other'    => __( 'Other files in wp-content (translations, must-use plugins)', 'liteforge-site-tools' ),
			'library'  => __( 'Private library, when its folder is outside wp-content (otherwise it is in the uploads)', 'liteforge-site-tools' ),
			'config'   => __( 'wp-config.php and .htaccess (these hold passwords and secret keys)', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Folder of a part.
	 *
	 * @param string $part Part identifier.
	 * @return string
	 */
	public static function root( string $part ): string {
		switch ( $part ) {
			case 'uploads':
				return Files::normal( wp_upload_dir( null, false )['basedir'] );
			case 'themes':
				return Files::normal( get_theme_root() );
			case 'plugins':
				return Files::normal( WP_PLUGIN_DIR );
			case 'config':
				return Files::normal( ABSPATH );
			case 'library':
				$folder = self::library();
				// A folder that does not exist holds nothing to read.
				return '' !== $folder ? $folder : Files::normal( WP_CONTENT_DIR ) . '/lfst-library';
			default:
				return Files::normal( WP_CONTENT_DIR );
		}
	}

	/**
	 * Folder of the private library.
	 *
	 * @return string Empty when there is none or it cannot be used.
	 */
	private static function library(): string {
		static $folder = null;
		if ( null !== $folder ) {
			return $folder;
		}
		$state = class_exists( 'Liteforge\SiteTools\Library\Storage' ) ? \Liteforge\SiteTools\Library\Storage::state() : array( 'state' => '' );
		$folder = 'ready' === $state['state'] ? Files::normal( $state['folder'] ) : '';
		return $folder;
	}

	/**
	 * Configuration files that exist, by name.
	 *
	 * @return array<string, string> Full paths.
	 */
	public static function config_files(): array {
		$root  = Files::normal( ABSPATH );
		$files = array( '.htaccess' => "{$root}/.htaccess" );
		// WordPress also accepts wp-config.php one level up.
		$files['wp-config.php'] = file_exists( "{$root}/wp-config.php" ) ? "{$root}/wp-config.php" : dirname( $root ) . '/wp-config.php';
		return array_filter( $files, static fn( string $file ): bool => @is_file( $file ) && ! is_link( $file ) );
	}

	/**
	 * Full path of a file in a backup.
	 *
	 * @param string $path Path that starts with the part.
	 * @return string
	 */
	public static function locate( string $path ): string {
		list( $part, $rest ) = explode( '/', $path, 2 );
		if ( 'config' === $part ) {
			return self::config_files()[ $rest ] ?? self::root( $part ) . '/' . $rest;
		}
		return self::root( $part ) . '/' . $rest;
	}

	/**
	 * Whether a file or folder is left out.
	 *
	 * @param string               $path     Full path.
	 * @param string               $part     Part that is being read.
	 * @param array<string, mixed> $settings Module settings.
	 * @return bool
	 */
	public static function is_excluded( string $path, string $part, array $settings ): bool {
		$name = basename( $path );
		if ( in_array( $name, self::VERSION_CONTROL, true ) || preg_match( Storage::NAME, $name ) ) {
			return true;
		}
		// These belong to the folder itself. One from another place would lock the library.
		if ( 'library' === $part ) {
			return self::root( $part ) === dirname( $path ) && in_array( $name, array( 'owner.txt', 'index.php', '.htaccess', 'web.config' ), true );
		}
		$lists = array(
			array( self::root( 'other' ), array_merge( self::CONTENT, $settings['include_trash'] ? array() : array( 'lfst-trash' ), $settings['exclude'] ) ),
			array( self::root( 'uploads' ), self::UPLOADS ),
		);
		foreach ( $lists as list( $root, $patterns ) ) {
			if ( $path === $root || ! Files::within( $path, $root ) ) {
				continue;
			}
			$relative = substr( $path, strlen( $root ) + 1 );
			foreach ( $patterns as $pattern ) {
				$pattern = trim( str_replace( '\\', '/', (string) $pattern ), "/ \t" );
				if ( '' !== $pattern && ( $pattern === $relative || fnmatch( $pattern, $relative, FNM_PATHNAME ) ) ) {
					return true;
				}
			}
		}
		if ( 'other' === $part ) {
			foreach ( array( 'uploads', 'themes', 'plugins' ) as $own ) {
				if ( self::root( $own ) === $path ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Starting position for walk().
	 *
	 * @param string[] $parts Parts to read.
	 * @return array<string, mixed>
	 */
	public static function start( array $parts ): array {
		$stack = array();
		foreach ( array( 'other', 'plugins', 'themes', 'uploads', 'library' ) as $part ) {
			// Inside wp-content, the library is read with the uploads or the other files.
			if ( in_array( $part, $parts, true ) && ( 'library' !== $part || ! Files::within( self::root( $part ), self::root( 'other' ) ) ) ) {
				$stack[] = array( $part, '' );
			}
		}
		return array(
			'stack' => $stack,
			'dir'   => null,
			'at'    => '',
		);
	}

	/**
	 * Visits files until the clock runs out. Call again with the same position to continue.
	 *
	 * @param array<string, mixed> $state    Position, updated in place.
	 * @param array<string, mixed> $settings Module settings.
	 * @param Clock                $clock    Budget.
	 * @param callable             $visit    Receives the path in the backup and the full path.
	 * @param array<string, mixed> $notes    Notes, updated in place.
	 * @return bool Whether every file has been visited.
	 */
	public static function walk( array &$state, array $settings, Clock $clock, callable $visit, array &$notes ): bool {
		while ( null !== $state['dir'] || $state['stack'] ) {
			if ( null === $state['dir'] ) {
				$state['dir'] = array_pop( $state['stack'] );
				$state['at']  = '';
				self::open( $state, $settings, $notes );
			}
			list( $part, $relative ) = $state['dir'];
			$directory               = self::root( $part ) . ( '' === $relative ? '' : "/{$relative}" );
			$real                    = (string) realpath( $directory );
			foreach ( Files::names( $directory ) as $name ) {
				if ( strcmp( $name, $state['at'] ) <= 0 ) {
					continue;
				}
				$path = "{$directory}/{$name}";
				if ( ! is_dir( $path ) && Files::is_real( $path, $real ) && ! self::is_excluded( $path, $part, $settings ) ) {
					$visit( $part . '/' . ltrim( "{$relative}/{$name}", '/' ), $path );
				}
				$state['at'] = $name;
				if ( $clock->over() ) {
					return false;
				}
			}
			$state['dir'] = null;
		}
		return true;
	}

	/**
	 * Queues the subfolders of the folder that is about to be read.
	 *
	 * @param array<string, mixed> $state    Position, updated in place.
	 * @param array<string, mixed> $settings Module settings.
	 * @param array<string, mixed> $notes    Notes, updated in place.
	 * @return void
	 */
	private static function open( array &$state, array $settings, array &$notes ): void {
		list( $part, $relative ) = $state['dir'];
		$directory               = self::root( $part ) . ( '' === $relative ? '' : "/{$relative}" );
		if ( ! is_dir( $directory ) ) {
			return;
		}
		if ( ! is_readable( $directory ) ) {
			Notes::add( $notes, 'unreadable', "{$part}/{$relative}" );
			return;
		}
		$real = (string) realpath( $directory );
		foreach ( Files::names( $directory ) as $name ) {
			$path = "{$directory}/{$name}";
			if ( self::is_excluded( $path, $part, $settings ) ) {
				continue;
			}
			if ( ! Files::is_real( $path, $real ) ) {
				Notes::add( $notes, 'links', ltrim( "{$part}/{$relative}", '/' ) . "/{$name}" );
			} elseif ( is_dir( $path ) ) {
				$state['stack'][] = array( $part, ltrim( "{$relative}/{$name}", '/' ) );
			}
		}
	}
}
