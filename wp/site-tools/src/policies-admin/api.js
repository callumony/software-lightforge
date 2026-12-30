import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/** Reads the state of the policies, or runs an action that answers with the new state. */
export function call( path = '', data = undefined ) {
	return apiFetch( { path: `/liteforge/v1/policies${ path }`, method: data ? 'POST' : 'GET', data } );
}

/** Lines that differ between two versions. The number 0 stands for the page. */
export function readDifference( policy, from, to ) {
	return apiFetch( { path: addQueryArgs( '/liteforge/v1/policies/difference', { policy, from, to } ) } );
}
