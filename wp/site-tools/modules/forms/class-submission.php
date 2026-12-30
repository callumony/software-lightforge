<?php
/**
 * Form submissions.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Receives forms through REST and, without JavaScript, through admin-post.php.
 *
 * Why there is no nonce: a nonce stops another site from using a visitor's login. Sending a form uses no login. The
 * visitor's identity is never read, nothing they own changes, and anyone may send the same message directly, so a
 * forged request gains nothing. A nonce would also break forms on fully cached pages, where it expires before the page
 * does. Instead the request carries a token signed by this site that names the form and the page, requests that a
 * browser marks as coming from another site are refused, and volume is limited per address.
 */
final class Submission {

	public const TOKEN_FIELD    = 'lfst_token';
	public const HONEYPOT_FIELD = 'lfst_website';
	private const RESULT_ARG    = 'lfst_form';

	/**
	 * Outcome of a submission made without JavaScript, for the page being rendered.
	 *
	 * @var array{formId: string, code: string, message: string, errors: array<string, string>, values: array<string, mixed>}|null
	 */
	private static ?array $result = null;

	/**
	 * Registers public routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$token = array(
			self::TOKEN_FIELD => array(
				'type'      => 'string',
				'required'  => true,
				'maxLength' => 2000,
			),
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/submit',
			array(
				'methods'             => 'POST',
				// Public on purpose. See the class description.
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'rest_submit' ),
				'args'                => $token,
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/forms/token',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'rest_token' ),
				'args'                => $token,
			)
		);
	}

	/**
	 * Exchanges the token printed in a page, which may be old because of caching, for a fresh single-use one.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_token( \WP_REST_Request $request ) {
		$data = Token::read( $request[ self::TOKEN_FIELD ] );
		if ( ! $data || ( $data['v'] && $data['expired'] ) ) {
			return new \WP_Error( 'lfst_token', self::expired_message(), array( 'status' => 400 ) );
		}
		return self::no_store(
			new \WP_REST_Response(
				array(
					'token' => Token::issue( $data['f'], $data['p'], $data['t'], (bool) $data['v'], $data['g'], true ),
					'wait'  => Forms_Module::settings()['minSeconds'],
				)
			)
		);
	}

	/**
	 * Handles a submission sent by the script.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_submit( \WP_REST_Request $request ): \WP_REST_Response {
		$result = self::process( $request->get_body_params(), $request->get_file_params() );
		$body   = array(
			'code'    => $result['code'],
			'message' => $result['message'],
		);
		if ( 'sent' === $result['code'] ) {
			$body['redirect'] = $result['redirect'];
		} else {
			$body['errors'] = (object) $result['errors'];
		}
		return self::no_store( new \WP_REST_Response( $body, $result['status'] ) );
	}

	/**
	 * Marks a response as not cacheable.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return \WP_REST_Response
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Handles a submission made without JavaScript, then redirects back to the page.
	 *
	 * @return void
	 */
	public static function handle_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- See the class description.
		$result = self::process( wp_unslash( $_POST ), $_FILES );
		// phpcs:enable
		$form = $result['form'];
		if ( ! $form ) {
			wp_die( esc_html( $result['message'] ), esc_html__( 'Message not sent', 'liteforge-site-tools' ), array( 'response' => (int) $result['status'], 'back_link' => true ) );
		}
		if ( 'sent' === $result['code'] && '' !== $result['redirect'] ) {
			wp_safe_redirect( $result['redirect'], 303 );
			exit;
		}
		$id = bin2hex( random_bytes( 16 ) );
		// Holds what the visitor typed so it can be shown again. It is deleted when the page is displayed.
		set_transient(
			'lfst_form_result_' . $id,
			array(
				'formId'  => $form->id,
				'code'    => $result['code'],
				'message' => $result['message'],
				'errors'  => $result['errors'],
				'values'  => $result['values'],
			),
			10 * MINUTE_IN_SECONDS
		);
		$back = wp_get_referer();
		$back = $back ? $back : ( $form->page_id ? get_permalink( $form->page_id ) : home_url( '/' ) );
		$back = add_query_arg( self::RESULT_ARG, $id, strtok( remove_query_arg( self::RESULT_ARG, $back ), '#' ) );
		wp_safe_redirect( $back . '#' . rawurlencode( $form->dom_id() ), 303 );
		exit;
	}

	/**
	 * Loads the outcome named in the address and stops that page from being cached.
	 *
	 * @return void
	 */
	public static function load_result(): void {
		// phpcs:ignore WordPress.Security.NonceVerification
		$id = isset( $_GET[ self::RESULT_ARG ] ) && is_string( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( $_GET[ self::RESULT_ARG ] ) : '';
		if ( ! preg_match( '/^[0-9a-f]{32}$/', $id ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
		nocache_headers();
		$result = get_transient( 'lfst_form_result_' . $id );
		if ( is_array( $result ) ) {
			self::$result = $result;
			delete_transient( 'lfst_form_result_' . $id );
		}
	}

	/**
	 * Outcome to show in a form, if this request follows a submission of that form.
	 *
	 * @param string $form_id Form identifier.
	 * @return array{code: string, message: string, errors: array<string, string>, values: array<string, mixed>}|null
	 */
	public static function result( string $form_id ): ?array {
		return self::$result && self::$result['formId'] === $form_id ? self::$result : null;
	}

	/**
	 * Checks and delivers a submission.
	 *
	 * @param array<string, mixed> $input Unslashed request values.
	 * @param array<string, mixed> $files Request files.
	 * @return array{code: string, status: int, message: string, redirect: string, errors: array<string, string>, values: array<string, mixed>, form: Definition|null}
	 */
	private static function process( array $input, array $files ): array {
		$token = is_string( $input[ self::TOKEN_FIELD ] ?? null ) ? Token::read( $input[ self::TOKEN_FIELD ] ) : null;
		if ( ! $token ) {
			// PHP drops the whole body when it is larger than post_max_size.
			$too_large = ! $input && absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ?? 0 ) ) > 0;
			return $too_large
				? self::outcome( null, 'lfst_too_large', 413, __( 'The message and its files are too large. Choose smaller files.', 'liteforge-site-tools' ) )
				: self::outcome( null, 'lfst_token', 400, self::expired_message() );
		}
		$private_ok = $token['v'] && ! $token['expired'];
		$form       = Definition::locate( $token['f'], $token['p'], $token['t'], $private_ok, $token['g'] );
		if ( ! $form ) {
			return self::outcome( null, 'lfst_form_missing', 404, __( 'This form is no longer available. Reload the page.', 'liteforge-site-tools' ) );
		}
		if ( self::is_cross_site() ) {
			return self::outcome( $form, 'lfst_origin', 403, __( 'This form can only be sent from its own website.', 'liteforge-site-tools' ) );
		}
		if ( '' !== ( $input[ self::HONEYPOT_FIELD ] ?? '' ) ) {
			return self::outcome( $form, 'lfst_spam', 400, __( 'Your message looked automated, so it was not sent. Leave the hidden website field empty and try again.', 'liteforge-site-tools' ) );
		}

		$settings = Forms_Module::settings();
		$checked  = Validator::validate( $form, $input, $files );
		$values   = $checked['values'];
		if ( $token['expired'] ) {
			return self::outcome( $form, 'lfst_token', 400, self::expired_message(), $values );
		}
		if ( time() - $token['i'] < $settings['minSeconds'] ) {
			return self::outcome( $form, 'lfst_too_fast', 429, __( 'That was very quick. Wait a few seconds, then send the form again.', 'liteforge-site-tools' ), $values );
		}
		if ( $checked['errors'] ) {
			return self::outcome( $form, 'lfst_invalid', 422, __( 'Your message was not sent. Correct the marked fields and try again.', 'liteforge-site-tools' ), $values, $checked['errors'] );
		}
		$links = (int) $settings['linkLimit'];
		if ( Validator::count_links( $form, $values ) > $links ) {
			/* translators: %d: number of links allowed. */
			$text = $links ? sprintf( _n( 'Your message was not sent. Use no more than %d link.', 'Your message was not sent. Use no more than %d links.', $links, 'liteforge-site-tools' ), $links ) : __( 'Your message was not sent. Remove the links from it.', 'liteforge-site-tools' );
			return self::outcome( $form, 'lfst_links', 422, $text, $values );
		}

		$ip      = self::client_ip();
		$minutes = (int) $settings['throttleMinutes'];
		$window  = $minutes * MINUTE_IN_SECONDS;
		if ( Counter::hit( 'throttle|' . $ip . '|' . intdiv( time(), $window ), $window ) > $settings['throttleMax'] ) {
			/* translators: %d: number of minutes. */
			return self::outcome( $form, 'lfst_throttled', 429, sprintf( _n( 'Too many messages from your connection. Try again in %d minute.', 'Too many messages from your connection. Try again in %d minutes.', $minutes, 'liteforge-site-tools' ), $minutes ), $values );
		}
		$claim = Token::claim( $token, $ip . '|' . md5( (string) wp_json_encode( array( $values, array_map( static fn( $f ) => array( $f['name'], $f['size'] ), $checked['files'] ) ) ) ) );
		if ( null === $claim ) {
			return self::outcome( $form, 'lfst_token_used', 409, __( 'This message was already sent. Change it to send another.', 'liteforge-site-tools' ), $values );
		}
		/**
		 * Filters whether a submission is accepted. Connect a spam service here.
		 *
		 * @param true|\WP_Error $ok      Return a WP_Error to refuse. Its message is shown to the visitor.
		 * @param array          $values  Clean values keyed by field name.
		 * @param string         $form_id Form identifier.
		 * @param array          $context Keys: ip, user_agent, referrer.
		 */
		$ok = apply_filters(
			'lfst_form_spam_check',
			true,
			$values,
			$form->id,
			array(
				'ip'         => self::remote_ip(),
				'user_agent' => sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
				'referrer'   => sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) ),
			)
		);
		if ( true !== $ok ) {
			Counter::clear( $claim );
			$message = is_wp_error( $ok ) ? $ok->get_error_message() : '';
			return self::outcome( $form, 'lfst_spam', 400, '' === $message ? __( 'Your message was refused by the spam filter.', 'liteforge-site-tools' ) : $message, $values );
		}
		if ( ! self::deliver( $form, $values, $checked['files'] ) ) {
			Counter::clear( $claim );
			return self::outcome( $form, 'lfst_delivery', 502, $form->error_message(), $values );
		}
		return self::outcome( $form, 'sent', 200, $form->success_message() );
	}

	/**
	 * Stores the message when the form asks for it, then sends it.
	 *
	 * A stored message is kept even when delivery fails, marked as not delivered, so the owner can still read it.
	 *
	 * @param Definition                          $form   Form definition.
	 * @param array<string, string|string[]>      $values Clean values.
	 * @param array<string, array<string, mixed>> $files  Checked files.
	 * @return bool Whether the message was delivered.
	 */
	private static function deliver( Definition $form, array $values, array $files ): bool {
		$rows     = Validator::rows( $form, $values, $files );
		$entry_id = 0;
		if ( $form->attributes['storeEntries'] ) {
			$stored = $rows;
			foreach ( $stored as $i => $row ) {
				if ( 'file' === $row['type'] && isset( $files[ $row['name'] ] ) ) {
					$name = Uploads::store( $files[ $row['name'] ] );
					if ( '' !== $name ) {
						$stored[ $i ]['file']          = $name;
						$files[ $row['name'] ]['path'] = Uploads::path( $name );
					}
				}
			}
			$entry_id = Entries::add( $form->id, $form->page_id, $stored );
		}
		$sent = true === Mailer::deliver( $form, $rows, $files );
		if ( $sent && $entry_id ) {
			Entries::mark_delivered( $entry_id );
		}
		if ( $sent ) {
			/**
			 * Fires after a form message is delivered.
			 *
			 * @param string $form_id  Form identifier.
			 * @param int    $entry_id Stored entry, or 0 when messages are not stored.
			 */
			do_action( 'lfst_form_submitted', $form->id, $entry_id );
		}
		return $sent;
	}

	/**
	 * Builds a result.
	 *
	 * @param Definition|null       $form    Form definition.
	 * @param string                $code    Machine-readable outcome; "sent" on success.
	 * @param int                   $status  HTTP status.
	 * @param string                $message Text for the visitor.
	 * @param array<string, mixed>  $values  Values to show again.
	 * @param array<string, string> $errors  Errors keyed by field name.
	 * @return array{code: string, status: int, message: string, redirect: string, errors: array<string, string>, values: array<string, mixed>, form: Definition|null}
	 */
	private static function outcome( ?Definition $form, string $code, int $status, string $message, array $values = array(), array $errors = array() ): array {
		return array(
			'code'     => $code,
			'status'   => $status,
			'message'  => $message,
			'redirect' => 'sent' === $code ? $form->redirect() : '',
			'errors'   => $errors,
			'values'   => $values,
			'form'     => $form,
		);
	}

	/**
	 * Text for a missing, altered or expired token.
	 *
	 * @return string
	 */
	private static function expired_message(): string {
		return __( 'This form has expired. Reload the page and send it again.', 'liteforge-site-tools' );
	}

	/**
	 * Whether a browser says the request comes from another site.
	 *
	 * @return bool
	 */
	private static function is_cross_site(): bool {
		$origin = wp_parse_url( sanitize_url( wp_unslash( $_SERVER['HTTP_ORIGIN'] ?? '' ) ), PHP_URL_HOST );
		if ( ! $origin ) {
			return false;
		}
		$own = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ), wp_parse_url( 'http://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ), PHP_URL_HOST ) );
		return ! in_array( strtolower( $origin ), array_map( 'strtolower', array_filter( $own ) ), true );
	}

	/**
	 * Address of the connection.
	 *
	 * @return string
	 */
	private static function remote_ip(): string {
		/**
		 * Filters the visitor's network address. Sites behind a proxy or CDN must return the address the proxy reports,
		 * or all visitors share one sending limit.
		 *
		 * @param string $ip Address of the connection.
		 */
		return (string) apply_filters( 'lfst_form_client_ip', sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
	}

	/**
	 * Address used for counting. IPv6 is cut to the /64 network, because one visitor controls a whole /64.
	 *
	 * @return string
	 */
	private static function client_ip(): string {
		$ip     = self::remote_ip();
		$packed = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $ip ) : false;
		return false === $packed ? $ip : bin2hex( substr( $packed, 0, 8 ) );
	}
}
