<?php
/**
 * Words for findings and checks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Turns stored codes into plain text in the reader's language.
 */
final class Messages {

	/**
	 * Finding types: group, severity, confidence, title, explanation and steps.
	 *
	 * @var array<string, array{string, string, string, string, string, string[]}>|null
	 */
	private static ?array $all = null;

	/**
	 * Steps for a file that may be malicious.
	 *
	 * @return string[]
	 */
	private static function file_steps(): array {
		return array(
			__( 'Do not open the file in a browser.', 'liteforge-site-tools' ),
			__( 'Ask your developer or host whether this code belongs there.', 'liteforge-site-tools' ),
			__( 'If it does not, make a backup, replace the plugin or theme with a fresh copy, and change all administrator passwords.', 'liteforge-site-tools' ),
		);
	}

	/**
	 * All finding types.
	 *
	 * @return array<string, array{string, string, string, string, string, string[]}>
	 */
	private static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$file      = self::file_steps();
		$reinstall = array(
			__( 'Go to Dashboard, Updates and choose "Re-install version". This replaces WordPress itself and keeps your content.', 'liteforge-site-tools' ),
			__( 'Scan again.', 'liteforge-site-tools' ),
		);
		$theme     = array(
			__( 'If you or your developer changed this file on purpose, ignore this finding and write down why.', 'liteforge-site-tools' ),
			__( 'Otherwise, upload the original theme file again under Appearance, Themes, Add theme.', 'liteforge-site-tools' ),
		);
		$content   = array(
			__( 'If you added this yourself, for example for a booking form or statistics, ignore this finding and write down why.', 'liteforge-site-tools' ),
			__( 'If you do not recognise it, remove it, change all administrator passwords and scan again.', 'liteforge-site-tools' ),
		);
		$move      = array(
			__( 'Download the file if you still need it, then delete it from the server or move it out of the public folder.', 'liteforge-site-tools' ),
			__( 'If it held passwords or keys, change them.', 'liteforge-site-tools' ),
		);
		$leftover  = array(
			__( 'Leaving it does no harm. Clean up only after making a backup.', 'liteforge-site-tools' ),
			__( 'Ask your developer to remove it, or reinstall the plugin and use its own option to delete its data.', 'liteforge-site-tools' ),
		);

