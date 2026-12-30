<?php
/**
 * Graph assembly.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Collects items by identifier. Items that share an identifier become one.
 */
final class Graph {

	/**
	 * Items keyed by identifier.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $nodes = array();

	/**
	 * Adds an item, or merges it into the item with the same identifier.
	 *
	 * @param array<string, mixed> $node Item with "@id" and "@type".
	 * @return void
	 */
	public function add( array $node ): void {
		$id = $node['@id'] ?? null;
		if ( ! is_string( $id ) || '' === $id ) {
			$this->nodes[] = $node;
			return;
		}
		if ( ! isset( $this->nodes[ $id ] ) ) {
			$this->nodes[ $id ] = array(
				'@type' => $node['@type'] ?? 'Thing',
				'@id'   => $id,
			) + $node;
			return;
		}
		$current = $this->nodes[ $id ];
		$types   = self::merge_types( (array) $current['@type'], (array) ( $node['@type'] ?? array() ) );
		foreach ( $node as $key => $value ) {
			if ( 'sameAs' === $key && isset( $current[ $key ] ) ) {
				$value = array_values( array_unique( array_merge( (array) $current[ $key ], (array) $value ) ) );
			}
			$current[ $key ] = $value;
		}
		$current['@type']   = 1 === count( $types ) ? $types[0] : $types;
		$this->nodes[ $id ] = $current;
	}

	/**
	 * Joins two lists of types and drops the general ones that a specific one implies.
	 *
	 * @param string[] $a Types.
	 * @param string[] $b Types.
	 * @return string[]
	 */
	private static function merge_types( array $a, array $b ): array {
		$types = array_values( array_unique( array_merge( $a, $b ) ) );
		$rules = Fields::rules()['types'];
		$local = $rules['LocalBusiness']['subtypes'];
		$drop  = array();
		if ( array_intersect( $types, $local ) ) {
			$drop[] = 'Organization';
			if ( array_intersect( $types, array_diff( $local, array( 'LocalBusiness' ) ) ) ) {
				$drop[] = 'LocalBusiness';
			}
		} elseif ( array_intersect( $types, array_diff( $rules['Organization']['subtypes'], array( 'Organization' ) ) ) ) {
			$drop[] = 'Organization';
		}
		if ( array_intersect( $types, array_merge( array( 'FAQPage' ), array_diff( $rules['WebPage']['subtypes'], array( 'WebPage' ) ) ) ) ) {
			$drop[] = 'WebPage';
		}
		if ( array_intersect( $types, array_diff( $rules['Article']['subtypes'], array( 'Article' ) ) ) ) {
			$drop[] = 'Article';
		}
		return array_values( array_diff( $types, $drop ) );
	}

	/**
	 * Whether an item exists.
	 *
	 * @param string $id Identifier.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->nodes[ $id ] );
	}

	/**
	 * Finds an organization or local business by name.
	 *
	 * @param string $name Name to look for.
	 * @return string|null Identifier.
	 */
	public function organization_named( string $name ): ?string {
		$rules = Fields::rules()['types'];
		$types = array_merge( $rules['Organization']['subtypes'], $rules['LocalBusiness']['subtypes'] );
		foreach ( $this->nodes as $id => $node ) {
			if ( array_intersect( (array) $node['@type'], $types ) && 0 === strcasecmp( $node['name'] ?? '', $name ) ) {
				return (string) $id;
			}
		}
		return null;
	}

	/**
	 * Items in order, without references to missing local items.
	 *
	 * @param string[] $bases Address prefixes that belong to this page or site.
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes( array $bases ): array {
		$out = array();
		foreach ( $this->nodes as $node ) {
			$out[] = $this->without_dangling( $node, $bases );
		}
		return $out;
	}

	/**
	 * Removes references to items that are not in the graph.
	 *
	 * @param array<string|int, mixed> $value Item or nested value.
	 * @param string[]                 $bases Address prefixes that belong to this page or site.
	 * @return array<string|int, mixed>
	 */
	private function without_dangling( array $value, array $bases ): array {
		$list = array_is_list( $value );
		foreach ( $value as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( array( '@id' ) === array_keys( $item ) && is_string( $item['@id'] ) && ! $this->has( $item['@id'] ) && in_array( strtok( $item['@id'], '#' ), $bases, true ) ) {
				unset( $value[ $key ] );
				continue;
			}
			$value[ $key ] = $this->without_dangling( $item, $bases );
			if ( ! $value[ $key ] ) {
				unset( $value[ $key ] );
			}
		}
		return $list ? array_values( $value ) : $value;
	}

	/**
	 * Encodes items as JSON that is safe inside a script element.
	 *
	 * @param array<int, array<string, mixed>> $nodes Items.
	 * @param bool                             $pretty Add line breaks and indentation.
	 * @return string
	 */
	public static function encode( array $nodes, bool $pretty = false ): string {
		$json = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => array_values( $nodes ),
			),
			JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ( $pretty ? JSON_PRETTY_PRINT : 0 )
		);
		return false === $json ? '' : $json;
	}
}
