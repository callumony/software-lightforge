<?php
/**
 * Time and memory budget of one step.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Says when a step has to stop so that no request runs for long.
 */
final class Clock {

	/**
	 * When the step must stop.
	 *
	 * @var float
	 */
	private float $end;

	/**
	 * Most memory the step may use, in bytes.
	 *
	 * @var int
	 */
	private int $memory;

	/**
	 * Starts the clock.
	 *
	 * @param float $seconds Time allowed. Never more than a third of PHP's own limit.
	 */
	public function __construct( float $seconds ) {
		$limit        = (int) ini_get( 'max_execution_time' );
		$this->end    = microtime( true ) + ( $limit > 0 ? min( $seconds, $limit / 3 ) : $seconds );
		$memory       = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$this->memory = $memory > 0 ? (int) ( $memory * 0.7 ) : PHP_INT_MAX;
	}

	/**
	 * Whether the step must stop now.
	 *
	 * @return bool
	 */
	public function over(): bool {
		return microtime( true ) >= $this->end || memory_get_usage() > $this->memory;
	}
}
