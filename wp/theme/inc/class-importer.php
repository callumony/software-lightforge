<?php
/**
 * Resumable content import with rollback.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

/**
 * Creates media, pages, menus and template parts from the manifest.
 *
 * Each task saves its result before the next one starts, so a failed or closed browser can continue later and a second
 * run finds existing items instead of creating copies.
 */
final class Importer {

	private const OPTION = 'lftheme_setup';
	private const LOCK   = 'lftheme_setup_lock';

	/**
	 * Saved progress.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'status'  => 'new',
				'choices' => array(),
				'queue'   => array(),
				'total'   => 0,
				'media'   => array(),
				'pages'   => array(),
				'menus'   => array(),
				'parts'   => array(),
				'shared'  => array(),
				'options' => array(),
				'notes'   => array(),
				'error'   => '',
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Saves progress.
	 *
	 * @param array<string, mixed> $state Progress.
	 * @return void
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Describes what setup would do, without changing anything.
	 *
	 * @return array<string, mixed>
	 */
	public static function preview(): array {
		$m     = Manifest::get();
		$pages = array();
		foreach ( $m['pages'] ?? array() as $page ) {
			$existing = self::find( 'page', $page['key'], 'page' );
			$clash    = $existing ? 0 : (int) ( get_page_by_path( self::path( $page ) )->ID ?? 0 );
			$pages[]  = array(
				'key'    => $page['key'],
				'title'  => $page['title'],
				'path'   => '/' . ( $page['isHome'] ? '' : self::path( $page ) . '/' ),
				'action' => $existing ? ( self::is_edited( $existing ) ? 'keep' : 'update' ) : ( $clash ? 'rename' : 'create' ),
			);
		}
		$fresh = 0 === (int) ( new \WP_Query(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => array( 'publish', 'private' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'post__not_in'   => array_filter( array( 1, 2, (int) get_option( 'wp_page_for_privacy_policy' ) ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Two known sample posts.
			)
		) )->found_posts;
		return array(
			'pages'    => $pages,
			'media'    => count( $m['media'] ?? array() ),
			'menus'    => array_column( $m['menus'] ?? array(), 'name' ),
			'parts'    => array_column( $m['parts'] ?? array(), 'title' ),
			'site'     => $m['site'] ?? array(),
			'email'    => empty( $m['forms'] ) || ! empty( ( (array) get_option( 'lfst_forms', array() ) )['recipients'] ) ? null : wp_get_current_user()->user_email,
			'current'  => array(
				'title'    => get_option( 'blogname' ),
				'homepage' => 'page' === get_option( 'show_on_front' ) ? get_the_title( (int) get_option( 'page_on_front' ) ) : __( 'Latest posts', 'lf-theme' ),
			),
			'fresh'    => $fresh,
			'requires' => self::requirements(),
		);
	}

	/**
	 * Checks the server and WordPress against what the content needs.
	 *
	 * @return array<int, array{label: string, ok: bool, fix: string}>
	 */
	public static function requirements(): array {
		$theme = wp_get_theme( get_template() );
		$wp    = (string) $theme->get( 'RequiresWP' );
		$php   = (string) $theme->get( 'RequiresPHP' );
		$dir   = wp_upload_dir();
		$out   = array(
			array(
				'label' => sprintf( /* translators: %s: version */ __( 'WordPress %s or newer', 'lf-theme' ), $wp ),
				'ok'    => is_wp_version_compatible( $wp ),
				'fix'   => __( 'Update WordPress in Dashboard, Updates.', 'lf-theme' ),
			),
			array(
				'label' => sprintf( /* translators: %s: version */ __( 'PHP %s or newer', 'lf-theme' ), $php ),
				'ok'    => is_php_version_compatible( $php ),
				'fix'   => __( 'Ask your host to update PHP.', 'lf-theme' ),
			),
			array(
				'label' => __( 'Uploads folder is writable', 'lf-theme' ),
				'ok'    => empty( $dir['error'] ) && wp_is_writable( $dir['basedir'] ),
				'fix'   => __( 'Ask your host to make wp-content/uploads writable.', 'lf-theme' ),
			),
			array(
				'label' => __( 'Packaged content is complete', 'lf-theme' ),
				'ok'    => (bool) Manifest::get(),
				'fix'   => __( 'Upload the theme ZIP again.', 'lf-theme' ),
			),
		);
		return $out;
	}

	/**
	 * Version of the theme.
	 *
	 * @return string
	 */
	private static function version(): string {
		return (string) wp_get_theme( get_template() )->get( 'Version' );
	}

	/**
	 * Starts or restarts setup with the owner's choices.
	 *
	 * @param array<string, mixed> $choices Validated choices.
	 * @return array<string, mixed>|\WP_Error Progress.
	 */
	public static function start( array $choices ) {
		foreach ( self::requirements() as $item ) {
			if ( ! $item['ok'] ) {
				return new \WP_Error( 'lftheme_requirements', $item['label'] . '. ' . $item['fix'], array( 'status' => 409 ) );
			}
		}
		$m     = Manifest::get();
		$state = self::state();
		$queue = array();
		foreach ( $m['plugins'] ?? array() as $plugin ) {
			if ( ! empty( $plugin['required'] ) || in_array( $plugin['slug'], $choices['plugins'], true ) ) {
				$queue[] = 'plugin:' . $plugin['slug'];
			}
		}
		$queue[] = 'check:blocks';
		foreach ( $m['media'] as $item ) {
			$queue[] = 'media:' . $item['key'];
		}
		foreach ( array( 'page', 'menu', 'shared', 'content', 'part' ) as $type ) {
			$list = array( 'page' => $m['pages'], 'content' => $m['pages'], 'menu' => $m['menus'], 'shared' => $m['shared'] ?? array(), 'part' => $m['parts'] )[ $type ];
			foreach ( $list as $item ) {
				$queue[] = $type . ':' . ( $item['key'] ?? $item['slug'] );
			}
		}
		$queue[]          = 'options:site';
		$queue[]          = 'verify:all';
		$state['status']  = 'running';
		$state['choices'] = $choices;
		$state['version'] = self::version();
		$state['queue']   = $queue;
		$state['total']   = count( $queue );
		$state['notes']   = array();
		$state['error']   = '';
		self::save( $state );
		return $state;
	}

	/**
	 * Runs queued tasks for a few seconds and saves after each one.
	 *
	 * @return array<string, mixed>|\WP_Error Progress.
	 */
	public static function step() {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return $state;
		}
		// An update in the middle of setup can bring other items. Finished ones are found again and not created twice.
		if ( ( $state['version'] ?? '' ) !== self::version() ) {
			$state = self::start( $state['choices'] );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
		}
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && time() - $lock < 180 ) {
			return new \WP_Error( 'lftheme_busy', __( 'Setup is already running in another tab. Wait a moment, then continue.', 'lf-theme' ), array( 'status' => 423 ) );
		}
		if ( $lock ) {
			delete_option( self::LOCK );
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return new \WP_Error( 'lftheme_busy', __( 'Setup is already running in another tab. Wait a moment, then continue.', 'lf-theme' ), array( 'status' => 423 ) );
		}
		try {
			$start = microtime( true );
			while ( $state['queue'] && microtime( true ) - $start < 4 ) {
				$task         = $state['queue'][0];
				[ $type, $key ] = explode( ':', $task, 2 );
				$result       = self::run( $type, $key, $state );
				if ( is_wp_error( $result ) ) {
					$state['error'] = $result->get_error_message();
					self::save( $state );
					$result->add_data( array( 'status' => 409, 'task' => $task ) );
					return $result;
				}
				array_shift( $state['queue'] );
				$state['error'] = '';
				self::save( $state );
				// A newly activated plugin only registers its blocks on the next request.
				if ( 'plugin' === $type ) {
					break;
				}
			}
			if ( ! $state['queue'] ) {
				$state['status']   = 'done';
				$state['finished'] = time();
				self::save( $state );
			}
		} finally {
			delete_option( self::LOCK );
		}
		return $state;
	}

