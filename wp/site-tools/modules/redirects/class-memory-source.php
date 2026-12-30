<?php
/**
 * Redirects in memory.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Works on a list of redirects, so a change can be checked before it is saved.
 */
final class Memory_Source implements Source {

	/**
	 * Redirects by lookup key.
	 *
	 * @var array<string, Rule[]>
	 */
	private array $rules = array();

	/**
	 * Known prefix lengths, as keys.
	 *
	 * @var array<int, bool>
	 */
	private array $lengths = array();

	/**
	 * Pattern redirects.
	 *
	 * @var Rule[]
	 */
	private array $patterns = array();

	/**
	 * Indexes the list.
	 *
	 * @param Rule[] $rules Redirects. Those switched off are left out.
	 */
	public function __construct( array $rules ) {
		foreach ( $rules as $rule ) {
			if ( ! $rule->enabled ) {
				continue;
			}
			if ( 'regex' === $rule->kind ) {
				$this->patterns[] = $rule;
				continue;
			}
			$this->rules[ $rule->key() ][] = $rule;
			if ( 'wildcard' === $rule->kind ) {
				$this->lengths[ strlen( $rule->prefix() ) ] = true;
			}
		}
	}

	/**
	 * Lengths of the fixed text before the first * in wildcard redirects.
	 *
	 * @return int[]
	 */
	public function lengths(): array {
		return array_keys( $this->lengths );
	}

	/**
	 * Whether any redirect requires query parameters.
	 *
	 * @return bool
	 */
	public function has_queries(): bool {
		return true;
	}

	/**
	 * Redirects with one of the given lookup keys.
	 *
	 * @param string[] $keys Lookup keys.
	 * @return Rule[]
	 */
	public function find( array $keys ): array {
		return array_merge( array(), ...array_values( array_intersect_key( $this->rules, array_flip( $keys ) ) ) );
	}

	/**
	 * Pattern redirects that match a path, in order of creation.
	 *
	 * @param string $path Path in stored form.
	 * @return iterable<Rule>
	 */
	public function patterns( string $path ): iterable {
		foreach ( $this->patterns as $rule ) {
			if ( null !== $rule->match( $path, '' ) ) {
				yield $rule;
			}
		}
	}
}
