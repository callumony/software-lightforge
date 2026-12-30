import { luminance } from './palette.js';

let probe;
let canvas;

/**
 * Works out a CSS colour the way the browser does, including theme variables and mixed colours.
 *
 * @param {string} value CSS colour.
 * @param {Object} vars  Values of CSS variables, keyed by name.
 * @param {string} text  Colour that currentColor stands for.
 * @return {number[]|null} Red, green and blue from 0 to 255 and opacity from 0 to 1, or null when it is not a colour.
 */
export function readColor( value, vars, text = '#000' ) {
	if ( ! value || ! window.CSS.supports( 'color', value ) ) return null;
	if ( ! probe ) {
		const outer = document.createElement( 'div' );
		outer.hidden = true;
		probe = outer.appendChild( document.createElement( 'span' ) );
		document.body.append( outer );
		canvas = Object.assign( document.createElement( 'canvas' ), { width: 1, height: 1 } ).getContext( '2d', { willReadFrequently: true } );
	}
	const outer = probe.parentNode;
	outer.style.cssText = '';
	for ( const [ name, color ] of Object.entries( vars ) ) outer.style.setProperty( name, color );
	outer.style.color = text;
	probe.style.color = value;
	const computed = window.getComputedStyle( probe ).color;
	// A canvas keeps its old colour when it does not understand the new one, so two different starts reveal that.
	canvas.fillStyle = '#000';
	canvas.fillStyle = computed;
	const first = canvas.fillStyle;
	canvas.fillStyle = '#fff';
	canvas.fillStyle = computed;
	if ( canvas.fillStyle !== first ) return null;
	canvas.clearRect( 0, 0, 1, 1 );
	canvas.fillRect( 0, 0, 1, 1 );
	const [ r, g, b, a ] = canvas.getImageData( 0, 0, 1, 1 ).data;
	return [ r, g, b, a / 255 ];
}

/**
 * Puts a see-through colour on a solid one.
 *
 * @param {number[]} top    Colour.
 * @param {number[]} bottom Solid colour.
 * @return {number[]} Solid colour.
 */
function blend( top, bottom ) {
	return [ 0, 1, 2 ].map( ( i ) => top[ i ] * top[ 3 ] + bottom[ i ] * ( 1 - top[ 3 ] ) ).concat( 1 );
}

/**
 * Contrast of text on a background that lies on the page.
 *
 * @param {number[]|null} text Text colour.
 * @param {number[]|null} back Background colour.
 * @param {number[]|null} page Colour of the page behind it.
 * @return {number|null} From 1 to 21, rounded down to two decimals so a value just below a limit is not shown as the limit.
 */
export function contrast( text, back, page ) {
	if ( ! text || ! back ) return null;
	const solid = blend( back, page && page[ 3 ] === 1 ? page : [ 255, 255, 255, 1 ] );
	const [ a, b ] = [ blend( text, solid ), solid ].map( ( color ) => luminance( color.map( ( v ) => v / 255 ) ) );
	return Math.floor( ( ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 ) ) * 100 ) / 100;
}

/**
 * Writes a colour as #rrggbb, or #rrggbbaa when it is see-through.
 *
 * @param {number[]|null} color Colour.
 * @return {string} Hexadecimal colour.
 */
export function toHex( color ) {
	if ( ! color ) return '#000000';
	const parts = color[ 3 ] < 1 ? [ ...color.slice( 0, 3 ), color[ 3 ] * 255 ] : color.slice( 0, 3 );
	return `#${ parts.map( ( v ) => Math.round( v ).toString( 16 ).padStart( 2, '0' ) ).join( '' ) }`;
}
