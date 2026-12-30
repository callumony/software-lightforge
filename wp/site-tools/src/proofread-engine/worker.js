import { basicFindings, sentences } from './basic.js';
import { englishFindings, prepare } from './english.js';

/** Most characters of a sentence shown on each side of a problem. */
const AROUND = 120;

/** Why the word list could not be loaded. It is tried again only when a person asks, so a missing file is not requested for every text. */
let failure = '';

/** Short key that recognises a finding again: the rule, the problem and the sentence around it. */
function keyOf( rule, problem, sentence ) {
	const text = [ rule, problem, sentence ].map( ( part ) => part.replace( /[\s\u00A0\uFFFC]+/g, ' ' ).trim() ).join( '\n' );
	// cyrb53, a hash for looking things up. Web Crypto is missing on sites without https.
	let h1 = 0xdeadbeef;
	let h2 = 0x41c6ce57;
	for ( let i = 0; i < text.length; i++ ) {
		const code = text.charCodeAt( i );
		h1 = Math.imul( h1 ^ code, 2654435761 );
		h2 = Math.imul( h2 ^ code, 1597334677 );
	}
	h1 = Math.imul( h1 ^ ( h1 >>> 16 ), 2246822507 ) ^ Math.imul( h2 ^ ( h2 >>> 13 ), 3266489909 );
	h2 = Math.imul( h2 ^ ( h2 >>> 16 ), 2246822507 ) ^ Math.imul( h1 ^ ( h1 >>> 13 ), 3266489909 );
	return ( 4294967296 * ( 2097151 & h2 ) + ( h1 >>> 0 ) ).toString( 36 );
}

/** Whether two ranges share a character. */
const overlap = ( a, b ) => a.start < b.end && b.start < a.end;

/** Checks one text. */
function check( item, options, withEnglish ) {
	const { text } = item;
	const list = sentences( text, options.variant ? 'en' : options.language );
	const basic = basicFindings( item, list, options );
	const found = basic.filter( ( entry ) => entry.kind !== 'long' );
	for ( const entry of withEnglish ? englishFindings( item, list ) : [] ) {
		if ( ! found.some( ( other ) => overlap( entry, other ) ) ) found.push( entry );
	}
	// Code, addresses and words in another language are not checked.
	const kept = found.filter( ( entry ) => ! item.skip.some( ( [ start, end ] ) => overlap( entry, { start, end } ) ) );
	return [ ...kept, ...basic.filter( ( entry ) => entry.kind === 'long' ) ].sort( ( a, b ) => a.start - b.start ).map( ( entry ) => {
		const part = list.find( ( { start, end } ) => entry.start >= start && entry.start < end ) || entry;
		const { start, end } = { start: Math.min( part.start, entry.start ), end: Math.max( part.end, entry.end ) };
		const before = text.slice( start, entry.start );
		const after = text.slice( entry.end, end );
		const { rule, kind, count, replacements } = entry;
		return {
			rule,
			kind,
			count,
			replacements,
			start: entry.start,
			end: entry.end,
			text: text.slice( entry.start, entry.end ),
			before: before.length > AROUND ? `…${ before.slice( -AROUND ) }` : before,
			after: after.length > AROUND ? `${ after.slice( 0, AROUND ) }…` : after,
			key: keyOf( rule, text.slice( entry.start, entry.end ), text.slice( start, end ) ),
		};
	} );
}

/** Answers one request: { id, items, options, retry }. */
async function answer( { id, items, options, retry } ) {
	const english = options.variant && options.rules.some( ( rule ) => [ 'spelling', 'grammar', 'words', 'punctuation', 'style' ].includes( rule ) );
	if ( english && ( ! failure || retry ) ) {
		try {
			await prepare( options );
			failure = '';
		} catch ( error ) {
			failure = error?.message || String( error );
		}
	}
	const results = {};
	for ( const item of items ) results[ item.id ] = check( item, options, english && ! failure );
	self.postMessage( { id, results, failure: english ? failure : '' } );
}

// One request at a time: they share the word list and the settings.
let queue = Promise.resolve();
self.addEventListener( 'message', ( { data } ) => {
	queue = queue.then( () => answer( data ) ).catch( ( error ) => self.postMessage( { id: data.id, error: error?.message || String( error ) } ) );
} );
