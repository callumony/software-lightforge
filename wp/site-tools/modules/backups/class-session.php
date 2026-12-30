<?php
/**
 * Database connection settings for exact copies.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Copies whole tables, which no WordPress function does. Names come from the database and pass Sql::name(), values pass Sql::literal().

/**
 * Changes the connection while a step runs, so that no value is altered on the way, and puts it back afterwards.
 */
final class Session {

	private const NAMES = array( 'sql_mode', 'time_zone', 'foreign_key_checks', 'unique_checks', 'sql_quote_show_create' );

	/**
	 * Values to put back, or null while the connection is unchanged.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $before = null;

	/**
	 * Prepares the connection.
	 *
	 * Allows zero dates and an ID of 0, reads times without conversion and reads every character.
	 *
	 * @return void
	 */
	public static function open(): void {
		global $wpdb;
		if ( null !== self::$before ) {
			return;
		}
		$fields       = implode( ', ', array_map( static fn( string $name ): string => "@@SESSION.{$name} AS {$name}", self::NAMES ) );
		self::$before = (array) $wpdb->get_row( "SELECT {$fields}", ARRAY_A );
		$wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,ALLOW_INVALID_DATES', time_zone = '+00:00', foreign_key_checks = 0, unique_checks = 0, sql_quote_show_create = 1" );
		if ( str_contains( strtolower( (string) $wpdb->db_server_info() ), 'mariadb' ) ) {
			// Large values arrive in pieces, and half a JSON text is not valid JSON.
			$wpdb->query( 'SET SESSION check_constraint_checks = 0' );
		}
		$wpdb->set_charset( $wpdb->dbh, 'utf8mb4', '' );
	}

	/**
	 * Puts the connection back.
	 *
	 * @return void
	 */
	public static function close(): void {
		global $wpdb;
		if ( null === self::$before ) {
			return;
		}
		$set = array();
		foreach ( self::$before as $name => $value ) {
			$set[] = in_array( $name, array( 'sql_mode', 'time_zone' ), true ) ? $wpdb->prepare( "{$name} = %s", $value ) : "{$name} = " . (int) $value;
		}
		self::$before = null;
		if ( $set ) {
			$wpdb->query( 'SET SESSION ' . implode( ', ', $set ) );
		}
		if ( str_contains( strtolower( (string) $wpdb->db_server_info() ), 'mariadb' ) ) {
			$wpdb->query( 'SET SESSION check_constraint_checks = 1' );
		}
		$wpdb->set_charset( $wpdb->dbh );
	}

	/**
	 * Runs a statement and stops on an error.
	 *
	 * @param string $sql Statement.
	 * @return int Rows changed.
	 * @throws Problem When the database refuses it.
	 */
	public static function run( string $sql ): int {
		global $wpdb;
		$shown  = $wpdb->suppress_errors();
		$result = $wpdb->query( $sql );
		$wpdb->suppress_errors( $shown );
		self::forget();
		if ( false === $result ) {
			/* translators: %s: error message from the database. */
			throw new Problem( sprintf( __( 'The database reported an error: %s', 'liteforge-site-tools' ), mb_substr( wp_check_invalid_utf8( (string) $wpdb->last_error, true ), 0, 300 ) ), 'lfst_backup_database' );
		}
		return (int) $result;
	}

	/**
	 * Reads rows and stops on an error, so a failed query is never mistaken for an empty table.
	 *
	 * @param string $sql Query.
	 * @return array<int, array<string, string|null>>
	 * @throws Problem When the database refuses it.
	 */
	public static function rows( string $sql ): array {
		global $wpdb;
		$shown = $wpdb->suppress_errors();
		$rows  = $wpdb->get_results( $sql, ARRAY_A );
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $shown );
		$wpdb->flush();
		self::forget();
		if ( '' !== $error || ! is_array( $rows ) ) {
			/* translators: %s: error message from the database. */
			throw new Problem( sprintf( __( 'The database reported an error: %s', 'liteforge-site-tools' ), mb_substr( wp_check_invalid_utf8( $error, true ), 0, 300 ) ), 'lfst_backup_database' );
		}
		return $rows;
	}

	/**
	 * Drops the query log that some debugging tools keep, because it would hold the whole database in memory.
	 *
	 * @return void
	 */
	private static function forget(): void {
		global $wpdb;
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
			$wpdb->queries = array();
		}
	}
}
