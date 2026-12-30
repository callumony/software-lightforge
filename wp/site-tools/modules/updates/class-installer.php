<?php
/**
 * Checks every step of an update.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Takes part in the installer of WordPress: fetches and verifies the package, keeps the old version, saves the files of
 * the owner and puts the old version back when the site stops working. It only acts on the theme it is part of.
 */
final class Installer {

	/** Name of the lock that keeps two people from changing the version at the same time. */
	private const LOCK = 'lfst_theme_version';

	/**
	 * The change that is running now, or null.
	 *
	 * "kind" is "update" for a verified update, "back" for a return to a saved version and "upload" when somebody
	 * replaces the theme with a ZIP file by hand.
	 *
	 * @var array{kind: string, from: string, to: string, release: array<string, mixed>|null, copy: array<string, mixed>|null, before: string, kept: array<string, string>, saved: array<string, mixed>|null}|null
	 */
	private static ?array $job = null;

	/**
	 * Installer that is running now.
	 *
	 * @var \WP_Upgrader|null
	 */
	private static ?\WP_Upgrader $upgrader = null;

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'upgrader_package_options', array( self::class, 'begin' ), 20 );
		// Late, so that no other code can put an unchecked file in place of the verified one.
		add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 999, 4 );
		add_filter( 'upgrader_pre_install', array( self::class, 'before' ), 5, 2 );
		add_filter( 'upgrader_source_selection', array( self::class, 'source' ), 20, 4 );
		// After WordPress has ended its maintenance mode.
		add_filter( 'upgrader_post_install', array( self::class, 'after' ), 20, 2 );
	}

	/**
	 * Starts a job when the installer is about to work on this theme.
	 *
	 * @param array $options Installer options.
	 * @return array
	 */
	public static function begin( $options ) {
		$extra = (array) ( $options['hook_extra'] ?? array() );
		if ( self::is_update( $extra ) ) {
			self::$job = self::job( 'update' );
			return $options;
		}
		$is_install = 'theme' === ( $extra['type'] ?? '' ) && 'install' === ( $extra['action'] ?? '' ) && ! empty( $options['clear_destination'] );
		if ( ! $is_install ) {
			self::$job = null;
		} elseif ( null === self::$job || 'back' !== self::$job['kind'] ) {
			// The folder of the uploaded theme is not known yet. source() drops the job when it is another theme.
			self::$job = self::job( 'upload' );
		} else {
			$options['hook_extra']['temp_backup'] = self::place();
		}
		return $options;
	}

	/**
	 * Whether the installer updates this theme.
	 *
	 * @param mixed $extra Details that WordPress passes to its hooks.
	 * @return bool
	 */
	private static function is_update( $extra ): bool {
		return is_array( $extra ) && Theme::slug() === ( $extra['theme'] ?? '' );
	}

	/**
	 * Describes a new job.
	 *
	 * @param string $kind Kind.
	 * @return array{kind: string, from: string, to: string, release: null, copy: null, before: string, kept: array<string, string>, saved: null}
	 */
	private static function job( string $kind ): array {
		return array(
			'kind'    => $kind,
			'from'    => Theme::version(),
			'to'      => '',
			'release' => null,
			'copy'    => null,
			'before'  => 'unknown',
			'kept'    => array(),
			'saved'   => null,
		);
	}

	/**
	 * Tells WordPress where to put the old version aside while it installs.
	 *
	 * @return array{slug: string, src: string, dir: string}
	 */
	private static function place(): array {
		return array(
			'slug' => Theme::slug(),
			'src'  => get_theme_root( Theme::slug() ),
			'dir'  => 'themes',
		);
	}

	/**
	 * Ends a job with an error that the owner can read later.
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_Error
	 */
	private static function stop( \WP_Error $error ): \WP_Error {
		if ( self::$job && 'upload' !== self::$job['kind'] ) {
			self::record( 'failed', $error->get_error_message() );
		}
		self::$job = null;
		return $error;
	}

	/**
	 * Saves how the last change ended.
	 *
	 * @param string $result "updated", "back", "restored" or "failed".
	 * @param string $text   Explanation.
	 * @return void
	 */
	private static function record( string $result, string $text = '' ): void {
		Checker::save(
			array(
				'last' => array(
					'time'   => time(),
					'from'   => self::$job['from'] ?? '',
					'to'     => self::$job['to'] ?? '',
					'result' => $result,
					'text'   => $text,
				),
			)
		);
	}

	/**
	 * Fetches the package and compares it with the signed update file.
	 *
	 * @param bool|string|\WP_Error $reply    Result of other code. Only an error is respected.
	 * @param string                $package  Address from the update list. It is not used.
	 * @param \WP_Upgrader          $upgrader Installer.
	 * @param array                 $extra    Details of the update.
	 * @return bool|string|\WP_Error Path of the verified file.
	 */
	public static function download( $reply, $package, $upgrader, $extra ) {
		if ( ! self::is_update( $extra ) || is_wp_error( $reply ) ) {
			return $reply;
		}
		self::$upgrader = $upgrader;
		self::$job      = self::$job ?? self::job( 'update' );

		// The update file is read again, because the saved result can be hours old.
		$release = Checker::check();
		if ( null === $release ) {
			return self::stop( new \WP_Error( 'lfst_update_no_source', __( 'No update address is set for this theme.', 'liteforge-site-tools' ) ) );
		}
		if ( is_wp_error( $release ) ) {
			return self::stop( $release );
		}
		self::$job['to']      = $release['version'];
		self::$job['release'] = $release;
		if ( ! Checker::is_newer( $release['version'] ) ) {
			/* translators: 1: offered version, 2: installed version. */
			return self::stop( new \WP_Error( 'lfst_update_not_newer', sprintf( __( 'Version %1$s is not newer than the installed version %2$s.', 'liteforge-site-tools' ), $release['version'], self::$job['from'] ) ) );
		}
		$unmet = Checker::unmet( $release );
		if ( '' !== $unmet ) {
			return self::stop( new \WP_Error( 'lfst_update_requirements', $unmet ) );
		}
		$file = Source::package( Source::current(), $release );
		if ( is_wp_error( $file ) ) {
			return self::stop( $file );
		}
		if ( filesize( $file ) !== $release['bytes'] || ! hash_equals( $release['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );
			return self::stop( new \WP_Error( 'lfst_update_hash', __( 'The downloaded theme is not the file that the maker signed, so it was refused. Upload the ZIP and the update.json from the same build.', 'liteforge-site-tools' ) ) );
		}
		return $file;
	}

	/**
	 * Notes whether the site works now, and keeps a copy of the installed version.
	 *
	 * @param bool|\WP_Error $response Result so far.
	 * @param array          $extra    Details of the change.
	 * @return bool|\WP_Error
	 */
	public static function before( $response, $extra ) {
		if ( is_wp_error( $response ) || ! self::is_current( $extra ) || 'upload' === self::$job['kind'] ) {
			return $response;
		}
		if ( 'back' === self::$job['kind'] && self::$upgrader ) {
			self::$upgrader->maintenance_mode( true );
		}
		self::$job['before'] = Health::check()['state'];
		return self::copy( $response );
	}

	/**
	 * Whether a hook is called for the running job.
	 *
	 * @param mixed $extra Details that WordPress passes to its hooks.
	 * @return bool
	 */
	private static function is_current( $extra ): bool {
		if ( null === self::$job ) {
			return false;
		}
		return 'update' === self::$job['kind'] ? self::is_update( $extra ) : is_array( $extra ) && 'theme' === ( $extra['type'] ?? '' ) && 'install' === ( $extra['action'] ?? '' );
	}

	/**
	 * Copies the installed version.
	 *
	 * @param mixed $response Value to return when it worked.
	 * @return mixed
	 */
	private static function copy( $response ) {
		$copy = Copies::make();
		if ( is_wp_error( $copy ) ) {
			return self::stop( $copy );
		}
		self::$job['saved'] = $copy;
		return $response;
	}

	/**
	 * Verifies the unpacked files, then adds the files of the owner.
	 *
	 * @param string|\WP_Error $source   Unpacked theme.
	 * @param string           $remote   Folder it was unpacked in.
	 * @param \WP_Upgrader     $upgrader Installer.
	 * @param array            $extra    Details of the change.
	 * @return string|\WP_Error
	 */
	public static function source( $source, $remote, $upgrader, $extra ) {
		if ( ! self::is_current( $extra ) ) {
			return $source;
		}
		if ( is_wp_error( $source ) ) {
			return self::stop( $source );
		}
		self::$upgrader = $upgrader;
		if ( 'update' === self::$job['kind'] ) {
			$problem = self::inspect( untrailingslashit( $source ), (array) self::$job['release'] );
			if ( '' !== $problem ) {
				return self::stop( new \WP_Error( 'lfst_update_package', $problem ) );
			}
		} elseif ( basename( $source ) !== Theme::slug() ) {
			self::$job = null;
			return $source;
		}
		if ( 'upload' === self::$job['kind'] ) {
			$saved = self::copy( true );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		$kept = Carry::into( $source );
		if ( is_wp_error( $kept ) ) {
			return self::stop( $kept );
		}
		self::$job['kept'] = $kept;
		return $source;
	}

	/**
	 * Compares the unpacked theme with its signed file list.
	 *
	 * @param string               $folder  Unpacked theme.
	 * @param array<string, mixed> $release Release.
	 * @return string What is wrong, or an empty string.
	 */
	private static function inspect( string $folder, array $release ): string {
		if ( basename( $folder ) !== Theme::slug() ) {
			/* translators: %s: folder name. */
			return sprintf( __( 'The package does not contain the theme folder %s.', 'liteforge-site-tools' ), Theme::slug() );
		}
		$listing = Theme::listing( $folder );
		$headers = get_file_data( $folder . '/style.css', array( 'version' => 'Version' ) );
		if ( ! $listing || $listing['key'] !== $release['key'] || $listing['version'] !== $release['version'] || $headers['version'] !== $release['version'] ) {
			return __( 'The package has no valid signature of the maker, or another version than announced, so it was refused.', 'liteforge-site-tools' );
		}
		foreach ( Theme::files( $folder ) as $path ) {
			if ( 'integrity.json' !== $path && ! hash_equals( $listing['files'][ $path ] ?? '', (string) hash_file( 'sha256', "{$folder}/{$path}" ) ) ) {
				/* translators: %s: file name. */
				return sprintf( __( 'The file %s in the package is not the one that the maker signed, so the package was refused.', 'liteforge-site-tools' ), $path );
			}
			unset( $listing['files'][ $path ] );
		}
		if ( $listing['files'] ) {
			/* translators: %s: file name. */
			return sprintf( __( 'The file %s is missing from the package. Upload the ZIP again.', 'liteforge-site-tools' ), (string) array_key_first( $listing['files'] ) );
		}
		return '';
	}

	/**
	 * Checks the site with the new version, and puts the old version back when it broke.
	 *
	 * @param bool|\WP_Error $response Result so far.
	 * @param array          $extra    Details of the change.
	 * @return bool|\WP_Error
	 */
	public static function after( $response, $extra ) {
		if ( ! self::is_current( $extra ) ) {
			return $response;
		}
		$job = (array) self::$job;
		if ( 'back' === $job['kind'] && self::$upgrader ) {
			self::$upgrader->maintenance_mode( false );
		}
		if ( is_wp_error( $response ) ) {
			return self::stop( $response );
		}
		if ( 'upload' === $job['kind'] ) {
			// Somebody chose this file by hand, so it stays. WordPress shows its own message.
			Theme::keep( $job['kept'] );
			Copies::prune( (string) get_file_data( Theme::folder() . '/style.css', array( 'version' => 'Version' ) )['version'] );
			Checker::save( array( 'release' => null ) );
			self::$job = null;
			return $response;
		}
		$now = Health::check_twice();
		// A site that was already broken, or that can never reach itself, says nothing about the new version.
		if ( 'ok' === $job['before'] && 'ok' !== $now['state'] ) {
			return self::undo( $now['text'] );
		}
		Theme::keep( 'back' === $job['kind'] ? $job['kept'] + (array) ( $job['copy']['kept'] ?? array() ) : $job['kept'] );
		Copies::prune( $job['to'] );
		if ( 'back' === $job['kind'] ) {
			// Otherwise the next automatic update would install the same version again.
			Checker::save( array( 'skip' => $job['from'] ) );
			self::record( 'back' );
			/**
			 * Fires after an earlier version of the theme was put back.
			 *
			 * @param string $version Version that is installed now.
			 * @param string $left    Version that was replaced.
			 */
			do_action( 'lfst_theme_restored', $job['to'], $job['from'] );
		} else {
			Checker::save( array( 'skip' => '' ) );
			self::record( 'updated', 'ok' === $job['before'] ? '' : __( 'The server could not visit its own site, so nobody checked whether the new version works. Please open the site and look.', 'liteforge-site-tools' ) );
			/**
			 * Fires after an update whose signature was verified. The key differs from the last one when the maker changed it.
			 *
			 * @param string $theme Theme folder.
			 * @param string $key   Public key of the maker.
			 */
			do_action( 'lfst_theme_verified', Theme::slug(), (string) ( $job['release']['key'] ?? '' ) );
		}
		self::$job = null;
		return $response;
	}

	/**
	 * Puts the version from before the change back.
	 *
	 * @param string $reason Error that the site showed.
	 * @return \WP_Error Result for WordPress, which reports the update as failed.
	 */
	private static function undo( string $reason ): \WP_Error {
		$job  = (array) self::$job;
		$done = self::$upgrader && true === self::$upgrader->restore_temp_backup( array( self::place() ) );
		$read = static fn(): string => is_file( Theme::folder() . '/style.css' ) ? get_file_data( Theme::folder() . '/style.css', array( 'version' => 'Version' ) )['version'] : '';
		clearstatcache();
		if ( ! $done || $read() !== $job['from'] ) {
			$done = $job['saved'] && Copies::put_back( $job['saved'] );
			clearstatcache();
			$done = $done && $read() === $job['from'];
		}
		Checker::save( array( 'skip' => $job['to'] ) );
		if ( $done ) {
			Copies::prune( $job['from'] );
			/* translators: 1: new version, 2: version that was put back, 3: technical error message. */
			$text = sprintf( __( 'The site stopped working with version %1$s, so version %2$s was put back. Version %1$s will not be installed automatically again. Send this error to the maker of the theme: %3$s', 'liteforge-site-tools' ), $job['to'], $job['from'], $reason );
			self::record( 'restored', $text );
			do_action( 'lfst_theme_restored', $job['from'], $job['to'] ); // phpcs:ignore WordPress.NamingConventions -- Documented in after().
		} else {
			/* translators: 1: new version, 2: version before, 3: technical error message. */
			$text = sprintf( __( 'The site stopped working with version %1$s, and version %2$s could not be put back automatically. Upload the ZIP of version %2$s under Appearance > Themes. The error was: %3$s', 'liteforge-site-tools' ), $job['to'], $job['from'], $reason );
			self::record( 'failed', $text );
		}
		self::$job = null;
		return new \WP_Error( 'lfst_update_broken', $text, array( 'status' => 500 ) );
	}

	/**
	 * Whether a job was started and has not ended.
	 *
	 * @return bool
	 */
	private static function is_running(): bool {
		return null !== self::$job;
	}

	/**
	 * Goes back to a saved version.
	 *
	 * @param string $version Version.
	 * @return true|\WP_Error
	 */
	public static function go_back( string $version ) {
		$copy = Theme::version() === $version ? null : Copies::find( $version );
		if ( ! $copy ) {
			return new \WP_Error( 'lfst_update_no_copy', __( 'There is no copy of this version any more.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		if ( ! Copies::is_intact( $copy ) ) {
			return new \WP_Error( 'lfst_update_copy_changed', __( 'The saved copy of this version was changed or damaged, so it was not used. Upload the original ZIP under Appearance > Themes instead.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! \WP_Upgrader::create_lock( self::LOCK, 10 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'lfst_update_busy', __( 'The theme is being changed right now. Wait a minute, then try again.', 'liteforge-site-tools' ), array( 'status' => 423 ) );
		}
		$skin     = new \Automatic_Upgrader_Skin();
		$upgrader = new \Theme_Upgrader( $skin );
		if ( ! $skin->request_filesystem_credentials( false, get_theme_root( Theme::slug() ) ) ) {
			\WP_Upgrader::release_lock( self::LOCK );
			return new \WP_Error( 'lfst_update_access', __( 'WordPress may not change theme files on this server without an FTP password. Upload the ZIP of this version under Appearance > Themes instead.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		self::$upgrader    = $upgrader;
		self::$job         = self::job( 'back' );
		self::$job['to']   = $version;
		self::$job['copy'] = $copy;
		$result            = $upgrader->install( $copy['file'], array( 'overwrite_package' => true ) );
		if ( self::is_running() ) {
			// WordPress stopped before the last step.
			$upgrader->maintenance_mode( false );
			$result = self::stop( is_wp_error( $result ) ? $result : new \WP_Error( 'lfst_update_back', __( 'The earlier version could not be installed. The current version stays.', 'liteforge-site-tools' ) ) );
		}
		\WP_Upgrader::release_lock( self::LOCK );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 500 ) );
			return $result;
		}
		return true === $result ? true : new \WP_Error( 'lfst_update_back', __( 'The earlier version could not be installed. The current version stays.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
	}
}
