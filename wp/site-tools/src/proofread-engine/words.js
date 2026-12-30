/** Bit of each variant in the word list. India follows British spelling. */
const BITS = { us: 8, uk: 16, au: 32, ca: 64, in: 16 };

/** Words this rare are accepted but not suggested. */
const RAREST = 5;

/** Rarity that marks offensive words, which are never suggested. */
const OFFENSIVE = 7;

/** Most suggestions for one word. */
const SUGGESTIONS = 4;

/** Neighbours of each key, on keyboards with the usual English layout. */
const KEYS = { q: 'wa', w: 'qeas', e: 'wrsd', r: 'etdf', t: 'ryfg', y: 'tugh', u: 'yihj', i: 'uojk', o: 'ipkl', p: 'ol', a: 'qwsz', s: 'awedxz', d: 'serfcx', f: 'drtgvc', g: 'ftyhbv', h: 'gyujnb', j: 'huiknm', k: 'jiolm', l: 'kop', z: 'asx', x: 'zsdc', c: 'xdfv', v: 'cfgb', b: 'vghn', n: 'bhjm', m: 'njk' };

/** Letters that are mixed up because they sound alike. */
const SOUNDS = [ 'aeiou', 'iy', 'sc', 'ck', 'sz', 'gj', 'fv', 'mn', 'dt' ];

/** Beginnings and endings that make a new word from almost any other. */
const BEGINNINGS = /^(?:anti|hyper|inter|mega|micro|mini|multi|nano|neuro|non|photo|pre|radio|re|semi|sub|super|thermo|ultra|un|under)(?=.{5})/;
const ENDINGS = /(?<=.{3})(?:less|like|makers?|proof|ware|work)$/;

/** Endings after which a plural with s alone is wrong, and words with a plural or no plural of their own. */
const NO_PLURAL = /(?:[^aeiou]y|[sxz]|[cs]h|fe?|ful)$|^(?:advice|child|deer|equipment|foot|furniture|goose|homework|information|knowledge|luggage|man|mouse|person|sheep|software|tooth|woman)$|(?:man|woman)$/;

/** Small words of other languages that are part of names. */
const PARTICLES = /^(?:al|au|aux|da|de|del|della|den|der|des|di|du|el|en|et|la|las|le|les|los|van|von|vitro|vivo)$/;

/** Parts of words with a hyphen that are not words themselves. */
const PARTS = /^(?:anti|bio|co|de|eco|ex|extra|geo|hyper|inter|intra|macro|mega|meta|micro|mid|mini|multi|nano|neo|non|post|pre|pro|pseudo|psycho|re|retro|semi|socio|sub|super|trans|tri|ultra|un)$/;

let list = [];
let info = null;
let index = null;
let others = new Map();
let letters = null;
let capitals = null;
let bit = 0;
let suggested = new Map();

/** One bit for each letter of a word. */
const lettersOf = ( word ) => {
	let sum = 0;
	for ( let i = 0; i < word.length; i++ ) sum |= 1 << ( word.charCodeAt( i ) & 31 );
	return sum;
};

/** Number of bits that are set. */
function count( bits ) {
	bits -= ( bits >>> 1 ) & 0x55555555;
	bits = ( bits & 0x33333333 ) + ( ( bits >>> 2 ) & 0x33333333 );
	return Math.imul( ( bits + ( bits >>> 4 ) ) & 0x0f0f0f0f, 0x01010101 ) >>> 24;
}

/** Reads the word list. scripts/build-words.ts describes the format. */
export function unpack( buffer ) {
	const total = new DataView( buffer ).getUint32( 0, true );
	const shared = new Uint8Array( buffer, 4, total );
	info = new Uint8Array( buffer, 4 + total, total ).slice();
	const regional = [];
	for ( let i = 0; i < total; i++ ) if ( info[ i ] >> 3 !== 15 ) regional.push( i );
	const steps = new DataView( buffer, 4 + ( 2 * total ), 2 * regional.length );
	list = new TextDecoder().decode( new Uint8Array( buffer, 4 + ( 2 * total ) + ( 2 * regional.length ) ) ).split( '\n', total );
	index = new Map();
	letters = new Uint32Array( total );
	capitals = new Uint8Array( total );
	for ( let i = 0; i < total; i++ ) {
		if ( shared[ i ] ) list[ i ] = list[ i - 1 ].slice( 0, shared[ i ] ) + list[ i ];
		index.set( list[ i ], i );
		letters[ i ] = lettersOf( list[ i ] );
		capitals[ i ] = list[ i ].charCodeAt( 0 ) < 97 ? 1 : 0;
	}
	others = new Map( regional.map( ( at, i ) => [ list[ at ], list[ at + steps.getInt16( 2 * i, true ) ] ] ) );
}

