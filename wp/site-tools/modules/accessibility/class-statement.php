<?php
/**
 * Accessibility statement page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the owner's answers and puts the statement on a page that is not published. A published page, and a draft that
 * somebody has changed, are never written to.
 */
final class Statement {

	private const OPTION = 'lfst_accessibility_statement';
	private const KIND   = '_lfst_accessibility_statement';

	/**
	 * Standards the owner can aim for.
	 *
	 * @return array<string, string>
	 */
	public static function standards(): array {
		return array(
			'wcag22aa' => __( 'WCAG 2.2, level AA', 'liteforge-site-tools' ),
			'wcag21aa' => __( 'WCAG 2.1, level AA', 'liteforge-site-tools' ),
			'wcag20aa' => __( 'WCAG 2.0, level AA', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Schemas of the answers, for the REST route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		$text = static fn( int $length ): array => array(
			'type'              => 'string',
			'default'           => '',
			'maxLength'         => $length,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_textarea_field',
		);
		return array(
			'name'     => array( 'sanitize_callback' => 'sanitize_text_field' ) + $text( 200 ),
			'standard' => array(
				'type'    => 'string',
				'default' => 'wcag22aa',
				'enum'    => array_keys( self::standards() ),
			),
			'email'    => array( 'sanitize_callback' => 'sanitize_text_field' ) + $text( 200 ),
			'phone'    => array( 'sanitize_callback' => 'sanitize_text_field' ) + $text( 60 ),
			'address'  => $text( 500 ),
			'days'     => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
				'maximum' => 90,
			),
			'measures' => $text( 3000 ),
			'limits'   => $text( 5000 ),
		);
	}

	/**
	 * Saved answers, or suggestions from the site.
	 *
	 * @return array{name: string, standard: string, email: string, phone: string, address: string, days: int, measures: string, limits: string}
	 */
	private static function answers(): array {
		$stored = get_option( self::OPTION );
		$blank  = array(
			'name'     => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'standard' => 'wcag22aa',
			'email'    => '',
			'phone'    => '',
			'address'  => '',
			'days'     => 0,
			'measures' => '',
			'limits'   => '',
		);
		return is_array( $stored ) ? array_merge( $blank, array_intersect_key( $stored, $blank ) ) : $blank;
	}

	/**
	 * Newest statement page with one of the given states.
	 *
	 * @param string[] $statuses Statuses to look for.
	 * @return \WP_Post|null
	 */
	private static function find( array $statuses ): ?\WP_Post {
		return get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => $statuses,
				'numberposts' => 1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
				'meta_key'    => self::KIND, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs only on this screen.
			)
		)[0] ?? null;
	}

	/**
	 * Describes a page for the screen.
	 *
	 * @param \WP_Post|null $page Page.
	 * @return array{title: string, edit: string, view: string, changed: bool}|null
	 */
	private static function describe_page( ?\WP_Post $page ): ?array {
		return $page ? array(
			'title'   => html_entity_decode( wp_strip_all_tags( get_the_title( $page ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'edit'    => (string) get_edit_post_link( $page, 'raw' ),
			'view'    => 'publish' === $page->post_status ? (string) get_permalink( $page ) : (string) get_preview_post_link( $page ),
			'changed' => self::is_changed( $page ),
		) : null;
	}

	/**
	 * Whether somebody has changed the text since it was written here.
	 *
	 * @param \WP_Post $page Page.
	 * @return bool
	 */
	private static function is_changed( \WP_Post $page ): bool {
		return md5( $page->post_content ) !== get_post_meta( $page->ID, self::KIND, true );
	}

	/**
	 * Everything the screen shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function describe(): array {
		return array(
			'answers'   => self::answers(),
			'draft'     => self::describe_page( self::find( array( 'draft', 'pending' ) ) ),
			'published' => self::describe_page( self::find( array( 'publish', 'private', 'future' ) ) ),
			'limits'    => Statement_Text::limits( Results::summary(), Manual::summary(), array() ),
		);
	}

	/**
	 * Saves the answers and writes the statement to an unpublished page.
	 *
	 * @param array<string, mixed> $answers Validated answers.
	 * @return string|\WP_Error What happened: created, updated or beside. beside means that a changed draft was left alone.
	 */
	public static function write( array $answers ) {
		$answers = array_merge( self::answers(), array_intersect_key( $answers, self::schema() ) );
		if ( '' === $answers['name'] ) {
			return self::invalid( __( 'Enter the name of the organization or person behind the site.', 'liteforge-site-tools' ) );
		}
		if ( '' !== $answers['email'] && ! is_email( $answers['email'] ) ) {
			return self::invalid( __( 'The email address is not complete. Example: name@example.com', 'liteforge-site-tools' ) );
		}
		if ( '' !== $answers['phone'] && ! preg_match( '/\d{3}/', (string) preg_replace( '/\D/', '', $answers['phone'] ) ) ) {
			return self::invalid( __( 'The phone number needs digits. Example: +1 555 0100', 'liteforge-site-tools' ) );
		}
		if ( '' === $answers['email'] . $answers['phone'] . $answers['address'] ) {
			return self::invalid( __( 'Enter at least one way to contact you. Visitors need it to report a problem.', 'liteforge-site-tools' ) );
		}
		update_option( self::OPTION, $answers, false );

		// The page is for visitors, so it is written in the language of the site and not in that of the person at the screen.
		$switched = switch_to_locale( get_locale() );
		$title    = __( 'Accessibility statement', 'liteforge-site-tools' );
		$content  = Statement_Text::write( $answers );
		if ( $switched ) {
			restore_previous_locale();
		}

		$draft = self::find( array( 'draft', 'pending' ) );
		$reuse = $draft && ! self::is_changed( $draft );
		if ( $reuse ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
			if ( wp_check_post_lock( $draft->ID ) ) {
				return new \WP_Error( 'lfst_accessibility_locked', __( 'Somebody is editing the draft now. Close it in the editor and try again.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
			}
			$id = wp_update_post(
				wp_slash(
					array(
						'ID'           => $draft->ID,
						'post_content' => $content,
					)
				),
				true
			);
		} else {
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'      => 'page',
						'post_status'    => 'draft',
						'post_title'     => $title,
						'post_content'   => $content,
						'post_author'    => get_current_user_id(),
						'comment_status' => 'closed',
					)
				),
				true
			);
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		// WordPress may have cleaned the text, so the saved version is the one to compare with later.
		update_post_meta( $id, self::KIND, md5( (string) get_post_field( 'post_content', $id, 'raw' ) ) );
		if ( $reuse ) {
			return 'updated';
		}
		return $draft ? 'beside' : 'created';
	}

	/**
	 * Error for an answer that cannot be used.
	 *
	 * @param string $message What is wrong and how to fix it.
	 * @return \WP_Error
	 */
	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_accessibility_statement', $message, array( 'status' => 400 ) );
	}
}
