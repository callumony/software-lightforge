<?php
/**
 * Capabilities in plain words.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Names and groups the things a role can be allowed to do.
 */
final class Capabilities {

	/**
	 * Capabilities that give control over the whole site. The screen warns before one is given to another role.
	 */
	public const POWERFUL = array( 'manage_options', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'install_plugins', 'activate_plugins', 'edit_plugins', 'delete_plugins', 'update_plugins', 'upload_plugins', 'install_themes', 'edit_themes', 'switch_themes', 'delete_themes', 'update_themes', 'upload_themes', 'update_core', 'edit_files', 'unfiltered_html', 'unfiltered_upload', 'import', 'export', 'edit_theme_options' );

	/**
	 * What an administrator needs to be able to undo a mistake.
	 */
	public const ESSENTIAL = array( 'read', 'manage_options', 'list_users', 'edit_users', 'promote_users', 'create_users', 'activate_plugins', 'switch_themes', 'edit_theme_options' );

	/**
	 * All capabilities known to the site, in groups.
	 *
	 * @return list<array{title: string, items: list<array{id: string, label: string, powerful: bool}>}>
	 */
	public static function groups(): array {
		$known  = self::known();
		$all    = array();
		$groups = array();
		foreach ( wp_roles()->roles as $role ) {
			$all += $role['capabilities'];
		}
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			foreach ( (array) $type->cap as $name => $cap ) {
				if ( $type->map_meta_cap && in_array( $name, array( 'edit_post', 'read_post', 'delete_post' ), true ) ) {
					continue;
				}
				$all[ $cap ] = true;
			}
		}
		foreach ( $known as $title => $items ) {
			$list = array();
			foreach ( $items as $id => $label ) {
				$list[] = self::item( $id, $label );
				unset( $all[ $id ] );
			}
			$groups[] = array(
				'title' => $title,
				'items' => $list,
			);
		}
		$rest = array_filter( array_keys( $all ), static fn( $id ) => is_string( $id ) && ! preg_match( '/^level_\d+$/', $id ) && 'do_not_allow' !== $id );
		sort( $rest );
		if ( $rest ) {
			$groups[] = array(
				'title' => __( 'Added by plugins and this theme', 'liteforge-site-tools' ),
				'items' => array_map( static fn( $id ) => self::item( $id, ucfirst( str_replace( array( '_', '-' ), ' ', $id ) ) ), $rest ),
			);
		}
		return $groups;
	}

	/**
	 * Describes one capability.
	 *
	 * @param string $id    Capability.
	 * @param string $label Plain name.
	 * @return array{id: string, label: string, powerful: bool}
	 */
	private static function item( string $id, string $label ): array {
		return array(
			'id'       => $id,
			'label'    => $label,
			'powerful' => in_array( $id, self::POWERFUL, true ),
		);
	}

	/**
	 * Capabilities of WordPress itself.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function known(): array {
		return array(
			__( 'Posts', 'liteforge-site-tools' )          => array(
				'read'                   => __( 'Sign in and see the profile page', 'liteforge-site-tools' ),
				'edit_posts'             => __( 'Write and edit own posts', 'liteforge-site-tools' ),
				'publish_posts'          => __( 'Publish posts', 'liteforge-site-tools' ),
				'edit_published_posts'   => __( 'Change own published posts', 'liteforge-site-tools' ),
				'edit_others_posts'      => __( 'Edit posts of other people', 'liteforge-site-tools' ),
				'delete_posts'           => __( 'Delete own drafts', 'liteforge-site-tools' ),
				'delete_published_posts' => __( 'Delete own published posts', 'liteforge-site-tools' ),
				'delete_others_posts'    => __( 'Delete posts of other people', 'liteforge-site-tools' ),
				'read_private_posts'     => __( 'Read private posts', 'liteforge-site-tools' ),
				'edit_private_posts'     => __( 'Edit private posts', 'liteforge-site-tools' ),
				'delete_private_posts'   => __( 'Delete private posts', 'liteforge-site-tools' ),
				'manage_categories'      => __( 'Manage categories and tags', 'liteforge-site-tools' ),
				'moderate_comments'      => __( 'Approve and edit comments', 'liteforge-site-tools' ),
			),
			__( 'Pages', 'liteforge-site-tools' )          => array(
				'edit_pages'             => __( 'Write and edit own pages', 'liteforge-site-tools' ),
				'publish_pages'          => __( 'Publish pages', 'liteforge-site-tools' ),
				'edit_published_pages'   => __( 'Change own published pages', 'liteforge-site-tools' ),
				'edit_others_pages'      => __( 'Edit pages of other people', 'liteforge-site-tools' ),
				'delete_pages'           => __( 'Delete own page drafts', 'liteforge-site-tools' ),
				'delete_published_pages' => __( 'Delete own published pages', 'liteforge-site-tools' ),
				'delete_others_pages'    => __( 'Delete pages of other people', 'liteforge-site-tools' ),
				'read_private_pages'     => __( 'Read private pages', 'liteforge-site-tools' ),
				'edit_private_pages'     => __( 'Edit private pages', 'liteforge-site-tools' ),
				'delete_private_pages'   => __( 'Delete private pages', 'liteforge-site-tools' ),
			),
			__( 'Media and files', 'liteforge-site-tools' ) => array(
				'upload_files'      => __( 'Upload pictures and documents', 'liteforge-site-tools' ),
				'unfiltered_upload' => __( 'Upload any type of file', 'liteforge-site-tools' ),
				'unfiltered_html'   => __( 'Use scripts and any HTML in content', 'liteforge-site-tools' ),
				'edit_files'        => __( 'Edit files on the server', 'liteforge-site-tools' ),
			),
			__( 'Design', 'liteforge-site-tools' )         => array(
				'edit_theme_options' => __( 'Change header, footer, menus and styles', 'liteforge-site-tools' ),
				'switch_themes'      => __( 'Switch the theme', 'liteforge-site-tools' ),
				'install_themes'     => __( 'Install themes', 'liteforge-site-tools' ),
				'upload_themes'      => __( 'Upload themes', 'liteforge-site-tools' ),
				'update_themes'      => __( 'Update themes', 'liteforge-site-tools' ),
				'delete_themes'      => __( 'Delete themes', 'liteforge-site-tools' ),
				'edit_themes'        => __( 'Edit theme files', 'liteforge-site-tools' ),
			),
			__( 'Plugins', 'liteforge-site-tools' )        => array(
				'activate_plugins' => __( 'Switch plugins on and off', 'liteforge-site-tools' ),
				'install_plugins'  => __( 'Install plugins', 'liteforge-site-tools' ),
				'upload_plugins'   => __( 'Upload plugins', 'liteforge-site-tools' ),
				'update_plugins'   => __( 'Update plugins', 'liteforge-site-tools' ),
				'delete_plugins'   => __( 'Delete plugins', 'liteforge-site-tools' ),
				'edit_plugins'     => __( 'Edit plugin files', 'liteforge-site-tools' ),
			),
			__( 'People', 'liteforge-site-tools' )         => array(
				'list_users'    => __( 'See the list of users', 'liteforge-site-tools' ),
				'create_users'  => __( 'Add users', 'liteforge-site-tools' ),
				'edit_users'    => __( 'Edit users', 'liteforge-site-tools' ),
				'promote_users' => __( 'Change the role of users', 'liteforge-site-tools' ),
				'remove_users'  => __( 'Remove users from this site', 'liteforge-site-tools' ),
				'delete_users'  => __( 'Delete users', 'liteforge-site-tools' ),
			),
			__( 'Site', 'liteforge-site-tools' )           => array(
				'manage_options' => __( 'Change all settings', 'liteforge-site-tools' ),
				'edit_dashboard' => __( 'Arrange the dashboard', 'liteforge-site-tools' ),
				'manage_links'   => __( 'Manage links', 'liteforge-site-tools' ),
				'update_core'    => __( 'Update WordPress', 'liteforge-site-tools' ),
				'import'         => __( 'Import content', 'liteforge-site-tools' ),
				'export'         => __( 'Export content', 'liteforge-site-tools' ),
			),
		);
	}
}
