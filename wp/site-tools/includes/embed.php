<?php
/**
 * Entry point used when a theme carries these features itself.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

// The standalone plugin is active, so it provides the features.
if ( defined( 'LFST_DIR' ) ) {
	return;
}

const VERSION = '1.0.0';
define( 'LFST_FILE', dirname( __DIR__ ) . '/liteforge-site-tools.php' );
define( 'LFST_DIR', trailingslashit( dirname( __DIR__ ) ) );
define( 'LFST_URL', trailingslashit( get_template_directory_uri() . '/' . basename( dirname( __DIR__ ) ) ) );
define( 'LFST_IN_THEME', true );

require_once __DIR__ . '/load.php';

add_action( 'after_switch_theme', array( Plugin::class, 'activate' ) );
add_action( 'switch_theme', array( Plugin::class, 'deactivate' ) );

Plugin::boot();
