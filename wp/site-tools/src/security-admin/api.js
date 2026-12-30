import apiFetch from '@wordpress/api-fetch';
import { dateI18n, getSettings } from '@wordpress/date';

/** Reads a route of this feature. */
export function read( path ) {
	return apiFetch( { path: `/liteforge/v1/security${ path }` } );
}

/** Sends a change to a route of this feature. */
export function send( path, data = {} ) {
	return apiFetch( { path: `/liteforge/v1/security${ path }`, method: 'POST', data } );
}

/** Formats a Unix time in the site's own format. */
export function when( time ) {
	return dateI18n( getSettings().formats.datetime, time * 1000 );
}