/** Chooses the variant of English. */
export function useVariant( variant ) {
	bit = BITS[ variant ];
	suggested = new Map();
}

/** First letter as a capital. */
export const capital = ( word ) => word[ 0 ].toUpperCase() + word.slice( 1 );

/** How rare a word is, from 0 to 5, or a high number when it is not in the list for this variant. */
export function rarity( word ) {
	const at = index.get( word );
	return at === undefined || ! ( info[ at ] & bit ) ? 99 : info[ at ] & 7;
}

/** Whether a word is correct in this variant. */
export const has = ( word ) => rarity( word ) < 99;

/** Whether a word in small letters is correct, also as a part of a longer word or with a missing accent. */
function accepted( word ) {
	if ( has( word ) ) return true;
	const plain = word.normalize( 'NFD' ).replace( /\p{M}+/gu, '' );
	// Words with accents that are not in the list come from other languages.
	if ( plain !== word || PARTICLES.test( word ) ) return true;
	const common = ( part, limit ) => part !== word && rarity( part ) <= limit;
	return common( word.replace( BEGINNINGS, '' ), RAREST ) || common( word.replace( ENDINGS, '' ), 3 ) || ( word.length > 4 && common( word.replace( /s$/, '' ), 4 ) && ! NO_PLURAL.test( word.slice( 0, -1 ) ) );
}

/** How a word of another English-speaking country is written in this variant. */
export const elsewhere = ( word ) => others.get( word );

/**
 * Looks up a word.
 *
 * @param {string}  word   Word, with a straight apostrophe.
 * @param {boolean} joined Whether a hyphen follows or comes before.
 * @return {string} Empty when it is correct, "name" when it needs a capital letter, "variant" when it is correct in
 *                  another English-speaking country, or "unknown".
 */
export function look( word, joined ) {
	const lower = word.toLowerCase();
	if ( others.has( lower ) && ! has( lower ) && ! has( word ) ) return 'variant';
	if ( accepted( lower ) || has( word ) || ( joined && PARTS.test( lower ) ) ) return '';
	if ( has( capital( lower ) ) ) return 'name';
	// Abbreviations are often written in small letters.
	if ( has( word.toUpperCase() ) ) return '';
	return 'unknown';
}

/** Cost of writing one letter instead of another, by their character codes. The apostrophe and accented letters have no neighbours. */
const SWAPS = new Float32Array( 128 * 128 ).fill( 1.1 );
for ( const [ key, near ] of Object.entries( KEYS ) ) for ( const other of near ) SWAPS[ ( key.charCodeAt( 0 ) * 128 ) + other.charCodeAt( 0 ) ] = 0.85;
for ( const group of SOUNDS ) for ( const one of group ) for ( const other of group ) SWAPS[ ( one.charCodeAt( 0 ) * 128 ) + other.charCodeAt( 0 ) ] = 0.7;

/** Cost of a letter too many or too few, by character codes. Double letters and silent ones are missed easily. */
const extraCost = ( letter, before ) => ( letter === before ? 0.5 : letter === 39 ? 0.3 : letter === 101 || letter === 104 ? 0.9 : 1 );

const rows = [ 0, 1, 2 ].map( () => new Float32Array( 80 ) );

