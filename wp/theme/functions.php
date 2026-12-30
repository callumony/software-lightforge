<?php
/**
 * Theme bootstrap.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/inc/theme.php';
require_once __DIR__ . '/inc/kadence-fallback.php';

if ( file_exists( __DIR__ . '/site-tools/includes/embed.php' ) ) {
	require_once __DIR__ . '/site-tools/includes/embed.php';
}

if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	require_once __DIR__ . '/inc/setup.php';
}
add_action(
	'rest_api_init',
	static function () {
		require_once __DIR__ . '/inc/setup.php';
		Setup_Screen::register_routes();
	}
);
