<?php
/**
 * One redirect.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Validates, matches and resolves a redirect.
 */
final class Rule {

	public const STATUSES = array( 301, 302, 307, 308, 410 );
	public const KINDS    = array( 'exact', 'wildcard', 'regex' );
	public const QUERIES  = array( 'ignore', 'require', 'pass' );

	private const MAX_SOURCE    = 1000;
	private const MAX_TARGET    = 2000;
	private const MAX_WILDCARDS = 3;

	/**
	 * Identifier, or 0 before the first save.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * How the old address is matched: exact, wildcard or regex.
	 *
	 * @var string
	 */
	public string $kind = 'exact';

	/**
	 * Old path in stored form, with its required query, or a pattern.
	 *
	 * @var string
	 */
	public string $source = '';

	/**
	 * New address: a path on this site or a full external address. Empty for page targets and 410.
	 *
	 * @var string
	 */
	public string $target = '';

	/**
	 * Target content, or 0.
	 *
	 * @var int
	 */
	public int $post_id = 0;

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public int $status = 301;

	/**
	 * Query handling: ignore, require or pass.
	 *
	 * @var string
	 */
	public string $query_mode = 'ignore';

	/**
	 * Whether a trailing slash makes no difference.
	 *
	 * @var bool
	 */
	public bool $ignore_slash = true;

	/**
	 * Whether capital letters make no difference.
	 *
	 * @var bool
	 */
	public bool $ignore_case = true;

	/**
	 * Whether the redirect is active.
	 *
	 * @var bool
	 */
	public bool $enabled = true;

	/**
	 * What created the redirect: manual, auto, import or setup.
	 *
	 * @var string
	 */
	public string $origin = 'manual';

	/**
	 * Times used.
	 *
	 * @var int
	 */
	public int $hits = 0;

	/**
	 * Last use in UTC, or an empty string.
	 *
	 * @var string
	 */
	public string $last_used = '';

	/**
	 * Creates a rule from a database row or trash bin copy.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$rule               = new self();
		$rule->id           = (int) ( $row['id'] ?? 0 );
		$rule->kind         = (string) ( $row['kind'] ?? 'exact' );
		$rule->source       = (string) ( $row['source'] ?? '' );
		$rule->target       = (string) ( $row['target'] ?? '' );
		$rule->post_id      = (int) ( $row['post_id'] ?? 0 );
		$rule->status       = (int) ( $row['status'] ?? 301 );
		$rule->query_mode   = (string) ( $row['query_mode'] ?? 'ignore' );
		$rule->ignore_slash = (bool) ( $row['ignore_slash'] ?? true );
		$rule->ignore_case  = (bool) ( $row['ignore_case'] ?? true );
		$rule->enabled      = (bool) ( $row['enabled'] ?? true );
		$rule->origin       = (string) ( $row['origin'] ?? 'manual' );
		$rule->hits         = (int) ( $row['hits'] ?? 0 );
		$rule->last_used    = (string) ( $row['last_used'] ?? '' );
		return $rule;
	}

	/**
	 * Column values.
	 *
	 * @return array<string, int|string|null>
	 */
	public function to_row(): array {
		return array(
			'id'           => $this->id,
			'kind'         => $this->kind,
			'source'       => $this->source,
			'target'       => $this->target,
			'post_id'      => $this->post_id,
			'status'       => $this->status,
			'query_mode'   => $this->query_mode,
			'ignore_slash' => (int) $this->ignore_slash,
			'ignore_case'  => (int) $this->ignore_case,
			'enabled'      => (int) $this->enabled,
			'origin'       => $this->origin,
			'hits'         => $this->hits,
			'last_used'    => '' === $this->last_used ? null : $this->last_used,
		);
	}

