<?php
/**
 * What a backup or restore could not do.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Collects small problems that do not stop the work, with a count and a few examples of each.
 */
final class Notes {

	private const EXAMPLES = 5;

	/**
	 * Adds a note.
	 *
	 * @param array<string, array{count: int, examples: string[]}> $notes   Notes, updated in place.
	 * @param string                                               $kind    Kind of note.
	 * @param string                                               $example What it is about. Never a full server path.
	 * @return void
	 */
	public static function add( array &$notes, string $kind, string $example = '' ): void {
		$note = $notes[ $kind ] ?? array(
			'count'    => 0,
			'examples' => array(),
		);
		++$note['count'];
		if ( '' !== $example && count( $note['examples'] ) < self::EXAMPLES && ! in_array( $example, $note['examples'], true ) ) {
			$note['examples'][] = mb_substr( wp_check_invalid_utf8( $example, true ), 0, 200 );
		}
		$notes[ $kind ] = $note;
	}

	/**
	 * Notes as sentences for the owner.
	 *
	 * @param mixed $notes Notes.
	 * @return string[]
	 */
	public static function text( $notes ): array {
		$titles = array(
			'links'      => __( 'Links to other folders were left out, because a backup does not follow them', 'liteforge-site-tools' ),
			'names'      => __( 'Files were left out because their names are not valid text', 'liteforge-site-tools' ),
			'unreadable' => __( 'Files or folders could not be read and are missing from the backup', 'liteforge-site-tools' ),
			'vanished'   => __( 'Files were deleted while the backup ran', 'liteforge-site-tools' ),
			'changed'    => __( 'Files changed while they were being copied, so they may be out of step with the rest', 'liteforge-site-tools' ),
			'unstable'   => __( 'Files kept changing and are missing from the backup', 'liteforge-site-tools' ),
			'tables'     => __( 'Tables use a feature this backup cannot store and are missing from it', 'liteforge-site-tools' ),
			'partitions' => __( 'Tables will come back complete, but without their partitions', 'liteforge-site-tools' ),
			'no_key'     => __( 'Tables have no unique key. If they changed while the backup ran, a row may be missing or doubled', 'liteforge-site-tools' ),
			'views'      => __( 'Database views could not be stored', 'liteforge-site-tools' ),
			'triggers'   => __( 'Tables have database triggers, which are not part of the backup', 'liteforge-site-tools' ),
			'other_site' => __( 'Tables belong to another site in the same database and were left out', 'liteforge-site-tools' ),
			'crashed'    => __( 'Files made the server stop and are missing from the backup', 'liteforge-site-tools' ),
			'runnable'   => __( 'Program files in the uploads folder were not restored, because the backup was not made by this site', 'liteforge-site-tools' ),
			'incomplete' => __( 'Files are not complete in the backup and were left as they are', 'liteforge-site-tools' ),
			'blocked'    => __( 'Files were left as they are, because a link stands where they belong', 'liteforge-site-tools' ),
			'foreign'    => __( 'Tables without the name prefix of the old site were not restored, because the backup was not made by this site', 'liteforge-site-tools' ),
			'view_skip'  => __( 'Database views were not restored', 'liteforge-site-tools' ),
			'long'       => __( 'Very large database values still hold the old address', 'liteforge-site-tools' ),
			'config'     => __( 'wp-config.php was not replaced, because its database details differ from the ones this site uses now', 'liteforge-site-tools' ),
			'account'    => __( 'Your account did not exist in the backup. It was added as an administrator, so you stay signed in', 'liteforge-site-tools' ),
			'old_files'  => __( 'Temporary files could not be deleted. You can delete the folder by hand', 'liteforge-site-tools' ),
			'health'     => __( 'This site cannot open its own pages, so the result was not tested. Open your website to check it', 'liteforge-site-tools' ),
		);
		$lines  = array();
		foreach ( is_array( $notes ) ? $notes : array() as $kind => $note ) {
			if ( ! isset( $titles[ $kind ] ) || ! is_array( $note ) ) {
				continue;
			}
			$examples = array_filter( (array) ( $note['examples'] ?? array() ), 'is_string' );
			$count    = (int) ( $note['count'] ?? 1 );
			$line     = $titles[ $kind ];
			if ( $examples ) {
				$more = $count - count( $examples );
				/* translators: 1: list of names, 2: number of further names. */
				$line .= ': ' . ( $more > 0 ? sprintf( _n( '%1$s and %2$s more', '%1$s and %2$s more', $more, 'liteforge-site-tools' ), implode( ', ', $examples ), number_format_i18n( $more ) ) : implode( ', ', $examples ) );
			}
			$lines[] = $line . '.';
		}
		return $lines;
	}
}
