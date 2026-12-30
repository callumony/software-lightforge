<?php
/**
 * Policies as files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a policy as an HTML file that needs nothing else.
 */
final class Download {

	public const ACTION = 'lfst_policies_download';

	/**
	 * Address of a download.
	 *
	 * @param string $doc     Policy.
	 * @param int    $version Version, or 0 for the current text.
	 * @return string
	 */
	public static function url( string $doc, int $version = 0 ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'policy'   => $doc,
				'version'  => $version,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Sends the file.
	 *
	 * @return void
	 */
	public static function send(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'liteforge-site-tools' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$doc      = sanitize_key( $_GET['policy'] ?? '' );
		$id       = absint( $_GET['version'] ?? 0 );
		$policies = Writer::policies();
		$text     = isset( $policies[ $doc ] ) ? ( $id ? Versions::get( $id ) : Pages::text( $doc ) ) : null;
		if ( ! $text || ( $id && Versions::kind( $text ) !== $doc ) ) {
			wp_die( esc_html__( 'There is no such text. Make a draft first.', 'liteforge-site-tools' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $policies[ $doc ]['file'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo Writer::in_site_language( static fn(): string => self::document( 'page' === $text->post_type ? $text->post_title : Writer::policies()[ $doc ]['title'], $text->post_content ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in document().
		exit;
	}

	/**
	 * Builds the file.
	 *
	 * @param string $title   Title.
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function document( string $title, string $content ): string {
		$cell = array(
			'colspan' => true,
			'rowspan' => true,
			'scope'   => true,
		);
		$tags = array_fill_keys( array( 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'br', 'strong', 'em', 'b', 'i', 'ul', 'ol', 'li', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'blockquote', 'code' ), array() );
		$html = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#si', '', do_blocks( $content ) );
		$html = wp_kses(
			$html,
			$tags + array(
				'a'  => array( 'href' => true ),
				'th' => $cell,
				'td' => $cell,
			),
			array( 'http', 'https', 'mailto', 'tel' )
		);
		$html  = trim( (string) preg_replace( "/\n\s*\n+/", "\n", (string) preg_replace( '/<!--.*?-->/s', '', force_balance_tags( $html ) ) ) );
		$title = esc_html( wp_strip_all_tags( $title ) );
		$css   = 'body{margin:0;font:1rem/1.6 system-ui,sans-serif;color:#1d2327;background:#fff}main{max-width:46rem;margin:0 auto;padding:2rem 1rem}h1,h2,h3{line-height:1.25}table{width:100%;border-collapse:collapse}th,td{border:1px solid #8c8f94;padding:.5rem;text-align:start;vertical-align:top;overflow-wrap:anywhere}';
		return '<!DOCTYPE html>' . "\n" . '<html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '" dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '">' . "\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>{$title}</title>\n<style>{$css}</style>\n</head>\n<body>\n<main>\n<h1>{$title}</h1>\n{$html}\n</main>\n</body>\n</html>\n";
	}
}
