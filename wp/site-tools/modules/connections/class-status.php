<?php
/**
 * What the settings screen shows.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Describes every connection and how the site uses it. Never contains a key.
 */
final class Status {

	/**
	 * Everything for the screen.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		Queue::resume();
		$names = array_map( static fn( array $s ) => $s['name'], Catalog::services() );
		$forms = Submissions::forms();
		return array(
			'tags'         => self::tags(),
			'verification' => self::verification(),
			'services'     => self::services( $forms ),
			'unavailable'  => Catalog::unavailable(),
			'gtm'          => Front::has_gtm(),
			'blocker'      => Front::tags() ? Front::blocker() : '',
			'weakSalts'    => Vault::has_weak_salts(),
			'forms'        => $forms,
			'formsOn'      => Plugin::is_enabled( 'forms' ),
			'trashOn'      => Plugin::is_enabled( 'trash' ),
			'log'          => array_map(
				static fn( array $entry ) => array(
					'time' => self::date( $entry['time'] ),
					'name' => $names[ $entry['service'] ] ?? $entry['service'],
					'text' => self::problem( $entry['code'], $entry['status'], $entry['detail'] ) . ' ' . ( $entry['again'] ? __( 'Another attempt follows.', 'liteforge-site-tools' ) : __( 'The message was not delivered.', 'liteforge-site-tools' ) ),
				),
				Queue::entries()
			),
		);
	}

	/**
	 * Date and time in the site's format.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	private static function date( int $time ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * Card with the parts all cards share.
	 *
	 * @param string               $id     Card identifier.
	 * @param array<string, mixed> $info   Catalog entry.
	 * @param string               $state  Either on, off or problem.
	 * @param string               $status Status text.
	 * @param string[]             $usage  How the site uses it.
	 * @return array<string, mixed>
	 */
	private static function card( string $id, array $info, string $state, string $status, array $usage ): array {
		// Patterns are PHP syntax and of no use in the browser.
		unset( $info['pattern'], $info['find'], $info['target']['pattern'] );
		return array(
			'id'     => $id,
			'state'  => $state,
			'status' => $status,
			'usage'  => $usage,
		) + $info;
	}

