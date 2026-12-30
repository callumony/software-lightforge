<?php
/**
 * Guided setup and theme hub.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

/**
 * Appearance, Theme setup: preview, run, resume and undo the import, then edit parts of the site.
 */
final class Setup_Screen {

	public const SLUG = 'lf-theme-setup';

	/**
	 * Adds admin hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'after_switch_theme', array( self::class, 'on_activation' ) );
		add_action( 'admin_init', array( self::class, 'maybe_redirect' ) );
	}

	/**
	 * Adds the screen under Appearance.
	 *
	 * @return void
	 */
	public static function menu(): void {
		add_theme_page( __( 'Theme setup', 'lf-theme' ), __( 'Theme setup', 'lf-theme' ), 'edit_theme_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Remembers that the theme was just activated from the dashboard.
	 *
	 * @return void
	 */
	public static function on_activation(): void {
		if ( 'new' === Importer::state()['status'] && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			set_transient( 'lftheme_activated_' . get_current_user_id(), 1, MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Opens the setup screen once, for the person who activated the theme.
	 *
	 * @return void
	 */
	public static function maybe_redirect(): void {
		$key = 'lftheme_activated_' . get_current_user_id();
		if ( ! get_transient( $key ) || wp_doing_ajax() || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		delete_transient( $key );
		wp_safe_redirect( admin_url( 'themes.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Links to unfinished setup from the dashboard and the Themes screen.
	 *
	 * @return void
	 */
	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'themes' ), true ) || ! current_user_can( 'edit_theme_options' ) || 'done' === Importer::state()['status'] || ! Manifest::get() ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'This theme includes ready-made pages. Nothing has been added to your site yet.', 'lf-theme' ),
			esc_url( admin_url( 'themes.php?page=' . self::SLUG ) ),
			esc_html__( 'Open theme setup', 'lf-theme' )
		);
	}

	/**
	 * Loads the screen's script and style.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( string $hook ): void {
		if ( 'appearance_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'lf-theme-setup', get_theme_file_uri( 'assets/css/setup.css' ), array(), asset_version( 'assets/css/setup.css' ) );
		wp_enqueue_script( 'lf-theme-setup', get_theme_file_uri( 'assets/js/setup.js' ), array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), asset_version( 'assets/js/setup.js' ), true );
		wp_set_script_translations( 'lf-theme-setup', 'lf-theme', get_template_directory() . '/languages' );
		wp_add_inline_script( 'lf-theme-setup', 'window.lfThemeSetup = ' . wp_json_encode( array( 'namespace' => 'lf-theme/v1' ) ) . ';', 'before' );
	}

	/**
	 * Registers the REST routes used by the screen.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$route = static function ( string $path, string $method, callable $callback, array $args = array() ) {
			register_rest_route(
				'lf-theme/v1',
				$path,
				array(
					'methods'             => $method,
					'callback'            => $callback,
					'args'                => $args,
					'permission_callback' => static fn() => current_user_can( 'edit_theme_options' ) && current_user_can( 'publish_pages' ) && current_user_can( 'upload_files' ) && current_user_can( 'manage_options' ),
				)
			);
		};
		$flag  = array(
			'type'    => 'boolean',
			'default' => false,
		);
		$route( '/setup', 'GET', static fn() => rest_ensure_response( self::describe() ) );
		$route(
			'/setup/start',
			'POST',
			static function ( \WP_REST_Request $request ) {
				$result = Importer::start(
					array(
						'publish'    => (bool) $request['publish'],
						'homepage'   => (bool) $request['homepage'],
						'identity'   => (bool) $request['identity'],
						'permalinks' => (bool) $request['permalinks'],
						'plugins'    => (array) $request['plugins'],
						'email'      => sanitize_email( (string) $request['email'] ),
					)
				);
				return is_wp_error( $result ) ? $result : rest_ensure_response( self::progress( $result ) );
			},
			array(
				'publish'    => $flag,
				'homepage'   => $flag,
				'identity'   => $flag,
				'permalinks' => $flag,
				'email'      => array(
					'type'              => 'string',
					'default'           => '',
					'maxLength'         => 254,
					'validate_callback' => static fn( $value ) => '' === $value || ( is_string( $value ) && is_email( $value ) ) ? true : new \WP_Error( 'lftheme_email', __( 'Enter one email address, such as name@example.com.', 'lf-theme' ), array( 'status' => 400 ) ),
				),
				'plugins'    => array(
					'type'    => 'array',
					'default' => array(),
					'items'   => array(
						'type' => 'string',
						'enum' => array_column( Manifest::get()['plugins'] ?? array(), 'slug' ),
					),
				),
			)
		);
		$route(
			'/setup/step',
			'POST',
			static function () {
				$result = Importer::step();
				return is_wp_error( $result ) ? $result : rest_ensure_response( self::progress( $result ) );
			}
		);
		$route( '/setup/undo', 'POST', static fn() => rest_ensure_response( Importer::rollback() ) );
	}

	/**
	 * Everything the screen shows.
	 *
	 * @return array<string, mixed>
	 */
	private static function describe(): array {
		return array(
			'preview'  => Importer::preview(),
			'plugins'  => Plugins::status(),
			'progress' => self::progress( Importer::state() ),
			'links'    => self::links(),
		);
	}

	/**
	 * Progress without internal IDs.
	 *
	 * @param array<string, mixed> $state Saved progress.
	 * @return array<string, mixed>
	 */
	private static function progress( array $state ): array {
		return array(
			'status' => $state['status'],
			'done'   => $state['total'] - count( $state['queue'] ),
			'total'  => $state['total'],
			'next'   => explode( ':', $state['queue'][0] ?? '' )[0],
			'notes'  => $state['notes'],
			'error'  => $state['error'],
			'home'   => home_url( '/' ),
		);
	}

	/**
	 * Edit links for the hub.
	 *
	 * @return array<string, array<int, array{label: string, help: string, url: string}>>
	 */
	private static function links(): array {
		$pages = array();
		foreach ( Importer::state()['pages'] as $id ) {
			if ( get_post( $id ) && current_user_can( 'edit_post', $id ) ) {
				$pages[] = array(
					'label' => get_the_title( $id ),
					'help'  => (string) wp_make_link_relative( (string) get_permalink( $id ) ),
					'url'   => (string) get_edit_post_link( $id, 'raw' ),
				);
			}
		}
		$styles = admin_url( 'site-editor.php?p=/styles' );
		$look   = array(
			array(
				'label' => __( 'Colours', 'lf-theme' ),
				'help'  => __( 'Change a palette colour once and it updates everywhere.', 'lf-theme' ),
				'url'   => $styles . '&section=/colors',
			),
			array(
				'label' => __( 'Fonts', 'lf-theme' ),
				'help'  => __( 'Fonts and sizes for text, headings, links and buttons.', 'lf-theme' ),
				'url'   => $styles . '&section=/typography',
			),
			array(
				'label' => __( 'Menus', 'lf-theme' ),
				'help'  => __( 'Add, remove and reorder menu links.', 'lf-theme' ),
				'url'   => admin_url( 'site-editor.php?p=/navigation' ),
			),
			array(
				'label' => __( 'Patterns', 'lf-theme' ),
				'help'  => __( 'Reusable sections and cards from your design.', 'lf-theme' ),
				'url'   => admin_url( 'site-editor.php?p=/pattern' ),
			),
			array(
				'label' => __( 'Site title and icon', 'lf-theme' ),
				'help'  => __( 'The browser tab icon and the site name.', 'lf-theme' ),
				'url'   => admin_url( 'options-general.php' ),
			),
		);
		return array(
			'pages' => $pages,
			'look'  => $look,
			'parts' => array_values( part_links() ),
		);
	}

	/**
	 * Prints the screen container.
	 *
	 * @return void
	 */
	public static function render(): void {
		echo '<div class="wrap lf-setup"><h1>' . esc_html( wp_get_theme()->display( 'Name' ) ) . '</h1><div id="lf-setup" aria-busy="true"><p>' . esc_html__( 'Loading setup.', 'lf-theme' ) . '</p></div><noscript><p>' . esc_html__( 'Theme setup needs JavaScript.', 'lf-theme' ) . '</p></noscript></div>';
	}
}
