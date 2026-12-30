<?php
/**
 * Which code sends a message, and which code changes how messages are sent.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Names the plugin, theme or part of WordPress that a function belongs to.
 */
final class Source {

	/**
	 * Finds the code that called wp_mail().
	 *
	 * @return array{0: string, 1: string} Owner, see owner(), and the calling function.
	 */
	public static function caller(): array {
		$trace = ( new \Exception() )->getTrace();
		foreach ( $trace as $index => $frame ) {
			if ( 'wp_mail' !== $frame['function'] || isset( $frame['class'] ) ) {
				continue;
			}
			$outer = $trace[ $index + 1 ] ?? array();
			$name  = (string) ( $outer['function'] ?? '' );
			// A file included at the top level has no function of its own.
			if ( str_contains( $name, '{closure' ) || in_array( $name, array( 'include', 'include_once', 'require', 'require_once' ), true ) ) {
				$name = '';
			} elseif ( '' !== $name && isset( $outer['class'] ) ) {
				$name = $outer['class'] . '::' . $name;
			}
			return array( self::owner( (string) ( $frame['file'] ?? '' ) ), $name );
		}
		return array( '', '' );
	}

	/**
	 * Finds what a file belongs to.
	 *
	 * @param string $file Path.
	 * @return string Such as "plugin:woocommerce", "mu:mail.php", "theme:bakery", "module:forms" or "core". Empty when unknown.
	 */
	public static function owner( string $file ): string {
		if ( '' === $file ) {
			return '';
		}
		$file   = wp_normalize_path( $file );
		$within = static function ( string $folder ) use ( $file ): string {
			$folder = trailingslashit( wp_normalize_path( $folder ) );
			return str_starts_with( $file, $folder ) ? substr( $file, strlen( $folder ) ) : '';
		};
		if ( preg_match( '#^modules/([a-z0-9-]+)/#', $within( LFST_DIR ), $match ) ) {
			return 'module:' . $match[1];
		}
		$must_use = $within( WPMU_PLUGIN_DIR );
		if ( '' !== $must_use ) {
			return 'mu:' . strtok( $must_use, '/' );
		}
		// Also recognises a plugin folder that is a link to somewhere else.
		$plugin = plugin_basename( $file );
		if ( '' !== $within( WP_PLUGIN_DIR ) || ltrim( $file, '/' ) !== $plugin ) {
			return 'plugin:' . strtok( $plugin, '/' );
		}
		$theme = $within( get_theme_root() );
		if ( '' !== $theme ) {
			return 'theme:' . strtok( $theme, '/' );
		}
		return '' !== $within( ABSPATH . 'wp-includes' ) || '' !== $within( ABSPATH . 'wp-admin' ) ? 'core' : '';
	}

	/**
	 * Name of an owner for the screen.
	 *
	 * @param string $owner Result of owner().
	 * @return string
	 */
	public static function label( string $owner ): string {
		list( $kind, $id ) = explode( ':', $owner . ':' );
		switch ( $kind ) {
			case 'core':
				return 'WordPress';
			case 'module':
				$module = Plugin::module( $id );
				return $module ? $module->title() : $id;
			case 'theme':
				$theme = wp_get_theme( $id );
				return $theme->exists() ? $theme->display( 'Name', false ) : $id;
			case 'mu':
				/* translators: %s: file name. */
				return sprintf( __( 'Must-use plugin %s', 'liteforge-site-tools' ), $id );
			case 'plugin':
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				foreach ( get_plugins() as $file => $data ) {
					if ( strtok( $file, '/' ) === $id ) {
						return wp_strip_all_tags( $data['Name'] );
					}
				}
				return $id;
		}
		return __( 'Unknown', 'liteforge-site-tools' );
	}

	/**
	 * Finds other code that takes part in sending mail.
	 *
	 * @return array<int, array{kind: string, name: string}> Kind is "function" (replaces wp_mail), "handler" (can take
	 *                                                       messages over), "class" (replaces the mail program object) or
	 *                                                       "setup" (changes settings before sending).
	 */
	public static function others(): array {
		global $phpmailer;
		$found = array();
		$add   = static function ( string $kind, string $file ) use ( &$found ): void {
			$owner = self::owner( $file );
			// Hooks of WordPress and of this feature do not compete.
			if ( 'core' !== $owner && 'module:mail' !== $owner ) {
				$found[ $kind . $owner ] = array(
					'kind' => $kind,
					'name' => self::label( $owner ),
				);
			}
		};
		$add( 'function', (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName() );
		if ( is_object( $phpmailer ) ) {
			$add( 'class', (string) ( new \ReflectionClass( $phpmailer ) )->getFileName() );
		}
		foreach ( array(
			'pre_wp_mail'    => 'handler',
			'phpmailer_init' => 'setup',
		) as $hook => $kind ) {
			foreach ( self::callbacks( $hook ) as $file ) {
				$add( $kind, $file );
			}
		}
		return array_values( $found );
	}

	/**
	 * Files that define the callbacks of a hook.
	 *
	 * @param string $hook Hook name.
	 * @return string[]
	 */
	private static function callbacks( string $hook ): array {
		global $wp_filter;
		$files = array();
		foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				try {
					if ( is_string( $function ) && str_contains( $function, '::' ) ) {
						$function = explode( '::', $function );
					}
					if ( is_array( $function ) ) {
						$reflection = new \ReflectionMethod( $function[0], $function[1] );
					} elseif ( is_object( $function ) && ! $function instanceof \Closure ) {
						$reflection = new \ReflectionMethod( $function, '__invoke' );
					} else {
						$reflection = new \ReflectionFunction( $function );
					}
					$files[] = (string) $reflection->getFileName();
				} catch ( \ReflectionException $error ) {
					// A callback that does not exist cannot send anything.
					continue;
				}
			}
		}
		return $files;
	}
}
