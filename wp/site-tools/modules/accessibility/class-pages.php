<?php
/**
 * Pages that can be checked.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Lists published content with the state of its last check, and links to the screens where it is edited.
 *
 * A page is called a target. Its number is the post, or 0 for a home page that lists the latest posts.
 */
final class Pages {

	/** Post types that decide what surrounds the content of a page. */
	private const DESIGN = array( 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block' );

	/**
	 * Types of content that have a page of their own.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		$types = array_diff( array_filter( get_post_types( array( 'public' => true ) ), 'is_post_type_viewable' ), array( 'attachment' ) );
		/**
		 * Filters the post types that the accessibility checker offers.
		 *
		 * @param string[] $types Post types.
		 */
		return array_values( array_filter( (array) apply_filters( 'lfst_accessibility_post_types', array_values( $types ) ), 'post_type_exists' ) );
	}

	/**
	 * Whether the home page lists the latest posts, and so has no page of its own to edit.
	 *
	 * @return bool
	 */
	private static function has_post_list(): bool {
		return 'posts' === get_option( 'show_on_front' );
	}

	/**
	 * FROM and WHERE of a query over all published content, as p, with its result, as r.
	 *
	 * @return string Prepared SQL. More conditions can be added with AND.
	 */
	public static function from(): string {
		global $wpdb;
		$results = Results::table();
		$types   = self::types();
		$marks   = $types ? implode( ', ', array_fill( 0, count( $types ), '%s' ) ) : "''";
		// phpcs:disable WordPress.DB -- Table names and placeholders only.
		$posts = "SELECT ID, post_title, post_type, post_modified_gmt FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ( {$marks} )";
		$posts = $types ? $wpdb->prepare( $posts, ...$types ) : $posts;
		if ( self::has_post_list() ) {
			$posts .= $wpdb->prepare( " UNION ALL SELECT 0, '', '', CAST( %s AS DATETIME )", self::page_stamp( 0 ) ?: '2000-01-01 00:00:00' );
		}
		// phpcs:enable
		return "FROM ( {$posts} ) p LEFT JOIN {$results} r ON r.target = p.ID WHERE 1 = 1";
	}

	/**
	 * Condition for pages that were never checked, could not be checked or have changed since.
	 *
	 * @return string Prepared SQL.
	 */
	private static function changed(): string {
		global $wpdb;
		return $wpdb->prepare( "( COALESCE( r.checked, 0 ) = 0 OR r.trouble <> '' OR r.page_stamp <> p.post_modified_gmt OR r.design_stamp <> %s )", self::design_stamp() );
	}

