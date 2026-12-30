<?php
/**
 * Security module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Scans the site for problems and offers protections that can be switched on one by one.
 */
final class Security implements Module {

	private const ENABLED = 'lfst_enabled_modules';

	// These change files or settings that a whole network shares.
	private const NETWORK_WIDE = array( 'no_theme_editor', 'no_plugin_editor', 'block_htaccess', 'block_hotlink', 'hotlink_allow', 'no_upload_php' );

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'security';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Security', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Looks for changed files, suspicious code, weak spots and leftovers, and lets you switch on extra protection.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$switches = array(
			'no_theme_editor'  => array( __( 'Do not allow editing theme files', 'liteforge-site-tools' ), __( 'Removes the theme file editor from WordPress, so somebody who gets into an account cannot change theme code there. The Site Editor and theme updates keep working. Files can still be changed through your host.', 'liteforge-site-tools' ) ),
			'no_plugin_editor' => array( __( 'Do not allow editing plugin files', 'liteforge-site-tools' ), __( 'Removes the plugin file editor from WordPress. Installing and updating plugins keeps working. Plugins that let you edit code in their own screens are not affected.', 'liteforge-site-tools' ) ),
			'block_htaccess'   => array( __( 'Protect the .htaccess file', 'liteforge-site-tools' ), __( 'This file holds server settings. The server refuses to show it to visitors, and the WordPress file editors and the one in Yoast SEO can no longer change it. WordPress still updates it when you save permalinks. A plugin that writes to it with its own code cannot be stopped from here.', 'liteforge-site-tools' ) ),
			'block_hotlink'    => array( __( 'Do not let other sites show your images', 'liteforge-site-tools' ), __( 'Other sites can no longer load images straight from your server. Search engines and social networks in the list below still can, and so can visitors whose browser does not say where they came from. Images may disappear from newsletters read on the web and from partner sites that are not in the list.', 'liteforge-site-tools' ) ),
			'no_right_click'   => array( __( 'Turn off right-click for visitors', 'liteforge-site-tools' ), __( 'This only discourages copying. Anyone can still save your text and images in other ways, and everything a browser shows can be copied. Form fields, the keyboard menu key and text selection keep working. Visitors can no longer right-click a link to open it in a new tab. Administrators are not affected.', 'liteforge-site-tools' ) ),
			'no_image_drag'    => array( __( 'Turn off dragging images for visitors', 'liteforge-site-tools' ), __( 'Stops visitors from dragging a picture to their desktop. It discourages copying and does not prevent it.', 'liteforge-site-tools' ) ),
			'security_headers' => array( __( 'Send browser protection headers', 'liteforge-site-tools' ), __( 'Tells browsers not to guess file types, to share less about where visitors came from, and to keep frames from other sites away from the camera, microphone and location. An embedded map or video call that asks for these may stop working.', 'liteforge-site-tools' ) ),
			'same_site_frames' => array( __( 'Do not let other sites show your pages in a frame', 'liteforge-site-tools' ), __( 'Protects against pages that trick people into clicking something they cannot see. Leave it off if another site is meant to show your pages, such as a booking page on a partner site. WordPress post embeds keep working.', 'liteforge-site-tools' ) ),
			'hide_version'     => array( __( 'Hide the WordPress version', 'liteforge-site-tools' ), __( 'Removes the version number from pages and feeds. It keeps simple programs from finding it, but does not make an outdated version safe.', 'liteforge-site-tools' ) ),
			'no_xmlrpc'        => array( __( 'Turn off XML-RPC', 'liteforge-site-tools' ), __( 'Closes an old way to control WordPress from other programs, which attackers use to guess passwords. Jetpack, some older apps and pingbacks need it and stop working.', 'liteforge-site-tools' ) ),
			'no_user_list'     => array( __( 'Do not show user names to visitors', 'liteforge-site-tools' ), __( 'Visitors can no longer look up accounts by number, in the REST API or in the sitemap. Author pages that your site links to keep working and still show a name. An outside app that reads the user list without signing in stops working.', 'liteforge-site-tools' ) ),
			'no_upload_php'    => array( __( 'Do not run programs in the uploads folder', 'liteforge-site-tools' ), __( 'If an attacker manages to upload a program, the server refuses to run it. A few old plugins run their own files from this folder and would stop working.', 'liteforge-site-tools' ) ),
			'generic_login'    => array( __( 'Use the same message for every failed sign-in', 'liteforge-site-tools' ), __( 'WordPress normally says whether the user name or the password was wrong, which confirms user names. People who mistype their name get less help. The password reset page also stops saying whether an account exists.', 'liteforge-site-tools' ) ),
			'login_limit'      => array( __( 'Limit failed sign-ins', 'liteforge-site-tools' ), __( 'After several failures, signing in is locked for a while for that internet connection. People in the same office share one connection. A browser that has signed in before is counted separately, using a cookie. To get in at once, reset the password by email. A lock always ends by itself.', 'liteforge-site-tools' ) ),
		);

		$properties = array(
			'scan_daily' => array(
				'type'        => 'boolean',
				'title'       => __( 'Scan every day', 'liteforge-site-tools' ),
				'description' => __( 'Scans in the background in short steps. It fetches the official file list of your WordPress version from WordPress.org and sends nothing else anywhere.', 'liteforge-site-tools' ),
				'default'     => true,
			),
		);
		foreach ( $switches as $key => list( $title, $description ) ) {
			$properties[ $key ] = array(
				'type'        => 'boolean',
				'title'       => $title,
				'description' => $description,
				'default'     => false,
			);
		}
		$properties['hotlink_allow'] = array(
			'type'        => 'array',
			'title'       => __( 'Sites that may show your images', 'liteforge-site-tools' ),
			'description' => __( 'One domain per line. Subdomains are included, and your own site is always allowed. End a name with .* to allow every country version, such as google.*', 'liteforge-site-tools' ),
			'items'       => array(
				'type'      => 'string',
				'maxLength' => 253,
			),
			'maxItems'    => 200,
			'default'     => array( 'google.*', 'bing.com', 'duckduckgo.com', 'yahoo.com', 'ecosia.org', 'facebook.com', 'instagram.com', 'messenger.com', 'whatsapp.com', 'x.com', 'twitter.com', 't.co', 'linkedin.com', 'pinterest.*', 'reddit.com', 'telegram.org', 'slack.com', 'discord.com' ),
		);

		$properties['login_attempts'] = array(
			'type'    => 'integer',
			'title'   => __( 'Failures before locking', 'liteforge-site-tools' ),
			'minimum' => 3,
			'maximum' => 50,
			'default' => 6,
		);
		$properties['login_minutes']  = array(
			'type'    => 'integer',
			'title'   => __( 'Minutes to lock', 'liteforge-site-tools' ),
			'minimum' => 1,
			'maximum' => 1440,
			'default' => 15,
		);
		return array(
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		return Settings::get( new self() );
	}

	/**
	 * Whether the current user may scan the site and see the results.
	 *
	 * The files belong to the whole network, so on a network this is for network administrators.
	 *
	 * @return bool
	 */
	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( Hardening::class, 'start' ), 1 );
		add_action( 'init', array( Login::class, 'start' ), 1 );
		Scanner::register();
		Server::register();
		Rest::register();
		add_filter( 'lfst_sanitize_settings', array( self::class, 'sanitize' ), 10, 2 );
		add_action( 'lfst_settings_saved', array( self::class, 'saved' ) );
		add_action( 'add_option_lfst_security', array( self::class, 'first_saved' ), 10, 2 );
		add_action( 'update_option_lfst_security', array( self::class, 'changed' ), 10, 2 );
		add_action( 'update_option_' . self::ENABLED, array( self::class, 'switched' ), 10, 2 );
		add_action( 'add_option_' . self::ENABLED, array( self::class, 'switched' ), 10, 2 );
		add_action( 'lfst_theme_verified', array( Check_Theme::class, 'trust' ), 10, 2 );
		add_action( 'lfst_upgraded', array( self::class, 'upgraded' ), 10, 0 );
	}

	/**
	 * Scans again after an update, because the last results describe the files of the old version.
	 *
	 * @return void
	 */
	public static function upgraded(): void {
		if ( self::settings()['scan_daily'] ) {
			Scanner::start( 'schedule' );
		}
	}

	/**
	 * Removes events and server rules. Settings and results stay.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		Scanner::unschedule();
		Server::clear();
	}

	/**
	 * Cleans up when this feature is turned off in the list of features.
	 *
	 * @param mixed $before Earlier list, or the option name.
	 * @param mixed $after  New list.
	 * @return void
	 */
	public static function switched( $before, $after ): void {
		if ( is_array( $after ) && ! in_array( 'security', $after, true ) ) {
			( new self() )->deactivate();
		}
	}

	/**
	 * Cleans the list of domains and protects what a network shares.
	 *
	 * @param array|\WP_Error $values Settings after validation.
	 * @param Module          $module Module being saved.
	 * @return array|\WP_Error
	 */
	public static function sanitize( $values, $module ) {
		if ( ! is_array( $values ) || 'security' !== $module->id() ) {
			return $values;
		}
		$hosts = array();
		foreach ( $values['hotlink_allow'] as $host ) {
			if ( '' === trim( $host ) ) {
				continue;
			}
			$clean = Server::clean_host( $host );
			if ( '' === $clean ) {
				/* translators: %s: what was entered. */
				return new \WP_Error( 'lfst_bad_domain', sprintf( __( '"%s" is not a domain name. Enter names such as example.com, one per line.', 'liteforge-site-tools' ), sanitize_text_field( $host ) ), array( 'status' => 400 ) );
			}
			$hosts[] = $clean;
		}
		$values['hotlink_allow'] = array_values( array_unique( $hosts ) );
		if ( is_multisite() && ! is_super_admin() ) {
			$current = self::settings();
			foreach ( self::NETWORK_WIDE as $key ) {
				if ( $values[ $key ] !== $current[ $key ] ) {
					return new \WP_Error( 'lfst_network_only', __( 'File editing and server rules apply to the whole network, so only a network administrator can change them.', 'liteforge-site-tools' ), array( 'status' => 403 ) );
				}
			}
		}
		return $values;
	}

	/**
	 * Applies new settings that live outside WordPress.
	 *
	 * @param string $id Module identifier.
	 * @return void
	 */
	public static function saved( string $id ): void {
		if ( 'security' !== $id ) {
			return;
		}
		Scanner::schedule();
		Server::update();
	}

	/**
	 * Reports the changes of the first save, which are compared with the defaults.
	 *
	 * @param string $option Option name.
	 * @param mixed  $after  New settings.
	 * @return void
	 */
	public static function first_saved( $option, $after ): void {
		self::changed( array(), $after );
	}

	/**
	 * Reports each changed setting to other features.
	 *
	 * @param mixed $before Earlier settings.
	 * @param mixed $after  New settings.
	 * @return void
	 */
	public static function changed( $before, $after ): void {
		if ( ! is_array( $after ) ) {
			return;
		}
		$before = is_array( $before ) ? $before : array();
		foreach ( ( new self() )->schema()['properties'] as $key => $property ) {
			$old = $before[ $key ] ?? $property['default'];
			$new = $after[ $key ] ?? $property['default'];
			if ( $old !== $new ) {
				/**
				 * Fires for each security setting that changes.
				 *
				 * @param string $key   Setting name.
				 * @param mixed  $new   New value.
				 * @param mixed  $old   Earlier value.
				 * @param string $title Name of the setting in the current language.
				 */
				do_action( 'lfst_security_setting_changed', $key, $new, $old, $property['title'] );
			}
		}
	}
}