/** How far two words are apart, or Infinity when it is more than the limit. */
function distance( a, b, limit ) {
	if ( b.length > 78 ) return Infinity;
	let [ older, old, row ] = rows;
	old[ 0 ] = 0;
	for ( let j = 1; j <= b.length; j++ ) old[ j ] = old[ j - 1 ] + extraCost( b.charCodeAt( j - 1 ), b.charCodeAt( j - 2 ) );
	for ( let i = 1; i <= a.length; i++ ) {
		const letter = a.charCodeAt( i - 1 );
		const before = a.charCodeAt( i - 2 );
		const extra = extraCost( letter, before );
		row[ 0 ] = old[ 0 ] + extra;
		let least = row[ 0 ];
		for ( let j = 1; j <= b.length; j++ ) {
			const wanted = b.charCodeAt( j - 1 );
			const last = b.charCodeAt( j - 2 );
			let cost = old[ j - 1 ];
			if ( letter !== wanted ) {
				cost = Math.min( cost + ( SWAPS[ ( letter * 128 ) + wanted ] || 1.1 ), old[ j ] + extra, row[ j - 1 ] + extraCost( wanted, last ) );
				if ( i > 1 && j > 1 && letter === last && before === wanted ) cost = Math.min( cost, older[ j - 2 ] + 0.6 );
			}
			row[ j ] = cost;
			if ( cost < least ) least = cost;
		}
		if ( least > limit ) return Infinity;
		[ older, old, row ] = [ old, row, older ];
	}
	return old[ b.length ];
}

/** Rough sound of a word: its first letter and the consonants after it. */
const sound = ( word ) => word.replace( /ph/g, 'f' ).replace( /[sc]h|t(?=i[ao])/g, 'x' ).replace( /c(?=[eiy])|z/g, 's' ).replace( /ck|c|q/g, 'k' ).replace( /dg|j/g, 'g' ).replace( /(?!^)[aeiouyhw']/g, '' ).replace( /(.)\1+/g, '$1' );

/** Two common words written as one. */
function split( word ) {
	const found = [];
	for ( let i = 1; i < word.length; i++ ) {
		const parts = [ word.slice( 0, i ), word.slice( i ) ];
		const costs = parts.map( ( part ) => ( part.length > 1 || part === 'a' ? rarity( part ) : 99 ) );
		if ( costs[ 0 ] <= 1 && costs[ 1 ] <= 1 ) found.push( { word: parts.join( ' ' ), cost: 1 + ( 0.3 * ( costs[ 0 ] + costs[ 1 ] ) ) + ( Math.min( ...parts.map( ( part ) => part.length ) ) < 2 ? 0.3 : 0 ), rare: 0 } );
	}
	return found;
}

/**
 * Words that were probably meant, the likeliest first.
 *
 * @param {string} word Word in small letters.
 * @return {{word: string, cost: number, rare: number}[]} Words, how far each one is away, and how rare it is.
 */
export function suggest( word ) {
	if ( suggested.has( word ) ) return suggested.get( word );
	const limit = word.length < 4 ? 1.1 : word.length < 6 ? 1.7 : word.length < 9 ? 2.3 : 2.8;
	const mask = lettersOf( word );
	const own = sound( word );
	const found = split( word );
	for ( let i = 0; i < list.length; i++ ) {
		const entry = list[ i ];
		const rare = info[ i ] & 7;
		if ( rare === OFFENSIVE || ! ( info[ i ] & bit ) || Math.abs( entry.length - word.length ) > 3 || count( letters[ i ] ^ mask ) > 4 ) continue;
		const lower = capitals[ i ] ? entry.toLowerCase() : entry;
		const cost = distance( word, lower, limit );
		if ( cost > limit ) continue;
		found.push( { word: entry, rare, cost: cost + ( 0.18 * Math.min( rare, RAREST ) ) + ( lower[ 0 ] === word[ 0 ] ? 0 : 0.5 ) + ( lower === entry ? 0 : 0.3 ) - ( sound( lower ) === own ? 0.4 : 0 ) } );
	}
	found.sort( ( a, b ) => a.cost - b.cost );
	// Guesses much worse than the best one only distract.
	const best = found.filter( ( entry ) => entry.cost <= found[ 0 ].cost + 1 ).slice( 0, SUGGESTIONS );
	suggested.set( word, best );
	return best;
}