	/**
	 * Runs one task.
	 *
	 * @param string               $type  Task type.
	 * @param string               $key   Item key.
	 * @param array<string, mixed> $state Progress, updated in place.
	 * @return true|\WP_Error
	 */
	private static function run( string $type, string $key, array &$state ) {
		$m    = Manifest::get();
		$pick = static function ( array $items ) use ( $key ) {
			foreach ( $items as $item ) {
				if ( ( $item['key'] ?? $item['slug'] ) === $key ) {
					return $item;
				}
			}
			return array();
		};
		switch ( $type ) {
			case 'plugin':
				return Plugins::ensure( $key );
			case 'check':
				return self::check_blocks();
			case 'media':
				return self::media( $pick( $m['media'] ), $state );
			case 'page':
				return self::page( $pick( $m['pages'] ), $state );
			case 'menu':
				return self::menu( $pick( $m['menus'] ), $state );
			case 'shared':
				return self::shared( $pick( $m['shared'] ), $state );
			case 'content':
				return self::content( $pick( $m['pages'] ), $state );
			case 'part':
				return self::part( $pick( $m['parts'] ), $state );
			case 'options':
				return self::options( $state );
			case 'verify':
				return self::verify( $state );
		}
		return new \WP_Error( 'lftheme_task', __( 'Unknown setup task.', 'lf-theme' ) );
	}

