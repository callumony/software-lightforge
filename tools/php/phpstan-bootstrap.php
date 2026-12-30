<?php
/**
 * Constants that exist only at run time.
 */

defined( 'LFST_DIR' ) || define( 'LFST_DIR', str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/wp/site-tools/' );
defined( 'LFST_URL' ) || define( 'LFST_URL', '' );
defined( 'LFST_FILE' ) || define( 'LFST_FILE', '' );
defined( 'LFST_IN_THEME' ) || define( 'LFST_IN_THEME', (bool) getenv( 'LFST_IN_THEME' ) );
defined( 'WP_CLI' ) || define( 'WP_CLI', (bool) getenv( 'WP_CLI' ) );
foreach ( array( 'COOKIEPATH', 'SITECOOKIEPATH', 'COOKIE_DOMAIN', 'ADMIN_COOKIE_PATH', 'DB_NAME' ) as $lf_name ) {
	defined( $lf_name ) || define( $lf_name, (string) getenv( $lf_name ) );
}
defined( 'MEDIA_TRASH' ) || define( 'MEDIA_TRASH', (bool) getenv( 'MEDIA_TRASH' ) );
