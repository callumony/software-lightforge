<?php
/**
 * The bin as a whole.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- One list over posts, comments and records. Every value is prepared where its condition is built.

/**
 * Lists, restores and deletes items of every kind, and empties the bin on schedule.
 *
 * Item identifiers are "post-12", "comment-5" and "record-7".
 */
final class Bin {

	public const CRON  = 'lfst_trash_purge';
	public const MORE  = 'lfst_trash_purge_more';
	public const BATCH = 20;

	/**
	 * True while a plugin's uninstall routine runs, so what it deletes is really deleted.
	 *
	 * @var bool
	 */
	public static bool $paused = false;

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Replaces the WordPress cleanup, which has a fixed period and deletes everything in one request.
		remove_action( 'wp_scheduled_delete', 'wp_scheduled_delete' );
		add_action( self::CRON, array( self::class, 'purge_expired' ) );
		add_action( self::MORE, array( self::class, 'purge_expired' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/**
	 * Schedules the daily cleanup.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Whether a deletion belongs in the bin. Only deletions by a person do, so clean-up jobs of plugins still work.
	 *
	 * @param string $kind   One of post, comment, term, package or module.
	 * @param string $type   Post type, taxonomy, plugin, theme or record type.
	 * @param string $id     Identifier.
	 * @param bool   $person Whether a signed-in user or the command line has to be behind it.
	 * @return bool
	 */
	public static function collects( string $kind, string $type, string $id, bool $person = true ): bool {
		$cli  = defined( 'WP_CLI' ) && WP_CLI;
		$keep = ! self::$paused && ! wp_installing() && ( ! $person || ( ! wp_doing_cron() && ( $cli || get_current_user_id() ) ) );
		/**
		 * Filters whether something being deleted goes to the bin. Return false in code that has to delete permanently.
		 *
		 * @param bool   $keep Whether the bin takes it.
		 * @param string $kind One of post, comment, term, package or module.
		 * @param string $type Post type, taxonomy, plugin, theme or record type.
		 * @param string $id   Identifier.
		 */
		return (bool) apply_filters( 'lfst_trash_collects', $keep, $kind, $type, $id );
	}

	/**
	 * User to record as the one who deleted something.
	 *
	 * @return int Zero when no person is known.
	 */
	public static function actor(): int {
		// WP-CLI signs in as some administrator to run plugin and theme commands. That person did not ask for this.
		return defined( 'WP_CLI' ) && WP_CLI && ! \WP_CLI::get_config( 'user' ) ? 0 : get_current_user_id();
	}

	/**
	 * Stops a deletion that could not be made recoverable.
	 *
	 * @param string               $message Reason.
	 * @param array<string, mixed> $extra   More fields for scripts waiting for an answer.
	 * @return never
	 */
	public static function stop( string $message, array $extra = array() ): never {
		if ( wp_doing_ajax() ) {
			wp_send_json_error(
				$extra + array(
					'errorCode'    => 'lfst_trash',
					'errorMessage' => $message,
				)
			);
		}
		wp_die(
			esc_html( $message ),
			esc_html__( 'Not deleted', 'liteforge-site-tools' ),
			array(
				'response'  => 500,
				'back_link' => true,
			)
		);
	}

	/**
	 * Error for an item another request is working on.
	 *
	 * @return \WP_Error
	 */
	public static function busy(): \WP_Error {
		return new \WP_Error( 'lfst_busy', __( 'This item is already being restored or deleted. Reload the list to see the result.', 'liteforge-site-tools' ) );
	}

	/**
	 * Finds an item and the class that handles it.
	 *
	 * @param string $key Item identifier.
	 * @return array{0: Kind, 1: object}|null Null when it is not in the bin.
	 */
	public static function find( string $key ): ?array {
		if ( ! preg_match( '/^(post|comment|record)-([1-9]\d{0,18})$/D', $key, $m ) ) {
			return null;
		}
		$id = (int) $m[2];
		if ( 'post' === $m[1] ) {
			$post = get_post( $id );
			return $post && 'trash' === $post->post_status && ! in_array( $post->post_type, Posts::INTERNAL_TYPES, true ) ? array( new Posts(), $post ) : null;
		}
		if ( 'comment' === $m[1] ) {
			$comment = get_comment( $id );
			return $comment && 'trash' === $comment->comment_approved ? array( new Comments(), $comment ) : null;
		}
		Store::install();
		$record = Store::get( $id );
		$kinds  = array(
			'term'    => Terms::class,
			'package' => Packages::class,
			'module'  => Modules::class,
		);
		return $record && isset( $kinds[ $record->kind ] ) ? array( new $kinds[ $record->kind ](), $record ) : null;
	}

	/**
	 * Finds an item only if the current user may act on it.
	 *
	 * @param string $key    Item identifier.
	 * @param string $action Either restore or delete.
	 * @return array{0: Kind, 1: object}|\WP_Error
	 */
	public static function allowed( string $key, string $action ) {
		$found = self::find( $key );
		// One answer for both cases, so the list of deleted items cannot be probed.
		return $found && $found[0]->can( $found[1], $action ) ? $found : new \WP_Error( 'lfst_not_found', __( 'This is not in the trash any more, or you are not allowed to change it.', 'liteforge-site-tools' ) );
	}

	/**
	 * Restores an item.
	 *
	 * @param string $key    Item identifier.
	 * @param bool   $accept Whether the user has agreed to the differences conflicts() reports.
	 * @return array{status: string, messages: string[]} Status is restored, conflict or error.
	 */
	public static function restore( string $key, bool $accept ): array {
		$found = self::allowed( $key, 'restore' );
		if ( ! is_wp_error( $found ) ) {
			list( $kind, $item ) = $found;
			$conflicts           = $kind->conflicts( $item );
			if ( ! is_wp_error( $conflicts ) && $conflicts && ! $accept ) {
				return array(
					'status'   => 'conflict',
					'messages' => $conflicts,
				);
			}
			$found = is_wp_error( $conflicts ) ? $conflicts : $kind->restore( $item );
			if ( true === $found ) {
				/**
				 * Fires after an item is restored from the bin.
				 *
				 * @param string $key  Item identifier.
				 * @param object $item The post, comment or record as it was in the bin.
				 */
				do_action( 'lfst_trash_restored', $key, $item );
				return array(
					'status'   => 'restored',
					'messages' => $conflicts,
				);
			}
		}
		return array(
			'status'   => 'error',
			'messages' => array( $found->get_error_message() ),
		);
	}

	/**
	 * Permanently deletes an item.
	 *
	 * @param string $key       Item identifier.
	 * @param bool   $uninstall Whether the user agreed to run a plugin's uninstall routine.
	 * @return array{status: string, messages: string[]} Status is deleted or error.
	 */
	public static function delete( string $key, bool $uninstall ): array {
		$found = self::allowed( $key, 'delete' );
		$done  = is_wp_error( $found ) ? $found : $found[0]->purge( $found[1], $uninstall );
		return array(
			'status'   => true === $done ? 'deleted' : 'error',
			'messages' => true === $done ? array() : array( $done->get_error_message() ),
		);
	}

	/**
	 * Builds the query that covers posts, comments and records.
	 *
	 * @param array<string, mixed> $args {
	 *     Optional limits.
	 *
	 *     @type bool     $all    Whether to ignore who is asking. Only for scheduled cleanup.
	 *     @type string   $type   One type, as listed by types().
	 *     @type string   $search Words in the name.
	 *     @type int      $before Only items deleted at or before this time.
	 *     @type string[] $skip   Item identifiers to leave out.
	 * }
	 * @return string SQL giving src, id, type and deleted, or an empty string when nothing can match.
	 */
	private static function sql( array $args ): string {
		global $wpdb;
		$all    = ! empty( $args['all'] );
		$type   = (string) ( $args['type'] ?? '' );
		$search = trim( (string) ( $args['search'] ?? '' ) );
		$match  = static function ( string ...$columns ) use ( $wpdb, $search ): string {
			$tests = array();
			// Titles can be stored with or without HTML entities, depending on who saved them.
			foreach ( '' === $search ? array() : array_unique( array( $search, esc_html( $search ) ) ) as $text ) {
				foreach ( $columns as $column ) {
					$tests[] = $column . $wpdb->prepare( ' LIKE %s', '%' . $wpdb->esc_like( $text ) . '%' );
				}
			}
			return $tests ? ' AND ( ' . implode( ' OR ', $tests ) . ' )' : '';
		};
		$table  = Store::table();
		$parts  = array();

		$visible = $all ? array( '' => '1 = 1' ) : Posts::visible();
		if ( '' !== $type ) {
			$visible = str_starts_with( $type, 'post:' ) ? array_intersect_key( $visible, array( substr( $type, 5 ) => 1 ) ) : array();
		}
		if ( $visible ) {
			// Menu items deleted together with a menu or category belong to that record and are not listed on their own.
			$parts['post'] = "SELECT 'post' AS src, p.ID AS id, CONCAT( 'post:', p.post_type ) AS type, ( SELECT MAX( CAST( m.meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_wp_trash_meta_time' ) AS deleted
				FROM {$wpdb->posts} p WHERE p.post_status = 'trash' AND ( " . implode( ' OR ', $visible ) . " )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} g JOIN {$table} r ON r.id = CAST( g.meta_value AS UNSIGNED ) WHERE g.post_id = p.ID AND g.meta_key = '" . Posts::GROUP . "' )"
				. $match( 'p.post_title' );
		}
		if ( '' === $type || 'comment:comment' === $type ) {
			$who              = $all || current_user_can( 'moderate_comments' ) ? '' : $wpdb->prepare( " AND c.comment_post_ID IN ( SELECT ID FROM {$wpdb->posts} WHERE post_author = %d )", get_current_user_id() );
			$parts['comment'] = "SELECT 'comment' AS src, c.comment_ID AS id, 'comment:comment' AS type, ( SELECT MAX( CAST( m.meta_value AS UNSIGNED ) ) FROM {$wpdb->commentmeta} m WHERE m.comment_id = c.comment_ID AND m.meta_key = '_wp_trash_meta_time' ) AS deleted
				FROM {$wpdb->comments} c WHERE c.comment_approved = 'trash'{$who}"
				. $match( 'c.comment_content', 'c.comment_author' );
		}
		$records = array();
		foreach ( $wpdb->get_results( "SELECT DISTINCT kind, type FROM {$table}" ) as $row ) {
			$can = $all || match ( $row->kind ) {
				'term'    => Terms::can_type( $row->type ),
				'package' => Packages::can_type( $row->type ),
				'module'  => current_user_can( Modules::type( $row->type )['capability'] ),
				default   => false,
			};
			if ( $can && ( '' === $type || "{$row->kind}:{$row->type}" === $type ) ) {
				$records[] = $wpdb->prepare( '( r.kind = %s AND r.type = %s )', $row->kind, $row->type );
			}
		}
		if ( $records ) {
			$parts['record'] = "SELECT 'record' AS src, r.id AS id, CONCAT( r.kind, ':', r.type ) AS type, r.deleted AS deleted FROM {$table} r WHERE ( " . implode( ' OR ', $records ) . ' )'
				. ( $all ? " AND r.state = 'ready'" : '' )
				. $match( 'r.label' );
		}
		$limits = array();
		if ( isset( $args['before'] ) ) {
			$limits[] = $wpdb->prepare( 'COALESCE( deleted, 0 ) <= %d', $args['before'] );
		}
		if ( $all ) {
			// WordPress never removes items without a recorded time, so neither does the schedule.
			$limits[] = 'deleted > 0';
		}
		$skip = array_filter( (array) ( $args['skip'] ?? array() ), static fn( $key ): bool => is_string( $key ) && preg_match( '/^[a-z]+-\d+$/D', $key ) );
		if ( $skip ) {
			$limits[] = "CONCAT( src, '-', id ) NOT IN ( '" . implode( "','", $skip ) . "' )";
		}
		return $parts ? 'SELECT * FROM ( ' . implode( ' UNION ALL ', $parts ) . ' ) items' . ( $limits ? ' WHERE ' . implode( ' AND ', $limits ) : '' ) : '';
	}

