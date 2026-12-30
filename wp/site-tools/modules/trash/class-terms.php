<?php
/**
 * Categories, tags, custom terms and classic menus.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Rows are copied and put back exactly, which the term functions cannot do.

/**
 * Copies a term before WordPress deletes it, and puts it back with the same identifiers.
 */
final class Terms implements Kind {

	/**
	 * Records being written while WordPress deletes a term, keyed by taxonomy and term.
	 *
	 * @var array<string, int>
	 */
	public static array $open = array();

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'pre_delete_term', array( self::class, 'capture' ), 1, 2 );
		add_action( 'delete_term', array( self::class, 'captured' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Copies everything WordPress is about to remove or change.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function capture( $term_id, $taxonomy ): void {
		global $wpdb;
		$object = get_taxonomy( $taxonomy );
		if ( ! $object || ! ( $object->show_ui || 'nav_menu' === $taxonomy ) || ! Bin::collects( 'term', $taxonomy, (string) $term_id ) ) {
			return;
		}
		$term_id = (int) $term_id;
		$term    = $wpdb->get_row( $wpdb->prepare( "SELECT name, slug, term_group FROM {$wpdb->terms} WHERE term_id = %d", $term_id ), ARRAY_A );
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT term_taxonomy_id, description, parent FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", $term_id, $taxonomy ), ARRAY_A );
		if ( ! $term || ! $row ) {
			return;
		}
		$tt_id = (int) $row['term_taxonomy_id'];
		$ids   = static fn( string $sql, ...$values ): array => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, ...$values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Constant strings below.
		$data  = array(
			'name'        => $term['name'],
			'slug'        => $term['slug'],
			'group'       => (int) $term['term_group'],
			'tt_id'       => $tt_id,
			'description' => $row['description'],
			'parent'      => (int) $row['parent'],
			'was_under'   => self::parent_before( $term_id, $taxonomy, (int) $row['parent'] ),
			'shared'      => count( $ids( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d", $term_id ) ) > 1,
			'meta'        => $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id = %d ORDER BY meta_id", $term_id ), ARRAY_N ),
			'children'    => $object->hierarchical ? $ids( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE parent = %d AND taxonomy = %s", $term_id, $taxonomy ) : array(),
			'objects'     => array_map( static fn( array $pair ): array => array( (int) $pair[0], (int) $pair[1] ), $wpdb->get_results( $wpdb->prepare( "SELECT object_id, term_order FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d", $tt_id ), ARRAY_N ) ),
			// Objects in no other term. WordPress moves these to the default term.
			'only'        => $ids( "SELECT r.object_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id AND t.taxonomy = %s WHERE r.object_id IN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d ) GROUP BY r.object_id HAVING COUNT(*) = 1", $taxonomy, $tt_id ),
			'locations'   => 'nav_menu' === $taxonomy ? array_map( 'strval', array_keys( array_map( 'intval', get_nav_menu_locations() ), $term_id, true ) ) : array(),
		);
		$record = Store::add( 'term', $taxonomy, (string) $term_id, $term['name'], $data, 'moving' );
		if ( ! $record ) {
			Bin::stop( __( 'This was not deleted, because a copy could not be saved in the trash. Check that the database has free space, then try again.', 'liteforge-site-tools' ) );
		}
		self::$open[ "{$taxonomy}:{$term_id}" ] = $record;
		// Items of a menu are deleted just before the menu itself. Tie them to it so they are restored together.
		foreach ( 'nav_menu' === $taxonomy ? array_intersect( array_column( $data['objects'], 0 ), Posts::$menu_items ) : array() as $item ) {
			update_post_meta( $item, Posts::GROUP, $record );
		}
	}

	/**
	 * Parent a term had before that parent was itself deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent   Present parent.
	 * @return int
	 */
	private static function parent_before( int $term_id, string $taxonomy, int $parent ): int {
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			foreach ( Store::containing( 'term', $taxonomy, (string) $term_id ) as $record ) {
				if ( in_array( $term_id, $record->data['children'] ?? array(), true ) && ( $record->data['parent'] ?? 0 ) === $parent ) {
					return (int) $record->object_id;
				}
			}
		}
		return $parent;
	}

	/**
	 * Marks a copy as complete once WordPress has deleted the term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function captured( $term_id, $tt_id, $taxonomy ): void {
		$key = "{$taxonomy}:{$term_id}";
		if ( isset( self::$open[ $key ] ) ) {
			Store::claim( self::$open[ $key ], 'moving', 'ready' );
			unset( self::$open[ $key ] );
		}
	}

	/**
	 * Whether the current user may act on deleted terms of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function can_type( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );
		return $object ? current_user_can( $object->cap->delete_terms ) && current_user_can( $object->cap->manage_terms ) : current_user_can( 'manage_options' );
	}

	/**
	 * Whether the current user may act on a term.
	 *
	 * @param object $item   Record.
	 * @param string $action Either restore or delete.
	 * @return bool
	 */
	public function can( object $item, string $action ): bool {
		return self::can_type( $item->type );
	}

	/**
	 * Readable name of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	public static function type_label( string $taxonomy ): string {
		$object = get_taxonomy( $taxonomy );
		return 'nav_menu' === $taxonomy ? __( 'Menu', 'liteforge-site-tools' ) : ( $object ? $object->labels->singular_name : $taxonomy );
	}

	/**
	 * List details of a term.
	 *
	 * @param object $item Record.
	 * @return array{name: string, typeLabel: string, user: int|null, size: int|null}
	 */
	public function describe( object $item ): array {
		return array(
			'name'      => $item->label,
			'typeLabel' => self::type_label( $item->type ),
			'user'      => $item->user_id,
			'size'      => null,
		);
	}

	/**
	 * Works out how a term can be put back now.
	 *
	 * @param object $item Record.
	 * @return array{id: int, tt_id: int, insert: bool, slug: string, suffix: string, parent: int} An id of 0 means a new one.
	 */
	private static function plan( object $item ): array {
		global $wpdb;
		$data   = $item->data;
		$id     = (int) $item->object_id;
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT name, slug FROM {$wpdb->terms} WHERE term_id = %d", $id ) );
		$in_tax = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", $id, $item->type ) );
		// Old sites can use one term row in two taxonomies. Then the row is still there and only the link is missing.
		$same = $row && ! $in_tax && ! empty( $data['shared'] ) && $row->slug === $data['slug'] && $row->name === $data['name'];
		$slug = (string) $data['slug'];
		$used = static fn( string $try ): bool => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE t.slug = %s AND x.taxonomy = %s LIMIT 1", $try, $item->type ) );
		for ( $n = 2, $suffix = ''; $used( $slug . $suffix ); $n++ ) {
			$suffix = "-{$n}";
		}
		$parent = 0;
		foreach ( array( (int) ( $data['was_under'] ?? 0 ), (int) $data['parent'] ) as $try ) {
			if ( $try && $try !== $id && get_term( $try, $item->type ) instanceof \WP_Term ) {
				$parent = $try;
				break;
			}
		}
		$tt_taken = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $data['tt_id'] ) );
		return array(
			'id'     => $row && ! $same ? 0 : $id,
			'tt_id'  => $tt_taken ? 0 : (int) $data['tt_id'],
			'insert' => ! $same,
			'slug'   => $slug . $suffix,
			'suffix' => $suffix,
			'parent' => $parent,
		);
	}

	/**
	 * Differences a restored term would have.
	 *
	 * @param object $item Record.
	 * @return string[]|\WP_Error
	 */
	public function conflicts( object $item ) {
		if ( ! taxonomy_exists( $item->type ) ) {
			/* translators: %s: taxonomy identifier. */
			return new \WP_Error( 'lfst_no_taxonomy', sprintf( __( 'The plugin or theme that adds “%s” is off. Turn it on, then restore this again.', 'liteforge-site-tools' ), $item->type ) );
		}
		if ( ! isset( $item->data['name'], $item->data['slug'], $item->data['tt_id'], $item->data['parent'] ) ) {
			return new \WP_Error( 'lfst_damaged', __( 'The saved copy is incomplete and cannot be restored.', 'liteforge-site-tools' ) );
		}
		$plan = self::plan( $item );
		$out  = array();
		if ( ! $plan['id'] ) {
			/* translators: %s: identifier. */
			$out[] = sprintf( __( 'Its number, %s, now belongs to something else, so it will get a new one. Blocks and settings that refer to the old number need to be set again.', 'liteforge-site-tools' ), $item->object_id );
		}
		if ( '' !== $plan['suffix'] ) {
			/* translators: 1: address ending, 2: new address ending. */
			$out[] = sprintf( __( 'Something else now uses the address “%1$s”. This will use “%2$s”.', 'liteforge-site-tools' ), $item->data['slug'], $plan['slug'] );
		}
		$wanted = (int) ( $item->data['was_under'] ?? $item->data['parent'] );
		if ( $wanted && $plan['parent'] !== $wanted ) {
			$out[] = $plan['parent'] ? __( 'Its parent no longer exists, so it will move up one level.', 'liteforge-site-tools' ) : __( 'Its parent no longer exists, so it will be at the top level.', 'liteforge-site-tools' );
		}
		foreach ( self::taken_locations( $item ) as $location ) {
			/* translators: %s: menu location. */
			$out[] = sprintf( __( 'The menu location “%s” now shows another menu. That will not change.', 'liteforge-site-tools' ), get_registered_nav_menus()[ $location ] ?? $location );
		}
		return $out;
	}

	/**
	 * Locations of a menu that another menu has taken.
	 *
	 * @param object $item Record.
	 * @return string[]
	 */
	private static function taken_locations( object $item ): array {
		$now = get_nav_menu_locations();
		return array_filter( $item->data['locations'] ?? array(), static fn( $location ): bool => ! empty( $now[ $location ] ) && (int) $now[ $location ] !== (int) $item->object_id );
	}

	/**
	 * Puts a term back with its meta, parent, children and content links.
	 *
	 * @param object $item Record.
	 * @return true|\WP_Error
	 */
	public function restore( object $item ) {
		global $wpdb;
		if ( ! Store::claim( $item->id, 'ready', 'restoring' ) ) {
			return Bin::busy();
		}
		$plan = self::plan( $item );
		$wpdb->query( 'START TRANSACTION' );
		$ids = self::write( $item, $plan );
		if ( ! $ids || ! Store::delete( $item->id ) ) {
			$wpdb->query( 'ROLLBACK' );
			Store::claim( $item->id, 'restoring', 'ready' );
			return new \WP_Error( 'lfst_not_restored', __( 'The database refused the change, so nothing was restored. It is still in the trash.', 'liteforge-site-tools' ) );
		}
		$wpdb->query( 'COMMIT' );
		$this->refresh( $item, ...$ids );
		return true;
	}

	/**
	 * Writes the rows of a term.
	 *
	 * @param object               $item Record.
	 * @param array<string, mixed> $plan Result of plan().
	 * @return int[]|null Term ID and term taxonomy ID, or null when a query failed.
	 */
	private static function write( object $item, array $plan ): ?array {
		global $wpdb;
		$data    = $item->data;
		$term_id = $plan['id'];
		if ( $plan['insert'] ) {
			$row = array(
				'name'       => $data['name'],
				'slug'       => $plan['slug'],
				'term_group' => (int) ( $data['group'] ?? 0 ),
			);
			if ( 'nav_menu' === $item->type && '' !== $plan['suffix'] ) {
				// WordPress does not allow two menus with one name.
				$row['name'] .= ' ' . ltrim( $plan['suffix'], '-' );
			}
			if ( ! $wpdb->insert( $wpdb->terms, $row + ( $term_id ? array( 'term_id' => $term_id ) : array() ) ) ) {
				return null;
			}
			$term_id = $term_id ? $term_id : (int) $wpdb->insert_id;
		}
		$row = array(
			'term_id'     => $term_id,
			'taxonomy'    => $item->type,
			'description' => (string) ( $data['description'] ?? '' ),
			'parent'      => $plan['parent'],
			'count'       => 0,
		);
		if ( ! $wpdb->insert( $wpdb->term_taxonomy, $row + ( $plan['tt_id'] ? array( 'term_taxonomy_id' => $plan['tt_id'] ) : array() ) ) ) {
			return null;
		}
		$tt_id = $plan['tt_id'] ? $plan['tt_id'] : (int) $wpdb->insert_id;
		return self::attach( $item, $term_id, $tt_id ) ? array( $term_id, $tt_id ) : null;
	}

	/**
	 * Restores meta, content links and children of a term whose own rows exist.
	 *
	 * @param object $item    Record.
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id   Term taxonomy ID.
	 * @return bool
	 */
	private static function attach( object $item, int $term_id, int $tt_id ): bool {
		global $wpdb;
		$data = $item->data;
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE term_id = %d", $term_id ) ) ) {
			foreach ( $data['meta'] ?? array() as $meta ) {
				$row = array(
					'term_id'    => $term_id,
					'meta_key'   => $meta[0], // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => $meta[1], // phpcs:ignore WordPress.DB.SlowDBQuery
				);
				if ( ! $wpdb->insert( $wpdb->termmeta, $row ) ) {
					return false;
				}
			}
		}
		$taxonomy = get_taxonomy( $item->type );
		$posts    = ! array_filter( (array) $taxonomy->object_type, static fn( string $type ): bool => ! post_type_exists( strtok( $type, ':' ) ) );
		foreach ( array_chunk( $data['objects'] ?? array(), 500 ) as $chunk ) {
			$ids = implode( ',', array_map( static fn( array $pair ): int => (int) $pair[0], $chunk ) );
			// Content deleted since then is left out.
			$exist = $posts ? array_flip( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ( {$ids} )" ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL -- Integers.
			$rows  = array();
			foreach ( $chunk as $pair ) {
				if ( null === $exist || isset( $exist[ $pair[0] ] ) ) {
					$rows[] = sprintf( '(%d,%d,%d)', $pair[0], $tt_id, $pair[1] );
				}
			}
			if ( $rows && false === $wpdb->query( "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES " . implode( ',', $rows ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL -- Integers.
				return false;
			}
		}
		$default = self::default_tt( $item->type );
		foreach ( $default && $default !== $tt_id ? array_chunk( array_map( 'intval', $data['only'] ?? array() ), 500 ) : array() as $chunk ) {
			// Take content out of the default term only where that is all it has besides this one.
			$ids  = implode( ',', $chunk );
			$back = $wpdb->get_col( $wpdb->prepare( "SELECT r.object_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id AND t.taxonomy = %s WHERE r.object_id IN ( {$ids} ) GROUP BY r.object_id HAVING COUNT(*) = 2 AND SUM( r.term_taxonomy_id = %d ) = 1", $item->type, $default ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Integers.
			if ( $back ) {
				$ids = implode( ',', array_map( 'intval', $back ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d AND object_id IN ( {$ids} )", $default ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Integers.
			}
		}
		$children = implode( ',', array_map( 'intval', $data['children'] ?? array() ) );
		if ( '' !== $children ) {
			// Only children still where the deletion put them. Any that were moved since stay where they are.
			return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->term_taxonomy} SET parent = %d WHERE taxonomy = %s AND parent = %d AND term_id <> %d AND term_id IN ( {$children} )", $term_id, $item->type, $data['parent'], $term_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Integers.
		}
		return true;
	}

	/**
	 * Term taxonomy ID of a taxonomy's default term.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return int Zero when there is none.
	 */
	private static function default_tt( string $taxonomy ): int {
		$id   = (int) get_option( 'category' === $taxonomy ? 'default_category' : 'default_term_' . $taxonomy );
		$term = $id ? get_term( $id, $taxonomy ) : null;
		return $term instanceof \WP_Term ? $term->term_taxonomy_id : 0;
	}

	/**
	 * Updates caches and counts, and restores menu items and menu locations.
	 *
	 * @param object $item    Record.
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id   Term taxonomy ID.
	 * @return void
	 */
	private function refresh( object $item, int $term_id, int $tt_id ): void {
		clean_term_cache( array_merge( array( $term_id ), array_map( 'intval', $item->data['children'] ?? array() ) ), $item->type );
		wp_update_term_count_now( array_filter( array( $tt_id, self::default_tt( $item->type ) ) ), $item->type );
		$objects = array_column( $item->data['objects'] ?? array(), 0 );
		foreach ( (array) get_taxonomy( $item->type )->object_type as $type ) {
			clean_object_term_cache( $objects, $type );
		}
		foreach ( self::menu_items( $item->id ) as $post ) {
			if ( $term_id !== (int) $item->object_id && 'taxonomy' === get_post_meta( $post->ID, '_menu_item_type', true ) ) {
				update_post_meta( $post->ID, '_menu_item_object_id', $term_id );
			}
			add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', PHP_INT_MAX, 3 );
			wp_untrash_post( $post->ID );
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', PHP_INT_MAX );
		}
		$free = array_diff( $item->data['locations'] ?? array(), self::taken_locations( $item ) );
		if ( $free ) {
			set_theme_mod( 'nav_menu_locations', array_merge( get_nav_menu_locations(), array_fill_keys( $free, $term_id ) ) );
		}
	}

	/**
	 * Trashed menu items tied to a record.
	 *
	 * @param int $record Record identifier.
	 * @return \WP_Post[]
	 */
	private static function menu_items( int $record ): array {
		return get_posts(
			array(
				'post_type'   => 'nav_menu_item',
				'post_status' => 'trash',
				'numberposts' => -1,
				'meta_key'    => Posts::GROUP, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'  => (string) $record, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	/**
	 * What deleting a term removes and leaves.
	 *
	 * @param object $item Record.
	 * @return array{removes: string[], keeps: string[]}
	 */
	public function preview( object $item ): array {
		$items   = count( self::menu_items( $item->id ) );
		$objects = count( $item->data['objects'] ?? array() );
		$removes = array( __( 'Its name, description, settings and the list of content that was in it', 'liteforge-site-tools' ) );
		if ( $items ) {
			/* translators: %s: number of menu items. */
			$removes[] = sprintf( _n( '%s menu item', '%s menu items', $items, 'liteforge-site-tools' ), number_format_i18n( $items ) );
		}
		return array(
			'removes' => $removes,
			/* translators: %s: number of items. */
			'keeps'   => $objects && 'nav_menu' !== $item->type ? array( sprintf( _n( 'The content that was in it (%s item)', 'The content that was in it (%s items)', $objects, 'liteforge-site-tools' ), number_format_i18n( $objects ) ) ) : array(),
		);
	}

	/**
	 * Permanently deletes a term. WordPress removed its rows already, so only the copy and its menu items are left.
	 *
	 * @param object $item      Record.
	 * @param bool   $uninstall Not used for terms.
	 * @return true|\WP_Error
	 */
	public function purge( object $item, bool $uninstall = false ) {
		if ( ! Store::claim( $item->id, 'ready', 'purging' ) ) {
			return Bin::busy();
		}
		foreach ( self::menu_items( $item->id ) as $post ) {
			wp_delete_post( $post->ID, true );
		}
		Store::delete( $item->id );
		return true;
	}

	/**
	 * Settles a record after an interrupted request.
	 *
	 * @param object $item Record.
	 * @return void
	 */
	public static function recover( object $item ): void {
		global $wpdb;
		$tt_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s AND term_taxonomy_id = %d", $item->object_id, $item->type, $item->data['tt_id'] ?? 0 ) );
		if ( 'moving' !== $item->state || ! $tt_id ) {
			Store::claim( $item->id, $item->state, 'ready' );
			return;
		}
		// The deletion stopped before the term was gone, so give it back what had been taken and drop the copy.
		if ( taxonomy_exists( $item->type ) && self::attach( $item, (int) $item->object_id, $tt_id ) ) {
			( new self() )->refresh( $item, (int) $item->object_id, $tt_id );
			Store::delete( $item->id );
		}
	}
}
