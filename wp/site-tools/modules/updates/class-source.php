<?php
/**
 * Where updates come from.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

use Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Reads releases from an update file on a web server or from the releases of a GitHub repository.
 */
final class Source {

	/** Host in the "Update URI" line of a theme without an update address. The name can never exist on the internet. */
	public const NOWHERE = 'updates.invalid';

	/** Name of the file that describes a release. */
	private const FILE = 'update.json';

	/** Name of the token in the encrypted store. */
	private const TOKEN = 'updates_github';

	/**
	 * Source in use.
	 *
	 * @return array{kind: string, address: string, own: bool} Kind is "none", "manifest" or "github". The address of
	 *                                                         GitHub is "owner/repository". Own means chosen on this site.
	 */
	public static function current(): array {
		$settings = Updates::settings();
		$own      = 'theme' !== $settings['source'];
		if ( 'manifest' === $settings['source'] ) {
			$found = self::parse( $settings['address'] );
		} elseif ( 'github' === $settings['source'] ) {
			$found = self::parse( 'https://github.com/' . $settings['repository'] );
		} else {
			$found = $own ? null : self::parse( Theme::update_uri() );
		}
		return array(
			'kind'    => $found['kind'] ?? 'none',
			'address' => $found['address'] ?? '',
			'own'     => $own,
		);
	}

	/**
	 * Reads an address.
	 *
	 * @param string $url Address of an update file or of a GitHub repository.
	 * @return array{kind: string, address: string}|null Null when it cannot be used.
	 */
	public static function parse( string $url ): ?array {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || preg_match( '/[\s"\'<>\\\\]/', $url ) || strlen( $url ) > 500 ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		$path = $parts['path'] ?? '';
		if ( self::NOWHERE === $host ) {
			return null;
		}
		if ( in_array( $host, array( 'github.com', 'www.github.com' ), true ) && preg_match( '~^/([A-Za-z0-9-]{1,39}/[A-Za-z0-9._-]{1,100}?)(?:\.git)?(?:/releases)?/?$~D', $path, $match ) ) {
			return array(
				'kind'    => 'github',
				'address' => $match[1],
			);
		}
		return str_ends_with( strtolower( $path ), '.json' ) ? array(
			'kind'    => 'manifest',
			'address' => $url,
		) : null;
	}

	/**
	 * Reads the update file of the newest release.
	 *
	 * @param array{kind: string, address: string} $source Source.
	 * @return string|\WP_Error
	 */
	public static function manifest( array $source ) {
		return self::with( $source, self::FILE, static fn( string $url, string $token ) => Fetch::text( $url, $token, 'application/octet-stream' ) );
	}

	/**
	 * Downloads the package of a release.
	 *
	 * @param array{kind: string, address: string} $source  Source.
	 * @param array<string, mixed>                 $release Release from a checked manifest.
	 * @return string|\WP_Error Path of a temporary file.
	 */
	public static function package( array $source, array $release ) {
		return self::with( $source, (string) $release['package'], static fn( string $url, string $token ) => Fetch::file( $url, $token, (int) $release['bytes'] ) );
	}

	/**
	 * Finds a file of the newest release and downloads it.
	 *
	 * @param array{kind: string, address: string} $source Source.
	 * @param string                               $name   File name.
	 * @param callable                             $load   Receives the address and the token.
	 * @return string|\WP_Error
	 */
	private static function with( array $source, string $name, callable $load ) {
		if ( 'manifest' === $source['kind'] ) {
			// The package lies next to the update file, which may have another name.
			return $load( self::FILE === $name ? $source['address'] : preg_replace( '~[^/]*$~', '', strtok( $source['address'], '?#' ) ) . rawurlencode( $name ), '' );
		}
		$token = self::token();
		if ( '' === $token ) {
			// This address needs no account and is not limited to a number of requests per hour.
			return $load( "https://github.com/{$source['address']}/releases/latest/download/" . rawurlencode( $name ), '' );
		}
		$json = Fetch::text( "https://api.github.com/repos/{$source['address']}/releases/latest", $token, 'application/vnd.github+json' );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$data = json_decode( $json, true );
		foreach ( is_array( $data ) && is_array( $data['assets'] ?? null ) ? $data['assets'] : array() as $asset ) {
			if ( is_array( $asset ) && ( $asset['name'] ?? '' ) === $name && is_string( $asset['url'] ?? null ) ) {
				return $load( $asset['url'], $token );
			}
		}
		/* translators: %s: file name. */
		return new \WP_Error( 'lfst_update_asset', sprintf( __( 'The newest release on GitHub has no file named %s. Edit the release and add it.', 'liteforge-site-tools' ), $name ), array( 'status' => 502 ) );
	}

	/**
	 * GitHub token. Never print or log it.
	 *
	 * @return string
	 */
	private static function token(): string {
		return function_exists( 'Liteforge\SiteTools\Connections\credential' ) ? Connections\credential( self::TOKEN ) : '';
	}

	/**
	 * Describes the token without revealing it.
	 *
	 * @return array{state: string, last4: string, constant: string} State "missing" means that this copy cannot store one.
	 */
	public static function token_status(): array {
		$status = function_exists( 'Liteforge\SiteTools\Connections\credential_status' ) ? Connections\credential_status( self::TOKEN ) : array( 'state' => 'missing' );
		return array(
			'state'    => $status['state'],
			'last4'    => $status['last4'] ?? '',
			'constant' => $status['constant'] ?? '',
		);
	}

	/**
	 * Saves or deletes the token.
	 *
	 * @param string $value Token, or an empty string to delete it.
	 * @return true|\WP_Error
	 */
	public static function save_token( string $value ) {
		if ( ! function_exists( 'Liteforge\SiteTools\Connections\save_credential' ) ) {
			return new \WP_Error( 'lfst_no_vault', __( 'The token cannot be stored, because this theme was built without the Connections feature. Use a public repository, or build the theme with that feature.', 'liteforge-site-tools' ), array( 'status' => 501 ) );
		}
		if ( '' === $value ) {
			Connections\delete_credential( self::TOKEN );
			return true;
		}
		if ( ! preg_match( '/^(?:gh[a-z]_[A-Za-z0-9_]{20,300}|github_pat_[A-Za-z0-9_]{20,300})$/D', $value ) ) {
			return new \WP_Error( 'lfst_update_token', __( 'This does not look like a GitHub token. A token starts with github_pat_ or ghp_.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		return Connections\save_credential( self::TOKEN, $value );
	}
}
