/** Reads the marks in the page and answers which recorded parts an element belongs to. */

const OPEN = /^lfst:(\d+)$/;
const CLOSE = /^\/lfst:(\d+)$/;
const ATTRIBUTE = 'data-lfst-inspect';

/**
 * Walks the page once and links every element to the records around it.
 *
 * Must run before scripts of interactive blocks, which remove comments.
 *
 * @param {Object} records Records by number.
 * @return {{trail: Function, first: Function, seen: Function, marks: number}} Lookup functions.
 */
export function scan( records ) {
	// Each entry is { id, parent }, so elements share their chains.
	const links = new WeakMap();
	const firsts = new Map();
	const known = new WeakSet();
	let open = [];
	let marks = 0;

	/** Opens a level inside a parent node or, for a marked element, inside that element. */
	const push = ( id, scope ) => {
		if ( ! records[ id ] ) return;
		marks++;
		open.push( { id, scope, parent: open.at( -1 ) || null } );
	};

	const walker = document.createTreeWalker( document.documentElement, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_COMMENT );
	for ( let node = walker.currentNode; node; node = walker.nextNode() ) {
		// A level whose end was lost, or moved by the browser, ends with the element it started in.
		while ( open.length && ! open.at( -1 ).scope.contains( node ) ) open.pop();
		if ( node.nodeType === Node.COMMENT_NODE ) {
			const start = OPEN.exec( node.data );
			const end = CLOSE.exec( node.data );
			if ( start ) push( start[ 1 ], node.parentNode );
			else if ( end ) {
				const at = open.findLastIndex( ( level ) => level.id === end[ 1 ] );
				if ( at >= 0 ) open = open.slice( 0, at );
			}
			continue;
		}
		known.add( node );
		for ( const id of ( node.getAttribute( ATTRIBUTE ) || '' ).split( ' ' ) ) if ( id ) push( id, node );
		const level = open.at( -1 );
		if ( ! level ) continue;
		links.set( node, level );
		for ( let up = level; up && ! firsts.has( up.id ); up = up.parent ) firsts.set( up.id, node );
	}

	return {
		marks,
		/** Record numbers around an element, the outermost first. */
		trail( el ) {
			let at = el;
			while ( at && ! links.has( at ) ) at = at.parentElement;
			const ids = [];
			for ( let level = at && links.get( at ); level; level = level.parent ) if ( ids[ 0 ] !== level.id ) ids.unshift( level.id );
			return ids;
		},
		/** First element of a record. */
		first: ( id ) => firsts.get( id ),
		/** Whether an element was in the page when it loaded. */
		seen: ( el ) => known.has( el ),
	};
}
