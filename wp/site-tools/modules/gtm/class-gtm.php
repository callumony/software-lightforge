<?php
/**
 * Google Tag Manager with consent mode.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Gtm;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Loads one container after consent and sends it a small set of events without personal data.
 */
final class Gtm implements Module {

	private const SCAN_OPTION = 'lfst_gtm_scan';
	private const EVENTS      = array( 'cta_click', 'file_download', 'outbound_link', 'form_success', 'consent_change' );

	/**
	 * Plugins that print a Google tag of their own.
	 */
	private const TAG_PLUGINS = array(
		'duracelltomi-google-tag-manager/duracelltomi-google-tag-manager-for-wordpress.php' => 'GTM4WP',
		'gtm-kit/gtm-kit.php'                                                               => 'GTM Kit',
		'google-analytics-for-wordpress/googleanalytics.php'                                => 'MonsterInsights',
		'google-analytics-premium/googleanalytics-premium.php'                              => 'MonsterInsights Pro',
		'google-analytics-dashboard-for-wp/gadwp.php'                                       => 'ExactMetrics',
		'exactmetrics-premium/exactmetrics-premium.php'                                     => 'ExactMetrics Pro',
		'wp-analytify/wp-analytify.php'                                                     => 'Analytify',
		'google-listings-and-ads/google-listings-and-ads.php'                               => 'Google for WooCommerce',
		'woocommerce-google-analytics-integration/woocommerce-google-analytics-integration.php' => 'Google Analytics for WooCommerce',
	);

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
		return 'gtm';
	}

	/**
	 * Module name.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Google Tag Manager', 'liteforge-site-tools' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Loads your container after the visitor agrees, and sends it a few events without personal data.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'container_id'      => array(
					'type'        => 'string',
					'title'       => __( 'Container ID', 'liteforge-site-tools' ),
					'description' => __( 'Shown at the top of your Tag Manager workspace, for example GTM-ABC1234. Leave empty to load nothing.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'categories'        => array(
					'type'        => 'array',
					'title'       => __( 'What the tags in your container are for', 'liteforge-site-tools' ),
					'description' => __( 'Visitors are asked about each one you select. The container loads when they allow at least one, so also set the consent checks on each tag inside Tag Manager.', 'liteforge-site-tools' ),
					'items'       => array(
						'type'      => 'string',
						'enum'      => array( 'analytics', 'marketing' ),
						'enumNames' => array( __( 'Analytics', 'liteforge-site-tools' ), __( 'Marketing', 'liteforge-site-tools' ) ),
					),
					'default'     => array( 'analytics', 'marketing' ),
				),
				'cookies_analytics' => array(
					'type'        => 'array',
					'title'       => __( 'Analytics cookies set by your tags', 'liteforge-site-tools' ),
					'description' => __( 'One name per line, * allowed at the end. Shown to visitors, and removed when they refuse. The defaults are those of Google Analytics.', 'liteforge-site-tools' ),
					'items'       => array( 'type' => 'string' ),
					'default'     => array( '_ga', '_ga_*' ),
				),
				'cookies_marketing' => array(
					'type'        => 'array',
					'title'       => __( 'Marketing cookies set by your tags', 'liteforge-site-tools' ),
					'description' => __( 'The default is the prefix used by Google Ads. Add those of any other advertising tag.', 'liteforge-site-tools' ),
					'items'       => array( 'type' => 'string' ),
					'default'     => array( '_gcl_*' ),
				),
				'events'            => array(
					'type'        => 'array',
					'title'       => __( 'Events to send', 'liteforge-site-tools' ),
					'description' => __( 'Email addresses, phone numbers, field values and query strings are never included.', 'liteforge-site-tools' ),
					'items'       => array(
						'type'      => 'string',
						'enum'      => self::EVENTS,
						'enumNames' => array(
							__( 'Button clicks (lfst_cta_click)', 'liteforge-site-tools' ),
							__( 'File downloads (lfst_file_download)', 'liteforge-site-tools' ),
							__( 'Links to other sites (lfst_outbound_click)', 'liteforge-site-tools' ),
							__( 'Forms sent successfully (lfst_form_success)', 'liteforge-site-tools' ),
							__( 'Consent changes (lfst_consent_change)', 'liteforge-site-tools' ),
						),
					),
					'default'     => self::EVENTS,
				),
				'load_mode'         => array(
					'type'        => 'string',
					'title'       => __( 'When to load the container', 'liteforge-site-tools' ),
					'description' => __( 'Loading before consent contacts Google for every visitor, which shares their IP address and browser details even if they refuse. Tags are told that storage is denied, but tags without consent checks still run. Check that this is lawful where your visitors are.', 'liteforge-site-tools' ),
					'enum'        => array( 'after', 'before' ),
					'enumNames'   => array( __( 'After consent (recommended)', 'liteforge-site-tools' ), __( 'Before consent, with storage denied (advanced)', 'liteforge-site-tools' ) ),
					'default'     => 'after',
				),
				'environment_auth'  => array(
					'type'        => 'string',
					'title'       => __( 'Environment: gtm_auth', 'liteforge-site-tools' ),
					'description' => __( 'Only for testing a Tag Manager environment. Copy both values from its snippet. They are visible in the page source.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'environment_name'  => array(
					'type'        => 'string',
					'title'       => __( 'Environment: gtm_preview', 'liteforge-site-tools' ),
					'description' => __( 'For example env-3.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'allow_duplicate'   => array(
					'type'        => 'boolean',
					'title'       => __( 'Load even if another Google tag is found', 'liteforge-site-tools' ),
					'description' => __( 'Two installs usually count every visit twice, and the other one may ignore consent.', 'liteforge-site-tools' ),
					'default'     => false,
				),
			),
		);
	}

	/**
	 * Adds front-end and REST hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'lfst_consent_services', array( $this, 'consent_services' ) );
		add_action( 'wp_head', array( $this, 'print_defaults' ), -1000 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// The last check no longer describes the site after these. The browser still refuses a second container.
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme' ) as $hook ) {
			add_action( $hook, array( $this, 'forget_scan' ) );
		}
	}

	/**
	 * Checks container, environment and cookie values.
	 *
	 * @param array|\WP_Error $clean  Settings that passed the schema.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize( $clean, Module $module ) {
		if ( 'gtm' !== $module->id() || is_wp_error( $clean ) ) {
			return $clean;
		}
		$fail = static fn( string $message ) => new \WP_Error( 'lfst_gtm_invalid', $message, array( 'status' => 400 ) );
		$id   = strtoupper( trim( $clean['container_id'] ) );
		if ( preg_match( '/^(G|UA|AW|DC|GT)-/', $id ) ) {
			return $fail( __( 'That is the ID of a Google tag, not of a container. Add it as a tag inside Tag Manager, then enter the container ID here. It starts with GTM-.', 'liteforge-site-tools' ) );
		}
		if ( '' !== $id && ! self::is_container_id( $id ) ) {
			return $fail( __( 'The container ID must be GTM- followed by 4 to 12 letters or digits, for example GTM-ABC1234. Enter only the ID, not the whole snippet.', 'liteforge-site-tools' ) );
		}
		$auth = trim( $clean['environment_auth'] );
		$name = strtolower( trim( $clean['environment_name'] ) );
		if ( ( '' === $auth ) !== ( '' === $name ) ) {
			return $fail( __( 'Enter both environment values, or leave both empty.', 'liteforge-site-tools' ) );
		}
		if ( '' !== $auth && ! self::is_environment( $auth, $name ) ) {
			return $fail( __( 'The environment values are not valid. gtm_auth has 10 to 64 letters, digits, - or _. gtm_preview looks like env-3.', 'liteforge-site-tools' ) );
		}
		if ( ! $clean['categories'] ) {
			return $fail( __( 'Select what your tags are for. Without a category, visitors cannot be asked and the container cannot load.', 'liteforge-site-tools' ) );
		}
		foreach ( array( 'cookies_analytics', 'cookies_marketing' ) as $key ) {
			$clean[ $key ] = array_values( array_unique( array_filter( array_map( 'trim', $clean[ $key ] ) ) ) );
			foreach ( $clean[ $key ] as $cookie ) {
				if ( ! preg_match( '/^[A-Za-z0-9_.-]{2,100}\*?$/D', $cookie ) ) {
					/* translators: %s: cookie name. */
					return $fail( sprintf( __( '"%s" is not a usable cookie name. Enter one name per line, with * at the end only.', 'liteforge-site-tools' ), sanitize_text_field( $cookie ) ) );
				}
			}
		}
		$clean['categories']       = array_values( array_unique( $clean['categories'] ) );
		$clean['events']           = array_values( array_unique( $clean['events'] ) );
		$clean['container_id']     = $id;
		$clean['environment_auth'] = $auth;
		$clean['environment_name'] = $name;
		return $clean;
	}

	/**
	 * Whether a value has the container ID format.
	 *
	 * @param string $id Candidate.
	 * @return bool
	 */
	private static function is_container_id( string $id ): bool {
		return (bool) preg_match( '/^GTM-[A-Z0-9]{4,12}$/D', $id );
	}

	/**
	 * Whether both environment values have the expected format.
	 *
	 * @param string $auth Value of gtm_auth.
	 * @param string $name Value of gtm_preview.
	 * @return bool
	 */
	private static function is_environment( string $auth, string $name ): bool {
		return preg_match( '/^[A-Za-z0-9_-]{10,64}$/D', $auth ) && preg_match( '/^env-\d{1,6}$/D', $name );
	}

	/**
	 * Active plugins known to add a Google tag.
	 *
	 * @return string[] Plugin names.
	 */
	private function tag_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array_values( array_intersect_key( self::TAG_PLUGINS, array_flip( $active ) ) );
		if ( in_array( 'google-site-kit/google-site-kit.php', $active, true ) ) {
			// Site Kit is often used for Search Console only, so its own switches decide.
			$modules = (array) get_option( 'googlesitekit_active_modules', array() );
			foreach ( array( 'analytics-4', 'tagmanager' ) as $module ) {
				$options = get_option( "googlesitekit_{$module}_settings", array() );
				if ( in_array( $module, $modules, true ) && ( ! is_array( $options ) || false !== ( $options['useSnippet'] ?? true ) ) ) {
					$found[] = 'Site Kit by Google';
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Works out why the container cannot load.
	 *
	 * @return array{code: string, message: string}|null Null when it can load.
	 */
	private function blocker(): ?array {
		$settings = Settings::get( $this );
		$because  = static fn( string $code, string $message ) => array(
			'code'    => $code,
			'message' => $message,
		);
		if ( ! Plugin::is_enabled( 'consent' ) ) {
			return $because( 'consent', __( 'The Consent feature is off, so visitors cannot be asked and the container does not load. Switch Consent on under Features.', 'liteforge-site-tools' ) );
		}
		if ( '' === $settings['container_id'] ) {
			return $because( 'empty', __( 'No container ID is saved.', 'liteforge-site-tools' ) );
		}
		if ( ! self::is_container_id( $settings['container_id'] ) || ! $settings['categories'] ) {
			return $because( 'invalid', __( 'The saved settings are not valid. Check the container ID and the categories, then save again.', 'liteforge-site-tools' ) );
		}
		if ( ! $settings['allow_duplicate'] ) {
			$plugins = $this->tag_plugins();
			if ( $plugins ) {
				/* translators: %s: plugin names. */
				return $because( 'plugin', sprintf( __( 'These plugins already add a Google tag: %s. Turn off their tag, or deactivate them.', 'liteforge-site-tools' ), implode( ', ', $plugins ) ) );
			}
			$found = get_option( self::SCAN_OPTION )['found'] ?? array();
			if ( $found ) {
				/* translators: %s: tags found, such as gtm.js (GTM-ABC1234). */
				return $because( 'markup', sprintf( __( 'The last check found another Google tag on the home page: %s. Remove it from the theme, plugin or pasted code that adds it, then check again.', 'liteforge-site-tools' ), implode( ', ', $found ) ) );
			}
		}
		$consent = Plugin::module( 'consent' );
		if ( ! $consent instanceof \Liteforge\SiteTools\Consent\Consent || ! $consent->can_ask() ) {
			return $because( 'mode', __( 'Consent is set to show only a notice or nothing, so visitors cannot agree and the container does not load. Under Consent, set "What visitors see" to Automatic.', 'liteforge-site-tools' ) );
		}
		return null;
	}

	/**
	 * Adds the container to the shared consent list, once per selected category.
	 *
	 * @param array $services Services registered so far.
	 * @return array
	 */
	public function consent_services( $services ) {
		$services = is_array( $services ) ? $services : array();
		$blocker = $this->blocker();
		// Blocked only by the consent mode: still listed, so the Consent screen can warn about it.
		if ( $blocker && 'mode' !== $blocker['code'] ) {
			return $services;
		}
		$settings = Settings::get( $this );
		$purposes = array(
			'analytics' => __( 'Loads the measurement tags chosen by the site owner.', 'liteforge-site-tools' ),
			'marketing' => __( 'Loads the advertising tags chosen by the site owner.', 'liteforge-site-tools' ),
		);
		foreach ( $settings['categories'] as $category ) {
			$services[] = array(
				'id'       => "gtm-{$category}",
				'name'     => 'Google Tag Manager',
				'provider' => 'Google',
				'category' => $category,
				'purpose'  => $purposes[ $category ],
				'cookies'  => $settings[ "cookies_{$category}" ],
				'duration' => 'analytics' === $category ? __( 'Google Analytics cookies last up to 2 years.', 'liteforge-site-tools' ) : __( 'Google Ads cookies last up to 90 days.', 'liteforge-site-tools' ),
			);
		}
		return $services;
	}

	/**
	 * Prints the denied consent defaults before anything else in the head. This makes no request.
	 *
	 * @return void
	 */
	public function print_defaults(): void {
		if ( $this->blocker() ) {
			return;
		}
		$defaults = array_fill_keys( array( 'ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage', 'functionality_storage', 'personalization_storage' ), 'denied' );
		// Covers sign-in and fraud prevention, which belong to the necessary category.
		$defaults['security_storage'] = 'granted';
		wp_print_inline_script_tag(
			'window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){dataLayer.push(arguments)};'
			. 'gtag("consent","default",' . wp_json_encode( $defaults ) . ');gtag("set","ads_data_redaction",true);',
			array( 'id' => 'lfst-gtm-default' )
		);
	}

	/**
	 * Loads the script that waits for consent.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( $this->blocker() ) {
			return;
		}
		$settings = Settings::get( $this );
		$query    = array( 'id' => $settings['container_id'] );
		if ( self::is_environment( $settings['environment_auth'], $settings['environment_name'] ) ) {
			$query += array(
				'gtm_auth'        => $settings['environment_auth'],
				'gtm_preview'     => $settings['environment_name'],
				'gtm_cookies_win' => 'x',
			);
		}
		$config = array(
			'query'          => http_build_query( $query ),
			'before'         => 'before' === $settings['load_mode'],
			'categories'     => $settings['categories'],
			'events'         => $settings['events'],
			'allowDuplicate' => (bool) $settings['allow_duplicate'],
		);
		$asset  = require LFST_DIR . 'build/gtm-view/view.asset.php';
		wp_enqueue_script( 'lfst-gtm', LFST_URL . 'build/gtm-view/view.js', array( 'lfst-consent' ), $asset['version'], array( 'strategy' => 'defer' ) );
		wp_add_inline_script( 'lfst-gtm', 'window.lfstGtm=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Discards the result of the last home page check.
	 *
	 * @return void
	 */
	public function forget_scan(): void {
		delete_option( self::SCAN_OPTION );
	}

	/**
	 * Registers the diagnostics routes used by the admin panel.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$permission = static fn() => current_user_can( 'manage_options' );
		register_rest_route(
			'liteforge/v1',
			'/gtm/diagnostics',
			array(
				'methods'             => 'GET',
				'permission_callback' => $permission,
				'callback'            => fn() => rest_ensure_response( $this->diagnostics() ),
			)
		);
		register_rest_route(
			'liteforge/v1',
			'/gtm/scan',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission,
				'callback'            => function () {
					$found = $this->scan();
					if ( is_wp_error( $found ) ) {
						return $found;
					}
					update_option(
						self::SCAN_OPTION,
						array(
							'time'  => time(),
							'found' => $found,
						),
						true
					);
					return rest_ensure_response( $this->diagnostics() );
				},
			)
		);
	}

	/**
	 * Fetches this site's home page as a signed-out visitor and looks for Google tags that are not ours.
	 *
	 * @return string[]|\WP_Error Tags found.
	 */
	private function scan() {
		$url  = home_url( '/' );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		for ( $hop = 0; $hop < 4; $hop++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 15,
					'redirection' => 0,
				)
			);
			if ( is_wp_error( $response ) ) {
				/* translators: %s: technical error message. */
				return new \WP_Error( 'lfst_gtm_scan', sprintf( __( 'The home page could not be opened from the server: %s', 'liteforge-site-tools' ), $response->get_error_message() ), array( 'status' => 502 ) );
			}
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( ! $location ) {
				break;
			}
			$url = \WP_Http::make_absolute_url( is_array( $location ) ? end( $location ) : $location, $url );
			if ( wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
				return new \WP_Error( 'lfst_gtm_scan', __( 'The home page redirects to another host, so it was not checked. Check the site address in Settings, General.', 'liteforge-site-tools' ), array( 'status' => 502 ) );
			}
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			/* translators: %d: HTTP status code. */
			return new \WP_Error( 'lfst_gtm_scan', sprintf( __( 'The home page answered with status %d, so it was not checked. A maintenance page or password protection can cause this.', 'liteforge-site-tools' ), $status ), array( 'status' => 502 ) );
		}
		$found = self::find_tags( wp_remote_retrieve_body( $response ) );
		return null === $found ? new \WP_Error( 'lfst_gtm_scan', __( 'The home page is too large to check. Look for "googletagmanager.com" in its source instead.', 'liteforge-site-tools' ), array( 'status' => 502 ) ) : $found;
	}

	/**
	 * Finds Google tag code in script, noscript and iframe markup, ignoring page text and this module's own scripts.
	 *
	 * @param string $html Page markup.
	 * @return string[]|null Null when the markup could not be read.
	 */
	private static function find_tags( string $html ): ?array {
		if ( false === preg_match_all( '#<(script|noscript)\b([^>]*)>(.*?)</\1\s*>|<iframe\b[^>]*>#is', $html, $blocks, PREG_SET_ORDER ) ) {
			return null;
		}
		$found = array();
		foreach ( $blocks as $block ) {
			if ( preg_match( '/\bid=["\']lfst-gtm/i', $block[2] ?? '' ) ) {
				continue;
			}
			$code = html_entity_decode( $block[0] );
			foreach ( array(
				'gtm.js'       => '#/gtm\.js\?#i',
				'gtag.js'      => '#googletagmanager\.com/gtag/js|\bgtag\(\s*["\']config["\']#i',
				'ns.html'      => '#googletagmanager\.com/ns\.html#i',
				'analytics.js' => '#google-analytics\.com/(?:analytics|ga)\.js#i',
			) as $name => $pattern ) {
				if ( preg_match( $pattern, $code ) ) {
					preg_match( '/\b(?:GTM|G|UA|AW|GT)-[A-Z0-9][A-Z0-9-]{3,}\b/', $code, $id );
					$found[] = $id ? "{$name} ({$id[0]})" : $name;
				}
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * What will load, when, and what is wrong.
	 *
	 * @return array<string, mixed>
	 */
	public function diagnostics(): array {
		$settings = Settings::get( $this );
		$blocker  = $this->blocker();
		$scan     = get_option( self::SCAN_OPTION, null );
		$before   = 'before' === $settings['load_mode'];
		$problems = array();
		$add      = static function ( string $level, string $message ) use ( &$problems ) {
			$problems[] = array(
				'level'   => $level,
				'message' => $message,
			);
		};
		if ( $blocker ) {
			$add( 'empty' === $blocker['code'] ? 'info' : 'error', $blocker['message'] );
		}
		if ( $settings['allow_duplicate'] && ( $this->tag_plugins() || ! empty( $scan['found'] ) ) ) {
			/* translators: %s: plugins and tags found. */
			$add( 'warning', sprintf( __( 'Another Google tag is present and you chose to load both: %s.', 'liteforge-site-tools' ), implode( ', ', array_merge( $this->tag_plugins(), $scan['found'] ?? array() ) ) ) );
		}
		if ( ! is_array( $scan ) ) {
			$add( 'info', __( 'The home page has not been checked for other Google tags since the last theme or plugin change.', 'liteforge-site-tools' ) );
		}
		if ( $before ) {
			$add( 'warning', __( 'The container loads before consent. Google receives a request from every visitor, including those who refuse.', 'liteforge-site-tools' ) );
		}
		if ( '' !== $settings['environment_name'] ) {
			/* translators: %s: environment name, such as env-3. */
			$add( 'warning', sprintf( __( 'Visitors get the test environment %s instead of the published container. Clear both environment fields before launch.', 'liteforge-site-tools' ), $settings['environment_name'] ) );
		}
		$steps = array();
		if ( ! $blocker ) {
			$labels  = array(
				'analytics' => __( 'analytics', 'liteforge-site-tools' ),
				'marketing' => __( 'marketing', 'liteforge-site-tools' ),
			);
			$names   = implode( __( ' or ', 'liteforge-site-tools' ), array_intersect_key( $labels, array_flip( $settings['categories'] ) ) );
			$steps[] = array(
				'when' => __( 'As the page starts', 'liteforge-site-tools' ),
				'what' => __( 'All storage is set to denied, except security storage. Nothing is requested.', 'liteforge-site-tools' ),
			);
			$load    = array(
				'when' => $before
					? __( 'On every page, for every visitor', 'liteforge-site-tools' )
					/* translators: %s: categories, such as "analytics or marketing". */
					: sprintf( __( 'After the visitor allows %s, and on their later visits', 'liteforge-site-tools' ), $names ),
				/* translators: %s: container ID. */
				'what' => sprintf( __( 'Container %s is requested from www.googletagmanager.com.', 'liteforge-site-tools' ), $settings['container_id'] ),
			);
			$steps[] = $load;
			$steps[] = array(
				'when' => __( 'When a visitor refuses or withdraws', 'liteforge-site-tools' ),
				'what' => $before
					? __( 'Storage is set to denied and the listed cookies are removed. The container still loads.', 'liteforge-site-tools' )
					: __( 'Storage is set to denied, the listed cookies are removed and the container is not requested again.', 'liteforge-site-tools' ),
			);
			$steps[] = array(
				'when' => __( 'Without JavaScript', 'liteforge-site-tools' ),
				'what' => __( 'Nothing loads. Google’s noscript iframe is left out on purpose: consent cannot be given without JavaScript, so it would load for everyone.', 'liteforge-site-tools' ),
			);
		}
		return array(
			'loads'    => ! $blocker,
			'reason'   => $blocker['code'] ?? '',
			'steps'    => $steps,
			'problems' => $problems,
			'scan'     => is_array( $scan ) ? array(
				'time'  => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scan['time'] ),
				'found' => $scan['found'],
			) : null,
		);
	}
}
