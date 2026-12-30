import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/** Calls a route of this feature. With data it changes something. */
export function call( path, data = undefined, query = {} ) {
	return apiFetch( { path: addQueryArgs( `/liteforge/v1/accessibility${ path }`, query ), method: data ? 'POST' : 'GET', data } );
}
