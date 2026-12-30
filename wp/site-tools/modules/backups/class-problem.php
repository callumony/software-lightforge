<?php
/**
 * Failure with a message for the site owner.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Stops a backup or restore. The message is translated, says what to do, and never holds a secret.
 */
final class Problem extends \RuntimeException {

	/**
	 * Machine-readable reason.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * HTTP status for REST replies.
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * Creates the failure.
	 *
	 * @param string $message Text for the owner.
	 * @param string $reason  Machine-readable reason.
	 * @param int    $status  HTTP status.
	 */
	public function __construct( string $message, string $reason = 'lfst_backup_problem', int $status = 409 ) {
		parent::__construct( $message );
		$this->reason = $reason;
		$this->status = $status;
	}

	/**
	 * Machine-readable reason.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * The same failure for WordPress functions and REST.
	 *
	 * @return \WP_Error
	 */
	public function to_error(): \WP_Error {
		return new \WP_Error( $this->reason, $this->getMessage(), array( 'status' => $this->status ) );
	}
}
