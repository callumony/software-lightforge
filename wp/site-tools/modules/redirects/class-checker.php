<?php
/**
 * Checks before saving.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Finds loops, chains, duplicates and conflicts, and suggests a fix for each.
 *
 * An issue is an array with level (error or warning), code, message, and optionally:
 * fix   - label plus what to send with the next save: values (changed fields), remove (redirects to delete first) or
 *         retarget (true to update redirects that lead here);
 * link  - label and url of a screen that helps.
 */
final class Checker {

	/**
	 * Checks one redirect against all others.
	 *
	 * @param Rule   $rule   Redirect about to be saved.
	 * @param Rule[] $others Every other redirect.
	 * @return array<int, array<string, mixed>> Issues.
	 */
	public static function issues( Rule $rule, array $others ): array {
		$issues = array();
		foreach ( $others as $other ) {
			if ( $other->hash() === $rule->hash() ) {
				/* translators: %s: existing redirect, as old address and new address. */
				$issue        = self::issue( 'error', 'duplicate', sprintf( __( 'This old address already has a redirect: %s.', 'liteforge-site-tools' ), $other->label() ) );
				$issue['fix'] = array(
					'label'  => __( 'Replace the existing redirect', 'liteforge-site-tools' ),
					'remove' => array( $other->id ),
				);
				return array( $issue );
			}
		}
		if ( ! $rule->enabled ) {
			return $issues;
		}
		_prime_post_caches( array_filter( array_map( static fn( Rule $r ): int => $r->post_id, array_merge( $others, array( $rule ) ) ) ), false, false );
		$source = new Memory_Source( array_merge( $others, array( $rule ) ) );
		$path   = self::path_issue( $rule, $source );
		if ( $path ) {
			$issues[] = $path;
			if ( 'error' === $path['level'] ) {
				return $issues;
			}
		}
		$leading = self::leading_here( $rule, $others );
		if ( $leading ) {
			$issue        = self::issue(
				'warning',
				'chain_before',
				/* translators: %d: number of redirects. */
				sprintf( _n( '%d other redirect leads to this old address, so visitors would be redirected twice.', '%d other redirects lead to this old address, so visitors would be redirected twice.', count( $leading ), 'liteforge-site-tools' ), count( $leading ) )
			);
			$issue['fix'] = array(
				'label'    => __( 'Send them straight to the new address', 'liteforge-site-tools' ),
				'retarget' => true,
			);
			$issues[]     = $issue;
		}
		return array_merge( $issues, self::live_issues( $rule ), self::target_issues( $rule ) );
	}

