<?php
/**
 * Automatic updates.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the same switch as Appearance > Themes, and adds which versions may be installed without asking.
 */
final class Automatic {

	/** List of themes with automatic updates, kept by WordPress. */
	private const LIST = 'auto_update_themes';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'auto_update_theme', array( self::class, 'decide' ), 20, 2 );
		add_filter( 'auto_plugin_theme_update_email', array( self::class, 'explain' ), 10, 4 );
	}

	/**
	 * Choice in use.
	 *
	 * @return string "all", "minor" or "notify".
	 */
	public static function mode(): string {
		$list = get_site_option( self::LIST, array() );
		if ( ! is_array( $list ) || ! in_array( Theme::slug(), $list, true ) ) {
			return 'notify';
		}
		return 'minor' === Updates::settings()['scope'] ? 'minor' : 'all';
	}

	/**
	 * Saves a choice.
	 *
	 * @param string $mode "all", "minor" or "notify".
	 * @return void
	 */
	public static function set( string $mode ): void {
		// First, because saving the scope below asks whether this was done.
		Checker::save( array( 'auto_set' => true ) );
		$list = get_site_option( self::LIST, array() );
		$list = array_diff( is_array( $list ) ? $list : array(), array( Theme::slug() ) );
		if ( 'notify' !== $mode ) {
			$list[] = Theme::slug();
			$module = Plugin::module( 'updates' );
			if ( $module ) {
				Settings::update( $module, array( 'scope' => $mode ) );
			}
		}
		update_site_option( self::LIST, array_values( $list ) );
	}

	/**
	 * Switches automatic updates on once, as soon as there is a source. After that only the owner changes it.
	 *
	 * @return void
	 */
	public static function prepare(): void {
		if ( 'none' !== Source::current()['kind'] && ! Checker::state()['auto_set'] ) {
			self::set( Updates::settings()['scope'] );
		}
	}

	/**
	 * Whether a release would be installed without asking.
	 *
	 * @param string $version Version.
	 * @return bool
	 */
	private static function allows( string $version ): bool {
		$major = static fn( string $number ): string => strtok( $number, '.' );
		return Checker::state()['skip'] !== $version && ( 'minor' !== Updates::settings()['scope'] || $major( $version ) === $major( Theme::version() ) );
	}

	/**
	 * Holds back versions that the owner did not agree to, that failed before or that this server cannot run.
	 *
	 * @param bool|null $update Whether WordPress would update. Null when it only asks whether the switch is locked.
	 * @param object    $item   Update offer.
	 * @return bool|null
	 */
	public static function decide( $update, $item ) {
		if ( ! $update || ! is_object( $item ) || Theme::slug() !== ( $item->theme ?? '' ) ) {
			return $update;
		}
		$release = Checker::available();
		return $release && self::allows( (string) $release['version'] ) && '' === Checker::unmet( $release );
	}

	/**
	 * Sends one email about a version that waits for the owner. WordPress itself only writes after an automatic update.
	 *
	 * @return void
	 */
	public static function tell(): void {
		$release = Checker::available();
		if ( ! $release || ! wp_doing_cron() || Checker::state()['told'] === $release['version'] || Checker::state()['skip'] === $release['version'] || ( 'notify' !== self::mode() && self::allows( (string) $release['version'] ) && '' === Checker::unmet( $release ) ) ) {
			return;
		}
		Checker::save( array( 'told' => $release['version'] ) );
		$name = wp_get_theme( Theme::slug() )->get( 'Name' );
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		wp_mail(
			(string) get_site_option( 'admin_email' ),
			/* translators: 1: site name, 2: theme name, 3: version. */
			sprintf( __( '[%1$s] %2$s %3$s is available', 'liteforge-site-tools' ), $site, $name, $release['version'] ),
			implode(
				"\n\n",
				array_filter(
					array(
						/* translators: 1: theme name, 2: new version, 3: installed version. */
						sprintf( __( 'A new version of your theme %1$s is ready: %2$s. Your site has %3$s.', 'liteforge-site-tools' ), $name, $release['version'], Theme::version() ),
						Checker::unmet( $release ),
						$release['notes'],
						/* translators: %s: address of the updates screen. */
						sprintf( __( 'Install it here: %s', 'liteforge-site-tools' ), self_admin_url( 'update-core.php' ) ),
					)
				)
			)
		);
	}

	/**
	 * Adds the reason to the email of WordPress when the theme could not be updated.
	 *
	 * @param array  $email      Email with to, subject, body and headers.
	 * @param string $type       Kind of email.
	 * @param array  $successful Updates that worked.
	 * @param array  $failed     Updates that failed.
	 * @return array
	 */
	public static function explain( $email, $type, $successful, $failed ) {
		$last = Checker::state()['last'];
		foreach ( is_array( $failed['theme'] ?? null ) ? $failed['theme'] : array() as $update ) {
			if ( Theme::slug() === ( $update->item->theme ?? '' ) && $last && 'failed' === $last['result'] ) {
				$email['body'] .= "\n\n" . $update->name . ': ' . $last['text'];
			}
		}
		return $email;
	}
}
