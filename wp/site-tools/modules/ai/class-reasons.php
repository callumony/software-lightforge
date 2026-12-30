<?php
/**
 * Reasons a request can fail, and their messages.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Turns answers of providers into one of a fixed list of reasons.
 *
 * The provider's own message is never passed on: it can repeat part of the key or of the text that was sent.
 */
final class Reasons {

	/** Codes that mean the provider's safety rules stopped the request or the answer. */
	private const REFUSED = array( 'refusal', 'safety', 'recitation', 'language', 'prohibited_content', 'spii', 'blocklist', 'content_blocked', 'content_filter', 'content_policy_violation', 'misalignment_policy_violation', 'image_safety', 'image_prohibited_content' );

	/** Codes that mean the request is longer than the model can read. 3059 is Mistral's. */
	private const TOO_LONG = array( 'context_length_exceeded', 'request_too_large', '3059' );

	/** Codes that mean the model does not exist or is not in the owner's plan. 1500 is Mistral's. */
	private const NO_MODEL = array( 'model_not_found', 'not_found_error', '1500' );

	/** Codes that mean the key is wrong. */
	private const BAD_KEY = array( 'authentication_error', 'authentication', 'invalid_api_key', 'api_key_invalid', 'unauthenticated' );

	/** Codes that mean the provider has no capacity now. */
	private const BUSY = array( 'overloaded_error', 'server_is_overloaded', 'service_unavailable', 'service_unavailable_error', 'unavailable' );

	/**
	 * Finds the reason behind an error answer.
	 *
	 * @param int                  $status    HTTP status, or 0 when the error came with a successful status.
	 * @param array<string, mixed> $data      Decoded answer.
	 * @param bool                 $had_image Whether the request held an image.
	 * @return string Reason, see message().
	 */
	public static function of( int $status, array $data, bool $had_image = false ): string {
		$error = is_array( $data['error'] ?? null ) ? $data['error'] : array();
		$found = array( $error['code'] ?? '', $error['type'] ?? '', $error['status'] ?? '', $error['details']['error_code'] ?? '', $error['metadata']['error_type'] ?? '', $error['metadata']['limit_source'] ?? '', $data['code'] ?? '', $data['type'] ?? '' );
		foreach ( is_array( $error['details'] ?? null ) ? $error['details'] : array() as $detail ) {
			$found[] = is_array( $detail ) ? $detail['reason'] ?? '' : '';
		}
		$codes = array();
		foreach ( $found as $code ) {
			if ( is_scalar( $code ) && '' !== (string) $code ) {
				$codes[] = strtolower( (string) $code );
			}
		}
		// Some services answer 200 and put the status in the body.
		if ( ! $status && is_int( $error['code'] ?? null ) ) {
			$status = $error['code'];
		}
		if ( array_intersect( $codes, self::REFUSED ) ) {
			return 'refused';
		}
		if ( 401 === $status || array_intersect( $codes, self::BAD_KEY ) ) {
			return 'key';
		}
		if ( 402 === $status || preg_grep( '/credit|quota|billing|spend_limit|payment|budget|key_limit|usage_limit|failed_precondition/', $codes ) ) {
			return 'credit';
		}
		if ( 413 === $status || array_intersect( $codes, self::TOO_LONG ) ) {
			return 'too_long';
		}
		if ( 429 === $status ) {
			return 'rate';
		}
		if ( in_array( $status, array( 503, 529 ), true ) || array_intersect( $codes, self::BUSY ) ) {
			return 'busy';
		}
		if ( in_array( $status, array( 408, 504 ), true ) ) {
			return 'timeout';
		}
		if ( array_intersect( $codes, self::NO_MODEL ) ) {
			return 'model';
		}
		if ( $had_image && in_array( $status, array( 400, 404, 415, 422 ), true ) ) {
			return 'image';
		}
		if ( 404 === $status ) {
			return 'model';
		}
		if ( 403 === $status ) {
			return 'denied';
		}
		if ( $status >= 300 && $status < 400 ) {
			return 'moved';
		}
		return $status >= 400 && $status < 500 ? 'rejected' : 'down';
	}

	/**
	 * Builds the error for a reason.
	 *
	 * @param string $reason   Reason.
	 * @param string $provider Provider name.
	 * @param int    $wait     Seconds the provider asked to wait, or 0.
	 * @return \WP_Error Code lfst_ai_<reason>.
	 */
	public static function error( string $reason, string $provider = '', int $wait = 0 ): \WP_Error {
		$status = array(
			'role'      => 403,
			'limit'     => 429,
			'rate'      => 429,
			'off'       => 409,
			'setup'     => 409,
			'prevented' => 409,
			'address'   => 400,
			'file'      => 400,
			'question'  => 400,
		)[ $reason ] ?? 502;
		return new \WP_Error(
			'lfst_ai_' . $reason,
			self::message( $reason, $provider, $wait ),
			array(
				'status'      => $status,
				'retry_after' => $wait,
			)
		);
	}

