<?php
/**
 * Looks for a newer version and tells WordPress about it.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds the update list of WordPress, so that its own screens, WP-CLI and automatic updates all work.
 */
final class Checker {

	private const STATE = 'lfst_updates_state';

	/** Address of the page with the release notes. */
	public const NOTES = 'lfst_updates_notes';

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		// WordPress asks the filter that is named after the host in the "Update URI" line of the theme.
		$host = (string) wp_parse_url( Theme::update_uri(), PHP_URL_HOST );
		if ( '' !== $host ) {
			add_filter( 'update_themes_' . $host, array( self::class, 'answer' ), 20, 3 );
		}
		add_filter( 'pre_set_site_transient_update_themes', array( self::class, 'fill' ), 20 );
		add_action( 'admin_post_' . self::NOTES, array( self::class, 'notes' ) );
	}

	/**
	 * Saved results.
	 *
	 * "checked" is the time of the last check, "error" what went wrong in it, "release" the newest release, "seen" the
	 * date of the newest update file for a key, "skip" a version that is not installed automatically, "last" the last
	 * change of version, "auto_set" whether automatic updates got their first value and "told" the version in the last email.
	 *
	 * @return array{checked: int, error: string, release: array<string, mixed>|null, seen: array<string, mixed>, skip: string, last: array<string, mixed>|null, auto_set: bool, told: string}
	 */
	public static function state(): array {
		$state = get_option( self::STATE );
		$state = is_array( $state ) && Theme::slug() === ( $state['theme'] ?? '' ) ? $state : array();
		if ( self::source() !== ( $state['source'] ?? '' ) ) {
			// What another source said does not count any more.
			unset( $state['checked'], $state['error'], $state['release'], $state['seen'], $state['told'] );
		}
		return array(
			'checked'  => (int) ( $state['checked'] ?? 0 ),
			'error'    => (string) ( $state['error'] ?? '' ),
			'release'  => is_array( $state['release'] ?? null ) ? $state['release'] : null,
			'seen'     => is_array( $state['seen'] ?? null ) ? $state['seen'] : array(),
			'skip'     => (string) ( $state['skip'] ?? '' ),
			'last'     => is_array( $state['last'] ?? null ) ? $state['last'] : null,
			'auto_set' => ! empty( $state['auto_set'] ),
			'told'     => (string) ( $state['told'] ?? '' ),
		);
	}

	/**
	 * Changes some of the saved results.
	 *
	 * @param array<string, mixed> $changes New values.
	 * @return void
	 */
	public static function save( array $changes ): void {
		$own = array(
			'theme'  => Theme::slug(),
			'source' => self::source(),
		);
		update_option( self::STATE, $own + $changes + self::state(), false );
	}

	/**
	 * Names the source that the saved results belong to.
	 *
	 * @return string
	 */
	private static function source(): string {
		$source = Source::current();
		return $source['kind'] . ' ' . $source['address'];
	}

	/**
	 * Forgets the results of the last check.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::save(
			array(
				'checked' => 0,
				'error'   => '',
				'release' => null,
				'seen'    => array(),
			)
		);
	}

	/**
	 * Reads the update file and saves the result.
	 *
	 * @return array<string, mixed>|\WP_Error|null Release, or null when there is no source.
	 */
	public static function check() {
		$source = Source::current();
		if ( 'none' === $source['kind'] ) {
			return null;
		}
		$release = self::request( $source );
		if ( is_wp_error( $release ) ) {
			// An earlier result stays, so that a short outage does not hide an update.
			self::save(
				array(
					'checked' => time(),
					'error'   => $release->get_error_message(),
				)
			);
			return $release;
		}
		self::save(
			array(
				'checked' => time(),
				'error'   => '',
				'release' => $release,
				'seen'    => array(
					'key'  => $release['key'],
					'date' => $release['date'],
				),
			)
		);
		return $release;
	}

	/**
	 * Requests and checks the update file.
	 *
	 * @param array{kind: string, address: string} $source Source.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function request( array $source ) {
		$key = Theme::key();
		if ( '' === $key ) {
			return new \WP_Error( 'lfst_update_no_key', __( 'The signed file list of the installed theme (integrity.json) is missing or damaged, so updates cannot be checked. Upload the original ZIP of the theme once under Appearance > Themes.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$json = Source::manifest( $source );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$release = Manifest::read( $json, $key, Theme::slug() );
		if ( is_wp_error( $release ) ) {
			return $release;
		}
		$seen = self::state()['seen'];
		if ( ( $seen['key'] ?? '' ) === $release['key'] && $release['date'] < (int) ( $seen['date'] ?? 0 ) && self::is_newer( $release['version'] ) ) {
			return new \WP_Error( 'lfst_update_older', __( 'The update address offers an older file than before, so it was refused. To take back a release, publish a new one with a higher version.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		return $release;
	}

	/**
	 * Whether a version is higher than the installed one.
	 *
	 * @param string $version Version.
	 * @return bool
	 */
	public static function is_newer( string $version ): bool {
		return version_compare( $version, Theme::version(), '>' );
	}

	/**
	 * Newer release from the last check.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function available(): ?array {
		$release = 'none' === Source::current()['kind'] ? null : self::state()['release'];
		return $release && self::is_newer( (string) $release['version'] ) ? $release : null;
	}

	/**
	 * Says why this server cannot run a release.
	 *
	 * @param array<string, mixed> $release Release.
	 * @return string Empty when it can.
	 */
	public static function unmet( array $release ): string {
		if ( ! is_wp_version_compatible( $release['requires'] ) ) {
			/* translators: 1: theme version, 2: WordPress version needed, 3: WordPress version in use. */
			return sprintf( __( 'Version %1$s needs WordPress %2$s or newer. This site has %3$s. Update WordPress first.', 'liteforge-site-tools' ), $release['version'], $release['requires'], get_bloginfo( 'version' ) );
		}
		if ( ! is_php_version_compatible( $release['requires_php'] ) ) {
			/* translators: 1: theme version, 2: PHP version needed, 3: PHP version in use. */
			return sprintf( __( 'Version %1$s needs PHP %2$s or newer. This server has %3$s. Ask the host to switch to a newer PHP version first.', 'liteforge-site-tools' ), $release['version'], $release['requires_php'], PHP_VERSION );
		}
		return '';
	}

	/**
	 * Entry for the update list of WordPress.
	 *
	 * @return array<string, mixed>|null Null without a source. Without a newer release the entry names the installed
	 *                                   version, which makes WordPress show the switch for automatic updates.
	 */
	private static function entry(): ?array {
		if ( 'none' === Source::current()['kind'] ) {
			return null;
		}
		$release = self::available();
		$version = $release ? $release['version'] : Theme::version();
		$entry   = array(
			'id'           => Theme::update_uri(),
			'theme'        => Theme::slug(),
			'version'      => $version,
			'new_version'  => $version,
			'url'          => admin_url( 'admin-post.php?action=' . self::NOTES ),
			'package'      => '',
			'requires'     => '',
			'requires_php' => '',
		);
		if ( $release ) {
			// Nothing can be downloaded from this address. The installer fetches and checks the real package itself, so
			// that WordPress can never install one unchecked, not even while this module is off.
			$entry['package']      = 'https://' . Source::NOWHERE . '/' . Theme::slug() . '/' . $version . '.zip';
			$entry['requires']     = $release['requires'];
			$entry['requires_php'] = $release['requires_php'];
			$entry['tested']       = $release['tested'];
		}
		return $entry;
	}

	/**
	 * Answers WordPress when it looks for updates.
	 *
	 * @param array|false $update     Update found by other code.
	 * @param array       $theme_data Theme headers.
	 * @param string      $stylesheet Theme folder.
	 * @return array|false
	 */
	public static function answer( $update, $theme_data, $stylesheet ) {
		if ( Theme::slug() !== $stylesheet ) {
			return $update;
		}
		$release = self::check();
		if ( is_array( $release ) ) {
			Automatic::prepare();
			Automatic::tell();
		}
		return self::entry() ?? false;
	}

	/**
	 * Puts the saved result in the update list, and removes offers for another theme with the same folder name.
	 *
	 * @param mixed $value Update list that is about to be saved.
	 * @return mixed
	 */
	public static function fill( $value ) {
		if ( ! is_object( $value ) || ! isset( $value->last_checked ) ) {
			return $value;
		}
		$slug  = Theme::slug();
		$entry = self::entry();
		foreach ( array( 'response', 'no_update' ) as $list ) {
			$value->$list = isset( $value->$list ) && is_array( $value->$list ) ? $value->$list : array();
			unset( $value->$list[ $slug ] );
		}
		if ( $entry ) {
			$value->{ self::available() ? 'response' : 'no_update' }[ $slug ] = $entry;
		}
		return $value;
	}

	/**
	 * Writes the saved result to the update list now.
	 *
	 * @return void
	 */
	public static function publish(): void {
		$list = get_site_transient( 'update_themes' );
		// Without a list WordPress looks for updates on its own soon.
		if ( is_object( $list ) ) {
			set_site_transient( 'update_themes', $list );
		}
	}

	/**
	 * Shows what is new. WordPress opens this page from "View version details".
	 *
	 * @return void
	 */
	public static function notes(): void {
		if ( ! current_user_can( 'update_themes' ) ) {
			wp_die( esc_html__( 'You are not allowed to update themes on this site.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		$release = self::available();
		$name    = wp_get_theme( Theme::slug() )->get( 'Name' );
		if ( ! $release ) {
			/* translators: 1: theme name, 2: version. */
			wp_die( esc_html( sprintf( __( '%1$s %2$s is the newest version.', 'liteforge-site-tools' ), $name, Theme::version() ) ), esc_html( $name ), array( 'response' => 200 ) );
		}
		/* translators: 1: date, 2: WordPress version, 3: PHP version. */
		$facts = sprintf( __( 'Released on %1$s. Needs WordPress %2$s and PHP %3$s or newer.', 'liteforge-site-tools' ), wp_date( (string) get_option( 'date_format' ), $release['date'] ), $release['requires'], $release['requires_php'] );
		$notes = '' === $release['notes'] ? __( 'The maker of the theme left no notes for this version.', 'liteforge-site-tools' ) : $release['notes'];
		wp_die(
			'<h1>' . esc_html( $name . ' ' . $release['version'] ) . '</h1><p>' . esc_html( $facts ) . '</p>' . wp_kses_post( wpautop( esc_html( $notes ) ) ),
			esc_html( $name ),
			array( 'response' => 200 )
		);
	}
}
