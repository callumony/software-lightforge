<?php
/**
 * Roles module: create roles and choose what they may do.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Roles;

use Liteforge\SiteTools\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Manages roles and capabilities, with protection against locking everybody out.
 */
final class Roles implements Module {

	private const BEFORE = 'lfst_roles_before';

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'roles';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Roles', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Creates roles for people who work on the site, and sets what each role may do.', 'liteforge-site-tools' );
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
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'lfst_restore_record', array( $this, 'restore' ), 10, 4 );
		add_filter( 'lfst_trash_types', array( $this, 'trash_type' ) );
	}

	/**
	 * Only people who may change settings and the roles of others can manage roles.
	 *
	 * @return bool
	 */
	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'promote_users' ) && current_user_can( 'edit_users' );
	}

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public function routes(): void {
		$role = array(
			'type'      => 'string',
			'required'  => true,
			'pattern'   => '^[a-z0-9_-]+$',
			'minLength' => 1,
			'maxLength' => 60,
		);
		$name = array(
			'type'              => 'string',
			'required'          => true,
			'minLength'         => 1,
			'maxLength'         => 60,
			'sanitize_callback' => 'sanitize_text_field',
		);
		$make = static fn( string $method, array $callback, array $args = array() ): array => array(
			'methods'             => $method,
			'callback'            => $callback,
			'permission_callback' => array( self::class, 'allowed' ),
			'args'                => $args,
		);
		register_rest_route(
			'liteforge/v1',
			'/roles',
			array(
				$make( 'GET', array( $this, 'state' ) ),
				$make(
					'POST',
					array( $this, 'create' ),
					array(
						'name' => $name,
						'copy' => array( 'required' => false ) + $role,
					)
				),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/roles/(?P<role>[a-z0-9_-]+)',
			array(
				$make(
					'PUT',
					array( $this, 'update' ),
					array(
						'role'         => $role,
						'name'         => $name,
						'capabilities' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 1000,
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 191,
							),
						),
					)
				),
				$make(
					'DELETE',
					array( $this, 'delete' ),
					array(
						'role' => $role,
						'move' => $role,
					)
				),
			)
		);
		register_rest_route( 'liteforge/v1', '/roles-undo', $make( 'POST', array( $this, 'undo' ) ) );
	}

	/**
	 * Roles, capabilities and whether the last change can be undone.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$users = count_users();
		$roles = array();
		$mine  = wp_get_current_user()->roles;
		foreach ( wp_roles()->roles as $id => $role ) {
			$roles[] = array(
				'id'           => (string) $id,
				'name'         => translate_user_role( $role['name'] ),
				'users'        => (int) ( $users['avail_roles'][ $id ] ?? 0 ),
				'capabilities' => array_map( 'strval', array_keys( array_filter( $role['capabilities'] ) ) ),
				'builtin'      => in_array( $id, array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ), true ),
				'default'      => get_option( 'default_role' ) === $id,
				'mine'         => in_array( $id, $mine, true ),
			);
		}
		return array(
			'roles'     => $roles,
			'groups'    => Capabilities::groups(),
			'essential' => Capabilities::ESSENTIAL,
			'undo'      => is_array( get_option( self::BEFORE ) ),
		);
	}

	/**
	 * Keeps the roles as they are, so that one change can be undone.
	 *
	 * @return void
	 */
	private function remember(): void {
		update_option( self::BEFORE, wp_roles()->roles, false );
	}

	/**
	 * Capabilities the current person may hand out: known ones they have themselves.
	 *
	 * @param string[] $wanted Capabilities.
	 * @return string[] The ones that must be refused.
	 */
	private static function refused( array $wanted ): array {
		$known = array();
		foreach ( Capabilities::groups() as $group ) {
			$known = array_merge( $known, array_column( $group['items'], 'id' ) );
		}
		return array_values( array_filter( $wanted, static fn( $cap ) => ! in_array( $cap, $known, true ) || ( in_array( $cap, Capabilities::POWERFUL, true ) && ! wp_get_current_user()->has_cap( $cap ) && ! in_array( $cap, array( 'edit_plugins', 'edit_themes', 'edit_files', 'unfiltered_upload', 'unfiltered_html' ), true ) ) ) );
	}

	/**
	 * Creates a role, empty or as a copy of another.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create( $request ) {
		$base = str_replace( '-', '_', sanitize_title( $request['name'] ) );
		$base = preg_match( '/^[a-z0-9_]+$/', $base ) ? substr( $base, 0, 50 ) : 'role';
		$id   = $base;
		for ( $n = 2; wp_roles()->is_role( $id ); $n++ ) {
			$id = "{$base}_{$n}";
		}
		$caps = array( 'read' => true );
		if ( $request['copy'] ) {
			$from = get_role( $request['copy'] );
			if ( ! $from ) {
				return self::missing();
			}
			$caps = array_filter( $from->capabilities );
			if ( self::refused( array_map( 'strval', array_diff( array_keys( $caps ), self::levels( $caps ) ) ) ) ) {
				return new \WP_Error( 'lfst_role_power', __( 'You cannot copy a role that may do more than you.', 'liteforge-site-tools' ), array( 'status' => 403 ) );
			}
		}
		$this->remember();
		add_role( $id, $request['name'], $caps );
		return array( 'created' => $id ) + $this->state();
	}

	/**
	 * Old numeric levels, which some plugins still read. They are kept as they are.
	 *
	 * @param array<string, bool> $caps Capabilities.
	 * @return string[]
	 */
	private static function levels( array $caps ): array {
		return array_values( array_filter( array_map( 'strval', array_keys( $caps ) ), static fn( $c ) => 1 === preg_match( '/^level_\d+$/', $c ) ) );
	}

	/**
	 * Changes the name and capabilities of a role.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function update( $request ) {
		$id   = $request['role'];
		$role = get_role( $id );
		if ( ! $role ) {
			return self::missing();
		}
		$wanted = array_values( array_unique( $request['capabilities'] ) );
		$had    = array_map( 'strval', array_keys( array_filter( $role->capabilities ) ) );
		if ( self::refused( array_values( array_diff( $wanted, $had ) ) ) ) {
			return new \WP_Error( 'lfst_role_power', __( 'You cannot allow something that you may not do yourself.', 'liteforge-site-tools' ), array( 'status' => 403 ) );
		}
		if ( 'administrator' === $id && array_diff( Capabilities::ESSENTIAL, $wanted ) ) {
			return new \WP_Error( 'lfst_role_lockout', __( 'Administrators keep the rights they need to manage the site. Without them nobody could undo the change.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$user  = wp_get_current_user();
		$other = array();
		foreach ( array_diff( $user->roles, array( $id ) ) as $r ) {
			$other += array_filter( get_role( $r )->capabilities ?? array() );
		}
		if ( in_array( $id, $user->roles, true ) && ! is_super_admin() && array_diff( array( 'manage_options', 'promote_users', 'edit_users' ), $wanted, array_keys( $other ) ) ) {
			return new \WP_Error( 'lfst_role_lockout', __( 'This would take away your own access to this screen. Ask another administrator to make the change.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$this->remember();
		$all  = wp_roles();
		$caps = array_fill_keys( array_merge( $wanted, self::levels( $role->capabilities ) ), true );
		// Capabilities that were refused on purpose stay refused.
		foreach ( $role->capabilities as $cap => $on ) {
			if ( ! $on && ! isset( $caps[ $cap ] ) ) {
				$caps[ $cap ] = false;
			}
		}
		$all->roles[ $id ] = array(
			'name'         => translate_user_role( $all->roles[ $id ]['name'] ) === $request['name'] ? $all->roles[ $id ]['name'] : $request['name'],
			'capabilities' => $caps,
		);
		$this->store( $all->roles );
		return $this->state();
	}

	/**
	 * Writes all roles at once and loads them again.
	 *
	 * @param array<string, array{name: string, capabilities: array<string, bool>}> $roles Roles.
	 * @return void
	 */
	private function store( array $roles ): void {
		update_option( wp_roles()->role_key, $roles );
		wp_roles()->for_site();
	}

	/**
	 * Deletes a role and gives its users another one.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function delete( $request ) {
		$id   = $request['role'];
		$move = $request['move'];
		if ( ! get_role( $id ) || ! get_role( $move ) || $id === $move ) {
			return self::missing();
		}
		if ( 'administrator' === $id || in_array( $id, wp_get_current_user()->roles, true ) ) {
			return new \WP_Error( 'lfst_role_lockout', __( 'The administrator role and your own role cannot be deleted.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( 'administrator' === $move ) {
			return new \WP_Error( 'lfst_role_power', __( 'People cannot be made administrators this way. Do that for each person under Users.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$users = get_users(
			array(
				'role'   => $id,
				'fields' => 'ID',
				'number' => 5001,
			)
		);
		if ( count( $users ) > 5000 ) {
			return new \WP_Error( 'lfst_role_many', __( 'More than 5,000 people have this role. Move them under Users first.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$data = array(
			'role'  => wp_roles()->roles[ $id ],
			'users' => array_map( 'intval', $users ),
		);
		apply_filters( 'lfst_trash_record', false, 'role', $id, wp_roles()->roles[ $id ]['name'], $data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Belongs to the trash module.
		$this->remember();
		foreach ( $users as $user_id ) {
			$user = get_userdata( (int) $user_id );
			$user->remove_role( $id );
			if ( ! $user->roles ) {
				$user->add_role( $move );
			}
		}
		if ( get_option( 'default_role' ) === $id ) {
			update_option( 'default_role', $move );
		}
		remove_role( $id );
		return $this->state();
	}

	/**
	 * Puts the roles back to how they were before the last change.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function undo() {
		$before = get_option( self::BEFORE );
		if ( ! is_array( $before ) || array_diff( Capabilities::ESSENTIAL, array_keys( array_filter( $before['administrator']['capabilities'] ?? array() ) ) ) ) {
			return new \WP_Error( 'lfst_no_undo', __( 'There is no change to undo.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		// A role that was created since then and has users would leave them without any role.
		$users = count_users();
		foreach ( array_diff_key( wp_roles()->roles, $before ) as $id => $role ) {
			if ( ! empty( $users['avail_roles'][ $id ] ) ) {
				/* translators: %s: role name. */
				return new \WP_Error( 'lfst_no_undo', sprintf( __( 'People already have the role "%s". Give them another role first.', 'liteforge-site-tools' ), $role['name'] ), array( 'status' => 409 ) );
			}
		}
		$this->store( $before );
		delete_option( self::BEFORE );
		return $this->state();
	}

	/**
	 * Restores a deleted role from the trash, and gives it back to the people who had it.
	 *
	 * @param mixed  $restored Result so far.
	 * @param string $type     Record type.
	 * @param string $id       Role.
	 * @param mixed  $data     Stored role and users.
	 * @return mixed
	 */
	public function restore( $restored, $type, $id, $data ) {
		if ( 'role' !== $type || ! is_array( $data ) || empty( $data['role']['name'] ) ) {
			return $restored;
		}
		if ( ! self::allowed() ) {
			return new \WP_Error( 'lfst_role_power', __( 'You are not allowed to manage roles.', 'liteforge-site-tools' ) );
		}
		if ( get_role( $id ) ) {
			return new \WP_Error( 'lfst_role_exists', __( 'A role with this name exists again. Delete it first.', 'liteforge-site-tools' ) );
		}
		add_role( $id, $data['role']['name'], $data['role']['capabilities'] );
		foreach ( (array) ( $data['users'] ?? array() ) as $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( $user && is_user_member_of_blog( $user->ID ) ) {
				$user->add_role( $id );
			}
		}
		return true;
	}

	/**
	 * Names roles in the trash.
	 *
	 * @param array<string, array<string, string>> $types Record types.
	 * @return array<string, array<string, string>>
	 */
	public function trash_type( $types ): array {
		$types['role'] = array(
			'label'      => __( 'Role', 'liteforge-site-tools' ),
			'capability' => 'promote_users',
		);
		return $types;
	}

	/**
	 * The error for a role that does not exist.
	 *
	 * @return \WP_Error
	 */
	private static function missing(): \WP_Error {
		return new \WP_Error( 'lfst_no_role', __( 'This role no longer exists. Reload the screen.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
	}
}
