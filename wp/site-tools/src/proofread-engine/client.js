import { __ } from '@wordpress/i18n';

/** Time without a check after which the engine is closed. It takes about 20 megabytes of memory. */
const IDLE = 5 * 60 * 1000;

/** Starts the checker beside the page when it is needed, and closes it when it is not. */
export function createChecker( url ) {
	const waiting = new Map();
	let worker = null;
	let timer = 0;
	let last = 0;

	/** Closes the checker. Open requests fail with the reason. */
	const stop = ( reason = '' ) => {
		clearTimeout( timer );
		worker?.terminate();
		worker = null;
		for ( const { reject } of waiting.values() ) reject( new Error( reason ) );
		waiting.clear();
	};

	/** Opens the checker. */
	const start = () => {
		worker = new window.Worker( url );
		worker.onmessage = ( { data } ) => {
			const request = waiting.get( data.id );
			waiting.delete( data.id );
			if ( data.error ) request?.reject( new Error( data.error ) );
			else request?.resolve( data );
		};
		worker.onerror = ( event ) => {
			event.preventDefault();
			stop( event.message || __( 'The file with the checker could not be loaded from this site.', 'liteforge-site-tools' ) );
		};
	};

	return {
		stop,
		/**
		 * Checks texts.
		 *
		 * @param {Object[]} items   Texts: id, text, skip (ranges to leave out), prose (whole sentences) and pre (spaces matter).
		 * @param {Object}   options Options of the site: variant, language, rules, ignoredRules, longWords and words.
		 * @param {boolean}  retry   Whether to try again to start the engine after a failure.
		 * @return {Promise<{results: Object, failure: string}>} Findings by text, and why the engine is missing, if it is.
		 */
		check( items, options, retry = false ) {
			if ( ! worker ) start();
			clearTimeout( timer );
			return new Promise( ( resolve, reject ) => {
				const id = ++last;
				waiting.set( id, { resolve, reject } );
				worker.postMessage( { id, items, options, retry } );
			} ).finally( () => {
				clearTimeout( timer );
				if ( ! waiting.size ) timer = setTimeout( stop, IDLE );
			} );
		},
	};
}

/** Web addresses, e-mail addresses and shortcodes. */
const NOT_TEXT = /(?:https?:\/\/|www\.)\S+|[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+|\[\/?[a-z][\w-]*(?:\s[^\]]*)?\/?\]/giu;

/** Ranges of a text that are not words to check. */
export const notText = ( text ) => [ ...text.matchAll( NOT_TEXT ) ].map( ( match ) => [ match.index, match.index + match[ 0 ].length ] );