	/**
	 * Message for a reason. Each says what to do next.
	 *
	 * @param string $reason   Reason.
	 * @param string $provider Provider name.
	 * @param int    $wait     Seconds to wait, or 0.
	 * @return string
	 */
	private static function message( string $reason, string $provider, int $wait ): string {
		switch ( $reason ) {
			case 'role':
				return __( 'Your role may not use writing help. An administrator can change this in the writing help settings.', 'liteforge-site-tools' );
			case 'limit':
				return __( 'This site has reached its monthly limit for writing help. It starts again next month, or an administrator can raise the limit.', 'liteforge-site-tools' );
			case 'off':
				return __( 'Writing help is switched off.', 'liteforge-site-tools' );
			case 'setup':
				return __( 'Writing help is not set up. An administrator needs to choose a provider, save a key and choose a model.', 'liteforge-site-tools' );
			case 'prevented':
				return __( 'WordPress or another plugin has switched off AI features on this site, so nothing was sent.', 'liteforge-site-tools' );
			case 'question':
				return __( 'There is no text to work on.', 'liteforge-site-tools' );
			case 'file':
				return __( 'This image cannot be sent. Use a JPEG, PNG, GIF or WebP image from the media library that is smaller than 4 MB.', 'liteforge-site-tools' );
			case 'address':
				return __( 'The address of the AI service leads to a private network or was not found, so nothing was sent. Check it in the writing help settings.', 'liteforge-site-tools' );
			case 'no_curl':
				return __( 'Your own AI address needs the PHP curl extension. Ask your host to turn it on.', 'liteforge-site-tools' );
			case 'key':
				/* translators: %s: provider name. */
				return sprintf( __( '%s did not accept the key. Copy it again from your account there, or create a new one.', 'liteforge-site-tools' ), $provider );
			case 'credit':
				/* translators: %s: provider name. */
				return sprintf( __( 'Your account at %s has no credit left or has reached a spending or usage limit. Check the billing page there.', 'liteforge-site-tools' ), $provider );
			case 'denied':
				/* translators: %s: provider name. */
				return sprintf( __( '%s does not allow this key to use the service or the chosen model. Check the permissions of the key and whether the service is available in your country.', 'liteforge-site-tools' ), $provider );
			case 'rate':
				return $wait
					/* translators: 1: provider name, 2: number of seconds. */
					? sprintf( _n( '%1$s is getting too many requests from your account. Try again in %2$d second.', '%1$s is getting too many requests from your account. Try again in %2$d seconds.', $wait, 'liteforge-site-tools' ), $provider, $wait )
					/* translators: %s: provider name. */
					: sprintf( __( '%s is getting too many requests from your account. Wait a minute and try again.', 'liteforge-site-tools' ), $provider );
			case 'busy':
				/* translators: %s: provider name. */
				return sprintf( __( '%s is overloaded at the moment. This is not a problem with your site. Try again in a few minutes.', 'liteforge-site-tools' ), $provider );
			case 'timeout':
				/* translators: %s: provider name. */
				return sprintf( __( '%s took too long to answer. Try again, or use a shorter text or a faster model. The provider may still charge for this request.', 'liteforge-site-tools' ), $provider );
			case 'unreachable':
				/* translators: %s: provider name. */
				return sprintf( __( 'This site could not connect to %s. Try again. If it keeps happening, ask your host whether outgoing connections are blocked.', 'liteforge-site-tools' ), $provider );
			case 'refused':
				/* translators: %s: provider name. */
				return sprintf( __( '%s declined this request because of its own rules on content. Change the text and try again.', 'liteforge-site-tools' ), $provider );
			case 'cut':
				return __( 'The answer was cut off because it reached the token limit, so it is not shown. Use a shorter text, or ask an administrator to raise the limit. Models that think before they answer need a higher limit.', 'liteforge-site-tools' );
			case 'too_long':
				return __( 'The text is too long for the chosen model. Use a shorter text or choose another model.', 'liteforge-site-tools' );
			case 'model':
				/* translators: %s: provider name. */
				return sprintf( __( '%s does not offer the chosen model to your account. An administrator can load the list of models again and choose another one.', 'liteforge-site-tools' ), $provider );
			case 'image':
				return __( 'The chosen model did not accept the image. Choose a model that can read images in the writing help settings.', 'liteforge-site-tools' );
			case 'moved':
				/* translators: %s: provider name. */
				return sprintf( __( '%s sent this site to another address, which is not followed because the key would go there too. Check the address in the writing help settings.', 'liteforge-site-tools' ), $provider );
			case 'too_big':
				/* translators: %s: provider name. */
				return sprintf( __( 'The answer from %s was too large and was thrown away.', 'liteforge-site-tools' ), $provider );
			case 'unreadable':
				/* translators: %s: provider name. */
				return sprintf( __( '%s sent an answer that could not be used. Try again, or choose another model.', 'liteforge-site-tools' ), $provider );
			case 'rejected':
				/* translators: %s: provider name. */
				return sprintf( __( '%s did not accept the request. The chosen model may not be made for writing text, or the token limit may be too high for it.', 'liteforge-site-tools' ), $provider );
			default:
				/* translators: %s: provider name. */
				return sprintf( __( '%s has a problem at the moment. Try again later.', 'liteforge-site-tools' ), $provider );
		}
	}
}
