<?php
/**
 * Events of the activity log.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Activity;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to WordPress and to the other features.
 */
final class Recorder {

	/** Post types that are made by programs, not by people. */
	private const SKIP = array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'attachment' );

	/** WordPress settings worth recording. */
	private const OPTIONS = array( 'blogname', 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts', 'blog_public', 'default_comment_status', 'WPLANG', 'timezone_string' );

	/**
	 * Names of the events.
	 *
	 * @return array<string, string>
	 */
	public static function events(): array {
		return array(
			'signed_in'          => __( 'Signed in', 'liteforge-site-tools' ),
			'content_added'      => __( 'Content created', 'liteforge-site-tools' ),
			'content_published'  => __( 'Content published', 'liteforge-site-tools' ),
			'content_changed'    => __( 'Published content changed', 'liteforge-site-tools' ),
			'content_hidden'     => __( 'Content taken offline', 'liteforge-site-tools' ),
			'content_trashed'    => __( 'Content moved to the trash', 'liteforge-site-tools' ),
			'content_restored'   => __( 'Content restored', 'liteforge-site-tools' ),
			'content_deleted'    => __( 'Content deleted for good', 'liteforge-site-tools' ),
			'style_changed'      => __( 'Site styles changed', 'liteforge-site-tools' ),
			'file_added'         => __( 'File uploaded', 'liteforge-site-tools' ),
			'file_replaced'      => __( 'File replaced', 'liteforge-site-tools' ),
			'file_deleted'       => __( 'File deleted', 'liteforge-site-tools' ),
			'term_deleted'       => __( 'Category or tag deleted', 'liteforge-site-tools' ),
			'plugin_on'          => __( 'Plugin switched on', 'liteforge-site-tools' ),
			'plugin_off'         => __( 'Plugin switched off', 'liteforge-site-tools' ),
			'plugin_deleted'     => __( 'Plugin deleted', 'liteforge-site-tools' ),
			'updated'            => __( 'Installed or updated', 'liteforge-site-tools' ),
			'theme_restored'     => __( 'Earlier theme version put back', 'liteforge-site-tools' ),
			'theme_switched'     => __( 'Theme changed', 'liteforge-site-tools' ),
			'user_added'         => __( 'User added', 'liteforge-site-tools' ),
			'user_deleted'       => __( 'User deleted', 'liteforge-site-tools' ),
			'user_role'          => __( 'Role of a user changed', 'liteforge-site-tools' ),
			'setting_changed'    => __( 'WordPress setting changed', 'liteforge-site-tools' ),
			'feature_settings'   => __( 'Feature settings saved', 'liteforge-site-tools' ),
			'features_switched'  => __( 'Features switched on or off', 'liteforge-site-tools' ),
			'security_setting'   => __( 'Security setting changed', 'liteforge-site-tools' ),
			'security_finding'   => __( 'Security scan found something', 'liteforge-site-tools' ),
			'security_locked'    => __( 'Sign-in locked after wrong passwords', 'liteforge-site-tools' ),
			'backup_made'        => __( 'Backup made', 'liteforge-site-tools' ),
			'backup_failed'      => __( 'Backup failed', 'liteforge-site-tools' ),
			'backup_restored'    => __( 'Backup restored', 'liteforge-site-tools' ),
			'publish_overridden' => __( 'Published although must-haves were missing', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Adds the listeners.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_login', static fn( $name, $user = null ) => Log::add( 'signed_in', '', '', $user instanceof \WP_User ? $user->ID : 0 ), 10, 2 );
		add_action( 'transition_post_status', array( self::class, 'status' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'updated' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'deleted' ), 10, 2 );
		add_action( 'add_attachment', static fn( $id ) => Log::add( 'file_added', wp_basename( (string) get_attached_file( $id ) ), "post:{$id}" ) );
		add_action( 'delete_attachment', static fn( $id ) => Log::add( 'file_deleted', wp_basename( (string) get_attached_file( $id ) ), "post:{$id}" ) );
		add_action( 'lfst_media_replaced', static fn( $id ) => Log::add( 'file_replaced', wp_basename( (string) get_attached_file( $id ) ), "post:{$id}" ) );
		add_action( 'pre_delete_term', array( self::class, 'term' ), 10, 2 );
		add_action( 'activated_plugin', static fn( $file ) => Log::add( 'plugin_on', self::plugin( $file ), "plugin:{$file}" ) );
		add_action( 'deactivated_plugin', static fn( $file ) => Log::add( 'plugin_off', self::plugin( $file ), "plugin:{$file}" ) );
		add_action( 'delete_plugin', static fn( $file ) => Log::add( 'plugin_deleted', self::plugin( $file ), "plugin:{$file}" ) );
		add_action( 'upgrader_process_complete', array( self::class, 'upgraded' ), 10, 2 );
		add_action( 'switch_theme', static fn( $name ) => Log::add( 'theme_switched', (string) $name ) );
		add_action( 'lfst_theme_restored', static fn( $version ) => Log::add( 'theme_restored', (string) $version ) );
		add_action( 'user_register', static fn( $id ) => Log::add( 'user_added', self::user( $id ), "user:{$id}" ) );
		add_action( 'delete_user', static fn( $id ) => Log::add( 'user_deleted', self::user( $id ), "user:{$id}" ) );
		add_action( 'set_user_role', array( self::class, 'role' ), 10, 3 );
		add_action( 'updated_option', array( self::class, 'option' ), 10, 3 );
		add_action( 'lfst_settings_saved', array( self::class, 'settings' ) );
		add_action( 'lfst_security_setting_changed', static fn( $key, $value = null, $old = null, $title = '' ) => Log::add( 'security_setting', (string) ( $title ? $title : $key ) ), 10, 4 );
		add_action( 'lfst_security_finding', static fn( $finding ) => Log::add( 'security_finding', (string) ( $finding['title'] ?? '' ), '', 0 ) );
		add_action( 'lfst_security_login_locked', static fn() => Log::add( 'security_locked', '', '', 0 ), 10, 0 );
		add_action( 'lfst_backup_finished', static fn() => Log::add( 'backup_made' ), 10, 0 );
		add_action( 'lfst_backup_failed', static fn( $reason ) => Log::add( 'backup_failed', (string) $reason ) );
		add_action( 'lfst_backup_restored', static fn() => Log::add( 'backup_restored' ), 10, 0 );
		add_action( 'lfst_content_audited', array( self::class, 'audited' ) );
	}

	/**
	 * Name of a plugin.
	 *
	 * @param string $file Main file, relative to the plugin folder.
	 * @return string
	 */
	private static function plugin( string $file ): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$path = WP_PLUGIN_DIR . "/{$file}";
		$name = is_file( $path ) ? get_plugin_data( $path, false, false )['Name'] : '';
		return '' !== $name ? $name : $file;
	}

	/**
	 * Name of a person.
	 *
	 * @param int $id User.
	 * @return string
	 */
	private static function user( int $id ): string {
		$user = get_userdata( $id );
		return $user ? $user->display_name : '';
	}

	/**
	 * Title and type of a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function post( \WP_Post $post ): string {
		$type  = get_post_type_object( $post->post_type );
		$title = trim( wp_strip_all_tags( $post->post_title ) );
		return ( '' !== $title ? $title : __( '(no title)', 'liteforge-site-tools' ) ) . ( $type ? " ({$type->labels->singular_name})" : '' );
	}

	/**
	 * Whether a post is worth recording.
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	private static function records( $post ): bool {
		return $post instanceof \WP_Post && ! in_array( $post->post_type, self::SKIP, true );
	}

	/**
	 * Records a change of status.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function status( $new_status, $old_status, $post ): void {
		if ( $post instanceof \WP_Post && 'wp_global_styles' === $post->post_type && 'publish' === $new_status ) {
			Log::add( 'style_changed' );
		}
		if ( $new_status === $old_status || 'auto-draft' === $new_status || 'inherit' === $new_status || ! self::records( $post ) ) {
			return;
		}
		if ( 'trash' === $new_status ) {
			$event = 'content_trashed';
		} elseif ( 'trash' === $old_status ) {
			$event = 'content_restored';
		} elseif ( 'publish' === $new_status ) {
			$event = 'content_published';
		} elseif ( 'publish' === $old_status ) {
			$event = 'content_hidden';
		} elseif ( 'new' === $old_status || 'auto-draft' === $old_status ) {
			$event = 'content_added';
		} else {
			return;
		}
		Log::add( $event, self::post( $post ), "post:{$post->ID}" );
	}

	/**
	 * Records a change to published content.
	 *
	 * @param int      $id     Post.
	 * @param \WP_Post $after  New values.
	 * @param \WP_Post $before Old values.
	 * @return void
	 */
	public static function updated( $id, $after, $before ): void {
		if ( self::records( $after ) && 'publish' === $after->post_status && 'publish' === $before->post_status && array( $after->post_title, $after->post_content, $after->post_excerpt, $after->post_name, $after->post_parent ) !== array( $before->post_title, $before->post_content, $before->post_excerpt, $before->post_name, $before->post_parent ) ) {
			Log::add( 'content_changed', self::post( $after ), "post:{$id}" );
		}
	}

	/**
	 * Records content that is deleted for good.
	 *
	 * @param int      $id   Post.
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function deleted( $id, $post ): void {
		if ( self::records( $post ) && 'auto-draft' !== $post->post_status ) {
			Log::add( 'content_deleted', self::post( $post ), "post:{$id}" );
		}
	}

	/**
	 * Records a deleted category or tag.
	 *
	 * @param int    $id       Term.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function term( $id, $taxonomy ): void {
		$term = get_term( $id, $taxonomy );
		if ( $term instanceof \WP_Term ) {
			Log::add( 'term_deleted', $term->name, "term:{$id}" );
		}
	}

	/**
	 * Records installed and updated plugins, themes and WordPress itself.
	 *
	 * @param mixed                $upgrader Upgrader.
	 * @param array<string, mixed> $about    What was done.
	 * @return void
	 */
	public static function upgraded( $upgrader, $about ): void {
		$type = (string) ( $about['type'] ?? '' );
		if ( 'plugin' === $type ) {
			$names = array_map( static fn( $file ) => self::plugin( (string) $file ), (array) ( $about['plugins'] ?? $about['plugin'] ?? array() ) );
			if ( ! $names && $upgrader instanceof \Plugin_Upgrader ) {
				$names = array( (string) ( $upgrader->new_plugin_data['Name'] ?? '' ) );
			}
		} elseif ( 'theme' === $type ) {
			$names = array_map( static fn( $slug ) => (string) wp_get_theme( (string) $slug )->get( 'Name' ), (array) ( $about['themes'] ?? $about['theme'] ?? array() ) );
		} else {
			$names = 'core' === $type ? array( 'WordPress' ) : array();
		}
		$names = array_filter( $names );
		if ( $names ) {
			Log::add( 'updated', implode( ', ', $names ) );
		}
	}

	/**
	 * Records a changed role. A new user is recorded as such.
	 *
	 * @param int      $id   User.
	 * @param string   $role New role.
	 * @param string[] $old  Old roles.
	 * @return void
	 */
	public static function role( $id, $role, $old ): void {
		if ( $old && array( $role ) !== array_values( $old ) ) {
			$names = wp_roles()->get_names();
			Log::add( 'user_role', self::user( $id ) . ': ' . ( isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : __( 'no role', 'liteforge-site-tools' ) ), "user:{$id}" );
		}
	}

	/**
	 * Records a changed WordPress setting. Values are not stored.
	 *
	 * @param string $name  Option.
	 * @param mixed  $old   Old value.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public static function option( $name, $old, $value ): void {
		if ( 'lfst_enabled_modules' === $name ) {
			$title   = static fn( string $id ): string => Plugin::module( $id )?->title() ?? $id;
			$changes = array_merge(
				/* translators: %s: name of a feature. */
				array_map( static fn( $id ) => sprintf( __( '%s on', 'liteforge-site-tools' ), $title( $id ) ), array_diff( (array) $value, (array) $old ) ),
				/* translators: %s: name of a feature. */
				array_map( static fn( $id ) => sprintf( __( '%s off', 'liteforge-site-tools' ), $title( $id ) ), array_diff( (array) $old, (array) $value ) )
			);
			Log::add( 'features_switched', implode( ', ', $changes ) );
		} elseif ( in_array( $name, self::OPTIONS, true ) ) {
			Log::add( 'setting_changed', $name );
		}
	}

	/**
	 * Records saved feature settings.
	 *
	 * @param string $id Module.
	 * @return void
	 */
	public static function settings( $id ): void {
		Log::add( 'feature_settings', Plugin::module( (string) $id )?->title() ?? (string) $id );
	}

	/**
	 * Records content that was published although something was missing.
	 *
	 * @param array<string, mixed> $audit Result of the check.
	 * @return void
	 */
	public static function audited( $audit ): void {
		if ( is_array( $audit ) && 'overridden' === ( $audit['outcome'] ?? '' ) ) {
			Log::add( 'publish_overridden', (string) ( $audit['post_title'] ?? '' ) );
		}
	}
}
