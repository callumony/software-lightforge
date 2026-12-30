<?php
/**
 * Finds the plugin, theme or WordPress folder a file belongs to.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Turns files, addresses and callbacks into an owner and a short path. A full server path never leaves this class.
 */
final class Owners {

	/**
	 * Owners found on this request, keyed by kind and folder.
	 *
	 * @var array<string, array{kind: string, name: string, folder: string}>
	 */
	private array $found = array();

	/**
	 * Known folders: directory, kind, short path and fixed folder name.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string, 3: string}>|null
	 */
	private ?array $roots = null;

	/**
	 * Names of installed plugins by folder or single file.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $plugins = null;

	/**
	 * All owners found so far, in the order of their numbers.
	 *
	 * @return array<int, array{kind: string, name: string, folder: string}>
	 */
	public function all(): array {
		return array_values( $this->found );
	}

	/**
	 * Owner and short path of a file.
	 *
	 * @param string $path Full path.
	 * @return array{o: int|null, f: string} Owner number, or null when unknown, and the path to show.
	 */
	public function of_file( string $path ): array {
		$path = wp_normalize_path( $path );
		foreach ( '' === $path ? array() : $this->roots() as list( $dir, $kind, $prefix, $fixed ) ) {
			if ( ! str_starts_with( $path, $dir . '/' ) ) {
				continue;
			}
			$rest   = substr( $path, strlen( $dir ) + 1 );
			$folder = '' !== $fixed ? $fixed : explode( '/', $rest )[0];
			return array(
				'o' => 'other' === $kind ? null : $this->number( $kind, 'core' === $kind ? '' : $folder ),
				'f' => ltrim( $prefix . '/' . $rest, '/' ),
			);
		}
		return array(
			'o' => null,
			'f' => '',
		);
	}

