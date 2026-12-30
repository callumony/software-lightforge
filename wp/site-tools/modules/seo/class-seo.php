<?php
/**
 * SEO module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Seo;

use Liteforge\SiteTools\Admin;
use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Titles, descriptions, canonical addresses, indexing rules, sitemap rules and breadcrumbs.
 */
final class Seo implements Module {

	private const OUTPUTS = array( 'title', 'description', 'canonical', 'robots', 'sitemap' );

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'seo';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'SEO', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Titles, descriptions, canonical addresses, indexing rules and breadcrumbs.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$template = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'title'       => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'noindex'     => array( 'type' => 'boolean' ),
			),
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'separator'          => array(
					'type'        => 'string',
					'title'       => __( 'Separator', 'liteforge-site-tools' ),
					/* translators: %sep% is a fixed word that stays as it is. */
					'description' => __( 'Replaces %sep% in templates.', 'liteforge-site-tools' ),
					'default'     => '-',
					'maxLength'   => 5,
				),
				'templates'          => array(
					'type'                 => 'object',
					'title'                => __( 'Templates', 'liteforge-site-tools' ),
					'default'              => array(),
					'hidden'               => true,
					'additionalProperties' => false,
					'patternProperties'    => array(
						'^(post_type|archive|taxonomy):[a-z0-9_-]{1,32}$' => $template,
						'^(home|author|date|search|404)$'                 => $template,
					),
				),
				'output_title'       => Providers::schema( __( 'Page title', 'liteforge-site-tools' ) ),
				'output_description' => Providers::schema( __( 'Meta description', 'liteforge-site-tools' ) ),
				'output_canonical'   => Providers::schema( __( 'Canonical address', 'liteforge-site-tools' ) ),
				'output_robots'      => Providers::schema( __( 'Robots tag', 'liteforge-site-tools' ) ),
				'output_sitemap'     => Providers::schema( __( 'Sitemap', 'liteforge-site-tools' ) ),
			),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_content' ) );
		add_action( 'init', array( $this, 'support_meta' ), 99 );
		add_filter( 'is_protected_meta', array( $this, 'protect_meta' ), 10, 2 );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize_settings' ), 10, 2 );
		add_action( 'lfst_settings_saved', array( $this, 'refresh_settings' ) );
		add_action( 'lfst_import_seo', array( $this, 'import' ), 10, 2 );

		add_action( 'wp', array( $this, 'setup_head' ) );
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), PHP_INT_MAX );
		add_filter( 'get_canonical_url', array( $this, 'canonical_url' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_robots', array( $this, 'robots' ), PHP_INT_MAX );
		add_filter( 'wp_headers', array( $this, 'headers' ) );

		add_filter( 'wp_sitemaps_enabled', array( $this, 'sitemaps_enabled' ), PHP_INT_MAX );
		add_filter( 'wp_sitemaps_add_provider', array( $this, 'sitemap_provider' ), 10, 2 );
		add_filter( 'wp_sitemaps_post_types', array( $this, 'sitemap_post_types' ) );
		add_filter( 'wp_sitemaps_taxonomies', array( $this, 'sitemap_taxonomies' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'sitemap_query' ), 10, 2 );

		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
	}

	/**
	 * Per-content fields and their types.
	 *
	 * @return array<string, array{type: string, default: mixed, description: string}>
	 */
	private static function fields(): array {
		$text = static fn( string $description ) => array(
			'type'        => 'string',
			'default'     => '',
			'description' => $description,
		);
		$flag = static fn( string $description ) => array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => $description,
		);
		return array(
			'title'              => $text( __( 'Search result title. Replaces the template.', 'liteforge-site-tools' ) ),
			'description'        => $text( __( 'Search result description. Replaces the template.', 'liteforge-site-tools' ) ),
			'canonical'          => $text( __( 'Canonical address, when it differs from the permalink.', 'liteforge-site-tools' ) ),
			'noindex'            => $flag( __( 'Ask search engines not to index this content.', 'liteforge-site-tools' ) ),
			'nofollow'           => $flag( __( 'Ask search engines not to follow links in this content.', 'liteforge-site-tools' ) ),
			'social_title'       => $text( __( 'Title used when the content is shared.', 'liteforge-site-tools' ) ),
			'social_description' => $text( __( 'Description used when the content is shared.', 'liteforge-site-tools' ) ),
			'social_image_id'    => array(
				'type'        => 'integer',
				'default'     => 0,
				'description' => __( 'Media Library image used when the content is shared.', 'liteforge-site-tools' ),
			),
		);
	}

	/**
	 * Registers post meta and the breadcrumbs block.
	 *
	 * @return void
	 */
	public function register_content(): void {
		foreach ( self::fields() as $name => $field ) {
			register_meta(
				'post',
				"lfst_seo_{$name}",
				$field + array(
					'single'            => true,
					'show_in_rest'      => true,
					'revisions_enabled' => true,
					'sanitize_callback' => static fn( $value ) => self::sanitize_field( $name, $value ),
					'auth_callback'     => static fn( $allowed, $key, $post_id, $user_id ) => user_can( $user_id, 'edit_post', $post_id ),
				)
			);
		}
		register_block_type( LFST_DIR . 'build/seo-breadcrumbs' );
	}

	/**
	 * Lets the editor save meta for every public post type. WordPress requires custom field support for that.
	 *
	 * @return void
	 */
	public function support_meta(): void {
		foreach ( self::post_types() as $type ) {
			add_post_type_support( $type, 'custom-fields' );
		}
	}

	/**
	 * Keeps SEO fields out of the Custom Fields box, where they could be overwritten with old values.
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $key       Meta key.
	 * @return bool
	 */
	public function protect_meta( $is_protected, $key ): bool {
		return $is_protected || str_starts_with( (string) $key, 'lfst_seo_' );
	}

	/**
	 * Public post types that can have a page of their own.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = array_filter( get_post_types(), 'is_post_type_viewable' );
		return array_values( get_option( 'wp_attachment_pages_enabled' ) ? $types : array_diff( $types, array( 'attachment' ) ) );
	}

	/**
	 * Cleans one per-content field.
	 *
	 * @param string $name  Field name without prefix.
	 * @param mixed  $value Submitted value.
	 * @return string|bool|int
	 */
	private static function sanitize_field( string $name, $value ) {
		switch ( $name ) {
			case 'noindex':
			case 'nofollow':
				return is_scalar( $value ) && rest_sanitize_boolean( $value );
			case 'social_image_id':
				return wp_attachment_is_image( absint( $value ) ) ? absint( $value ) : 0;
			case 'canonical':
				$url = is_scalar( $value ) ? trim( (string) $value ) : '';
				$url = str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ? home_url( $url ) : $url;
				$url = esc_url_raw( $url, array( 'http', 'https' ) );
				return wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
		}
		return is_scalar( $value ) ? Document::sanitize_text( (string) $value ) : '';
	}

	/**
	 * Cleans templates and rejects unknown variables.
	 *
	 * @param array|\WP_Error $settings Settings after schema validation.
	 * @param Module          $module   Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize_settings( $settings, Module $module ) {
		if ( $module->id() !== $this->id() || is_wp_error( $settings ) ) {
			return $settings;
		}
		$settings['separator'] = Document::sanitize_text( $settings['separator'] );
		$known                 = array_merge( array( 'sep' ), array_keys( Document::variables( Document::context() ) ) );
		$templates             = array();
		foreach ( $settings['templates'] as $key => $template ) {
			foreach ( array( 'title', 'description' ) as $field ) {
				$template[ $field ] = Document::sanitize_text( $template[ $field ] ?? '' );
				preg_match_all( '/%([a-z_]+)%/i', $template[ $field ], $used );
				$unknown = array_diff( $used[1], $known );
				if ( $unknown ) {
					return new \WP_Error(
						'lfst_unknown_variable',
						sprintf(
							/* translators: 1: unknown variable, 2: list of valid variables. */
							__( '%1$s is not a template variable. Use one of these: %2$s.', 'liteforge-site-tools' ),
							'%' . reset( $unknown ) . '%',
							'%' . implode( '%, %', $known ) . '%'
						),
						array( 'status' => 400 )
					);
				}
			}
			$template['noindex'] = ! empty( $template['noindex'] );
			if ( array_filter( $template ) ) {
				$templates[ $key ] = $template;
			}
		}
		$settings['templates'] = $templates;
		return $settings;
	}

	/**
	 * Clears cached settings after a save.
	 *
	 * @param string $id Saved module.
	 * @return void
	 */
	public function refresh_settings( string $id ): void {
		if ( $id === $this->id() ) {
			Document::settings( true );
		}
	}

	/**
	 * Imports metadata found while converting a site. Keys that are missing are left unchanged; empty values are cleared.
	 *
	 * Runs on the lfst_import_seo action. The caller is responsible for permission checks.
	 *
	 * @param int   $post_id Content to update.
	 * @param array $meta    Any of title, description, canonical, robots (string or list), social_title,
	 *                       social_description, social_image_id.
	 * @return void
	 */
	public function import( $post_id, $meta ): void {
		$post_id = (int) $post_id;
		if ( ! is_array( $meta ) || ! get_post( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$values = array_intersect_key( $meta, array_flip( array( 'title', 'description', 'canonical', 'social_title', 'social_description', 'social_image_id' ) ) );
		if ( isset( $meta['robots'] ) ) {
			$robots             = is_array( $meta['robots'] ) ? implode( ',', array_filter( $meta['robots'], 'is_scalar' ) ) : (string) $meta['robots'];
			$robots             = preg_split( '/[\s,]+/', strtolower( $robots ) );
			$values['noindex']  = (bool) array_intersect( array( 'noindex', 'none' ), $robots );
			$values['nofollow'] = (bool) array_intersect( array( 'nofollow', 'none' ), $robots );
		}
		foreach ( $values as $name => $value ) {
			$value = self::sanitize_field( $name, $value );
			if ( 'canonical' === $name && untrailingslashit( $value ) === untrailingslashit( (string) get_permalink( $post_id ) ) ) {
				$value = '';
			}
			if ( $value ) {
				update_post_meta( $post_id, "lfst_seo_{$name}", wp_slash( $value ) );
			} else {
				delete_post_meta( $post_id, "lfst_seo_{$name}" );
			}
		}
	}

	/**
	 * Whether this module prints an output.
	 *
	 * @param string $output Output identifier.
	 * @return bool
	 */
	private static function owns( string $output ): bool {
		return Providers::owns( $output, Document::settings()[ "output_{$output}" ] );
	}

	/**
	 * Whether the owner chose this module while another plugin prints the same output.
	 *
	 * @param string $output Output identifier.
	 * @return bool
	 */
	private static function replaces( string $output ): bool {
		return 'site-tools' === Document::settings()[ "output_{$output}" ] && '' !== Providers::active( $output );
	}

	/**
	 * Registers the head outputs for this request.
	 *
	 * @return void
	 */
	public function setup_head(): void {
		if ( is_admin() ) {
			return;
		}
		if ( self::replaces( 'title' ) ) {
			Head::add( 'title', static fn() => '<title>' . wp_get_document_title() . "</title>\n", true );
		}
		if ( self::owns( 'description' ) ) {
			Head::add(
				'description',
				static function (): string {
					$text = Document::description();
					return '' === $text ? '' : '<meta name="description" content="' . esc_attr( $text ) . "\" />\n";
				},
				self::replaces( 'description' )
			);
		}
		if ( self::owns( 'canonical' ) ) {
			// A canonical address on a page that must not be indexed sends search engines conflicting signals.
			$hidden = Document::noindex();
			if ( $hidden ) {
				remove_action( 'wp_head', 'rel_canonical' );
			}
			Head::add(
				'canonical',
				static function () use ( $hidden ): string {
					$url = $hidden ? '' : Document::canonical();
					return '' === $url ? '' : '<link rel="canonical" href="' . esc_url( $url ) . "\" />\n";
				},
				self::replaces( 'canonical' )
			);
		}
		if ( self::replaces( 'robots' ) ) {
			Head::add(
				'robots',
				static function (): string {
					ob_start();
					wp_robots();
					return (string) ob_get_clean();
				},
				true
			);
		}
	}

	/**
	 * Supplies the document title.
	 *
	 * @param string $title Title set by other code.
	 * @return string Escaped title.
	 */
	public function document_title( $title ): string {
		if ( is_feed() || ! self::owns( 'title' ) || ( '' !== (string) $title && ! self::replaces( 'title' ) ) ) {
			return (string) $title;
		}
		return esc_html( Document::title() );
	}

	/**
	 * Applies the canonical override of a post.
	 *
	 * @param string   $url  Canonical address.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public function canonical_url( $url, $post ): string {
		$override = self::owns( 'canonical' ) ? Document::override( $post, 'canonical' ) : '';
		return '' !== $override ? $override : (string) $url;
	}

	/**
	 * Why the whole site is hidden from search engines, if it is.
	 *
	 * @return string environment, private or an empty string.
	 */
	private static function site_hidden(): string {
		if ( ! get_option( 'blog_public' ) ) {
			return 'private';
		}
		return self::protected_environment() ? 'environment' : '';
	}

	/**
	 * Whether this is a staging, development or local copy. Nothing is saved, so the rule cannot reach the live site.
	 *
	 * @return bool
	 */
	private static function protected_environment(): bool {
		/**
		 * Filters whether search engines are kept out of this copy of the site.
		 *
		 * @param bool $is_protected True when the environment type is not production.
		 */
		return (bool) apply_filters( 'lfst_seo_protect_environment', 'production' !== wp_get_environment_type() );
	}

	/**
	 * Applies indexing rules to the robots tag.
	 *
	 * @param array<string, bool|string> $robots Directives.
	 * @return array<string, bool|string>
	 */
	public function robots( array $robots ): array {
		$context  = Document::context();
		$owned    = self::owns( 'robots' );
		$noindex  = $owned && Document::noindex( $context );
		$nofollow = $owned && '' !== Document::override( $context['object'], 'nofollow' );
		if ( $noindex || is_preview() || self::protected_environment() ) {
			$robots['noindex'] = true;
			unset( $robots['index'], $robots['max-image-preview'] );
		}
		if ( $nofollow ) {
			$robots['nofollow'] = true;
			unset( $robots['follow'] );
		}
		return $robots;
	}

	/**
	 * Adds a noindex header on staging copies, which also covers feeds and pages where another plugin prints the tag.
	 *
	 * @param array<string, string> $headers Response headers.
	 * @return array<string, string>
	 */
	public function headers( $headers ): array {
		if ( self::protected_environment() ) {
			$headers['X-Robots-Tag'] = 'noindex';
		}
		return $headers;
	}

	/**
	 * Turns the WordPress sitemap off on staging copies, and back on when the owner chose this module for it.
	 *
	 * @param bool $enabled Whether sitemaps are enabled.
	 * @return bool
	 */
	public function sitemaps_enabled( $enabled ): bool {
		if ( self::protected_environment() ) {
			return false;
		}
		return self::replaces( 'sitemap' ) ? (bool) get_option( 'blog_public' ) : (bool) $enabled;
	}

	/**
	 * Whether indexing rules apply to the sitemap.
	 *
	 * @return bool
	 */
	private static function filters_sitemap(): bool {
		return self::owns( 'sitemap' ) && self::owns( 'robots' );
	}

	/**
	 * Removes author pages from the sitemap when they are not indexed.
	 *
	 * @param \WP_Sitemaps_Provider|false $provider Provider.
	 * @param string                      $name     Provider name.
	 * @return \WP_Sitemaps_Provider|false
	 */
	public function sitemap_provider( $provider, $name ) {
		return 'users' === $name && self::filters_sitemap() && Document::type_noindex( 'author' ) ? false : $provider;
	}

	/**
	 * Removes post types that are not indexed from the sitemap.
	 *
	 * @param array<string, \WP_Post_Type> $types Post types.
	 * @return array<string, \WP_Post_Type>
	 */
	public function sitemap_post_types( $types ): array {
		return self::filters_sitemap() ? array_filter( $types, static fn( $name ) => ! Document::type_noindex( "post_type:{$name}" ), ARRAY_FILTER_USE_KEY ) : $types;
	}

	/**
	 * Removes taxonomies that are not indexed from the sitemap.
	 *
	 * @param array<string, \WP_Taxonomy> $taxonomies Taxonomies.
	 * @return array<string, \WP_Taxonomy>
	 */
	public function sitemap_taxonomies( $taxonomies ): array {
		return self::filters_sitemap() ? array_filter( $taxonomies, static fn( $name ) => ! Document::type_noindex( "taxonomy:{$name}" ), ARRAY_FILTER_USE_KEY ) : $taxonomies;
	}

	/**
	 * Removes content that is not indexed, or whose canonical address is elsewhere, from the sitemap.
	 *
	 * @param array<string, mixed> $args      Query arguments.
	 * @param string               $post_type Post type name.
	 * @return array<string, mixed>
	 */
	public function sitemap_query( $args, $post_type ): array {
		if ( ! self::filters_sitemap() ) {
			return $args;
		}
		$indexed = array(
			'relation' => 'OR',
			array(
				'key'     => 'lfst_seo_noindex',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => 'lfst_seo_noindex',
				'value'   => '1',
				'compare' => '!=',
			),
		);
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs only for sitemap requests.
		$args['meta_query'] = empty( $args['meta_query'] ) ? $indexed : array( 'relation' => 'AND', $args['meta_query'], $indexed );

		$elsewhere = self::owns( 'canonical' ) ? self::canonical_elsewhere( $post_type ) : array();
		if ( $elsewhere ) {
			$args['post__not_in'] = array_merge( $args['post__not_in'] ?? array(), $elsewhere ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		return $args;
	}

	/**
	 * Published content whose canonical override points to another address.
	 *
	 * @param string $post_type Post type name.
	 * @return int[]
	 */
	private static function canonical_elsewhere( string $post_type ): array {
		static $cache = array();
		if ( ! isset( $cache[ $post_type ] ) ) {
			$ids = get_posts(
				array(
					'post_type'    => $post_type,
					'fields'       => 'ids',
					'nopaging'     => true,
					'meta_key'     => 'lfst_seo_canonical', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'   => '', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_compare' => '!=',
				)
			);
			$cache[ $post_type ] = array_values(
				array_filter( $ids, static fn( int $id ) => untrailingslashit( (string) get_post_meta( $id, 'lfst_seo_canonical', true ) ) !== untrailingslashit( (string) get_permalink( $id ) ) )
			);
		}
		return $cache[ $post_type ];
	}

	/**
	 * Loads the editor panel where public content is edited.
	 *
	 * @return void
	 */
	public function editor_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->base, array( 'post', 'site-editor' ), true ) ) {
			return;
		}
		Admin::enqueue( 'seo-editor' );
		$templates = array();
		foreach ( self::post_types() as $type ) {
			$templates[ $type ] = self::editor_template( "post_type:{$type}" );
		}
		$social = Plugin::is_enabled( 'social' ) ? Plugin::module( 'social' ) : null;
		self::inline_data(
			'lfst-seo-editor',
			array(
				'templates' => $templates,
				'home'      => self::editor_template( 'home' ),
				'frontPage' => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0,
				'separator' => Document::settings()['separator'],
				'siteName'  => Document::plain( get_bloginfo( 'name' ) ),
				'tagline'   => Document::plain( get_bloginfo( 'description' ) ),
				'host'      => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'hidden'    => self::site_hidden(),
				'outputs'   => self::report(),
				'social'    => $social && method_exists( $social, 'editor_data' ) ? $social->editor_data() : null,
			)
		);
	}

	/**
	 * Title and description templates for the editor preview.
	 *
	 * @param string $key Template key.
	 * @return array{title: string, description: string, noindex: bool}
	 */
	private static function editor_template( string $key ): array {
		return array(
			'title'       => Document::template( $key, 'title' ),
			'description' => Document::template( $key, 'description' ),
			'noindex'     => Document::type_noindex( $key ),
		);
	}

	/**
	 * Supplies data to the settings panel.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		self::inline_data(
			'lfst-seo-admin',
			array(
				'types'       => self::template_types(),
				'outputs'     => self::report(),
				'hidden'      => self::site_hidden(),
				'environment' => wp_get_environment_type(),
				'readingUrl'  => admin_url( 'options-reading.php' ),
				'sitemapUrl'  => (string) get_sitemap_url( 'index' ),
			)
		);
	}

	/**
	 * Current owner of each output.
	 *
	 * @return array<string, array{provider: string, owned: bool}>
	 */
	private static function report(): array {
		$modes = array();
		foreach ( self::OUTPUTS as $output ) {
			$modes[ $output ] = Document::settings()[ "output_{$output}" ];
		}
		return Providers::report( $modes );
	}

	/**
	 * Attaches data to a script.
	 *
	 * @param string               $handle Script handle.
	 * @param array<string, mixed> $data   Data, available as window.lfstSeo.
	 * @return void
	 */
	private static function inline_data( string $handle, array $data ): void {
		wp_add_inline_script( $handle, 'window.lfstSeo = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Page types that have templates, with labels and defaults.
	 *
	 * @return array<int, array{key: string, label: string, title: string, description: string, noindex: bool}>
	 */
	private static function template_types(): array {
		$labels   = array( 'home' => __( 'Home page', 'liteforge-site-tools' ) );
		$archives = array();
		foreach ( self::post_types() as $name ) {
			$type                          = get_post_type_object( $name );
			$labels[ "post_type:{$name}" ] = $type->labels->name;
			if ( $type->has_archive ) {
				/* translators: %s: post type name. */
				$archives[ "archive:{$name}" ] = sprintf( __( '%s archive', 'liteforge-site-tools' ), $type->labels->name );
			}
		}
		$labels += $archives;
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $taxonomy ) {
			if ( is_taxonomy_viewable( $taxonomy ) && ( 'post_format' !== $name || current_theme_supports( 'post-formats' ) ) ) {
				$labels[ "taxonomy:{$name}" ] = $taxonomy->labels->name;
			}
		}
		$labels += array(
			'author' => __( 'Author pages', 'liteforge-site-tools' ),
			'date'   => __( 'Date archives', 'liteforge-site-tools' ),
			'search' => __( 'Search results', 'liteforge-site-tools' ),
			'404'    => __( 'Page not found', 'liteforge-site-tools' ),
		);
		$types   = array();
		foreach ( $labels as $key => $label ) {
			// PHP turns the 404 key into an integer.
			$key     = (string) $key;
			$types[] = array(
				'key'     => $key,
				'label'   => $label,
				'noindex' => ! in_array( $key, array( 'home', 'search', '404' ), true ),
			) + Document::default_template( $key );
		}
		return $types;
	}
}
