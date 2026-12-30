<?php
/**
 * What is known about a block type and who provides it.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Describes each block type on the page once.
 */
final class Types {

	/**
	 * Descriptions by block name.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $types = array();

	/**
	 * Creates the list.
	 *
	 * @param Owners $owners Owner lookup.
	 */
	public function __construct( private Owners $owners ) {}

	/**
	 * All descriptions so far.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		return $this->types;
	}

	/**
	 * Title, owner, file and line of a block type.
	 *
	 * @param string $name Block name.
	 * @return array<string, mixed>
	 */
	public function get( string $name ): array {
		$this->types[ $name ] ??= $this->describe( $name );
		return $this->types[ $name ];
	}

	/**
	 * Looks a block type up.
	 *
	 * @param string $name Block name.
	 * @return array<string, mixed>
	 */
	private function describe( string $name ): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( ! $type ) {
			return array( 't' => $name );
		}
		$info = array(
			't'  => $type->title ? Sources::text( $type->title ) : $name,
			// Whether PHP makes the HTML on every view, instead of the editor saving it.
			'd'  => $type->is_dynamic(),
			'ok' => true,
		);
		if ( $type->is_dynamic() ) {
			$info = array_merge( $info, array_diff_key( $this->owners->of_callback( $type->render_callback ), array( 'n' => 1 ) ) );
		}
		if ( str_starts_with( $name, 'core/' ) ) {
			$info['o'] ??= $this->owners->number( 'core', '' );
			return $info;
		}
		$known = isset( $info['o'] ) ? $this->owners->all()[ $info['o'] ]['kind'] : 'core';
		// Saved blocks have no PHP function, and some plugins use one from WordPress. Their own files say whose they are.
		if ( 'core' === $known ) {
			$found = $this->of_assets( $type );
			if ( null !== $found ) {
				$info['o'] = $found;
			}
		}
		return $info;
	}

	/**
	 * Owner of the scripts and styles of a block type.
	 *
	 * @param \WP_Block_Type $type Block type.
	 * @return int|null
	 */
	private function of_assets( \WP_Block_Type $type ): ?int {
		$lists = array(
			array( wp_scripts(), array_merge( $type->editor_script_handles, $type->script_handles, $type->view_script_handles ) ),
			array( wp_styles(), array_merge( $type->editor_style_handles, $type->style_handles ) ),
		);
		foreach ( $lists as list( $registry, $handles ) ) {
			foreach ( $handles as $handle ) {
				$item = $registry->registered[ $handle ] ?? null;
				$src  = $item ? ( $item->src ? $item->src : ( $item->extra['inlined_src'] ?? '' ) ) : '';
				$path = $item->extra['path'] ?? '';
				$file = is_string( $path ) && '' !== $path ? $this->owners->of_file( $path ) : $this->owners->of_url( (string) $src );
				if ( null !== $file['o'] && 'core' !== $this->owners->all()[ $file['o'] ]['kind'] ) {
					return $file['o'];
				}
			}
		}
		return null;
	}
}
