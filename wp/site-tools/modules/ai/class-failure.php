<?php
/**
 * Failed request.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use WordPress\AiClient\Common\Exception\RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a reason through the AI client of WordPress, which only keeps the message of an exception.
 */
final class Failure extends RuntimeException {

	/**
	 * Builds a failure.
	 *
	 * @param string $reason Reason, see Reasons.
	 * @param int    $wait   Seconds the provider asked to wait.
	 * @return self
	 */
	public static function because( string $reason, int $wait = 0 ): self {
		return new self( "{$reason} {$wait}" );
	}

	/**
	 * Reads the reason back.
	 *
	 * @param string $message Message of the exception.
	 * @return array{0: string, 1: int} Reason and seconds.
	 */
	public static function read( string $message ): array {
		return preg_match( '/^([a-z_]+) (\d+)$/D', $message, $match ) ? array( $match[1], (int) $match[2] ) : array( 'unreadable', 0 );
	}
}
