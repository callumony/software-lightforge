<?php
/**
 * Database tables.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own tables.

/**
 * Own tables keep the library out of REST listings, feeds, search, sitemaps and the media library, which all read posts.
 */
final class Tables {

	private const VERSION = '1';
	private const OPTION  = 'lfst_library_db';

	/**
	 * Table of items.
	 *
	 * @return string
	 */
	public static function items(): string {
		return $GLOBALS['wpdb']->prefix . 'lfst_library_items';
	}

	/**
	 * Table of files.
	 *
	 * @return string
	 */
	public static function files(): string {
		return $GLOBALS['wpdb']->prefix . 'lfst_library_files';
	}

	/**
	 * Table of what each person has opened and finished.
	 *
	 * @return string
	 */
	public static function progress(): string {
		return $GLOBALS['wpdb']->prefix . 'lfst_library_progress';
	}

	/**
	 * Creates the tables when they are missing.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::VERSION === get_option( self::OPTION ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate  = $wpdb->get_charset_collate();
		$items    = self::items();
		$files    = self::files();
		$progress = self::progress();
		dbDelta(
			array(
				"CREATE TABLE {$items} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				title varchar(200) NOT NULL,
				description text NOT NULL,
				category varchar(100) NOT NULL DEFAULT '',
				kind varchar(20) NOT NULL DEFAULT 'empty',
				files int(10) unsigned NOT NULL DEFAULT 0,
				lessons int(10) unsigned NOT NULL DEFAULT 0,
				bytes bigint(20) unsigned NOT NULL DEFAULT 0,
				cover varchar(32) NOT NULL DEFAULT '',
				cover_type varchar(20) NOT NULL DEFAULT '',
				scripts tinyint(1) unsigned NOT NULL DEFAULT 0,
				dirty tinyint(1) unsigned NOT NULL DEFAULT 0,
				trashed varchar(32) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created int(10) unsigned NOT NULL,
				updated int(10) unsigned NOT NULL,
				PRIMARY KEY  (id),
				KEY trashed (trashed)
				) {$collate};",
				"CREATE TABLE {$files} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				item_id bigint(20) unsigned NOT NULL,
				path varchar(500) NOT NULL,
				path_key varchar(64) NOT NULL,
				stored varchar(32) NOT NULL,
				bytes bigint(20) unsigned NOT NULL DEFAULT 0,
				crc varchar(8) NOT NULL,
				extra tinyint(1) unsigned NOT NULL DEFAULT 0,
				trashed varchar(32) NOT NULL DEFAULT '',
				created int(10) unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY item_path (item_id,path_key),
				KEY trashed (trashed)
				) {$collate};",
				"CREATE TABLE {$progress} (
				user_id bigint(20) unsigned NOT NULL,
				file_id bigint(20) unsigned NOT NULL,
				item_id bigint(20) unsigned NOT NULL,
				done int(10) unsigned NOT NULL DEFAULT 0,
				seen int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (user_id,file_id),
				KEY item_id (item_id)
				) {$collate};",
			)
		);
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $progress ) ) ) === $progress ) {
			update_option( self::OPTION, self::VERSION, true );
		}
	}

	/**
	 * Deletes the tables together with their site on a network.
	 *
	 * @param string[] $tables Tables to drop.
	 * @return string[]
	 */
	public static function drop( $tables ): array {
		return array_merge( (array) $tables, array( self::items(), self::files(), self::progress() ) );
	}
}
