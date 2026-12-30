import apiFetch from '@wordpress/api-fetch';
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

/** Reads a route of this feature. */
export function read( path ) {
	return apiFetch( { path: `/liteforge/v1/performance${ path }` } );
}

/** Sends a change to a route of this feature. */
export function send( path, data = {} ) {
	return apiFetch( { path: `/liteforge/v1/performance${ path }`, method: 'POST', data } );
}

/** Formats a Unix time in the site's own format. */
export function when( time ) {
	return dateI18n( getSettings().formats.datetime, time * 1000 );
}

/** Formats milliseconds. */
export function ms( value ) {
	if ( value === null || value === undefined ) return '–';
	return value < 1000
		/* translators: %s: number of milliseconds. */
		? sprintf( __( '%s ms', 'liteforge-site-tools' ), Math.round( value ).toLocaleString() )
		/* translators: %s: number of seconds. */
		: sprintf( __( '%s s', 'liteforge-site-tools' ), ( value / 1000 ).toLocaleString( undefined, { minimumFractionDigits: 1, maximumFractionDigits: 2 } ) );
}

/** Formats a file size. */
export function bytes( value ) {
	if ( value === null || value === undefined ) return '–';
	if ( value < 1024 * 1024 ) return `${ Math.max( value > 0 ? 1 : 0, Math.round( value / 1024 ) ).toLocaleString() } KB`;
	return `${ ( value / 1024 / 1024 ).toLocaleString( undefined, { maximumFractionDigits: 1 } ) } MB`;
}

/** Formats a plain number. */
export function count( value ) {
	return value === null || value === undefined ? '–' : Math.round( value ).toLocaleString();
}

/** Formats a CLS value. */
export function shift( value ) {
	return value === null || value === undefined ? '–' : value.toLocaleString( undefined, { maximumFractionDigits: 3 } );
}

/** Short name of a file: its last part, with the server when it is not this site. */
export function fileName( url ) {
	try {
		const u = new URL( url );
		const name = decodeURIComponent( u.pathname.split( '/' ).pop() || u.pathname );
		return u.host === window.location.host ? name : `${ u.host }: ${ name }`;
	} catch {
		return url;
	}
}
