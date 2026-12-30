<?php
/**
 * WebP conversion.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\MediaLibrary;

use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Converts JPEG and PNG attachments to WebP, keeps whichever file is better, and can put the originals back.
 *
 * WordPress (or the browser, on secure sites) first creates its normal sizes. This class then makes a WebP version of
 * every file from the original picture and keeps the smaller one, so a failure at any point leaves a working image.
 */
final class Optimizer {

	/** Attachment meta: what was done, and what is needed to undo it. */
	public const META = '_lfst_media';

	/** Attachment meta: upload that has not been converted yet. */
	private const PENDING = '_lfst_media_pending';

	/** Attachment meta: folder and name, without size or extension, of files this attachment has used. One row each. */
	public const STEM = '_lfst_media_stem';

	/** Attachment meta: files outside the normal metadata that belong to the attachment. */
	public const EXTRA = '_lfst_media_extra';

	/** Attachment meta: size of the files in use before conversion. */
	public const BEFORE = '_lfst_media_before';

	/** Attachment meta: size of the files in use after conversion. */
	public const AFTER = '_lfst_media_after';

	/** Types that can be converted. */
	public const SOURCES = array( 'image/jpeg', 'image/png' );

	/** A WebP file has to be at least this much smaller to be used. */
	private const MIN_SAVING = 0.03;

