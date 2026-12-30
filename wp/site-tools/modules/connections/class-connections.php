<?php
/**
 * Module definition.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the site to analytics, advertising, search and contact services.
 */
final class Connections implements Module {

	/**
	 * What can count as a conversion.
	 */
	public const TRIGGERS = array( 'form', 'phone', 'email', 'download', 'class' );

	/**
	 * Adds the settings check. It runs even while the module is off, because its settings can still be saved then.
	 */
	public function __construct() {
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize' ), 10, 2 );
	}

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'connections';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Connections', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Connects the site to analytics, ads, search and contact services such as Google, Meta and HubSpot.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema. Keys and passwords are not part of it. They are stored encrypted, see Vault.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$string = static fn( int $max = 200 ) => array(
			'type'      => 'string',
			'default'   => '',
			'maxLength' => $max,
		);
		$bool   = static fn( bool $value ) => array(
			'type'    => 'boolean',
			'default' => $value,
		);
		$id     = array(
			'type'    => 'integer',
			'default' => 0,
			'minimum' => 0,
		);
		$object = static function ( array $properties ): array {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'hidden'               => true,
				'properties'           => $properties,
				'default'              => array_map( static fn( array $p ) => $p['default'], $properties ),
			);
		};
		$list   = static fn( array $properties, int $max ) => array(
			'type'     => 'array',
			'hidden'   => true,
			'default'  => array(),
			'maxItems' => $max,
			'items'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => $properties,
			),
		);
		$needed = static fn( array $more ) => array(
			'type'      => 'string',
			'required'  => true,
			'maxLength' => 200,
		) + $more;
		$tags   = array_keys( Catalog::tags() );
		$tag    = $object(
			array(
				// Long enough for a whole snippet.
				'id'  => $string( 5000 ),
				'via' => array(
					'type'    => 'string',
					'enum'    => array( '', 'site', 'gtm' ),
					'default' => '',
				),
			)
		);
		$tokens = array(
			'type'     => 'array',
			'items'    => $string( 1000 ),
			'maxItems' => 5,
			'default'  => array(),
		);
		$fields = $list(
			array(
				'field'  => $needed( array() ),
				'target' => $needed( array() ),
			),
			50
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'tags'         => $object( array_fill_keys( $tags, $tag ) ),
				'events'       => $list(
					array(
						'platform' => $needed( array( 'enum' => $tags ) ),
						'trigger'  => $needed( array( 'enum' => self::TRIGGERS ) ),
						'match'    => $string( 100 ),
						'target'   => $needed( array() ),
					),
					100
				),
				'verification' => $object( array_fill_keys( array_keys( Catalog::verifications() ), $tokens ) ),
				'forms'        => $list(
					array(
						'service' => $needed( array( 'enum' => Services::RECEIVERS ) ),
						'form'    => $needed( array() ),
						'consent' => $string( 200 ),
						'fields'  => $fields,
					),
					50
				),
				'hubspot'      => $object( array( 'update_existing' => $bool( true ) ) ),
				'mailchimp'    => $object(
					array(
						'list'          => $string( 40 ),
						'double_opt_in' => $bool( true ),
					)
				),
				'brevo'        => $object(
					array(
						'list'          => $id,
						'double_opt_in' => $bool( false ),
						'template'      => $id,
						'redirect'      => $string( 500 ),
					)
				),
				'webhook'      => $object( array( 'url' => $string( 2000 ) ) ),
				'google'       => $object(
					array(
						'site'     => $string( 500 ),
						'property' => $string( 20 ),
					)
				),
			),
		);
	}

	/**
	 * Settings with every nested key present.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		$module   = Plugin::module( 'connections' );
		$settings = Settings::get( $module );
		foreach ( $module->schema()['properties'] as $key => $property ) {
			if ( 'object' === $property['type'] ) {
				$settings[ $key ] = array_replace_recursive( $property['default'], (array) $settings[ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * Adds the module's hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'lfst_consent_services', array( Front::class, 'consent_services' ) );
		add_action( 'wp_head', array( Front::class, 'print_defaults' ), -999 );
		add_action( 'wp_enqueue_scripts', array( Front::class, 'enqueue' ), 30 );
		add_action( 'wp', array( Front::class, 'capture_head' ) );
		add_filter( 'lfst_form_spam_check', array( Submissions::class, 'remember' ), PHP_INT_MAX, 3 );
		add_action( 'lfst_form_submitted', array( Submissions::class, 'submitted' ) );
		add_action( Queue::CRON, array( Queue::class, 'run' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
		add_action( 'lfst_settings_saved', array( $this, 'saved' ) );
		add_filter( 'lfst_trash_types', array( $this, 'trash_type' ) );
		add_filter( 'lfst_restore_record', array( Rest::class, 'restore' ), 10, 4 );
	}

	/**
	 * Continues with messages that were waiting when the feature was last active.
	 *
	 * @return void
	 */
	public function activate(): void {
		Queue::resume();
	}

	/**
	 * Clears the delivery event. Waiting messages stay for up to two days and are then deleted unsent.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( Queue::CRON );
	}

	/**
	 * Names this module's records in the trash.
	 *
	 * @param array<string, array<string, string>> $types Known types.
	 * @return array<string, array<string, string>>
	 */
	public function trash_type( $types ) {
		$types                    = is_array( $types ) ? $types : array();
		$types['lfst_connection'] = array( 'label' => __( 'Connection', 'liteforge-site-tools' ) );
		return $types;
	}

	/**
	 * Drops figures that belong to the previous settings.
	 *
	 * @param string $id Module that was saved.
	 * @return void
	 */
	public function saved( $id ): void {
		if ( 'connections' === $id ) {
			Google::forget();
		}
	}

	/**
	 * Suggests text for the site's privacy policy when form messages go to another service.
	 *
	 * @return void
	 */
	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$services = Catalog::services();
		$names    = array();
		foreach ( self::settings()['forms'] as $mapping ) {
			$names[ $mapping['service'] ] = $services[ $mapping['service'] ]['name'];
		}
		if ( $names ) {
			wp_add_privacy_policy_content(
				__( 'Connections', 'liteforge-site-tools' ),
				/* translators: %s: names of services. */
				'<p>' . esc_html( sprintf( __( 'When you agree on a form, some of your answers are sent to: %s. Until they are delivered, at most two days, they are kept on this site in encrypted form.', 'liteforge-site-tools' ), implode( ', ', $names ) ) ) . '</p>'
			);
		}
	}

	/**
	 * Checks what the schema cannot describe. Only what changed is checked, so a connection that has become invalid,
	 * for example because its form was edited, does not block saving another one. Every value is checked again on use.
	 *
	 * @param array|\WP_Error $clean  Settings that passed the schema.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize( $clean, Module $module ) {
		if ( 'connections' !== $module->id() || is_wp_error( $clean ) ) {
			return $clean;
		}
		foreach ( $this->schema()['properties'] as $key => $property ) {
			if ( 'object' === $property['type'] ) {
				$clean[ $key ] = array_replace_recursive( $property['default'], $clean[ $key ] );
			}
		}
		$before = self::settings();
		foreach ( $clean['tags'] as $platform => $tag ) {
			if ( $tag['id'] === $before['tags'][ $platform ]['id'] ) {
				continue;
			}
			$id = Catalog::clean_tag( $platform, $tag['id'] );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$clean['tags'][ $platform ]['id'] = $id;
		}
		foreach ( $clean['verification'] as $service => $tokens ) {
			if ( $tokens === $before['verification'][ $service ] ) {
				continue;
			}
			foreach ( $tokens as $index => $token ) {
				$tokens[ $index ] = Catalog::clean_verification( $service, $token );
				if ( is_wp_error( $tokens[ $index ] ) ) {
					return $tokens[ $index ];
				}
			}
			$clean['verification'][ $service ] = array_values( array_unique( array_filter( $tokens ) ) );
		}
		foreach ( array( 'sanitize_events', 'sanitize_forms', 'sanitize_services' ) as $step ) {
			$clean = self::$step( $clean, $before );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
		}
		return $clean;
	}

	/**
	 * Checks conversion events.
	 *
	 * @param array<string, mixed> $clean  Settings.
	 * @param array<string, mixed> $before Settings saved now.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sanitize_events( array $clean, array $before ) {
		$tags = Catalog::tags();
		foreach ( $clean['events'] as $index => $event ) {
			if ( in_array( $event, $before['events'], true ) ) {
				continue;
			}
			$name   = $tags[ $event['platform'] ]['name'];
			$match  = trim( $event['match'] ?? '' );
			$target = trim( $event['target'] );
			// Google shows both parts together, separated by a slash.
			if ( 'google_ads' === $event['platform'] && preg_match( '#^AW-\d+/(.+)$#D', $target, $parts ) ) {
				$target = $parts[1];
			}
			if ( 'class' === $event['trigger'] ) {
				$match = ltrim( $match, '.' );
				if ( ! preg_match( '/^-?[_a-zA-Z][\w-]{0,99}$/D', $match ) ) {
					/* translators: %s: platform name. */
					return Catalog::invalid( sprintf( __( '%s: enter one CSS class for the button, such as book-now.', 'liteforge-site-tools' ), $name ) );
				}
			} elseif ( 'form' === $event['trigger'] ) {
				if ( ! preg_match( '/^[\w-]{0,100}$/D', $match ) ) {
					/* translators: %s: platform name. */
					return Catalog::invalid( sprintf( __( '%s: choose a form from the list.', 'liteforge-site-tools' ), $name ) );
				}
			} else {
				$match = '';
			}
			if ( ! Catalog::is_target( $event['platform'], $target ) ) {
				$rule = $tags[ $event['platform'] ]['target'];
				/* translators: 1: platform name, 2: name of the value, such as Conversion label, 3: example or list. */
				return Catalog::invalid( sprintf( __( '%1$s: %2$s is not valid. Use for example %3$s.', 'liteforge-site-tools' ), $name, $rule['title'], $rule['example'] ?? implode( ', ', $rule['choices'] ) ) );
			}
			$clean['events'][ $index ] = array(
				'platform' => $event['platform'],
				'trigger'  => $event['trigger'],
				'match'    => $match,
				'target'   => $target,
			);
		}
		$clean['events'] = array_values( array_unique( $clean['events'], SORT_REGULAR ) );
		return $clean;
	}

	/**
	 * Checks which answers go to which service.
	 *
	 * @param array<string, mixed> $clean  Settings.
	 * @param array<string, mixed> $before Settings saved now.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sanitize_forms( array $clean, array $before ) {
		if ( ! $clean['forms'] ) {
			return $clean;
		}
		$known    = array_column( Submissions::forms(), null, 'id' );
		$services = Catalog::services();
		$patterns = array(
			'hubspot'   => array( '/^[a-z][a-z0-9_]{0,99}$/D', 'firstname' ),
			'mailchimp' => array( '/^(?:email|[A-Z][A-Z0-9_]{0,9})$/D', 'FNAME' ),
			'brevo'     => array( '/^(?:email|[A-Z][A-Z0-9_-]{0,49})$/D', 'FIRSTNAME' ),
			'webhook'   => array( '/^[A-Za-z0-9_-]{1,100}$/D', 'name' ),
		);
		$seen     = array();
		foreach ( $clean['forms'] as $index => $mapping ) {
			$service = $mapping['service'];
			$name    = $services[ $service ]['name'];
			$form    = $known[ $mapping['form'] ] ?? null;
			$consent = $mapping['consent'] ?? '';
			$fields  = $mapping['fields'] ?? array();
			if ( ! preg_match( '/^[\w-]{1,100}$/D', $mapping['form'] ) ) {
				/* translators: %s: service name. */
				return Catalog::invalid( sprintf( __( '%s: choose a form.', 'liteforge-site-tools' ), $name ) );
			}
			if ( isset( $seen[ $service . ' ' . $mapping['form'] ] ) ) {
				/* translators: 1: service name, 2: form identifier. */
				return Catalog::invalid( sprintf( __( '%1$s: the form %2$s is listed twice. Remove one.', 'liteforge-site-tools' ), $name, $mapping['form'] ) );
			}
			$seen[ $service . ' ' . $mapping['form'] ] = true;
			if ( in_array( $mapping, $before['forms'], true ) ) {
				continue;
			}
			if ( '' === $consent ) {
				/* translators: 1: service name, 2: form identifier. */
				return Catalog::invalid( sprintf( __( '%1$s: choose how people agree on the form %2$s.', 'liteforge-site-tools' ), $name, $mapping['form'] ) );
			}
			$types = $form ? array_column( $form['fields'], 'type', 'name' ) : array();
			if ( Submissions::EVERYONE !== $consent && $form && 'checkbox' !== ( $types[ $consent ] ?? '' ) ) {
				/* translators: 1: service name, 2: field name. */
				return Catalog::invalid( sprintf( __( '%1$s: the consent field %2$s must be a single checkbox on that form.', 'liteforge-site-tools' ), $name, sanitize_text_field( $consent ) ) );
			}
			$targets = array();
			foreach ( $fields as $field ) {
				$target = trim( $field['target'] );
				if ( ! preg_match( '/^[A-Za-z0-9_-]{1,200}$/D', $field['field'] ) || ! preg_match( $patterns[ $service ][0], $target ) || isset( $targets[ $target ] ) ) {
					/* translators: 1: service name, 2: value entered, 3: example. */
					return Catalog::invalid( sprintf( __( '%1$s: %2$s cannot be used as a field name there, or is used twice. Enter it as the service writes it, for example %3$s.', 'liteforge-site-tools' ), $name, sanitize_text_field( $target ), $patterns[ $service ][1] ) );
				}
				$targets[ $target ] = array(
					'field'  => $field['field'],
					'target' => $target,
				);
			}
			if ( ! $targets || ( 'webhook' !== $service && ! isset( $targets['email'] ) ) ) {
				return Catalog::invalid(
					'webhook' === $service
						/* translators: %s: form identifier. */
						? sprintf( __( 'Webhook: choose at least one answer of the form %s to send.', 'liteforge-site-tools' ), $mapping['form'] )
						/* translators: 1: service name, 2: form identifier. */
						: sprintf( __( '%1$s: choose which answer of the form %2$s is the email address. Its target is email.', 'liteforge-site-tools' ), $name, $mapping['form'] )
				);
			}
			$clean['forms'][ $index ] = array(
				'service' => $service,
				'form'    => $mapping['form'],
				'consent' => $consent,
				'fields'  => array_values( $targets ),
			);
		}
		$clean['forms'] = array_values( $clean['forms'] );
		return $clean;
	}

	/**
	 * Checks list, address and property settings.
	 *
	 * @param array<string, mixed> $clean  Settings.
	 * @param array<string, mixed> $before Settings saved now.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sanitize_services( array $clean, array $before ) {
		$clean['mailchimp']['list'] = trim( $clean['mailchimp']['list'] );
		if ( ! preg_match( '/^[a-z0-9]{0,40}$/D', $clean['mailchimp']['list'] ) ) {
			return Catalog::invalid( __( 'Mailchimp: that is not an audience ID. Press Test and choose the audience from the list.', 'liteforge-site-tools' ) );
		}
		$redirect = trim( $clean['brevo']['redirect'] );
		if ( '' !== $redirect ) {
			$redirect = preg_match( '#^https?://[^/\s]+#i', $redirect ) ? sanitize_url( $redirect, array( 'http', 'https' ) ) : '';
			if ( '' === $redirect ) {
				return Catalog::invalid( __( 'Brevo: enter the full address of the page people see after they confirm.', 'liteforge-site-tools' ) );
			}
		}
		$clean['brevo']['redirect'] = $redirect;
		if ( $clean['brevo']['double_opt_in'] && $clean['brevo']['list'] && ( ! $clean['brevo']['template'] || '' === $redirect ) ) {
			return Catalog::invalid( __( 'Brevo: confirmation by email needs the ID of a double opt-in template in Brevo and a page to show afterwards.', 'liteforge-site-tools' ) );
		}
		$clean['webhook']['url'] = trim( $clean['webhook']['url'] );
		if ( '' !== $clean['webhook']['url'] && $clean['webhook'] !== $before['webhook'] ) {
			$checked = Http::check_url( $clean['webhook']['url'] );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}
		$clean['google']['site']     = trim( $clean['google']['site'] );
		$clean['google']['property'] = trim( $clean['google']['property'] );
		if ( '' !== $clean['google']['site'] && ! Google::is_property( $clean['google']['site'] ) ) {
			return Catalog::invalid( __( 'Enter the Search Console property as shown there, for example https://www.example.com/ or sc-domain:example.com.', 'liteforge-site-tools' ) );
		}
		if ( ! preg_match( '/^(?:\d{4,15})?$/D', $clean['google']['property'] ) ) {
			return Catalog::invalid( __( 'The Analytics property ID is a number, not the measurement ID that starts with G-. It is in Google Analytics under Admin, Property details.', 'liteforge-site-tools' ) );
		}
		return $clean;
	}
}
