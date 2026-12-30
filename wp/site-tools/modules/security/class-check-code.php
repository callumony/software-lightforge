<?php
/**
 * Looks for suspicious code in everything added to WordPress.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Walks through themes, plugins, must-use plugins and uploads.
 */
final class Check_Code {

	private const EXPOSED = '/\.(sql|sqlite|wpress|jpa)(\.(gz|zip|bz2))?$|^\.env(\.|$)|^\.htpasswd$/i';

	/**
	 * Runs one step.
	 *
	 * @param Scan  $scan  Scan.
	 * @param Clock $clock Budget.
	 * @return bool Whether the check is complete.
	 */
	public static function run( Scan $scan, Clock $clock ): bool {
		if ( ! $scan->cursor ) {
			$scan->cursor           = array( 'walk' => Files::start( Files::content_roots() ) );
			$scan->notes['exposed'] = array();
			$scan->notes['large']   = $scan->notes['large'] ?? 0;
		}
		$uploads = Files::uploads();
		$done    = Files::walk(
			$scan->cursor['walk'],
			$clock,
			static function ( $path ) use ( $scan, $uploads ) {
				if ( in_array( $path, $scan->state['skip'], true ) ) {
					return;
				}
				$scan->current = $path;
				if ( self::is_private( $path ) && count( $scan->notes['exposed'] ) < 20 ) {
					$scan->notes['exposed'][] = $path;
				}
				self::examine( $scan, $path, Files::within( $path, $uploads ) );
			}
		);

		$scan->current = '';
		if ( $done ) {
			$walk    = $scan->cursor['walk'];
			$skipped = $scan->notes['large'] + $walk['links'] + count( $scan->state['skip'] );
			$scan->check( 'code', $skipped ? 'partly' : 'checked', $skipped ? 'code_partly' : 'code_read', array( $walk['files'], $skipped ) );
		}
		return $done;
	}

	/**
	 * Whether a file probably holds data that should not be public.
	 *
	 * Plugins and themes often ship sample databases and test settings. Those are public anyway, so only a real .env counts.
	 *
	 * @param string $path Normalized path.
	 * @return bool
	 */
	private static function is_private( string $path ): bool {
		$name = basename( $path );
		foreach ( array( WP_PLUGIN_DIR, get_theme_root() ) as $packages ) {
			if ( Files::within( $path, wp_normalize_path( $packages ) ) ) {
				return '.env' === $name;
			}
		}
		return (bool) preg_match( self::EXPOSED, $name );
	}

	/**
	 * Examines one file and records what stands out.
	 *
	 * @param Scan   $scan    Scan.
	 * @param string $path    Normalized path.
	 * @param bool   $uploads Whether it lies in the uploads folder.
	 * @return void
	 */
	public static function examine( Scan $scan, string $path, bool $uploads ): void {
		$content = '';
		$hits    = Code::inspect( $path, $uploads, $content );
		if ( null === $hits ) {
			$scan->notes['large'] = ( $scan->notes['large'] ?? 0 ) + 1;
			return;
		}
		Check_Leftovers::mark( $scan, $content );
		foreach ( $hits as $hit ) {
			$scan->add(
				$hit['code'],
				Files::relative( $path ),
				array_filter(
					array(
						'line' => $hit['line'],
						'text' => Code::excerpt( $hit['text'] ),
						'host' => $hit['host'] ?? '',
					)
				),
				$hit['line'] ? md5( $hit['text'] ) : (string) md5_file( $path )
			);
		}
	}
}