	/**
	 * Conversion is off while this is above zero.
	 *
	 * @var int
	 */
	private static int $suspended = 0;

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_attachment', array( self::class, 'mark_upload' ) );
		add_filter( 'big_image_size_threshold', array( self::class, 'max_dimension' ) );
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'convert_upload' ), 20, 3 );
		add_filter( 'rest_prepare_attachment', array( self::class, 'refresh_type' ), 5, 2 );
		add_action( 'delete_attachment', array( self::class, 'delete_files' ) );
	}

	/**
	 * Current settings of this feature.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		return Settings::get( Plugin::module( 'media' ) );
	}

	/**
	 * Whether the server can read JPEG and PNG and write WebP.
	 *
	 * @return bool
	 */
	public static function supported(): bool {
		foreach ( array_merge( self::SOURCES, array( 'image/webp' ) ) as $mime ) {
			if ( ! wp_image_editor_supports( array( 'mime_type' => $mime ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Remembers that a new upload still has to be converted.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public static function mark_upload( $id ): void {
		if ( ! self::$suspended && in_array( get_post_mime_type( $id ), self::SOURCES, true ) && self::settings()['optimize'] && self::supported() ) {
			update_post_meta( $id, self::PENDING, time() );
		}
	}

	/**
	 * Largest width or height WordPress keeps for new uploads.
	 *
	 * @return int|false
	 */
	public static function max_dimension() {
		$max = (int) self::settings()['max_dimension'];
		return $max ? $max : false;
	}

	/**
	 * Converts a new upload once WordPress has created its sizes.
	 *
	 * @param mixed  $meta    Attachment metadata.
	 * @param int    $id      Attachment ID.
	 * @param string $context Either create or update.
	 * @return mixed
	 */
	public static function convert_upload( $meta, $id, $context = 'create' ) {
		$pending = (int) get_post_meta( $id, self::PENDING, true );
		$record  = self::record( $id );
		if ( self::$suspended || ! is_array( $meta ) || empty( $meta['file'] ) || ( ! $pending && 'optimized' !== ( $record['status'] ?? '' ) ) ) {
			return $meta;
		}
		// The browser is still creating the sizes. WordPress runs this filter again when they have all arrived.
		if ( 'create' === $context && 100 === has_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' ) ) {
			return $meta;
		}
		delete_post_meta( $id, self::PENDING );
		if ( $pending && ! self::supported() ) {
			return $meta;
		}
		// Saved first, so an upload that exhausts the server is not tried again and shows up as failed.
		self::save_record( $id, array( 'status' => 'failed', 'reason' => 'stopped' ) + $record );
		// An address may already be in use when a browser upload was interrupted and is finished much later.
		$is_new = $pending && time() - $pending < HOUR_IN_SECONDS;
		$result = self::convert( $id, $meta, $is_new, $record );
		return is_wp_error( $result ) ? $meta : $result;
	}

	/**
	 * Converts an image that is already in the library. Old files stay, so existing addresses keep working.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|\WP_Error The new record.
	 */
	public static function optimize( int $id ) {
		$meta   = wp_get_attachment_metadata( $id, true );
		$record = self::record( $id );
		if ( 'optimized' === ( $record['status'] ?? '' ) ) {
			return $record;
		}
		if ( ! self::supported() ) {
			return new \WP_Error( 'lfst_no_webp', __( 'This server cannot create WebP images. Ask your host to enable WebP in the PHP GD or Imagick extension.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			self::save_record( $id, array( 'status' => 'failed', 'reason' => 'unreadable' ) );
			return self::record( $id );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		delete_post_meta( $id, self::PENDING );
		$result = self::convert( $id, $meta, false, $record );
		if ( ! is_wp_error( $result ) ) {
			wp_update_attachment_metadata( $id, $result );
		}
		return self::record( $id );
	}

	/**
	 * What was done to an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed> Empty when nothing was done.
	 */
	public static function record( int $id ): array {
		$record = get_post_meta( $id, self::META, true );
		return is_array( $record ) ? $record : array();
	}

	/**
	 * Saves what was done to an attachment.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $record Record.
	 * @return void
	 */
	private static function save_record( int $id, array $record ): void {
		update_post_meta( $id, self::META, wp_slash( $record ) );
	}

	/**
	 * Explains a result.
	 *
	 * @param string $reason Reason code from a record.
	 * @return string
	 */
	public static function reason( string $reason ): string {
		$reasons = array(
			'smaller'    => __( 'The current files are already smaller than WebP versions would be.', 'liteforge-site-tools' ),
			'looks'      => __( 'A WebP version looked visibly different, so the current files stay.', 'liteforge-site-tools' ),
			'animated'   => __( 'Animated images are left alone.', 'liteforge-site-tools' ),
			'cmyk'       => __( 'This image uses print colours (CMYK), which would change. Save it as RGB and upload it again.', 'liteforge-site-tools' ),
			'site_icon'  => __( 'This is the site icon. Some devices need it as PNG, so it is left alone.', 'liteforge-site-tools' ),
			'unreadable' => __( 'The image file is missing or damaged.', 'liteforge-site-tools' ),
			'memory'     => __( 'The image is too large for the memory PHP may use on this server.', 'liteforge-site-tools' ),
			'stopped'    => __( 'The server stopped while converting this image, usually because of a time or memory limit.', 'liteforge-site-tools' ),
			'write'      => __( 'A converted file could not be saved. Check that the uploads folder is writable and the disk is not full.', 'liteforge-site-tools' ),
		);
		return $reasons[ $reason ] ?? '';
	}

	/**
	 * Why an image cannot be converted.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $path File to read.
	 * @return string Reason code, or an empty string when it can be converted.
	 */
	private static function obstacle( int $id, string $path ): string {
		$size = is_file( $path ) ? wp_getimagesize( $path ) : false;
		if ( ! $size || ! in_array( $size['mime'], self::SOURCES, true ) ) {
			return 'unreadable';
		}
		if ( 'site-icon' === get_post_meta( $id, '_wp_attachment_context', true ) || (int) get_option( 'site_icon' ) === $id ) {
			return 'site_icon';
		}
		if ( 4 === ( $size['channels'] ?? 3 ) && 'image/jpeg' === $size['mime'] ) {
			return 'cmyk';
		}
		if ( 'image/png' === $size['mime'] && Image_File::is_animated_png( $path ) ) {
			return 'animated';
		}
		return Image_File::fits_memory( $size[0] * $size[1] ) ? '' : 'memory';
	}

	/**
	 * Converts the files of one attachment.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $meta   Current metadata.
	 * @param bool                 $is_new Whether nothing can link to the current files yet, so replaced ones can go.
	 * @param array<string, mixed> $record Earlier record, whose file names are reused.
	 * @return array<string, mixed>|\WP_Error New metadata.
	 */
	private static function convert( int $id, array $meta, bool $is_new, array $record ) {
		$uploads = wp_get_upload_dir();
		$main    = trailingslashit( $uploads['basedir'] ) . $meta['file'];
		$dir     = trailingslashit( dirname( $main ) );
		$source  = $main;
		// After an edit in WordPress the first upload no longer shows the same picture.
		if ( ! empty( $meta['original_image'] ) && ! get_post_meta( $id, '_wp_attachment_backup_sizes', true ) && is_file( $dir . wp_basename( $meta['original_image'] ) ) ) {
			$source = $dir . wp_basename( $meta['original_image'] );
		}
		// A photo converted by WordPress itself, such as HEIC, keeps an original that cannot be read here.
		if ( $source !== $main && ! in_array( wp_get_image_mime( $source ), self::SOURCES, true ) ) {
			$source = $main;
		}
		$obstacle = self::obstacle( $id, $source );
		if ( $obstacle ) {
			self::save_record( $id, array( 'status' => 'unreadable' === $obstacle ? 'failed' : 'skipped', 'reason' => $obstacle ) );
			return new \WP_Error( 'lfst_' . $obstacle, self::reason( $obstacle ) );
		}

		$stage = self::staging_directory();
		if ( ! $stage ) {
			self::save_record( $id, array( 'status' => 'failed', 'reason' => 'write' ) );
			return new \WP_Error( 'lfst_write', self::reason( 'write' ) );
		}
		add_filter( 'image_editor_output_format', array( self::class, 'output_format' ), PHP_INT_MAX );
		add_filter( 'wp_editor_set_quality', array( self::class, 'quality' ), PHP_INT_MAX, 2 );
		try {
			list( $made, $reasons ) = self::make_files( $source, $main, $meta, $stage );
			if ( ! $made ) {
				$reason = in_array( 'looks', $reasons, true ) ? 'looks' : ( $reasons[0] ?? 'smaller' );
				self::save_record( $id, array( 'status' => in_array( $reason, array( 'unreadable', 'write' ), true ) ? 'failed' : 'kept', 'reason' => $reason ) );
				return new \WP_Error( 'lfst_kept', self::reason( $reason ) );
			}
			$new = self::install_files( $id, $made, $meta, $source, $is_new, $record );
		} finally {
			remove_filter( 'image_editor_output_format', array( self::class, 'output_format' ), PHP_INT_MAX );
			remove_filter( 'wp_editor_set_quality', array( self::class, 'quality' ), PHP_INT_MAX );
			foreach ( (array) glob( $stage . '*' ) as $file ) {
				wp_delete_file( $file );
			}
			rmdir( $stage ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Empty temporary directory.
		}
		return $new;
	}

	/**
	 * Creates an empty private directory for unfinished files.
	 *
	 * @return string Path with trailing slash, or an empty string.
	 */
	public static function staging_directory(): string {
		$path = trailingslashit( get_temp_dir() ) . 'lfst-media-' . wp_generate_password( 16, false ) . '/';
		return wp_mkdir_p( $path ) ? $path : '';
	}

	/**
	 * Makes the image editor write WebP.
	 *
	 * @return array<string, string>
	 */
	public static function output_format(): array {
		return array_fill_keys( self::SOURCES, 'image/webp' );
	}

	/**
	 * Applies the quality setting to WebP files made here.
	 *
	 * @param int    $quality Quality chosen by WordPress.
	 * @param string $mime    Type being written.
	 * @return int
	 */
	public static function quality( $quality, $mime ) {
		return 'image/webp' === $mime ? (int) self::settings()['quality'] : $quality;
	}

	/**
	 * Makes a WebP version of the main file and of each size, and drops those that are not better.
	 *
	 * @param string               $source Best available picture.
	 * @param string               $main   Current main file.
	 * @param array<string, mixed> $meta   Current metadata.
	 * @param string               $stage  Directory for new files.
	 * @return array{0: array<string, array<string, mixed>>, 1: string[]} New files by current file name, and reasons for the others.
	 */
	private static function make_files( string $source, string $main, array $meta, string $stage ): array {
		$dir        = trailingslashit( dirname( $main ) );
		$max        = (int) self::settings()['max_dimension'];
		$registered = wp_get_registered_image_subsizes();
		$candidates = array();
		$reasons    = array();

		// Editors write sizes next to the file they opened, so a copy keeps unfinished files out of the uploads folder.
		$copy = $stage . 'image.' . ( 'image/png' === wp_get_image_mime( $source ) ? 'png' : 'jpg' );
		if ( ! copy( $source, $copy ) ) {
			return array( array(), array( 'write' ) );
		}
		if ( str_ends_with( $copy, '.png' ) ) {
			Image_File::expand_palette( $copy );
		}
		$editor = self::open( $copy );
		if ( is_wp_error( $editor ) ) {
			return array( array(), array( 'unreadable' ) );
		}
		foreach ( $meta['sizes'] ?? array() as $name => $size ) {
			$file = wp_basename( $size['file'] );
			if ( isset( $candidates[ $file ] ) || ! in_array( $size['mime-type'] ?? '', self::SOURCES, true ) || ! is_file( $dir . $file ) ) {
				continue;
			}
			$made = isset( $registered[ $name ] ) ? $editor->make_subsize( $registered[ $name ] ) : null; // @phpstan-ignore method.notFound (Both editors of WordPress have it.)
			if ( is_array( $made ) && (int) $made['width'] === (int) $size['width'] && (int) $made['height'] === (int) $size['height'] ) {
				$candidates[ $file ] = array( 'path' => $stage . $made['file'] ) + $made;
				continue;
			}
			// The size is no longer registered or was cropped by hand, so the existing file is the only model.
			$other = self::open( $dir . $file );
			$saved = is_wp_error( $other ) ? $other : $other->save( $stage . 'other-' . count( $candidates ) . '.webp', 'image/webp' );
			if ( ! is_wp_error( $saved ) ) {
				$candidates[ $file ] = $saved;
			}
			unset( $other );
		}
		$size = $editor->get_size();
		if ( $max && max( $size ) > $max ) {
			$editor->resize( $max, $max );
		}
		$saved = $editor->save( $stage . 'main.webp', 'image/webp' );
		unset( $editor );
		if ( is_wp_error( $saved ) ) {
			return array( array(), array( 'write' ) );
		}
		$candidates[ wp_basename( $main ) ] = $saved;

		$profile = Image_File::colour_profile( $source, (string) wp_get_image_mime( $source ) );
		foreach ( $candidates as $file => $candidate ) {
			$reason = self::judge( $dir . $file, $candidate['path'], $profile );
			if ( $reason ) {
				$reasons[] = $reason;
				unset( $candidates[ $file ] );
			} else {
				$candidates[ $file ]['filesize'] = wp_filesize( $candidate['path'] );
			}
		}
		return array( $candidates, $reasons );
	}

	/**
	 * Opens a picture and turns it upright.
	 *
	 * @param string $path File path.
	 * @return \WP_Image_Editor|\WP_Error
	 */
	public static function open( string $path ) {
		$editor = wp_get_image_editor( $path );
		if ( ! is_wp_error( $editor ) ) {
			$turned = $editor->maybe_exif_rotate();
			if ( is_wp_error( $turned ) ) {
				return $turned;
			}
		}
		return $editor;
	}

	/**
	 * Decides whether a WebP file replaces the current file. Tries a pixel-exact version of a PNG when needed.
	 *
	 * @param string $current   Current file.
	 * @param string $candidate WebP file, rewritten in place.
	 * @param string $profile   Colour profile of the original.
	 * @return string Empty to use the WebP file, or the reason to keep the current file.
	 */
	private static function judge( string $current, string $candidate, string $profile ): string {
		clearstatcache();
		$limit = wp_filesize( $current ) * ( 1 - self::MIN_SAVING );
		$clean = Image_File::clean_webp( $candidate, $profile );
		$small = $clean && wp_filesize( $candidate ) < $limit;
		$same  = $small && Image_File::looks_same( $current, $candidate );
		if ( $small && $same ) {
			return '';
		}
		if ( 'image/png' === wp_get_image_mime( $current ) && Image_File::lossless_webp( $current, $candidate ) && Image_File::clean_webp( $candidate, $profile ) ) {
			clearstatcache();
			if ( wp_filesize( $candidate ) > 0 && wp_filesize( $candidate ) < $limit ) {
				return '';
			}
		}
		if ( ! $clean ) {
			return 'write';
		}
		return $small ? 'looks' : 'smaller';
	}

	/**
	 * Moves a file, across disks when necessary.
	 *
	 * @param string $from Current path.
	 * @param string $to   New path. An existing file is replaced.
	 * @return bool
	 */
	public static function move( string $from, string $to ): bool {
		// Copying gives the file the owner and permissions of its new folder.
		$copied = @copy( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- The caller reports a failure.
		if ( $copied ) {
			$stat = stat( dirname( $to ) );
			@chmod( $to, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- Not possible on every file system.
			wp_delete_file( $from );
		}
		return $copied;
	}

	/**
	 * Puts converted files in place and updates the attachment.
	 *
	 * @param int                                 $id     Attachment ID.
	 * @param array<string, array<string, mixed>> $made   New files by current file name.
	 * @param array<string, mixed>                $meta   Current metadata.
	 * @param string                              $source Best available picture.
	 * @param bool                                $is_new Whether replaced files can be deleted.
	 * @param array<string, mixed>                $record Earlier record.
	 * @return array<string, mixed>|\WP_Error New metadata.
	 */
	private static function install_files( int $id, array $made, array $meta, string $source, bool $is_new, array $record ) {
		$uploads   = wp_get_upload_dir();
		$subdir    = '.' === dirname( $meta['file'] ) ? '' : trailingslashit( dirname( $meta['file'] ) );
		$dir       = trailingslashit( $uploads['basedir'] ) . $subdir;
		$main      = wp_basename( $meta['file'] );
		$old       = $meta;
		$before    = self::served_bytes( $dir, $meta );
		$names     = self::new_names( $dir, array_keys( $made ), $record['suffix'] ?? null );
		$installed = array();
		foreach ( $names['files'] as $file => $name ) {
			if ( ! self::move( $made[ $file ]['path'], $dir . $name ) ) {
				array_map( static fn( $done ) => wp_delete_file( $dir . $done ), $installed );
				self::save_record( $id, array( 'status' => 'failed', 'reason' => 'write' ) );
				return new \WP_Error( 'lfst_write', self::reason( 'write' ) );
			}
			$installed[] = $name;
		}

		foreach ( $meta['sizes'] ?? array() as $size => $data ) {
			$file = wp_basename( $data['file'] );
			if ( isset( $made[ $file ] ) ) {
				$meta['sizes'][ $size ] = array(
					'file'      => $names['files'][ $file ],
					'width'     => $made[ $file ]['width'],
					'height'    => $made[ $file ]['height'],
					'mime-type' => 'image/webp',
					'filesize'  => $made[ $file ]['filesize'],
				);
			}
		}
		$old_mime = (string) get_post_mime_type( $id );
		if ( isset( $made[ $main ] ) ) {
			$meta['file']     = $subdir . $names['files'][ $main ];
			$meta['width']    = $made[ $main ]['width'];
			$meta['height']   = $made[ $main ]['height'];
			$meta['filesize'] = $made[ $main ]['filesize'];
			if ( ! empty( $meta['image_meta']['orientation'] ) ) {
				$meta['image_meta']['orientation'] = 1;
			}
			$meta['original_image'] = $meta['original_image'] ?? $main;
			self::set_main_file( $id, $dir . $names['files'][ $main ], 'image/webp' );
		}

		$replaced = array_map( 'strval', array_keys( $made ) );
		if ( $is_new ) {
			$removable = array_diff( $replaced, array( wp_basename( $source ) ), self::file_names( $meta ) );
			if ( ! self::settings()['keep_original'] && ! empty( $meta['original_image'] ) ) {
				$removable[] = wp_basename( $meta['original_image'] );
				unset( $meta['original_image'] );
			}
			foreach ( $removable as $file ) {
				wp_delete_file( $dir . wp_basename( $file ) );
			}
			$replaced = array_diff( $replaced, $removable );
		}
		$after  = self::served_bytes( $dir, $meta );
		$record = array(
			'status'  => 'optimized',
			'time'    => time(),
			'before'  => $before,
			'after'   => $after,
			'suffix'  => $names['suffix'],
			'made'    => $installed,
			'kept'    => array_values( $replaced ),
			// New uploads are restored by creating their sizes again, older ones by returning to the exact files.
			'old'     => $is_new ? null : $old,
			'mime'    => $old_mime,
			'restore' => ! empty( $meta['original_image'] ) || ! isset( $made[ $main ] ),
		);
		self::save_record( $id, $record );
		update_post_meta( $id, self::BEFORE, $before );
		update_post_meta( $id, self::AFTER, $after );
		self::remember_names( $id, $subdir, array_merge( self::file_names( $old ), $installed ) );
		return $meta;
	}

	/**
	 * Chooses names for converted files. The dimensions stay in the name, so responsive images keep working.
	 *
	 * @param string      $dir    Directory with trailing slash.
	 * @param string[]    $files  Current file names.
	 * @param string|null $suffix Suffix used for the same attachment before, whose files may be replaced.
	 * @return array{suffix: string, files: array<string, string>}
	 */
	private static function new_names( string $dir, array $files, ?string $suffix ): array {
		$number = 0;
		do {
			$add   = $suffix ?? ( $number ? "-{$number}" : '' );
			$names = array();
			$taken = false;
			foreach ( $files as $file ) {
				$name           = pathinfo( $file, PATHINFO_FILENAME );
				$name           = preg_match( '/^(.+)(-\d+x\d+)$/', $name, $parts ) ? $parts[1] . $add . $parts[2] : $name . $add;
				$names[ $file ] = $name . '.webp';
				$taken          = $taken || ( null === $suffix && file_exists( $dir . $name . '.webp' ) );
			}
			++$number;
		} while ( $taken );
		return array(
			'suffix' => $add,
			'files'  => $names,
		);
	}

	/**
	 * Names of the files listed in metadata, without the kept original.
	 *
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return string[]
	 */
	public static function file_names( array $meta ): array {
		$names = array_map( 'wp_basename', array_column( $meta['sizes'] ?? array(), 'file' ) );
		if ( ! empty( $meta['file'] ) ) {
			array_unshift( $names, wp_basename( $meta['file'] ) );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Adds up the size of the files visitors can be sent. The kept original is not one of them.
	 *
	 * @param string               $dir  Directory with trailing slash.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return int
	 */
	private static function served_bytes( string $dir, array $meta ): int {
		clearstatcache();
		return array_sum( array_map( static fn( $file ) => is_file( $dir . $file ) ? filesize( $dir . $file ) : 0, self::file_names( $meta ) ) );
	}

	/**
	 * Remembers which file names belonged to an attachment, so old addresses can be traced back to it.
	 *
	 * @param int      $id     Attachment ID.
	 * @param string   $subdir Folder below uploads, with trailing slash.
	 * @param string[] $files  File names.
	 * @return void
	 */
	private static function remember_names( int $id, string $subdir, array $files ): void {
		$known = get_post_meta( $id, self::STEM );
		foreach ( array_unique( array_map( array( self::class, 'stem' ), $files ) ) as $stem ) {
			if ( ! in_array( $subdir . $stem, $known, true ) ) {
				add_post_meta( $id, self::STEM, wp_slash( $subdir . $stem ) );
			}
		}
	}

	/**
	 * Removes the size and extension from a file name.
	 *
	 * @param string $file File name or path.
	 * @return string
	 */
	public static function stem( string $file ): string {
		return (string) preg_replace( '/(-scaled|-rotated)?(-\d+x\d+)?\.[a-z0-9]+$/i', '', $file );
	}

	/**
	 * Points an attachment at another main file.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $path File path.
	 * @param string $mime File type.
	 * @return void
	 */
	public static function set_main_file( int $id, string $path, string $mime ): void {
		global $wpdb;
		update_attached_file( $id, $path );
		if ( get_post_mime_type( $id ) !== $mime ) {
			// Not wp_update_post(): this can run while WordPress is still creating the attachment.
			$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $mime ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( $id );
		}
	}

	/**
	 * Corrects the type in the response to an upload, which WordPress prepares from data read before the conversion.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post          $post     Attachment.
	 * @return \WP_REST_Response
	 */
	public static function refresh_type( $response, $post ) {
		$data = $response->get_data();
		$mime = get_post_mime_type( $post->ID );
		if ( isset( $data['mime_type'] ) && $mime && $data['mime_type'] !== $mime ) {
			$data['mime_type'] = $mime;
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Runs code while new uploads are left as they are.
	 *
	 * @param callable $callback Code to run.
	 * @return mixed Return value of the callback.
	 */
	public static function without_conversion( callable $callback ) {
		++self::$suspended;
		try {
			return $callback();
		} finally {
			--self::$suspended;
		}
	}

	/**
	 * Goes back to the files used before the conversion.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|\WP_Error The new record.
	 */
	public static function restore( int $id ) {
		$record = self::record( $id );
		if ( 'optimized' !== ( $record['status'] ?? '' ) ) {
			return new \WP_Error( 'lfst_not_converted', __( 'This image has not been converted, so there is nothing to restore.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
		}
		$meta   = (array) wp_get_attachment_metadata( $id, true );
		$dir    = trailingslashit( dirname( (string) get_attached_file( $id, true ) ) );
		$subdir = '.' === dirname( $meta['file'] ) ? '' : trailingslashit( dirname( $meta['file'] ) );
		$old    = $record['old'] ?? null;
		if ( $old && ! array_filter( self::file_names( $old ), static fn( $file ) => ! is_file( $dir . $file ) ) ) {
			self::set_main_file( $id, $dir . wp_basename( $old['file'] ), $record['mime'] );
			wp_update_attachment_metadata( $id, $old );
		} else {
			$source = $dir . wp_basename( $meta['original_image'] ?? $meta['file'] );
			$mime   = is_file( $source ) ? (string) wp_get_image_mime( $source ) : '';
			if ( ! in_array( $mime, self::SOURCES, true ) ) {
				return new \WP_Error( 'lfst_no_original', __( 'The original file was not kept, so it cannot be restored.', 'liteforge-site-tools' ), array( 'status' => 409 ) );
			}
			require_once ABSPATH . 'wp-admin/includes/image.php';
			self::set_main_file( $id, $source, $mime );
			$old = self::without_conversion( static fn() => wp_generate_attachment_metadata( $id, $source ) );
			wp_update_attachment_metadata( $id, $old );
		}

		// A page may use a converted file by now. Such files stay until the attachment is deleted.
		$current = self::file_names( (array) wp_get_attachment_metadata( $id, true ) );
		$made    = array_values( array_diff( $record['made'], $current ) );
		$in_use  = $made && Usage::has_address( array_map( static fn( $file ) => $subdir . $file, $made ) );
		if ( $in_use ) {
			self::keep_extra( $id, array_map( static fn( $file ) => $subdir . $file, $made ) );
		} else {
			array_map( static fn( $file ) => wp_delete_file( $dir . $file ), $made );
		}
		$record = array(
			'status' => 'restored',
			'time'   => time(),
			'suffix' => $record['suffix'],
			'was'    => $meta,
			'in_use' => $in_use,
		);
		self::save_record( $id, $record );
		delete_post_meta( $id, self::BEFORE );
		delete_post_meta( $id, self::AFTER );
		self::remember_names( $id, $subdir, $current );
		return $record;
	}

	/**
	 * Records files that belong to an attachment but not to its metadata.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $paths Paths below the uploads folder.
	 * @return void
	 */
	public static function keep_extra( int $id, array $paths ): void {
		$known = get_post_meta( $id, self::EXTRA, true );
		update_post_meta( $id, self::EXTRA, wp_slash( array_values( array_unique( array_merge( is_array( $known ) ? $known : array(), $paths ) ) ) ) );
	}

	/**
	 * Every file that belongs to an attachment, as paths below the uploads folder.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	public static function all_files( int $id ): array {
		$meta   = (array) wp_get_attachment_metadata( $id, true );
		$record = self::record( $id );
		$main   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$subdir = '.' === dirname( $main ) ? '' : trailingslashit( dirname( $main ) );
		$names  = array_merge( self::file_names( $meta ), $record['kept'] ?? array(), $record['made'] ?? array(), self::file_names( $record['old'] ?? array() ) );
		$names  = array_merge( $names, array_filter( array( $meta['original_image'] ?? '' ) ), array_column( (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ), 'file' ) );
		$paths  = array_map( static fn( $name ) => $subdir . wp_basename( $name ), $names );
		$extra  = get_post_meta( $id, self::EXTRA, true );
		return array_values( array_unique( array_filter( array_merge( array( $main ), $paths, is_array( $extra ) ? $extra : array() ) ) ) );
	}

	/**
	 * Deletes kept originals and other extra files together with their attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public static function delete_files( $id ): void {
		if ( ! self::record( $id ) && ! get_post_meta( $id, self::EXTRA, true ) ) {
			return;
		}
		$base = wp_get_upload_dir()['basedir'];
		foreach ( self::all_files( $id ) as $file ) {
			if ( ! path_is_absolute( $file ) && 0 === validate_file( $file ) ) {
				wp_delete_file_from_directory( trailingslashit( $base ) . $file, $base );
			}
		}
	}

	/**
	 * Library totals for the settings screen.
	 *
	 * @return array{convertible: int, optimized: int, other: int, before: int, after: int}
	 */
	public static function totals(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Totals over the library; table names only.
		$convertible = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type IN ( 'image/jpeg', 'image/png' )" );
		$handled     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT p.ID ) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.post_mime_type IN ( 'image/jpeg', 'image/png' )", self::META ) );
		// Some images get WebP sizes while the largest file stays as it was.
		$partly = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT p.ID ) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.post_mime_type IN ( 'image/jpeg', 'image/png' )", self::BEFORE ) );
		$before = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS items, SUM( meta_value ) AS bytes FROM {$wpdb->postmeta} WHERE meta_key = %s", self::BEFORE ) );
		$after  = $wpdb->get_var( $wpdb->prepare( "SELECT SUM( meta_value ) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::AFTER ) );
		// phpcs:enable
		return array(
			'convertible' => max( 0, $convertible - $handled ),
			'other'       => max( 0, $handled - $partly ),
			'optimized'   => (int) $before->items,
			'before'      => (int) $before->bytes,
			'after'       => (int) $after,
		);
	}
}
