<?php
/**
 * What a restore would change.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.DB -- Compares files directly; reads counts from whole tables with names from the database.

/**
 * Compares a backup with the site without changing anything.
 */
final class Preview {

	/** Seconds spent on comparing files whose dates differ. */
	private const SECONDS = 8;

	/**
	 * Builds the preview.
	 *
	 * @param array<string, mixed> $record   Record.
	 * @param string               $password Password, or an empty string.
	 * @return array{parts: array<int, array<string, mixed>>, warnings: string[]}
	 */
	public static function make( array $record, string $password ): array {
		$manifest = $record['manifest'];
		Verifier::unpack_list( $record, $password );
		$found = self::compare( $record );
		Archive::release();
		$parts  = array();
		$labels = Parts::labels();
		foreach ( $record['parts'] as $part ) {
			$blocked = Restorer::blocked( $record, $part );
			$parts[] = array(
				'id'      => $part,
				'label'   => $labels[ $part ],
				'blocked' => $blocked,
				// Settings files and must-use plugins often belong to the server, so the owner has to ask for them.
				'chosen'  => '' === $blocked && ! in_array( $part, array( 'config', 'other' ), true ),
				'lines'   => 'database' === $part ? self::database( $manifest ) : self::files( $part, $found[ $part ] ?? array(), $manifest ),
			);
		}
		return array(
			'parts'    => $parts,
			'warnings' => self::warnings( $manifest ),
		);
	}

	/**
	 * Compares the stored files with the live ones.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, array<string, mixed>> For each part: units, or numbers of new, changed and equal files.
	 */
	private static function compare( array $record ): array {
		$found = array();
		$clock = new Clock( self::SECONDS );
		foreach ( Lines::read( Verifier::list_file( $record ) ) as $line ) {
			$line = Manifest::line( $line, count( $record['volumes'] ) );
			if ( $line['o'] || str_starts_with( $line['p'], 'database/' ) ) {
				continue;
			}
			list( $part, $rest ) = explode( '/', $line['p'], 2 );
			if ( in_array( $part, Parts::WHOLE, true ) ) {
				$found[ $part ]['units'][ explode( '/', $rest )[0] ] = true;
				continue;
			}
			$live  = Parts::locate( $line['p'] );
			$state = 'new';
			if ( is_file( $live ) ) {
				$is_equal = filesize( $live ) === $line['t'] && ( filemtime( $live ) === $line['m'] || $line['s'] !== $line['t'] || $clock->over() || hash_file( 'sha256', $live ) === $line['h'] );
				$state    = $is_equal ? 'equal' : 'changed';
			}
			$found[ $part ][ $state ] = ( $found[ $part ][ $state ] ?? 0 ) + 1;
		}
		return $found;
	}

	/**
	 * Lines about files.
	 *
	 * @param string               $part     Part.
	 * @param array<string, mixed> $found    Result of compare().
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 */
	private static function files( string $part, array $found, array $manifest ): array {
		if ( in_array( $part, Parts::WHOLE, true ) ) {
			$stored = array_map( 'strval', array_keys( $found['units'] ?? array() ) );
			$live   = Files::names( Parts::root( $part ) );
			$ignore = array( 'index.php' );
			return self::lists(
				array(
					/* translators: %s: list of names. */
					__( 'Replaced by the version in the backup: %s', 'liteforge-site-tools' ) => array_diff( array_intersect( $stored, $live ), $ignore ),
					/* translators: %s: list of names. */
					__( 'Added: %s', 'liteforge-site-tools' )      => array_diff( $stored, $live, $ignore ),
					/* translators: %s: list of names. */
					__( 'Not in the backup, stay as they are: %s', 'liteforge-site-tools' ) => array_diff( $live, $stored, $ignore ),
				)
			);
		}
		$changed = $found['changed'] ?? 0;
		$added   = $found['new'] ?? 0;
		$equal   = $found['equal'] ?? 0;
		$lines   = array(
			/* translators: %s: number of files. */
			sprintf( _n( '%s file goes back to the version in the backup', '%s files go back to the version in the backup', $changed, 'liteforge-site-tools' ), number_format_i18n( $changed ) ),
			/* translators: %s: number of files. */
			sprintf( _n( '%s missing file is added', '%s missing files are added', $added, 'liteforge-site-tools' ), number_format_i18n( $added ) ),
			/* translators: %s: number of files. */
			sprintf( _n( '%s file is the same and stays', '%s files are the same and stay', $equal, 'liteforge-site-tools' ), number_format_i18n( $equal ) ),
		);
		if ( 'config' === $part ) {
			$lines[] = __( 'wp-config.php is only replaced when its database details are the ones this site uses now. Its security keys can differ, and then you have to sign in again.', 'liteforge-site-tools' );
		} elseif ( empty( $manifest['partial'] ) ) {
			$lines[] = __( 'Files added since the backup stay.', 'liteforge-site-tools' );
		}
		return $lines;
	}

