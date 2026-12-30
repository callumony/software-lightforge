<?php
/**
 * Plugins and themes.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Works only with direct file access, checked by Files::available().

/**
 * Moves the files of a plugin or theme into the bin before WordPress would delete them.
 *
 * States: "moving" into the bin, "restoring" out of it, "uninstalling" while a plugin's own uninstall routine runs from
 * its original place, and "purging" once its files are being deleted for good.
 */
final class Packages implements Kind {

	/**
	 * Plugins whose uninstall routine must not run in this request, because they were moved to the bin.
	 *
	 * @var array<string, true>
	 */
	private static array $hidden = array();

	/**
	 * Plugins whose uninstall routine has already run in this request.
	 *
	 * @var array<string, true>
	 */
	private static array $uninstalled = array();

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		// The first thing delete_plugins() and delete_theme() do. Moving the files here comes before any uninstall routine.
		add_filter( 'request_filesystem_credentials', array( self::class, 'before_delete' ), 1 );
		// WP-CLI deletes plugins itself and only fires these.
		add_action( 'delete_plugin', array( self::class, 'delete_plugin' ), 1 );
		add_action( 'pre_uninstall_plugin', array( self::class, 'note_uninstall' ), 1 );
		add_filter( 'option_uninstall_plugins', array( self::class, 'hide_uninstall' ) );
	}

	/**
	 * Moves plugins or a theme to the bin when WordPress starts deleting them.
	 *
	 * @param mixed $credentials File access credentials, passed through.
	 * @return mixed
	 */
	public static function before_delete( $credentials ) {
		foreach ( debug_backtrace( 0, 8 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- The filter does not say which function called it or for what.
			if ( 'delete_plugins' === $frame['function'] && ! isset( $frame['class'] ) ) {
				foreach ( (array) ( $frame['args'][0] ?? array() ) as $file ) {
					if ( self::collect( 'plugin', (string) $file ) || ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
						self::$hidden[ plugin_basename( (string) $file ) ] = true;
					}
				}
				break;
			}
			if ( 'delete_theme' === $frame['function'] && ! isset( $frame['class'] ) ) {
				self::collect( 'theme', (string) ( $frame['args'][0] ?? '' ) );
				break;
			}
		}
		return $credentials;
	}

	/**
	 * Moves a plugin to the bin when WP-CLI is about to delete it. In wp-admin the files have moved by now.
	 *
	 * @param string $file Plugin file relative to the plugins directory.
	 * @return void
	 */
	public static function delete_plugin( $file ): void {
		Bin::$paused = false;
		if ( isset( self::$hidden[ $file ] ) ) {
			unset( self::$hidden[ $file ] );
			return;
		}
		$path = self::base( 'plugin' ) . '/' . self::folder( (string) $file );
		if ( self::collect( 'plugin', (string) $file ) && defined( 'WP_CLI' ) && WP_CLI && 'Windows' === PHP_OS_FAMILY ) {
			// Its delete command on Windows fails when there is nothing left to delete.
			str_contains( $file, '/' ) ? @mkdir( $path ) : @touch( $path );
		}
	}

	/**
	 * Notes that a plugin is removing its own data, and lets it delete for good until delete_plugin() is called.
	 *
	 * @param string $file Plugin file.
	 * @return void
	 */
	public static function note_uninstall( $file ): void {
		self::$uninstalled[ plugin_basename( $file ) ] = true;
		Bin::$paused                                   = true;
	}

	/**
	 * Hides uninstall callbacks of plugins that were just moved, because their code is no longer there to run.
	 *
	 * @param mixed $plugins Option value.
	 * @return mixed
	 */
	public static function hide_uninstall( $plugins ) {
		return is_array( $plugins ) ? array_diff_key( $plugins, self::$hidden ) : $plugins;
	}

	/**
	 * Puts a plugin or theme in the bin, or stops the deletion.
	 *
	 * @param string $type Either plugin or theme.
	 * @param string $id   Plugin file or theme directory.
	 * @return bool Whether something was moved.
	 */
	private static function collect( string $type, string $id ): bool {
		if ( ! Trash::settings()['packages'] || ! Bin::collects( 'package', $type, $id ) ) {
			return false;
		}
		$result = self::store( $type, $id );
		if ( is_wp_error( $result ) ) {
			// phpcs:disable WordPress.Security.NonceVerification -- Only echoes identifiers the screen needs to show the error.
			Bin::stop(
				$result->get_error_message(),
				array(
					'delete' => $type,
					'slug'   => sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) ),
					'plugin' => sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ),
				)
			);
			// phpcs:enable
		}
		return $result;
	}

	/**
	 * Directory that holds plugins or themes.
	 *
	 * @param string $type Either plugin or theme.
	 * @return string
	 */
	private static function base( string $type ): string {
		return untrailingslashit( wp_normalize_path( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root() ) );
	}

	/**
	 * Part of a plugin file that is moved: its directory, or the file when it has none.
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	private static function folder( string $file ): string {
		return str_contains( $file, '/' ) ? dirname( $file ) : $file;
	}

	/**
	 * Moves files to the bin and records them.
	 *
	 * @param string $type Either plugin or theme.
	 * @param string $id   Plugin file or theme directory.
	 * @return bool|\WP_Error False when there is nothing to move.
	 */
	private static function store( string $type, string $id ) {
		$path   = 'plugin' === $type ? self::folder( $id ) : $id;
		$source = self::base( $type ) . '/' . $path;
		clearstatcache();
		if ( ! file_exists( $source ) && ! is_link( $source ) ) {
			return false;
		}
		if ( ! Files::is_plain( $path, 3 ) || ! Files::contains( self::base( $type ), $source ) ) {
			/* translators: %s: directory path. */
			return new \WP_Error( 'lfst_linked', sprintf( __( 'Nothing was deleted, because %s is a link to another place or has an unusual name. Remove it with your host’s file manager.', 'liteforge-site-tools' ), $source ) );
		}
		$available = Files::available( dirname( $source ) );
		if ( is_wp_error( $available ) ) {
			return $available;
		}
		$token = bin2hex( random_bytes( 16 ) );
		$slot  = Files::slot( $token );
		if ( 'plugin' === $type ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$header    = get_plugin_data( self::base( 'plugin' ) . '/' . $id, false, false );
			$callbacks = (array) get_option( 'uninstall_plugins' );
			$routine   = file_exists( self::base( 'plugin' ) . '/' . dirname( $id ) . '/uninstall.php' ) || isset( $callbacks[ $id ] );
		} else {
			$theme   = wp_get_theme( $id );
			$header  = array(
				'Name'    => $theme->get( 'Name' ),
				'Version' => $theme->get( 'Version' ),
			);
			$routine = false;
		}
		$data   = array(
			'file'        => $id,
			'path'        => $path,
			'token'       => $token,
			'version'     => (string) $header['Version'],
			'uninstall'   => $routine && ! isset( self::$uninstalled[ $id ] ),
			'uninstalled' => isset( self::$uninstalled[ $id ] ),
		);
		$name   = (string) $header['Name'];
		$record = Store::add( 'package', $type, $id, '' === $name ? $path : $name, $data, 'moving', Files::size( $source ) );
		if ( ! $record ) {
			return new \WP_Error( 'lfst_not_stored', __( 'This was not deleted, because it could not be recorded in the trash. Check that the database accepts changes, then try again.', 'liteforge-site-tools' ) );
		}
		if ( ! @mkdir( $slot, 0700 ) || ! Files::move( $source, "{$slot}/item" ) ) {
			Files::remove( $slot, Files::root() );
			Store::delete( $record );
			/* translators: %s: directory path. */
			return new \WP_Error( 'lfst_not_moved', sprintf( __( 'Nothing was deleted, because %s could not be moved to the trash. Check that the web server owns that folder and that no file in it is open.', 'liteforge-site-tools' ), $source ) );
		}
		self::move_languages( $type, $path, $slot, true );
		Files::disarm( "{$slot}/item", $token );
		Store::claim( $record, 'moving', 'ready' );
		return true;
	}

	/**
	 * Moves language files WordPress downloaded for a plugin or theme, which it would otherwise delete.
	 *
	 * @param string $type Either plugin or theme.
	 * @param string $path Plugin or theme directory.
	 * @param string $slot Folder in the bin.
	 * @param bool   $away True to the bin, false back again. Files that exist again are not replaced.
	 * @return void
	 */
	private static function move_languages( string $type, string $path, string $slot, bool $away ): void {
		$slug    = 'hello.php' === $path ? 'hello-dolly' : $path;
		$folder  = "{$slot}/languages";
		$live    = WP_LANG_DIR . "/{$type}s";
		$pattern = '/^' . preg_quote( $slug, '/' ) . '-[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?(-[0-9a-f]{32})?\.(po|mo|l10n\.php|json)(\.off)?$/D';
		$from    = $away ? $live : $folder;
		foreach ( is_dir( $from ) ? scandir( $from ) : array() as $name ) {
			if ( ! preg_match( $pattern, $name ) || ! Files::contains( $from, "{$from}/{$name}" ) ) {
				continue;
			}
			if ( $away ) {
				wp_mkdir_p( $folder );
				Files::move( "{$live}/{$name}", "{$folder}/{$name}.off" );
			} elseif ( is_dir( $live ) ) {
				Files::move( "{$folder}/{$name}", $live . '/' . preg_replace( '/\.off$/D', '', $name ) );
			}
		}
	}

	/**
	 * Checks a stored record and works out its paths. Records are not trusted, because they decide what is moved or deleted.
	 *
	 * @param object $item Record.
	 * @return array{slot: string, stored: string, live: string, file: string}|\WP_Error
	 */
	private static function paths( object $item ) {
		$file = $item->data['file'] ?? '';
		$path = $item->data['path'] ?? '';
		$slot = Files::slot( $item->data['token'] ?? '' );
		if ( ! in_array( $item->type, array( 'plugin', 'theme' ), true ) || '' === $slot || ! Files::is_plain( $path, 3 ) || ! Files::is_plain( $file, 4 ) || ( 'plugin' === $item->type ? self::folder( $file ) : $file ) !== $path ) {
			return new \WP_Error( 'lfst_damaged', __( 'The saved record is damaged, so nothing was changed.', 'liteforge-site-tools' ) );
		}
		return array(
			'slot'   => $slot,
			'stored' => "{$slot}/item",
			'live'   => self::base( $item->type ) . '/' . $path,
			'file'   => $file,
		);
	}

	/**
	 * First path like the original that nothing uses.
	 *
	 * @param string $live Original path.
	 * @return string
	 */
	private static function free_path( string $live ): string {
		$is_file = str_ends_with( $live, '.php' );
		$stem    = $is_file ? substr( $live, 0, -4 ) : $live;
		$end     = $is_file ? '.php' : '';
		clearstatcache();
		for ( $n = 1, $try = $live; file_exists( $try ) || is_link( $try ); $n++ ) {
			$try = $stem . '-restored' . ( $n > 1 ? "-{$n}" : '' ) . $end;
		}
		return $try;
	}

	/**
	 * Whether the current user may act on plugins or themes.
	 *
	 * @param string $type   Either plugin or theme.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public static function can_type( string $type, string $action = 'delete' ): bool {
		// Restoring puts code on the site, so it needs the same right as installing. Both map to super admins on a network.
		return current_user_can( "delete_{$type}s" ) && ( 'delete' === $action || current_user_can( "install_{$type}s" ) );
	}

	/**
	 * Whether the current user may act on a plugin or theme.
	 *
	 * @param object $item   Record.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public function can( object $item, string $action ): bool {
		return in_array( $item->type, array( 'plugin', 'theme' ), true ) && self::can_type( $item->type, $action );
	}

	/**
	 * Readable name of a type.
	 *
	 * @param string $type Either plugin or theme.
	 * @return string
	 */
	public static function type_label( string $type ): string {
		return 'plugin' === $type ? __( 'Plugin', 'liteforge-site-tools' ) : __( 'Theme', 'liteforge-site-tools' );
	}

	/**
	 * List details of a plugin or theme.
	 *
	 * @param object $item Record.
	 * @return array{name: string, typeLabel: string, user: int|null, size: int|null}
	 */
	public function describe( object $item ): array {
		return array(
			'name'      => trim( $item->label . ' ' . ( $item->data['version'] ?? '' ) ),
			'typeLabel' => self::type_label( $item->type ),
			'user'      => $item->user_id,
			'size'      => $item->size,
		);
	}

	/**
	 * Differences a restored plugin or theme would have.
	 *
	 * @param object $item Record.
	 * @return string[]|\WP_Error
	 */
	public function conflicts( object $item ) {
		$paths = self::paths( $item );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}
		if ( ! Files::contains( $paths['slot'], $paths['stored'] ) ) {
			return new \WP_Error( 'lfst_files_gone', __( 'Its files are no longer in the trash folder, so it cannot be restored. Install it again instead.', 'liteforge-site-tools' ) );
		}
		$out  = array();
		$free = self::free_path( $paths['live'] );
		if ( $free !== $paths['live'] ) {
			/* translators: 1: folder name, 2: new folder name. */
			$out[] = sprintf( __( '“%1$s” is installed again. This copy will be put beside it as “%2$s”, and the installed one is not touched. Do not run both at once.', 'liteforge-site-tools' ), basename( $paths['live'] ), basename( $free ) );
		}
		if ( ! empty( $item->data['uninstalled'] ) ) {
			$out[] = __( 'Its saved data was removed before it was deleted. Only its files come back.', 'liteforge-site-tools' );
		}
		return $out;
	}

	/**
	 * Puts files back. The plugin or theme stays inactive.
	 *
	 * @param object $item Record.
	 * @return true|\WP_Error
	 */
	public function restore( object $item ) {
		$paths = self::paths( $item );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}
		$available = Files::available( dirname( $paths['live'] ) );
		if ( is_wp_error( $available ) ) {
			return $available;
		}
		$live = self::free_path( $paths['live'] );
		if ( ! Store::claim( $item->id, 'ready', 'restoring' ) ) {
			return Bin::busy();
		}
		if ( 'plugin' === $item->type ) {
			self::forget_active( substr( $live, strlen( self::base( 'plugin' ) ) + 1 ) );
		}
		Store::set_data( $item->id, array( 'target' => basename( $live ) ) + $item->data );
		if ( ! self::put_back( $item, $paths, $live ) ) {
			Files::disarm( $paths['stored'], $item->data['token'] );
			Store::claim( $item->id, 'restoring', 'ready' );
			/* translators: %s: directory path. */
			return new \WP_Error( 'lfst_not_moved', sprintf( __( 'Its files could not be moved back to %s. It is still in the trash. Check that the web server can write to that folder.', 'liteforge-site-tools' ), dirname( $live ) ) );
		}
		self::move_languages( $item->type, $item->data['path'], $paths['slot'], false );
		Store::delete( $item->id );
		Files::remove( $paths['slot'], Files::root() );
		self::refresh();
		return true;
	}

	/**
	 * Moves files from the bin to a free path.
	 *
	 * @param object                $item  Record.
	 * @param array<string, string> $paths Result of paths().
	 * @param string                $live  Destination.
	 * @return bool
	 */
	private static function put_back( object $item, array $paths, string $live ): bool {
		return Files::contains( Files::root(), $paths['slot'] )
			&& Files::contains( $paths['slot'], $paths['stored'] )
			&& Files::rearm( $paths['stored'], $item->data['token'] )
			&& wp_mkdir_p( dirname( $live ) )
			&& Files::move( $paths['stored'], $live );
	}

	/**
	 * Takes a plugin off every list of active plugins. WordPress leaves deleted plugins there, and would load one again
	 * as soon as its files are back.
	 *
	 * @param string $path Plugin directory or file.
	 * @return void
	 */
	private static function forget_active( string $path ): void {
		$keep = static fn( string $file ): bool => $file !== $path && ! str_starts_with( $file, $path . '/' );
		$tidy = static function ( $plugins ) use ( $keep ): ?array {
			$left = array_filter( (array) $plugins, static fn( $file ): bool => is_string( $file ) && $keep( $file ) );
			return count( $left ) < count( (array) $plugins ) ? array_values( $left ) : null;
		};
		if ( ! is_multisite() ) {
			$left = $tidy( get_option( 'active_plugins', array() ) );
			if ( null !== $left ) {
				update_option( 'active_plugins', $left );
			}
			return;
		}
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		update_site_option( 'active_sitewide_plugins', array_filter( $network, $keep, ARRAY_FILTER_USE_KEY ) );
		foreach ( get_sites(
			array(
				'number' => 0,
				'fields' => 'ids',
			)
		) as $site ) {
			$left = $tidy( get_blog_option( $site, 'active_plugins', array() ) );
			if ( null !== $left ) {
				update_blog_option( $site, 'active_plugins', $left );
			}
		}
	}

	/**
	 * Clears lists of installed plugins and themes.
	 *
	 * @return void
	 */
	private static function refresh(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_clean_plugins_cache( false );
		wp_clean_themes_cache( false );
	}

	/**
	 * What deleting a plugin or theme removes and leaves.
	 *
	 * @param object $item Record.
	 * @return array{removes: string[], keeps: string[], uninstall: bool}
	 */
	public function preview( object $item ): array {
		$paths     = self::paths( $item );
		$removes   = array( sprintf( /* translators: %s: size, for example 3 MB. */ __( 'Its files (%s)', 'liteforge-site-tools' ), size_format( (int) $item->size ) ) );
		$keeps     = array();
		$installed = ! is_wp_error( $paths ) && file_exists( $paths['live'] );
		$uninstall = false;
		if ( 'theme' === $item->type ) {
			$option = 'theme_mods_' . $item->object_id;
			if ( false !== get_option( $option ) ) {
				if ( $installed ) {
					$keeps[] = __( 'Its settings, because this theme is installed again', 'liteforge-site-tools' );
				} else {
					$removes[] = __( 'Its Customizer settings', 'liteforge-site-tools' );
				}
			}
			$keeps[] = __( 'Templates, menus and pages made while it was active', 'liteforge-site-tools' );
		} elseif ( $installed ) {
			$keeps[] = __( 'Its saved data, because this plugin is installed again', 'liteforge-site-tools' );
		} elseif ( ! empty( $item->data['uninstalled'] ) ) {
			$keeps[] = __( 'Nothing it knows of. It removed its own data when it was uninstalled.', 'liteforge-site-tools' );
		} elseif ( ! empty( $item->data['uninstall'] ) ) {
			$uninstall = true;
			$keeps[]   = __( 'Its settings and content in the database, unless you choose to remove them', 'liteforge-site-tools' );
		} else {
			$keeps[] = __( 'Any settings and content it saved. This plugin has no way to remove them.', 'liteforge-site-tools' );
		}
		return compact( 'removes', 'keeps', 'uninstall' );
	}

	/**
	 * Permanently deletes a plugin or theme.
	 *
	 * @param object $item      Record.
	 * @param bool   $uninstall Whether to run the plugin's own uninstall routine first.
	 * @return true|\WP_Error
	 */
	public function purge( object $item, bool $uninstall = false ) {
		$paths = self::paths( $item );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}
		if ( $uninstall ) {
			$done = self::uninstall( $item, $paths );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		} elseif ( ! Store::claim( $item->id, 'ready', 'purging' ) ) {
			return Bin::busy();
		}
		return self::finish( $item, $paths );
	}

	/**
	 * Deletes the files and record of an item that is being purged.
	 *
	 * @param object                $item  Record.
	 * @param array<string, string> $paths Result of paths().
	 * @return true|\WP_Error
	 */
	private static function finish( object $item, array $paths ) {
		if ( ! Files::remove( $paths['slot'], Files::root() ) ) {
			/* translators: %s: directory path. */
			return new \WP_Error( 'lfst_files_left', sprintf( __( 'Some files in %s could not be deleted. This will be tried again automatically. If it keeps failing, delete the folder with your host’s file manager.', 'liteforge-site-tools' ), $paths['slot'] ) );
		}
		clearstatcache();
		if ( ! file_exists( $paths['live'] ) ) {
			if ( 'theme' === $item->type ) {
				delete_option( 'theme_mods_' . $item->object_id );
			} else {
				$callbacks = get_option( 'uninstall_plugins' );
				if ( is_array( $callbacks ) && isset( $callbacks[ $paths['file'] ] ) ) {
					unset( $callbacks[ $paths['file'] ] );
					update_option( 'uninstall_plugins', $callbacks );
				}
			}
		}
		Store::delete( $item->id );
		return true;
	}

	/**
	 * Runs a plugin's own uninstall routine. It has to run from the plugins directory, so the files go back for that long.
	 *
	 * @param object                $item  Record.
	 * @param array<string, string> $paths Result of paths().
	 * @return true|\WP_Error On success the item is ready for finish().
	 */
	private static function uninstall( object $item, array $paths ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		clearstatcache();
		if ( 'plugin' !== $item->type || empty( $item->data['uninstall'] ) || file_exists( $paths['live'] ) ) {
			return new \WP_Error( 'lfst_no_uninstall', __( 'Nothing was deleted, because the data of this plugin cannot be removed now. Delete it without that choice, or uninstall the copy that is installed.', 'liteforge-site-tools' ) );
		}
		if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return new \WP_Error( 'lfst_one_at_a_time', __( 'The data of only one plugin can be removed at a time. Delete the others again.', 'liteforge-site-tools' ) );
		}
		$available = Files::available( dirname( $paths['live'] ) );
		if ( is_wp_error( $available ) ) {
			return $available;
		}
		if ( ! Store::claim( $item->id, 'ready', 'uninstalling' ) ) {
			return Bin::busy();
		}
		self::forget_active( $item->data['path'] );
		$back  = static function () use ( $item ): void {
			$now = Store::get( $item->id );
			if ( $now && 'uninstalling' === $now->state ) {
				self::recover( $now );
			}
		};
		$error = null;
		if ( ! self::put_back( $item, $paths, $paths['live'] ) ) {
			$back();
			return new \WP_Error( 'lfst_not_moved', __( 'Nothing was deleted, because the plugin could not be put back to run its uninstall routine. It is still in the trash.', 'liteforge-site-tools' ) );
		}
		// Also covers a routine that ends the request or fails so badly that PHP stops.
		register_shutdown_function( $back );
		try {
			uninstall_plugin( $paths['file'] );
		} catch ( \Throwable $thrown ) {
			$error = $thrown->getMessage();
		}
		Bin::$paused = false;
		if ( null !== $error ) {
			$back();
			/* translators: %s: error message from the plugin. */
			return new \WP_Error( 'lfst_uninstall_failed', sprintf( __( 'The plugin’s uninstall routine stopped with an error: %s. Some of its data may be gone. Its files are still in the trash.', 'liteforge-site-tools' ), $error ) );
		}
		if ( ! Files::move( $paths['live'], $paths['stored'] ) || ! Store::claim( $item->id, 'uninstalling', 'purging' ) ) {
			return new \WP_Error( 'lfst_files_left', __( 'The plugin removed its data, but its files could not be deleted. It is in the plugins list, switched off. Delete it there.', 'liteforge-site-tools' ) );
		}
		return true;
	}

	/**
	 * Settles a record after an interrupted request, so the item is either whole in the bin or whole where it was.
	 *
	 * @param object $item Record.
	 * @return void
	 */
	public static function recover( object $item ): void {
		$paths = self::paths( $item );
		if ( is_wp_error( $paths ) ) {
			return;
		}
		if ( 'purging' === $item->state ) {
			self::finish( $item, $paths );
			return;
		}
		$live = $paths['live'];
		if ( 'restoring' === $item->state && Files::is_plain( $item->data['target'] ?? '' ) ) {
			$live = dirname( $live ) . '/' . $item->data['target'];
		}
		Files::settle( ...( 'restoring' === $item->state ? array( $paths['stored'], $live ) : array( $live, $paths['stored'] ) ) );
		clearstatcache();
		$stored = Files::contains( $paths['slot'], $paths['stored'] );
		if ( ! $stored && 'uninstalling' === $item->state && file_exists( $live ) && Files::contains( self::base( $item->type ), $live ) ) {
			$stored = Files::move( $live, $paths['stored'] );
		}
		if ( ! $stored && file_exists( $live ) ) {
			// Its files are where they belong, so the copy in the bin has nothing left to offer.
			self::move_languages( $item->type, $item->data['path'], $paths['slot'], false );
			Files::remove( $paths['slot'], Files::root() );
			Store::delete( $item->id );
		} else {
			Files::disarm( $paths['stored'], $item->data['token'] );
			Store::claim( $item->id, $item->state, 'ready' );
		}
		self::refresh();
	}
}
