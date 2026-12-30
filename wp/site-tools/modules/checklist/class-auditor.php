<?php
/**
 * Runs the checks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * Runs every active check on one piece of content. Nothing is changed or stored here.
 */
final class Auditor {

	/**
	 * Runs the checks.
	 *
	 * @param Content $content Content.
	 * @return array{failed: int, warnings: int, passed: int, skipped: int, errors: int, checks: array<int, array>} failed
	 *         counts must-haves, warnings counts nice-to-haves. Each check has id, title, kind, level, status, message,
	 *         issues and more.
	 */
	public static function run( Content $content ): array {
		$audit  = array(
			'failed'   => 0,
			'warnings' => 0,
			'passed'   => 0,
			'skipped'  => 0,
			'errors'   => 0,
			'checks'   => array(),
		);
		$counts = array(
			'pass'  => 'passed',
			'skip'  => 'skipped',
			'error' => 'errors',
		);
		foreach ( Checks::active( $content->type() ) as $check ) {
			try {
				$result = Result::clean( call_user_func( $check['callback'], $content, 'check' === $check['kind'] ? $check['options'] : $check ) );
			} catch ( \Throwable $error ) {
				// A check with a fault must never stop anybody from publishing.
				$result            = Result::clean( null );
				$result['message'] = __( 'This check could not run, so it was left out.', 'liteforge-site-tools' );
				$result['error']   = Result::brief( $error->getMessage(), 300 );
			}
			$key              = $counts[ $result['status'] ] ?? ( 'must' === $check['level'] ? 'failed' : 'warnings' );
			$audit['checks'][] = array(
				'id'    => $check['id'],
				'title' => $check['title'],
				'kind'  => $check['kind'],
				'level' => $check['level'],
			) + $result;
			++$audit[ $key ];
		}
		return $audit;
	}

	/**
	 * Names of the must-haves that failed.
	 *
	 * @param array $audit Result of run().
	 * @return array<string, string> Titles by check identifier.
	 */
	public static function missing( array $audit ): array {
		$failed = array_filter( $audit['checks'], static fn( array $check ): bool => 'must' === $check['level'] && 'fail' === $check['status'] );
		return array_column( $failed, 'title', 'id' );
	}
}
