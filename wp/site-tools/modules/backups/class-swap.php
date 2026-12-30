<?php
/**
 * Puts imported tables in place.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB -- Works on temporary tables, which no WordPress function does. Names pass Sql::name(), values pass Sql::literal() or prepare().

/**
 * Prepares temporary tables for this site and exchanges them with the live ones in a single statement.
 */
final class Swap {

	/** Options that keep their current value: the site's address, and where and how backups are kept. */
	private const KEEP = array( 'siteurl', 'home', 'lfst_backups', 'lfst_backups_dir', 'lfst_backups_exposure', 'lfst_credentials' );

	/**
	 * Temporary table that will become a WordPress table.
	 *
	 * @param array<string, mixed> $load State of Loader.
	 * @param string               $live Name of the live table.
	 * @return string Quoted name, or an empty string when the backup does not hold it.
	 */
	private static function temp( array $load, string $live ): string {
		foreach ( $load['tables'] as $table ) {
			if ( 0 === strcasecmp( $table['live'], $live ) ) {
				return Sql::name( $table['temp'] );
			}
		}
		return '';
	}

	/**
	 * Adapts the imported settings and users to this site. Safe to repeat.
	 *
	 * @param array<string, mixed> $load  State of Loader.
	 * @param string               $old   Table prefix in the backup.
	 * @param int                  $user  Administrator who restores.
	 * @param array<string, mixed> $notes Notes, updated in place.
	 * @return void
	 */
	public static function prepare( array $load, string $old, int $user, array &$notes ): void {
		global $wpdb;
		$new      = Dump::prefix();
		$options  = self::temp( $load, $wpdb->options );
		$users    = self::temp( $load, $wpdb->users );
		$usermeta = self::temp( $load, $wpdb->usermeta );
		if ( '' !== $options ) {
			if ( $old !== $new ) {
				Session::run( $wpdb->prepare( "UPDATE {$options} SET option_name = %s WHERE option_name = %s", "{$new}user_roles", "{$old}user_roles" ) );
			}
			$names = implode( ', ', array_map( static fn( string $name ): string => Sql::literal( $name, 'text' ), self::KEEP ) );
			Session::run( "DELETE FROM {$options} WHERE option_name IN ( {$names}, 'rewrite_rules', '_transient_doing_cron' )" );
			Session::run( "INSERT INTO {$options} ( option_name, option_value, autoload ) SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name IN ( {$names} )" );
			self::keep_active( $options );
		}
		if ( '' === $usermeta ) {
			return;
		}
		if ( $old !== $new && '' !== $old ) {
			Session::run( $wpdb->prepare( "UPDATE {$usermeta} SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE BINARY LEFT( meta_key, %d ) = %s", $new, strlen( $old ) + 1, strlen( $old ), $old ) );
		}
		// Sessions that ended since the backup must not come back to life.
		Session::run( "DELETE FROM {$usermeta} WHERE meta_key = 'session_tokens'" );
		if ( '' !== $users ) {
			self::keep_user( $users, $usermeta, $user, $notes );
		}
	}