	/**
	 * Cards for browser tags.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function tags(): array {
		$settings = Connections::settings();
		$gtm      = Front::has_gtm();
		$blocker  = Front::blocker();
		$events   = array_count_values( array_column( $settings['events'], 'platform' ) );
		$cards    = array();
		foreach ( Catalog::tags() as $platform => $info ) {
			$tag   = $settings['tags'][ $platform ];
			$usage = array();
			if ( '' === $tag['id'] ) {
				$state  = 'off';
				$status = __( 'Not connected', 'liteforge-site-tools' );
			} elseif ( ! Catalog::is_tag( $platform, $tag['id'] ) ) {
				$state  = 'problem';
				$status = __( 'The saved ID is not valid. Enter it again.', 'liteforge-site-tools' );
			} elseif ( 'gtm' === $tag['via'] ) {
				$state   = $gtm ? 'on' : 'problem';
				$status  = $gtm ? __( 'Left to Google Tag Manager', 'liteforge-site-tools' ) : __( 'Not loading: it is left to Google Tag Manager, but no container loads.', 'liteforge-site-tools' );
				$usage[] = __( 'This site does not load the tag. Add it and its conversions inside your container.', 'liteforge-site-tools' );
			} elseif ( '' !== $blocker ) {
				$state  = 'problem';
				$status = $blocker;
			} else {
				$state   = $gtm && '' === $tag['via'] ? 'problem' : 'on';
				$status  = 'on' === $state ? __( 'Connected', 'liteforge-site-tools' ) : __( 'Connected. Google Tag Manager is also active, so choose below which of the two loads this tag.', 'liteforge-site-tools' );
				$usage[] = 'analytics' === $info['category']
					? __( 'Loads on every page after the visitor allows analytics.', 'liteforge-site-tools' )
					: __( 'Loads on every page after the visitor allows marketing.', 'liteforge-site-tools' );
				$count   = $events[ $platform ] ?? 0;
				/* translators: %d: number of conversion events. */
				$usage[] = $count ? sprintf( _n( 'Receives %d conversion event.', 'Receives %d conversion events.', $count, 'liteforge-site-tools' ), $count ) : __( 'Receives page views only. No conversion event is set up.', 'liteforge-site-tools' );
			}
			$cards[] = self::card( $platform, $info, $state, $status, $usage );
		}
		return $cards;
	}

	/**
	 * Cards for site ownership.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function verification(): array {
		$active = Front::verifications();
		$cards  = array();
		foreach ( Catalog::verifications() as $service => $info ) {
			$on      = isset( $active[ $service ] );
			$cards[] = self::card(
				'verify-' . $service,
				$info,
				$on ? 'on' : 'off',
				$on ? __( 'Tag saved', 'liteforge-site-tools' ) : __( 'No tag saved', 'liteforge-site-tools' ),
				$on ? array( __( 'Printed on the home page, unless something else already prints the same tag. Keep it there: most services check again later.', 'liteforge-site-tools' ) ) : array()
			);
		}
		return $cards;
	}

	/**
	 * Cards for services with a key.
	 *
	 * @param array<int, array<string, mixed>> $on_site Forms from Submissions::forms().
	 * @return array<int, array<string, mixed>>
	 */
	private static function services( array $on_site ): array {
		$settings = Connections::settings();
		$summary  = Queue::summary();
		$titles   = array_column( $on_site, 'title', 'id' );
		$cards    = array();
		foreach ( Catalog::services() as $service => $info ) {
			$key   = credential_status( $service );
			$forms = array_values( array_filter( $settings['forms'], static fn( array $m ) => $m['service'] === $service ) );
			$setup = self::missing_setup( $service, $settings, count( $forms ) );
			$usage = array();
			if ( 'google' === $service && 'constant' === $key['state'] ) {
				$key['note'] = Google::account();
			}
			if ( 'none' === $key['state'] ) {
				$state  = 'off';
				$status = __( 'Not connected', 'liteforge-site-tools' );
			} elseif ( 'locked' === $key['state'] ) {
				$state  = 'problem';
				$status = __( 'The security keys in wp-config.php changed, so the saved key can no longer be read. Enter it again.', 'liteforge-site-tools' );
			} else {
				$state  = '' === $setup ? 'on' : 'problem';
				$status = '' === $setup ? __( 'Connected', 'liteforge-site-tools' ) : $setup;
			}
			foreach ( 'off' === $state ? array() : $forms as $mapping ) {
				$title = $titles[ $mapping['form'] ] ?? '';
				$usage[] = Submissions::EVERYONE === $mapping['consent']
					/* translators: %s: form name. */
					? sprintf( __( 'Receives every message of the form %s.', 'liteforge-site-tools' ), '' === $title ? $mapping['form'] : "{$title} ({$mapping['form']})" )
					/* translators: %s: form name. */
					: sprintf( __( 'Receives messages of the form %s when the consent box is ticked.', 'liteforge-site-tools' ), '' === $title ? $mapping['form'] : "{$title} ({$mapping['form']})" );
			}
			if ( ! empty( $summary[ $service ]['last'] ) ) {
				/* translators: %s: date and time. */
				$usage[] = sprintf( __( 'Last delivery: %s.', 'liteforge-site-tools' ), self::date( $summary[ $service ]['last'] ) );
			}
			$waiting = (int) ( $summary[ $service ]['waiting'] ?? 0 );
			if ( $waiting ) {
				/* translators: %d: number of messages. */
				$usage[] = sprintf( _n( '%d message is waiting.', '%d messages are waiting.', $waiting, 'liteforge-site-tools' ), $waiting );
			}
			$card        = self::card( $service, $info, $state, $status, $usage );
			$card['key'] = $info['key'] + $key;
			$cards[]     = $card;
		}
		return $cards;
	}

	/**
	 * Says what is still needed before a service does anything.
	 *
	 * @param string               $service  Service identifier.
	 * @param array<string, mixed> $settings Settings.
	 * @param int                  $forms    Number of forms mapped to the service.
	 * @return string Empty when nothing is missing.
	 */
	private static function missing_setup( string $service, array $settings, int $forms ): string {
		if ( 'google' === $service ) {
			return '' === $settings['google']['site'] && '' === $settings['google']['property'] ? __( 'The key is saved. Press Test, then choose a property.', 'liteforge-site-tools' ) : '';
		}
		if ( 'webhook' === $service && '' === $settings['webhook']['url'] ) {
			return __( 'The secret is saved. Enter the webhook address.', 'liteforge-site-tools' );
		}
		if ( ( 'mailchimp' === $service && '' === $settings['mailchimp']['list'] ) || ( 'brevo' === $service && ! $settings['brevo']['list'] ) ) {
			return __( 'The key is saved. Press Test, then choose a list.', 'liteforge-site-tools' );
		}
		if ( ! Plugin::is_enabled( 'forms' ) ) {
			return __( 'The Forms feature is off, so there is nothing to send.', 'liteforge-site-tools' );
		}
		return $forms ? '' : __( 'The key is saved, but no form is connected yet.', 'liteforge-site-tools' );
	}

	/**
	 * Explains an outcome code.
	 *
	 * @param string $code   Outcome code.
	 * @param int    $status HTTP status, or 0.
	 * @param string $detail Reason named by the service.
	 * @return string
	 */
	public static function problem( string $code, int $status = 0, string $detail = '' ): string {
		$texts = array(
			'no-key'      => __( 'There is no usable key. Enter it again.', 'liteforge-site-tools' ),
			'setup'       => __( 'The setup is not complete. Choose a list or address.', 'liteforge-site-tools' ),
			'network'     => __( 'The service could not be reached from this server.', 'liteforge-site-tools' ),
			'private'     => __( 'The address is not allowed or points to a private network.', 'liteforge-site-tools' ),
			'refused'     => __( 'The service refused the key or its permissions. Check the key and its scopes.', 'liteforge-site-tools' ),
			'missing'     => __( 'The list or address does not exist there.', 'liteforge-site-tools' ),
			'busy'        => __( 'The service is busy or has a fault.', 'liteforge-site-tools' ),
			'redirect'    => __( 'The address redirects. Enter the final address, because redirects are not followed.', 'liteforge-site-tools' ),
			'rejected'    => __( 'The service did not accept the data. Check the field names.', 'liteforge-site-tools' ),
			'full'        => __( 'Too many messages are waiting, so this one was not added.', 'liteforge-site-tools' ),
			'storage'     => __( 'The message could not be stored in the database.', 'liteforge-site-tools' ),
			'expired'     => __( 'The message waited for more than two days. Check that scheduled tasks run on this site.', 'liteforge-site-tools' ),
			'unreadable'  => __( 'The security keys in wp-config.php changed while the message was waiting.', 'liteforge-site-tools' ),
			'interrupted' => __( 'The server stopped during every attempt.', 'liteforge-site-tools' ),
		);
		$text  = $texts[ $code ] ?? __( 'Something went wrong on this site. Check the PHP error log.', 'liteforge-site-tools' );
		$extra = array_filter( array( $status ? "HTTP {$status}" : '', $detail ) );
		return $extra ? $text . ' (' . implode( ', ', $extra ) . ')' : $text;
	}
}
