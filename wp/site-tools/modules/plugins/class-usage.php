<?php
/**
 * Finds out what each plugin is used for.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Plugins;

defined( 'ABSPATH' ) || exit;

/**
 * Describes a plugin by what it adds to this site and where that is used.
 */
final class Usage {

	private const CACHE = 'lfst_plugin_usage';

	/**
	 * One line per active plugin, keyed by plugin file.
	 *
	 * @param bool $fresh Whether to measure again.
	 * @return array<string, string>
	 */
	public static function all( bool $fresh = false ): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		sort( $active );
		$key    = md5( (string) wp_json_encode( array( $active, get_locale() ) ) );
		$cached = get_transient( self::CACHE );
		if ( ! $fresh && is_array( $cached ) && ( $cached['key'] ?? '' ) === $key ) {
			return $cached['lines'];
		}
		$blocks     = self::blocks();
		$shortcodes = self::shortcodes();
		$types      = self::content_types();
		$lines      = array();
		foreach ( $active as $file ) {
			$folder         = self::folder( (string) $file );
			$lines[ $file ] = self::line( $blocks[ $folder ] ?? array(), $shortcodes[ $folder ] ?? array(), $types[ $folder ] ?? array() );
		}
		set_transient(
			self::CACHE,
			array(
				'key'   => $key,
				'lines' => $lines,
			),
			12 * HOUR_IN_SECONDS
		);
		return $lines;
	}

	/**
	 * Folder of a plugin, or the file name of a plugin without one.
	 *
	 * @param string $file Plugin file relative to the plugins folder.
	 * @return string
	 */
	private static function folder( string $file ): string {
		return explode( '/', wp_normalize_path( $file ) )[0];
	}

	/**
	 * Folder of the plugin that a file or address belongs to.
	 *
	 * @param string $path Full path or address.
	 * @return string Empty when it is not part of a plugin.
	 */
	private static function owner( string $path ): string {
		$path = wp_normalize_path( $path );
		foreach ( array( wp_normalize_path( WP_PLUGIN_DIR ), plugins_url(), (string) wp_parse_url( plugins_url(), PHP_URL_PATH ) ) as $base ) {
			if ( '' !== $base && str_starts_with( $path, $base . '/' ) ) {
				return explode( '/', substr( $path, strlen( $base ) + 1 ) )[0];
			}
		}
		return '';
	}

	/**
	 * File in which a callback is defined.
	 *
	 * @param mixed $callback Any callable.
	 * @return string
	 */
	private static function defined_in( $callback ): string {
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( $callback instanceof \Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) ) {
				$reflection = new \ReflectionClass( $callback );
			} else {
				return '';
			}
			return (string) $reflection->getFileName();
		} catch ( \ReflectionException $e ) {
			return '';
		}
	}

	/**
	 * Blocks that each plugin adds and that published content uses.
	 *
	 * @return array<string, array<string, int>> Pages per block title, by plugin folder.
	 */
	private static function blocks(): array {
		$found = array();
		$known = array();
		$names = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( str_starts_with( $name, 'core/' ) || str_starts_with( $name, 'liteforge/' ) ) {
				continue;
			}
			$folder = $type->render_callback ? self::owner( self::defined_in( $type->render_callback ) ) : '';
			foreach ( array_merge( $type->editor_script_handles, $type->script_handles, $type->view_script_handles, $type->style_handles, $type->editor_style_handles ) as $handle ) {
				if ( $folder ) {
					break;
				}
				$asset  = wp_scripts()->registered[ $handle ] ?? wp_styles()->registered[ $handle ] ?? null;
				$folder = $asset && is_string( $asset->src ) ? self::owner( $asset->src ) : '';
			}
			$space = explode( '/', $name )[0];
			// Blocks that are described only in JavaScript still share the first part of their name with the others.
			if ( $folder ) {
				$known[ $space ] = $folder;
			}
			$names[ $space ][ $name ] = $type->title ? $type->title : $name;
		}
		foreach ( $known as $space => $folder ) {
			foreach ( self::used_blocks( $space ) as $name => $count ) {
				$found[ $folder ][ $names[ $space ][ $name ] ?? $name ] = $count;
			}
		}
		return $found;
	}

	/**
	 * Counts published content per block of one family.
	 *
	 * @param string $space First part of the block names.
	 * @return array<string, int>
	 */
	private static function used_blocks( string $space ): array {
		global $wpdb;
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ( 'revision', 'attachment' ) AND post_content LIKE %s ORDER BY ID DESC LIMIT 500", '%' . $wpdb->esc_like( "<!-- wp:{$space}/" ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The result is cached by all().
		$count = array();
		foreach ( $rows as $content ) {
			preg_match_all( '#<!-- wp:(' . preg_quote( $space, '#' ) . '/[a-z0-9-]+)#', $content, $m );
			foreach ( array_unique( $m[1] ) as $name ) {
				$count[ $name ] = ( $count[ $name ] ?? 0 ) + 1;
			}
		}
		arsort( $count );
		return $count;
	}

	/**
	 * Shortcodes that each plugin adds and that published content uses.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function shortcodes(): array {
		global $shortcode_tags, $wpdb;
		$found = array();
		foreach ( (array) $shortcode_tags as $tag => $callback ) {
			$folder = self::owner( self::defined_in( $callback ) );
			if ( ! $folder ) {
				continue;
			}
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ( 'revision', 'attachment' ) AND post_content REGEXP %s", '\\[' . preg_quote( (string) $tag, '/' ) . '[] /=]' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The result is cached by all().
			if ( $count ) {
				$found[ $folder ][ "[$tag]" ] = $count;
			}
		}
		return $found;
	}

	/**
	 * Entries in content types that each plugin adds. The type is matched by the code that answers for it.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function content_types(): array {
		$found = array();
		foreach ( get_post_types( array( '_builtin' => false ), 'objects' ) as $type ) {
			$controller = $type->get_rest_controller();
			$folder     = $controller ? self::owner( self::defined_in( $controller ) ) : '';
			$folder     = $folder ? $folder : ( is_array( $type->register_meta_box_cb ) || $type->register_meta_box_cb instanceof \Closure ? self::owner( self::defined_in( $type->register_meta_box_cb ) ) : '' );
			if ( $folder ) {
				$total = array_sum( array_diff_key( (array) wp_count_posts( $type->name ), array_flip( array( 'trash', 'auto-draft' ) ) ) );
				if ( $total ) {
					$found[ $folder ][ $type->labels->name ] = (int) $total;
				}
			}
		}
		return $found;
	}

	/**
	 * Turns the counts into one short line.
	 *
	 * @param array<string, int> $blocks     Pages per block.
	 * @param array<string, int> $shortcodes Pages per shortcode.
	 * @param array<string, int> $types      Entries per content type.
	 * @return string
	 */
	private static function line( array $blocks, array $shortcodes, array $types ): string {
		$parts = array();
		$used  = $blocks + $shortcodes;
		if ( $used ) {
			arsort( $used );
			$most = max( $used );
			/* translators: 1: names of blocks or shortcodes, 2: number of pages. */
			$parts[] = sprintf( _n( '%1$s on %2$s page or template', '%1$s on up to %2$s pages and templates', $most, 'liteforge-site-tools' ), wp_sprintf( '%l', array_slice( array_keys( $used ), 0, 4 ) ), number_format_i18n( $most ) );
			if ( count( $used ) > 4 ) {
				$more = count( $used ) - 4;
				/* translators: %d: number of blocks. */
				$parts[] = sprintf( _n( '%d more block', '%d more blocks', $more, 'liteforge-site-tools' ), $more );
			}
		}
		foreach ( $types as $name => $total ) {
			/* translators: 1: content type, 2: number of entries. */
			$parts[] = sprintf( __( '%1$s (%2$s)', 'liteforge-site-tools' ), $name, number_format_i18n( $total ) );
		}
		return implode( ', ', $parts );
	}
}
