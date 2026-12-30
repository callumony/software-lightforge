import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';

const base = '/liteforge/v1/';

export const get = ( path ) => apiFetch( { path: base + path } );
export const send = ( path, data = {}, method = 'POST' ) => apiFetch( { path: base + path, method, data } );

/** Runs one request at a time for a card and keeps its result message beside the button that was pressed. */
export function useAction() {
	const [ busy, setBusy ] = useState( '' );
	const [ message, setMessage ] = useState( null );
	const run = async ( name, action ) => {
		setBusy( name );
		setMessage( null );
		try {
			const text = await action();
			if ( text ) setMessage( { status: 'success', text } );
		} catch ( e ) {
			setMessage( { status: 'error', text: e.message } );
		}
		setBusy( '' );
	};
	return { busy, message, setMessage, run };
}
