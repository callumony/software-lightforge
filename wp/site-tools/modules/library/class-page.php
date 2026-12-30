<?php
/**
 * HTML pages of an item.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Library;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares an uploaded page for a sandbox.
 *
 * Links between the files of an item are replaced by signed addresses. This works on every server, unlike addresses that
 * imitate folders. The page is never trusted: the sandbox and the policy hold even when a link is missed.
 */
final class Page {

	/** Largest page or style sheet whose links are replaced. */
	private const MAX = 20 * MB_IN_BYTES;

	/** Attributes that hold one address. */
	private const LINKS = array( 'src', 'href', 'xlink:href', 'poster', 'background', 'data' );

	/**
	 * Files of the item by lowercase path.
	 *
	 * @var array<string, int>
	 */
	private array $files = array();

	/**
	 * Folder that links start from.
	 *
	 * @var string
	 */
	private string $folder;

	/**
	 * Signed address without the file.
	 *
	 * @var string
	 */
	private string $address;

	/**
	 * Prepares the list of files.
	 *
	 * @param object                    $file   Page or style sheet.
	 * @param array<string, int|string> $signed Parameters of the signed address.
	 */
	public function __construct( object $file, array $signed ) {
		foreach ( Files::all( $file->item_id ) as $other ) {
			$this->files[ Paths::fold( $other->path ) ] = $other->id;
		}
		$this->folder  = Paths::parent( $file->path );
		$this->address = self::address( $signed );
	}

	/**
	 * Address that opens a file of an item without a cookie.
	 *
	 * @param array<string, int|string> $signed Parameters from Access::sign().
	 * @param int                       $file   File identifier, or 0 to leave the address open for one.
	 * @return string
	 */
	public static function address( array $signed, int $file = 0 ): string {
		return add_query_arg( array( 'action' => Delivery::PAGE ) + $signed, admin_url( 'admin-ajax.php' ) ) . '&file=' . ( $file ? $file : '' );
	}

	/**
	 * What a page in the sandbox may do. The same words go into the iframe and into the policy.
	 *
	 * Links to other websites may open in a new tab, which is then an ordinary tab. The page never gets the origin of
	 * this site, so it cannot read cookies or act as the person who is signed in.
	 *
	 * @param bool $scripts Whether the owner allows scripts for the item.
	 * @return string
	 */
	public static function sandbox( bool $scripts ): string {
		return 'allow-popups allow-popups-to-escape-sandbox' . ( $scripts ? ' allow-scripts' : '' );
	}

	/**
	 * Content security policy for a page. It can load files of its own item and nothing else.
	 *
	 * @param bool $scripts Whether the owner allows scripts for the item.
	 * @return string
	 */
	public static function policy( bool $scripts ): string {
		$own    = str_replace( array( ';', ',', ' ' ), array( '%3B', '%2C', '%20' ), admin_url( 'admin-ajax.php' ) );
		$origin = preg_match( '~^https?://[^/]+~', $own, $found ) ? $found[0] : "'self'";
		return implode(
			'; ',
			array(
				"default-src 'none'",
				"img-src {$own} data: blob:",
				"media-src {$own} data: blob:",
				"font-src {$own} data:",
				"style-src {$own} 'unsafe-inline'",
				$scripts ? "script-src {$own} 'unsafe-inline'" : "script-src 'none'",
				$scripts ? "connect-src {$own}" : "connect-src 'none'",
				"form-action 'none'",
				"base-uri 'none'",
				"frame-ancestors {$origin}",
				'sandbox ' . self::sandbox( $scripts ),
			)
		);
	}

	/**
	 * Whether a file is small enough to have its links replaced.
	 *
	 * @param object $file File.
	 * @return bool
	 */
	public static function fits( object $file ): bool {
		return $file->bytes <= self::MAX;
	}

