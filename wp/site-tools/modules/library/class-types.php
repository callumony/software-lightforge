<?php
/**
 * File types.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

/**
 * Decides from the name alone how a file is shown. What the browser claimed during the upload is never used.
 */
final class Types {

	/** Kind and content type for each extension that a viewer or a page can use. */
	private const KNOWN = array(
		'jpg'      => array( 'image', 'image/jpeg' ),
		'jpeg'     => array( 'image', 'image/jpeg' ),
		'png'      => array( 'image', 'image/png' ),
		'gif'      => array( 'image', 'image/gif' ),
		'webp'     => array( 'image', 'image/webp' ),
		'avif'     => array( 'image', 'image/avif' ),
		'bmp'      => array( 'image', 'image/bmp' ),
		'ico'      => array( 'image', 'image/x-icon' ),
		'svg'      => array( 'image', 'image/svg+xml' ),
		'mp4'      => array( 'video', 'video/mp4' ),
		'm4v'      => array( 'video', 'video/mp4' ),
		'webm'     => array( 'video', 'video/webm' ),
		'ogv'      => array( 'video', 'video/ogg' ),
		'mov'      => array( 'video', 'video/quicktime' ),
		'mp3'      => array( 'audio', 'audio/mpeg' ),
		'm4a'      => array( 'audio', 'audio/mp4' ),
		'aac'      => array( 'audio', 'audio/aac' ),
		'ogg'      => array( 'audio', 'audio/ogg' ),
		'oga'      => array( 'audio', 'audio/ogg' ),
		'opus'     => array( 'audio', 'audio/ogg' ),
		'wav'      => array( 'audio', 'audio/wav' ),
		'flac'     => array( 'audio', 'audio/flac' ),
		'pdf'      => array( 'pdf', 'application/pdf' ),
		'html'     => array( 'html', 'text/html' ),
		'htm'      => array( 'html', 'text/html' ),
		'md'       => array( 'markdown', 'text/plain' ),
		'markdown' => array( 'markdown', 'text/plain' ),
		'css'      => array( 'text', 'text/css' ),
		'js'       => array( 'text', 'text/javascript' ),
		'mjs'      => array( 'text', 'text/javascript' ),
		'json'     => array( 'text', 'application/json' ),
		'map'      => array( 'text', 'application/json' ),
		'vtt'      => array( 'text', 'text/vtt' ),
		'woff'     => array( 'font', 'font/woff' ),
		'woff2'    => array( 'font', 'font/woff2' ),
		'ttf'      => array( 'font', 'font/ttf' ),
		'otf'      => array( 'font', 'font/otf' ),
		'eot'      => array( 'font', 'application/vnd.ms-fontobject' ),
	);

	/** Other extensions that are plain text. */
	private const TEXT = array( 'txt', 'text', 'log', 'csv', 'tsv', 'xml', 'xhtml', 'yml', 'yaml', 'toml', 'ini', 'conf', 'cfg', 'env', 'srt', 'tex', 'rst', 'diff', 'patch', 'sql', 'sh', 'bash', 'bat', 'cmd', 'ps1', 'php', 'phtml', 'inc', 'py', 'rb', 'pl', 'lua', 'go', 'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'hpp', 'cs', 'ts', 'tsx', 'jsx', 'vue', 'svelte', 'scss', 'sass', 'less', 'htaccess', 'gitignore' );

	private const ARCHIVE  = array( 'zip', '7z', 'rar', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'zst' );
	private const DOCUMENT = array( 'doc', 'docx', 'odt', 'rtf', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp', 'pages', 'numbers', 'key', 'epub' );

	/**
	 * Kind of a file: image, video, audio, pdf, html, markdown, text, font, archive, document or other.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function kind( string $path ): string {
		$ext = Paths::extension( $path );
		return self::KNOWN[ $ext ][0] ?? match ( true ) {
			in_array( $ext, self::TEXT, true )     => 'text',
			in_array( $ext, self::ARCHIVE, true )  => 'archive',
			in_array( $ext, self::DOCUMENT, true ) => 'document',
			default                                => 'other',
		};
	}

	/**
	 * Content type for a page in the sandbox, which needs real types for its styles, scripts and fonts.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function mime( string $path ): string {
		return self::KNOWN[ Paths::extension( $path ) ][1] ?? ( 'text' === self::kind( $path ) ? 'text/plain; charset=utf-8' : 'application/octet-stream' );
	}

	/**
	 * Content type for showing a file at an address that uses the login cookie. Pages, styles and scripts are plain text
	 * there, so nothing uploaded can run as part of this site.
	 *
	 * @param string $path Path.
	 * @return string Empty when the file can only be downloaded.
	 */
	public static function inline( string $path ): string {
		return match ( self::kind( $path ) ) {
			'image', 'video', 'audio', 'pdf' => self::mime( $path ),
			'html', 'markdown', 'text'       => 'text/plain; charset=utf-8',
			default                          => '',
		};
	}

	/**
	 * Sums up the files of an item.
	 *
	 * Files that a page needs, such as styles and pictures, are marked as extra, so they do not clutter the contents
	 * list and do not count as something to finish.
	 *
	 * @param array<int, string> $paths Paths by file identifier.
	 * @return array{kind: string, extra: int[]} Kind of the item: empty, mixed, or a file kind.
	 */
	public static function summary( array $paths ): array {
		$kinds = array_map( array( self::class, 'kind' ), $paths );
		$extra = in_array( 'html', $kinds, true ) ? array_keys( array_filter( $kinds, static fn( string $kind ): bool => in_array( $kind, array( 'text', 'font', 'image' ), true ) ) ) : array();
		$main  = array_values( array_unique( array_diff_key( $kinds, array_flip( $extra ) ) ) );
		if ( ! $main ) {
			return array(
				'kind'  => 'empty',
				'extra' => array(),
			);
		}
		return array(
			'kind'  => 1 === count( $main ) ? $main[0] : 'mixed',
			'extra' => $extra,
		);
	}
}
