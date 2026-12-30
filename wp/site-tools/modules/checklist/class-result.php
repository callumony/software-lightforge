<?php
/**
 * Results of a check.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the value that a check returns.
 */
final class Result {

	/** Most problems listed for one check. */
	public const LIMIT = 25;

	/**
	 * The content is fine.
	 *
	 * @param string $message Optional detail, such as the number that was measured.
	 * @return array{status: string, message: string, issues: array}
	 */
	public static function pass( string $message = '' ): array {
		return self::make( 'pass', $message );
	}

	/**
	 * The content has a problem.
	 *
	 * @param string $message What is wrong and how to fix it, for a person who does not write code.
	 * @param array  $issues  Places with the problem, built with issue().
	 * @return array{status: string, message: string, issues: array}
	 */
	public static function fail( string $message, array $issues = array() ): array {
		return self::make( 'fail', $message, $issues );
	}

	/**
	 * The check does not apply, or the answer cannot be known.
	 *
	 * @param string $message Reason.
	 * @return array{status: string, message: string, issues: array}
	 */
	public static function skip( string $message ): array {
		return self::make( 'skip', $message );
	}

	/**
	 * Fails when there are problems and passes otherwise.
	 *
	 * @param array  $issues  Places with the problem.
	 * @param string $message Message used when there are any.
	 * @return array{status: string, message: string, issues: array}
	 */
	public static function from( array $issues, string $message ): array {
		return $issues ? self::fail( $message, $issues ) : self::pass();
	}

	/**
	 * One place with a problem.
	 *
	 * @param string      $message What is wrong here.
	 * @param int[]|null  $block   Position of the block: its number at each level, starting at 0.
	 * @param string      $target  Where to fix it when it is not a block: title, slug, excerpt, featured, category, tags,
	 *                             seo, social or item.
	 * @param string|null $image   Key of an image that can be marked as decorative.
	 * @return array{message: string, block: int[]|null, target: string, image: string|null}
	 */
	public static function issue( string $message, ?array $block = null, string $target = '', ?string $image = null ): array {
		return array(
			'message' => $message,
			'block'   => $block ? array_map( 'intval', array_values( $block ) ) : null,
			'target'  => $target,
			'image'   => $image,
		);
	}

	/**
	 * Shortens text for use inside a message.
	 *
	 * @param string $text   Text.
	 * @param int    $length Most characters.
	 * @return string
	 */
	public static function brief( string $text, int $length = 60 ): string {
		return mb_strlen( $text ) > $length ? mb_substr( $text, 0, $length - 1 ) . '…' : $text;
	}

	/**
	 * Makes a value returned by any check safe to store and show.
	 *
	 * @param mixed $result Value returned by a check.
	 * @return array{status: string, message: string, issues: array, more: int}
	 */
	public static function clean( $result ): array {
		if ( is_bool( $result ) ) {
			$result = array( 'status' => $result ? 'pass' : 'fail' );
		}
		if ( is_wp_error( $result ) ) {
			$result = self::fail( $result->get_error_message() );
		}
		if ( ! is_array( $result ) || ! in_array( $result['status'] ?? '', array( 'pass', 'fail', 'skip', 'error' ), true ) ) {
			return self::make( 'error', __( 'This check gave no usable answer, so it was left out.', 'liteforge-site-tools' ) ) + array( 'more' => 0 );
		}
		$issues = array();
		$given  = array_values( array_filter( is_array( $result['issues'] ?? null ) ? $result['issues'] : array(), 'is_array' ) );
		foreach ( array_slice( $given, 0, self::LIMIT ) as $issue ) {
			$issues[] = self::issue(
				self::brief( self::plain( (string) ( $issue['message'] ?? '' ) ), 500 ),
				is_array( $issue['block'] ?? null ) ? $issue['block'] : null,
				sanitize_key( (string) ( $issue['target'] ?? '' ) ),
				isset( $issue['image'] ) ? self::brief( (string) $issue['image'], 64 ) : null
			);
		}
		return self::make( $result['status'], self::brief( self::plain( (string) ( $result['message'] ?? '' ) ), 1000 ), $issues ) + array( 'more' => max( 0, count( $given ) - self::LIMIT ) );
	}

	/**
	 * Removes markup and control characters. Every screen escapes the text again.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', wp_check_invalid_utf8( $text ) ) );
	}

	/**
	 * Builds a result.
	 *
	 * @param string $status  One of pass, fail, skip or error.
	 * @param string $message Message.
	 * @param array  $issues  Places with the problem.
	 * @return array{status: string, message: string, issues: array}
	 */
	private static function make( string $status, string $message, array $issues = array() ): array {
		return array(
			'status'  => $status,
			'message' => $message,
			'issues'  => $issues,
		);
	}
}
