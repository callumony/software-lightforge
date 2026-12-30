import { dispatch, select } from '@wordpress/data';

const SOURCE = 'lfst-proofread';

/** Most lines drawn at a time, so a long page stays fast. */
const LIMIT = 200;

let drawn = '';

/**
 * Underlines findings in the editor. WordPress keeps annotations apart from the content, so they are never saved. Its
 * functions for them are still marked as experimental: without them, the panel works and only the lines are missing.
 */
export function drawMarks( findings ) {
	const { __experimentalAddAnnotation: add, __experimentalRemoveAnnotationsBySource: clear } = select( 'core/annotations' ) ? dispatch( 'core/annotations' ) : {};
	if ( ! add || ! clear ) return;
	const list = findings.filter( ( { path, kind } ) => path?.length === 1 && kind !== 'long' ).slice( 0, LIMIT );
	const wanted = list.map( ( { id, end } ) => `${ id }-${ end }` ).join();
	if ( wanted === drawn ) return;
	drawn = wanted;
	clear( SOURCE );
	for ( const { clientId, path, start, end } of list ) add( { source: SOURCE, blockClientId: clientId, richTextIdentifier: path[ 0 ], range: { start, end } } );
}
