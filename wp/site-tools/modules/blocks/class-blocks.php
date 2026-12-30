<?php
/**
 * Loader for a developer's own blocks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Blocks;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every folder with a block.json in the "blocks" folder of the theme and the child theme.
 */
final class Blocks implements Module {

	/**
	 * Blocks that were found.
	 *
	 * @var array<int, array{folder: string, name: string, title: string, problem: string}>
	 */
	private array $found = array();

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'blocks';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Your own blocks', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'For developers: a block placed in the "blocks" folder of the theme works right away. A complete sample is included.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'sample' => array(
					'type'        => 'boolean',
					'title'       => __( 'Show the sample block in the editor', 'liteforge-site-tools' ),
					'description' => __( 'It is called "Sample: opening offer". Pages that use it show nothing in its place after it is switched off.', 'liteforge-site-tools' ),
					'default'     => false,
				),
			),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'load' ), 20 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Folders that are searched, the child theme first so that it wins.
	 *
	 * @return string[]
	 */
	private static function roots(): array {
		return array_unique( array( get_stylesheet_directory() . '/blocks', get_template_directory() . '/blocks' ) );
	}

	/**
	 * Registers the blocks.
	 *
	 * @return void
	 */
	public function load(): void {
		$folders = array();
		foreach ( self::roots() as $root ) {
			foreach ( is_dir( $root ) ? (array) glob( $root . '/*/block.json' ) : array() as $file ) {
				// A leading underscore keeps a block out while it is being worked on.
				if ( ! str_starts_with( basename( dirname( (string) $file ) ), '_' ) ) {
					$folders[] = dirname( (string) $file );
				}
			}
		}
		if ( Settings::get( $this )['sample'] ) {
			$folders[] = __DIR__ . '/sample';
		}
		foreach ( $folders as $folder ) {
			$data          = wp_json_file_decode( $folder . '/block.json', array( 'associative' => true ) );
			$data          = is_array( $data ) ? $data : array();
			$this->found[] = array(
				'folder'  => str_replace( wp_normalize_path( WP_CONTENT_DIR ) . '/', '', wp_normalize_path( $folder ) ),
				'name'    => (string) ( $data['name'] ?? '' ),
				'title'   => (string) ( $data['title'] ?? '' ),
				'problem' => self::add( $folder, $data ),
			);
		}
	}

	/**
	 * Checks and registers one block.
	 *
	 * @param string               $folder Folder of the block.
	 * @param array<string, mixed> $data   Content of block.json.
	 * @return string What is wrong, or an empty string.
	 */
	private static function add( string $folder, array $data ): string {
		$name = (string) ( $data['name'] ?? '' );
		if ( ! $data ) {
			return __( 'block.json cannot be read. Check it for a missing comma or quote.', 'liteforge-site-tools' );
		}
		if ( ! preg_match( '#^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$#', $name ) ) {
			return __( 'The name in block.json must look like "my-site/my-block", in small letters.', 'liteforge-site-tools' );
		}
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			/* translators: %s: block name. */
			return sprintf( __( 'Another block is already called %s. Choose another name.', 'liteforge-site-tools' ), $name );
		}
		foreach ( array( 'editorScript', 'script', 'viewScript', 'viewScriptModule', 'style', 'editorStyle', 'viewStyle', 'render' ) as $key ) {
			foreach ( (array) ( $data[ $key ] ?? array() ) as $path ) {
				if ( is_string( $path ) && str_starts_with( $path, 'file:' ) && ! is_file( $folder . '/' . substr( $path, 5 ) ) ) {
					/* translators: 1: file name, 2: key in block.json. */
					return sprintf( __( 'The file %1$s, named under "%2$s", is missing.', 'liteforge-site-tools' ), substr( $path, 5 ), $key );
				}
			}
		}
		return register_block_type( $folder ) ? '' : __( 'WordPress refused this block. Its debug log says why.', 'liteforge-site-tools' );
	}

	/**
	 * Registers the REST route.
	 *
	 * @return void
	 */
	public function routes(): void {
		$place = static fn( string $path ): string => str_replace( wp_normalize_path( WP_CONTENT_DIR ) . '/', '', wp_normalize_path( $path ) );
		register_rest_route(
			'liteforge/v1',
			'/blocks',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => fn(): array => array(
					'found'  => $this->found,
					'folder' => $place( self::roots()[0] ),
					'sample' => $place( __DIR__ . '/sample' ),
					'child'  => is_child_theme(),
				),
			)
		);
	}
}
