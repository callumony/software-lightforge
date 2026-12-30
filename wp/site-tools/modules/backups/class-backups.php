<?php
/**
 * Backups module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Makes, checks, keeps and restores backups.
 */
final class Backups implements Module {

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'backups';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Backups', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Copies your site now or on a schedule, checks every copy, and puts one back when something goes wrong.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		global $wp_locale;
		$days = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$days[] = $wp_locale ? $wp_locale->get_weekday( $i ) : (string) $i;
		}
		$text = static fn( string $title, string $description = '', int $length = 200, string $value = '' ): array => array(
			'type'        => 'string',
			'title'       => $title,
			'description' => $description,
			'default'     => $value,
			'maxLength'   => $length,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'schedule'      => array(
					'type'      => 'string',
					'title'     => __( 'Back up automatically', 'liteforge-site-tools' ),
					'default'   => 'off',
					'enum'      => array( 'off', 'daily', 'weekly', 'monthly' ),
					'enumNames' => array( __( 'Off', 'liteforge-site-tools' ), __( 'Every day', 'liteforge-site-tools' ), __( 'Every week', 'liteforge-site-tools' ), __( 'Every month', 'liteforge-site-tools' ) ),
				),
				'weekday'       => array(
					'type'      => 'string',
					'title'     => __( 'Day of the week', 'liteforge-site-tools' ),
					'default'   => '0',
					'enum'      => array( '0', '1', '2', '3', '4', '5', '6' ),
					'enumNames' => $days,
				),
				'monthday'      => array(
					'type'        => 'integer',
					'title'       => __( 'Day of the month', 'liteforge-site-tools' ),
					'description' => __( 'In a shorter month, the last day is used.', 'liteforge-site-tools' ),
					'default'     => 1,
					'minimum'     => 1,
					'maximum'     => 31,
				),
				'time'          => array( 'pattern' => '^([01][0-9]|2[0-3]):[0-5][0-9]$' ) + $text( __( 'Time', 'liteforge-site-tools' ), __( 'In the time zone of this site, for example 03:00. Choose a quiet hour.', 'liteforge-site-tools' ), 5, '03:00' ),
				'parts'         => array(
					'type'        => 'array',
					'title'       => __( 'What to include in automatic backups', 'liteforge-site-tools' ),
					'description' => __( 'WordPress itself is not included, because you can always download it again.', 'liteforge-site-tools' ),
					'default'     => array( 'database', 'uploads', 'themes', 'plugins', 'other', 'library' ),
					'minItems'    => 1,
					'uniqueItems' => true,
					'items'       => array(
						'type'      => 'string',
						'enum'      => Parts::ALL,
						'enumNames' => array_values( Parts::labels() ),
					),
				),
				'encrypt'       => array(
					'type'        => 'boolean',
					'title'       => __( 'Protect automatic backups with a password', 'liteforge-site-tools' ),
					'description' => __( 'The password has to be saved on this server, encrypted with the security keys in wp-config.php. That protects downloaded and off-site copies, but not against somebody who controls this server. File names stay readable. Without the password, nobody can restore the backup, so also keep it somewhere else.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'all_tables'    => array(
					'type'        => 'boolean',
					'title'       => __( 'Include database tables of other programs', 'liteforge-site-tools' ),
					'description' => __( 'Normally only the tables of this site are included.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'include_trash' => array(
					'type'        => 'boolean',
					'title'       => __( 'Include deleted plugins and themes from the trash', 'liteforge-site-tools' ),
					'default'     => false,
				),
				'exclude'       => array(
					'type'        => 'array',
					'title'       => __( 'Files and folders to leave out', 'liteforge-site-tools' ),
					'description' => __( 'One per line, starting from wp-content, such as uploads/videos. An asterisk stands for any text. Caches and the folders of other backup plugins are always left out.', 'liteforge-site-tools' ),
					'default'     => array(),
					'maxItems'    => 200,
					'items'       => array(
						'type'      => 'string',
						'maxLength' => 300,
					),
				),
				'volume_mb'     => array(
					'type'        => 'integer',
					'title'       => __( 'Largest size of one backup file, in MB', 'liteforge-site-tools' ),
					'description' => __( 'A larger backup is split into several files. You need all of them to restore.', 'liteforge-site-tools' ),
					'default'     => 200,
					'minimum'     => 20,
					'maximum'     => 2000,
				),
				'keep'          => array(
					'type'        => 'integer',
					'title'       => __( 'Number of backups to keep', 'liteforge-site-tools' ),
					'description' => __( 'Older ones are deleted after a new backup has been checked. The newest backup that works is never deleted.', 'liteforge-site-tools' ),
					'default'     => 5,
					'minimum'     => 1,
					'maximum'     => 100,
				),
				'max_days'      => array(
					'type'        => 'integer',
					'title'       => __( 'Delete backups older than this many days', 'liteforge-site-tools' ),
					'description' => __( '0 means no limit. Safety backups made before a restore are kept for at least 7 days.', 'liteforge-site-tools' ),
					'default'     => 0,
					'minimum'     => 0,
					'maximum'     => 3650,
				),
				'notify'        => array(
					'type'      => 'string',
					'title'     => __( 'Send an email', 'liteforge-site-tools' ),
					'default'   => 'failure',
					'enum'      => array( 'failure', 'always', 'never' ),
					'enumNames' => array( __( 'When a backup fails', 'liteforge-site-tools' ), __( 'After every backup', 'liteforge-site-tools' ), __( 'Never', 'liteforge-site-tools' ) ),
				),
				'email'         => $text( __( 'Email address', 'liteforge-site-tools' ), __( 'Leave this empty to use the administration email address of this site.', 'liteforge-site-tools' ) ),
				's3_enabled'    => array(
					'type'        => 'boolean',
					'title'       => __( 'Send a copy of every backup to S3 storage', 'liteforge-site-tools' ),
					'description' => __( 'Works with Amazon S3, Cloudflare R2, Backblaze B2, Wasabi and other services with the same interface. Backups hold personal data and password hashes, so the bucket must not be public.', 'liteforge-site-tools' ),
					'default'     => false,
				),
				's3_endpoint'   => $text( __( 'Address of the service', 'liteforge-site-tools' ), __( 'Without the bucket name, for example https://s3.eu-central-1.amazonaws.com.', 'liteforge-site-tools' ) ),
				's3_region'     => array( 'pattern' => '^[a-z0-9-]{0,40}$' ) + $text( __( 'Region', 'liteforge-site-tools' ), __( 'For example eu-central-1. For Cloudflare R2, enter auto.', 'liteforge-site-tools' ), 40 ),
				's3_bucket'     => array( 'pattern' => '^[A-Za-z0-9._-]{0,63}$' ) + $text( __( 'Bucket', 'liteforge-site-tools' ), '', 63 ),
				's3_folder'     => array( 'pattern' => '^[A-Za-z0-9._/-]{0,200}$' ) + $text( __( 'Folder in the bucket', 'liteforge-site-tools' ), __( 'Optional.', 'liteforge-site-tools' ) ),
				's3_key'        => array( 'pattern' => '^[A-Za-z0-9_.-]{0,128}$' ) + $text( __( 'Access key ID', 'liteforge-site-tools' ), __( 'Make a key for this site that can only use this bucket.', 'liteforge-site-tools' ), 128 ),
				'remote_clean'  => array(
					'type'        => 'boolean',
					'title'       => __( 'Delete an off-site copy when its backup here is deleted by the limits above', 'liteforge-site-tools' ),
					'description' => __( 'Turn this off to keep every off-site copy. You then have to delete old ones at the storage service yourself.', 'liteforge-site-tools' ),
					'default'     => true,
				),
			),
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
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'lfst_sanitize_settings', array( self::class, 'sanitize' ), 10, 2 );
		Rest::register();
		Download::register();
		// On a network, one backup covers every site, so only the main site makes them.
		if ( ! is_multisite() || is_main_site() ) {
			Schedule::register();
		}
	}

	/**
	 * Plans the next backup.
	 *
	 * @return void
	 */
	public function activate(): void {
		if ( ! is_multisite() || is_main_site() ) {
			Schedule::arrange();
		}
	}

	/**
	 * Clears the schedule. Backups stay where they are.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		Schedule::clear();
	}

	/**
	 * Checks settings together.
	 *
	 * @param array<string, mixed>|\WP_Error $values Settings.
	 * @param Module                         $module Module being saved.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sanitize( $values, Module $module ) {
		if ( is_wp_error( $values ) || 'backups' !== $module->id() ) {
			return $values;
		}
		$fail = static fn( string $text, int $status = 400 ): \WP_Error => new \WP_Error( 'lfst_backup_settings', $text, array( 'status' => $status ) );
		if ( is_user_logged_in() && ! Access::manage() ) {
			return $fail( __( 'Your account may not change backup settings.', 'liteforge-site-tools' ), 403 );
		}
		$values['exclude'] = array_values( array_filter( array_map( 'sanitize_text_field', $values['exclude'] ) ) );
		$values['email']   = trim( $values['email'] );
		if ( '' !== $values['email'] && ! is_email( $values['email'] ) ) {
			return $fail( __( 'Enter a valid email address, or leave it empty.', 'liteforge-site-tools' ) );
		}
		if ( $values['encrypt'] && ! Archive::can_encrypt() ) {
			return $fail( __( 'This server cannot protect ZIP files with a password. Ask your host for a newer PHP “zip” extension.', 'liteforge-site-tools' ) );
		}
		$values['s3_endpoint'] = trim( $values['s3_endpoint'] );
		if ( '' !== $values['s3_endpoint'] ) {
			$values['s3_endpoint'] = S3::check_endpoint( $values['s3_endpoint'] );
			if ( '' === $values['s3_endpoint'] ) {
				return $fail( __( 'The address of the storage service must start with https:// and must not contain the bucket or a path.', 'liteforge-site-tools' ) );
			}
		}
		if ( $values['s3_enabled'] && in_array( '', array( $values['s3_endpoint'], $values['s3_region'], $values['s3_bucket'], $values['s3_key'] ), true ) ) {
			return $fail( __( 'To use S3 storage, enter the address, the region, the bucket and the access key ID.', 'liteforge-site-tools' ) );
		}
		return $values;
	}
}
