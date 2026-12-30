<?php
/**
 * Content being checked.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * A post or page as it will be once the current changes are saved. Checks read everything from here, so an unsaved draft
 * in the editor and a saved page are judged in the same way.
 */
final class Content {

	/** Post meta: who ticked which item, and when. */
	public const TICKS = '_lfst_checklist_ticks';

	/** Post meta: images that are decoration on this page. */
	public const DECORATIVE = '_lfst_checklist_decorative';

	/** Post meta: blocks the editor could not read, for one version of the content. */
	public const BROKEN = '_lfst_checklist_broken';

	/**
	 * Post with the changes applied. Never saved.
	 *
	 * @var \WP_Post
	 */
	private \WP_Post $post;

	/**
	 * Changed custom fields.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta;

	/**
	 * Changed terms by taxonomy: identifiers or names.
	 *
	 * @var array<string, array<int|string>>
	 */
	private array $terms;

	/**
	 * Featured image, or null to use the saved one.
	 *
	 * @var int|null
	 */
	private ?int $thumbnail;

	/**
	 * Positions of blocks the editor could not read, or null when the editor has not seen this version.
	 *
	 * @var array<int, int[]>|null
	 */
	private ?array $broken;

	/**
	 * Blocks of the content, once read.
	 *
	 * @var Markup|null
	 */
	private ?Markup $markup = null;

	/**
	 * Blocks of the template, once read. False before that.
	 *
	 * @var Markup|null|false
	 */
	private $template = false;

	/**
	 * Answers for addresses that were looked up.
	 *
	 * @var array<string, array{status: string, post: int, fragment: string}>
	 */
	private array $addresses = array();

