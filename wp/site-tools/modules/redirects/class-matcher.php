<?php
/**
 * Matching.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the redirect for an address and follows where it leads.
 */
final class Matcher {

	/**
	 * Lookup keys under which a redirect for this address can be stored, see Rule::key().
	 *
	 * @param Source $source Redirects.
	 * @param string $path   Path in stored form.
	 * @param string $query  Raw query.
	 * @return string[]
	 */
	private static function keys( Source $source, string $path, string $query ): array {
		$folded = Path::fold( $path );
		$exact  = Path::slashless( $folded );
		$keys   = array( md5( "e:{$exact}" ) );
		if ( '' !== $query && $source->has_queries() ) {
			foreach ( array_unique( array_column( Path::params( $query ), 0 ) ) as $name ) {
				$keys[] = md5( "q:{$exact}?{$name}" );
			}
		}
		$folded .= str_ends_with( $folded, '/' ) ? '' : '/';
		foreach ( $source->lengths() as $length ) {
			if ( $length <= strlen( $folded ) ) {
				$keys[] = md5( 'w:' . substr( $folded, 0, $length ) );
			}
		}
		return $keys;
	}

	/**
	 * Finds the redirect for an address.
	 *
	 * Order: exact addresses with required parameters, other exact addresses, wildcards with the longest fixed text,
	 * then patterns. A redirect that would lead back to the same address, or to a page that is not public, is passed over.
	 *
	 * @param Source $source Redirects.
	 * @param string $path   Path in stored form.
	 * @param string $query  Raw query.
	 * @return array{rule: Rule, url: string, next: array{path: string, query: string, fragment: string}|null}|null
	 *         An empty url means 410. next is null when the address is on another site.
	 */
	public static function find( Source $source, string $path, string $query ): ?array {
		$rules = $source->find( self::keys( $source, $path, $query ) );
		$rank  = static fn( Rule $rule ): array => array(
			'exact' === $rule->kind ? 1 : 0,
			count( Path::params( $rule->query() ) ),
			'exact' === $rule->kind ? (int) ! $rule->ignore_case + (int) ! $rule->ignore_slash : strlen( $rule->prefix() ),
			strlen( $rule->path() ),
			-$rule->id,
		);
		usort( $rules, static fn( Rule $a, Rule $b ): int => $rank( $b ) <=> $rank( $a ) );
		foreach ( $rules as $rule ) {
			$found = self::apply( $rule, $path, $query );
			if ( $found ) {
				return $found;
			}
		}
		foreach ( $source->patterns( $path ) as $rule ) {
			$found = self::apply( $rule, $path, $query );
			if ( $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Applies one redirect to an address.
	 *
	 * @param Rule   $rule  Redirect.
	 * @param string $path  Path in stored form.
	 * @param string $query Raw query.
	 * @return array{rule: Rule, url: string, next: array{path: string, query: string, fragment: string}|null}|null
	 */
	private static function apply( Rule $rule, string $path, string $query ): ?array {
		$captures = $rule->match( $path, $query );
		if ( null === $captures ) {
			return null;
		}
		$url = 410 === $rule->status ? '' : $rule->resolve( $captures, $query );
		if ( null === $url ) {
			return null;
		}
		$next = '' === $url ? null : Path::local( $url );
		if ( $next && self::state( $next['path'], $next['query'] ) === self::state( $path, $query ) ) {
			return null;
		}
		return array(
			'rule' => $rule,
			'url'  => $url,
			'next' => $next,
		);
	}

	/**
	 * Identifies an address. A trailing slash makes no difference, because WordPress adds or removes it.
	 *
	 * @param string $path  Path in stored form.
	 * @param string $query Raw query.
	 * @return string
	 */
	public static function state( string $path, string $query ): string {
		return Path::slashless( $path ) . '?' . wp_json_encode( Path::params( $query ) );
	}

	/**
	 * Follows redirects from an address.
	 *
	 * @param Source        $source   Redirects.
	 * @param string        $path     Path in stored form.
	 * @param string        $query    Raw query.
	 * @param callable|null $fallback Called with a path when no redirect matches. Returns the address WordPress itself
	 *                                would redirect to, or an empty string.
	 * @return array{steps: array<int, array{rule: Rule|null, url: string, next: array|null}>, end: string}
	 *         end is page, external, gone or loop.
	 */
	public static function trace( Source $source, string $path, string $query, ?callable $fallback = null ): array {
		$steps = array();
		$seen  = array( self::state( $path, $query ) => true );
		for ( $i = 0; $i < 10; $i++ ) {
			$step = self::find( $source, $path, $query );
			if ( ! $step && $fallback ) {
				$url  = $fallback( $path );
				$step = '' === $url ? null : array(
					'rule' => null,
					'url'  => $url,
					'next' => Path::local( $url ),
				);
			}
			if ( ! $step ) {
				return array(
					'steps' => $steps,
					'end'   => 'page',
				);
			}
			$steps[] = $step;
			if ( ! $step['next'] ) {
				return array(
					'steps' => $steps,
					'end'   => '' === $step['url'] ? 'gone' : 'external',
				);
			}
			$path  = $step['next']['path'];
			$query = $step['next']['query'];
			$state = self::state( $path, $query );
			if ( isset( $seen[ $state ] ) ) {
				break;
			}
			$seen[ $state ] = true;
		}
		return array(
			'steps' => $steps,
			'end'   => 'loop',
		);
	}
}
