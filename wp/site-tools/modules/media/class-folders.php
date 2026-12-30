<?php
/**
 * Media folders.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

use Liteforge\SiteTools\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Folders for the Media Library. They are terms on attachments: files never move and addresses never change.
 */
final class Folders {

	/** Private taxonomy. */
	public const TAXONOMY = 'lfst_media_folder';

	/** Folder value that stands for files outside every folder. */
	public const UNSORTED = -1;

	/** Colours a folder can have. */
	public const COLOURS = array( '', 'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'grey' );

	/** Term meta key of the colour. */
	private const COLOUR = 'lfst_colour';

	/** Record type used for the bin. */
	private const TRASH_TYPE = 'media_folder';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_taxonomy' ) );
		add_action( 'add_attachment', array( self::class, 'file_upload' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'filter_grid' ) );
		add_action( 'pre_get_posts', array( self::class, 'filter_list' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'keep_folder_in_search' ) );
		add_filter( 'manage_media_columns', array( self::class, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( self::class, 'show_column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( self::class, 'add_field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( self::class, 'save_field' ), 10, 2 );
		add_filter( 'upload_post_params', array( self::class, 'upload_params' ) );
		add_action( 'pre-upload-ui', array( self::class, 'upload_notice' ) );
		add_action( 'wp_enqueue_media', array( self::class, 'enqueue_frame' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_list' ) );
		add_filter( 'lfst_restore_record', array( self::class, 'restore_folder' ), 10, 4 );
	}

	/**
	 * Registers the taxonomy. It is hidden everywhere, because the folder tree is its only interface.
	 *
	 * @return void
	 */
	public static function register_taxonomy(): void {
		register_taxonomy(
			self::TAXONOMY,
			'attachment',
			array(
				'labels'                => array(
					'name'          => __( 'Media folders', 'liteforge-site-tools' ),
					'singular_name' => __( 'Media folder', 'liteforge-site-tools' ),
				),
				'public'                => false,
				'hierarchical'          => true,
				'show_ui'               => false,
				'show_in_rest'          => false,
				'query_var'             => false,
				'rewrite'               => false,
				'update_count_callback' => '_update_generic_term_count',
			)
		);
	}

	/**
	 * Whether the current user may create folders.
	 *
	 * @return bool
	 */
	public static function can_create(): bool {
		return current_user_can( 'upload_files' );
	}

	/**
	 * Whether the current user may rename, move and delete folders, which affects everyone.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( 'upload_files' ) && current_user_can( 'manage_categories' );
	}

	/**
	 * All folders with the number of files directly inside each.
	 *
	 * @return array{folders: array<int, array<string, mixed>>, total: int, unsorted: int}
	 */
	public static function tree(): array {
		global $wpdb;
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$terms = is_array( $terms ) ? $terms : array();
		// Counted here because the count WordPress stores includes files in the bin.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id, COUNT(*) AS files FROM {$wpdb->term_relationships} tr
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'attachment' AND p.post_status IN ( 'inherit', 'private' )
				GROUP BY tt.term_id",
				self::TAXONOMY
			),
			OBJECT_K
		);
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status IN ( 'inherit', 'private' )" );
		// phpcs:enable
		$folders = array_map(
			static fn( $term ) => array(
				'id'     => $term->term_id,
				'name'   => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'parent' => $term->parent,
				'colour' => (string) get_term_meta( $term->term_id, self::COLOUR, true ),
				'count'  => (int) ( $counts[ $term->term_id ]->files ?? 0 ),
			),
			$terms
		);
		usort( $folders, static fn( $a, $b ) => strnatcasecmp( $a['name'], $b['name'] ) );
		return array(
			'folders'  => $folders,
			'total'    => $total,
			'unsorted' => max( 0, $total - array_sum( array_column( $folders, 'count' ) ) ),
		);
	}

	/**
	 * Whether a folder exists.
	 *
	 * @param int $id Folder ID.
	 * @return bool
	 */
	public static function exists( int $id ): bool {
		return $id > 0 && get_term( $id, self::TAXONOMY ) instanceof \WP_Term;
	}

	/**
	 * Creates or changes a folder.
	 *
	 * @param int                  $id     Folder ID, or 0 for a new folder.
	 * @param array<string, mixed> $values Any of name, parent and colour.
	 * @return int|\WP_Error Folder ID.
	 */
	public static function save( int $id, array $values ) {
		$missing = new \WP_Error( 'lfst_no_folder', __( 'This folder no longer exists. Reload the page to see the current folders.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		if ( $id && ! self::exists( $id ) ) {
			return $missing;
		}
		$args = array();
		if ( isset( $values['name'] ) || ! $id ) {
			$args['name'] = trim( sanitize_text_field( $values['name'] ?? '' ) );
			if ( '' === $args['name'] ) {
				return new \WP_Error( 'lfst_folder_name', __( 'Enter a folder name.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
		}
		if ( isset( $values['parent'] ) ) {
			$parent = (int) $values['parent'];
			if ( $parent && ! self::exists( $parent ) ) {
				return $missing;
			}
			if ( $id && $parent && ( $parent === $id || in_array( $id, get_ancestors( $parent, self::TAXONOMY, 'taxonomy' ), true ) ) ) {
				return new \WP_Error( 'lfst_folder_loop', __( 'A folder cannot be moved into itself or one of its subfolders.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
			$args['parent'] = $parent;
		}
		$term   = $id ? get_term( $id, self::TAXONOMY ) : null;
		$name   = $args['name'] ?? $term->name;
		$parent = $args['parent'] ?? ( $term->parent ?? 0 );
		$same   = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'parent'     => $parent,
				'name'       => $name,
				'exclude'    => $id ? array( $id ) : array(),
				'fields'     => 'ids',
			)
		);
		if ( $same && ! is_wp_error( $same ) ) {
			/* translators: %s: folder name. */
			return new \WP_Error( 'lfst_folder_exists', sprintf( __( 'There is already a folder named “%s” here. Choose another name.', 'liteforge-site-tools' ), html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ), array( 'status' => 409 ) );
		}
		if ( $args ) {
			// A slug of its own, because folders with the same name are allowed in different places.
			$args['slug'] = $term ? $term->slug : 'folder-' . strtolower( wp_generate_password( 12, false ) );
			$result       = $id ? wp_update_term( $id, self::TAXONOMY, wp_slash( $args ) ) : wp_insert_term( wp_slash( $args['name'] ), self::TAXONOMY, wp_slash( $args ) );
			if ( is_wp_error( $result ) ) {
				$result->add_data( array( 'status' => 400 ) );
				return $result;
			}
			$id = (int) $result['term_id'];
		}
		if ( isset( $values['colour'] ) ) {
			update_term_meta( $id, self::COLOUR, in_array( $values['colour'], self::COLOURS, true ) ? $values['colour'] : '' );
		}
		return $id;
	}

	/**
	 * IDs of the files directly inside a folder.
	 *
	 * @param int $id Folder ID.
	 * @return int[]
	 */
	private static function files( int $id ): array {
		$files = get_objects_in_term( $id, self::TAXONOMY );
		return is_array( $files ) ? array_map( 'intval', $files ) : array();
	}

	/**
	 * Deletes a folder. Its files and subfolders move up one level.
	 *
	 * @param int $id Folder ID.
	 * @return bool|\WP_Error True when done.
	 */
	public static function delete( int $id ) {
		$term = self::exists( $id ) ? get_term( $id, self::TAXONOMY ) : null;
		if ( ! $term ) {
			return new \WP_Error( 'lfst_no_folder', __( 'This folder no longer exists. Reload the page to see the current folders.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		$name  = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
		$files = self::files( $id );
		$data  = array(
			'name'     => $name,
			'parent'   => $term->parent,
			'colour'   => (string) get_term_meta( $id, self::COLOUR, true ),
			'files'    => $files,
			'children' => array_map( 'intval', get_term_children( $id, self::TAXONOMY ) ? get_terms( array( 'taxonomy' => self::TAXONOMY, 'hide_empty' => false, 'parent' => $id, 'fields' => 'ids' ) ) : array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		);
		/** This filter is documented in ARCHITECTURE.md. */
		apply_filters( 'lfst_trash_record', false, self::TRASH_TYPE, $id, $name, $data );
		foreach ( $files as $file ) {
			wp_set_object_terms( $file, $term->parent ? array( $term->parent ) : array(), self::TAXONOMY );
		}
		$result = wp_delete_term( $id, self::TAXONOMY );
		return is_wp_error( $result ) ? $result : (bool) $result;
	}

	/**
	 * Brings a deleted folder back from the bin, with the files and subfolders that were not moved elsewhere since.
	 *
	 * @param mixed  $restored Result of other callbacks.
	 * @param string $type     Record type.
	 * @param mixed  $id       Former folder ID.
	 * @param mixed  $data     Stored folder.
	 * @return mixed
	 */
	public static function restore_folder( $restored, $type, $id, $data ) {
		if ( self::TRASH_TYPE !== $type || ! is_array( $data ) ) {
			return $restored;
		}
		$parent = self::exists( (int) ( $data['parent'] ?? 0 ) ) ? (int) $data['parent'] : 0;
		$folder = self::save(
			0,
			array(
				'name'   => (string) ( $data['name'] ?? '' ),
				'parent' => $parent,
				'colour' => (string) ( $data['colour'] ?? '' ),
			)
		);
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		foreach ( (array) ( $data['files'] ?? array() ) as $file ) {
			if ( 'attachment' === get_post_type( $file ) && self::folder_of( (int) $file ) === $parent ) {
				wp_set_object_terms( (int) $file, array( $folder ), self::TAXONOMY );
			}
		}
		foreach ( (array) ( $data['children'] ?? array() ) as $child ) {
			$term = get_term( (int) $child, self::TAXONOMY );
			if ( $term instanceof \WP_Term && $term->parent === $parent ) {
				self::save( $term->term_id, array( 'parent' => $folder ) );
			}
		}
		return true;
	}

	/**
	 * The folder a file is in.
	 *
	 * @param int $id Attachment ID.
	 * @return int Folder ID, or 0.
	 */
	public static function folder_of( int $id ): int {
		$terms = get_the_terms( $id, self::TAXONOMY );
		return is_array( $terms ) && $terms ? (int) reset( $terms )->term_id : 0;
	}

	/**
	 * Moves files into a folder, or out of every folder. Files the user may not edit are left where they are.
	 *
	 * @param int[] $ids    Attachment IDs.
	 * @param int   $folder Folder ID, or 0 or UNSORTED for no folder.
	 * @return array{moved: int[], refused: int[]}|\WP_Error
	 */
	public static function assign( array $ids, int $folder ) {
		if ( $folder > 0 && ! self::exists( $folder ) ) {
			return new \WP_Error( 'lfst_no_folder', __( 'This folder no longer exists. Reload the page to see the current folders.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		$result = array(
			'moved'   => array(),
			'refused' => array(),
		);
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				$result['refused'][] = $id;
				continue;
			}
			wp_set_object_terms( $id, $folder > 0 ? array( $folder ) : array(), self::TAXONOMY );
			$result['moved'][] = $id;
		}
		return $result;
	}

	/**
	 * Puts a new upload into the folder that was open. The upload request itself was authorised by WordPress.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public static function file_upload( $id ): void {
		$folder = absint( $_REQUEST['lfst_folder'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $folder && current_user_can( 'upload_files' ) && self::exists( $folder ) ) {
			wp_set_object_terms( $id, array( $folder ), self::TAXONOMY );
		}
	}

	/**
	 * Builds the query condition for a folder.
	 *
	 * @param int  $folder    Folder ID or UNSORTED.
	 * @param bool $recursive Whether to include subfolders.
	 * @return array<string, mixed>
	 */
	private static function condition( int $folder, bool $recursive ): array {
		return self::UNSORTED === $folder ? array(
			'taxonomy' => self::TAXONOMY,
			'operator' => 'NOT EXISTS',
		) : array(
			'taxonomy'         => self::TAXONOMY,
			'terms'            => array( $folder ),
			'include_children' => $recursive,
		);
	}

	/**
	 * Shows only the open folder in the grid and in media windows. A search also looks in subfolders.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 * @return array<string, mixed>
	 */
	public static function filter_grid( $query ) {
		$folder = (int) ( $_REQUEST['query']['lfst_folder'] ?? 0 ); // phpcs:ignore WordPress.Security -- Read-only filter, reduced to a number.
		if ( $folder ) {
			$query['tax_query'][] = self::condition( $folder, ! empty( $query['s'] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		return $query;
	}

	/**
	 * Folder in the address of the list view.
	 *
	 * @return int
	 */
	private static function requested_folder(): int {
		return isset( $_GET['lfst_folder'] ) && is_scalar( $_GET['lfst_folder'] ) ? (int) $_GET['lfst_folder'] : 0; // phpcs:ignore WordPress.Security -- Read-only filter, reduced to a number.
	}

	/**
	 * Shows only the open folder in the list view.
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public static function filter_list( $query ): void {
		global $pagenow;
		$folder = is_admin() && 'upload.php' === $pagenow && $query->is_main_query() ? self::requested_folder() : 0;
		if ( $folder ) {
			$conditions   = (array) $query->get( 'tax_query' );
			$conditions[] = self::condition( $folder, '' !== (string) $query->get( 's' ) );
			$query->set( 'tax_query', array_filter( $conditions ) );
		}
	}

	/**
	 * Keeps the folder when the list is searched or filtered.
	 *
	 * @param string $post_type Listed post type.
	 * @return void
	 */
	public static function keep_folder_in_search( $post_type ): void {
		if ( 'attachment' === $post_type && self::requested_folder() ) {
			echo '<input type="hidden" name="lfst_folder" value="' . esc_attr( (string) self::requested_folder() ) . '">';
		}
	}

	/**
	 * Adds the folder column to the list view.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function add_column( $columns ) {
		$columns['lfst_folder'] = __( 'Folder', 'liteforge-site-tools' );
		return $columns;
	}

	/**
	 * Prints the folder of a file.
	 *
	 * @param string $column Column name.
	 * @param int    $id     Attachment ID.
	 * @return void
	 */
	public static function show_column( $column, $id ): void {
		if ( 'lfst_folder' !== $column ) {
			return;
		}
		$folder = self::folder_of( (int) $id );
		if ( ! $folder ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Unsorted', 'liteforge-site-tools' ) . '</span>';
			return;
		}
		$url = add_query_arg(
			array(
				'mode'        => 'list',
				'lfst_folder' => $folder,
			),
			admin_url( 'upload.php' )
		);
		echo '<a href="' . esc_url( $url ) . '">' . esc_html( html_entity_decode( get_term( $folder )->name, ENT_QUOTES, 'UTF-8' ) ) . '</a>';
	}

	/**
	 * Adds a folder menu to the attachment details, which works with keyboard and touch in every media window.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @param \WP_Post             $post   Attachment.
	 * @return array<string, mixed>
	 */
	public static function add_field( $fields, $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$name = "attachments[{$post->ID}][lfst_folder]";
		$html = '<select id="' . esc_attr( "attachments-{$post->ID}-lfst_folder" ) . '" name="' . esc_attr( $name ) . '"><option value="0">' . esc_html__( 'Unsorted', 'liteforge-site-tools' ) . '</option>';
		$tree = self::tree()['folders'];
		$walk = static function ( int $parent_id, int $depth ) use ( &$walk, &$html, $tree, $post ) {
			foreach ( $tree as $folder ) {
				if ( $folder['parent'] === $parent_id ) {
					$html .= '<option value="' . esc_attr( (string) $folder['id'] ) . '"' . selected( $folder['id'], self::folder_of( $post->ID ), false ) . '>' . str_repeat( '&nbsp;&nbsp;', $depth ) . esc_html( $folder['name'] ) . '</option>';
					$walk( $folder['id'], $depth + 1 );
				}
			}
		};
		$walk( 0, 0 );
		$fields['lfst_folder'] = array(
			'label' => __( 'Folder', 'liteforge-site-tools' ),
			'input' => 'html',
			'html'  => $html . '</select>',
		);
		return $fields;
	}

	/**
	 * Saves the folder menu. WordPress has already checked that the user may edit the attachment.
	 *
	 * @param array<string, mixed> $post   Attachment data.
	 * @param array<string, mixed> $values Submitted fields.
	 * @return array<string, mixed>
	 */
	public static function save_field( $post, $values ) {
		if ( isset( $values['lfst_folder'] ) && is_scalar( $values['lfst_folder'] ) ) {
			self::assign( array( (int) $post['ID'] ), absint( $values['lfst_folder'] ) );
		}
		return $post;
	}

	/**
	 * Sends the open folder along with files added on the “Add Media File” screen.
	 *
	 * @param array<string, mixed> $params Upload parameters.
	 * @return array<string, mixed>
	 */
	public static function upload_params( $params ) {
		if ( self::exists( self::requested_folder() ) ) {
			$params['lfst_folder'] = self::requested_folder();
		}
		return $params;
	}

	/**
	 * Says where files added on the “Add Media File” screen go.
	 *
	 * @return void
	 */
	public static function upload_notice(): void {
		global $pagenow;
		if ( 'media-new.php' === $pagenow && self::exists( self::requested_folder() ) ) {
			/* translators: %s: folder name. */
			echo '<p>' . esc_html( sprintf( __( 'Files go into the folder “%s”.', 'liteforge-site-tools' ), html_entity_decode( get_term( self::requested_folder() )->name, ENT_QUOTES, 'UTF-8' ) ) ) . '</p>';
			echo '<input type="hidden" name="lfst_folder" value="' . esc_attr( (string) self::requested_folder() ) . '">';
		}
	}

	/**
	 * Loads the folder tree wherever WordPress loads its media window.
	 *
	 * @return void
	 */
	public static function enqueue_frame(): void {
		if ( is_admin() && self::can_create() ) {
			self::enqueue( array( 'media-views' ) );
		}
	}

	/**
	 * Loads the folder tree in the list view, and the upload folder on the “Add Media File” screen.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function enqueue_list( $hook ): void {
		if ( in_array( $hook, array( 'upload.php', 'media-new.php' ), true ) && self::can_create() ) {
			self::enqueue();
		}
	}

	/**
	 * Loads the folder tree and its data.
	 *
	 * @param string[] $extra Additional script handles.
	 * @return void
	 */
	private static function enqueue( array $extra = array() ): void {
		if ( wp_script_is( 'lfst-media-library' ) ) {
			return;
		}
		Admin::enqueue( 'media-library', $extra );
		$data = self::tree() + array(
			'canManage' => self::can_manage(),
			'colours'   => self::COLOURS,
			'folder'    => self::requested_folder(),
			'listUrl'   => admin_url( 'upload.php' ),
		);
		wp_add_inline_script( 'lfst-media-library', 'window.lfstMediaFolders = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