	/**
	 * Applies changes to a post.
	 *
	 * @param \WP_Post $post    Saved post.
	 * @param array    $changes Unslashed values that differ: title, content, excerpt, slug, template, thumbnail, terms
	 *                          (by taxonomy), meta (by key) and broken (positions of unreadable blocks).
	 */
	public function __construct( \WP_Post $post, array $changes = array() ) {
		$copy = clone $post;
		foreach ( array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
			'slug'    => 'post_name',
		) as $name => $field ) {
			if ( isset( $changes[ $name ] ) ) {
				$copy->$field = (string) $changes[ $name ];
			}
		}
		// WordPress gives new content this title until the first save.
		if ( ! isset( $changes['title'] ) && 'auto-draft' === $post->post_status ) {
			$copy->post_title = '';
		}
		$this->post      = $copy;
		$this->meta      = $changes['meta'] ?? array();
		$this->terms     = $changes['terms'] ?? array();
		$this->thumbnail = isset( $changes['thumbnail'] ) ? max( 0, (int) $changes['thumbnail'] ) : null;
		$this->broken    = $changes['broken'] ?? null;
		if ( isset( $changes['template'] ) ) {
			$this->meta['_wp_page_template'] = $changes['template'];
		}
	}

	/**
	 * Reads changes from a REST request, with the names the posts routes use.
	 *
	 * @param array  $fields Request parameters.
	 * @param string $type   Post type.
	 * @return array Changes for the constructor.
	 */
	public static function changes( array $fields, string $type ): array {
		$changes = array();
		foreach ( array( 'title', 'content', 'excerpt', 'slug', 'template' ) as $name ) {
			$value = $fields[ $name ] ?? null;
			$value = is_array( $value ) ? ( $value['raw'] ?? null ) : $value;
			if ( is_scalar( $value ) ) {
				$changes[ $name ] = (string) $value;
			}
		}
		if ( isset( $fields['featured_media'] ) ) {
			$changes['thumbnail'] = absint( $fields['featured_media'] );
		}
		if ( is_array( $fields['meta'] ?? null ) ) {
			$changes['meta'] = $fields['meta'];
		}
		foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
			$base = $taxonomy->rest_base ? $taxonomy->rest_base : $taxonomy->name;
			if ( is_array( $fields[ $base ] ?? null ) ) {
				$changes['terms'][ $taxonomy->name ] = array_values( array_filter( array_map( 'absint', array_filter( $fields[ $base ], 'is_scalar' ) ) ) );
			}
		}
		if ( is_array( $fields['lfst_checklist']['broken'] ?? null ) ) {
			$changes['broken'] = self::clean_positions( $fields['lfst_checklist']['broken'] );
		}
		return $changes;
	}

	/**
	 * Cleans a list of block positions.
	 *
	 * @param array $positions Submitted list.
	 * @return array<int, int[]>
	 */
	public static function clean_positions( array $positions ): array {
		$clean = array();
		foreach ( array_slice( array_filter( $positions, 'is_array' ), 0, 100 ) as $position ) {
			$clean[] = array_map( 'absint', array_slice( array_values( array_filter( $position, 'is_scalar' ) ), 0, 50 ) );
		}
		return array_values( array_filter( $clean ) );
	}

	/**
	 * Identifier of the post. 0 while it is being created.
	 *
	 * @return int
	 */
	public function id(): int {
		return $this->post->ID;
	}

	/**
	 * Post type.
	 *
	 * @return string
	 */
	public function type(): string {
		return $this->post->post_type;
	}

	/**
	 * Copy of the post with the changes applied. Terms and custom fields are not part of it: use terms() and meta().
	 *
	 * @return \WP_Post
	 */
	public function post(): \WP_Post {
		return clone $this->post;
	}

	/**
	 * Title as plain text.
	 *
	 * @return string
	 */
	public function title(): string {
		return Markup::tidy( html_entity_decode( wp_strip_all_tags( $this->post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Handwritten excerpt as plain text.
	 *
	 * @return string
	 */
	public function excerpt(): string {
		return Markup::tidy( html_entity_decode( wp_strip_all_tags( $this->post->post_excerpt ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Last part of the address. Without a saved one, the part WordPress will make from the title.
	 *
	 * @return string
	 */
	public function slug(): string {
		return '' !== $this->post->post_name ? $this->post->post_name : sanitize_title( $this->post->post_title );
	}

	/**
	 * Saved HTML with block comments.
	 *
	 * @return string
	 */
	public function html(): string {
		return $this->post->post_content;
	}

	/**
	 * Text a visitor reads, without title and template.
	 *
	 * @return string
	 */
	public function text(): string {
		return $this->markup()->text();
	}

	/**
	 * Headings, links, images, text and blocks of the content.
	 *
	 * @return Markup
	 */
	public function markup(): Markup {
		$this->markup ??= new Markup( parse_blocks( $this->post->post_content ), $this->title() );
		return $this->markup;
	}

	/**
	 * A custom field.
	 *
	 * @param string $key Meta key.
	 * @return mixed
	 */
	public function meta( string $key ) {
		if ( array_key_exists( $key, $this->meta ) ) {
			return $this->meta[ $key ];
		}
		return $this->post->ID ? get_post_meta( $this->post->ID, $key, true ) : '';
	}

	/**
	 * Terms of the content.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int|string> Identifiers, or names of terms that are about to be created.
	 */
	public function terms( string $taxonomy ): array {
		if ( isset( $this->terms[ $taxonomy ] ) ) {
			return $this->terms[ $taxonomy ];
		}
		$saved = $this->post->ID ? get_the_terms( $this->post->ID, $taxonomy ) : false;
		return is_array( $saved ) ? wp_list_pluck( $saved, 'term_id' ) : array();
	}

	/**
	 * Featured image.
	 *
	 * @return int Attachment identifier, or 0.
	 */
	public function thumbnail(): int {
		$id = $this->thumbnail ?? (int) $this->meta( '_thumbnail_id' );
		return $id > 0 && wp_attachment_is_image( $id ) ? $id : 0;
	}

	/**
	 * When and by whom a manual item was ticked.
	 *
	 * @param string $item Item identifier.
	 * @return array{user: int, time: int}|null
	 */
	public function tick( string $item ): ?array {
		$ticks = $this->post->ID ? get_post_meta( $this->post->ID, self::TICKS, true ) : array();
		return is_array( $ticks ) && is_array( $ticks[ $item ] ?? null ) ? $ticks[ $item ] : null;
	}

	/**
	 * Whether an image is marked as decoration: in its block, in the Media Library, or for this page only.
	 *
	 * @param array{src: string, id: int, decorative: bool} $image Entry of Markup::$images.
	 * @return bool
	 */
	public function is_decorative( array $image ): bool {
		if ( $image['decorative'] || ( $image['id'] && get_post_meta( $image['id'], '_lfst_media_decorative', true ) ) ) {
			return true;
		}
		$keys = $this->post->ID ? get_post_meta( $this->post->ID, self::DECORATIVE, true ) : array();
		return is_array( $keys ) && in_array( self::image_key( $image ), $keys, true );
	}

	/**
	 * Short key that identifies an image on a page.
	 *
	 * @param array{src: string, id: int} $image Entry of Markup::$images.
	 * @return string
	 */
	public static function image_key( array $image ): string {
		return $image['id'] ? (string) $image['id'] : md5( $image['src'] );
	}

	/**
	 * Positions of blocks that the editor could not read.
	 *
	 * @return array<int, int[]>|null Null when this version of the content has not been opened in the editor.
	 */
	public function broken_blocks(): ?array {
		if ( null !== $this->broken ) {
			return $this->broken;
		}
		$saved = $this->post->ID ? get_post_meta( $this->post->ID, self::BROKEN, true ) : null;
		return is_array( $saved ) && md5( $this->post->post_content ) === ( $saved['hash'] ?? '' ) ? $saved['blocks'] : null;
	}

	/**
	 * Remembers which blocks the editor could not read, for checks that run without the editor.
	 *
	 * @param int   $post_id Post.
	 * @param array $blocks  Cleaned positions.
	 * @return void
	 */
	public static function remember_broken( int $post_id, array $blocks ): void {
		$value = array(
			'hash'   => md5( (string) get_post_field( 'post_content', $post_id, 'raw' ) ),
			'blocks' => $blocks,
		);
		if ( get_post_meta( $post_id, self::BROKEN, true ) !== $value ) {
			update_post_meta( $post_id, self::BROKEN, $value );
		}
	}

	/**
	 * Blocks of the template that shows this content, including header and footer.
	 *
	 * @return Markup|null Null when the theme does not use block templates.
	 */
	public function template(): ?Markup {
		if ( false === $this->template ) {
			$found          = wp_is_block_theme() ? $this->find_template() : null;
			$this->template = $found ? new Markup( parse_blocks( (string) $found->content ), $this->title() ) : null;
		}
		return $this->template;
	}

	/**
	 * Finds the block template, in the order WordPress uses.
	 *
	 * @return \WP_Block_Template|null
	 */
	private function find_template(): ?\WP_Block_Template {
		$type   = $this->post->post_type;
		$slug   = $this->slug();
		$custom = (string) $this->meta( '_wp_page_template' );
		$names  = 'page' === $type
			? array( "page-{$slug}", "page-{$this->post->ID}", 'page' )
			: array( "single-{$type}-{$slug}", "single-{$type}", 'single' );
		if ( '' !== $custom && 'default' !== $custom ) {
			array_unshift( $names, (string) preg_replace( '/\.(php|html)$/', '', $custom ) );
		}
		if ( $this->is_front_page() ) {
			array_unshift( $names, 'front-page' );
		}
		$names = array( ...$names, 'singular', 'index' );
		$found = array();
		foreach ( get_block_templates( array( 'slug__in' => $names ) ) as $template ) {
			$found[ $template->slug ] ??= $template;
		}
		foreach ( $names as $name ) {
			if ( isset( $found[ $name ] ) ) {
				return $found[ $name ];
			}
		}
		return null;
	}

	/**
	 * Whether this is the page shown as home page.
	 *
	 * @return bool
	 */
	public function is_front_page(): bool {
		return $this->post->ID && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $this->post->ID;
	}

	/**
	 * Looks up a link.
	 *
	 * @param string $href Address as written in the link.
	 * @return array{status: string, post: int, fragment: string} See Addresses::find().
	 */
	public function address( string $href ): array {
		$this->addresses[ $href ] ??= Addresses::find( $href, $this->post );
		return $this->addresses[ $href ];
	}

	/**
	 * Whether a feature of this kit is available and switched on.
	 *
	 * @param string $id Module identifier.
	 * @return bool
	 */
	public static function feature( string $id ): bool {
		return null !== Plugin::module( $id ) && Plugin::is_enabled( $id );
	}
}
