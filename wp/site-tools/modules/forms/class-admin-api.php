<?php
/**
 * Administration.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes for the editor and the settings screen, CSV export and file downloads.
 */
final class Admin_Api {

	private const PER_PAGE = 20;

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$admin = static fn(): bool => current_user_can( 'manage_options' );
		register_rest_route(
			'liteforge/v1',
			'/forms/recipients',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'callback'            => array( self::class, 'recipients' ),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/library',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( Library::choices() ),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => array( self::class, 'status' ),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/test',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => array( self::class, 'test' ),
				'args'                => array(
					'key' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/entries',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => array( self::class, 'entries' ),
				'args'                => array(
					'form' => array(
						'type'    => 'string',
						'default' => '',
					),
					'page' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
				),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/entries/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => $admin,
				'callback'            => array( self::class, 'delete_entry' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Recipient names for the block editor. Addresses are left out because authors do not need them.
	 *
	 * @return \WP_REST_Response
	 */
	public static function recipients(): \WP_REST_Response {
		return new \WP_REST_Response(
			array_map(
				static fn( array $r ) => array(
					'key'   => $r['key'],
					'label' => '' === $r['label'] ? $r['key'] : $r['label'],
				),
				Forms_Module::settings()['recipients']
			)
		);
	}

	/**
	 * Delivery state and stored message totals.
	 *
	 * @return \WP_REST_Response
	 */
	public static function status(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'recipient'   => Mailer::recipient( 'default' ),
				'hasAdapter'  => has_filter( 'lfst_form_deliver' ),
				'lastFailure' => Mailer::last_failure(),
				'counts'      => (object) Entries::counts(),
				'trash'       => (bool) has_filter( 'lfst_trash_record' ),
				'exportUrl'   => self::admin_post_url( 'lfst_forms_export', array() ),
			)
		);
	}

	/**
	 * Sends a test message.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function test( \WP_REST_Request $request ) {
		$sent = Mailer::send_test( $request['key'] );
		return is_wp_error( $sent ) ? $sent : new \WP_REST_Response( array( 'sent' => true ) );
	}

	/**
	 * Lists stored messages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function entries( \WP_REST_Request $request ): \WP_REST_Response {
		$counts  = Entries::counts();
		$total   = '' === $request['form'] ? array_sum( $counts ) : ( $counts[ $request['form'] ] ?? 0 );
		$entries = Entries::find( $request['form'], self::PER_PAGE, ( $request['page'] - 1 ) * self::PER_PAGE );
		foreach ( $entries as &$entry ) {
			$entry['page'] = $entry['postId'] ? wp_strip_all_tags( get_the_title( $entry['postId'] ) ) : '';
			$entry['date'] = get_date_from_gmt( $entry['created'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
			foreach ( $entry['data'] as $i => $row ) {
				if ( isset( $row['file'] ) ) {
					$entry['data'][ $i ]['url'] = self::admin_post_url(
						'lfst_forms_file',
						array(
							'entry' => $entry['id'],
							'row'   => $i,
						)
					);
					unset( $entry['data'][ $i ]['file'] );
				}
			}
		}
		return new \WP_REST_Response(
			array(
				'entries' => $entries,
				'pages'   => (int) ceil( $total / self::PER_PAGE ),
			)
		);
	}

	/**
	 * Deletes a stored message and its files.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_entry( \WP_REST_Request $request ) {
		$entry = Entries::get( $request['id'] );
		if ( ! $entry || ! Entries::discard( $entry ) ) {
			return new \WP_Error( 'lfst_entry_missing', __( 'That message no longer exists.', 'liteforge-site-tools' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( array( 'deleted' => true ) );
	}

	/**
	 * Address of an admin-post action with its nonce.
	 *
	 * @param string                    $action Action name.
	 * @param array<string, int|string> $args   Extra query arguments.
	 * @return string
	 */
	private static function admin_post_url( string $action, array $args ): string {
		return add_query_arg( array( 'action' => $action, '_wpnonce' => wp_create_nonce( $action ) ) + $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Stops a request from someone who may not manage messages.
	 *
	 * @param string $action Action name.
	 * @return void
	 */
	private static function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to read form messages.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Downloads stored messages as CSV.
	 *
	 * @return void
	 */
	public static function export_csv(): void {
		self::authorize( 'lfst_forms_export' );
		$form = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		// Forms have different fields, so the first pass collects the columns.
		$columns = array();
		self::each_entry(
			$form,
			static function ( array $entry ) use ( &$columns ): void {
				foreach ( $entry['data'] as $row ) {
					$columns[ $row['name'] ] ??= $row['label'];
				}
			}
		);
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="form-messages-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// Excel needs the byte order mark to read UTF-8.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$write = static function ( array $cells ) use ( $out ): void {
			fputcsv( $out, array_map( array( self::class, 'csv_cell' ), $cells ), ',', '"', '' );
		};
		$write( array_merge( array( __( 'Sent (UTC)', 'liteforge-site-tools' ), __( 'Form', 'liteforge-site-tools' ), __( 'Delivered', 'liteforge-site-tools' ) ), array_values( $columns ) ) );
		self::each_entry(
			$form,
			static function ( array $entry ) use ( $columns, $write ): void {
				$values = array_column( $entry['data'], 'value', 'name' );
				$cells  = array( $entry['created'], $entry['formId'], $entry['delivered'] ? __( 'Yes', 'liteforge-site-tools' ) : __( 'No', 'liteforge-site-tools' ) );
				foreach ( array_keys( $columns ) as $name ) {
					$cells[] = $values[ $name ] ?? '';
				}
				$write( $cells );
			}
		);
		exit;
	}

	/**
	 * Runs a callback for every stored message, in batches.
	 *
	 * @param string   $form     Form identifier, or an empty string.
	 * @param callable $callback Receives one entry.
	 * @return void
	 */
	private static function each_entry( string $form, callable $callback ): void {
		$offset = 0;
		do {
			$batch = Entries::find( $form, 500, $offset );
			array_walk( $batch, static fn( array $entry ) => $callback( $entry ) );
			$found   = count( $batch );
			$offset += 500;
		} while ( 500 === $found );
	}

	/**
	 * Stops a spreadsheet from running a cell as a formula.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	public static function csv_cell( string $value ): string {
		return preg_match( '/^[\s\x00-\x1F\'"]*[=+\-@|%\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $value ) ? "'" . $value : $value;
	}

	/**
	 * Downloads a stored file. It is always sent as an attachment so a browser never displays it on this site.
	 *
	 * @return void
	 */
	public static function download_file(): void {
		self::authorize( 'lfst_forms_file' );
		// phpcs:disable WordPress.Security.NonceVerification
		$entry = Entries::get( isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0 );
		$row   = $entry['data'][ isset( $_GET['row'] ) ? absint( $_GET['row'] ) : 0 ] ?? array();
		// phpcs:enable
		$path = Uploads::path( $row['file'] ?? '' );
		if ( '' === $path ) {
			wp_die( esc_html__( 'That file no longer exists.', 'liteforge-site-tools' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $row['value'] ) . '"' );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
