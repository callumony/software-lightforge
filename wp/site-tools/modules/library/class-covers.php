<?php
/**
 * Covers.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private files and own tables; messages are escaped where they are shown.

/**
 * Stores the picture on a card. The browser makes it small and turns it into WebP before it is sent.
 */
final class Covers {

	/** Largest picture accepted. */
	private const MAX = MB_IN_BYTES;

	/**
	 * Replaces the cover of an item.
	 *
	 * @param int    $id   Item identifier.
	 * @param string $data Picture, or an empty string to remove the cover.
	 * @return void
	 * @throws Problem When it is not a picture that browsers can show.
	 */
	public static function set( int $id, string $data ): void {
		global $wpdb;
		$item   = Items::get( $id );
		$stored = '';
		$type   = '';
		if ( '' !== $data ) {
			$info = strlen( $data ) > self::MAX ? false : @getimagesizefromstring( $data );
			$type = $info['mime'] ?? '';
			if ( ! $info || ! in_array( $type, array( 'image/webp', 'image/jpeg', 'image/png' ), true ) || $info[0] < 1 || $info[0] > 2000 || $info[1] < 1 || $info[1] > 2000 ) {
				throw new Problem( __( 'This picture cannot be used as a cover. Choose a JPG, PNG or WebP picture.', 'liteforge-site-tools' ), 'lfst_library_cover', 400 );
			}
			Storage::need( strlen( $data ) );
			$token  = Storage::begin( array( 'kind' => 'cover' ) );
			$folder = Storage::resume( $token, 'cover' )[0];
			try {
				if ( ! Storage::write( "{$folder}/cover", $data ) ) {
					Storage::fail();
				}
				$stored = Storage::store( "{$folder}/cover" );
			} finally {
				Storage::finish( $token );
			}
		}
		$saved = $wpdb->update(
			Tables::items(),
			array(
				'cover'      => $stored,
				'cover_type' => $type,
			),
			array( 'id' => $id ),
			'%s',
			'%d'
		);
		$old   = false === $saved ? $stored : $item->cover;
		if ( '' !== $old ) {
			Storage::forget( $old );
		}
	}
}
