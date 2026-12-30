/** Checks that work in every language. */

/** Repetitions that are often correct, by language. */
const REPEATS = {
	en: [ 'that', 'had', 'very', 'really', 'bye', 'ha', 'no', 'so' ],
	fr: [ 'nous', 'vous' ],
	de: [ 'die', 'das', 'der', 'den', 'dem', 'sie' ],
	es: [ 'no' ],
	it: [ 'piano', 'man' ],
};

/** Finds a word that appears twice in a row. A name such as "Bora Bora" is left alone. */
function repeated( text, language ) {
	const allowed = REPEATS[ language.slice( 0, 2 ).toLowerCase() ] || [];
	return [ ...text.matchAll( /(?<![\p{L}\p{M}\p{N}'’-])([\p{L}\p{M}]+)[ \t\u00A0]+(\1)(?![\p{L}\p{M}\p{N}'’-])/giu ) ]
		.filter( ( [ , first, second ] ) => ! allowed.includes( first.toLowerCase() ) && ! ( first.length > 3 && first === second && first[ 0 ] !== first[ 0 ].toLowerCase() ) )
		.map( ( match ) => ( { rule: 'lfst-repeated', kind: 'repeated', start: match.index, end: match.index + match[ 0 ].length, replacements: [ match[ 1 ] ] } ) );
}

/** Finds more than one space in a row, also when some of them are non-breaking. */
function spaces( text ) {
	return [ ...text.matchAll( /(?<=\S)[ \u00A0]{2,}(?=\S)/gu ) ]
		.map( ( match ) => ( { rule: 'lfst-spaces', kind: 'spaces', start: match.index, end: match.index + match[ 0 ].length, replacements: [ ' ' ] } ) );
}

const OPENER = { ')': '(', ']': '[', '}': '{' };

/** Finds brackets without a partner. Smileys and list labels such as "a)" do not count. */
function brackets( text ) {
	const open = [];
	const alone = [];
	for ( const { 0: char, index } of text.matchAll( /[()[\]{}]/g ) ) {
		const before = text.slice( 0, index );
		if ( /[:;=][-'’]?$/.test( before ) && ( OPENER[ char ] || ! /\S/.test( text[ index + 1 ] || '' ) ) ) continue;
		if ( ! OPENER[ char ] ) {
			open.push( { char, index } );
			continue;
		}
		const partner = open.map( ( entry ) => entry.char ).lastIndexOf( OPENER[ char ] );
		if ( partner >= 0 ) alone.push( ...open.splice( partner ).slice( 1 ) );
		else if ( ! /(?:^|\s)[\p{L}\p{N}]{1,3}$/u.test( before ) ) alone.push( { char, index } );
	}
	return [ ...alone, ...open ].map( ( { char, index } ) => ( { rule: 'lfst-pairs', kind: OPENER[ char ] ? 'closing' : 'opening', start: index, end: index + 1, replacements: [] } ) );
}

/** Finds an odd number of quotation marks. Which one lacks its partner cannot be known, so the last one is shown. */
function quotes( text ) {
	return [ /[“”„"]/g, /[«»]/g ].flatMap( ( pattern ) => {
		const marks = [ ...text.matchAll( pattern ) ];
		// After a number, a straight mark can also mean inches.
		if ( marks.length % 2 === 0 || marks.some( ( mark ) => mark[ 0 ] === '"' && /\d$/.test( text.slice( 0, mark.index ) ) ) ) return [];
		const last = marks[ marks.length - 1 ].index;
		return [ { rule: 'lfst-pairs', kind: 'quotes', start: last, end: last + 1, replacements: [] } ];
	} );
}

/** A segmenter for the language, or null when the browser has none. */
function segmenter( language, granularity ) {
	if ( ! Intl.Segmenter ) return null;
	try {
		return new Intl.Segmenter( language, { granularity } );
	} catch {
		// WordPress has locales, such as de-DE-formal, that are not always valid language tags.
		return new Intl.Segmenter( language.slice( 0, 2 ), { granularity } );
	}
}

/** Positions of the sentences, without the space around them. */
export function sentences( text, language ) {
	const parts = segmenter( language, 'sentence' );
	const found = parts
		? [ ...parts.segment( text ) ].map( ( { segment, index } ) => [ index, segment ] )
		: [ ...text.matchAll( /[^.!?…\n]+[.!?…\n]*/g ) ].map( ( match ) => [ match.index, match[ 0 ] ] );
	return found.filter( ( [ , part ] ) => part.trim() ).map( ( [ index, part ] ) => {
		const start = index + part.length - part.trimStart().length;
		return { start, end: start + part.trim().length };
	} );
}

/** Number of words. */
function words( text, language ) {
	const parts = segmenter( language, 'word' );
	return parts ? [ ...parts.segment( text ) ].filter( ( part ) => part.isWordLike ).length : text.split( /\s+/ ).filter( Boolean ).length;
}

/** Runs the simple checks that are on. */
export function basicFindings( item, list, { rules, ignoredRules, language, longWords } ) {
	const { text } = item;
	const on = ( rule ) => rules.includes( rule ) && ! ignoredRules.includes( `lfst-${ rule }` );
	const found = [];
	if ( on( 'repeated' ) ) found.push( ...repeated( text, language ) );
	if ( on( 'spaces' ) && ! item.pre ) found.push( ...spaces( text ) );
	if ( on( 'pairs' ) ) found.push( ...brackets( text ), ...quotes( text ) );
	if ( on( 'long' ) ) {
		for ( const { start, end } of list ) {
			const count = words( text.slice( start, end ), language );
			if ( count > longWords ) found.push( { rule: 'lfst-long', kind: 'long', start, end, count, replacements: [] } );
		}
	}
	return found;
}
