<?php
/**
 * Maintenance page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Utilities;

defined( 'ABSPATH' ) || exit;

/**
 * Shows visitors a short message while people who can edit keep seeing the site.
 */
final class Maintenance {

	/**
	 * Adds hooks.
	 *
	 * @param array{maintenance: bool, message: string} $settings Settings.
	 * @return void
	 */
	public static function register( array $settings ): void {
		if ( ! $settings['maintenance'] ) {
			return;
		}
		add_action( 'template_redirect', static fn() => self::show( $settings['message'] ), 0 );
		add_action( 'admin_bar_menu', array( self::class, 'reminder' ), 90 );
		add_filter(
			'lfst_overview_items',
			static function ( $items ) {
				$items[] = array(
					'area'  => __( 'Maintenance page', 'liteforge-site-tools' ),
					'level' => 'problem',
					'text'  => __( 'Visitors see the maintenance page instead of the site.', 'liteforge-site-tools' ),
					'tab'   => 'utilities',
				);
				return $items;
			}
		);
	}

	/**
	 * Reminds people who are signed in that visitors cannot see the site.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public static function reminder( $bar ): void {
		if ( current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'id'    => 'lfst-maintenance',
					'title' => esc_html__( 'Maintenance page is on', 'liteforge-site-tools' ),
					'href'  => admin_url( 'admin.php?page=liteforge-site-tools&tab=utilities' ),
				)
			);
		}
	}

	/**
	 * Prints the page and stops. The status tells search engines to come back later.
	 *
	 * @param string $message Text from the owner.
	 * @return void
	 */
	private static function show( string $message ): void {
		if ( current_user_can( 'edit_posts' ) || is_robots() ) {
			return;
		}
		status_header( 503 );
		header( 'Retry-After: 3600' );
		header( 'Content-Type: text/html; charset=utf-8' );
		nocache_headers();
		$text = '' !== $message ? $message : __( 'We are working on the site. Please come back a little later.', 'liteforge-site-tools' );
		$css  = str_replace( '<', '', wp_get_global_stylesheet( array( 'variables', 'presets', 'styles' ) ) );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php bloginfo( 'name' ); ?></title>
<style><?php echo $css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Theme styles without "<", so the element cannot be closed. ?>
main { box-sizing: border-box; max-width: 40rem; min-height: 100vh; margin: 0 auto; padding: 2rem; display: grid; align-content: center; }</style>
</head>
<body>
<main><h1><?php bloginfo( 'name' ); ?></h1><?php echo wp_kses_post( wpautop( $text ) ); ?></main>
</body>
</html>
		<?php
		exit;
	}
}
