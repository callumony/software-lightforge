import { applyRule, RULES } from './rules.js';
import { capital, elsewhere, has, look, rarity, suggest, unpack, useVariant } from './words.js';

/** Names that always have a capital letter, so a word close to one of them is a mistake and not somebody's name. */
const NAMES = new Set( `Monday Tuesday Wednesday Thursday Friday Saturday Sunday January February April June July September October November December Christmas Easter
Africa America Asia Australia Austria Belgium Brazil Britain Canada China Denmark Egypt England Europe Finland France Germany Greece India Ireland Italy Japan Mexico Netherlands Norway Poland Portugal Russia Scotland Spain Sweden Switzerland Thailand Turkey Wales
African American Asian Australian Austrian Belgian Brazilian British Canadian Chinese Danish Dutch Egyptian English European Finnish French German Greek Indian Irish Italian Japanese Mexican Norwegian Portuguese Russian Scottish Spanish Swedish Swiss Thai Turkish Welsh
Amsterdam Barcelona Berlin Birmingham Brisbane Chicago Dublin Edinburgh Glasgow London Manchester Melbourne Paris Rome Sydney Toronto Google Facebook Instagram WordPress YouTube Microsoft`.split( /\s+/ ) );

/** Pieces of text that are not words: addresses, file names, tags, code and anything with a digit in it. */
const NOT_WORDS = /[@#_\\=<>{}~|\p{N}]|\p{L}\.\p{L}{2,}|:\/\//u;

/** Shortened words that end with a full stop but do not end the sentence. */
const SHORTENED = /(?:^|[^\p{L}])(?:\p{L}|approx|appt|apt|ave|blvd|co|corp|dept|dr|eg|est|etc|ex|fig|ft|hrs?|ie|inc|incl|jr|km|lbs?|ltd|max|min|mins|misc|mr|mrs|ms|mt|no|nos|oz|pp?|prof|rd|ref|sq|sr|st|tel|temp|vol|vs|yrs?|\p{L}\.\p{L})\.$/iu;

let ready = false;
let known = new Set();
let knownLower = new Set();
let applied = '';
let options = {};

/** Downloads the word list from this site and unpacks it. */
async function download() {
	const response = await fetch( new URL( `words.gz${ self.location.search }`, self.location.href ) );
	if ( ! response.ok ) throw new Error( `HTTP ${ response.status }` );
	const file = await response.blob();
	const [ first, second ] = new Uint8Array( await file.slice( 0, 2 ).arrayBuffer() );
	// Some servers announce .gz files as compressed content. The browser has then unpacked the file already.
	const packed = first === 0x1f && second === 0x8b;
	return packed ? new Response( file.stream().pipeThrough( new DecompressionStream( 'gzip' ) ) ).arrayBuffer() : file.arrayBuffer();
}

/** Writes a word in the form used to compare it with the dictionary. */
const normal = ( word ) => word.normalize( 'NFC' ).replace( /’/g, "'" );

/** Prepares the checker for the variant, rules and dictionary. */
export async function prepare( wanted ) {
	if ( ! ready ) {
		unpack( await download() );
		ready = true;
	}
	const now = JSON.stringify( [ wanted.variant, wanted.words ] );
	options = wanted;
	if ( now === applied ) return;
	useVariant( wanted.variant );
	// The checker reads a word such as "Smith-Jones" as two words.
	known = new Set( wanted.words.flatMap( ( word ) => [ normal( word ), ...normal( word ).split( /[^\p{L}\p{M}\p{N}']+/u ) ] ).filter( Boolean ) );
	knownLower = new Set( [ ...known ].map( ( word ) => word.toLowerCase() ) );
	applied = now;
}

/** Whether the site dictionary has a word, also in capitals, at the start of a sentence or with 's. */
function isKnown( word ) {
	const base = word.replace( /'s?$/i, '' );
	return [ word, base, base[ 0 ]?.toLowerCase() + base.slice( 1 ) ].some( ( form ) => known.has( form ) ) || ( base === base.toUpperCase() && knownLower.has( base.toLowerCase() ) );
}

/** Writes suggestions the way the problem is written: with its capital letter and ending. */
function shaped( list, word, ending ) {
	const first = word[ 0 ] !== word[ 0 ].toLowerCase();
	return [ ...new Set( list.map( ( entry ) => ( first ? capital( entry.word ) : entry.word ) + ending ) ) ];
}

/** Checks one word. `opening` says whether it is the first one of a sentence. */
function spelling( whole, start, { opening, joined, text } ) {
	const [ , word, ending ] = /^(.*?)('s|')?$/is.exec( whole );
	if ( word.length < 2 || ! /^[\p{Script=Latin}\p{M}']+$/u.test( word ) || isKnown( whole ) || ( ending && has( whole.toLowerCase() ) ) ) return null;
	const lower = word.toLowerCase();
	const finding = ( rule, replacements ) => ( { rule: `lfst-${ rule }`, kind: 'spelling', start, end: start + whole.length, replacements } );
	if ( word !== lower && word !== capital( lower ) ) {
		// "THe" is a slip. "iPhone" and "UK" are not.
		return /^\p{Lu}{2}\p{Ll}{1,}$/u.test( word ) && ! /^\p{Lu}+s$/u.test( word ) && has( lower ) && ! has( word ) ? finding( 'spelling', [ capital( lower ) + ( ending || '' ) ] ) : null;
	}
	const state = look( word, joined );
	if ( ! state ) return null;
	if ( state === 'name' ) {
		const name = capital( lower );
		return NAMES.has( name ) || rarity( name ) < 5 ? { ...finding( 'name', [ name + ( ending || '' ) ] ), kind: 'punctuation' } : finding( 'spelling', [ name + ( ending || '' ), ...shaped( suggest( lower ), word, ending || '' ).filter( ( entry ) => entry.toLowerCase() !== whole.toLowerCase() ) ].slice( 0, 4 ) );
	}
	if ( state === 'variant' ) return finding( 'variant', shaped( [ { word: elsewhere( lower ) } ], word, ending || '' ) );
	const list = suggest( lower );
	if ( word !== lower ) {
		// An unknown word with a capital letter is usually a name. Only a near miss of a common word counts.
		const best = list.find( ( entry ) => ! entry.word.includes( ' ' ) );
		const limit = opening ? 1.5 : 1.1;
		if ( ! best || word.length < ( opening ? 5 : 6 ) || best.cost > limit || ! ( NAMES.has( best.word ) || ( best.word === best.word.toLowerCase() && best.rare <= 2 ) ) || text.split( whole ).length > 2 ) return null;
	}
	return finding( 'spelling', shaped( list, word, ending || '' ) );
}

/** Checks the spelling of every word. */
function words( text, openings ) {
	const found = [];
	for ( const { 0: chunk, index } of text.matchAll( /[^\s\uFFFC—–/…]+/g ) ) {
		if ( NOT_WORDS.test( chunk ) ) continue;
		for ( const match of chunk.matchAll( /\p{L}[\p{L}\p{M}']*/gu ) ) {
			const start = index + match.index;
			const end = match.index + match[ 0 ].length;
			const finding = spelling( match[ 0 ], start, { text, opening: openings.has( start ), joined: chunk[ match.index - 1 ] === '-' || chunk[ end ] === '-' } );
			if ( finding ) found.push( finding );
		}
	}
	return found;
}

/** Finds marks that are out of place. */
function marks( text ) {
	const found = [];
	const add = ( rule, start, end, replacement ) => found.push( { rule: `lfst-${ rule }`, kind: 'punctuation', start, end, replacements: [ replacement ] } );
	// Spaces before a mark, but not before a smiley, an ellipsis or a number such as ".5".
	for ( const { 0: match, 1: mark, index } of text.matchAll( /(?<=[\p{L}\p{N})”"]) +([,.!?;:])(?=\s|$)/gu ) ) add( 'mark-space', index, index + match.length, mark );
	for ( const { 0: match, 1: mark, index } of text.matchAll( /(?<=\p{L}) +([,;])(?=\p{L})/gu ) ) add( 'mark-space', index, index + match.length, `${ mark } ` );
	for ( const { 0: match, 1: mark, index } of text.matchAll( /([([“]) +(?=\p{L})/gu ) ) add( 'mark-space', index, index + match.length, mark );
	for ( const { 0: match, 1: mark, index } of text.matchAll( /(?<=\p{L}) +([)\]”])/gu ) ) add( 'mark-space', index, index + match.length, mark );
	// No space after a mark. Both sides must be words, because web addresses and file names look the same.
	for ( const { 0: match, 1: before, 2: mark, 3: after, index } of text.matchAll( /(?<![\p{L}\p{N}.@/_-])(\p{L}{2,})([,.!?;:])(\p{L}{2,})(?![\p{L}\p{N}@/_]|\.\p{L})/gu ) ) {
		const isWord = ( word ) => has( word.toLowerCase() ) || has( word );
		if ( isWord( before ) && isWord( after ) && ( mark === ',' || mark === ';' || after[ 0 ] !== after[ 0 ].toLowerCase() ) ) add( 'mark-space', index, index + match.length, `${ before }${ mark } ${ after }` );
	}
	for ( const { 0: match, 1: mark, index } of text.matchAll( /(?<![.,])(?:([,;:])\1+|(\.)\.)(?![.,])/g ) ) add( 'double-mark', index, index + match.length, mark || '.' );
	return found;
}

/** Whether a full stop before this place ends a sentence. */
const ends = ( before ) => ! SHORTENED.test( before );

/** Finds sentences that start or end wrongly. Only for paragraphs. */
function endings( text, list ) {
	const found = [];
	const add = ( rule, start, end, replacement ) => found.push( { rule: `lfst-${ rule }`, kind: 'punctuation', start, end, replacements: [ replacement ] } );
	for ( const { 0: match, 1: word, index } of text.matchAll( /(?:(?<=^\s*)|(?<=(?:[\p{L}\p{N})%]\.|\p{Ll}[!?]) +))(\p{Ll}[\p{L}\p{M}']*)(?![\p{L}\p{M}\p{N}@/_]|\.\p{L})/gu ) ) {
		const before = text.slice( 0, index ).trimEnd();
		// A text that starts with a small letter can be a label. It is a sentence when it also ends like one.
		if ( before ? ! ends( before ) : ! /[.!?]["”)]?\s*$/.test( text ) ) continue;
		if ( ! isKnown( word ) && has( word ) ) add( 'capital', index, index + match.length, capital( word ) );
	}
	for ( const { start, end } of list ) {
		const sentence = text.slice( start, end );
		if ( /^(?:how (?:do|does|can|did) (?:I|you|we|they|it|the)|what (?:do|does|did) (?:you|we|I|it|the)|where (?:do|does|can|did) (?:you|we|I|the)|why (?:do|does|did|is|are) (?:you|we|I|it|the)|do you|are you|have you|did you|is there|are there) [^,;:?!]+(?<!\.)\.$/i.test( sentence ) && ends( sentence ) ) add( 'question', end - 1, end, '?' );
	}
	const last = /(\p{L}[\p{L}\p{M}']*)\s*$/u.exec( text );
	// One sentence without a full stop can be a slogan or a label. After other sentences it was forgotten, unless a name signs them.
	if ( last && last[ 1 ] === last[ 1 ].toLowerCase() && list.length > 1 && ! text.includes( '\n' ) && /[.!?]["”)]?\s/.test( text ) ) {
		const { start } = list[ list.length - 1 ];
		if ( text.slice( start ).split( /\s+/ ).length > 3 ) add( 'full-stop', last.index, last.index + last[ 1 ].length, `${ last[ 1 ] }.` );
	}
	return found;
}

/** Finds problems in an English text. Call prepare() first. */
export function englishFindings( { text, prose, pre }, list ) {
	const plain = normal( text ).length === text.length ? normal( text ) : text.replace( /’/g, "'" );
	const on = ( { rule, kind } ) => options.rules.includes( kind ) && ! options.ignoredRules.includes( rule );
	const found = Object.entries( RULES )
		.filter( ( [ name, { kind, variants } ] ) => on( { rule: `lfst-${ name }`, kind } ) && ( ! variants || variants.includes( options.variant ) ) )
		.flatMap( ( [ name ] ) => applyRule( name, plain ) );
	if ( options.rules.includes( 'punctuation' ) ) {
		if ( ! pre ) found.push( ...marks( plain ) );
		if ( prose ) found.push( ...endings( plain, list ) );
	}
	if ( options.rules.includes( 'spelling' ) || options.rules.includes( 'punctuation' ) ) found.push( ...words( plain, new Set( list.map( ( { start, end } ) => start + text.slice( start, end ).search( /\p{L}|$/u ) ) ) ) );
	// The rules come first: they know the words around the problem.
	const kept = [];
	for ( const entry of found ) if ( on( entry ) && ! kept.some( ( other ) => entry.start < other.end && other.start < entry.end ) ) kept.push( entry );
	return kept;
}
