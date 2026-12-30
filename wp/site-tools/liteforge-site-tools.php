<?php
/**
 * Plugin Name:       Liteforge Site Tools
 * Description:       Portable site features for Liteforge themes: SEO, schema, sharing, consent, policies, forms, layout tools and diagnostics.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            Liteforge
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       liteforge-site-tools
 * Domain Path:       /languages
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

// A theme may carry its own copy. Whichever loads first wins; the standalone plugin always loads before a theme.
if ( defined( 'LFST_DIR' ) ) {
	return;
}

const VERSION = '1.0.0';
define( 'LFST_FILE', __FILE__ );
define( 'LFST_DIR', plugin_dir_path( __FILE__ ) );
define( 'LFST_URL', plugin_dir_url( __FILE__ ) );
define( 'LFST_IN_THEME', false );

require_once LFST_DIR . 'includes/load.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ), 5 );
