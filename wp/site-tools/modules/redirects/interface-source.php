<?php
/**
 * Where the matcher finds redirects.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies candidate redirects for a request.
 */
interface Source {

	/**
	 * Lengths of the fixed text before the first * in wildcard redirects.
	 *
	 * @return int[]
	 */
	public function lengths(): array;

	/**
	 * Whether any redirect requires query parameters.
	 *
	 * @return bool
	 */
	public function has_queries(): bool;

	/**
	 * Redirects with one of the given lookup keys.
	 *
	 * @param string[] $keys Lookup keys.
	 * @return Rule[]
	 */
	public function find( array $keys ): array;

	/**
	 * Pattern redirects that match a path, in order of creation.
	 *
	 * @param string $path Path in stored form.
	 * @return iterable<Rule>
	 */
	public function patterns( string $path ): iterable;
}
