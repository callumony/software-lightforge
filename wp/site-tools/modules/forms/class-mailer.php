<?php
/**
 * Delivery.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Sends messages to the recipients configured in settings.
 */
final class Mailer {

	private const FAILURE_OPTION = 'lfst_forms_last_failure';

	/**
	 * Looks up a recipient.
	 *
	 * @param string $key Recipient key, or "default" for an entry with that key or else the first one.
	 * @return array{key: string, label: string, email: string}|null
	 */
	public static function recipient( string $key ): ?array {
		$list = Forms_Module::settings()['recipients'];
		foreach ( $list as $recipient ) {
			if ( $recipient['key'] === $key ) {
				return $recipient;
			}
		}
		return 'default' === $key ? ( $list[0] ?? null ) : null;
	}

	/**
	 * Delivers a message.
	 *
	 * Header injection is not possible: the recipient comes from settings, the subject from the saved block, and the
	 * only visitor value in a header is an address that passed is_email(), which allows no spaces or line breaks.
	 *
	 * @param Definition                          $form   Form definition.
	 * @param array<int, array<string, mixed>>    $rows   Answers, see Validator::rows().
	 * @param array<string, array<string, mixed>> $files  Files with "name" and "path".
	 * @return true|\WP_Error
	 */
	public static function deliver( Definition $form, array $rows, array $files ) {
		$recipient = self::recipient( $form->attributes['recipient'] );
		$reply_to  = '';
		foreach ( $rows as $row ) {
			if ( 'email' === $row['type'] && is_email( $row['value'] ) ) {
				$reply_to = $row['value'];
				break;
			}
		}
		$subject = sanitize_text_field( $form->attributes['subject'] );
		if ( '' === $subject ) {
			/* translators: %s: site name. */
			$subject = sprintf( __( 'New message from %s', 'liteforge-site-tools' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		}
		$attachments = array();
		foreach ( $files as $file ) {
			// Two fields may carry files with the same name.
			$name                 = isset( $attachments[ $file['name'] ] ) ? ( count( $attachments ) + 1 ) . '-' . $file['name'] : $file['name'];
			$attachments[ $name ] = $file['path'];
		}
		$message = array(
			'to'          => $recipient['email'] ?? '',
			'subject'     => sanitize_text_field( $subject ),
			'body'        => self::body( $form, $rows ),
			'replyTo'     => $reply_to,
			'attachments' => $attachments,
			'rows'        => $rows,
		);
		/**
		 * Lets another service deliver a form message instead of wp_mail().
		 *
		 * @param true|\WP_Error|null $result  Null to use wp_mail(), true when delivered, or an error.
		 * @param array               $message Keys: to, subject, body, replyTo, attachments (name => path), rows.
		 * @param string              $form_id Form identifier.
		 */
		$result = apply_filters( 'lfst_form_deliver', null, $message, $form->id );
		if ( null === $result ) {
			$result = $recipient
				? self::send( $message )
				: new \WP_Error( 'lfst_no_recipient', __( 'No recipient is configured for this form.', 'liteforge-site-tools' ) );
		} elseif ( true !== $result && ! is_wp_error( $result ) ) {
			$result = new \WP_Error( 'lfst_delivery', __( 'The delivery service did not confirm the message.', 'liteforge-site-tools' ) );
		}
		self::record( $form->id, $result );
		return $result;
	}

	/**
	 * Sends a test message.
	 *
	 * @param string $key Recipient key.
	 * @return true|\WP_Error
	 */
	public static function send_test( string $key ) {
		$recipient = self::recipient( $key );
		if ( ! $recipient ) {
			return new \WP_Error( 'lfst_no_recipient', __( 'Add a recipient and save before sending a test.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
		}
		return self::send(
			array(
				'to'          => $recipient['email'],
				/* translators: %s: site name. */
				'subject'     => sanitize_text_field( sprintf( __( 'Test message from %s', 'liteforge-site-tools' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ),
				/* translators: %s: site address. */
				'body'        => sprintf( __( 'Forms on %s can send email to this address.', 'liteforge-site-tools' ), home_url( '/' ) ),
				'replyTo'     => '',
				'attachments' => array(),
			)
		);
	}

	/**
	 * Hands a message to wp_mail().
	 *
	 * @param array<string, mixed> $message Message parts.
	 * @return true|\WP_Error
	 */
	private static function send( array $message ) {
		$reason  = '';
		$capture = static function ( \WP_Error $error ) use ( &$reason ): void {
			$reason = $error->get_error_message();
		};
		add_action( 'wp_mail_failed', $capture );
		$sent = wp_mail( $message['to'], $message['subject'], $message['body'], '' === $message['replyTo'] ? array() : array( 'Reply-To: ' . $message['replyTo'] ), $message['attachments'] );
		remove_action( 'wp_mail_failed', $capture );
		return true === $sent ? true : new \WP_Error( 'lfst_mail_failed', '' === $reason ? __( 'WordPress could not send the email. Check the mail settings of your server.', 'liteforge-site-tools' ) : $reason, array( 'status' => 502 ) );
	}

	/**
	 * Remembers the latest failure so the settings screen can show it. Success clears it.
	 *
	 * @param string         $form_id Form identifier.
	 * @param true|\WP_Error $result  Delivery result.
	 * @return void
	 */
	private static function record( string $form_id, $result ): void {
		if ( true === $result ) {
			delete_option( self::FAILURE_OPTION );
			return;
		}
		update_option(
			self::FAILURE_OPTION,
			array(
				'time'   => time(),
				'formId' => $form_id,
				'reason' => $result->get_error_message(),
			),
			false
		);
	}

	/**
	 * Latest delivery failure since the last success.
	 *
	 * @return array{time: int, formId: string, reason: string}|null
	 */
	public static function last_failure(): ?array {
		$failure = get_option( self::FAILURE_OPTION );
		return is_array( $failure ) ? $failure : null;
	}

	/**
	 * Plain-text message body.
	 *
	 * @param Definition                       $form Form definition.
	 * @param array<int, array<string, mixed>> $rows Answers.
	 * @return string
	 */
	private static function body( Definition $form, array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			// Indented so a long answer cannot imitate another field.
			$lines[] = str_contains( $row['value'], "\n" ) ? $row['label'] . ":\n  " . str_replace( "\n", "\n  ", $row['value'] ) : $row['label'] . ': ' . $row['value'];
		}
		$page = $form->page_id ? get_permalink( $form->page_id ) : home_url( '/' );
		/* translators: %s: page address. */
		return implode( "\n\n", $lines ) . "\n\n-- \n" . sprintf( __( 'Sent from %s', 'liteforge-site-tools' ), $page );
	}
}