		self::$all = array(
			'core_changed'            => array( 'files', 'high', 'high', __( 'A WordPress file has been changed', 'liteforge-site-tools' ), __( 'The file differs from the official copy. An interrupted update or a change by your host can cause this, but so can an attack.', 'liteforge-site-tools' ), $reinstall ),
			'core_missing'            => array( 'files', 'medium', 'high', __( 'A WordPress file is missing', 'liteforge-site-tools' ), __( 'The official copy of this version contains this file. Parts of WordPress may not work without it.', 'liteforge-site-tools' ), $reinstall ),
			'core_unknown'            => array( 'files', 'high', 'medium', __( 'Unknown program file inside WordPress', 'liteforge-site-tools' ), __( 'This file is not part of WordPress, yet it sits in a folder that only WordPress should use. It may be left from an old version, or it may have been placed there by an attacker.', 'liteforge-site-tools' ), $file ),
			'core_extra'              => array( 'files', 'low', 'low', __( 'Extra file inside WordPress', 'liteforge-site-tools' ), __( 'This file is not part of WordPress. Files of this type are usually harmless, such as logs.', 'liteforge-site-tools' ), $file ),
			'root_unknown'            => array( 'files', 'low', 'low', __( 'Program file in the main folder that is not from WordPress', 'liteforge-site-tools' ), __( 'Hosts and other software also keep files here, so this may be fine. Check that you know what it is for.', 'liteforge-site-tools' ), $file ),
			'theme_changed'           => array( 'files', 'medium', 'high', __( 'A theme file has been changed', 'liteforge-site-tools' ), __( 'The file differs from the one the theme was delivered with. Changes made in the Site Editor do not cause this; direct file edits do.', 'liteforge-site-tools' ), $theme ),
			'theme_missing'           => array( 'files', 'medium', 'high', __( 'A theme file is missing', 'liteforge-site-tools' ), __( 'The theme was delivered with this file. Part of the site may not work without it.', 'liteforge-site-tools' ), $theme ),
			'theme_unknown'           => array( 'files', 'medium', 'medium', __( 'Unknown file in the theme', 'liteforge-site-tools' ), __( 'The theme was delivered without this file.', 'liteforge-site-tools' ), $theme ),
			'theme_signature'         => array( 'files', 'high', 'high', __( 'The theme’s file list is damaged or was changed', 'liteforge-site-tools' ), __( 'The signature does not match the list, so the comparison of theme files cannot be trusted.', 'liteforge-site-tools' ), $theme ),
			'theme_key'               => array( 'files', 'medium', 'medium', __( 'The theme is signed with a different key than before', 'liteforge-site-tools' ), __( 'This is expected if the theme was exported again on another computer. If you did not install a new version, somebody else may have replaced it.', 'liteforge-site-tools' ), $theme ),

			'php_runs_decoded'        => array( 'malware', 'critical', 'high', __( 'Possible hidden code: scrambled text is turned into code and run', 'liteforge-site-tools' ), __( 'The file unscrambles text and runs the result. Malicious code often does this to hide what it does. A few paid plugins do it to protect their licence check.', 'liteforge-site-tools' ), $file ),
			'php_runs_decoded_value'  => array( 'malware', 'high', 'medium', __( 'Possible hidden code: stored text is run as code', 'liteforge-site-tools' ), __( 'The file runs text that was scrambled earlier in the file, or a very long block of unreadable text.', 'liteforge-site-tools' ), $file ),
			'php_runs_input'          => array( 'malware', 'critical', 'high', __( 'Possible back door: runs what a visitor sends', 'liteforge-site-tools' ), __( 'The file runs text or calls functions taken straight from a web request. Anyone who knows the address could take over the site.', 'liteforge-site-tools' ), $file ),
			'php_command_input'       => array( 'malware', 'critical', 'high', __( 'Possible back door: passes visitor input to a server command', 'liteforge-site-tools' ), __( 'The file starts a program on the server with text from a web request.', 'liteforge-site-tools' ), $file ),
			'php_includes_input'      => array( 'malware', 'high', 'medium', __( 'Possible back door: a visitor can choose which file is loaded', 'liteforge-site-tools' ), __( 'The file loads another file whose name comes from a web request. This can be an attack or a programming mistake.', 'liteforge-site-tools' ), $file ),
			'php_includes_media'      => array( 'malware', 'high', 'medium', __( 'Possible hidden code: a picture is loaded as a program', 'liteforge-site-tools' ), __( 'The file loads an image as if it were program code. Attackers hide code in files that look like images.', 'liteforge-site-tools' ), $file ),
			'php_hidden_name'         => array( 'malware', 'medium', 'medium', __( 'Possible hidden code: a function name is written in pieces', 'liteforge-site-tools' ), __( 'The name of a function that runs or unscrambles code is put together from pieces, which makes it hard to find. Security plugins sometimes do this too.', 'liteforge-site-tools' ), $file ),
			'php_eval'                => array( 'malware', 'low', 'low', __( 'Runs text as code', 'liteforge-site-tools' ), __( 'Some plugins do this for good reasons, for example to run your own code snippets. Nothing else in this place looks suspicious.', 'liteforge-site-tools' ), $file ),
			'php_in_uploads'          => array( 'malware', 'high', 'medium', __( 'Program file in the uploads folder', 'liteforge-site-tools' ), __( 'The uploads folder is for images and documents. Attackers often leave programs here. Some plugins store their own files here as well.', 'liteforge-site-tools' ), array_merge( $file, array( __( 'Switch on "Do not run programs in the uploads folder" below.', 'liteforge-site-tools' ) ) ) ),
			'php_in_media'            => array( 'malware', 'high', 'medium', __( 'Possible hidden code: a media file contains program code', 'liteforge-site-tools' ), __( 'The file has the name of an image or document but contains PHP code.', 'liteforge-site-tools' ), $file ),
			'php_hidden_file'         => array( 'malware', 'medium', 'low', __( 'Hidden program file', 'liteforge-site-tools' ), __( 'The name starts with a dot, so many programs do not show the file.', 'liteforge-site-tools' ), $file ),
			'double_extension'        => array( 'malware', 'high', 'medium', __( 'File name with a misleading ending', 'liteforge-site-tools' ), __( 'The name has two endings, one for a program and one for an image or document. Attackers use this to get past upload checks.', 'liteforge-site-tools' ), $file ),
			'server_rule'             => array( 'malware', 'high', 'medium', __( 'Possible harmful server rule', 'liteforge-site-tools' ), __( 'The rule loads a file before every page, runs images or documents as programs, or sends visitors from search engines to another site. Some security plugins use the first kind.', 'liteforge-site-tools' ), $file ),
			'script_decoded'          => array( 'malware', 'high', 'medium', __( 'Possible hidden script: scrambled text is run in the browser', 'liteforge-site-tools' ), __( 'The script unscrambles text and runs the result in the visitor’s browser.', 'liteforge-site-tools' ), $file ),
			'script_packed'           => array( 'malware', 'low', 'low', __( 'Compressed script', 'liteforge-site-tools' ), __( 'The script uses an old way of making files smaller that also hides what it does. Older libraries use it for good reasons.', 'liteforge-site-tools' ), $file ),
			/* translators: %host%: domain name. */
			'hidden_frame'            => array( 'malware', 'high', 'medium', __( 'Possible hidden page from %host%', 'liteforge-site-tools' ), __( 'The file adds a frame that visitors cannot see and that loads another site.', 'liteforge-site-tools' ), $file ),
			'content_script_hidden'   => array( 'malware', 'high', 'medium', __( 'Possible hidden script in your content', 'liteforge-site-tools' ), __( 'The script unscrambles text and runs the result in the visitor’s browser.', 'liteforge-site-tools' ), $content ),
			/* translators: %host%: domain name. */
			'content_script_external' => array( 'malware', 'medium', 'low', __( 'Script from %host% in your content', 'liteforge-site-tools' ), __( 'The page loads a script from another site. That site can change what the script does at any time.', 'liteforge-site-tools' ), $content ),
			'content_script_inline'   => array( 'malware', 'low', 'low', __( 'Script in your content', 'liteforge-site-tools' ), __( 'A script is stored in a page or setting. Statistics and chat tools are often added this way.', 'liteforge-site-tools' ), $content ),
			/* translators: %host%: domain name. */
			'content_frame'           => array( 'malware', 'high', 'medium', __( 'Possible hidden page from %host% in your content', 'liteforge-site-tools' ), __( 'A frame that visitors cannot see loads another site.', 'liteforge-site-tools' ), $content ),
			'new_admin'               => array(
				'malware',
				'medium',
				'low',
				__( 'Administrator added in the last 30 days', 'liteforge-site-tools' ),
				__( 'Attackers often add an administrator so that they can come back. If you or your developer added this person, there is nothing wrong.', 'liteforge-site-tools' ),
				array(
					__( 'If you know this person, ignore this finding and write down who they are.', 'liteforge-site-tools' ),
					__( 'If not, delete the account under Users, change your own password and scan again.', 'liteforge-site-tools' ),
				),
			),
			'hidden_admin'            => array(
				'malware',
				'critical',
				'medium',
				__( 'Possible hidden administrator', 'liteforge-site-tools' ),
				__( 'This account has administrator rights in the database, but the user list leaves it out. Malicious code can hide accounts in this way.', 'liteforge-site-tools' ),
				array(
					__( 'Ask your developer or host to look at this account in the database and to find the code that hides it.', 'liteforge-site-tools' ),
					__( 'Change all administrator passwords.', 'liteforge-site-tools' ),
				),
			),
			'odd_event'               => array( 'malware', 'medium', 'low', __( 'Unusual scheduled task', 'liteforge-site-tools' ), __( 'The task has a random-looking name, runs more than once a minute, or carries code or a web address. Attackers use scheduled tasks to put their files back.', 'liteforge-site-tools' ), $file ),

			/* translators: %version%: version number. */
			'core_outdated'           => array( 'weak', 'high', 'high', __( 'WordPress %version% is available', 'liteforge-site-tools' ), __( 'Updates often close security holes that attackers already know about.', 'liteforge-site-tools' ), array( __( 'Make a backup, then update under Dashboard, Updates.', 'liteforge-site-tools' ) ) ),
			/* translators: %name%: plugin name, %version%: version number. */
			'plugin_outdated'         => array( 'weak', 'medium', 'high', __( '%name% %version% is available', 'liteforge-site-tools' ), __( 'Outdated plugins are the most common way into a WordPress site.', 'liteforge-site-tools' ), array( __( 'Make a backup, then update under Dashboard, Updates.', 'liteforge-site-tools' ) ) ),
			/* translators: %name%: theme name, %version%: version number. */
			'theme_outdated'          => array( 'weak', 'medium', 'high', __( '%name% %version% is available', 'liteforge-site-tools' ), __( 'Updates can close security holes, even in a theme that is not in use.', 'liteforge-site-tools' ), array( __( 'Make a backup, then update under Dashboard, Updates.', 'liteforge-site-tools' ) ) ),
			/* translators: %name%: plugin name. */
			'plugin_unlisted'         => array( 'weak', 'medium', 'low', __( 'WordPress.org gave no information about %name%', 'liteforge-site-tools' ), __( 'The plugin may have been removed from the plugin directory, sometimes because of a security problem. It can also be a paid or custom plugin that was never listed.', 'liteforge-site-tools' ), array( __( 'Search for the plugin on WordPress.org. If its page says that it was closed, replace the plugin.', 'liteforge-site-tools' ) ) ),
			/* translators: %name%: plugin name. */
			'plugin_untested'         => array( 'weak', 'low', 'medium', __( '%name% may be abandoned', 'liteforge-site-tools' ), /* translators: %version%: version number. */ __( 'Its author last tested it with WordPress %version%, about two years or more behind yours. Security problems may no longer be fixed.', 'liteforge-site-tools' ), array( __( 'Check for an update. If there is none, look for a plugin that is still maintained.', 'liteforge-site-tools' ) ) ),
			'debug_shown'             => array( 'weak', 'medium', 'high', __( 'Error details are shown to visitors', 'liteforge-site-tools' ), __( 'Error messages can reveal file paths and other details that help an attacker.', 'liteforge-site-tools' ), array( __( 'Ask your developer to set WP_DEBUG_DISPLAY to false in wp-config.php.', 'liteforge-site-tools' ) ) ),
			'config_writable'         => array( 'weak', 'high', 'high', __( 'Every account on the server can change wp-config.php', 'liteforge-site-tools' ), __( 'This file holds the database password. Other customers on the same server may be able to change it.', 'liteforge-site-tools' ), array( __( 'Set the permissions of wp-config.php to 640 or 600 with your host’s file manager.', 'liteforge-site-tools' ) ) ),
			'admin_name'              => array( 'weak', 'medium', 'high', __( 'An administrator is called "admin"', 'liteforge-site-tools' ), __( 'This is the first name that password-guessing programs try.', 'liteforge-site-tools' ), array( __( 'Add a new administrator with another name, sign in with it, then delete the old account and hand its content to the new one.', 'liteforge-site-tools' ) ) ),
			/* translators: %role%: role name. */
			'open_registration'       => array( 'weak', 'high', 'high', __( 'Anyone can register and becomes %role%', 'liteforge-site-tools' ), __( 'New accounts get rights that go beyond reading the site.', 'liteforge-site-tools' ), array( __( 'Go to Settings, General. Switch off "Anyone can register", or set the default role to Subscriber.', 'liteforge-site-tools' ) ) ),
			/* translators: %version%: version number. */
			'old_php'                 => array( 'weak', 'medium', 'high', __( 'PHP %version% no longer gets security fixes', 'liteforge-site-tools' ), __( 'PHP is the language WordPress runs on.', 'liteforge-site-tools' ), array( __( 'Make a backup, then choose a newer PHP version in your hosting panel, or ask your host.', 'liteforge-site-tools' ) ) ),
			'no_https'                => array( 'weak', 'high', 'high', __( 'The site does not use HTTPS', 'liteforge-site-tools' ), __( 'Passwords and form entries travel unprotected and can be read on the way.', 'liteforge-site-tools' ), array( __( 'Ask your host for a certificate, which is usually free. Then change both addresses under Settings, General to https.', 'liteforge-site-tools' ) ) ),
			'folder_listing'          => array( 'weak', 'medium', 'high', __( 'Visitors can list the files in your uploads folder', 'liteforge-site-tools' ), __( 'Anyone can browse through all uploaded files, including those you never linked to.', 'liteforge-site-tools' ), array( __( 'Ask your host to switch off directory listing. On Apache, the line "Options -Indexes" in .htaccess does this.', 'liteforge-site-tools' ) ) ),
			'exposed_file'            => array( 'weak', 'high', 'high', __( 'Anyone can download this file', 'liteforge-site-tools' ), __( 'Backups, logs and settings files can contain passwords and personal data. This site just downloaded the file without signing in.', 'liteforge-site-tools' ), $move ),
			'risky_file'              => array( 'weak', 'low', 'medium', __( 'Sensitive file in a public folder', 'liteforge-site-tools' ), __( 'The server refuses to hand the file out at the moment. A change to the server settings could expose it.', 'liteforge-site-tools' ), $move ),
			'risky_file_unknown'      => array( 'weak', 'medium', 'low', __( 'Possibly exposed file', 'liteforge-site-tools' ), __( 'The site could not open its own address, so it is not known whether visitors can download this file.', 'liteforge-site-tools' ), $move ),
			'xmlrpc_on'               => array( 'weak', 'info', 'high', __( 'The old remote access interface (XML-RPC) is on', 'liteforge-site-tools' ), __( 'Attackers use it to guess passwords. Few sites still need it. Jetpack and some older apps do.', 'liteforge-site-tools' ), array( __( 'If you use neither, switch on "Turn off XML-RPC" below.', 'liteforge-site-tools' ) ) ),
			'headers_missing'         => array( 'weak', 'low', 'high', __( 'Browser protections are not switched on', 'liteforge-site-tools' ), /* translators: %list%: header names. */ __( 'The homepage does not send these headers: %list%. They tell browsers to be stricter with your pages.', 'liteforge-site-tools' ), array( __( 'Switch on "Send browser protection headers" and "Do not let other sites show your pages in a frame" below.', 'liteforge-site-tools' ) ) ),

			'unused_plugin'           => array( 'leftover', 'low', 'high', /* translators: %name%: plugin name. */ __( '%name% is installed but not active', 'liteforge-site-tools' ), __( 'Files of an inactive plugin can still be attacked, and they need updates too.', 'liteforge-site-tools' ), array( __( 'If you do not plan to use it, delete it under Plugins.', 'liteforge-site-tools' ) ) ),
			'unused_theme'            => array( 'leftover', 'info', 'high', /* translators: %name%: theme name. */ __( '%name% is installed but not used', 'liteforge-site-tools' ), __( 'Unused themes need updates too. Keep one standard WordPress theme, because WordPress falls back to it when your own theme has a problem.', 'liteforge-site-tools' ), array( __( 'Delete themes you do not need under Appearance, Themes.', 'liteforge-site-tools' ) ) ),
			'left_theme_settings'     => array( 'leftover', 'info', 'high', __( 'Settings of a theme that is gone', 'liteforge-site-tools' ), __( 'The theme is no longer installed. Its settings are kept in case you install it again.', 'liteforge-site-tools' ), $leftover ),
			/* translators: %name%: plugin name. */
			'left_settings_known'     => array( 'leftover', 'info', 'high', __( 'Settings left by %name%', 'liteforge-site-tools' ), /* translators: %count%: number. */ __( 'The plugin is no longer installed. Saved settings: %count%.', 'liteforge-site-tools' ), $leftover ),
			'left_settings'           => array( 'leftover', 'info', 'low', __( 'Settings that no installed plugin or theme mentions', 'liteforge-site-tools' ), /* translators: %count%: number. */ __( 'They were probably left by something you removed. Settings whose name starts this way: %count%.', 'liteforge-site-tools' ), $leftover ),
			'left_table'              => array( 'leftover', 'info', 'medium', __( 'Database table that no installed plugin or theme mentions', 'liteforge-site-tools' ), __( 'It was probably left by a plugin you removed. Other software that shares this database may also use it.', 'liteforge-site-tools' ), $leftover ),
			'left_event'              => array( 'leftover', 'low', 'medium', __( 'Scheduled task that nothing handles', 'liteforge-site-tools' ), __( 'The plugin that planned this task is probably gone. WordPress keeps starting it, and nothing happens.', 'liteforge-site-tools' ), $leftover ),
			'left_shortcode'          => array( 'leftover', 'low', 'low', __( 'Shortcode that nothing handles', 'liteforge-site-tools' ), __( 'Visitors probably see the text in square brackets instead of what it stood for.', 'liteforge-site-tools' ), array( __( 'Open the pages listed here and remove the shortcode, or reinstall the plugin it came from.', 'liteforge-site-tools' ) ) ),
			'left_block'              => array( 'leftover', 'low', 'medium', __( 'Block type that is not installed', 'liteforge-site-tools' ), __( 'The plugin that provides this block is not active. The block may look wrong or show nothing, and it cannot be edited.', 'liteforge-site-tools' ), array( __( 'Open the pages listed here and replace the block, or reinstall the plugin it came from.', 'liteforge-site-tools' ) ) ),
			'autoload_large'          => array( 'leftover', 'medium', 'high', /* translators: %size%: file size. */ __( 'WordPress loads %size% of settings on every page', 'liteforge-site-tools' ), /* translators: %list%: setting names with sizes. */ __( 'This makes every page slower. The largest are %list%.', 'liteforge-site-tools' ), array( __( 'Remove plugins you do not use. Ask your developer to look at the largest entries.', 'liteforge-site-tools' ) ) ),
		);
		return self::$all;
	}

	/**
	 * A stored finding in words.
	 *
	 * @param string               $id      Identifier.
	 * @param array<string, mixed> $finding Stored finding.
	 * @return array<string, mixed>
	 */
	public static function describe( string $id, array $finding ): array {
		list( $group, $severity, $confidence, $title, $why, $fix ) = self::all()[ $finding['code'] ];

		$data   = $finding['data'];
		$values = array();
		foreach ( $data as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$values[ "%{$key}%" ] = (string) $value;
			}
		}
		$place = self::place( $finding['where'] );
		return array(
			'id'         => $id,
			'code'       => $finding['code'],
			'group'      => $group,
			'severity'   => $data['severity'] ?? $severity,
			'confidence' => $confidence,
			'title'      => strtr( $title, $values ),
			'why'        => strtr( $why, $values ),
			'fix'        => $fix,
			'place'      => $place['text'],
			'link'       => $place['link'],
			'line'       => (int) ( $data['line'] ?? 0 ),
			'excerpt'    => (string) ( $data['text'] ?? '' ),
			'posts'      => array_map( static fn( $post ) => self::place( 'post:' . $post ), $data['posts'] ?? array() ),
			'first'      => (int) ( $finding['first'] ?? 0 ),
		);
	}

	/**
	 * Short form of a finding for other features, such as an activity log.
	 *
	 * @param string               $id      Identifier.
	 * @param array<string, mixed> $finding Stored finding.
	 * @return array<string, mixed>
	 */
	public static function summary( string $id, array $finding ): array {
		return array_intersect_key( self::describe( $id, $finding ), array_flip( array( 'id', 'code', 'group', 'severity', 'confidence', 'title', 'place' ) ) );
	}

	/**
	 * Where a finding is, with a link when WordPress has a screen for it.
	 *
	 * @param string $where Stored place.
	 * @return array{text: string, link: string}
	 */
	private static function place( string $where ): array {
		$parts = explode( ':', $where, 2 );
		$name  = $parts[1] ?? '';
		$link  = '';
		$text  = $where;
		switch ( isset( $parts[1] ) ? $parts[0] : '' ) {
			case 'post':
				$title = get_the_title( (int) $name );
				$link  = (string) get_edit_post_link( (int) $name, 'raw' );
				/* translators: %d: post ID. */
				$text = '' !== $title ? wp_specialchars_decode( $title, ENT_QUOTES ) : sprintf( __( 'Item %d', 'liteforge-site-tools' ), (int) $name );
				break;
			case 'user':
				$user = get_userdata( (int) $name );
				$link = $user ? get_edit_user_link( $user->ID ) : '';
				/* translators: %d: user ID. */
				$text = $user ? $user->user_login : sprintf( __( 'User %d', 'liteforge-site-tools' ), (int) $name );
				break;
			case 'option':
				/* translators: %s: setting name. */
				$text = sprintf( __( 'Setting %s', 'liteforge-site-tools' ), $name );
				break;
			case 'options':
				$text = $name . '…';
				break;
			case 'plugin':
			case 'theme':
			case 'table':
			case 'event':
			case 'name':
				$text = $name;
				break;
		}
		return array(
			'text' => $text,
			'link' => $link,
		);
	}

	/**
	 * What a check looked at.
	 *
	 * @param string $id     Check identifier.
	 * @param array  $result Stored result.
	 * @return array{id: string, title: string, state: string, note: string}
	 */
	public static function check( string $id, array $result ): array {
		$titles = array(
			'core'      => __( 'WordPress files', 'liteforge-site-tools' ),
			'theme'     => __( 'Theme files', 'liteforge-site-tools' ),
			'code'      => __( 'Suspicious code in themes, plugins and uploads', 'liteforge-site-tools' ),
			'content'   => __( 'Pages and posts', 'liteforge-site-tools' ),
			'data'      => __( 'Settings, administrators and scheduled tasks', 'liteforge-site-tools' ),
			'config'    => __( 'Weak spots', 'liteforge-site-tools' ),
			'leftovers' => __( 'Leftovers', 'liteforge-site-tools' ),
		);
		return array(
			'id'    => $id,
			'title' => $titles[ $id ] ?? $id,
			'state' => $result['state'],
			'note'  => self::note( $result['note'], $result['data'] ),
		);
	}

	/**
	 * Note about a check.
	 *
	 * @param string            $code Note code.
	 * @param array<int, mixed> $data Values.
	 * @return string
	 */
	private static function note( string $code, array $data ): string {
		$notes = array(
			/* translators: 1: number of files, 2: WordPress version. */
			'core_compared'      => __( '%1$s files match the official copy of WordPress %2$s.', 'liteforge-site-tools' ),
			'core_offline'       => __( 'Not compared with the official copy, because WordPress.org could not be reached. Changed files may have gone unnoticed. The files were still searched for suspicious code.', 'liteforge-site-tools' ),
			/* translators: %s: number of files. */
			'theme_compared'     => __( 'Compared with the list of %s files the theme was delivered with. The list and its key are stored next to the files. This shows accidental changes and simple tampering. A skilled attacker could replace the list as well.', 'liteforge-site-tools' ),
			/* translators: %s: number of files. */
			'theme_unsigned'     => __( 'Compared with a list of %s files, but the signature of the list could not be confirmed.', 'liteforge-site-tools' ),
			'theme_no_list'      => __( 'Not compared, because the active theme has no file list (integrity.json).', 'liteforge-site-tools' ),
			'theme_bad_list'     => __( 'Not compared, because the theme’s file list cannot be read.', 'liteforge-site-tools' ),
			/* translators: %s: number of files. */
			'code_read'          => __( '%s files looked at.', 'liteforge-site-tools' ),
			/* translators: 1: number of files, 2: number of files left out. */
			'code_partly'        => __( '%1$s files looked at. %2$s were left out because they are very large, are links to other places, or could not be read.', 'liteforge-site-tools' ),
			/* translators: %s: number of posts. */
			'content_read'       => __( '%s items looked at.', 'liteforge-site-tools' ),
			'data_read'          => '',
			'config_read'        => __( 'Based on the update information WordPress already has. No outside vulnerability list is used.', 'liteforge-site-tools' ),
			'config_blind'       => __( 'The site could not open its own pages, so exposed files, folder listing and browser protections were not fully checked.', 'liteforge-site-tools' ),
			'config_stale'       => __( 'WordPress has no recent update information, so missing updates may not be listed. Open Dashboard, Updates and choose "Check again".', 'liteforge-site-tools' ),
			'config_blind_stale' => __( 'The site could not open its own pages, and WordPress has no recent update information. Exposed files and missing updates may not be listed.', 'liteforge-site-tools' ),
			'leftovers_read'     => __( 'Nothing is deleted. A name counts as used when any installed plugin or theme mentions it.', 'liteforge-site-tools' ),
		);
		$data  = array_map( static fn( $v ) => is_int( $v ) ? number_format_i18n( $v ) : (string) $v, $data );
		return isset( $notes[ $code ] ) && '' !== $notes[ $code ] ? vsprintf( $notes[ $code ], $data ) : '';
	}

	/**
	 * State of a server protection in words.
	 *
	 * @param string $state State from Server, or an empty string when it has not been checked.
	 * @return array{level: string, text: string}
	 */
	public static function server( string $state ): array {
		$texts = array(
			'active'       => array( 'success', __( 'Working when last checked.', 'liteforge-site-tools' ) ),
			'nothing'      => array( 'info', __( 'There is no .htaccess file at the moment, so there is nothing to protect.', 'liteforge-site-tools' ) ),
			'inactive'     => array( 'error', __( 'Not working. The server still allows it. Add the rules below to the server settings, or ask your host to do it.', 'liteforge-site-tools' ) ),
			'unknown'      => array( 'warning', __( 'Unknown. The site could not open its own address to check.', 'liteforge-site-tools' ) ),
			'not_allowed'  => array( 'warning', __( 'Not switched on, because file changes are turned off in wp-config.php. Add the rules below yourself, or ask your host.', 'liteforge-site-tools' ) ),
			'not_writable' => array( 'warning', __( 'Not switched on, because WordPress may not change .htaccess. Add the rules below yourself, or ask your host.', 'liteforge-site-tools' ) ),
			'not_checked'  => array( 'warning', __( 'Not switched on. The site could not open its own pages, so it would not have noticed a problem. Add the rules below yourself, or ask your host.', 'liteforge-site-tools' ) ),
			'restored'     => array( 'error', __( 'Not switched on. Pages stopped working with these rules, so the earlier .htaccess was put back at once. Ask your host which rules they allow.', 'liteforge-site-tools' ) ),
		);
		list( $level, $text ) = $texts[ $state ] ?? array( 'info', __( 'Not checked yet.', 'liteforge-site-tools' ) );
		return array(
			'level' => $level,
			'text'  => $text,
		);
	}
}
