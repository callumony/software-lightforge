<?php
/**
 * Detection of other plugins that print search or social metadata.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which plugin owns each metadata output, so every tag has exactly one source.
 */
final class Providers {

	public const OUTPUTS = array( 'title', 'description', 'canonical', 'robots', 'sitemap', 'open_graph', 'x_card' );

	/**
	 * Known plugins with the constant and plugin folders that identify them, and the outputs they print.
	 *
	 * @return array<string, array{name: string, constant: string, folders: string[], outputs: string[]}>
	 */
	public static function known(): array {
		$suites = array(
			'yoast'       => array( 'Yoast SEO', 'WPSEO_VERSION', array( 'wordpress-seo', 'wordpress-seo-premium' ) ),
			'rank-math'   => array( 'Rank Math', 'RANK_MATH_VERSION', array( 'seo-by-rank-math' ) ),
			'aioseo'      => array( 'All in One SEO', 'AIOSEO_VERSION', array( 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro' ) ),
			'seopress'    => array( 'SEOPress', 'SEOPRESS_VERSION', array( 'wp-seopress' ) ),
			'tsf'         => array( 'The SEO Framework', 'THE_SEO_FRAMEWORK_VERSION', array( 'autodescription' ) ),
			'slim-seo'    => array( 'Slim SEO', 'SLIM_SEO_VER', array( 'slim-seo' ) ),
			'squirrly'    => array( 'Squirrly SEO', 'SQ_VERSION', array( 'squirrly-seo' ) ),
			'smartcrawl'  => array( 'SmartCrawl', 'SMARTCRAWL_VERSION', array( 'smartcrawl-seo', 'wpmu-dev-seo' ) ),
		);
		$known  = array();
		foreach ( $suites as $id => $suite ) {
			$known[ $id ] = array(
				'name'     => $suite[0],
				'constant' => $suite[1],
				'folders'  => $suite[2],
				'outputs'  => self::OUTPUTS,
			);
		}
		$known['webdados-og'] = array(
			'name'     => 'Open Graph and Twitter Card Tags',
			'constant' => '',
			'folders'  => array( 'wonderm00ns-simple-facebook-open-graph-tags' ),
			'outputs'  => array( 'open_graph', 'x_card' ),
		);
		/**
		 * Filters the plugins that are treated as owners of search and social metadata.
		 *
		 * @param array $known Providers keyed by identifier: name, constant, folders, outputs.
		 */
		return apply_filters( 'lfst_seo_providers', $known );
	}

	/**
	 * Name of the active plugin that prints an output.
	 *
	 * @param string $output One of the OUTPUTS identifiers.
	 * @return string Plugin name, or an empty string when none is active.
	 */
	public static function active( string $output ): string {
		static $active = null;
		if ( null === $active ) {
			$plugins = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			$folders = array_map( static fn( $file ) => strtok( (string) $file, '/' ), $plugins );
			$active  = array_filter(
				self::known(),
				static fn( array $p ) => ( $p['constant'] && defined( $p['constant'] ) ) || array_intersect( $p['folders'], $folders )
			);
		}
		foreach ( $active as $provider ) {
			if ( in_array( $output, $provider['outputs'], true ) ) {
				return $provider['name'];
			}
		}
		return '';
	}

	/**
	 * Whether the SEO or social module prints an output.
	 *
	 * @param string $output One of the OUTPUTS identifiers.
	 * @param string $mode   Owner's setting: auto, site-tools (always) or off.
	 * @return bool
	 */
	public static function owns( string $output, string $mode ): bool {
		return 'site-tools' === $mode || ( 'auto' === $mode && '' === self::active( $output ) );
	}

	/**
	 * Schema for the setting that picks an output's owner.
	 *
	 * @param string $title Translated name of the output.
	 * @return array<string, mixed>
	 */
	public static function schema( string $title ): array {
		return array(
			'type'      => 'string',
			'title'     => $title,
			'enum'      => array( 'auto', 'site-tools', 'off' ),
			'enumNames' => array(
				__( 'Automatic', 'liteforge-site-tools' ),
				__( 'Always', 'liteforge-site-tools' ),
				__( 'Off', 'liteforge-site-tools' ),
			),
			'default'   => 'auto',
		);
	}

	/**
	 * Current owner of each output, for the admin screens.
	 *
	 * @param array<string, string> $modes Setting per output identifier.
	 * @return array<string, array{provider: string, owned: bool}>
	 */
	public static function report( array $modes ): array {
		$report = array();
		foreach ( $modes as $output => $mode ) {
			$report[ $output ] = array(
				'provider' => self::active( $output ),
				'owned'    => self::owns( $output, $mode ),
			);
		}
		return $report;
	}
}
