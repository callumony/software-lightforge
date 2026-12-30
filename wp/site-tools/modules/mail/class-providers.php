<?php
/**
 * Mail providers.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Server settings and hints for common providers, taken from their own documentation in December 2026.
 *
 * A preset only fills in the host, port and encryption. Which provider is in use is worked out from the host.
 */
final class Providers {

	/**
	 * Regions with an Amazon SES mail endpoint, from the Amazon SES developer guide.
	 */
	private const SES_REGIONS = array( 'us-east-1', 'us-east-2', 'us-west-1', 'us-west-2', 'ca-central-1', 'eu-central-1', 'eu-north-1', 'eu-west-1', 'eu-west-2', 'eu-west-3', 'ap-northeast-1', 'ap-northeast-2', 'ap-northeast-3', 'ap-south-1', 'ap-southeast-1', 'ap-southeast-2', 'sa-east-1', 'us-gov-east-1', 'us-gov-west-1' );

	/**
	 * Providers.
	 *
	 * Keys: name, hosts (host => label, the first is the default), port, encryption, username and password (what to
	 * enter), note, level (info or warning), url (documentation), spf (domain the provider asks to include), selectors
	 * (usual DKIM selectors) and match (pattern for further hosts).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$ses = array();
		foreach ( self::SES_REGIONS as $region ) {
			$ses[ "email-smtp.{$region}.amazonaws.com" ] = $region;
		}
		$list = array(
			'google'    => array(
				'name'      => __( 'Gmail and Google Workspace', 'liteforge-site-tools' ),
				'hosts'     => array( 'smtp.gmail.com' => 'smtp.gmail.com' ),
				'username'  => __( 'Your full Google email address.', 'liteforge-site-tools' ),
				'password'  => __( 'An app password, not your Google password.', 'liteforge-site-tools' ),
				'note'      => __( 'Google has switched off sign-in with the normal account password. Turn on 2-Step Verification for the account, create an app password and enter that here. App passwords are not available with Advanced Protection or with security keys as the only second step, and an organization can block them. Changing the Google password cancels them. Google Workspace allows 2,000 messages a day this way.', 'liteforge-site-tools' ),
				'level'     => 'warning',
				'url'       => 'https://knowledge.workspace.google.com/admin/gmail/send-email-from-a-printer-scanner-or-app',
				'spf'       => '_spf.google.com',
				'selectors' => array( 'google' ),
			),
			'microsoft' => array(
				'name'      => __( 'Microsoft 365', 'liteforge-site-tools' ),
				'hosts'     => array( 'smtp.office365.com' => 'smtp.office365.com' ),
				'username'  => __( 'The full email address of a licensed mailbox.', 'liteforge-site-tools' ),
				'password'  => __( 'The password of that mailbox.', 'liteforge-site-tools' ),
				'note'      => __( 'Microsoft is switching off sign-in with a user name and password for sending mail. It is already off for many organizations, and from the end of January 2027 Microsoft turns it off for the others step by step. Administrators can exempt up to 50 mailboxes, but only until March 31, 2027. The replacement, OAuth, is not supported here, so choose another provider for a new setup. If you still use it, an administrator must allow “Authenticated SMTP” for the mailbox, and security defaults must be off. The From address must be that mailbox or one it has “Send As” permission for.', 'liteforge-site-tools' ),
				'level'     => 'warning',
				'url'       => 'https://learn.microsoft.com/exchange/clients-and-mobile-in-exchange-online/authenticated-client-smtp-submission',
				'spf'       => 'spf.protection.outlook.com',
				'selectors' => array( 'selector1', 'selector2' ),
			),
			'brevo'     => array(
				'name'       => 'Brevo',
				'hosts'      => array( 'smtp-relay.brevo.com' => 'smtp-relay.brevo.com' ),
				'port'       => 465,
				'encryption' => 'ssl',
				'username'   => __( 'The SMTP login shown in Brevo under SMTP & API. It is not the address you sign in to Brevo with.', 'liteforge-site-tools' ),
				'password'   => __( 'An SMTP key from the same page. An API key does not work.', 'liteforge-site-tools' ),
				'url'        => 'https://developers.brevo.com/docs/smtp-integration',
				'selectors'  => array( 'brevo1', 'brevo2' ),
			),
			'mailgun'   => array(
				'name'     => 'Mailgun',
				'hosts'    => array(
					'smtp.mailgun.org'    => __( 'United States', 'liteforge-site-tools' ),
					'smtp.eu.mailgun.org' => __( 'European Union', 'liteforge-site-tools' ),
				),
				'username' => __( 'The SMTP user of your sending domain, such as postmaster@mg.example.com.', 'liteforge-site-tools' ),
				'password' => __( 'The password of that SMTP user. The API key of your account does not work.', 'liteforge-site-tools' ),
				'note'     => __( 'Choose the region in which you created the sending domain. The other one does not know it.', 'liteforge-site-tools' ),
				'url'      => 'https://documentation.mailgun.com/docs/mailgun/user-manual/sending-messages/send-smtp',
			),
			'sendgrid'  => array(
				'name'      => 'SendGrid',
				'hosts'     => array(
					'smtp.sendgrid.net'    => __( 'Global', 'liteforge-site-tools' ),
					'smtp.eu.sendgrid.net' => __( 'European Union (needs an EU subuser)', 'liteforge-site-tools' ),
				),
				'username'  => __( 'The word apikey, exactly like that, for every account.', 'liteforge-site-tools' ),
				'password'  => __( 'An API key with permission to send mail.', 'liteforge-site-tools' ),
				'url'       => 'https://www.twilio.com/docs/sendgrid/for-developers/sending-email/integrating-with-the-smtp-api',
				'selectors' => array( 's1', 's2' ),
			),
			'ses'       => array(
				'name'     => 'Amazon SES',
				'hosts'    => $ses,
				'username' => __( 'The SMTP user name created in the SES console under SMTP settings.', 'liteforge-site-tools' ),
				'password' => __( 'The SMTP password created with it. An AWS secret access key does not work.', 'liteforge-site-tools' ),
				'note'     => __( 'SMTP credentials work in one region only, so choose the region they were created in. The From address or its domain must be verified in SES. Credentials from SES Mail Manager use another host; enter that by hand.', 'liteforge-site-tools' ),
				'url'      => 'https://docs.aws.amazon.com/ses/latest/dg/smtp-credentials.html',
				'match'    => '/^email-smtp(?:-fips)?\.[a-z0-9-]+\.amazonaws\.com$/D',
			),
			'postmark'  => array(
				'name'     => 'Postmark',
				'hosts'    => array(
					'smtp.postmarkapp.com'            => __( 'Transactional messages', 'liteforge-site-tools' ),
					'smtp-broadcasts.postmarkapp.com' => __( 'Broadcasts', 'liteforge-site-tools' ),
				),
				'username' => __( 'The Server API token, or the access key of an SMTP token.', 'liteforge-site-tools' ),
				'password' => __( 'The same Server API token again, or the secret key of the SMTP token.', 'liteforge-site-tools' ),
				'note'     => __( 'Messages from WordPress are transactional. The From address or its domain must be confirmed in Postmark.', 'liteforge-site-tools' ),
				'url'      => 'https://postmarkapp.com/developer/user-guide/send-email-with-smtp',
			),
			'zoho'      => array(
				'name'     => 'Zoho Mail',
				'hosts'    => array(
					'smtppro.zoho.com' => __( 'Paid plan with your own domain', 'liteforge-site-tools' ),
					'smtp.zoho.com'    => __( 'Personal or free account', 'liteforge-site-tools' ),
				),
				'username' => __( 'Your full Zoho email address.', 'liteforge-site-tools' ),
				'password' => __( 'Your Zoho password, or an application-specific password if two-factor authentication is on.', 'liteforge-site-tools' ),
				'note'     => __( 'Accounts outside the United States data center use another host. Zoho Mail shows the right one under its server configuration settings.', 'liteforge-site-tools' ),
				'url'      => 'https://www.zoho.com/mail/help/zoho-smtp.html',
				'spf'      => 'zohomail.com',
				'match'    => '/^smtp(?:pro)?\.zoho\.[a-z.]{2,8}$/D',
			),
		);
		foreach ( $list as $id => $provider ) {
			$list[ $id ] = $provider + array(
				'port'       => 587,
				'encryption' => 'tls',
				'note'       => '',
				'level'      => 'info',
				'spf'        => '',
				'selectors'  => array(),
				'match'      => '',
			);
		}
		return $list;
	}

	/**
	 * Finds the provider a host belongs to.
	 *
	 * @param string $host Mail server.
	 * @return string Provider identifier, or an empty string.
	 */
	public static function identify( string $host ): string {
		foreach ( self::all() as $id => $provider ) {
			if ( isset( $provider['hosts'][ $host ] ) || ( '' !== $provider['match'] && preg_match( $provider['match'], $host ) ) ) {
				return $id;
			}
		}
		return '';
	}

	/**
	 * Provider details for the settings screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe(): array {
		$out = array();
		foreach ( self::all() as $id => $provider ) {
			$hosts = array();
			foreach ( $provider['hosts'] as $host => $label ) {
				$hosts[] = array(
					'value' => $host,
					'label' => $label,
				);
			}
			$out[] = array(
				'id'    => $id,
				'hosts' => $hosts,
			) + array_intersect_key( $provider, array_flip( array( 'name', 'port', 'encryption', 'username', 'password', 'note', 'level', 'url' ) ) );
		}
		return $out;
	}
}
