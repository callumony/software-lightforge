<?php
/**
 * Front-end and editor behaviour.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

add_action( 'after_setup_theme', __NAMESPACE__ . '\\setup_theme' );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_styles' );
add_action( 'enqueue_block_assets', __NAMESPACE__ . '\\enqueue_editor_canvas' );
add_action( 'init', __NAMESPACE__ . '\\register_pattern_categories' );
add_action( 'init', __NAMESPACE__ . '\\show_template_while_editing', 20 );
add_filter( 'body_class', __NAMESPACE__ . '\\source_body_class' );
add_filter( 'render_block_core/button', __NAMESPACE__ . '\\restore_download_attribute', 10, 2 );
add_filter( 'render_block_core/template-part', __NAMESPACE__ . '\\collapse_empty_region', 10, 2 );
add_filter( 'render_block_core/group', __NAMESPACE__ . '\\collapse_empty_group', 20, 2 );
add_action( 'admin_bar_menu', __NAMESPACE__ . '\\admin_bar_links', 90 );

/**
 * Declares theme features and loads translations and editor styles.
 *
 * @return void
 */
function setup_theme(): void {
	load_theme_textdomain( 'lf-theme', get_template_directory() . '/languages' );
	add_theme_support( 'responsive-embeds' );
	add_theme_support( 'editor-styles' );
	add_editor_style( 'assets/css/site.css' );
}

/**
 * Returns a version string that changes with the file, so caches refresh after an update.
 *
 * @param string $path Path relative to the theme directory.
 * @return string Version string.
 */
function asset_version( string $path ): string {
	$file = get_theme_file_path( $path );
	return wp_get_theme( get_template() )->get( 'Version' ) . '-' . ( is_readable( $file ) ? substr( (string) md5_file( $file ), 0, 8 ) : '0' );
}

/**
 * Loads the site stylesheet and, when a page has its own rules, that page's stylesheet.
 *
 * @return void
 */
function enqueue_styles(): void {
	wp_enqueue_style( 'lf-theme-site', get_theme_file_uri( 'assets/css/site.css' ), array(), asset_version( 'assets/css/site.css' ) );
	wp_style_add_data( 'lf-theme-site', 'path', get_theme_file_path( 'assets/css/site.css' ) );
	$scope = is_singular() ? page_scope( (int) get_queried_object_id() ) : '';
	if ( '' !== $scope ) {
		wp_enqueue_style( 'lf-theme-page', get_theme_file_uri( "assets/css/{$scope}" ), array( 'lf-theme-site' ), asset_version( "assets/css/{$scope}" ) );
	}
}

/**
 * Loads page-specific rules inside the editor canvas for the page being edited.
 *
 * @return void
 */
function enqueue_editor_canvas(): void {
	if ( ! is_admin() ) {
		return;
	}
	$post  = get_post();
	$scope = $post ? page_scope( $post->ID ) : '';
	if ( '' !== $scope ) {
		wp_enqueue_style( 'lf-theme-page', get_theme_file_uri( "assets/css/{$scope}" ), array(), asset_version( "assets/css/{$scope}" ) );
	}
}

/**
 * Finds the stylesheet that belongs only to one converted page.
 *
 * @param int $post_id Post ID.
 * @return string File name inside assets/css, or an empty string.
 */
function page_scope( int $post_id ): string {
	$key  = sanitize_key( (string) get_post_meta( $post_id, '_lftheme_page', true ) );
	$file = "page-{$key}.css";
	return '' !== $key && file_exists( get_theme_file_path( "assets/css/{$file}" ) ) ? $file : '';
}

/**
 * Opens pages inside their template, so the editor shows the real header, footer and page width.
 *
 * @return void
 */
function show_template_while_editing(): void {
	add_post_type_support( 'page', 'editor', array( 'default-mode' => 'template-locked' ) );
}

/**
 * Registers the pattern categories used by this theme.
 *
 * @return void
 */
function register_pattern_categories(): void {
	register_block_pattern_category( 'liteforge-sections', array( 'label' => __( 'Page sections', 'lf-theme' ) ) );
	register_block_pattern_category( 'liteforge-cards', array( 'label' => __( 'Cards', 'lf-theme' ) ) );
}

