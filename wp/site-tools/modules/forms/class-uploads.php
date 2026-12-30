<?php
/**
 * File fields.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Checks uploaded files and keeps them away from visitors.
 */
final class Uploads {

	/**
	 * Accepted extensions and the content types each may have.
	 */
	public const TYPES = array(
		'pdf'  => array( 'application/pdf' ),
		'jpg'  => array( 'image/jpeg' ),
		'png'  => array( 'image/png' ),
		'webp' => array( 'image/webp' ),
		'gif'  => array( 'image/gif' ),
		'txt'  => array( 'text/plain' ),
		'docx' => array( 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream' ),
		'xlsx' => array( 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream' ),
		'odt'  => array( 'application/vnd.oasis.opendocument.text' ),
	);

	private const DIR_OPTION = 'lfst_forms_upload_dir';

	/**
	 * Extensions a field accepts: the owner's list, narrowed by the field's own "accept" value.
	 *
	 * @param array<string, mixed> $field Field attributes.
	 * @return string[]
	 */
	public static function allowed( array $field ): array {
		$allowed = array_values( array_intersect( array_keys( self::TYPES ), Forms_Module::settings()['uploadTypes'] ) );
		$accept  = array_filter( array_map( 'trim', explode( ',', strtolower( $field['accept'] ) ) ) );
		if ( ! $accept ) {
			return $allowed;
		}
		return array_values(
			array_filter(
				$allowed,
				static function ( string $ext ) use ( $accept ): bool {
					$mime = self::TYPES[ $ext ][0];
					return array_intersect( $accept, array( '.' . $ext, $mime, strtok( $mime, '/' ) . '/*' ) ) || ( 'jpg' === $ext && in_array( '.jpeg', $accept, true ) );
				}
			)
		);
	}

	/**
	 * Largest accepted file.
	 *
	 * @return int Bytes.
	 */
	public static function max_bytes(): int {
		return (int) min( Forms_Module::settings()['uploadMaxMb'] * MB_IN_BYTES, wp_max_upload_size() );
	}

	/**
	 * Checks one uploaded file by size and content.
	 *
	 * @param array<string, mixed> $file  Entry from the request's file list.
	 * @param array<string, mixed> $field Field attributes.
	 * @return array{name: string, path: string, mime: string, size: int}|\WP_Error
	 */
	public static function check( array $file, array $field ) {
		$error = is_int( $file['error'] ?? null ) ? $file['error'] : UPLOAD_ERR_NO_FILE;
		/* translators: %s: file size, for example 5 MB. */
		$too_large = new \WP_Error( 'size', sprintf( __( 'Choose a file smaller than %s.', 'liteforge-site-tools' ), size_format( self::max_bytes() ) ) );
		if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return $too_large;
		}
		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new \WP_Error( 'upload', __( 'The file did not arrive. Choose it again.', 'liteforge-site-tools' ) );
		}
		$size = (int) filesize( $file['tmp_name'] );
		if ( $size > self::max_bytes() ) {
			return $too_large;
		}
		$allowed = self::allowed( $field );
		$name    = sanitize_file_name( (string) $file['name'] );
		$ext     = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$ext     = 'jpeg' === $ext ? 'jpg' : $ext;
		$mime    = self::content_type( $file['tmp_name'] );
		if ( 0 === $size || ! in_array( $ext, $allowed, true ) || ! in_array( $mime, self::TYPES[ $ext ], true ) || ! self::has_office_marker( $file['tmp_name'], $ext ) ) {
			/* translators: %s: list of file types, for example PDF, JPG. */
			return new \WP_Error( 'type', $allowed ? sprintf( __( 'Choose a file of one of these types: %s.', 'liteforge-site-tools' ), strtoupper( implode( ', ', $allowed ) ) ) : __( 'This form does not accept files.', 'liteforge-site-tools' ) );
		}
		return array(
			'name' => pathinfo( $name, PATHINFO_FILENAME ) . '.' . $ext,
			'path' => $file['tmp_name'],
			'mime' => self::TYPES[ $ext ][0],
			'size' => $size,
		);
	}

	/**
	 * Type of a file from its content. Empty, and therefore refused, when PHP cannot tell.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	private static function content_type( string $path ): string {
		return class_exists( 'finfo' ) ? (string) ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $path ) : '';
	}

	/**
	 * Whether a file with an Office extension is an Office document rather than any zip archive.
	 *
	 * @param string $path File path.
	 * @param string $ext  Extension.
	 * @return bool
	 */
	private static function has_office_marker( string $path, string $ext ): bool {
		if ( ! in_array( $ext, array( 'docx', 'xlsx' ), true ) ) {
			return true;
		}
		$data = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return str_starts_with( $data, "PK\x03\x04" ) && str_contains( $data, '[Content_Types].xml' ) && str_contains( $data, 'docx' === $ext ? 'word/' : 'xl/' );
	}

	/**
	 * Moves a checked upload into private storage under a random name.
	 *
	 * @param array<string, mixed> $file Result of check().
	 * @return string Stored name, or an empty string on failure.
	 */
	public static function store( array $file ): string {
		$dir  = self::directory( true );
		$name = bin2hex( random_bytes( 16 ) ) . '.bin';
		// phpcs:ignore Generic.PHP.ForbiddenFunctions, WordPress.WP.AlternativeFunctions
		return '' !== $dir && move_uploaded_file( $file['path'], $dir . '/' . $name ) ? $name : '';
	}

	/**
	 * Full path of a stored file.
	 *
	 * @param string $name Stored name.
	 * @return string Path, or an empty string when the name is not one of ours or the file is gone.
	 */
	public static function path( string $name ): string {
		$dir = self::directory( false );
		return '' !== $dir && preg_match( '/^[0-9a-f]{32}\.bin$/', $name ) && is_file( $dir . '/' . $name ) ? $dir . '/' . $name : '';
	}

	/**
	 * Deletes a stored file.
	 *
	 * @param string $name Stored name.
	 * @return void
	 */
	public static function delete( string $name ): void {
		$path = self::path( $name );
		if ( '' !== $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Private storage directory.
	 *
	 * The default is inside uploads, the only place WordPress can be sure to write. Apache and IIS are told to refuse
	 * access. Other servers ignore those files, so the directory name is also random and cannot be guessed.
	 *
	 * @param bool $create Whether to create it.
	 * @return string Path without a trailing slash, or an empty string.
	 */
	private static function directory( bool $create ): string {
		$suffix = (string) get_option( self::DIR_OPTION, '' );
		if ( '' === $suffix && $create ) {
			$suffix = bin2hex( random_bytes( 16 ) );
			update_option( self::DIR_OPTION, $suffix, false );
		}
		/**
		 * Filters where form uploads are kept. Return a path outside the web root when your server allows it.
		 *
		 * @param string $dir Absolute path.
		 */
		$dir = untrailingslashit( (string) apply_filters( 'lfst_form_upload_dir', '' === $suffix ? '' : wp_upload_dir( null, false )['basedir'] . '/lfst-private-' . $suffix ) );
		if ( '' === $dir || ! $create ) {
			return $dir;
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
		);
		foreach ( $guards as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		return $dir;
	}
}
