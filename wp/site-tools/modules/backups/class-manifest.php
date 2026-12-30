<?php
/**
 * Description of a backup.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped where they are shown.

/**
 * Builds, signs and strictly reads manifest.json, and the lines of the file list.
 */
final class Manifest {

	public const FORMAT = 1;

	/** Entry with the description. It is never encrypted, so an uploaded backup can ask for its password. */
	public const ENTRY = 'manifest.json';

	/** Entry with one line for each stored file. */
	public const LIST = 'files.jsonl';

	/**
	 * Describes this site.
	 *
	 * @return array<string, mixed>
	 */
	public static function site(): array {
		global $wp_db_version;
		return array(
			'name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'home'       => untrailingslashit( home_url() ),
			'url'        => untrailingslashit( site_url() ),
			'folder'     => Files::normal( ABSPATH ),
			'prefix'     => Dump::prefix(),
			'network'    => is_multisite(),
			'wp_version' => wp_get_wp_version(),
			'db_version' => (int) $wp_db_version,
			'php'        => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
		);
	}

	/**
	 * Signature that only this installation can make.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string
	 */
	public static function sign( array $manifest ): string {
		unset( $manifest['signature'] );
		return hash_hmac( 'sha256', (string) wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES ), hash_hkdf( 'sha256', wp_salt( 'auth' ), 32, 'lfst-backups-v1' ) );
	}

	/**
	 * Whether this site made the backup and nobody changed it since.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return bool
	 */
	public static function is_ours( array $manifest ): bool {
		return hash_equals( self::sign( $manifest ), (string) ( $manifest['signature'] ?? '' ) );
	}

	/**
	 * Reads a manifest and accepts only the expected shape.
	 *
	 * @param string $json Contents of manifest.json.
	 * @return array<string, mixed>
	 * @throws Problem When it is something else.
	 */
	public static function parse( string $json ): array {
		$data = json_decode( $json, true, 12 );
		if ( ! is_array( $data ) || ! isset( $data['format'] ) ) {
			throw new Problem( __( 'This file is not a backup made by this feature.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
		}
		if ( self::FORMAT !== $data['format'] ) {
			throw new Problem( __( 'This backup was made by a newer version. Update this site’s theme or plugin first, then try again.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
		}
		$text   = array( 'type' => 'string', 'maxLength' => 2000 );
		$count  = array( 'type' => 'integer', 'minimum' => 0 );
		$hash   = array( 'type' => 'string', 'pattern' => '^[0-9a-f]{64}$' );
		$name   = array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'pattern' => '^[^`\\x00-\\x1f\\\\/]+$' );
		$list   = static fn( array $items, int $most ): array => array( 'type' => 'array', 'maxItems' => $most, 'items' => $items );
		$make   = static fn( array $properties ): array => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array_map( static fn( array $property ): array => $property + array( 'required' => true ), $properties ),
		);
		$schema = $make(
			array(
				'format'    => $count,
				'id'        => array( 'type' => 'string', 'pattern' => Records::ID ),
				'created'   => $count,
				'kind'      => array( 'type' => 'string', 'enum' => array( 'manual', 'scheduled', 'safety' ) ),
				'partial'   => array( 'type' => 'boolean' ),
				'encrypted' => array( 'type' => 'boolean' ),
				'parts'     => $list( array( 'type' => 'string', 'enum' => Parts::ALL ), 7 ),
				'site'      => $make(
					array(
						'name'       => $text,
						'home'       => $text,
						'url'        => $text,
						'folder'     => $text,
						'prefix'     => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_]{0,40}$' ),
						'network'    => array( 'type' => 'boolean' ),
						'wp_version' => $text,
						'db_version' => $count,
						'php'        => $text,
					)
				),
				'tables'    => $list( $make( array( 'name' => $name, 'rows' => $count ) ), 20000 ),
				'views'     => $list( $make( array( 'name' => $name, 'sql' => array( 'type' => 'string', 'maxLength' => 100000 ) ) ), 1000 ),
				'files'     => $count,
				'bytes'     => $count,
				'list'      => $make( array( 'size' => $count, 'hash' => $hash ) ),
				'volumes'   => $list( $make( array( 'size' => $count, 'hash' => $hash ) ), 9999 ),
				'notes'     => array( 'type' => 'object' ),
				'signature' => $hash,
			)
		);
		$valid  = rest_validate_value_from_schema( $data, $schema, 'manifest' );
		$address = '~^https?://[^\s"\'<>\\\\]+$~iD';
		if ( is_wp_error( $valid ) || ! preg_match( $address, $data['site']['home'] ) || ! preg_match( $address, $data['site']['url'] ) ) {
			throw new Problem( __( 'The description inside this backup is damaged, so it was refused.', 'liteforge-site-tools' ), 'lfst_backup_refused', 400 );
		}
		return $data;
	}

	/**
	 * Entry name of a stored piece.
	 *
	 * @param array<string, mixed> $line Line of the file list.
	 * @return string
	 */
	public static function entry( array $line ): string {
		// A file stored in one piece keeps its name, so the archive is useful without this software.
		return 'files/' . $line['p'] . ( $line['s'] === $line['t'] ? '' : sprintf( '.lfst-%d-%04d', $line['r'], intdiv( $line['o'], Archive::PIECE ) + 1 ) );
	}

	/**
	 * Checks a line of the file list.
	 *
	 * Keys: p path, s size of this piece, t size of the file, o position of the piece, r attempt, m time of the last
	 * change, h SHA-256 of the piece, v volume.
	 *
	 * @param mixed $line    Decoded line.
	 * @param int   $volumes Number of volumes.
	 * @return array{p: string, s: int, t: int, o: int, r: int, m: int, h: string, v: int}
	 * @throws Problem When it is not valid.
	 */
	public static function line( $line, int $volumes ): array {
		$ok = is_array( $line ) && Files::is_relative( $line['p'] ?? null ) && is_string( $line['h'] ?? null ) && preg_match( '/^[0-9a-f]{64}$/D', $line['h'] );
		foreach ( array( 's', 't', 'o', 'r', 'm', 'v' ) as $key ) {
			$ok = $ok && is_int( $line[ $key ] ?? null ) && ( $line[ $key ] >= 0 || 'm' === $key );
		}
		if ( $ok ) {
			$part = strstr( $line['p'], '/', true );
			$ok   = $line['v'] >= 1 && $line['v'] <= $volumes && $line['o'] + $line['s'] <= $line['t'] && 0 === $line['o'] % Archive::PIECE
				&& ( 'database' === $part ? (bool) preg_match( '#^database/\d{4,6}\.sql$#D', $line['p'] ) && $line['s'] === $line['t'] : in_array( $part, Parts::ALL, true ) )
				&& ( 'config' !== $part || in_array( $line['p'], array( 'config/.htaccess', 'config/wp-config.php' ), true ) );
		}
		if ( ! $ok ) {
			throw new Problem( __( 'The list of files in this backup is damaged or holds a path that is not allowed, so it was refused.', 'liteforge-site-tools' ), 'lfst_backup_refused' );
		}
		return $line;
	}
}
