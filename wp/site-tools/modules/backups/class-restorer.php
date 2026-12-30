<?php
/**
 * Restores a backup.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Prepares everything beside the live site first: checked files in a waiting folder and rows in temporary tables. Then
 * maintenance mode starts, a safety backup is made, and the new files and tables take their places. The old ones are
 * kept until the site has answered, so that any failure can be undone.
 */
final class Restorer {

	/** Phases in which nothing on the live site has changed yet. */
	private const HARMLESS = array( 'verify', 'files', 'tables', 'ready', 'safety' );

	/** Files that a web server could run. */
	private const RUNNABLE = '/\.(?:php\d*|phtml|phar|phps|pht|inc|cgi|pl|py|rb|sh|asp|aspx|ashx|jsp|cfm|shtml)(?:\.|$)|^(?:\.htaccess|\.user\.ini|web\.config)$/i';

	/**
	 * New REST nonce for the browser, because a database restore can change the user's number.
	 *
	 * @var string
	 */
	public static string $nonce = '';

	/**
	 * Prepares a restore.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param string[]             $parts  Parts to restore.
	 * @return array<string, mixed> State for tick().
	 * @throws Problem When it is not possible here.
	 */
	public static function start( array $record, array $parts ): array {
		Archive::check( ! empty( $record['encrypted'] ) );
		if ( 'verified' !== $record['status'] ) {
			throw new Problem( __( 'This backup is not complete, so it cannot be restored.', 'liteforge-site-tools' ), 'lfst_backup_unverified' );
		}
		$parts = array_values( array_intersect( $record['parts'], $parts ) );
		if ( ! $parts ) {
			throw new Problem( __( 'Choose at least one part to restore.', 'liteforge-site-tools' ), 'lfst_backup_parts', 400 );
		}
		foreach ( $parts as $part ) {
			$reason = self::blocked( $record, $part );
			if ( '' !== $reason ) {
				throw new Problem( $reason, 'lfst_backup_blocked', 403 );
			}
		}
		$notes = array();
		$ours  = Manifest::is_ours( $record['manifest'] );
		return array(
			'id'        => $record['id'],
			'parts'     => $parts,
			'user'      => get_current_user_id(),
			'key'       => bin2hex( random_bytes( 24 ) ),
			'ours'      => $ours,
			'phase'     => 'verify',
			'verify'    => Verifier::start( $record['id'] ),
			'stage'     => 'lfst-restore-' . bin2hex( random_bytes( 16 ) ),
			'at'        => 0,
			'open'      => '',
			'units'     => array(),
			'replace'   => 0,
			'replaced'  => array( 'database' => in_array( 'database', $parts, true ) ),
			'merge'     => 0,
			'load'      => in_array( 'database', $parts, true ) ? Loader::start( $record['manifest'], $ours, $notes ) : null,
			'safety'    => null,
			'safety_id' => '',
			'views'     => array(),
			'health'    => 0,
			'error'     => '',
			'undone'    => false,
			'notes'     => $notes,
		);
	}