	/**
	 * One screen of pages for the list.
	 *
	 * @param string $search Part of a title.
	 * @param string $state  Empty for all, or problems, reviews or changed.
	 * @param int    $page   Number of the screen, from 1.
	 * @param int    $size   Pages on a screen.
	 * @return array{items: array[], total: int}
	 */
	public static function find( string $search, string $state, int $page, int $size ): array {
		global $wpdb;
		Results::install();
		$from = self::from();
		if ( '' !== $search ) {
			$from .= $wpdb->prepare( ' AND p.post_title LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		}
		if ( 'problems' === $state || 'reviews' === $state ) {
			$from .= " AND r.checked > 0 AND r.{$state} > 0";
		} elseif ( 'changed' === $state ) {
			$from .= ' AND ' . self::changed();
		}
		// phpcs:disable WordPress.DB -- $from is prepared above.
		$total = (int) $wpdb->get_var( "SELECT COUNT( * ) {$from}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( self::columns() . " {$from} ORDER BY p.ID = 0 DESC, p.post_type = 'page' DESC, p.post_title ASC, p.ID ASC LIMIT %d OFFSET %d", $size, ( $page - 1 ) * $size ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => self::describe_all( (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * The next few pages to check, in the order of their number.
	 *
	 * @param int  $after        Last target that is done, or -1 to begin.
	 * @param bool $only_changed Whether to leave out pages with a result that is up to date.
	 * @param int  $size         Most pages to return.
	 * @return array{items: array[], left: int} left counts these pages too.
	 */
	public static function next( int $after, bool $only_changed, int $size ): array {
		global $wpdb;
		Results::install();
		$from = self::from() . $wpdb->prepare( ' AND p.ID > %d', $after ) . ( $only_changed ? ' AND ' . self::changed() : '' );
		// phpcs:disable WordPress.DB -- $from is prepared above.
		$left = (int) $wpdb->get_var( "SELECT COUNT( * ) {$from}" );
		$rows = $wpdb->get_results( $wpdb->prepare( self::columns() . " {$from} ORDER BY p.ID ASC LIMIT %d", $size ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => self::describe_all( (array) $rows ),
			'left'  => $left,
		);
	}

	/**
	 * One page, if it can be checked.
	 *
	 * @param int $target Post, or 0 for a home page that lists the latest posts.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $target ): ?array {
		global $wpdb;
		Results::install();
		$from = self::from();
		$rows = $wpdb->get_results( $wpdb->prepare( self::columns() . " {$from} AND p.ID = %d", $target ), ARRAY_A ); // phpcs:ignore WordPress.DB -- $from is prepared.
		return self::describe_all( (array) $rows )[0] ?? null;
	}

	/**
	 * Columns that describe() needs.
	 *
	 * @return string
	 */
	private static function columns(): string {
		return 'SELECT p.ID, p.post_modified_gmt, r.checked, r.tried, r.trouble, r.page_stamp, r.design_stamp, r.problems, r.reviews';
	}

	/**
	 * Describes rows for the screen.
	 *
	 * @param array<int, array<string, string|null>> $rows Rows with the columns of columns().
	 * @return array<int, array<string, mixed>>
	 */
	private static function describe_all( array $rows ): array {
		_prime_post_caches( array_filter( array_map( static fn( array $row ): int => (int) $row['ID'], $rows ) ), false, false );
		return array_map( array( self::class, 'describe' ), $rows );
	}

	/**
	 * Describes one row for the screen.
	 *
	 * @param array<string, string|null> $row Row with the columns of columns().
	 * @return array<string, mixed>
	 */
	private static function describe( array $row ): array {
		$target = (int) $row['ID'];
		$type   = $target ? get_post_type_object( (string) get_post_type( $target ) ) : null;
		$url    = $target ? (string) get_permalink( $target ) : home_url( '/' );
		$stale  = '';
		if ( $row['checked'] && $row['page_stamp'] !== $row['post_modified_gmt'] ) {
			$stale = 'page';
		} elseif ( $row['checked'] && self::design_stamp() !== $row['design_stamp'] ) {
			$stale = 'design';
		}
		return array(
			'target'   => $target,
			'title'    => self::title( $target ),
			'type'     => $type ? $type->labels->singular_name : '',
			'url'      => $url,
			'frame'    => Frame::address( $url ),
			'edit'     => $target ? (string) get_edit_post_link( $target, 'raw' ) : '',
			'checked'  => $row['checked'] ? self::date( (int) $row['checked'] ) : '',
			'stale'    => $stale,
			'trouble'  => (string) $row['trouble'],
			'tried'    => $row['trouble'] ? self::date( (int) $row['tried'] ) : '',
			'problems' => (int) $row['problems'],
			'reviews'  => (int) $row['reviews'],
		);
	}

	/**
	 * Name of a page as plain text.
	 *
	 * @param int $target Post, or 0 for a home page that lists the latest posts.
	 * @return string
	 */
	private static function title( int $target ): string {
		if ( ! $target ) {
			return __( 'Home page with the latest posts', 'liteforge-site-tools' );
		}
		$title = trim( html_entity_decode( wp_strip_all_tags( get_the_title( $target ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return '' === $title ? __( '(no title)', 'liteforge-site-tools' ) : $title;
	}

	/**
	 * Writes a time in the format and time zone of the site.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function date( int $time ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * When the content of a page last changed.
	 *
	 * @param int $target Post, or 0 for a home page that lists the latest posts.
	 * @return string UTC date and time.
	 */
	public static function page_stamp( int $target ): string {
		return $target ? (string) get_post_field( 'post_modified_gmt', $target, 'raw' ) : (string) get_lastpostmodified( 'gmt' );
	}

	/**
	 * Changes when the theme, the header, the footer, a template, a menu, a shared section, the styles or the fixes of
	 * this feature change.
	 *
	 * @return string
	 */
	public static function design_stamp(): string {
		static $stamp = array();
		$site = get_current_blog_id();
		if ( ! isset( $stamp[ $site ] ) ) {
			global $wpdb;
			$marks = implode( ', ', array_fill( 0, count( self::DESIGN ), '%s' ) );
			$parts = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT( * ) AS number, MAX( post_modified_gmt ) AS newest FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$marks} )", ...self::DESIGN ), ARRAY_A ); // phpcs:ignore WordPress.DB
			$stamp[ $site ] = md5( (string) wp_json_encode( array( get_stylesheet(), wp_get_theme()->get( 'Version' ), $parts, Accessibility::settings() ) ) );
		}
		return $stamp[ $site ];
	}

	/**
	 * Names the place an element belongs to and links to its editor.
	 *
	 * @param string $place Place found by the checker: content, pattern or menu with a post number, or part or template with a name.
	 * @return array{label: string, edit: string}
	 */
	public static function place( string $place ): array {
		list( $kind, $id ) = explode( ':', $place, 2 ) + array( '', '' );
		$post              = in_array( $kind, array( 'content', 'pattern', 'menu' ), true ) ? get_post( (int) $id ) : null;
		if ( $post && (int) $id ) {
			$title  = self::title( $post->ID );
			$labels = array(
				/* translators: %s: title of a page. */
				'content' => __( 'In the content of “%s”', 'liteforge-site-tools' ),
				/* translators: %s: title of a section. */
				'pattern' => __( 'In the shared section “%s”, which other pages may use too', 'liteforge-site-tools' ),
				/* translators: %s: name of a menu. */
				'menu'    => __( 'In the menu “%s”', 'liteforge-site-tools' ),
			);
			return array(
				'label' => sprintf( $labels[ $kind ], $title ),
				'edit'  => (string) get_edit_post_link( $post, 'raw' ),
			);
		}
		if ( ( 'part' === $kind || 'template' === $kind ) && '' !== $id ) {
			$type     = 'part' === $kind ? 'wp_template_part' : 'wp_template';
			$template = get_block_template( $id, $type );
			$title    = $template && '' !== $template->title ? $template->title : $id;
			return array(
				/* translators: %s: name of a template part, such as Header. */
				'label' => sprintf( 'part' === $kind ? __( 'In the template part “%s”, which is shown on many pages', 'liteforge-site-tools' ) : __( 'In the template “%s”, or in a part added by the theme or a plugin', 'liteforge-site-tools' ), $title ),
				'edit'  => $template && current_user_can( 'edit_theme_options' ) ? add_query_arg(
					array(
						'postType' => $type,
						'postId'   => rawurlencode( $id ),
						'canvas'   => 'edit',
					),
					admin_url( 'site-editor.php' )
				) : '',
			);
		}
		return array(
			'label' => __( 'Outside the content, in a part added by the theme or a plugin', 'liteforge-site-tools' ),
			'edit'  => '',
		);
	}
}
