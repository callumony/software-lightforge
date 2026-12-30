/**
 * Palette rules without a browser: what each colour is for, contrast, and new sets of colours. The Liteforge app uses
 * this file as well, so a shuffle gives the same kind of palette there and on the site.
 *
 * Colours are worked out in OKLCH, where equal steps look equal: lightness 0 to 1, chroma from 0, hue in degrees.
 */

/** What a colour can be for, in the order of a palette. Every other colour is an extra. */
export const ROLES = [ 'primary', 'secondary', 'accent', 'background', 'surface', 'text', 'muted', 'border' ];

const BRAND = ROLES.slice( 0, 3 );

/** Names that stylesheets commonly use for each role. */
const NAMES = {
	primary: /^(primary|brand|brand-primary|main|theme|cta)$/,
	secondary: /^(secondary|brand-secondary|brand-2)$/,
	accent: /^(accent|accent-1|highlight|tertiary)$/,
	background: /^(background|bg|paper|page|canvas|base|(body|page|site)-(bg|background))$/,
	surface: /^(surface|surface-1|card|panel|(bg|background)-(alt|2|soft)|(card|panel)-(bg|background))$/,
	text: /^(text|ink|foreground|fg|body|body-text|text-body|contrast|text-primary)$/,
	muted: /^(muted|subtle|ink-soft|ink-muted|(text|ink|fg)-(muted|light|soft|secondary|2)|muted-text|secondary-text)$/,
	border: /^(borders?|lines?|rule|divider|hairline|outline|stroke)$/,
};

/** Degrees that secondary and accent stand away from primary. */
const HARMONIES = {
	complementary: [ 0, 15, 180 ],
	analogous: [ 0, 30, 60 ],
	triadic: [ 0, 120, 240 ],
	split: [ 0, 150, 210 ],
	monochrome: [ 0, 0, 0 ],
};

/** Contrast that text needs (WCAG 2.2 AA). */
export const AA = 4.5;
/** Contrast of a page with black or white, so every text on it can still reach AA. */
const ROOM = 5.5;
/** Chroma below which a colour looks grey. */
const GREY = 0.03;

/** Keeps a number between two others. */
const clamp = ( value, min, max ) => Math.min( Math.max( value, min ), max );
/** Brings a hue between 0 and 360. */
const turn = ( hue ) => ( ( hue % 360 ) + 360 ) % 360;
/** Smallest turn from one hue to another, from -180 to 180. */
const between = ( from, to ) => turn( to - from + 180 ) - 180;

/**
 * Reads a colour.
 *
 * @param {string} value Colour as hex, rgb(), hsl(), white, black or transparent.
 * @return {number[]|null} Red, green, blue and opacity from 0 to 1. Null for every other form.
 */
export function parse( value ) {
	const text = String( value ?? '' ).trim().toLowerCase();
	const word = { white: '#ffffff', black: '#000000', transparent: '#00000000' }[ text ] || text;
	const hex = /^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/.exec( word )?.[ 1 ];
	if ( hex ) {
		const parts = hex.length < 5 ? [ ...hex ].map( ( c ) => c + c ) : hex.match( /../g );
		const [ r, g, b, a = 1 ] = parts.map( ( c ) => parseInt( c, 16 ) / 255 );
		return [ r, g, b, a ];
	}
	const [ , name, body ] = /^(rgb|hsl)a?\(([^()]*)\)$/.exec( word ) || [];
	const parts = body?.split( /[\s,/]+/ ).filter( Boolean ) || [];
	if ( parts.length < 3 || parts.length > 4 || ! parts.every( ( p ) => /^-?(\d+\.?\d*|\.\d+)(%|deg)?$/.test( p ) ) ) return null;
	/** Reads a number, or a percentage as a part of one. */
	const number = ( part, whole ) => ( part.endsWith( '%' ) ? parseFloat( part ) / 100 : parseFloat( part ) / whole );
	const alpha = parts[ 3 ] === undefined ? 1 : clamp( number( parts[ 3 ], 1 ), 0, 1 );
	if ( name === 'rgb' ) return [ ...parts.slice( 0, 3 ).map( ( p ) => clamp( number( p, 255 ), 0, 1 ) ), alpha ];
	const [ h, s, l ] = [ turn( parseFloat( parts[ 0 ] ) ), clamp( parseFloat( parts[ 1 ] ) / 100, 0, 1 ), clamp( parseFloat( parts[ 2 ] ) / 100, 0, 1 ) ];
	return [ 0, 8, 4 ].map( ( n ) => {
		const k = ( n + h / 30 ) % 12;
		return l - s * Math.min( l, 1 - l ) * Math.max( -1, Math.min( k - 3, 9 - k, 1 ) );
	} ).concat( alpha );
}

