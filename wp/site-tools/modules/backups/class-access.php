<?php
/**
 * Who may do what.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Permission checks. A backup holds every secret of the site, so only full administrators may use them.
 */
final class Access {

	/**
	 * Whether the current user may make, download and delete backups.
	 *
	 * @return bool
	 */
	public static function manage(): bool {
		if ( is_multisite() ) {
			return is_super_admin() && is_main_site();
		}
		return current_user_can( 'manage_options' ) && current_user_can( 'export' );
	}

	/**
	 * Whether the current user may restore, before looking at what is restored.
	 *
	 * The update_core capability is read from the role, because WordPress refuses it to everyone when file changes are
	 * switched off, and the database can still be restored then.
	 *
	 * @return bool
	 */
	public static function restore(): bool {
		return self::manage() && ( is_super_admin() || ! empty( wp_get_current_user()->allcaps['update_core'] ) );
	}

	/**
	 * Why a part cannot be restored here.
	 *
	 * @param string $part Part identifier.
	 * @return string Empty when it can.
	 */
	public static function blocked( string $part ): string {
		if ( is_multisite() ) {
			return __( 'Restoring is not supported on a WordPress network, because one restore would change every site in it. Download the backup and ask your host or developer to restore it.', 'liteforge-site-tools' );
		}
		if ( in_array( $part, array( 'database', 'uploads', 'library' ), true ) ) {
			return '';
		}
		if ( ! wp_is_file_mod_allowed( 'lfst_restore' ) ) {
			return __( 'This site does not allow file changes (DISALLOW_FILE_MODS in wp-config.php), so its code cannot be replaced.', 'liteforge-site-tools' );
		}
		if ( ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' ) || ! current_user_can( 'update_core' ) ) {
			return __( 'Your account may not update plugins, themes and WordPress, so it may not replace them either.', 'liteforge-site-tools' );
		}
		return '';
	}
}
