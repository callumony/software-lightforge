<?php
/**
 * Wording on WordPress screens.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress says media, categories, menus and plugins are deleted permanently. With the bin that is not true, so these
 * messages are changed on the screens that show them.
 */
final class Screens {

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( 'upload.php', 'post.php', 'post-new.php' ) as $screen ) {
			add_action( "load-{$screen}", array( self::class, 'media_text' ) );
		}
		add_action( 'wp_enqueue_media', array( self::class, 'media_text' ) );
		add_filter( 'media_view_strings', array( self::class, 'media_strings' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'scripts' ) );
	}

	/**
	 * Starts changing media messages. Lists of trashed posts keep theirs, because deletion there is permanent.
	 *
	 * @return void
	 */
	public static function media_text(): void {
		if ( MEDIA_TRASH || in_array( $GLOBALS['pagenow'] ?? '', array( 'edit.php', 'edit-comments.php' ), true ) ) {
			return;
		}
		add_filter( 'gettext_default', array( self::class, 'text' ), 10, 2 );
		add_filter( 'ngettext_default', array( self::class, 'plural' ), 10, 4 );
	}

	/**
	 * Replaces messages about permanent deletion.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @return string
	 */
	public static function text( $translation, $text ): string {
		switch ( $text ) {
			case 'Delete permanently':
			case 'Delete Permanently':
				return __( 'Move to trash', 'liteforge-site-tools' );
			case 'Delete &#8220;%s&#8221; permanently':
				/* translators: %s: file title. */
				return __( 'Move &#8220;%s&#8221; to the trash', 'liteforge-site-tools' );
			case 'Media file permanently deleted.':
				return __( 'Media file moved to the trash.', 'liteforge-site-tools' );
		}
		return (string) $translation;
	}

	/**
	 * Replaces the message after several files are deleted.
	 *
	 * @param string $translation Translated text.
	 * @param string $single      Original singular text.
	 * @param string $plural      Original plural text.
	 * @param int    $number      Number of files.
	 * @return string
	 */
	public static function plural( $translation, $single, $plural, $number ): string {
		if ( '%s media file permanently deleted.' !== $single ) {
			return (string) $translation;
		}
		/* translators: %s: number of files. */
		return _n( '%s media file moved to the trash.', '%s media files moved to the trash.', $number, 'liteforge-site-tools' );
	}

	/**
	 * Question asked before deleting.
	 *
	 * @return string
	 */
	private static function question(): string {
		$days = Trash::settings()['days'];
		/* translators: %d: number of days. */
		return sprintf( _n( 'Move to the trash? You can restore it from the Trash screen for %d day.', 'Move to the trash? You can restore it from the Trash screen for %d days.', $days, 'liteforge-site-tools' ), $days );
	}

	/**
	 * Changes the messages of the media window.
	 *
	 * @param array<string, mixed> $strings Messages.
	 * @return array<string, mixed>
	 */
	public static function media_strings( $strings ): array {
		if ( ! MEDIA_TRASH ) {
			$strings['warnDelete']        = self::question();
			$strings['warnBulkDelete']    = self::question();
			$strings['deletePermanently'] = __( 'Move to trash', 'liteforge-site-tools' );
		}
		return (array) $strings;
	}

	/**
	 * Changes the questions asked by WordPress scripts.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function scripts( string $hook ): void {
		$text = array();
		if ( in_array( $hook, array( 'edit-tags.php', 'term.php' ), true ) || ( ! MEDIA_TRASH && in_array( $hook, array( 'upload.php', 'post.php' ), true ) ) ) {
			$text["You are about to permanently delete these items from your site.\nThis action cannot be undone.\n'Cancel' to stop, 'OK' to delete."] = self::question();
		}
		if ( 'nav-menus.php' === $hook ) {
			$text["You are about to permanently delete this menu.\n'Cancel' to stop, 'OK' to delete."] = self::question();
		}
		if ( Trash::settings()['packages'] && in_array( $hook, array( 'plugins.php', 'themes.php' ), true ) ) {
			$days = Trash::settings()['days'];
			/* translators: 1: plugin or theme name, kept as %s, 2: number of days. */
			$one = sprintf( __( 'Move %1$s to the trash? Its files can be restored from the Trash screen for %2$d days. Its saved data stays.', 'liteforge-site-tools' ), '%s', $days );
			$text['Are you sure you want to delete %s and its data?'] = $one;
			$text['Are you sure you want to delete %s?']              = $one;
			/* translators: %d: number of days. */
			$text['Are you sure you want to delete the selected plugins and their data?'] = sprintf( __( 'Move the selected plugins to the trash? Their files can be restored from the Trash screen for %d days. Their saved data stays.', 'liteforge-site-tools' ), $days );
		}
		if ( ! $text ) {
			return;
		}
		$data = wp_json_encode( array_map( static fn( string $line ): array => array( $line ), $text ), JSON_HEX_TAG | JSON_HEX_AMP );
		foreach ( array( 'common', 'updates' ) as $handle ) {
			wp_add_inline_script( $handle, "wp.i18n.setLocaleData( {$data} );" );
		}
	}
}