	/**
	 * Builds a rule from submitted values.
	 *
	 * @param array<string, mixed> $input Any of kind, source, target, post_id, status, query_mode, ignore_slash,
	 *                                    ignore_case, enabled.
	 * @param string               $by    Where the values come from. person: typed, so the home path of a site in a
	 *                                    subdirectory may be included, as in the browser's address bar. setup: found
	 *                                    while converting a site, so targets on another site are refused. stored: a
	 *                                    copy of a saved redirect.
	 * @return self|\WP_Error
	 */
	public static function make( array $input, string $by = 'person' ) {
		$rule = self::from_row( array_intersect_key( $input, array_flip( array( 'kind', 'post_id', 'status', 'query_mode', 'ignore_slash', 'ignore_case', 'enabled' ) ) ) );
		if ( ! in_array( $rule->kind, self::KINDS, true ) || ! in_array( $rule->query_mode, self::QUERIES, true ) ) {
			return self::error( 'source', __( 'Choose exact, wildcard or regex matching, and ignore, require or pass for parameters.', 'liteforge-site-tools' ) );
		}
		if ( ! in_array( $rule->status, self::STATUSES, true ) ) {
			return self::error( 'status', __( 'Use one of these status codes: 301, 302, 307, 308 or 410.', 'liteforge-site-tools' ) );
		}
		$problem = $rule->set_source( trim( (string) ( $input['source'] ?? '' ) ), 'person' === $by );
		if ( '' !== $problem ) {
			return self::error( 'source', $problem );
		}
		$problem = $rule->set_target( trim( (string) ( $input['target'] ?? '' ) ), $by );
		return '' === $problem ? $rule : self::error( 'target', $problem );
	}

