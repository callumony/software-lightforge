<?php
/**
 * Saved forms.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Forms that are built once and shown anywhere with a shortcode or the Saved form block.
 */
final class Library {

	public const POST_TYPE = 'lfst_form';

	private const CAPABILITY = 'manage_options';

	/**
	 * Blocks offered while editing a saved form.
	 */
	private const ALLOWED_BLOCKS = array(
		'liteforge/form',
		'liteforge/form-field',
		'liteforge/form-submit',
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/list-item',
		'core/group',
		'core/columns',
		'core/column',
		'core/separator',
		'core/spacer',
	);

	/**
	 * Times each form identifier has been printed in this request.
	 *
	 * @var array<string, int>
	 */
	private static array $printed = array();

	/**
	 * Saved forms being printed now, to stop a form from containing itself.
	 *
	 * @var array<int, bool>
	 */
	private static array $open = array();

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_post_type' ) );
		add_shortcode( 'liteforge_form', array( self::class, 'shortcode' ) );
		add_filter( 'allowed_block_types_all', array( self::class, 'allowed_blocks' ), 20, 2 );
		// After the parent menu exists. Adding the list earlier would make it the target of the parent item.
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/**
	 * Registers the private post type.
	 *
	 * @return void
	 */
	public static function register_post_type(): void {
		$capabilities = array_fill_keys(
			array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'publish_posts', 'read_private_posts', 'create_posts' ),
			self::CAPABILITY
		);
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'                => array(
					'name'               => __( 'Forms', 'liteforge-site-tools' ),
					'singular_name'      => __( 'Form', 'liteforge-site-tools' ),
					'add_new'            => __( 'Add form', 'liteforge-site-tools' ),
					'add_new_item'       => __( 'Add form', 'liteforge-site-tools' ),
					'edit_item'          => __( 'Edit form', 'liteforge-site-tools' ),
					'new_item'           => __( 'New form', 'liteforge-site-tools' ),
					'search_items'       => __( 'Search forms', 'liteforge-site-tools' ),
					'not_found'          => __( 'No forms yet. Add one, then place it with its shortcode or the Saved form block.', 'liteforge-site-tools' ),
					'not_found_in_trash' => __( 'No forms in the trash.', 'liteforge-site-tools' ),
				),
				'public'                => false,
				'show_ui'               => true,
				'show_in_menu'          => false,
				'show_in_admin_bar'     => false,
				'show_in_rest'          => true,
				// The usual controller lets anyone read published posts. This one, made for synced patterns, checks read_post.
				'rest_controller_class' => \WP_REST_Blocks_Controller::class,
				'map_meta_cap'          => false,
				'capabilities'          => $capabilities,
				'supports'              => array( 'title', 'editor', 'revisions' ),
				'template'              => array( array( 'liteforge/form', array( 'className' => 'is-style-stacked' ) ) ),
				// One form per entry. The form block itself stays open for adding and moving fields.
				'template_lock'         => 'insert',
			)
		);
	}

	/**
	 * Limits the inserter while a saved form is edited.
	 *
	 * @param bool|string[]            $allowed Allowed block names, or true for all.
	 * @param \WP_Block_Editor_Context $context Editor context.
	 * @return bool|string[]
	 */
	public static function allowed_blocks( $allowed, \WP_Block_Editor_Context $context ) {
		return $context->post && self::POST_TYPE === $context->post->post_type ? self::ALLOWED_BLOCKS : $allowed;
	}

	/**
	 * Adds the list of forms to the settings menu.
	 *
	 * @return void
	 */
	public static function menu(): void {
		add_submenu_page( 'liteforge-site-tools', __( 'Forms', 'liteforge-site-tools' ), __( 'Forms', 'liteforge-site-tools' ), self::CAPABILITY, 'edit.php?post_type=' . self::POST_TYPE );
	}

	/**
	 * Keeps the settings menu open on form screens.
	 *
	 * @param string|null $parent_file Current parent item.
	 * @return string|null
	 */
	public static function parent_file( $parent_file ) {
		return self::POST_TYPE === ( get_current_screen()->post_type ?? '' ) ? 'liteforge-site-tools' : $parent_file;
	}

	/**
	 * Adds the shortcode column.
	 *
	 * @param array<string, string> $columns List columns.
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		$date = $columns['date'] ?? '';
		unset( $columns['date'] );
		$columns['lfst_shortcode'] = __( 'Shortcode', 'liteforge-site-tools' );
		return $columns + array( 'date' => $date );
	}

	/**
	 * Prints the shortcode column.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Form post.
	 * @return void
	 */
	public static function column( string $column, int $post_id ): void {
		if ( 'lfst_shortcode' !== $column ) {
			return;
		}
		$post = get_post( $post_id );
		if ( 'publish' !== $post->post_status ) {
			esc_html_e( 'Publish the form to get its shortcode.', 'liteforge-site-tools' );
			return;
		}
		$code = '[liteforge_form id="' . $post->post_name . '"]';
		/* translators: %s: form title. */
		$label = sprintf( __( 'Shortcode for %s', 'liteforge-site-tools' ), get_the_title( $post ) );
		printf(
			'<input type="text" class="code" readonly size="%1$d" value="%2$s" aria-label="%3$s"> <button type="button" class="button button-small" data-lfst-copy="%2$s" data-copied="%4$s">%5$s</button>',
			(int) strlen( $code ),
			esc_attr( $code ),
			esc_attr( $label ),
			esc_attr__( 'Copied', 'liteforge-site-tools' ),
			esc_html__( 'Copy', 'liteforge-site-tools' )
		);
	}

	/**
	 * Loads the copy button script on the list of forms.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( string $hook ): void {
		if ( 'edit.php' === $hook && self::POST_TYPE === get_current_screen()->post_type ) {
			\Liteforge\SiteTools\Admin::enqueue( 'form-list' );
		}
	}

	/**
	 * Published forms for the block editor.
	 *
	 * @return array<int, array{id: int, slug: string, title: string}>
	 */
	public static function choices(): array {
		return array_map(
			static fn( \WP_Post $post ) => array(
				'id'    => $post->ID,
				'slug'  => $post->post_name,
				'title' => '' === $post->post_title ? $post->post_name : wp_strip_all_tags( $post->post_title ),
			),
			get_posts(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'publish',
					'numberposts' => 200,
					'orderby'     => 'title',
					'order'       => 'ASC',
				)
			)
		);
	}

	/**
	 * Prints [liteforge_form id="contact"]. The id is the form's slug or number.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ): string {
		$id   = trim( (string) shortcode_atts( array( 'id' => '' ), $atts, 'liteforge_form' )['id'] );
		$post = ctype_digit( $id ) ? get_post( (int) $id ) : null;
		if ( ! $post && '' !== $id ) {
			$post = get_page_by_path( sanitize_title( $id ), OBJECT, self::POST_TYPE );
		}
		return self::render( $post, $id );
	}

	/**
	 * Prints the Saved form block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( array $attributes ): string {
		return self::render( $attributes['ref'] ? get_post( $attributes['ref'] ) : null, (string) $attributes['ref'] );
	}

	/**
	 * Prints a saved form exactly as an inline form is printed.
	 *
	 * @param \WP_Post|null $post Form post.
	 * @param string        $id   Identifier the author used, for the explanation.
	 * @return string
	 */
	private static function render( ?\WP_Post $post, string $id ): string {
		$form = null;
		if ( $post && self::POST_TYPE === $post->post_type && 'publish' === $post->post_status && ! isset( self::$open[ $post->ID ] ) ) {
			foreach ( parse_blocks( $post->post_content ) as $block ) {
				if ( 'liteforge/form' === $block['blockName'] ) {
					$form = $block;
					break;
				}
			}
		}
		if ( ! $form ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return '';
			}
			$text = '' === $id
				? __( 'Choose which form to show here.', 'liteforge-site-tools' )
				/* translators: %s: form slug or number. */
				: sprintf( __( 'No published form matches "%s". Check the list of forms in the admin menu.', 'liteforge-site-tools' ), $id );
			return '<p class="lfst-form-missing">' . esc_html( $text . ' ' . __( 'Visitors do not see this note.', 'liteforge-site-tools' ) ) . '</p>';
		}
		self::$open[ $post->ID ] = true;
		$context                 = array(
			'postId'   => $post->ID,
			'postType' => self::POST_TYPE,
		);
		$html                    = ( new \WP_Block( $form, $context ) )->render();
		unset( self::$open[ $post->ID ] );
		$form_id                   = Definition::form_id( $form['attrs'] );
		self::$printed[ $form_id ] = ( self::$printed[ $form_id ] ?? 0 ) + 1;
		return self::$printed[ $form_id ] > 1 ? self::suffix_ids( $html, '-' . self::$printed[ $form_id ] ) : $html;
	}

	/**
	 * Makes ids unique when the same form appears more than once on a page.
	 *
	 * @param string $html   Form HTML.
	 * @param string $suffix Text added to each id and each reference to one.
	 * @return string
	 */
	private static function suffix_ids( string $html, string $suffix ): string {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( array( 'id', 'for', 'aria-describedby' ) as $name ) {
				$value = $tags->get_attribute( $name );
				if ( is_string( $value ) && '' !== $value ) {
					$tags->set_attribute( $name, implode( ' ', array_map( static fn( string $id ) => $id . $suffix, preg_split( '/\s+/', trim( $value ) ) ) ) );
				}
			}
		}
		return $tags->get_updated_html();
	}
}
