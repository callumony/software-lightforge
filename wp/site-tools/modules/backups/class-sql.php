<?php
/**
 * Names and values in SQL.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Writes values in the few forms that Reader accepts. The result is plain ASCII, so no connection setting can alter it.
 */
final class Sql {

	/** Escapes used inside quotes. Reader accepts exactly these. */
	public const ESCAPES = array(
		'\\'   => '\\\\',
		"'"    => "\\'",
		"\n"   => '\\n',
		"\r"   => '\\r',
		"\0"   => '\\0',
		"\x1a" => '\\Z',
	);

	/** Form of a number. */
	public const NUMBER = '-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?';

	/**
	 * Quotes a table or column name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function name( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Writes a value.
	 *
	 * @param string|null $value Value.
	 * @param string      $kind  "number", "binary" or "text".
	 * @return string
	 */
	public static function literal( ?string $value, string $kind ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( 'number' === $kind && preg_match( '/^' . self::NUMBER . '$/D', $value ) ) {
			return $value;
		}
		if ( '' === $value ) {
			return "''";
		}
		if ( 'binary' === $kind ) {
			return '0x' . bin2hex( $value );
		}
		if ( preg_match( '/[^\x00\x0A\x0D\x1A\x20-\x7E]/', $value ) ) {
			return '_utf8mb4 0x' . bin2hex( $value );
		}
		return "'" . strtr( $value, self::ESCAPES ) . "'";
	}
}
