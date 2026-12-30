/* @jsxRuntime classic */
import { __ } from '@wordpress/i18n';

/** Why a page could not be checked, and what to do. */
export const TROUBLE = {
	timeout: __( 'The page took too long to load. Open it in a new tab. If it is slow there too, look for a large video or a slow plugin, and then try again.', 'liteforge-site-tools' ),
	blocked: __( 'The page may not be shown inside another page. A security plugin or your host forbids it with the setting “X-Frame-Options: DENY” or “frame-ancestors”. Ask for “SAMEORIGIN” or “self” instead.', 'liteforge-site-tools' ),
	moved: __( 'The address of this page showed something else. It may redirect, be closed for maintenance or need a new sign-in. Open the page in a new tab to see, then reload this screen and try again.', 'liteforge-site-tools' ),
	script: __( 'The checker could not start inside the page. A security rule of the site (Content-Security-Policy) or a browser extension may block it.', 'liteforge-site-tools' ),
	failed: __( 'The checker stopped with an error on this page. Try again. If it happens again, a script on the page gets in its way.', 'liteforge-site-tools' ),
};

/** Says why a result is out of date. */
export function StaleNote( { page } ) {
	return page.stale === 'page'
		? __( 'Out of date: the page has changed since this check.', 'liteforge-site-tools' )
		: __( 'Out of date: the theme, a template, a menu, a shared section, the styles or the settings of this feature have changed since this check.', 'liteforge-site-tools' );
}