/**
 * Adds the body classes the original page used.
 *
 * @param string[] $classes Existing classes.
 * @return string[] Classes including the page's own.
 */
function source_body_class( array $classes ): array {
	if ( is_singular() ) {
		foreach ( preg_split( '/\s+/', (string) get_post_meta( get_queried_object_id(), '_lftheme_body_class', true ), -1, PREG_SPLIT_NO_EMPTY ) as $name ) {
			$classes[] = sanitize_html_class( $name );
		}
	}
	return array_unique( $classes );
}

/**
 * Restores the download attribute, which the Button block does not store.
 *
 * @param string               $html  Block HTML.
 * @param array<string, mixed> $block Parsed block.
 * @return string Block HTML.
 */
function restore_download_attribute( string $html, array $block ): string {
	$download = $block['attrs']['metadata']['lfDownload'] ?? null;
	if ( null === $download ) {
		return $html;
	}
	$tags = new \WP_HTML_Tag_Processor( $html );
	if ( $tags->next_tag( 'a' ) ) {
		$tags->set_attribute( 'download', is_string( $download ) ? sanitize_file_name( $download ) : true );
	}
	return $tags->get_updated_html();
}

/**
 * Tells whether HTML shows anything to a visitor.
 *
 * @param string $html HTML to test.
 * @return bool True when there is text, media or a control.
 */
function has_visible_content( string $html ): bool {
	return '' !== trim( wp_strip_all_tags( $html ) ) || 1 === preg_match( '/<(img|svg|video|audio|iframe|input|button|select|textarea|hr|canvas)\b/i', $html );
}

/**
 * Removes an empty template part so unused regions leave no gap.
 *
 * @param string               $html  Block HTML.
 * @param array<string, mixed> $block Parsed block.
 * @return string Block HTML or an empty string.
 */
function collapse_empty_region( string $html, array $block ): string {
	$slug = $block['attrs']['slug'] ?? '';
	return in_array( $slug, array( 'header', 'footer' ), true ) || has_visible_content( $html ) ? $html : '';
}

/**
 * Removes a layout group that only held empty regions.
 *
 * @param string               $html  Block HTML.
 * @param array<string, mixed> $block Parsed block.
 * @return string Block HTML or an empty string.
 */
function collapse_empty_group( string $html, array $block ): string {
	$classes = explode( ' ', $block['attrs']['className'] ?? '' );
	return in_array( 'lf-collapse', $classes, true ) && ! has_visible_content( $html ) ? '' : $html;
}

/**
 * Adds direct links to the header, footer and styles to the admin bar.
 *
 * @param \WP_Admin_Bar $bar Admin bar.
 * @return void
 */
function admin_bar_links( \WP_Admin_Bar $bar ): void {
	if ( is_admin() || ! current_user_can( 'edit_theme_options' ) ) {
		return;
	}
	$bar->add_node(
		array(
			'id'    => 'lftheme-parts',
			'title' => __( 'Edit theme parts', 'lf-theme' ),
			'href'  => admin_url( 'themes.php?page=lf-theme-setup' ),
		)
	);
	foreach ( part_links() as $slug => $link ) {
		$bar->add_node(
			array(
				'parent' => 'lftheme-parts',
				'id'     => "lftheme-part-{$slug}",
				'title'  => esc_html( $link['label'] ),
				'href'   => $link['url'],
			)
		);
	}
}

/**
 * Lists the places an owner is most likely to edit, with Site Editor links.
 *
 * @return array<string, array{label: string, help: string, url: string}> Links keyed by slug.
 */
function part_links(): array {
	$links = array();
	foreach ( get_block_templates( array( 'theme' => get_stylesheet() ), 'wp_template_part' ) as $part ) {
		$links[ $part->slug ] = array(
			'label' => $part->title,
			'help'  => $part->description,
			'url'   => add_query_arg(
				array(
					'p'      => '/wp_template_part/' . $part->id,
					'canvas' => 'edit',
				),
				admin_url( 'site-editor.php' )
			),
		);
	}
	return $links;
}
