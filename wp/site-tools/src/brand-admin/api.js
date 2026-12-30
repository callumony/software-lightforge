import apiFetch from '@wordpress/api-fetch';

/**
 * Calls a route of the brand kit.
 *
 * @param {string}      path   Path below liteforge/v1/brand.
 * @param {Object|null} data   Values to send. Without values the request only reads, unless a method is given.
 * @param {string}      method HTTP method.
 * @return {Promise<Object>} Answer.
 */
export function call( path = '', data = null, method = data ? 'POST' : 'GET' ) {
	return apiFetch( { path: `/liteforge/v1/brand${ path }`, method, ...( data instanceof window.FormData ? { body: data } : data ? { data } : {} ) } );
}
