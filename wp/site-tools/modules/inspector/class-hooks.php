<?php
/**
 * Marks what is printed by hooks that write directly into the page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Prints a mark between the priorities of a hook. When one function ran in between, the source is certain. When several
 * ran, all of them are listed.
 */
final class Hooks {

	/**
	 * Creates the watcher.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param Owners   $owners   Owner lookup.
	 */
	public function __construct( private Recorder $recorder, private Owners $owners ) {}

	/**
	 * Watches a hook that prints inside the page body.
	 *
	 * @param string $hook Hook name.
	 * @return void
	 */
	public function watch( string $hook ): void {
		add_action( $hook, array( $this, 'begin' ), PHP_INT_MIN );
	}

	/**
	 * Adds a mark after each priority that the running hook is about to use.
	 *
	 * @return void
	 */
	public function begin(): void {
		global $wp_filter;
		$hook = current_action();
		$used = array();
		foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $priority => $callbacks ) {
			if ( PHP_INT_MIN === $priority || PHP_INT_MAX === $priority ) {
				continue;
			}
			$used[ $priority ] = array_values( array_map( fn( $callback ) => $this->owners->of_callback( $callback['function'] ), $callbacks ) );
		}
		$priorities = array_keys( $used );
		foreach ( $priorities as $i => $priority ) {
			$next = $priorities[ $i + 1 ] ?? null;
			add_action(
				$hook,
				function () use ( $hook, $next, $used ) {
					$this->boundary( $hook, $next, $used );
				},
				$priority
			);
		}
		if ( $priorities ) {
			echo $this->recorder->hook_starts( $hook, $priorities[0], $used[ $priorities[0] ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- A comment with a number.
		}
	}

	/**
	 * Prints the marks between two priorities.
	 *
	 * @param string                                       $hook Hook name.
	 * @param int|null                                     $next Next priority, or null after the last one.
	 * @param array<int, array<int, array<string, mixed>>> $used Functions by priority.
	 * @return void
	 */
	private function boundary( string $hook, ?int $next, array $used ): void {
		echo $this->recorder->hook_ends( $hook ); // phpcs:ignore WordPress.Security.EscapeOutput -- A comment with a number.
		if ( null !== $next ) {
			echo $this->recorder->hook_starts( $hook, $next, $used[ $next ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- A comment with a number.
		}
	}
}
