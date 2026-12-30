import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/** Calls a route of this feature. */
export function call( path, method = 'GET', data = undefined ) {
	return apiFetch( { path: `/liteforge/v1/mail/${ path }`, method, data } );
}

/** Reads one page of the log. */
export function readLog( query ) {
	return call( addQueryArgs( 'log', query ) );
}

/** Saves settings and returns them as stored. */
export function saveSettings( data ) {
	return apiFetch( { path: '/liteforge/v1/settings/mail', method: 'POST', data } );
}