	/**
	 * Owner and short path of a script or stylesheet address.
	 *
	 * @param string $url Address, which may start with a slash.
	 * @return array{o: int|null, f: string}
	 */
	public function of_url( string $url ): array {
		$url = (string) preg_replace( '/[?#].*$/', '', $url );
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = site_url( $url );
		}
		$url = self::without_scheme( $url );
		foreach ( self::bases() as $base => $dir ) {
			if ( str_starts_with( $url, $base . '/' ) ) {
				return $this->of_file( $dir . substr( $url, strlen( $base ) ) );
			}
		}
		return $this->of_file( '' );
	}

	/**
	 * Name, owner, file and line of a callback.
	 *
	 * @param mixed $callback Callback.
	 * @return array{n: string, o: int|null, f: string, l: int}
	 */
	public function of_callback( $callback ): array {
		$unknown = array(
			'n' => '',
			'o' => null,
			'f' => '',
			'l' => 0,
		);
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
				$name       = $reflection->getDeclaringClass()->getShortName() . '::' . $reflection->getName();
			} elseif ( $callback instanceof \Closure || is_string( $callback ) ) {
				$reflection = new \ReflectionFunction( $callback );
				$name       = $callback instanceof \Closure ? __( 'unnamed function', 'liteforge-site-tools' ) : $reflection->getName();
				// Blocks with a render file get a wrapper from WordPress, which knows the file.
				$file = $callback instanceof \Closure ? ( $reflection->getStaticVariables()['template_path'] ?? '' ) : '';
				if ( is_string( $file ) && '' !== $file ) {
					return array_merge(
						$unknown,
						array( 'n' => basename( $file ) ),
						$this->of_file( $file )
					);
				}
			} elseif ( is_object( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
				$name       = $reflection->getDeclaringClass()->getShortName();
			} else {
				return $unknown;
			}
		} catch ( \ReflectionException $error ) {
			return $unknown;
		}
		$found = $this->of_file( (string) $reflection->getFileName() );
		// A closure's own name can contain its full path.
		return array(
			'n' => str_contains( $name, '/' ) || str_contains( $name, "\0" ) ? __( 'unnamed function', 'liteforge-site-tools' ) : $name,
			'o' => $found['o'],
			'f' => $found['f'],
			'l' => '' === $found['f'] ? 0 : (int) $reflection->getStartLine(),
		);
	}

	/**
	 * Address prefixes with the short path and the kind of what lies below them, for stylesheets added in the browser.
	 *
	 * @return array{bases: array<int, array{0: string, 1: string, 2: string}>, plugins: array<string, string>, themes: array<string, string>}
	 */
	public function for_browser(): array {
		$bases = array();
		foreach ( self::bases() as $base => $dir ) {
			foreach ( $this->roots() as list( $root, $kind, $prefix, $fixed ) ) {
				if ( '' === $fixed && $root === $dir ) {
					$bases[] = array( $base, $kind, $prefix );
					break;
				}
			}
		}
		$plugins = array();
		$active  = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $file ) {
			$folder             = explode( '/', (string) $file )[0];
			$plugins[ $folder ] = $this->name( 'plugin', $folder );
		}
		$themes = array();
		foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $folder ) {
			$themes[ $folder ] = $this->name( 'theme', $folder );
		}
		return array(
			'bases'   => $bases,
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	/**
	 * Number of an owner in the list.
	 *
	 * @param string $kind   One of core, theme, plugin or mu.
	 * @param string $folder Folder or file name.
	 * @return int
	 */
	public function number( string $kind, string $folder ): int {
		$key = $kind . ':' . $folder;
		if ( ! isset( $this->found[ $key ] ) ) {
			$this->found[ $key ] = array(
				'kind'   => $kind,
				'name'   => $this->name( $kind, $folder ),
				'folder' => $folder,
			);
		}
		return (int) array_search( $key, array_keys( $this->found ), true );
	}

	/**
	 * Name of an owner as its author wrote it.
	 *
	 * @param string $kind   One of core, theme, plugin or mu.
	 * @param string $folder Folder or file name.
	 * @return string
	 */
	private function name( string $kind, string $folder ): string {
		if ( 'core' === $kind ) {
			return 'WordPress';
		}
		if ( 'theme' === $kind ) {
			$theme = wp_get_theme( $folder );
			return $theme->exists() ? wp_strip_all_tags( (string) $theme->get( 'Name' ) ) : $folder;
		}
		if ( 'plugin' !== $kind ) {
			return $folder;
		}
		if ( null === $this->plugins ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$this->plugins = array();
			foreach ( get_plugins() as $file => $data ) {
				$this->plugins[ explode( '/', $file )[0] ] ??= wp_strip_all_tags( $data['Name'] );
			}
		}
		return $this->plugins[ $folder ] ?? $folder;
	}

	/**
	 * Folders to compare a file with, the most specific first. Linked folders are listed under their real path as well.
	 *
	 * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
	 */
	private function roots(): array {
		if ( null !== $this->roots ) {
			return $this->roots;
		}
		global $wp_plugin_paths, $wp_theme_directories;
		$roots = array();
		foreach ( (array) $wp_plugin_paths as $dir => $real ) {
			$roots[] = array( $real, 'plugin', 'plugins/' . basename( $dir ), basename( $dir ) );
		}
		foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $folder ) {
			$dir     = get_theme_root( $folder ) . '/' . $folder;
			$roots[] = array( (string) realpath( $dir ), 'theme', 'themes/' . $folder, $folder );
		}
		$roots[] = array( WPMU_PLUGIN_DIR, 'mu', 'mu-plugins', '' );
		$roots[] = array( WP_PLUGIN_DIR, 'plugin', 'plugins', '' );
		foreach ( (array) $wp_theme_directories as $dir ) {
			$roots[] = array( $dir, 'theme', 'themes', '' );
		}
		$roots[] = array( ABSPATH . 'wp-includes', 'core', 'wp-includes', '' );
		$roots[] = array( ABSPATH . 'wp-admin', 'core', 'wp-admin', '' );
		$roots[] = array( WP_CONTENT_DIR, 'other', '', '' );

		$this->roots = array();
		foreach ( $roots as list( $dir, $kind, $prefix, $fixed ) ) {
			foreach ( array_unique( array( (string) $dir, (string) realpath( (string) $dir ) ) ) as $path ) {
				if ( '' !== $path ) {
					$this->roots[] = array( untrailingslashit( wp_normalize_path( $path ) ), $kind, $prefix, $fixed );
				}
			}
		}
		return $this->roots;
	}

	/**
	 * Folders by address without scheme, the most specific first.
	 *
	 * @return array<string, string>
	 */
	private static function bases(): array {
		$bases = array(
			plugins_url( '', WPMU_PLUGIN_DIR . '/file.php' ) => WPMU_PLUGIN_DIR,
			plugins_url()          => WP_PLUGIN_DIR,
			get_theme_root_uri()   => get_theme_root(),
			content_url()          => WP_CONTENT_DIR,
			includes_url()         => ABSPATH . 'wp-includes',
			site_url( 'wp-admin' ) => ABSPATH . 'wp-admin',
		);
		$clean = array();
		foreach ( $bases as $url => $dir ) {
			$clean[ untrailingslashit( self::without_scheme( $url ) ) ] = untrailingslashit( wp_normalize_path( $dir ) );
		}
		return $clean;
	}

	/**
	 * Address without http or https, because a site can mix them.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function without_scheme( string $url ): string {
		return (string) preg_replace( '#^(https?:)?//#i', '', $url );
	}
}