	/**
	 * Turns a page into UTF-8, whatever it was saved in.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	private static function to_utf8( string $html ): string {
		$from = match ( true ) {
			str_starts_with( $html, "\xFF\xFE" ) => 'UTF-16LE',
			str_starts_with( $html, "\xFE\xFF" ) => 'UTF-16BE',
			default                              => '',
		};
		if ( '' === $from ) {
			if ( ! function_exists( 'mb_check_encoding' ) || mb_check_encoding( $html, 'UTF-8' ) ) {
				return $html;
			}
			$from  = preg_match( '/charset\s*=\s*["\']?\s*([a-z0-9_-]{2,40})/i', substr( $html, 0, 2048 ), $found ) ? $found[1] : 'Windows-1252';
			$known = array_map( 'strtolower', mb_list_encodings() );
			$from  = in_array( strtolower( $from ), $known, true ) ? $from : 'Windows-1252';
		}
		return (string) mb_convert_encoding( $html, 'UTF-8', $from );
	}

	/**
	 * Replaces the links of a page.
	 *
	 * @param string $html Page.
	 * @return string UTF-8.
	 */
	public function html( string $html ): string {
		$tags  = new \WP_HTML_Tag_Processor( self::to_utf8( $html ) );
		$based = false;
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'BASE' === $tag ) {
				$base = $tags->get_attribute( 'href' );
				if ( is_string( $base ) && ! $based ) {
					$path  = $this->path( $base );
					$based = true;
					if ( null !== $path ) {
						$this->folder = str_ends_with( $base, '/' ) || '' === $path ? $path : Paths::parent( $path );
					}
				}
				$tags->remove_attribute( 'href' );
				continue;
			}
			foreach ( self::LINKS as $name ) {
				$value = $tags->get_attribute( $name );
				if ( ! is_string( $value ) || ( 'data' === $name && 'OBJECT' !== $tag ) ) {
					continue;
				}
				$file = $this->find( $value );
				if ( $file ) {
					$tags->set_attribute( $name, $this->address . $file[0] . $file[1] );
				}
				if ( 'href' === $name && in_array( $tag, array( 'A', 'AREA' ), true ) ) {
					$this->aim( $tags, $value, $file ? $file[2] : '' );
				}
			}
			foreach ( array( 'srcset', 'imagesrcset' ) as $name ) {
				$value = $tags->get_attribute( $name );
				if ( is_string( $value ) ) {
					$tags->set_attribute( $name, $this->candidates( $value ) );
				}
			}
			$style = $tags->get_attribute( 'style' );
			if ( is_string( $style ) && preg_match( '/url\s*\(/i', $style ) ) {
				$tags->set_attribute( 'style', $this->css( $style ) );
			}
			if ( 'STYLE' === $tag ) {
				$css = $tags->get_modifiable_text();
				$new = $this->css( $css );
				if ( $new !== $css ) {
					$tags->set_modifiable_text( $new );
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Decides where a link opens. Pages of the item stay in the viewer. Everything else gets its own tab, because a
	 * sandbox can show neither a PDF nor most other websites.
	 *
	 * @param \WP_HTML_Tag_Processor $tags  Page, standing at the link.
	 * @param string                 $value Address in the page.
	 * @param string                 $path  Path of the file it leads to, or an empty string.
	 * @return void
	 */
	private function aim( \WP_HTML_Tag_Processor $tags, string $value, string $path ): void {
		if ( '' !== $path && 'html' === Types::kind( $path ) ) {
			$tags->remove_attribute( 'target' );
		} elseif ( '' !== $path || preg_match( '~^\s*(?:https?:)?//~i', $value ) ) {
			$tags->set_attribute( 'target', '_blank' );
			$tags->set_attribute( 'rel', 'noopener noreferrer' );
		}
	}

	/**
	 * Replaces the addresses in a list of pictures for different screens.
	 *
	 * @param string $value Attribute.
	 * @return string
	 */
	private function candidates( string $value ): string {
		$new = preg_replace_callback(
			'~(^|,|(?<=,))(\s*+)([^\s,]\S*+)~',
			function ( array $m ): string {
				$url  = rtrim( $m[3], ',' );
				$file = $this->find( $url );
				return $m[1] . $m[2] . ( $file ? $this->address . $file[0] : $url ) . substr( $m[3], strlen( $url ) );
			},
			$value
		);
		return $new ?? $value;
	}

	/**
	 * Replaces the addresses in styles.
	 *
	 * @param string $css Styles.
	 * @return string
	 */
	public function css( string $css ): string {
		$new = preg_replace_callback(
			'~(url\(\s*+)(?|"([^"\r\n]*+)"|\'([^\'\r\n]*+)\'|([^\s"\'();]++))|(@import\s++)(?|"([^"\r\n]*+)"|\'([^\'\r\n]*+)\')~i',
			function ( array $m ): string {
				list( $before, $url ) = isset( $m[3] ) ? array( $m[3], $m[4] ) : array( $m[1], $m[2] );
				$file                 = $this->find( $url );
				return $file ? "{$before}\"{$this->address}{$file[0]}{$file[1]}\"" : $m[0];
			},
			$css
		);
		return $new ?? $css;
	}

	/**
	 * Finds the file that an address in a page means.
	 *
	 * @param string $url Address.
	 * @return array{0: int, 1: string, 2: string}|null File identifier, fragment and path. Null when it is not a file of
	 *                                                  this item.
	 */
	private function find( string $url ): ?array {
		$url  = trim( $url );
		$path = '' === $url || '#' === $url[0] ? null : $this->path( $url );
		if ( null === $path ) {
			return null;
		}
		$hash = strpos( $url, '#' );
		foreach ( array( $path, "{$path}/index.html", "{$path}/index.htm", "{$path}.html" ) as $try ) {
			$key = Paths::fold( ltrim( $try, '/' ) );
			if ( isset( $this->files[ $key ] ) ) {
				return array( $this->files[ $key ], false === $hash ? '' : substr( $url, $hash ), $key );
			}
		}
		return null;
	}

	/**
	 * Path that an address means, seen from the page.
	 *
	 * @param string $url Address.
	 * @return string|null Null when it leads out of the item.
	 */
	private function path( string $url ): ?string {
		$url = trim( $url );
		if ( preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//)~i', $url ) ) {
			return null;
		}
		$path  = str_replace( '\\', '/', rawurldecode( (string) preg_replace( '/[?#].*$/s', '', $url ) ) );
		$parts = str_starts_with( $path, '/' ) || '' === $this->folder ? array() : explode( '/', $this->folder );
		foreach ( explode( '/', $path ) as $part ) {
			if ( '..' === $part ) {
				if ( ! $parts ) {
					return null;
				}
				array_pop( $parts );
			} elseif ( '' !== $part && '.' !== $part ) {
				$parts[] = $part;
			}
		}
		return implode( '/', $parts );
	}
}