	/**
	 * Keeps the plugin that runs the restore active, so it can finish.
	 *
	 * @param string $options Temporary options table.
	 * @return void
	 */
	private static function keep_active( string $options ): void {
		global $wpdb;
		if ( LFST_IN_THEME ) {
			return;
		}
		$own    = plugin_basename( LFST_FILE );
		$stored = Session::rows( "SELECT option_value FROM {$options} WHERE option_name = 'active_plugins'" )[0]['option_value'] ?? '';
		$active = is_serialized( $stored ) ? unserialize( $stored, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Objects are not created.
		$active = is_array( $active ) ? array_values( array_filter( $active, 'is_string' ) ) : array();
		if ( ! in_array( $own, $active, true ) ) {
			$active[] = $own;
			Session::run( "DELETE FROM {$options} WHERE option_name = 'active_plugins'" );
			Session::run( $wpdb->prepare( "INSERT INTO {$options} ( option_name, option_value, autoload ) VALUES ( 'active_plugins', %s, 'on' )", serialize( $active ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- The form in which WordPress stores this option.
		}
	}

	/**
	 * Keeps the current administrator signed in with the current password.
	 *
	 * @param string               $users    Temporary users table.
	 * @param string               $usermeta Temporary usermeta table.
	 * @param int                  $id       Administrator who restores.
	 * @param array<string, mixed> $notes    Notes, updated in place.
	 * @return void
	 */
	private static function keep_user( string $users, string $usermeta, int $id, array &$notes ): void {
		global $wpdb;
		$row = Session::rows( $wpdb->prepare( "SELECT user_login, user_pass, user_nicename, user_email, user_url, user_registered, user_status, display_name FROM {$wpdb->users} WHERE ID = %d", $id ) )[0] ?? null;
		if ( ! $row ) {
			return;
		}
		$login = Sql::literal( $row['user_login'], 'text' );
		$found = (int) ( Session::rows( "SELECT ID FROM {$users} WHERE user_login = {$login}" )[0]['ID'] ?? 0 );
		if ( $found ) {
			Session::run( "UPDATE {$users} SET user_pass = " . Sql::literal( $row['user_pass'], 'text' ) . " WHERE ID = {$found}" );
		} else {
			Session::run( "INSERT INTO {$users} ( " . implode( ', ', array_keys( $row ) ) . ' ) VALUES ( ' . implode( ', ', array_map( static fn( ?string $value ): string => Sql::literal( $value, 'text' ), $row ) ) . ' )' );
			$found = (int) Session::rows( "SELECT ID FROM {$users} WHERE user_login = {$login}" )[0]['ID'];
			Session::run( "DELETE FROM {$usermeta} WHERE user_id = {$found}" );
			self::set_meta( $usermeta, $found, 'nickname', $row['display_name'] );
			Notes::add( $notes, 'account' );
		}
		$key    = Dump::prefix() . 'capabilities';
		$stored = Session::rows( $wpdb->prepare( "SELECT meta_value FROM {$usermeta} WHERE user_id = %d AND meta_key = %s", $found, $key ) )[0]['meta_value'] ?? '';
		$roles  = is_serialized( $stored ) ? unserialize( $stored, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Objects are not created.
		$roles  = is_array( $roles ) ? array_filter( $roles, 'is_bool' ) : array();
		if ( empty( $roles['administrator'] ) ) {
			$roles['administrator'] = true;
			self::set_meta( $usermeta, $found, $key, serialize( $roles ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- The form in which WordPress stores roles.
			self::set_meta( $usermeta, $found, Dump::prefix() . 'user_level', '10' );
		}
		$tokens = Session::rows( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $id ) )[0]['meta_value'] ?? '';
		if ( '' !== $tokens ) {
			self::set_meta( $usermeta, $found, 'session_tokens', $tokens );
		}
	}

	/**
	 * Replaces one entry of a temporary usermeta table.
	 *
	 * @param string $usermeta Temporary usermeta table.
	 * @param int    $user     User.
	 * @param string $key      Key.
	 * @param string $value    Value.
	 * @return void
	 */
	private static function set_meta( string $usermeta, int $user, string $key, string $value ): void {
		$key = Sql::literal( $key, 'text' );
		Session::run( "DELETE FROM {$usermeta} WHERE user_id = {$user} AND meta_key = {$key}" );
		Session::run( "INSERT INTO {$usermeta} ( user_id, meta_key, meta_value ) VALUES ( {$user}, {$key}, " . Sql::literal( $value, 'text' ) . ' )' );
	}

	/**
	 * Names of all tables, in lowercase.
	 *
	 * @return array<string, bool>
	 */
	private static function existing(): array {
		$names = array();
		foreach ( Session::rows( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" ) as $row ) {
			$names[ strtolower( (string) reset( $row ) ) ] = true;
		}
		return $names;
	}

	/**
	 * Puts the new tables in place and sets the old ones aside, all at once.
	 *
	 * @param array<string, mixed> $load State of Loader.
	 * @return void
	 */
	public static function forward( array $load ): void {
		$names = self::existing();
		$moves = array();
		foreach ( $load['tables'] as $table ) {
			if ( isset( $names[ strtolower( $table['live'] ) ] ) ) {
				$moves[] = Sql::name( $table['live'] ) . ' TO ' . Sql::name( $table['old'] );
			}
			$moves[] = Sql::name( $table['temp'] ) . ' TO ' . Sql::name( $table['live'] );
		}
		if ( $moves ) {
			Session::run( 'RENAME TABLE ' . implode( ', ', $moves ) );
		}
	}

	/**
	 * Undoes forward(). Does nothing when it never ran.
	 *
	 * @param array<string, mixed> $load State of Loader.
	 * @return void
	 */
	public static function back( array $load ): void {
		$names = self::existing();
		$moves = array();
		foreach ( $load['tables'] as $table ) {
			if ( isset( $names[ $table['temp'] ] ) ) {
				// Tables move all together, so one that is still waiting means that none has moved.
				return;
			}
			if ( isset( $names[ strtolower( $table['live'] ) ] ) ) {
				$moves[] = Sql::name( $table['live'] ) . ' TO ' . Sql::name( $table['temp'] );
			}
			if ( isset( $names[ $table['old'] ] ) ) {
				$moves[] = Sql::name( $table['old'] ) . ' TO ' . Sql::name( $table['live'] );
			}
		}
		if ( $moves ) {
			Session::run( 'RENAME TABLE ' . implode( ', ', $moves ) );
		}
	}

	/**
	 * Replaces views. A view that cannot be made is reported and does not stop the restore.
	 *
	 * @param array<int, array{name: string, sql: string}> $views Views from a backup that this site made and signed.
	 * @param array<string, mixed>                         $notes Notes, updated in place.
	 * @return void
	 */
	public static function views( array $views, array &$notes ): void {
		// A view can use another view, so the ones that fail are tried again after the others.
		for ( $round = 0; $views && $round < 5; $round++ ) {
			foreach ( $views as $i => $view ) {
				try {
					$name = Sql::name( $view['name'] );
					Session::run( "CREATE OR REPLACE SQL SECURITY INVOKER VIEW {$name} AS {$view['sql']}" );
					unset( $views[ $i ] );
				} catch ( Problem $problem ) {
					continue;
				}
			}
		}
		foreach ( $views as $view ) {
			Notes::add( $notes, 'view_skip', $view['name'] );
		}
	}
}