	/**
	 * Creates a validation error for one field.
	 *
	 * @param string $field   Field name.
	 * @param string $message Translated message.
	 * @return \WP_Error
	 */
	private static function error( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'lfst_redirect_invalid',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * Validates and stores the old address.
	 *
	 * @param string $source Submitted address or pattern.
	 * @param bool   $typed  Whether a person typed it.
	 * @return string Translated problem, or an empty string.
	 */
	private function set_source( string $source, bool $typed ): string {
		if ( '' === $source ) {
			return __( 'Enter the old address.', 'liteforge-site-tools' );
		}
		if ( 'regex' === $this->kind ) {
			$this->source       = $source;
			$this->ignore_slash = true;
			if ( 'require' === $this->query_mode ) {
				return __( 'Patterns match the path only. Choose “Ignore” or “Pass on” for parameters.', 'liteforge-site-tools' );
			}
			return Pattern::problem( $source );
		}
		if ( ! preg_match( '//u', $source ) ) {
			return __( 'The old address contains invalid characters.', 'liteforge-site-tools' );
		}
		if ( preg_match( '#^(?:[a-z][a-z0-9+.\-]*:)?//#i', $source ) ) {
			$local = Path::local( $source );
			if ( null === $local ) {
				/* translators: %s: home address. */
				return sprintf( __( 'The old address must be on this site. It starts with %s.', 'liteforge-site-tools' ), Path::base() . '/' );
			}
			list( $path, $query, $fragment ) = array( $local['path'], $local['query'], $local['fragment'] );
		} else {
			list( $path, $query, $fragment ) = Path::split( $source );
			$path                            = Path::canonical( $path );
			$path                            = $typed ? Path::relative( $path ) ?? $path : $path;
		}
		if ( '' !== $fragment ) {
			return __( 'Remove the part after #. Browsers do not send it to the server, so it cannot be redirected.', 'liteforge-site-tools' );
		}
		if ( Path::has_dots( $path ) ) {
			return __( 'Remove the “.” and “..” parts from the old address. Browsers resolve them before they ask for the page.', 'liteforge-site-tools' );
		}
		$path  = (string) preg_replace( '/\*+/', '*', $path );
		$stars = substr_count( $path, '*' );
		if ( 'exact' === $this->kind && $stars ) {
			return __( 'To use * in the old address, choose “Wildcard”.', 'liteforge-site-tools' );
		}
		if ( 'wildcard' === $this->kind && ( ! $stars || $stars > self::MAX_WILDCARDS ) ) {
			/* translators: %d: largest number of wildcards. */
			return sprintf( __( 'Add * where the address varies, as in /blog/*. Use it at most %d times.', 'liteforge-site-tools' ), self::MAX_WILDCARDS );
		}
		if ( Path::is_protected( strstr( $path . '*', '*', true ) ) ) {
			return __( 'WordPress needs this address to work, so it cannot be redirected.', 'liteforge-site-tools' );
		}
		$query = self::canonical_query( $query );
		if ( '' !== $query ) {
			$this->query_mode = 'require';
		} elseif ( 'require' === $this->query_mode ) {
			return __( 'Add the parameters that must be present, as in /page?id=3, or choose another option for parameters.', 'liteforge-site-tools' );
		}
		$this->source = $path . ( '' === $query ? '' : '?' . $query );
		return strlen( $this->source ) > self::MAX_SOURCE ? __( 'The old address is too long.', 'liteforge-site-tools' ) : '';
	}

	/**
	 * Validates and stores the new address.
	 *
	 * @param string $target Submitted address.
	 * @param string $by     Where it comes from, see make().
	 * @return string Translated problem, or an empty string.
	 */
	private function set_target( string $target, string $by ): string {
		if ( 410 === $this->status ) {
			$this->post_id = 0;
			return '';
		}
		if ( $this->post_id ) {
			$post = get_post( $this->post_id );
			return $post && is_post_type_viewable( $post->post_type ) ? '' : __( 'The chosen page no longer exists. Choose another one.', 'liteforge-site-tools' );
		}
		if ( '' === $target ) {
			return __( 'Enter the new address or choose a page.', 'liteforge-site-tools' );
		}
		if ( ! preg_match( '//u', $target ) || preg_match( '/[\x00-\x1F\x7F]/', $target ) ) {
			return __( 'The new address contains invalid characters.', 'liteforge-site-tools' );
		}
		$path     = null;
		$query    = '';
		$fragment = '';
		$local    = Path::local( $target );
		if ( $local ) {
			list( $path, $query, $fragment ) = array( $local['path'], $local['query'], $local['fragment'] );
		} elseif ( preg_match( '#^(https?)://([^/?\#]+)(.*)$#is', $target, $m ) ) {
			if ( 'setup' === $by ) {
				return __( 'The new address is on another site. Add this redirect by hand if you want it.', 'liteforge-site-tools' );
			}
			$host = self::clean_host( $m[2] );
			if ( '' === $host ) {
				return __( 'The site name in the new address is not valid. It cannot contain a user name, spaces or captured parts.', 'liteforge-site-tools' );
			}
			$rest         = Path::encode_loose( $m[3] );
			$this->target = strtolower( $m[1] ) . '://' . $host . ( str_starts_with( $rest, '/' ) ? '' : '/' ) . $rest;
		} elseif ( str_starts_with( $target, '/' ) && ! preg_match( '#^/[/\\\\]#', $target ) ) {
			list( $path, $query, $fragment ) = Path::split( $target );
			$path                            = Path::canonical( $path );
			$path                            = 'person' === $by ? Path::relative( $path ) ?? $path : $path;
		} else {
			return __( 'Start the new address with / for this site, or with https:// for another site.', 'liteforge-site-tools' );
		}
		if ( null !== $path ) {
			if ( Path::has_dots( $path ) ) {
				return __( 'Remove the “.” and “..” parts from the new address.', 'liteforge-site-tools' );
			}
			$this->target = $path . ( '' === $query ? '' : '?' . Path::encode_loose( $query ) ) . ( '' === $fragment ? '' : '#' . Path::encode_loose( $fragment ) );
		}
		if ( strlen( $this->target ) > self::MAX_TARGET ) {
			return __( 'The new address is too long.', 'liteforge-site-tools' );
		}
		preg_match_all( '/\$([1-9])/', $this->target, $used );
		$available = $this->captures();
		if ( $used[1] && (int) max( $used[1] ) > $available ) {
			return $available
				/* translators: 1: captured part, such as $3. 2: number of captured parts. */
				? sprintf( __( 'The new address uses %1$s, but the old address captures only %2$d.', 'liteforge-site-tools' ), '$' . max( $used[1] ), $available )
				: __( 'The new address uses a captured part such as $1, but the old address has no * or group.', 'liteforge-site-tools' );
		}
		return '';
	}

	/**
	 * Checks the host and port of an external address.
	 *
	 * @param string $host Host with optional port.
	 * @return string Clean host, or an empty string.
	 */
	private static function clean_host( string $host ): string {
		if ( preg_match( '/[^\x21-\x7E]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$host = (string) idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		}
		return preg_match( '/^(?:[a-z0-9](?:[a-z0-9.\-]*[a-z0-9])?|\[[0-9a-f:.]+\])(?::\d{1,5})?$/i', $host ) ? strtolower( $host ) : '';
	}

	/**
	 * Sorts a query so the order of parameters makes no difference.
	 *
	 * @param string $query Query without question mark.
	 * @return string
	 */
	private static function canonical_query( string $query ): string {
		$pairs = array_map( static fn( array $pair ): string => rawurlencode( $pair[0] ) . ( '' === $pair[1] ? '' : '=' . rawurlencode( $pair[1] ) ), Path::params( $query ) );
		sort( $pairs );
		return implode( '&', array_unique( $pairs ) );
	}

	/**
	 * Old path without query.
	 *
	 * @return string
	 */
	public function path(): string {
		return 'regex' === $this->kind ? $this->source : Path::split( $this->source )[0];
	}

	/**
	 * Old address as shown to a person and in exports.
	 *
	 * @return string
	 */
	public function shown_source(): string {
		return 'regex' === $this->kind ? $this->source : Path::shown( $this->source );
	}

	/**
	 * New address as shown to a person and in exports.
	 *
	 * @return string
	 */
	public function shown_target(): string {
		return Path::shown( $this->target );
	}

	/**
	 * Required query.
	 *
	 * @return string
	 */
	public function query(): string {
		return 'require' === $this->query_mode ? Path::split( $this->source )[1] : '';
	}

	/**
	 * Number of parts the old address captures.
	 *
	 * @return int
	 */
	public function captures(): int {
		return match ( $this->kind ) {
			'wildcard' => substr_count( $this->path(), '*' ),
			'regex'    => Pattern::groups( $this->source ),
			default    => 0,
		};
	}

	/**
	 * Fixed text before the first wildcard, lower-cased.
	 *
	 * @return string
	 */
	public function prefix(): string {
		return Path::fold( (string) strstr( $this->path(), '*', true ) );
	}

	/**
	 * Lookup key, see Matcher::keys().
	 *
	 * @return string
	 */
	public function key(): string {
		if ( 'exact' !== $this->kind ) {
			return md5( 'wildcard' === $this->kind ? 'w:' . $this->prefix() : 'r' );
		}
		$path  = Path::slashless( Path::fold( $this->path() ) );
		$query = $this->query();
		return md5( '' === $query ? "e:{$path}" : "q:{$path}?" . Path::params( $query )[0][0] );
	}

	/**
	 * Hash that is the same for two rules with the same old address.
	 *
	 * @return string
	 */
	public function hash(): string {
		$path = $this->path();
		if ( 'regex' !== $this->kind ) {
			$path = $this->ignore_case ? Path::fold( $path ) : $path;
			$path = $this->ignore_slash ? Path::slashless( $path ) : $path;
		}
		return md5( "{$this->kind}|{$path}|" . $this->query() );
	}

	/**
	 * Matches a request.
	 *
	 * @param string $path  Path in stored form.
	 * @param string $query Raw query.
	 * @return string[]|null Captured parts, or null when the rule does not match.
	 */
	public function match( string $path, string $query ): ?array {
		if ( 'regex' === $this->kind ) {
			return Pattern::run( $this->source, $this->ignore_case, $path );
		}
		$required = $this->query();
		if ( '' !== $required ) {
			$given = Path::params( $query );
			foreach ( Path::params( $required ) as $pair ) {
				if ( ! in_array( $pair, $given, true ) ) {
					return null;
				}
			}
		}
		if ( 'wildcard' === $this->kind ) {
			// The folder itself belongs to /folder/*, with or without its slash.
			return $this->match_wildcard( $path ) ?? ( $this->ignore_slash && ! str_ends_with( $path, '/' ) ? $this->match_wildcard( $path . '/' ) : null );
		}
		$own = $this->path();
		if ( $this->ignore_case ) {
			$own  = Path::fold( $own );
			$path = Path::fold( $path );
		}
		if ( $this->ignore_slash ) {
			$own  = Path::slashless( $own );
			$path = Path::slashless( $path );
		}
		return $own === $path ? array() : null;
	}

	/**
	 * Matches a wildcard address in linear time, without a regular expression.
	 *
	 * @param string $path Path in stored form.
	 * @return string[]|null
	 */
	private function match_wildcard( string $path ): ?array {
		$own = $this->path();
		if ( $this->ignore_slash && ! str_ends_with( $own, '*' ) ) {
			$own  = Path::slashless( $own );
			$path = Path::slashless( $path );
		}
		$text  = $this->ignore_case ? Path::fold( $path ) : $path;
		$parts = explode( '*', $this->ignore_case ? Path::fold( $own ) : $own );
		$first = array_shift( $parts );
		$last  = array_pop( $parts );
		$start = strlen( $first );
		$end   = strlen( $text ) - strlen( $last );
		if ( $end < $start || ! str_starts_with( $text, $first ) || ! str_ends_with( $text, $last ) ) {
			return null;
		}
		$captures = array();
		foreach ( $parts as $part ) {
			$at = strpos( $text, $part, $start );
			if ( false === $at || $at + strlen( $part ) > $end ) {
				return null;
			}
			$captures[] = self::slice( $text, $path, $start, $at );
			$start      = $at + strlen( $part );
		}
		$captures[] = self::slice( $text, $path, $start, $end );
		return $captures;
	}

	/**
	 * Cuts captured text from the original path, using positions found in its lower-case copy.
	 *
	 * @param string $folded   Lower-case copy.
	 * @param string $original Original path.
	 * @param int    $start    First byte in the copy.
	 * @param int    $end      Byte after the last in the copy.
	 * @return string
	 */
	private static function slice( string $folded, string $original, int $start, int $end ): string {
		if ( ! preg_match( '/[\x80-\xFF]/', $original ) ) {
			return substr( $original, $start, $end - $start );
		}
		return mb_substr( $original, mb_strlen( substr( $folded, 0, $start ), 'UTF-8' ), mb_strlen( substr( $folded, $start, $end - $start ), 'UTF-8' ), 'UTF-8' );
	}

	/**
	 * Builds the address visitors are sent to.
	 *
	 * Captured text only ever lands in the path, query or fragment. The scheme and host come from the site or the owner.
	 *
	 * @param string[] $captures Captured parts.
	 * @param string   $query    Raw query of the request.
	 * @return string|null Null when the target page is not public.
	 */
	public function resolve( array $captures, string $query ): ?string {
		if ( $this->post_id ) {
			$post = get_post( $this->post_id );
			$url  = $post && is_post_publicly_viewable( $post ) ? (string) get_permalink( $post ) : '';
			if ( '' === $url ) {
				return null;
			}
			list( $url, $own_query, $fragment ) = Path::split( $url );
		} else {
			$fill = fn( string $text, callable $encode ): string => str_replace(
				'$',
				'%24',
				$captures ? (string) preg_replace_callback( '/\$([1-9])/', static fn( array $m ): string => $encode( $captures[ $m[1] - 1 ] ?? '' ), $text ) : $text
			);
			$external                            = (bool) preg_match( '#^(https?://[^/]+)(.*)$#s', $this->target, $m );
			list( $path, $own_query, $fragment ) = Path::split( $external ? $m[2] : $this->target );
			$path                                = $fill( $path, array( Path::class, 'encode' ) );
			$own_query                           = $fill( $own_query, array( Path::class, 'encode_value' ) );
			$fragment                            = $fill( $fragment, array( Path::class, 'encode_value' ) );
			$url                                 = $external ? $m[1] . $path : Path::base() . (string) preg_replace( '#/{2,}#', '/', Path::encode( $path ) );
		}
		if ( 'pass' === $this->query_mode && '' !== $query ) {
			$own_query = self::merge_query( $own_query, $query );
		}
		return $url . ( '' === $own_query ? '' : '?' . $own_query ) . ( '' === $fragment ? '' : '#' . $fragment );
	}

	/**
	 * Adds the visitor's parameters. Parameters set by the owner cannot be replaced.
	 *
	 * @param string $own   Owner's query.
	 * @param string $extra Visitor's raw query.
	 * @return string
	 */
	private static function merge_query( string $own, string $extra ): string {
		$name  = static fn( string $pair ): string => (string) preg_replace( '/\[.*$/s', '', urldecode( explode( '=', $pair, 2 )[0] ) );
		$pairs = Path::pairs( $own );
		$taken = array_map( $name, $pairs );
		foreach ( Path::pairs( $extra ) as $pair ) {
			if ( ! in_array( $name( $pair ), $taken, true ) ) {
				$pairs[] = str_replace( array( '#', '$' ), array( '%23', '%24' ), Path::encode_loose( $pair ) );
			}
		}
		return implode( '&', $pairs );
	}

	/**
	 * Short description for lists and the trash bin.
	 *
	 * @return string
	 */
	public function label(): string {
		if ( 410 === $this->status ) {
			/* translators: %s: old address. */
			return sprintf( __( '%s (gone)', 'liteforge-site-tools' ), $this->source );
		}
		return $this->source . ' → ' . ( $this->post_id ? wp_strip_all_tags( get_the_title( $this->post_id ) ) : $this->target );
	}
}
