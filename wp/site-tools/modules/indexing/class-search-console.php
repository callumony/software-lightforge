<?php
/**
 * Google Search Console: sitemap and index status.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Indexing;

use Liteforge\SiteTools\Connections\Connections;
use Liteforge\SiteTools\Connections\Google;
use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the Google key and property from the Connections feature.
 */
final class Search_Console {

	public const RESULT  = '_lfst_google_index';
	public const CHECKED = '_lfst_google_checked';

	private const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

	/**
	 * Chosen property, or an empty string when Google is not connected.
	 *
	 * @return string
	 */
	public static function property(): string {
		return Plugin::is_enabled( 'connections' ) && class_exists( Google::class ) && '' !== Google::account() ? (string) Connections::settings()['google']['site'] : '';
	}

	/**
	 * Address of the sitemap at Google.
	 *
	 * @param string $sitemap Address of the sitemap.
	 * @return string
	 */
	private static function sitemap_url( string $sitemap ): string {
		return Google::SEARCH . '/' . rawurlencode( self::property() ) . '/sitemaps/' . rawurlencode( $sitemap );
	}

	/**
	 * Submits the sitemap.
	 *
	 * @param string $sitemap Address of the sitemap.
	 * @return true|\WP_Error
	 */
	public static function submit( string $sitemap ) {
		$result = Google::request( 'PUT', self::sitemap_url( $sitemap ) );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), $result->get_error_message() . ' ' . __( 'To submit a sitemap, the service account needs the permission "Full" in Search Console.', 'liteforge-site-tools' ), array( 'status' => 502 ) );
		}
		return true;
	}

	/**
	 * What Google knows about the sitemap.
	 *
	 * @param string $sitemap Address of the sitemap.
	 * @return array{submitted: string, read: string, errors: int, warnings: int}|\WP_Error
	 */
	public static function sitemap( string $sitemap ) {
		$data = Google::request( 'GET', self::sitemap_url( $sitemap ) );
		return is_wp_error( $data ) ? $data : array(
			'submitted' => self::date( $data['lastSubmitted'] ?? '' ),
			'read'      => self::date( $data['lastDownloaded'] ?? '' ),
			'errors'    => (int) ( $data['errors'] ?? 0 ),
			'warnings'  => (int) ( $data['warnings'] ?? 0 ),
		);
	}

	/**
	 * Asks Google whether a page is indexed, and stores the answer.
	 *
	 * @param \WP_Post $post Post.
	 * @return true|\WP_Error
	 */
	public static function check( \WP_Post $post ) {
		$data = Google::request(
			'POST',
			self::INSPECT,
			array(
				'inspectionUrl' => (string) get_permalink( $post ),
				'siteUrl'       => self::property(),
				'languageCode'  => get_bloginfo( 'language' ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$result = $data['inspectionResult'] ?? array();
		$index  = $result['indexStatusResult'] ?? array();
		$text   = static fn( string $key ): string => sanitize_text_field( (string) ( $index[ $key ] ?? '' ) );
		update_post_meta(
			$post->ID,
			self::RESULT,
			array(
				'verdict'   => $text( 'verdict' ),
				'state'     => $text( 'coverageState' ),
				'crawled'   => (int) strtotime( $text( 'lastCrawlTime' ) ),
				'canonical' => sanitize_url( (string) ( $index['googleCanonical'] ?? '' ), array( 'http', 'https' ) ),
				'link'      => sanitize_url( (string) ( $result['inspectionResultLink'] ?? '' ), array( 'https' ) ),
			)
		);
		update_post_meta( $post->ID, self::CHECKED, time() );
		return true;
	}

	/**
	 * Formats a date from Google.
	 *
	 * @param mixed $date Date text.
	 * @return string
	 */
	private static function date( $date ): string {
		$time = is_string( $date ) ? strtotime( $date ) : false;
		return $time ? (string) wp_date( get_option( 'date_format' ), $time ) : '';
	}
}