	/**
	 * Builds an issue.
	 *
	 * @param string $level   error or warning.
	 * @param string $code    Identifier.
	 * @param string $message Translated explanation.
	 * @return array<string, mixed>
	 */
	private static function issue( string $level, string $code, string $message ): array {
		return array(
			'level'   => $level,
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * Follows a redirect and reports a loop or a chain.
	 *
	 * @param Rule   $rule   Redirect, included in the source.
	 * @param Source $source All redirects.
	 * @param bool   $core   Whether to include redirects WordPress makes for renamed posts, which costs two queries.
	 * @return array<string, mixed>|null
	 */
	public static function path_issue( Rule $rule, Source $source, bool $core = true ): ?array {
		if ( 410 === $rule->status || ! $rule->enabled ) {
			return null;
		}
		$chain = null;
		foreach ( self::examples( $rule ) as list( $path, $query, $captures ) ) {
			$url  = $rule->resolve( $captures, $query );
			$next = null === $url ? null : Path::local( $url );
			if ( ! $next ) {
				continue;
			}
			if ( 'exact' === $rule->kind && Matcher::state( $next['path'], $next['query'] ) === Matcher::state( $path, $query ) ) {
				return self::issue( 'error', 'self', $next['path'] === $path ? __( 'The old and new address are the same, so this would loop.', 'liteforge-site-tools' ) : __( 'The addresses differ only by the slash at the end. WordPress already corrects that slash, so this would loop.', 'liteforge-site-tools' ) );
			}
			$trace = Matcher::trace( $source, $next['path'], $next['query'], $core ? array( self::class, 'core_redirect' ) : null );
			// Following starts at the new address, so coming back to this redirect also means a loop.
			$used = array_filter( array_column( $trace['steps'], 'rule' ) );
			if ( 'loop' === $trace['end'] || in_array( $rule, $used, true ) ) {
				return self::loop( $rule, $used );
			}
			$last = end( $trace['steps'] );
			if ( $last && ! $chain ) {
				$chain = self::chain( $rule, $last, count( $trace['steps'] ) );
			}
		}
		return $chain;
	}

	/**
	 * Example requests that a redirect matches.
	 *
	 * @param Rule $rule Redirect.
	 * @return array<int, array{0: string, 1: string, 2: string[]}> Path, query and captured parts.
	 */
	private static function examples( Rule $rule ): array {
		if ( 'exact' === $rule->kind ) {
			return array( array( $rule->path(), $rule->query(), array() ) );
		}
		$examples = array();
		foreach ( array( 'lfst-example', '1', '2020' ) as $text ) {
			$path = str_replace( '*', $text, $rule->path() );
			// A pattern cannot be turned into an address, so only its new address is followed.
			$examples[] = array( 'regex' === $rule->kind ? '/' : $path, $rule->query(), array_fill( 0, max( 1, $rule->captures() ), $text ) );
		}
		return $examples;
	}

	/**
	 * Describes a loop.
	 *
	 * @param Rule   $rule Redirect being checked.
	 * @param Rule[] $used Redirects on the way.
	 * @return array<string, mixed>
	 */
	private static function loop( Rule $rule, array $used ): array {
		$others = array_values( array_filter( $used, static fn( Rule $other ): bool => $other !== $rule ) );
		if ( ! $others ) {
			return self::issue( 'error', 'loop', __( 'The new address leads back to the old one, so visitors would go round in circles. Choose another new address.', 'liteforge-site-tools' ) );
		}
		$issue = self::issue(
			'error',
			'loop',
			/* translators: %s: another redirect, as old address and new address. */
			sprintf( __( 'This would loop, because another redirect leads back here: %s.', 'liteforge-site-tools' ), $others[0]->label() )
		);
		if ( $others[0]->id ) {
			$issue['fix'] = array(
				'label'  => __( 'Delete the other redirect and save this one', 'liteforge-site-tools' ),
				'remove' => array( $others[0]->id ),
			);
		}
		return $issue;
	}

	/**
	 * Describes a chain.
	 *
	 * @param Rule                 $rule  Redirect being checked.
	 * @param array<string, mixed> $last  Last step, see Matcher::find().
	 * @param int                  $steps Number of further redirects.
	 * @return array<string, mixed>
	 */
	private static function chain( Rule $rule, array $last, int $steps ): array {
		if ( '' === $last['url'] ) {
			return self::issue( 'warning', 'target_gone', __( 'The new address is marked as gone, so visitors would see an error page. Choose another new address.', 'liteforge-site-tools' ) );
		}
		$issue = self::issue(
			'warning',
			'chain',
			/* translators: 1: number of redirects, 2: final address. */
			sprintf( _n( 'The new address has %1$d redirect of its own and ends at %2$s.', 'The new address has %1$d redirects of its own and ends at %2$s.', $steps, 'liteforge-site-tools' ), $steps, rawurldecode( $last['url'] ) )
		);
		if ( 'exact' === $rule->kind ) {
			$post_id      = $last['rule'] ? $last['rule']->post_id : url_to_postid( $last['url'] );
			$issue['fix'] = array(
				'label'  => __( 'Go straight to the final address', 'liteforge-site-tools' ),
				'values' => array(
					'postId' => $post_id,
					'target' => $post_id ? '' : ( $last['next'] ? Path::url( $last['next']['path'], $last['next']['query'] ) : $last['url'] ),
				),
			);
		}
		return $issue;
	}

	/**
	 * Address WordPress redirects a renamed post to.
	 *
	 * @param string $path Path in stored form.
	 * @return string Address, or an empty string.
	 */
	public static function core_redirect( string $path ): string {
		global $wpdb;
		$slug = sanitize_title_for_query( basename( Path::slashless( $path ) ) );
		if ( '' === $slug || url_to_postid( Path::url( $path ) ) ) {
			return '';
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_old_slug' AND meta_value = %s LIMIT 1", $slug ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $id || ! is_post_publicly_viewable( $id ) ) {
			return '';
		}
		$url   = (string) get_permalink( $id );
		$local = Path::local( $url );
		// The rest of the address must agree, because WordPress only replaces the last part.
		return $local && dirname( Path::slashless( $local['path'] ) ) === dirname( Path::slashless( $path ) ) ? $url : '';
	}

	/**
	 * Redirects whose new address is the old address of this one.
	 *
	 * @param Rule   $rule   Redirect about to be saved.
	 * @param Rule[] $others Every other redirect.
	 * @return Rule[]
	 */
	public static function leading_here( Rule $rule, array $others ): array {
		if ( 'exact' !== $rule->kind || 410 === $rule->status ) {
			return array();
		}
		$found = array();
		foreach ( $others as $other ) {
			if ( ! $other->enabled || 410 === $other->status || $other->captures() ) {
				continue;
			}
			$url  = $other->resolve( array(), '' );
			$next = null === $url ? null : Path::local( $url );
			if ( $next && null !== $rule->match( $next['path'], $next['query'] ) ) {
				$found[] = $other;
			}
		}
		return $found;
	}

	/**
	 * Warns when a redirect hides content or cannot work because of a file.
	 *
	 * @param Rule $rule Redirect.
	 * @return array<int, array<string, mixed>>
	 */
	private static function live_issues( Rule $rule ): array {
		if ( 'exact' !== $rule->kind ) {
			$ids = Live::matching( $rule );
			if ( ! $ids ) {
				return array();
			}
			$names = implode( ', ', array_map( static fn( int $id ): string => wp_strip_all_tags( get_the_title( $id ) ), array_slice( $ids, 0, 3 ) ) );
			$text  = sprintf(
				/* translators: 1: number of pages, 2: names of up to three pages. */
				_n( 'Visitors would no longer reach %1$d page on this site: %2$s.', 'Visitors would no longer reach %1$d pages on this site, including %2$s.', count( $ids ), 'liteforge-site-tools' ),
				count( $ids ),
				$names
			);
			return array( self::issue( 'warning', 'live', $text . ( Live::is_complete() ? '' : ' ' . __( 'Only the newest 5,000 pages were checked.', 'liteforge-site-tools' ) ) ) );
		}
		if ( Live::is_file( $rule->path() ) ) {
			return array( self::issue( 'warning', 'file', __( 'A file exists at this address on the server. The server delivers it without asking WordPress, so the redirect works only after you remove the file.', 'liteforge-site-tools' ) ) );
		}
		$page = Live::at( $rule->path(), $rule->query() );
		if ( ! $page ) {
			return array();
		}
		/* translators: %s: page title. */
		$issue = self::issue( 'warning', 'live', sprintf( __( 'This address is in use by: %s. Visitors could no longer open it.', 'liteforge-site-tools' ), $page['title'] ) );
		if ( '' !== $page['edit'] ) {
			$issue['link'] = array(
				'label' => __( 'Open it to change its address instead', 'liteforge-site-tools' ),
				'url'   => $page['edit'],
			);
		}
		return array( $issue );
	}

	/**
	 * Warns when the target page is not public.
	 *
	 * @param Rule $rule Redirect.
	 * @return array<int, array<string, mixed>>
	 */
	private static function target_issues( Rule $rule ): array {
		if ( ! $rule->post_id || is_post_publicly_viewable( $rule->post_id ) ) {
			return array();
		}
		return array( self::issue( 'warning', 'target_hidden', __( 'The chosen page is not published. The redirect starts working when it is.', 'liteforge-site-tools' ) ) );
	}
}