/**
 * Writes a colour as #rrggbb, or #rrggbbaa when it is see-through.
 *
 * @param {number[]} color Red, green, blue and opacity from 0 to 1.
 * @return {string} Hexadecimal colour.
 */
export function format( color ) {
	const parts = ( color[ 3 ] ?? 1 ) < 1 ? color : color.slice( 0, 3 );
	return `#${ parts.map( ( v ) => Math.round( clamp( v, 0, 1 ) * 255 ).toString( 16 ).padStart( 2, '0' ) ).join( '' ) }`;
}

/** One channel without the gamma curve of sRGB. */
const linear = ( v ) => ( v <= 0.04045 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4 );
/** One channel with the gamma curve of sRGB. */
const curved = ( v ) => ( v <= 0.0031308 ? v * 12.92 : 1.055 * v ** ( 1 / 2.4 ) - 0.055 );

/**
 * Relative luminance as defined by WCAG.
 *
 * @param {number[]} color Red, green and blue from 0 to 1.
 * @return {number} From 0 to 1.
 */
export function luminance( color ) {
	const [ r, g, b ] = color.map( linear );
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** Puts a see-through colour on a solid one. */
const blend = ( top, bottom ) => [ 0, 1, 2 ].map( ( i ) => top[ i ] * top[ 3 ] + bottom[ i ] * ( 1 - top[ 3 ] ) ).concat( 1 );

/**
 * Contrast of text on a background.
 *
 * @param {string} text       Colour of the text.
 * @param {string} background Colour behind it. White is taken to be behind a see-through one.
 * @return {number|null} From 1 to 21, or null when one of the two cannot be read.
 */
export function contrast( text, background ) {
	const [ top, under ] = [ parse( text ), parse( background ) ];
	if ( ! top || ! under ) return null;
	const solid = blend( under, [ 1, 1, 1 ] );
	const [ a, b ] = [ luminance( blend( top, solid ) ), luminance( solid ) ];
	return ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
}

/** The more readable of white and black on a colour. One of the two always reaches 4.5 to 1. */
export const readableOn = ( color ) => ( contrast( '#ffffff', color ) >= contrast( '#000000', color ) ? '#ffffff' : '#000000' );

/** Turns red, green and blue into the three axes of OKLab. */
function toLab( color ) {
	const [ r, g, b ] = color.map( linear );
	const l = Math.cbrt( 0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b );
	const m = Math.cbrt( 0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b );
	const s = Math.cbrt( 0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b );
	return [
		0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s,
		1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s,
		0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s,
	];
}

/**
 * Lightness, chroma and hue of a colour.
 *
 * @param {number[]} color Red, green and blue from 0 to 1.
 * @return {number[]} Lightness, chroma and hue.
 */
export function toLch( color ) {
	const [ l, a, b ] = toLab( color );
	return [ l, Math.hypot( a, b ), turn( ( Math.atan2( b, a ) * 180 ) / Math.PI ) ];
}

/** Red, green and blue of a lightness, chroma and hue. The result can lie outside sRGB. */
function toRgb( [ lightness, chroma, hue ] ) {
	const a = chroma * Math.cos( ( hue * Math.PI ) / 180 );
	const b = chroma * Math.sin( ( hue * Math.PI ) / 180 );
	const l = ( lightness + 0.3963377774 * a + 0.2158037573 * b ) ** 3;
	const m = ( lightness - 0.1055613458 * a - 0.0638541728 * b ) ** 3;
	const s = ( lightness - 0.0894841775 * a - 1.291485548 * b ) ** 3;
	return [
		4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
		-1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
		-0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s,
	].map( curved );
}

/** Whether red, green and blue are all inside sRGB, apart from rounding. */
const isInside = ( color ) => color.every( ( v ) => v >= -0.0005 && v <= 1.0005 );

/**
 * The sRGB colour for a lightness and hue, with as much of the chroma as fits.
 *
 * @param {number[]} lch   Lightness, chroma and hue.
 * @param {number}   alpha Opacity.
 * @return {string} Hexadecimal colour.
 */
export function fit( [ l, c, h ], alpha = 1 ) {
	const lightness = clamp( l, 0, 1 );
	let low = 0;
	let high = c;
	if ( isInside( toRgb( [ lightness, c, h ] ) ) ) low = c;
	else for ( let i = 0; i < 14; i++ ) {
		const middle = ( low + high ) / 2;
		if ( isInside( toRgb( [ lightness, middle, h ] ) ) ) low = middle;
		else high = middle;
	}
	return format( [ ...toRgb( [ lightness, low, h ] ), alpha ] );
}

/**
 * How different two colours look.
 *
 * @param {string} first  Colour.
 * @param {string} second Colour.
 * @return {number} 0 for the same colour, about 0.02 for a difference one can just see. Infinity when one cannot be read.
 */
export function distance( first, second ) {
	const [ a, b ] = [ parse( first ), parse( second ) ];
	if ( ! a || ! b ) return Infinity;
	const [ x, y ] = [ toLab( a.slice( 0, 3 ) ), toLab( b.slice( 0, 3 ) ) ];
	return Math.hypot( x[ 0 ] - y[ 0 ], x[ 1 ] - y[ 1 ], x[ 2 ] - y[ 2 ], a[ 3 ] - b[ 3 ] );
}

/**
 * The colour that looks most like another one, to take its place.
 *
 * @param {string}                                 color Colour.
 * @param {Array<{ slug: string, color: string }>} list  Colours to choose from.
 * @return {string} Slug, or empty when the list is empty.
 */
export function nearest( color, list ) {
	return [ ...list ].sort( ( a, b ) => distance( color, a.color ) - distance( color, b.color ) )[ 0 ]?.slug || '';
}

/**
 * Works out what the colours are for: from where the design uses them, then from their names, then from how they look.
 *
 * @param {Array<{ slug: string, color: string }>} colors Colours of the design.
 * @param {Object<string, string>}                 use    Slug or colour of text, background, heading, link, buttonText
 *                                                        and buttonBackground, as far as known.
 * @return {Object<string, string>} Slug by role. A role that no colour has is missing.
 */
export function findRoles( colors, use = {} ) {
	const roles = {};
	const looks = new Map( colors.map( ( c ) => [ c.slug, parse( c.color ) ] ) );
	/** Whether a colour is still without a role. */
	const free = ( slug ) => looks.has( slug ) && ! Object.values( roles ).includes( slug );
	/** Gives a role to a colour, unless one of them is taken. */
	const give = ( role, slug ) => {
		if ( ! roles[ role ] && free( slug ) ) roles[ role ] = slug;
	};
	give( 'background', use.background );
	give( 'text', use.text );
	for ( const role of ROLES ) give( role, colors.find( ( c ) => c.slug === role )?.slug );
	for ( const role of ROLES ) give( role, colors.find( ( c ) => free( c.slug ) && NAMES[ role ].test( c.slug.replace( /-(colou?r|clr)$/, '' ) ) )?.slug );

	/** Colours without a role that are solid, with their lightness and chroma. */
	const rest = () => colors.filter( ( c ) => free( c.slug ) && looks.get( c.slug )?.[ 3 ] === 1 ).map( ( c ) => ( { ...c, lch: toLch( looks.get( c.slug ).slice( 0, 3 ) ) } ) );
	/** Colours without a role that are neither grey, nor nearly black or white. */
	const vivid = () => rest().filter( ( { lch } ) => lch[ 1 ] >= 0.05 && lch[ 0 ] > 0.25 && lch[ 0 ] < 0.9 );
	for ( const slug of [ use.buttonBackground, use.link ] ) if ( vivid().some( ( c ) => c.slug === slug ) ) give( 'primary', slug );
	for ( const role of BRAND ) give( role, vivid()[ 0 ]?.slug );

	const page = colors.find( ( c ) => c.slug === roles.background )?.color || '#ffffff';
	/** The grey without a role whose contrast with the page lies between two values and is nearest to a third. */
	const grey = ( min, max, best ) => rest()
		.map( ( c ) => ( { ...c, ratio: contrast( c.color, page ) } ) )
		.filter( ( c ) => c.lch[ 1 ] < 0.05 && c.ratio >= min && c.ratio <= max )
		.sort( ( a, b ) => Math.abs( a.ratio - best ) - Math.abs( b.ratio - best ) )[ 0 ]?.slug;
	give( 'muted', grey( 3, 12, 6 ) );
	give( 'surface', grey( 1.01, 1.2, 1.08 ) );
	give( 'border', grey( 1.1, 2.5, 1.3 ) );
	return roles;
}

/**
 * Sorts colours: brand, page, text, then the others by hue and lightness, with greys last.
 *
 * @template {{ slug: string, color: string }} T
 * @param {T[]}                    colors Colours.
 * @param {Object<string, string>} roles  Slug by role.
 * @return {T[]} Sorted copy.
 */
export function sort( colors, roles ) {
	/** Place of a colour in the palette, as numbers to compare one after another. */
	const place = ( { slug, color } ) => {
		const role = ROLES.findIndex( ( r ) => roles[ r ] === slug );
		if ( role >= 0 ) return [ role, 0, 0 ];
		const look = parse( color );
		if ( ! look ) return [ 99, 99, 0 ];
		const [ l, c, h ] = toLch( look.slice( 0, 3 ) );
		// Neighbouring hues count as one, so the shades of a colour stay together from dark to light.
		return [ 50, c < GREY ? 98 : Math.floor( turn( h + 15 ) / 30 ), l ];
	};
	const places = new Map( colors.map( ( c ) => [ c, place( c ) ] ) );
	return [ ...colors ].sort( ( a, b ) => {
		const [ x, y ] = [ places.get( a ), places.get( b ) ];
		return x[ 0 ] - y[ 0 ] || x[ 1 ] - y[ 1 ] || x[ 2 ] - y[ 2 ];
	} );
}

/**
 * Splits colours into the groups of a palette.
 *
 * @template {{ slug: string }} T
 * @param {T[]}                    colors Sorted colours.
 * @param {Object<string, string>} roles  Slug by role.
 * @return {{ brand: T[], page: T[], text: T[], extra: T[] }} Colours by group.
 */
export function group( colors, roles ) {
	const groups = { brand: [], page: [], text: [], extra: [] };
	for ( const color of colors ) {
		const role = ROLES.find( ( r ) => roles[ r ] === color.slug );
		groups[ ! role ? 'extra' : BRAND.includes( role ) ? 'brand' : [ 'background', 'surface' ].includes( role ) ? 'page' : 'text' ].push( color );
	}
	return groups;
}

/**
 * The pairs of text and background that every page depends on.
 *
 * @param {Array<{ slug: string, color: string }>} design Colours of the design. They decide which text is on the cards.
 * @param {Object<string, string>}                 roles  Slug by role.
 * @param {Object<string, string>}                 use    Where the design uses its colours, as for findRoles().
 * @return {Array<{ id: string, text: string, background: string }>} Pairs, each side a slug or a colour.
 */
export function mainPairs( design, roles, use = {} ) {
	const values = new Map( design.map( ( c ) => [ c.slug, c.color ] ) );
	/** Colour behind a slug, or the colour itself. */
	const value = ( key ) => values.get( key ) ?? key;
	const text = roles.text || use.text;
	const page = roles.background || use.background;
	const pairs = [];
	/** Notes a pair when both sides are known. */
	const add = ( id, top, under ) => {
		if ( top && under && top !== under && parse( value( top ) ) && parse( value( under ) ) ) pairs.push( { id, text: top, background: under } );
	};
	add( 'text', text, page );
	if ( roles.surface && text && page ) {
		// Dark cards on a light page, or the other way round, carry text in the colour of the page.
		const turned = contrast( value( text ), value( roles.surface ) ) < 3 && contrast( value( page ), value( roles.surface ) ) >= 3;
		add( 'surface', turned ? page : text, roles.surface );
	}
	add( 'muted', roles.muted, page );
	const button = parse( value( use.buttonBackground ) )?.[ 3 ] ? use.buttonBackground : '';
	// A button without a background shows its text on the page.
	if ( use.buttonText && ! button ) add( 'button', use.buttonText, page );
	else add( 'button', use.buttonText || readableOn( value( button || roles.primary ) ), button || roles.primary );
	return pairs;
}

/**
 * Moves the lightness of a colour as little as possible until it has enough contrast.
 *
 * @param {number[]} lch   Lightness, chroma and hue.
 * @param {number}   alpha Opacity.
 * @param {Array}    needs Pairs of a colour and the contrast needed with it.
 * @return {string|null} Hexadecimal colour, or null when no lightness is enough.
 */
function settle( [ l, c, h ], alpha, needs ) {
	for ( let step = 0; step <= 1; step += 0.01 ) {
		for ( const lightness of step ? [ l - step, l + step ] : [ l ] ) {
			if ( lightness < -0.01 || lightness > 1.01 ) continue;
			const color = fit( [ lightness, c, h ], alpha );
			if ( needs.every( ( [ other, ratio ] ) => contrast( color, other ) >= ratio ) ) return color;
		}
	}
	return null;
}

/** Whether a hue looks like mud at this lightness, as dark yellows do. */
const isMuddy = ( [ l, , h ] ) => l < 0.62 && h > 70 && h < 120;

/**
 * Makes a new palette. Colours keep their part in the design: what was light stays light and what was dark stays dark.
 * Text on the page, text on cards, muted text on the page and text on buttons reach 4.5 to 1. Only locked colours, or
 * fixed colours that rule each other out, can prevent that.
 *
 * @param {Object}                                 options        Options.
 * @param {Array<{ slug: string, color: string }>} options.design Colours of the design, which every shuffle starts from.
 * @param {Array<{ slug: string, color: string }>} options.colors Colours in use now.
 * @param {Object<string, string>}                 options.roles  Slug by role.
 * @param {Object<string, string>}                 options.use    Where the design uses its colours, as for findRoles().
 * @param {string[]}                               options.locked Slugs that keep their colour.
 * @param {Function}                               options.random Source of numbers from 0 to 1.
 * @return {{ harmony: string, colors: Object<string, string>, failed: string[] }} Colours by slug, and the IDs of the
 *         pairs from mainPairs() that stay hard to read.
 */
export function shuffle( { design, colors, roles, use = {}, locked = [], random = Math.random } ) {
	const now = new Map( colors.map( ( c ) => [ c.slug, c.color ] ) );
	const base = new Map( design.map( ( c ) => [ c.slug, c.color ] ) );
	const start = new Map();
	const alphas = new Map();
	const placed = new Map();
	const page = parse( now.get( roles.background ) ) || [ 1, 1, 1, 1 ];
	for ( const [ slug, color ] of now ) {
		let look = parse( color );
		if ( ! look || locked.includes( slug ) ) {
			placed.set( slug, color );
			if ( ! look ) continue;
		}
		const original = parse( base.get( slug ) );
		// Starting from the design each time keeps many shuffles from drifting away. A colour that was made much lighter or darker by hand stays so.
		if ( original && ! locked.includes( slug ) && Math.abs( toLch( original.slice( 0, 3 ) )[ 0 ] - toLch( look.slice( 0, 3 ) )[ 0 ] ) < 0.2 ) look = original;
		// Text and backgrounds become solid, because contrast cannot be promised for a colour that shows what is behind it.
		if ( look[ 3 ] < 1 && ! locked.includes( slug ) && ROLES.some( ( r ) => r !== 'border' && roles[ r ] === slug ) ) look = blend( look, page );
		start.set( slug, toLch( look.slice( 0, 3 ) ) );
		alphas.set( slug, look[ 3 ] );
	}
	/** Starting point of a role. */
	const from = ( role ) => start.get( roles[ role ] );
	/** A number between two others. */
	const some = ( min, max ) => min + random() * ( max - min );

	const names = Object.keys( HARMONIES );
	const next = new Map( [ ...start ].map( ( [ slug, lch ] ) => [ slug, [ ...lch ] ] ) );
	const brand = BRAND.map( ( role, i ) => ( { slug: roles[ role ], lch: from( role ), place: i } ) ).filter( ( b ) => b.lch );

	// The hue comes from a locked brand colour when there is one. Otherwise the least muddy of a few tries wins.
	const anchor = brand.find( ( b ) => locked.includes( b.slug ) && b.lch[ 1 ] >= GREY );
	const tries = Array.from( { length: 6 }, () => {
		const harmony = names[ Math.min( Math.floor( random() * names.length ), names.length - 1 ) ];
		const side = random() < 0.5 ? -1 : 1;
		const turns = HARMONIES[ harmony ].map( ( degrees ) => degrees * side );
		const hue = anchor ? turn( anchor.lch[ 2 ] - turns[ anchor.place ] ) : random() * 360;
		const mud = brand.filter( ( b ) => ! locked.includes( b.slug ) && isMuddy( [ b.lch[ 0 ], 0, turn( hue + turns[ b.place ] ) ] ) ).length;
		return { harmony, turns, hue, mud };
	} );
	const { harmony, turns, hue } = tries.reduce( ( best, one ) => ( one.mud < best.mud ? one : best ) );

	const strength = some( 0.85, 1.25 );
	brand.forEach( ( { slug, lch: [ l, c ], place }, i ) => {
		const h = turn( hue + turns[ place ] );
		let lightness = clamp( l + some( -0.04, 0.04 ), Math.min( l, 0.2 ), Math.max( l, 0.92 ) );
		if ( isMuddy( [ lightness, 0, h ] ) && l >= 0.5 ) lightness = 0.76;
		// Shades of one hue need distance in lightness to be told apart.
		const before = i && harmony === 'monochrome' ? next.get( brand[ i - 1 ].slug )[ 0 ] : null;
		if ( before !== null && Math.abs( lightness - before ) < 0.1 ) lightness = before + ( before > 0.55 ? -0.14 : 0.14 );
		next.set( slug, [ lightness, c < GREY ? some( 0.05, 0.14 ) : clamp( c * strength, 0.05, 0.22 ), h ] );
	} );

	const neutral = brand.length && random() < 0.4 ? next.get( brand[ brand.length - 1 ].slug )[ 2 ] : hue;
	const tint = some( 0.002, 0.014 );
	/** Chroma of a colour that is a tint of the page or its text. */
	const soft = ( c, times ) => ( c > 0.04 ? c * strength : tint * times );
	const pageStart = from( 'background' );
	const pageShift = pageStart && pageStart[ 0 ] > 0.97 && random() < 0.6 ? -some( 0, 0.015 ) : 0;
	for ( const [ role, times ] of [ [ 'background', 1 ], [ 'surface', 1.5 ], [ 'text', 2 ], [ 'muted', 2 ], [ 'border', 1.5 ] ] ) {
		if ( ! from( role ) ) continue;
		const [ l, c ] = from( role );
		// Cards and lines keep their distance from the page.
		const isText = role === 'text' || role === 'muted';
		next.set( roles[ role ], [ clamp( isText ? l : l + pageShift, 0, 1 ), role === 'background' && l + pageShift > 0.995 ? 0 : soft( c, times ), neutral ] );
	}
	for ( const [ slug, [ l, c, h ] ] of start ) {
		if ( ROLES.some( ( r ) => roles[ r ] === slug ) ) continue;
		const like = brand.filter( ( b ) => b.lch[ 1 ] >= GREY ).sort( ( a, b ) => Math.abs( between( a.lch[ 2 ], h ) ) - Math.abs( between( b.lch[ 2 ], h ) ) )[ 0 ];
		// Black and white stay. A grey takes the tint of the page, and a shade follows the brand colour it is closest to.
		if ( c < GREY ) next.set( slug, c < 0.002 && ( l > 0.995 || l < 0.02 ) ? [ l, 0, 0 ] : [ l, Math.max( c, tint ), neutral ] );
		else next.set( slug, [ l, c * strength, like ? turn( next.get( like.slug )[ 2 ] + clamp( between( like.lch[ 2 ], h ), -30, 30 ) ) : hue ] );
	}

	const pairs = mainPairs( [ ...start ].map( ( [ slug, lch ] ) => ( { slug, color: fit( lch ) } ) ), roles, use );
	const first = new Map( [ ...start ].map( ( [ slug, lch ] ) => [ slug, fit( lch ) ] ) );
	/** Colours that a colour must be readable with, as far as they are known by now. */
	const needs = ( slug ) => pairs.flatMap( ( p ) => {
		const other = p.text === slug ? p.background : p.background === slug ? p.text : '';
		const color = placed.get( other ) || ( start.has( other ) ? '' : other );
		return color ? [ [ color, AA ] ] : [];
	} );
	/** What was readable in the design with the page, its text or white, and would better stay so. Links and headings should be readable in any case. */
	const wishes = ( slug ) => [ roles.background, roles.text, '#ffffff' ].flatMap( ( other ) => {
		const isLink = other === roles.background && ( slug === use.link || slug === use.heading );
		if ( ! other || other === slug || alphas.get( slug ) < 1 || ( ! isLink && contrast( first.get( slug ), first.get( other ) || other ) < AA ) ) return [];
		const color = placed.get( other ) || ( start.has( other ) ? '' : other );
		return color ? [ [ color, AA ] ] : [];
	} );
	/** Room that a page or card leaves for its text. */
	const room = ( slug ) => {
		const isPage = slug === roles.background;
		if ( ! isPage && ! ( slug === roles.surface && pairs.some( ( p ) => p.id === 'surface' && p.text !== roles.background ) ) ) return [];
		const text = placed.get( roles.text ) || first.get( roles.text ) || use.text;
		const under = placed.get( roles.background ) || first.get( roles.background ) || use.background || '#ffffff';
		const isDark = parse( text ) && ! placed.has( roles.background ) ? luminance( parse( text ).slice( 0, 3 ) ) < luminance( parse( under ).slice( 0, 3 ) ) : readableOn( under ) === '#000000';
		return [ [ isDark ? '#000000' : '#ffffff', ROOM ] ];
	};
	const button = pairs.find( ( p ) => p.id === 'button' );
	const order = [ roles.background, roles.surface, roles.text, roles.muted, button?.text, button?.background, ...BRAND.map( ( r ) => roles[ r ] ), ...start.keys() ];
	for ( const slug of order ) {
		if ( ! start.has( slug ) || placed.has( slug ) ) continue;
		const [ must, more, space ] = [ needs( slug ), wishes( slug ), room( slug ) ];
		const lch = next.get( slug );
		const alpha = alphas.get( slug );
		placed.set( slug, settle( lch, alpha, [ ...must, ...space, ...more ] ) || settle( lch, alpha, [ ...must, ...space ] ) || settle( lch, alpha, must ) || settle( lch, alpha, must.slice( 0, 1 ) ) || fit( lch, alpha ) );
	}
	/** Colour of one side of a pair. */
	const shown = ( key ) => placed.get( key ) || key;
	return {
		harmony,
		colors: Object.fromEntries( placed ),
		failed: pairs.filter( ( p ) => contrast( shown( p.text ), shown( p.background ) ) < AA ).map( ( p ) => p.id ),
	};
}
