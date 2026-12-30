<?php
/**
 * Dashboard screens.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

use Liteforge\SiteTools\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The panel of the block editor, the box of the classic editor, and notices about content that was not published.
 */
final class Screens {

	private const NONCE = 'lfst_checklist_classic';

	/** Option: content that was kept as a draft while nobody was looking. */
	private const UNATTENDED = 'lfst_checklist_unattended';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_assets' ) );
		add_action( 'add_meta_boxes', array( self::class, 'add_box' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'admin_post_lfst_checklist_hide', array( self::class, 'hide' ) );
		add_filter( 'display_post_states', array( self::class, 'states' ), 10, 2 );
		add_filter( 'redirect_post_location', array( self::class, 'correct_message' ), 10, 2 );
	}

	/**
	 * Loads the panel in the block editor.
	 *
	 * @return void
	 */
	public static function editor_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->base, array( 'post', 'site-editor' ), true ) ) {
			return;
		}
		$types = array_values( array_filter( Checks::types(), static fn( string $type ): bool => (bool) Checks::active( $type ) ) );
		if ( ! $types || ( 'post' === $screen->base && ! in_array( $screen->post_type, $types, true ) ) ) {
			return;
		}
		$settings = Checklist::settings();
		$bases    = array();
		foreach ( $types as $type ) {
			foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
				if ( $taxonomy->show_in_rest ) {
					$bases[ $type ][] = $taxonomy->rest_base ? $taxonomy->rest_base : $taxonomy->name;
				}
			}
		}
		Admin::enqueue( 'checklist-editor' );
		wp_add_inline_script(
			'lfst-checklist-editor',
			'window.lfstChecklist = ' . wp_json_encode(
				array(
					'types'          => $types,
					'taxonomies'     => (object) $bases,
					'events'         => array(
						'publish'  => $settings['on_publish'],
						'schedule' => $settings['on_schedule'],
						'update'   => $settings['on_update'],
					),
					'stops'          => in_array( 'editor', $settings['hold'], true ),
					'reasonRequired' => $settings['reason_required'],
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
	}

	/**
	 * Adds the box to the classic editor. The block editor has its own panel.
	 *
	 * @param string $type Post type.
	 * @return void
	 */
	public static function add_box( $type ): void {
		if ( Checks::active( (string) $type ) ) {
			add_meta_box( 'lfst-checklist', __( 'Publishing checks', 'liteforge-site-tools' ), array( self::class, 'print_box' ), $type, 'side', 'high', array( '__back_compat_meta_box' => true ) );
		}
	}

	/**
	 * Prints the box of the classic editor.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function print_box( $post ): void {
		wp_nonce_field( self::NONCE, 'lfst_checklist_nonce', false );
		$is_new = 'auto-draft' === $post->post_status;
		$audit  = Auditor::run( new Content( $post ) );
		$words  = Csv::statuses();
		echo '<p>' . esc_html( $is_new ? __( 'Save the draft to see the results.', 'liteforge-site-tools' ) : __( 'Results for the last saved version.', 'liteforge-site-tools' ) ) . '</p><ul>';
		foreach ( $audit['checks'] as $check ) {
			$is_tick = 'tick' === $check['kind'];
			if ( ! $is_tick && ( $is_new || in_array( $check['status'], array( 'pass', 'skip' ), true ) ) ) {
				continue;
			}
			echo '<li>';
			if ( $is_tick ) {
				printf( '<label><input type="checkbox" name="lfst_checklist_ticks[]" value="%1$s"%2$s> %3$s</label>', esc_attr( $check['id'] ), checked( $check['status'], 'pass', false ), esc_html( $check['title'] ) );
			} else {
				echo '<strong>' . esc_html( $check['title'] ) . '</strong>';
			}
			echo ' <span>(' . esc_html( 'must' === $check['level'] ? __( 'must have', 'liteforge-site-tools' ) : __( 'nice to have', 'liteforge-site-tools' ) ) . ( $is_tick ? '' : ', ' . esc_html( $words[ $check['status'] ] ) ) . ')</span>';
			if ( ! $is_tick ) {
				echo '<br>' . esc_html( $check['message'] );
				$details = array_filter( array_column( $check['issues'], 'message' ) );
				if ( $details ) {
					echo '<br><em>' . esc_html( implode( '; ', array_slice( $details, 0, 5 ) ) ) . '</em>';
				}
			}
			echo '</li>';
		}
		echo '</ul>';
		if ( ! $is_new && ! $audit['failed'] && ! $audit['warnings'] ) {
			echo '<p>' . esc_html__( 'All checks passed.', 'liteforge-site-tools' ) . '</p>';
		}
		if ( 'publish' !== $post->post_status && current_user_can( 'publish_post', $post->ID ) ) {
			$required = Checklist::settings()['reason_required'];
			echo '<p><label><input type="checkbox" name="lfst_checklist_anyway" value="1"> ' . esc_html__( 'Publish even if must-haves are missing', 'liteforge-site-tools' ) . '</label></p>';
			echo '<p><label for="lfst-checklist-reason">' . esc_html( $required ? __( 'Reason (required)', 'liteforge-site-tools' ) : __( 'Reason (optional)', 'liteforge-site-tools' ) ) . '</label><input type="text" class="widefat" id="lfst-checklist-reason" name="lfst_checklist_reason" maxlength="' . esc_attr( (string) Gate::REASON_LENGTH ) . '"></p>';
		}
	}

	/**
	 * Whether the current request has the box of the classic editor.
	 *
	 * @return bool
	 */
	private static function has_box(): bool {
		return isset( $_POST['lfst_checklist_nonce'] ) && is_string( $_POST['lfst_checklist_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['lfst_checklist_nonce'] ), self::NONCE );
	}

	/**
	 * Saves the items ticked in the classic editor.
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	public static function save_ticks( int $post_id ): void {
		if ( ! self::has_box() || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in has_box().
		$ticked = isset( $_POST['lfst_checklist_ticks'] ) && is_array( $_POST['lfst_checklist_ticks'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['lfst_checklist_ticks'] ) ) : array();
		foreach ( Checks::active( (string) get_post_type( $post_id ) ) as $item ) {
			if ( 'tick' === $item['kind'] ) {
				self::tick( $post_id, $item['id'], in_array( $item['id'], $ticked, true ) );
			}
		}
	}

	/**
	 * Ticks or clears a manual item for the current user.
	 *
	 * @param int    $post_id Post.
	 * @param string $item    Item.
	 * @param bool   $done    Whether it is done.
	 * @return void
	 */
	public static function tick( int $post_id, string $item, bool $done ): void {
		$ticks = get_post_meta( $post_id, Content::TICKS, true );
		$ticks = is_array( $ticks ) ? $ticks : array();
		if ( isset( $ticks[ $item ] ) === $done ) {
			return;
		}
		if ( $done ) {
			$ticks[ $item ] = array(
				'user' => get_current_user_id(),
				'time' => time(),
			);
		} else {
			unset( $ticks[ $item ] );
		}
		update_post_meta( $post_id, Content::TICKS, $ticks );
	}

	/**
	 * Decision to publish anyway from the classic editor.
	 *
	 * @return string|null Reason, or null when the box is not ticked or a required reason is missing.
	 */
	public static function posted_override(): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in has_box().
		if ( ! self::has_box() || empty( $_POST['lfst_checklist_anyway'] ) ) {
			return null;
		}
		$reason = isset( $_POST['lfst_checklist_reason'] ) && is_string( $_POST['lfst_checklist_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['lfst_checklist_reason'] ) ) : '';
		// phpcs:enable
		return '' === $reason && Checklist::settings()['reason_required'] ? null : $reason;
	}

	/**
	 * Remembers to tell somebody that content was not published.
	 *
	 * @param int    $post_id Post.
	 * @param string $route   Way of publishing.
	 * @return void
	 */
	public static function announce( int $post_id, string $route ): void {
		if ( in_array( $route, array( 'classic', 'bulk' ), true ) ) {
			$key = 'lfst_checklist_notice_' . get_current_user_id();
			set_transient( $key, array_unique( array( ...(array) ( get_transient( $key ) ?: array() ), $post_id ) ), HOUR_IN_SECONDS );
		} elseif ( ! in_array( $route, array( 'editor', 'quick' ), true ) ) {
			update_option( self::UNATTENDED, array_slice( array_unique( array( $post_id, ...(array) get_option( self::UNATTENDED, array() ) ) ), 0, 50 ), false );
		}
	}

	/**
	 * Shows what was not published, and why.
	 *
	 * @return void
	 */
	public static function notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->base, array( 'post', 'edit', 'dashboard' ), true ) || $screen->is_block_editor() ) {
			return;
		}
		$key  = 'lfst_checklist_notice_' . get_current_user_id();
		$mine = get_transient( $key );
		if ( is_array( $mine ) ) {
			delete_transient( $key );
			self::print_notice( $mine, 'error', '' );
		}
		$saved = get_option( self::UNATTENDED );
		if ( is_array( $saved ) && $saved && 'post' !== $screen->base ) {
			$open = array_values( array_filter( $saved, static fn( $id ): bool => (bool) get_post_meta( (int) $id, Gate::HELD, true ) && 'trash' !== get_post_status( (int) $id ) ) );
			if ( $open !== $saved ) {
				update_option( self::UNATTENDED, $open, false );
			}
			self::print_notice( $open, 'warning', wp_nonce_url( admin_url( 'admin-post.php?action=lfst_checklist_hide' ), 'lfst_checklist_hide' ) );
		}
	}

	/**
	 * Prints a notice about content that was not published.
	 *
	 * @param int[]  $ids  Posts.
	 * @param string $type error or warning.
	 * @param string $hide Address that hides the notice, or an empty string.
	 * @return void
	 */
	private static function print_notice( array $ids, string $type, string $hide ): void {
		$rows = '';
		foreach ( array_slice( $ids, 0, 20 ) as $id ) {
			$post  = get_post( (int) $id );
			$entry = $post && current_user_can( 'edit_post', $post->ID ) ? Log::get( (int) get_post_meta( $post->ID, Gate::HELD, true ) ) : null;
			if ( $post && $entry ) {
				$rows .= '<li>' . esc_html( Gate::explain( $post, Auditor::missing( $entry ) ) ) . ' <a href="' . esc_url( (string) get_edit_post_link( $post->ID, 'raw' ) ) . '">' . esc_html__( 'Open to fix it or to publish anyway', 'liteforge-site-tools' ) . '</a></li>';
			}
		}
		if ( '' !== $rows ) {
			echo '<div class="notice notice-' . esc_attr( $type ) . '" role="alert"><p><strong>' . esc_html__( 'Publishing checks: not everything was published', 'liteforge-site-tools' ) . '</strong></p><ul>' . $rows . '</ul>' . ( '' !== $hide ? '<p><a href="' . esc_url( $hide ) . '">' . esc_html__( 'Hide this message', 'liteforge-site-tools' ) . '</a></p>' : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rows are escaped above.
		}
	}

	/**
	 * Hides the notice about content that was kept as a draft without a person present. Runs on admin-post.php.
	 *
	 * @return void
	 */
	public static function hide(): void {
		check_admin_referer( 'lfst_checklist_hide' );
		$left = array_filter( (array) get_option( self::UNATTENDED, array() ), static fn( $id ): bool => ! current_user_can( 'edit_post', (int) $id ) );
		update_option( self::UNATTENDED, array_values( $left ), false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Marks content in lists that was kept as a draft.
	 *
	 * @param array<string, string> $states States.
	 * @param \WP_Post              $post   Post.
	 * @return array<string, string>
	 */
	public static function states( $states, $post ): array {
		$states = (array) $states;
		if ( $post instanceof \WP_Post && 'publish' !== $post->post_status && get_post_meta( $post->ID, Gate::HELD, true ) ) {
			$states['lfst_checklist'] = __( 'Must-haves missing', 'liteforge-site-tools' );
		}
		return $states;
	}

	/**
	 * Stops the classic editor from saying "published" about content that was not.
	 *
	 * @param string $location Address of the next screen.
	 * @param int    $post_id  Post.
	 * @return string
	 */
	public static function correct_message( $location, $post_id ): string {
		$is_held = 'publish' !== get_post_status( $post_id ) && in_array( $post_id, (array) get_transient( 'lfst_checklist_notice_' . get_current_user_id() ), true );
		// 10 is "draft updated".
		return $is_held ? add_query_arg( 'message', 10, (string) $location ) : (string) $location;
	}
}
