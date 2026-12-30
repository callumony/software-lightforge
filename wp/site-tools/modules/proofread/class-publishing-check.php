<?php
/**
 * Result for the publishing checks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Proofread;

use Liteforge\SiteTools\Checklist\Checks;
use Liteforge\SiteTools\Checklist\Content;
use Liteforge\SiteTools\Checklist\Result;
use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Publishing checks run on the server, but only a browser can measure spelling. The browser therefore stores its result
 * together with a hash of the text it read. The check uses it for exactly that text and says "not known" for any other.
 */
final class Publishing_Check {

	/** Post meta: last result. */
	private const RESULT = '_lfst_proofread_result';

	/**
	 * Adds the check.
	 *
	 * @param array<string, array> $checks Checks.
	 * @return array<string, array>
	 */
	public static function add( $checks ): array {
		$checks              = (array) $checks;
		$checks['proofread'] = array(
			'title'    => __( 'Spelling and grammar', 'liteforge-site-tools' ),
			'help'     => __( 'Uses the last result of the panel "Spelling and grammar" in the editor. Text that was not checked there since its last change is left out, so this check alone cannot stop it from being published.', 'liteforge-site-tools' ),
			'levels'   => array(
				'post' => 'nice',
				'page' => 'nice',
			),
			'options'  => array(),
			'callback' => array( self::class, 'check' ),
		);
		return $checks;
	}

	/**
	 * Whether the publishing checks use the result for a post type.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public static function is_active( string $type ): bool {
		return Plugin::is_enabled( 'checklist' ) && class_exists( Checks::class ) && in_array( 'proofread', array_column( Checks::active( $type ), 'id' ), true );
	}

	/**
	 * Identifies one version of a text.
	 *
	 * @param string $title   Title.
	 * @param string $excerpt Excerpt.
	 * @param string $content Content.
	 * @return string
	 */
	public static function hash( string $title, string $excerpt, string $content ): string {
		return md5( $title . "\0" . $excerpt . "\0" . $content );
	}

	/**
	 * Stores a result measured in the browser.
	 *
	 * @param int     $post_id Post.
	 * @param string  $hash    Version of the text, from hash().
	 * @param int     $count   Number of findings.
	 * @param array[] $issues  The first findings: message, block (position) and target.
	 * @return void
	 */
	public static function store( int $post_id, string $hash, int $count, array $issues ): void {
		$clean = array();
		foreach ( array_slice( $issues, 0, 25 ) as $issue ) {
			$clean[] = array(
				'message' => mb_substr( sanitize_text_field( (string) ( $issue['message'] ?? '' ) ), 0, 300 ),
				'block'   => array_map( 'absint', (array) ( $issue['block'] ?? array() ) ),
				'target'  => sanitize_key( (string) ( $issue['target'] ?? '' ) ),
			);
		}
		$value = array(
			'hash'   => $hash,
			'count'  => $count,
			'issues' => $clean,
		);
		if ( get_post_meta( $post_id, self::RESULT, true ) !== $value ) {
			update_post_meta( $post_id, self::RESULT, wp_slash( $value ) );
		}
	}

	/**
	 * Answers the publishing check.
	 *
	 * @param Content $content Content being checked.
	 * @return array{status: string, message: string, issues: array}
	 */
	public static function check( Content $content ): array {
		$post  = $content->post();
		$saved = $post->ID ? get_post_meta( $post->ID, self::RESULT, true ) : null;
		if ( ! is_array( $saved ) || self::hash( $post->post_title, $post->post_excerpt, $post->post_content ) !== ( $saved['hash'] ?? '' ) ) {
			return Result::skip( __( 'Not known, because this version of the text has not been checked. Open the panel "Spelling and grammar" in the editor to check it.', 'liteforge-site-tools' ) );
		}
		$count = (int) $saved['count'];
		if ( ! $count ) {
			return Result::pass( Proofread::variant( $post->ID ) ? '' : __( 'Only the simple checks ran, because the text is not set to English.', 'liteforge-site-tools' ) );
		}
		$issues = array_map( static fn( array $issue ): array => Result::issue( $issue['message'], $issue['block'], $issue['target'] ), $saved['issues'] );
		/* translators: %d: number of possible mistakes. */
		return Result::fail( sprintf( _n( '%d possible mistake. The panel "Spelling and grammar" has suggestions.', '%d possible mistakes. The panel "Spelling and grammar" has suggestions.', $count, 'liteforge-site-tools' ), $count ), $issues );
	}
}