	/**
	 * One page of the list for the current user.
	 *
	 * @param array<string, mixed> $args     Limits, see sql().
	 * @param int                  $page     Page number from 1.
	 * @param int                  $per_page Items on a page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function page( array $args, int $page, int $per_page ): array {
		global $wpdb;
		Store::install();
		$sql = self::sql( $args );
		if ( '' === $sql ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "{$sql} ORDER BY deleted DESC, src, id DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ) ) as $row ) {
			$key   = "{$row->src}-{$row->id}";
			$found = self::allowed( $key, 'delete' );
			if ( ! is_wp_error( $found ) ) {
				$items[] = self::row( $key, $row->type, (int) $row->deleted, ...$found );
			}
		}
		return array(
			'items' => $items,
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( {$sql} ) counted" ),
		);
	}

	/**
	 * Types in the bin that the current user may see.
	 *
	 * @return array<int, array{value: string, label: string, count: int}>
	 */
	public static function types(): array {
		global $wpdb;
		$sql = self::sql( array() );
		$out = array();
		foreach ( '' === $sql ? array() : $wpdb->get_results( "SELECT type, COUNT(*) AS total FROM ( {$sql} ) counted GROUP BY type" ) as $row ) {
			list( $kind, $type ) = explode( ':', $row->type, 2 );
			$out[]               = array(
				'value' => $row->type,
				'label' => match ( $kind ) {
					'post'    => Posts::type_label( $type ),
					'comment' => __( 'Comment', 'liteforge-site-tools' ),
					'term'    => Terms::type_label( $type ),
					'package' => Packages::type_label( $type ),
					default   => Modules::type( $type )['label'],
				},
				'count' => (int) $row->total,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => strnatcasecmp( $a['label'], $b['label'] ) );
		return $out;
	}

	/**
	 * Time at which an item expires.
	 *
	 * @param int $deleted When it was deleted, or 0 when that is not known.
	 * @return int|null
	 */
	public static function expires( int $deleted ): ?int {
		return $deleted ? $deleted + Trash::settings()['days'] * DAY_IN_SECONDS : null;
	}

	/**
	 * Describes one item for the screen.
	 *
	 * @param string $key     Item identifier.
	 * @param string $type    Type, as listed by types().
	 * @param int    $deleted When it was deleted.
	 * @param Kind   $kind    Its handler.
	 * @param object $item    Item.
	 * @return array<string, mixed>
	 */
	private static function row( string $key, string $type, int $deleted, Kind $kind, object $item ): array {
		$about   = $kind->describe( $item );
		$expires = self::expires( $deleted );
		$user    = $about['user'] ? get_userdata( $about['user'] ) : null;
		if ( null === $about['user'] ) {
			$by = __( 'Not recorded', 'liteforge-site-tools' );
		} elseif ( 0 === $about['user'] ) {
			$by = __( 'Command line or automatic', 'liteforge-site-tools' );
		} else {
			$by = $user ? $user->display_name : __( 'A deleted user', 'liteforge-site-tools' );
		}
		return array(
			'id'         => $key,
			'type'       => $type,
			'typeLabel'  => $about['typeLabel'],
			'name'       => $about['name'],
			'by'         => $by,
			'deleted'    => $deleted ? $deleted : null,
			'daysLeft'   => null === $expires ? null : max( 0, (int) ceil( ( $expires - time() ) / DAY_IN_SECONDS ) ),
			'size'       => $about['size'],
			'busy'       => isset( $item->state ) && 'ready' !== $item->state,
			'canRestore' => $kind->can( $item, 'restore' ),
		);
	}

	/**
	 * Deletes one batch of everything the current user may delete.
	 *
	 * @param int      $before Items deleted after this time are left, because the user had not seen them.
	 * @param string   $type   One type, or an empty string for all.
	 * @param string[] $skip   Items that already failed.
	 * @return array{deleted: int, failed: array<int, array{id: string, name: string, message: string}>, remaining: int}
	 */
	public static function empty_batch( int $before, string $type, array $skip ): array {
		$args   = compact( 'before', 'type', 'skip' );
		$start  = microtime( true );
		$count  = 0;
		$failed = array();
		foreach ( self::page( $args, 1, self::BATCH )['items'] as $row ) {
			$result = self::delete( $row['id'], false );
			if ( 'deleted' === $result['status'] ) {
				++$count;
			} else {
				$failed[] = array(
					'id'      => $row['id'],
					'name'    => $row['name'],
					'message' => implode( ' ', $result['messages'] ),
				);
			}
			if ( microtime( true ) - $start > 15 ) {
				break;
			}
		}
		$args['skip'] = array_merge( $skip, array_column( $failed, 'id' ) );
		return array(
			'deleted'   => $count,
			'failed'    => $failed,
			'remaining' => self::page( $args, 1, 1 )['total'],
		);
	}

	/**
	 * Whether expired items are still here two days later, which means scheduled tasks are not running.
	 *
	 * @return bool
	 */
	public static function overdue(): bool {
		$args = array(
			'before' => time() - ( Trash::settings()['days'] + 2 ) * DAY_IN_SECONDS,
			'all'    => true,
		);
		return (bool) $GLOBALS['wpdb']->get_var( self::sql( $args ) . ' LIMIT 1' );
	}

	/**
	 * Finishes or undoes changes that a request left half done.
	 *
	 * @return void
	 */
	public static function recover(): void {
		foreach ( Store::interrupted() as $record ) {
			match ( $record->kind ) {
				'term'    => Terms::recover( $record ),
				'package' => Packages::recover( $record ),
				default   => Modules::recover( $record ),
			};
		}
	}

	/**
	 * Permanently deletes items whose time is up, a batch at a time. Plugins lose their files only: their uninstall
	 * routines run only when a person asks.
	 *
	 * @return void
	 */
	public static function purge_expired(): void {
		global $wpdb;
		self::recover();
		$args   = array(
			'all'    => true,
			'before' => time() - Trash::settings()['days'] * DAY_IN_SECONDS,
			'skip'   => array(),
		);
		$start  = microtime( true );
		$purged = 0;
		do {
			$rows = $wpdb->get_results( self::sql( $args ) . $wpdb->prepare( ' ORDER BY deleted, src, id LIMIT %d', self::BATCH ) );
			foreach ( $rows as $row ) {
				$key   = "{$row->src}-{$row->id}";
				$found = self::find( $key );
				if ( $found ) {
					$done = true === $found[0]->purge( $found[1] );
				} else {
					// Something WordPress keeps for itself, such as a discarded Customizer draft.
					$done = 'post' === $row->src && wp_delete_post( (int) $row->id, true );
				}
				if ( $done ) {
					++$purged;
				} else {
					$args['skip'][] = $key;
				}
				$more = $purged >= self::BATCH || microtime( true ) - $start > 20;
				if ( $more ) {
					break 2;
				}
			}
			$more = false;
		} while ( $rows );
		// Without progress the rest waits for the next daily run, so one stuck item cannot cause a loop.
		if ( $more && $purged && ! wp_next_scheduled( self::MORE ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::MORE );
		}
	}
}
