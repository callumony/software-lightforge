<?php
/**
 * Who may open the library.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

/**
 * One capability check for everything, and the signature of addresses that pages inside the library use.
 */
final class Access {

	/** Name of the nonce in addresses that need the login cookie. */
	public const NONCE = 'lfst_library';

	/** Seconds a signed address works. */
	public const LIFE = 30 * MINUTE_IN_SECONDS;

	/**
	 * Capability that opens the library.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters which capability opens the private library. Everyone who has it can see, change and delete everything
		 * in the library.
		 *
		 * @param string $capability Capability. Default manage_options.
		 */
		$capability = apply_filters( 'lfst_library_capability', 'manage_options' );
		return is_string( $capability ) && '' !== $capability ? $capability : 'manage_options';
	}

	/**
	 * Whether the current user may use the library.
	 *
	 * @return bool
	 */
	public static function can(): bool {
		return is_user_logged_in() && current_user_can( self::capability() );
	}

	/**
	 * Parameters that let the current user open files of one item without a cookie.
	 *
	 * A page in a sandbox belongs to no site, so the browser sends no cookies with the requests for its pictures and
	 * styles.
	 *
	 * @param int $item Item identifier.
	 * @return array<string, int|string>
	 */
	public static function sign( int $item ): array {
		$user    = get_current_user_id();
		$expires = time() + self::LIFE;
		return array(
			'item'    => $item,
			'user'    => $user,
			'expires' => $expires,
			'key'     => self::key( $item, $user, $expires ),
		);
	}

	/**
	 * Whether a signed address is genuine, still valid, and made for somebody who may still use the library.
	 *
	 * @param int    $item    Item identifier.
	 * @param int    $user    User the address was made for.
	 * @param int    $expires Time at which it stops working.
	 * @param string $key     Signature.
	 * @return bool
	 */
	public static function verify( int $item, int $user, int $expires, string $key ): bool {
		return hash_equals( self::key( $item, $user, $expires ), $key ) && $expires >= time() && $expires <= time() + self::LIFE && $user > 0 && user_can( $user, self::capability() );
	}

	/**
	 * Signature.
	 *
	 * @param int $item    Item identifier.
	 * @param int $user    User identifier.
	 * @param int $expires Time at which the address stops working.
	 * @return string
	 */
	private static function key( int $item, int $user, int $expires ): string {
		return hash_hmac( 'sha256', "lfst-library|{$item}|{$user}|{$expires}|" . get_current_blog_id(), wp_salt( 'auth' ) );
	}
}