	/**
	 * Why a part of a backup cannot be restored here.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param string               $part   Part.
	 * @return string Empty when it can.
	 */
	public static function blocked( array $record, string $part ): string {
		$reason = Access::blocked( $part );
		if ( '' !== $reason ) {
			return $reason;
		}
		$site = $record['manifest']['site'];
		if ( $site['network'] ) {
			return __( 'This backup is of a WordPress network and cannot be restored on a single site.', 'liteforge-site-tools' );
		}
		if ( 'database' === $part && $site['db_version'] > $GLOBALS['wp_db_version'] ) {
			/* translators: %s: WordPress version. */
			return sprintf( __( 'The database comes from WordPress %s, which is newer than the version here. Update WordPress first.', 'liteforge-site-tools' ), $site['wp_version'] );
		}
		if ( 'config' === $part && ! Manifest::is_ours( $record['manifest'] ) ) {
			return __( 'These files belong to the server the backup was made on. They can only be restored there.', 'liteforge-site-tools' );
		}
		if ( 'library' === $part ) {
			$library = Plugin::is_enabled( 'library' ) && class_exists( 'Liteforge\SiteTools\Library\Storage' ) ? \Liteforge\SiteTools\Library\Storage::state() : null;
			if ( ! $library ) {
				return __( 'Switch the private library on first.', 'liteforge-site-tools' );
			}
			if ( 'ready' !== $library['state'] || ! Manifest::is_ours( $record['manifest'] ) ) {
				return __( 'The library can only be restored on the site the backup was made on, and only while its folder is in place. Open the library to see what is wrong.', 'liteforge-site-tools' );
			}
			return '';
		}
		if ( 'database' === $part ) {
			return '';
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$root = Parts::root( $part );
		if ( ( is_dir( $root ) && ! wp_is_writable( $root ) ) || ! wp_is_writable( WP_CONTENT_DIR ) || ( 'uploads' !== $part && 'direct' !== get_filesystem_method( array(), $root ) ) ) {
			return __( 'The web server may not change these files. Give it write access to wp-content, or ask your host.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Address changes for the database.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return Replacer
	 */
	public static function replacer( array $manifest ): Replacer {
		$here  = Manifest::site();
		$there = $manifest['site'];
		$pairs = array();
		if ( $there['home'] !== $here['home'] || $there['url'] !== $here['url'] ) {
			$pairs = array(
				$there['url']  => $here['url'],
				$there['home'] => $here['home'],
			);
		}
		return new Replacer( $pairs, array( $there['folder'] => $here['folder'] ) );
	}

	/**
	 * Folder in which new and old files wait. It is beside the live files, so that a move is a single rename.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string
	 */
	private static function stage( array $state ): string {
		return Files::normal( WP_CONTENT_DIR ) . '/' . $state['stage'];
	}

	/**
	 * List of uploads and other files that will be replaced, relative to the storage folder.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string
	 */
	private static function replace_list( array $state ): string {
		return $state['id'] . '/work/replace.jsonl';
	}

	/**
	 * Progress from 0 to 1, and what is happening.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{0: float, 1: string}
	 */
	public static function progress( array $state ): array {
		switch ( $state['phase'] ) {
			case 'verify':
				return array( 0.25 * Verifier::progress( $state['verify'] ), __( 'Checking the backup. Nothing has been changed yet.', 'liteforge-site-tools' ) );
			case 'files':
				return array( 0.25 + 0.2 * min( 1, $state['at'] / max( 1, $state['verify']['total'] ) ), __( 'Preparing files. Nothing has been changed yet.', 'liteforge-site-tools' ) );
			case 'tables':
				return array( 0.45 + 0.25 * min( 1, $state['load']['done'] / $state['load']['total'] ), __( 'Preparing the database. Nothing has been changed yet.', 'liteforge-site-tools' ) );
			case 'ready':
			case 'safety':
				return array( 0.7 + 0.2 * ( $state['safety'] ? Builder::progress( $state['safety'] )[0] : 0 ), __( 'Making a safety backup of the site as it is now. Visitors see a maintenance message.', 'liteforge-site-tools' ) );
			case 'merge':
			case 'commit':
				return array( 0.92, __( 'Putting the restored files and database in place', 'liteforge-site-tools' ) );
			case 'rollback':
				return array( 0.95, __( 'Something went wrong. Putting everything back as it was.', 'liteforge-site-tools' ) );
		}
		return array( 0.98, __( 'Cleaning up', 'liteforge-site-tools' ) );
	}

	/**
	 * Whether the restore can still be stopped without undoing anything.
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	public static function is_harmless( array $state ): bool {
		return in_array( $state['phase'], self::HARMLESS, true );
	}

	/**
	 * Continues the restore.
	 *
	 * @param array<string, mixed> $job      Job. Key "restore" is the state, updated in place.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @param int                  $tries    Earlier attempts at this point that never came back.
	 * @return bool Whether everything is done, successfully or not.
	 * @throws Problem When the server stopped during the exchange.
	 */
	public static function tick( array &$job, Clock $clock, string $password, int $tries ): bool {
		$state  = &$job['restore'];
		$record = Records::get( $state['id'] );
		if ( in_array( $state['phase'], array( 'safety', 'merge', 'commit', 'rollback' ), true ) ) {
			Maintenance::start( $state['key'] );
		}
		/**
		 * Fires before each step of a restore. Throwing an exception stops the restore and undoes it.
		 *
		 * @param string $phase One of verify, files, tables, ready, safety, merge, commit, cleanup, rollback, abandon.
		 */
		do_action( 'lfst_backup_restore_step', $state['phase'] );
		switch ( $state['phase'] ) {
			case 'verify':
				if ( Verifier::tick( $state['verify'], $record, $clock, $password ) ) {
					// The size that was counted, not the one that the backup claims.
					Storage::need( WP_CONTENT_DIR, $state['verify']['bytes'] );
					Files::make( self::stage( $state ) );
					Storage::guard( self::stage( $state ) );
					$state['phase'] = 'files';
				}
				break;
			case 'files':
				if ( self::unpack( $state, $record, $clock, $password ) ) {
					$state['phase'] = $state['load'] ? 'tables' : 'ready';
				}
				break;
			case 'tables':
				if ( Loader::tick( $state['load'], $record, self::replacer( $record['manifest'] ), $clock, $password, $tries, $state['notes'] ) ) {
					$state['phase'] = 'ready';
				}
				break;
			case 'ready':
				self::ready( $state );
				break;
			case 'safety':
				if ( Builder::tick( $state['safety'], $clock, '', $tries ) ) {
					$state['safety_id'] = $state['safety']['id'];
					$state['phase']     = 'merge';
				}
				break;
			case 'merge':
				if ( self::merge( $state, $clock ) ) {
					$state['phase'] = 'commit';
				}
				break;
			case 'commit':
				if ( $tries ) {
					throw new Problem( __( 'The server stopped while the files were being exchanged.', 'liteforge-site-tools' ), 'lfst_backup_interrupted' );
				}
				self::commit( $job, $record );
				break;
			case 'rollback':
				if ( self::rollback( $state, $clock ) ) {
					$state['undone'] = true;
					$state['phase']  = 'abandon';
				}
				break;
			case 'cleanup':
			case 'abandon':
				return self::clean( $state, $clock );
		}
		return false;
	}

	/**
	 * Copies the chosen files into the waiting folder. Files that are the same on the live site are skipped.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param array<string, mixed> $record   Record.
	 * @param Clock                $clock    Budget.
	 * @param string               $password Password, or an empty string.
	 * @return bool Whether every file is ready.
	 */
	private static function unpack( array &$state, array $record, Clock $clock, string $password ): bool {
		$new  = self::stage( $state ) . '/new';
		$list = Storage::root() . '/' . self::replace_list( $state );
		foreach ( Lines::read( Verifier::list_file( $record ), $state['at'] ) as $at => $line ) {
			$line = Manifest::line( $line, count( $record['volumes'] ) );
			$part = strstr( $line['p'], '/', true );
			if ( 0 === $line['o'] && '' !== $state['open'] ) {
				if ( $state['open'] !== $line['p'] ) {
					Notes::add( $state['notes'], 'incomplete', $state['open'] );
				}
				Files::remove( "{$new}/{$state['open']}.lfst-part" );
				$state['open'] = '';
			}
			if ( 'database' === $part ) {
				if ( $state['load'] ) {
					$state['load']['files'][ (int) basename( $line['p'], '.sql' ) - 1 ] = $line;
				}
			} elseif ( in_array( $part, $state['parts'], true ) && self::is_wanted( $state, $line, $part ) ) {
				self::unpack_file( $state, $record, $line, $password, $new, $list );
			}
			$state['at'] = $at;
			if ( $clock->over() ) {
				return false;
			}
		}
		if ( '' !== $state['open'] ) {
			Notes::add( $state['notes'], 'incomplete', $state['open'] );
			Files::remove( "{$new}/{$state['open']}.lfst-part" );
			$state['open'] = '';
		}
		if ( $state['load'] ) {
			ksort( $state['load']['files'] );
			$state['load']['files'] = array_values( $state['load']['files'] );
		}
		return true;
	}

	/**
	 * Whether a file has to be unpacked.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $line  Line of the file list.
	 * @param string               $part  Part.
	 * @return bool
	 */
	private static function is_wanted( array &$state, array $line, string $part ): bool {
		$rest = substr( $line['p'], strlen( $part ) + 1 );
		if ( in_array( $part, Parts::WHOLE, true ) || 'config' === $part ) {
			return true;
		}
		if ( preg_match( Storage::NAME, explode( '/', $rest )[0] ) ) {
			return false;
		}
		if ( 'uploads' === $part && ! $state['ours'] && preg_match( self::RUNNABLE, basename( $rest ) ) ) {
			if ( 'index.php' !== basename( $rest ) ) {
				Notes::add( $state['notes'], 'runnable', $rest );
			}
			return false;
		}
		if ( ! Files::is_inside( Parts::root( $part ), $rest ) ) {
			Notes::add( $state['notes'], 'blocked', $line['p'] );
			return false;
		}
		$live = Parts::locate( $line['p'] );
		return $line['s'] !== $line['t'] || ! is_file( $live ) || filesize( $live ) !== $line['t'] || hash_file( 'sha256', $live ) !== $line['h'];
	}

	/**
	 * Copies one piece into the waiting folder.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param array<string, mixed> $record   Record.
	 * @param array<string, mixed> $line     Line of the file list.
	 * @param string               $password Password, or an empty string.
	 * @param string               $target   Folder for new files.
	 * @param string               $replaced List of files that replace live ones.
	 * @return void
	 */
	private static function unpack_file( array &$state, array $record, array $line, string $password, string $target, string $replaced ): void {
		$path     = "{$target}/{$line['p']}";
		$is_whole = $line['s'] === $line['t'];
		$write_to = $is_whole ? $path : "{$path}.lfst-part";
		Files::make( dirname( $path ) );
		if ( $line['o'] && $state['open'] !== $line['p'] ) {
			// Its first piece is missing.
			return;
		}
		Archive::extract( Records::volume( $record, $line['v'] ), Manifest::entry( $line ), $line['s'], $line['h'], $password, $write_to, $line['o'] );
		if ( $line['o'] + $line['s'] < $line['t'] ) {
			$state['open'] = $line['p'];
			return;
		}
		if ( ! $is_whole ) {
			Files::remove( $path );
			Files::move( $write_to, $path );
			$state['open'] = '';
		}
		@touch( $path, $line['m'] );
		@chmod( $path, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 ) | 0644 );
		list( $part, $rest )         = explode( '/', $line['p'], 2 );
		$state['replaced'][ $part ] = true;
		if ( in_array( $part, Parts::WHOLE, true ) || 'config' === $part ) {
			$unit                    = $part . '/' . explode( '/', $rest )[0];
			$state['units'][ $unit ] = true;
			return;
		}
		$state['replace'] = Lines::write( $replaced, $state['replace'], Lines::encode( array( $line['p'], file_exists( Parts::locate( $line['p'] ) ) ) ) );
	}

	/**
	 * Starts maintenance mode and the safety backup.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private static function ready( array &$state ): void {
		Archive::release();
		$state['health'] = Storage::visit( home_url( '/' ) )['status'];
		$parts           = array_keys( array_filter( $state['replaced'] ) );
		if ( ! $parts ) {
			// Everything on the site is already the same as in the backup.
			$state['phase'] = 'commit';
			return;
		}
		Maintenance::start( $state['key'] );
		$settings               = Backups::settings();
		$settings['all_tables'] = true;
		$state['safety']        = Builder::start( 'safety', $parts, $settings, '', $state['replace'] ? self::replace_list( $state ) : '' );
		$state['phase']         = 'safety';
	}

	/**
	 * Exchanges a live file or folder with the new one. The old one is kept. Safe to repeat.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $path  Path in the backup.
	 * @return void
	 */
	private static function exchange( array $state, string $path ): void {
		$new  = self::stage( $state ) . "/new/{$path}";
		$old  = self::stage( $state ) . "/old/{$path}";
		$live = Parts::locate( $path );
		clearstatcache();
		if ( ! file_exists( $new ) ) {
			return;
		}
		Files::make( dirname( $old ) );
		Files::make( dirname( $live ) );
		if ( ( file_exists( $live ) || is_link( $live ) ) && ! file_exists( $old ) ) {
			Files::move( $live, $old );
		}
		Files::move( $new, $live );
	}

	/**
	 * Undoes exchange(). Does nothing for a path that was not exchanged.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $path  Path in the backup.
	 * @return void
	 */
	private static function put_back( array $state, string $path ): void {
		$new  = self::stage( $state ) . "/new/{$path}";
		$old  = self::stage( $state ) . "/old/{$path}";
		$live = Parts::locate( $path );
		clearstatcache();
		$is_new_live = ! file_exists( $new ) && file_exists( $live );
		if ( ! file_exists( $old ) && ! is_link( $old ) ) {
			if ( $is_new_live ) {
				Files::move( $live, $new );
			}
			return;
		}
		if ( $is_new_live ) {
			Files::move( $live, $new );
		}
		Files::move( $old, $live );
	}

	/**
	 * Puts uploads and other single files in place. Files that are not in the backup stay.
	 *
	 * @param array<string, mixed> $state State.
	 * @param Clock                $clock Budget.
	 * @return bool Whether all are in place.
	 */
	private static function merge( array &$state, Clock $clock ): bool {
		if ( ! $state['replace'] ) {
			return true;
		}
		foreach ( Lines::read( Storage::root() . '/' . self::replace_list( $state ), $state['merge'] ) as $at => list( $path ) ) {
			list( $part, $rest ) = explode( '/', $path, 2 );
			if ( Files::is_inside( Parts::root( $part ), $rest ) && ! is_dir( Parts::locate( $path ) ) ) {
				self::exchange( $state, $path );
			} else {
				Notes::add( $state['notes'], 'blocked', $path );
			}
			$state['merge'] = $at;
			if ( $clock->over() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Puts plugins, themes and the database in place in one request, then checks that the site still answers.
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param array<string, mixed> $record Record.
	 * @return void
	 * @throws Problem When the site stops working.
	 */
	private static function commit( array &$job, array $record ): void {
		$state = &$job['restore'];
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}
		ignore_user_abort( true );
		foreach ( array_keys( $state['units'] ) as $unit ) {
			if ( 'config/wp-config.php' === $unit && ! self::fits_config( self::stage( $state ) . "/new/{$unit}" ) ) {
				Notes::add( $state['notes'], 'config' );
				continue;
			}
			self::exchange( $state, $unit );
		}
		if ( $state['load'] ) {
			$views = $state['ours'] ? $record['manifest']['views'] : array();
			foreach ( $state['ours'] ? array() : $record['manifest']['views'] as $view ) {
				Notes::add( $state['notes'], 'view_skip', $view['name'] );
			}
			$ignored        = array();
			$state['views'] = $views ? Dump::views( array_column( $views, 'name' ), $ignored ) : array();
			Swap::prepare( $state['load'], $record['manifest']['site']['prefix'], $state['user'], $state['notes'] );
			Job::save( $job );
			Swap::forward( $state['load'] );
			Swap::views( $views, $state['notes'] );
		}
		self::forget_caches();
		self::check_health( $state );
		Session::close();
		$login = wp_get_current_user()->user_login;
		if ( $state['load'] ) {
			$user = get_user_by( 'login', $login );
			wp_set_current_user( $user ? $user->ID : 0 );
			self::$nonce = $user ? wp_create_nonce( 'wp_rest' ) : '';
		}
		Maintenance::stop();
		$state['phase'] = 'cleanup';
		Job::save( $job );
		try {
			/**
			 * Fires after a backup has been restored.
			 *
			 * @param array $backup Description of the backup: id, kind, created, parts, bytes, files, site and restored (the
			 *                      parts that were restored). No paths or secrets.
			 */
			do_action( 'lfst_backup_restored', Records::view( $record ) + array( 'restored' => $state['parts'] ) );
		} catch ( \Throwable $error ) {
			// The restore itself has worked, whatever another feature makes of it.
			unset( $error );
		}
	}

	/**
	 * Drops everything PHP and WordPress remember about the replaced files and tables.
	 *
	 * @return void
	 */
	private static function forget_caches(): void {
		wp_cache_flush();
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}
	}

	/**
	 * Opens the homepage and stops when it broke.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 * @throws Problem When the homepage shows a server error that it did not show before.
	 */
	private static function check_health( array &$state ): void {
		$status = Storage::visit( home_url( '/' ), Maintenance::cookie( $state['key'] ) )['status'];
		if ( 0 === $status ) {
			Notes::add( $state['notes'], 'health' );
		} elseif ( $status >= 500 && $state['health'] < 500 ) {
			/* translators: %d: HTTP status code. */
			throw new Problem( sprintf( __( 'With the backup in place, the homepage showed a server error (%d).', 'liteforge-site-tools' ), $status ), 'lfst_backup_health' );
		}
	}

	/**
	 * Whether a stored wp-config.php uses the database that this site uses now.
	 *
	 * @param string $file File in the waiting folder.
	 * @return bool
	 */
	private static function fits_config( string $file ): bool {
		global $wpdb;
		$php = (string) @file_get_contents( $file );
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ) as $name ) {
			if ( ! preg_match( '/^\s*define\(\s*([\'"])' . $name . '\1\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\)\s*;/m', $php, $found ) || stripslashes( $found[2] ) !== constant( $name ) ) {
				return false;
			}
		}
		return (bool) preg_match( '/^\s*\$table_prefix\s*=\s*([\'"])' . preg_quote( $wpdb->base_prefix, '/' ) . '\1\s*;/m', $php );
	}

	/**
	 * Takes note of a failure and chooses how to end.
	 *
	 * @param array<string, mixed> $state   State, updated in place.
	 * @param string               $message Reason for the owner.
	 * @return bool Whether tick() has to be called again to clean up.
	 */
	public static function fail( array &$state, string $message ): bool {
		if ( 'abandon' === $state['phase'] || 'cleanup' === $state['phase'] ) {
			return false;
		}
		if ( 'rollback' === $state['phase'] ) {
			$state['error'] .= ' ' . $message;
			$state['phase']  = 'abandon';
			// Old files that could not be put back must survive the cleanup.
			$state['keep'] = true;
			return true;
		}
		$state['error'] = $message;
		if ( $state['safety'] && '' === $state['safety_id'] ) {
			Builder::abandon( $state['safety'] );
		}
		$state['phase'] = self::is_harmless( $state ) ? 'abandon' : 'rollback';
		if ( 'rollback' === $state['phase'] ) {
			// The tables, plugins and themes go back in this request: with them in place, the next one might not start.
			try {
				self::rollback( $state, new Clock( 0 ) );
			} catch ( \Throwable $error ) {
				// The next step tries again, and reports it when that fails too.
				unset( $error );
			}
		}
		return true;
	}

	/**
	 * Puts the old files and tables back.
	 *
	 * @param array<string, mixed> $state State.
	 * @param Clock                $clock Budget.
	 * @return bool Whether everything is back.
	 */
	private static function rollback( array &$state, Clock $clock ): bool {
		if ( empty( $state['tables_back'] ) ) {
			if ( $state['load'] ) {
				Swap::back( $state['load'] );
				Swap::views( $state['views'], $state['notes'] );
			}
			foreach ( array_keys( $state['units'] ) as $unit ) {
				self::put_back( $state, $unit );
			}
			self::forget_caches();
			$state['tables_back'] = true;
			$state['back']        = 0;
		}
		if ( $state['replace'] ) {
			foreach ( Lines::read( Storage::root() . '/' . self::replace_list( $state ), $state['back'] ) as $at => list( $path ) ) {
				self::put_back( $state, $path );
				$state['back'] = $at;
				if ( $clock->over() ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Ends maintenance mode and deletes everything that was only needed for the restore.
	 *
	 * @param array<string, mixed> $state State.
	 * @param Clock                $clock Budget.
	 * @return bool Whether everything is gone.
	 */
	private static function clean( array &$state, Clock $clock ): bool {
		Maintenance::stop();
		Archive::release();
		if ( ! empty( $state['keep'] ) ) {
			return true;
		}
		if ( $state['load'] ) {
			Loader::drop( $state['load'] );
		}
		$is_empty = Files::remove( self::stage( $state ), $clock );
		if ( ! $is_empty && $clock->over() ) {
			return false;
		}
		if ( ! $is_empty ) {
			Notes::add( $state['notes'], 'old_files', 'wp-content/' . $state['stage'] );
		}
		Files::remove( Records::folder( $state['id'] ) . '/work' );
		return true;
	}

	/**
	 * Result for the owner.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string
	 */
	public static function message( array $state ): string {
		if ( '' === $state['error'] ) {
			return __( 'The backup was restored.', 'liteforge-site-tools' ) . ' ' . ( $state['load'] ? __( 'You are still signed in with your current password. Everyone else has to sign in again.', 'liteforge-site-tools' ) : '' );
		}
		if ( ! empty( $state['keep'] ) ) {
			/* translators: 1: reason, 2: folder name. */
			return sprintf( __( 'The restore failed, and not everything could be put back: %1$s Restore the newest safety backup in the list, or ask your host for help. The old files are in wp-content/%2$s.', 'liteforge-site-tools' ), $state['error'], $state['stage'] );
		}
		/* translators: %s: reason. */
		return sprintf( $state['undone'] ? __( 'The restore failed. Everything was put back as it was before. Reason: %s', 'liteforge-site-tools' ) : __( 'The restore stopped before anything on the site was changed. Reason: %s', 'liteforge-site-tools' ), $state['error'] );
	}
}
