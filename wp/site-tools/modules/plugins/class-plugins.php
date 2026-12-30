<?php
/**
 * Plugins module: notes in the plugin list and installing several at once.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Plugins;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Says what each plugin does for this site, and installs many plugins in one go.
 */
final class Plugins implements Module {

	private const NOTES = 'lfst_plugin_notes';

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'plugins';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Plugins', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Installs several plugins at once, and shows in the plugin list what each one is used for on this site.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'manage_plugins_columns', array( $this, 'column' ) );
		add_action( 'manage_plugins_custom_column', array( $this, 'cell' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Adds the column to the plugin list.
	 *
	 * @param array<string, string> $columns Column titles.
	 * @return array<string, string>
	 */
	public function column( $columns ): array {
		$columns['lfst_used_for'] = __( 'Used for', 'liteforge-site-tools' );
		return $columns;
	}

	/**
	 * Prints the note of one plugin. The measured line is filled in by the script, so the list opens without waiting for it.
	 *
	 * @param string $column Column name.
	 * @param string $file   Plugin file.
	 * @return void
	 */
	public function cell( $column, $file ): void {
		if ( 'lfst_used_for' !== $column ) {
			return;
		}
		$notes = (array) get_option( self::NOTES, array() );
		printf(
			'<div class="lfst-used" data-file="%1$s" data-name="%2$s" data-active="%3$s"><span class="lfst-used-text">%4$s</span></div>',
			esc_attr( $file ),
			esc_attr( get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false )['Name'] ),
			is_plugin_active( $file ) ? '1' : '',
			esc_html( $notes[ $file ] ?? '' )
		);
	}

	/**
	 * Loads the script of the plugin list.
	 *
	 * @param string $hook Admin page.
	 * @return void
	 */
	public function assets( $hook ): void {
		if ( 'plugins.php' === $hook && current_user_can( 'activate_plugins' ) ) {
			Admin::enqueue( 'plugins-notes' );
		}
	}

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public function routes(): void {
		register_rest_route(
			'liteforge/v1',
			'/plugins/notes',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_notes' ),
					'permission_callback' => static fn() => current_user_can( 'activate_plugins' ),
					'args'                => array(
						'fresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_note' ),
					'permission_callback' => static fn() => current_user_can( 'activate_plugins' ),
					'args'                => array(
						'file' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 255,
						),
						'note' => array(
							'type'              => 'string',
							'required'          => true,
							'maxLength'         => 200,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/plugins/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'upload' ),
				'permission_callback' => static fn() => current_user_can( 'install_plugins' ) && current_user_can( 'upload_plugins' ),
				'args'                => array(
					'activate' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Own notes and measured lines.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{notes: object, found: object}
	 */
	public function get_notes( $request ): array {
		return array(
			'notes' => (object) get_option( self::NOTES, array() ),
			'found' => (object) Usage::all( $request['fresh'] ),
		);
	}

	/**
	 * Saves the note of one plugin. An empty note brings the measured line back.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{note: string}|\WP_Error
	 */
	public function save_note( $request ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! isset( get_plugins()[ $request['file'] ] ) ) {
			return new \WP_Error( 'lfst_no_plugin', __( 'This plugin is no longer installed. Reload the page.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		$notes                     = array_intersect_key( (array) get_option( self::NOTES, array() ), get_plugins() );
		$notes[ $request['file'] ] = $request['note'];
		update_option( self::NOTES, array_filter( $notes ), false );
		return array( 'note' => $request['note'] );
	}

	/**
	 * Installs one uploaded ZIP with the installer of WordPress.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{name: string, file: string, active: bool, message: string}|\WP_Error
	 */
	public function upload( $request ) {
		$upload = $request->get_file_params()['file'] ?? null;
		if ( ! is_array( $upload ) || UPLOAD_ERR_OK !== ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			return new \WP_Error( 'lfst_upload', __( 'The file did not arrive. It may be larger than this server accepts.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		// The installer reads a file only by a name that ends in .zip.
		$zip = wp_tempnam( 'plugin' ) . '.zip';
		if ( ! move_uploaded_file( $upload['tmp_name'], $zip ) ) {
			return new \WP_Error( 'lfst_upload', __( 'The server could not store the file. Check that its temporary folder is writable.', 'liteforge-site-tools' ), array( 'status' => 500 ) );
		}
		$skin      = new \WP_Ajax_Upgrader_Skin();
		$installer = new \Plugin_Upgrader( $skin );
		$done      = $installer->install( $zip );
		wp_delete_file( $zip );
		wp_delete_file( substr( $zip, 0, -4 ) );
		$error = is_wp_error( $done ) ? $done : ( is_wp_error( $skin->result ) ? $skin->result : ( $skin->get_errors()->has_errors() ? $skin->get_errors() : null ) );
		if ( $error || ! $done ) {
			return new \WP_Error( 'lfst_install', $error ? $error->get_error_message() : __( 'WordPress may not change files on this server, or the ZIP is not a plugin.', 'liteforge-site-tools' ), array( 'status' => 422 ) );
		}
		$file   = (string) $installer->plugin_info();
		$result = array(
			'name'    => $file ? get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false )['Name'] : '',
			'file'    => $file,
			'active'  => false,
			'message' => '',
		);
		if ( $request['activate'] && $file && current_user_can( 'activate_plugin', $file ) ) {
			$active            = activate_plugin( $file );
			$result['active']  = ! is_wp_error( $active );
			$result['message'] = is_wp_error( $active ) ? $active->get_error_message() : '';
		}
		return $result;
	}
}
