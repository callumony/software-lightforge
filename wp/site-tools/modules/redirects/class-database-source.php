<?php
/**
 * Saved redirects.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the autoloaded index first and the table only when a redirect may exist.
 */
final class Database_Source implements Source {

	/**
	 * Index, see Store::index().
	 *
	 * @var array<string, mixed>
	 */
	private array $index;

	/**
	 * Reads the index.
	 */
	public function __construct() {
		$this->index = Store::index();
	}

	/**
	 * Whether there are no active redirects.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return ! $this->index;
	}

	/**
	 * Lengths of the fixed text before the first * in wildcard redirects.
	 *
	 * @return int[]
	 */
	public function lengths(): array {
		return $this->index['lengths'] ?? array();
	}

	/**
	 * Whether any redirect requires query parameters.
	 *
	 * @return bool
	 */
	public function has_queries(): bool {
		return $this->index['queries'] ?? false;
	}

	/**
	 * Redirects with one of the given lookup keys.
	 *
	 * @param string[] $keys Lookup keys.
	 * @return Rule[]
	 */
	public function find( array $keys ): array {
		return Store::by_keys( Store::possible( (string) base64_decode( $this->index['bits'] ?? '' ), $keys ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- See Store::rebuild().
	}

	/**
	 * Pattern redirects that match a path, in order of creation.
	 *
	 * @param string $path Path in stored form.
	 * @return iterable<Rule>
	 */
	public function patterns( string $path ): iterable {
		foreach ( $this->index['patterns'] ?? array() as list( $id, $pattern, $ignore_case ) ) {
			$rule = null === Pattern::run( $pattern, $ignore_case, $path ) ? null : Store::get( $id );
			if ( $rule && $rule->enabled ) {
				yield $rule;
			}
		}
	}
}