	/**
	 * Refuses to import blocks that this site cannot edit.
	 *
	 * @return true|\WP_Error
	 */
	private static function check_blocks() {
		$registry = \WP_Block_Type_Registry::get_instance();
		$missing  = array_values( array_filter( Manifest::get()['blocks'] ?? array(), static fn( $name ) => ! $registry->is_registered( $name ) ) );
		if ( ! $missing ) {
			return true;
		}
		return new \WP_Error( 'lftheme_blocks', sprintf( /* translators: %s: block names */ __( 'These blocks are not available: %s. Activate the plugins listed above, then continue. No pages were changed.', 'lf-theme' ), implode( ', ', $missing ) ) );
	}

	/**
	 * Finds an item created by an earlier run.
	 *
	 * @param string $kind      Item kind.
	 * @param string $key       Item key.
	 * @param string $post_type Post type.
	 * @return int Post ID or 0.
	 */
	private static function find( string $kind, string $key, string $post_type ): int {
		$ids = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'private', 'pending', 'future', 'inherit' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_lftheme_source', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs only during setup.
				'meta_value'     => "{$kind}:{$key}", // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Runs only during setup.
			)
		);
		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * Whether a person changed an item after setup created it.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function is_edited( int $id ): bool {
		$hash = (string) get_post_meta( $id, '_lftheme_hash', true );
		return '' !== $hash && ! hash_equals( $hash, self::hash( $id ) );
	}

	/**
	 * Fingerprint of the parts of a post that a person can edit.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private static function hash( int $id ): string {
		$post = get_post( $id );
		return $post ? md5( $post->post_title . '|' . $post->post_name . '|' . $post->post_content ) : '';
	}

	/**
	 * Remembers which item a post came from and its current fingerprint.
	 *
	 * @param int    $id     Post ID.
	 * @param string $source Source reference.
	 * @return void
	 */
	private static function stamp( int $id, string $source ): void {
		update_post_meta( $id, '_lftheme_source', $source );
		update_post_meta( $id, '_lftheme_hash', self::hash( $id ) );
	}

	/**
	 * Path of a page including its parents.
	 *
	 * @param array<string, mixed> $page Manifest page.
	 * @return string
	 */
	private static function path( array $page ): string {
		$path   = $page['slug'];
		$parent = $page['parent'] ?? null;
		foreach ( range( 1, 8 ) as $unused ) {
			$up = null;
			foreach ( Manifest::get()['pages'] as $item ) {
				if ( $item['key'] === $parent ) {
					$up = $item;
				}
			}
			if ( ! $up ) {
				break;
			}
			$path   = $up['slug'] . '/' . $path;
			$parent = $up['parent'] ?? null;
		}
		return $path;
	}

	/**
	 * Copies one packaged file into the Media Library.
	 *
	 * @param array<string, mixed> $item  Manifest media entry.
	 * @param array<string, mixed> $state Progress.
	 * @return true|\WP_Error
	 */
	private static function media( array $item, array &$state ) {
		$id = self::find( 'media', $item['key'], 'attachment' );
		if ( ! $id || ! file_exists( (string) get_attached_file( $id ) ) ) {
			$content = Manifest::read( $item['file'], $item['sha256'] );
			if ( is_wp_error( $content ) ) {
				return $content;
			}
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			// The packaged SVGs were sanitized at build time and verified by hash above. Normal uploads stay restricted.
			$allow = static fn( $types ) => 'image/svg+xml' === $item['mime'] ? $types + array( 'svg' => 'image/svg+xml' ) : $types;
			add_filter( 'upload_mimes', $allow );
			$file = wp_upload_bits( sanitize_file_name( basename( $item['file'] ) ), null, $content );
			remove_filter( 'upload_mimes', $allow );
			if ( ! empty( $file['error'] ) ) {
				return new \WP_Error( 'lftheme_media', sprintf( /* translators: 1: file name, 2: error */ __( '%1$s could not be saved: %2$s', 'lf-theme' ), basename( $item['file'] ), $file['error'] ) );
			}
			$id = wp_insert_attachment(
				array(
					'post_title'     => $item['title'],
					'post_mime_type' => $item['mime'],
					'post_excerpt'   => $item['caption'] ?? '',
					'post_status'    => 'inherit',
				),
				$file['file'],
				0,
				true
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			update_post_meta( $id, '_wp_attachment_image_alt', $item['alt'] );
			if ( 'image/svg+xml' === $item['mime'] ) {
				wp_update_attachment_metadata( $id, array( 'width' => $item['width'], 'height' => $item['height'], 'file' => _wp_relative_upload_path( $file['file'] ), 'sizes' => array() ) );
			} else {
				wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
			}
			self::stamp( $id, 'media:' . $item['key'] );
		}
		$state['media'][ $item['key'] ] = $id;
		return true;
	}

	/**
	 * Creates the page record so links can point at it before any content exists.
	 *
	 * @param array<string, mixed> $page  Manifest page.
	 * @param array<string, mixed> $state Progress.
	 * @return true|\WP_Error
	 */
	private static function page( array $page, array &$state ) {
		$id = self::find( 'page', $page['key'], 'page' );
		if ( ! $id ) {
			$id = wp_insert_post(
				array(
					'post_type'   => 'page',
					'post_status' => 'draft',
					'post_title'  => $page['title'],
					'post_name'   => $page['slug'],
					'post_parent' => (int) ( $state['pages'][ $page['parent'] ?? '' ] ?? 0 ),
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			// Drafts keep an unverified slug, so reserve a free one now.
			wp_update_post( array( 'ID' => $id, 'post_name' => wp_unique_post_slug( $page['slug'], $id, 'publish', 'page', (int) ( $state['pages'][ $page['parent'] ?? '' ] ?? 0 ) ) ) );
			self::stamp( $id, 'page:' . $page['key'] );
			update_post_meta( $id, '_lftheme_page', $page['key'] );
			update_post_meta( $id, '_lftheme_body_class', $page['bodyClass'] );
			if ( get_post( $id )->post_name !== $page['slug'] ) {
				$state['notes'][] = sprintf( /* translators: 1: page title, 2: address */ __( '%1$s uses the address %2$s because the original address was taken.', 'lf-theme' ), $page['title'], get_post( $id )->post_name );
			}
		}
		$state['pages'][ $page['key'] ] = $id;
		return true;
	}

	/**
	 * Builds the lookup used to resolve placeholders.
	 *
	 * @param array<string, mixed> $state Progress.
	 * @return array<string, mixed>
	 */
	private static function map( array $state ): array {
		$map = array( 'media' => array(), 'pages' => array(), 'ids' => array() );
		foreach ( Manifest::get()['media'] as $item ) {
			$id = (int) ( $state['media'][ $item['key'] ] ?? 0 );
			if ( $id ) {
				$map['media'][ $item['key'] ] = (string) wp_get_attachment_url( $id );
				$map['ids'][ $item['id'] ]    = $id;
			}
		}
		foreach ( Manifest::get()['shared'] ?? array() as $item ) {
			if ( ! empty( $state['shared'][ $item['slug'] ] ) ) {
				$map['ids'][ $item['id'] ] = (int) $state['shared'][ $item['slug'] ];
			}
		}
		foreach ( $state['pages'] as $key => $id ) {
			$map['pages'][ $key ] = self::is_home( $key ) && ! empty( $state['choices']['homepage'] ) ? home_url( '/' ) : home_url( user_trailingslashit( get_page_uri( $id ) ) );
		}
		return $map;
	}

	/**
	 * Whether a manifest page is the homepage.
	 *
	 * @param string $key Page key.
	 * @return bool
	 */
	private static function is_home( string $key ): bool {
		foreach ( Manifest::get()['pages'] as $page ) {
			if ( $page['key'] === $key ) {
				return ! empty( $page['isHome'] );
			}
		}
		return false;
	}

	/**
	 * Creates a navigation menu.
	 *
	 * @param array<string, mixed> $menu  Manifest menu.
	 * @param array<string, mixed> $state Progress.
	 * @return true|\WP_Error
	 */
	private static function menu( array $menu, array &$state ) {
		$id = self::find( 'menu', $menu['slug'], 'wp_navigation' );
		if ( $id && self::is_edited( $id ) ) {
			$state['menus'][ $menu['slug'] ] = $id;
			$state['notes'][]                = sprintf( /* translators: %s: menu name */ __( 'Your changes to %s were kept.', 'lf-theme' ), $menu['name'] );
			return true;
		}
		$content = Manifest::read( $menu['file'], $menu['sha256'] );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$blocks = self::link_pages( Manifest::resolve( parse_blocks( $content ), self::map( $state ) ), $state );
		$data   = array(
			'post_type'    => 'wp_navigation',
			'post_status'  => 'publish',
			'post_title'   => $menu['name'],
			'post_content' => wp_slash( serialize_blocks( $blocks ) ),
		);
		$id     = $id ? wp_update_post( array( 'ID' => $id ) + $data, true ) : wp_insert_post( $data, true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::stamp( $id, 'menu:' . $menu['slug'] );
		$state['menus'][ $menu['slug'] ] = $id;
		return true;
	}

	/**
	 * Saves a section that several pages use as one synced pattern.
	 *
	 * @param array<string, mixed> $section Manifest section.
	 * @param array<string, mixed> $state   Progress.
	 * @return true|\WP_Error
	 */
	private static function shared( array $section, array &$state ) {
		$id = self::find( 'shared', $section['slug'], 'wp_block' );
		if ( $id && self::is_edited( $id ) ) {
			$state['shared'][ $section['slug'] ] = $id;
			$state['notes'][]                    = sprintf( /* translators: %s: section name */ __( 'Your changes to %s were kept.', 'lf-theme' ), $section['title'] );
			return true;
		}
		$content = Manifest::read( $section['file'], $section['sha256'] );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		// Block IDs come from the post ID, so a new section is saved once to get one.
		$data = array(
			'post_type'   => 'wp_block',
			'post_status' => 'publish',
			'post_title'  => $section['title'],
		);
		$id   = $id ? $id : wp_insert_post( $data, true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$blocks = Manifest::own_ids( Manifest::resolve( parse_blocks( $content ), self::map( $state ) ), $id );
		$result = wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( serialize_blocks( $blocks ) ) ) + $data, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::stamp( $id, 'shared:' . $section['slug'] );
		$state['shared'][ $section['slug'] ] = $id;
		return true;
	}

	/**
	 * Connects menu links to page records so WordPress can mark the current page.
	 *
	 * @param array<int, array<string, mixed>> $blocks Navigation blocks.
	 * @param array<string, mixed>             $state  Progress.
	 * @return array<int, array<string, mixed>>
	 */
	private static function link_pages( array $blocks, array $state ): array {
		$by_url = array_flip( self::map( $state )['pages'] );
		foreach ( $blocks as &$block ) {
			$key = $by_url[ $block['attrs']['url'] ?? '' ] ?? null;
			if ( null !== $key ) {
				$block['attrs']['id']   = (int) $state['pages'][ $key ];
				$block['attrs']['type'] = 'page';
				$block['attrs']['kind'] = 'post-type';
			}
			$block['innerBlocks'] = self::link_pages( $block['innerBlocks'], $state );
		}
		return $blocks;
	}

	/**
	 * Fills a page with its blocks unless a person has edited it.
	 *
	 * @param array<string, mixed> $page  Manifest page.
	 * @param array<string, mixed> $state Progress.
	 * @return true|\WP_Error
	 */
	private static function content( array $page, array &$state ) {
		$id = (int) $state['pages'][ $page['key'] ];
		if ( self::is_edited( $id ) ) {
			$state['notes'][] = sprintf( /* translators: %s: page title */ __( 'Your changes to %s were kept.', 'lf-theme' ), get_the_title( $id ) );
			return true;
		}
		$content = Manifest::read( $page['file'], $page['sha256'] );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$blocks = Manifest::own_ids( Manifest::resolve( parse_blocks( $content ), self::map( $state ) ), $id );
		$result = wp_update_post(
			array(
				'ID'            => $id,
				'post_content'  => wp_slash( serialize_blocks( $blocks ) ),
				'post_status'   => empty( $state['choices']['publish'] ) ? 'draft' : 'publish',
				'page_template' => $page['template'] ?? '',
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::stamp( $id, 'page:' . $page['key'] );
		$meta = Manifest::resolve_text( (string) wp_json_encode( $page['meta'], JSON_UNESCAPED_SLASHES ), self::map( $state ) );
		$meta = json_decode( $meta, true );
		if ( ! empty( $page['socialImage'] ) ) {
			$meta['social_image_id'] = (int) ( $state['media'][ $page['socialImage'] ] ?? 0 );
		}
		/**
		 * Lets Liteforge Site Tools store the original search and sharing details.
		 *
		 * @param int   $id   Page ID.
		 * @param array $meta Title, description, robots and social values.
		 */
		do_action( 'lfst_import_seo', $id, $meta );
		return true;
	}

	/**
	 * Saves the header or footer as an editable template part linked to its menu.
	 *
	 * @param array<string, mixed> $part  Manifest part.
	 * @param array<string, mixed> $state Progress.
	 * @return true|\WP_Error
	 */
	private static function part( array $part, array &$state ) {
		$slug     = $part['slug'];
		$current  = get_block_template( get_stylesheet() . '//' . $slug, 'wp_template_part' );
		$id       = $current && $current->wp_id ? (int) $current->wp_id : 0;
		$is_owned = $id && get_post_meta( $id, '_lftheme_source', true ) === 'part:' . $slug;
		if ( $id && ( ! $is_owned || self::is_edited( $id ) ) ) {
			$state['notes'][] = sprintf( /* translators: %s: template part name */ __( 'Your changes to %s were kept.', 'lf-theme' ), $part['title'] );
			return true;
		}
		$content = Manifest::read( $part['file'], $part['sha256'] );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$blocks = self::attach_menus( Manifest::resolve( parse_blocks( $content ), self::map( $state ) ), $state );
		$data   = array(
			'post_type'    => 'wp_template_part',
			'post_status'  => 'publish',
			'post_name'    => $slug,
			'post_title'   => $part['title'],
			'post_content' => wp_slash( serialize_blocks( $blocks ) ),
			'tax_input'    => array(
				'wp_theme'              => get_stylesheet(),
				'wp_template_part_area' => $slug,
			),
		);
		$id     = $id ? wp_update_post( array( 'ID' => $id ) + $data, true ) : wp_insert_post( $data, true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		wp_set_post_terms( $id, get_stylesheet(), 'wp_theme' );
		wp_set_post_terms( $id, $slug, 'wp_template_part_area' );
		self::stamp( $id, 'part:' . $slug );
		$state['parts'][ $slug ] = $id;
		return true;
	}

	/**
	 * Points Navigation blocks at the menus created earlier.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<string, mixed>             $state  Progress.
	 * @return array<int, array<string, mixed>>
	 */
	private static function attach_menus( array $blocks, array $state ): array {
		foreach ( $blocks as &$block ) {
			$menu = $block['attrs']['metadata']['lfMenu'] ?? null;
			if ( 'core/navigation' === $block['blockName'] && isset( $state['menus'][ $menu ] ) ) {
				$block['attrs']['ref'] = (int) $state['menus'][ $menu ];
				$block['innerBlocks']  = array();
				$block['innerContent'] = array();
				$block['innerHTML']    = '';
			} else {
				$block['innerBlocks'] = self::attach_menus( $block['innerBlocks'], $state );
			}
		}
		return $blocks;
	}

	/**
	 * Applies the optional site settings and remembers the previous values.
	 *
	 * @param array<string, mixed> $state Progress.
	 * @return true
	 */
	private static function options( array &$state ) {
		$m   = Manifest::get()['site'];
		$new = array();
		if ( ! empty( $state['choices']['identity'] ) ) {
			if ( '' !== (string) $m['title'] ) {
				$new['blogname'] = $m['title'];
			}
			if ( ! empty( $m['logo'] ) && ! empty( $state['media'][ $m['logo'] ] ) ) {
				$new['site_logo'] = (int) $state['media'][ $m['logo'] ];
			}
			if ( ! empty( $m['icon'] ) && ! empty( $state['media'][ $m['icon'] ] ) ) {
				$new['site_icon'] = (int) $state['media'][ $m['icon'] ];
			}
		}
		if ( ! empty( $state['choices']['homepage'] ) && ! empty( $state['choices']['publish'] ) ) {
			foreach ( Manifest::get()['pages'] as $page ) {
				if ( ! empty( $page['isHome'] ) ) {
					$new['page_on_front'] = (int) $state['pages'][ $page['key'] ];
					$new['show_on_front'] = 'page';
				}
			}
		}
		if ( '' === (string) get_option( 'permalink_structure' ) && ! empty( $state['choices']['permalinks'] ) ) {
			$new['permalink_structure'] = '/%postname%/';
		}
		$email = (string) ( $state['choices']['email'] ?? '' );
		$forms = (array) get_option( 'lfst_forms', array() );
		if ( is_email( $email ) && empty( $forms['recipients'] ) ) {
			$new['lfst_forms'] = array(
				'recipients' => array(
					array(
						'key'   => 'default',
						'label' => __( 'Website messages', 'lf-theme' ),
						'email' => $email,
					),
				),
			) + $forms;
		}
		foreach ( $new as $name => $value ) {
			$old = get_option( $name );
			if ( ! isset( $state['options'][ $name ] ) ) {
				$state['options'][ $name ] = array( 'old' => $old );
			}
			$state['options'][ $name ]['new'] = $value;
			update_option( $name, $value );
		}
		flush_rewrite_rules( false );
		/**
		 * Lets Liteforge Site Tools add redirects from the old addresses.
		 *
		 * @param array $redirects List of arrays with `from` and `to` paths.
		 */
		do_action( 'lfst_import_redirects', Manifest::get()['redirects'] );
		return true;
	}

	/**
	 * Confirms that no placeholder survived and every block can be parsed again.
	 *
	 * @param array<string, mixed> $state Progress.
	 * @return true|\WP_Error
	 */
	private static function verify( array &$state ) {
		foreach ( array_merge( array_values( $state['pages'] ), array_values( $state['parts'] ), array_values( $state['menus'] ), array_values( $state['shared'] ) ) as $id ) {
			$content = get_post( $id )->post_content ?? '';
			if ( str_contains( $content, 'liteforge.invalid' ) || preg_match( '/wp-image-9\d{7}\b|"ref":95\d{6}\b/', $content ) ) {
				return new \WP_Error( 'lftheme_verify', sprintf( /* translators: %s: title */ __( '%s still contains an unresolved link. Run setup again.', 'lf-theme' ), get_the_title( $id ) ) );
			}
			if ( ! self::is_edited( $id ) && serialize_blocks( parse_blocks( $content ) ) !== $content ) {
				$state['notes'][] = sprintf( /* translators: %s: title */ __( 'Open and save %s once to refresh its blocks.', 'lf-theme' ), get_the_title( $id ) );
			}
		}
		return true;
	}

	/**
	 * Removes items setup created, except those a person has edited.
	 *
	 * @return array{removed: int, kept: string[]}
	 */
	public static function rollback(): array {
		// Setup can create its own items again, so they do not need to wait in the trash.
		add_filter( 'lfst_trash_collects', '__return_false' );
		$state   = self::state();
		$removed = 0;
		$kept    = array();
		foreach ( $state['options'] as $name => $change ) {
			// Only undo a setting that still has the value setup gave it.
			if ( get_option( $name ) == ( $change['new'] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- WordPress returns stored integers as strings.
				false === $change['old'] ? delete_option( $name ) : update_option( $name, $change['old'] );
			} else {
				$kept[] = $name;
			}
		}
		foreach ( array( 'parts', 'menus', 'pages', 'shared', 'media' ) as $group ) {
			foreach ( $state[ $group ] as $id ) {
				if ( ! get_post( $id ) ) {
					continue;
				}
				if ( self::is_edited( $id ) || ( in_array( $group, array( 'media', 'shared' ), true ) && self::in_use( (int) $id ) ) ) {
					$kept[] = get_the_title( $id );
					continue;
				}
				'media' === $group ? wp_delete_attachment( $id, true ) : wp_delete_post( $id, true );
				++$removed;
			}
		}
		delete_option( self::OPTION );
		remove_filter( 'lfst_trash_collects', '__return_false' );
		flush_rewrite_rules( false );
		return array(
			'removed' => $removed,
			'kept'    => $kept,
		);
	}

	/**
	 * Whether remaining content still uses an attachment or a shared section.
	 *
	 * @param int $id Attachment or shared section ID.
	 * @return bool
	 */
	private static function in_use( int $id ): bool {
		global $wpdb;
		if ( 'wp_block' === get_post_type( $id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off check before deleting a shared section.
			return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s LIMIT 1", '%' . $wpdb->esc_like( '<!-- wp:block {"ref":' . $id ) . '%' ) );
		}
		$file = wp_basename( (string) get_attached_file( $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off check before deleting a file.
		return '' !== $file && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 1", '%' . $wpdb->esc_like( pathinfo( $file, PATHINFO_FILENAME ) ) . '%', '%' . $wpdb->esc_like( '"id":' . $id . ',' ) . '%' ) );
	}
}