	/**
	 * Lines with lists of names. Empty lists are left out.
	 *
	 * @param array<string, string[]> $lists Names by text.
	 * @return string[]
	 */
	private static function lists( array $lists ): array {
		$lines = array();
		foreach ( $lists as $text => $names ) {
			if ( $names ) {
				$lines[] = sprintf( $text, implode( ', ', $names ) );
			}
		}
		return $lines;
	}

	/**
	 * Lines about the database.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 */
	private static function database( array $manifest ): array {
		global $wpdb;
		$since   = gmdate( 'Y-m-d H:i:s', $manifest['created'] );
		$changed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_modified_gmt > %s AND post_type NOT IN ( 'revision', 'customize_changeset' ) AND post_status <> 'auto-draft'", $since ) );
		$people  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered > %s", $since ) );
		$notes   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_date_gmt > %s", $since ) );
		$count   = count( $manifest['tables'] );
		$lines   = array(
			/* translators: 1: number of tables, 2: number of rows. */
			sprintf( _n( '%1$s table with %2$s rows replaces the current one', '%1$s tables with %2$s rows replace the current ones', $count, 'liteforge-site-tools' ), number_format_i18n( $count ), number_format_i18n( array_sum( array_column( $manifest['tables'], 'rows' ) ) ) ),
		);
		if ( $changed || $people || $notes ) {
			/* translators: 1: number of pages and posts, 2: number of users, 3: number of comments. */
			$lines[] = sprintf( __( 'Changed or added since the backup, and lost by restoring: %1$s pages, posts and other items, %2$s users, %3$s comments', 'liteforge-site-tools' ), number_format_i18n( $changed ), number_format_i18n( $people ), number_format_i18n( $notes ) );
		}
		$here  = Dump::prefix();
		$there = $manifest['site']['prefix'];
		$names = array();
		foreach ( $manifest['tables'] as $table ) {
			$names[] = strtolower( str_starts_with( $table['name'], $there ) ? $here . substr( $table['name'], strlen( $there ) ) : $table['name'] );
		}
		$ignored  = array();
		$live     = Dump::tables( false, $ignored );
		$lines    = array_merge(
			$lines,
			self::lists(
				array(
					/* translators: %s: list of tables. */
					__( 'Tables that are not in the backup and stay: %s', 'liteforge-site-tools' ) => array_filter( array_column( $live['tables'], 'name' ), static fn( string $name ): bool => ! in_array( strtolower( $name ), $names, true ) ),
					/* translators: %s: list of tables. */
					__( 'Database triggers on these tables are removed, because a backup cannot hold them: %s', 'liteforge-site-tools' ) => $ignored['triggers']['examples'] ?? array(),
				)
			)
		);
		$lines[] = __( 'You stay signed in with your current password. Everyone else has to sign in again.', 'liteforge-site-tools' );
		return $lines;
	}

	/**
	 * Things the owner should know before restoring.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 */
	private static function warnings( array $manifest ): array {
		$here  = Manifest::site();
		$there = $manifest['site'];
		$lines = array();
		if ( ! Manifest::is_ours( $manifest ) ) {
			$lines[] = __( 'This site did not make this backup, or its security keys have changed since. A backup can hold programs, so only restore one that comes from somebody you trust.', 'liteforge-site-tools' );
		}
		if ( $there['home'] !== $here['home'] || $there['url'] !== $here['url'] ) {
			/* translators: 1: old address, 2: new address. */
			$lines[] = sprintf( __( 'The backup was made at %1$s. In the database, that address is changed to %2$s. Addresses inside files, such as style sheets, stay as they are.', 'liteforge-site-tools' ), $there['home'], $here['home'] );
		}
		if ( version_compare( $there['php'], PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, '<>' ) ) {
			/* translators: 1: PHP version in the backup, 2: PHP version here. */
			$lines[] = sprintf( __( 'The backup comes from PHP %1$s and this server runs PHP %2$s. Old plugins may not work here.', 'liteforge-site-tools' ), $there['php'], PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION );
		}
		return array_merge( $lines, Notes::text( $manifest['notes'] ) );
	}
}
