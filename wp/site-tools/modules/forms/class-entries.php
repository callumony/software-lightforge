<?php
/**
 * Stored messages.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Private table of messages from forms that opted in to storage.
 */
final class Entries {

	public const CRON = 'lfst_forms_cleanup';

	private const DB_VERSION = '1';
	private const DB_OPTION  = 'lfst_forms_db';
	private const TRASH_TYPE = 'form_message';

	/**
	 * Table name on the current site.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lfst_form_entries';
	}

	/**
	 * Whether the table exists. It is created on activation or with the first stored message.
	 *
	 * @return bool
	 */
	private static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Creates or updates the table.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::installed() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id varchar(100) NOT NULL,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_gmt datetime NOT NULL,
			delivered tinyint(1) NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			KEY created_gmt (created_gmt)
			) {$wpdb->get_charset_collate()};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Schedules the daily cleanup.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Stores a message.
	 *
	 * @param string                           $form_id Form identifier.
	 * @param int                              $post_id Page the form was shown on, or 0.
	 * @param array<int, array<string, mixed>> $rows    Answers, see Validator::rows().
	 * @return int Entry identifier, or 0 on failure.
	 */
	public static function add( string $form_id, int $post_id, array $rows ): int {
		global $wpdb;
		self::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			self::table(),
			array(
				'form_id'     => $form_id,
				'post_id'     => $post_id,
				'created_gmt' => current_time( 'mysql', true ),
				'data'        => self::encode( $rows ),
			),
			array( '%s', '%d', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Records that a stored message was also delivered.
	 *
	 * @param int $id Entry identifier.
	 * @return void
	 */
	public static function mark_delivered( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'delivered' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Lists messages, newest first.
	 *
	 * @param string $form_id Form identifier, or an empty string for all forms.
	 * @param int    $limit   Largest number of rows.
	 * @param int    $offset  Rows to skip.
	 * @return array<int, array<string, mixed>>
	 */
	public static function find( string $form_id, int $limit, int $offset ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::decode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ( %s = \'\' OR form_id = %s ) ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $form_id, $form_id, $limit, $offset ), ARRAY_A ) );
	}

	/**
	 * Returns one message.
	 *
	 * @param int $id Entry identifier.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		if ( ! self::installed() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::decode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ) )[0] ?? null;
	}

	/**
	 * Number of stored messages per form.
	 *
	 * @return array<string, int>
	 */
	public static function counts(): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', array_column( $wpdb->get_results( $wpdb->prepare( 'SELECT form_id, COUNT(*) AS total FROM %i GROUP BY form_id ORDER BY form_id', self::table() ), ARRAY_A ), 'total', 'form_id' ) );
	}

	/**
	 * Finds messages in which an answer is exactly the given email address.
	 *
	 * @param string $email    Email address.
	 * @param int    $limit    Largest number of rows.
	 * @param int    $after_id Only messages with a higher identifier.
	 * @return array<int, array<string, mixed>>
	 */
	public static function find_by_email( string $email, int $limit, int $after_id = 0 ): array {
		global $wpdb;
		if ( ! self::installed() || '' === $email ) {
			return array();
		}
		$needle = '%' . $wpdb->esc_like( '"value":' . wp_json_encode( $email, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::decode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d AND data LIKE %s ORDER BY id LIMIT %d', self::table(), $after_id, $needle, $limit ), ARRAY_A ) );
	}

	/**
	 * Deletes messages and their files.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries as returned by the find methods.
	 * @return int Number deleted.
	 */
	public static function delete( array $entries ): int {
		global $wpdb;
		if ( ! $entries ) {
			return 0;
		}
		foreach ( $entries as $entry ) {
			foreach ( $entry['data'] as $row ) {
				Uploads::delete( $row['file'] ?? '' );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $entries ), '%d' ) ) . ')', self::table(), ...array_values( array_column( $entries, 'id' ) ) ) );
	}

	/**
	 * Moves one message to the trash, or deletes it when the trash is off. Its files wait in place until it is purged.
	 *
	 * @param array<string, mixed> $entry Entry as returned by get().
	 * @return bool Whether the message is gone from the list.
	 */
	public static function discard( array $entry ): bool {
		global $wpdb;
		/** This filter is documented in modules/trash/class-modules.php */
		$stored = apply_filters( 'lfst_trash_record', false, self::TRASH_TYPE, (string) $entry['id'], sprintf( /* translators: %s: date */ __( 'Message from %s', 'liteforge-site-tools' ), get_date_from_gmt( $entry['created'], (string) get_option( 'date_format' ) ) ), $entry );
		if ( true !== $stored ) {
			return (bool) self::delete( array( $entry ) );
		}
		return (bool) $wpdb->delete( self::table(), array( 'id' => $entry['id'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Connects stored messages to the trash.
	 *
	 * @return void
	 */
	public static function register_trash(): void {
		add_filter( 'lfst_restore_record', array( self::class, 'restore' ), 10, 4 );
		add_filter( 'lfst_purge_record', array( self::class, 'purge' ), 10, 4 );
		add_filter(
			'lfst_trash_types',
			static function ( array $types ): array {
				$types[ self::TRASH_TYPE ] = array( 'label' => __( 'Form message', 'liteforge-site-tools' ) );
				return $types;
			}
		);
	}

	/**
	 * Puts a message back from the trash.
	 *
	 * @param mixed                $restored Result from another handler.
	 * @param string               $type     Record type.
	 * @param string               $id       Record identifier.
	 * @param array<string, mixed> $data     The entry.
	 * @return mixed True, a WP_Error, or the earlier result for other types.
	 */
	public static function restore( $restored, string $type, string $id, array $data ) {
		global $wpdb;
		if ( self::TRASH_TYPE !== $type ) {
			return $restored;
		}
		self::install();
		$row = array(
			'form_id'     => (string) $data['formId'],
			'post_id'     => (int) $data['postId'],
			'created_gmt' => (string) $data['created'],
			'delivered'   => (int) $data['delivered'],
			'data'        => self::encode( (array) $data['data'] ),
		);
		if ( ! self::get( (int) $id ) ) {
			$row['id'] = (int) $id;
		}
		return $wpdb->insert( self::table(), $row ) ? true : new \WP_Error( 'lfst_entry_restore', __( 'The message could not be put back. Try again.', 'liteforge-site-tools' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Deletes the files of a message that leaves the trash for good.
	 *
	 * @param mixed                $purged Result from another handler.
	 * @param string               $type   Record type.
	 * @param string               $id     Record identifier.
	 * @param array<string, mixed> $data   The entry.
	 * @return mixed The earlier result.
	 */
	public static function purge( $purged, string $type, string $id, array $data ) {
		unset( $id );
		if ( self::TRASH_TYPE === $type ) {
			foreach ( (array) ( $data['data'] ?? array() ) as $row ) {
				Uploads::delete( (string) ( $row['file'] ?? '' ) );
			}
		}
		return $purged;
	}

	/**
	 * Deletes messages older than the retention period, and expired spam counters.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		global $wpdb;
		if ( self::installed() ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - Forms_Module::settings()['retentionDays'] * DAY_IN_SECONDS );
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$old     = self::decode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE created_gmt < %s ORDER BY id LIMIT 200', self::table(), $cutoff ), ARRAY_A ) );
				$found   = count( $old );
				$deleted = self::delete( $old );
			} while ( $deleted && 200 === $found );
		}
		delete_expired_transients( true );
	}

	/**
	 * Encodes answers for storage.
	 *
	 * @param array<int, array<string, mixed>> $rows Answers.
	 * @return string
	 */
	private static function encode( array $rows ): string {
		return (string) wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Turns database rows into entries.
	 *
	 * @param array<int, array<string, string>>|null $rows Database rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function decode( ?array $rows ): array {
		return array_map(
			static fn( array $row ) => array(
				'id'        => (int) $row['id'],
				'formId'    => $row['form_id'],
				'postId'    => (int) $row['post_id'],
				'created'   => $row['created_gmt'],
				'delivered' => (bool) $row['delivered'],
				'data'      => (array) json_decode( $row['data'], true ),
			),
			$rows ?? array()
		);
	}
}
