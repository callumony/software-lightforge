/** The part of the panel that explains the styles of an element. */
import { __, _n, sprintf } from '@wordpress/i18n';
import { readSheets, rulesFor, sourceOf } from './cascade';
import { ownerName, selectorOf } from './describe';

const SIDES = [ 'top', 'right', 'bottom', 'left' ];
const SIDE_NAMES = { top: __( 'top', 'liteforge-site-tools' ), right: __( 'right', 'liteforge-site-tools' ), bottom: __( 'bottom', 'liteforge-site-tools' ), left: __( 'left', 'liteforge-site-tools' ) };
const PRESET = /var\(\s*--wp--(?:preset|custom)--([\w-]+?)--([\w-]+)/;
const LIMIT = 60;
const CLEAR = /^(transparent|rgba\(.*,\s*0\)|.*\/\s*0\))$/;

/**
 * Explains where the visible properties of an element come from.
 *
 * @param {Element}  el      Element.
 * @param {Function} sheetOf Describes a stylesheet.
 * @return {{rows: Object[], rules: Object[], blocked: Object[]}} Properties, matching rules and unreadable sheets.
 */
export function explain( el, sheetOf ) {
	const { rules, blocked } = readSheets();
	const cache = new Map();
	const match = ( at ) => {
		if ( ! cache.has( at ) ) cache.set( at, rulesFor( at, rules ) );
		return cache.get( at );
	};
	const unknown = blocked.length ? __( 'Browser default, or a stylesheet that cannot be read', 'liteforge-site-tools' ) : __( 'Browser default', 'liteforge-site-tools' );

	/** One sentence about the source of a property, with the value as it was written. */
	const say = ( name, at = el ) => {
		const found = sourceOf( at, name, match );
		if ( ! found ) return { from: unknown };
		const sheet = found.rule && sheetOf( found.rule.sheet );
		const preset = PRESET.exec( found.value );
		const extra = [];
		/* translators: 1: Kind of setting, such as color. 2: Name of the setting. */
		if ( preset ) extra.push( sprintf( __( 'uses the theme setting %1$s “%2$s”', 'liteforge-site-tools' ), preset[ 1 ], preset[ 2 ] ) );
		/* translators: %s: Element that passes the value on. */
		if ( found.el !== el ) extra.push( sprintf( __( 'set on the surrounding element %s', 'liteforge-site-tools' ), selectorOf( found.el ) ) );
		if ( found.maybe ) extra.push( __( 'only while its condition is met, which the page cannot check', 'liteforge-site-tools' ) );
		return {
			written: found.value.trim(),
			selector: found.rule?.shown,
			from: sheet ? [ sheet.text, ownerName( sheet.owner ) ].filter( Boolean ).join( ' – ' ) : __( 'Set on the element itself (style attribute)', 'liteforge-site-tools' ),
			edit: sheet?.edit,
			extra: extra.join( '; ' ),
		};
	};

	/** The four sides of a spacing property, joined where they have the same source. */
	const sides = ( box ) => {
		const groups = new Map();
		for ( const side of SIDES ) {
			const one = say( `${ box }-${ side }` );
			const key = JSON.stringify( [ one.from, one.selector, one.written ] );
			if ( ! groups.has( key ) ) groups.set( key, { ...one, sides: [] } );
			groups.get( key ).sides.push( side );
		}
		return [ ...groups.values() ].map( ( g ) => ( { ...g, sides: g.sides.length === 4 ? '' : g.sides.map( ( side ) => SIDE_NAMES[ side ] ).join( ', ' ) } ) );
	};

	const style = getComputedStyle( el );
	const four = ( box ) => SIDES.map( ( side ) => style.getPropertyValue( `${ box }-${ side }` ) ).join( ' ' );
	const rows = [
		{ label: __( 'Text color', 'liteforge-site-tools' ), value: style.color, color: true, sources: [ say( 'color' ) ] },
		{ label: __( 'Font', 'liteforge-site-tools' ), value: style.fontFamily, sources: [ say( 'font-family' ) ] },
		{ label: __( 'Text size', 'liteforge-site-tools' ), value: style.fontSize, sources: [ say( 'font-size' ) ] },
		{ label: __( 'Space inside', 'liteforge-site-tools' ), value: four( 'padding' ), sources: sides( 'padding' ) },
		{ label: __( 'Space outside', 'liteforge-site-tools' ), value: four( 'margin' ), sources: sides( 'margin' ) },
	];

	// A background is not inherited. What shows through belongs to the nearest element that has one.
	let painted = el;
	const paints = ( at ) => { const s = getComputedStyle( at ); return s.backgroundImage !== 'none' ? 'background-image' : CLEAR.test( s.backgroundColor ) ? '' : 'background-color'; };
	while ( painted && ! paints( painted ) ) painted = painted.parentElement;
	const property = painted && paints( painted );
	rows.push( {
		label: __( 'Background', 'liteforge-site-tools' ),
		value: painted ? getComputedStyle( painted ).getPropertyValue( property ) : __( 'None. The browser shows its own page color.', 'liteforge-site-tools' ),
		color: property === 'background-color',
		sources: painted ? [ say( property, painted ) ] : [],
	} );

	const found = match( el ).map( ( rule ) => ( { selector: rule.shown, when: rule.when, maybe: rule.maybe, css: rule.style.cssText, sheet: sheetOf( rule.sheet ) } ) );
	return { rows, rules: found, blocked: blocked.map( sheetOf ) };
}

/**
 * Builds the elements that show the explanation.
 *
 * @param {Object}   info Result of explain().
 * @param {Function} h    Creates an element.
 * @return {Element[]} Elements.
 */
export function styleView( info, h ) {
	const source = ( s ) => h( 'p', { class: 'note' },
		s.sides && `${ s.sides }: `,
		s.written && h( 'code', {}, s.written ), s.written && ' ',
		s.from, s.selector && [ ', ', h( 'code', {}, s.selector.slice( 0, 160 ) ) ],
		s.extra && ` (${ s.extra })`,
		s.edit && [ ' ', h( 'a', { href: s.edit }, __( 'Edit', 'liteforge-site-tools' ) ) ]
	);
	const list = h( 'dl', {}, info.rows.map( ( row ) => [
		h( 'dt', {}, row.label ),
		h( 'dd', {}, row.color && h( 'span', { class: 'swatch', style: `background:${ row.value }` } ), row.value.slice( 0, 200 ), row.sources.map( source ) ),
	] ) );
	const count = info.rules.length;
	const all = h( 'details', {},
		/* translators: %d: Number of CSS rules. */
		h( 'summary', {}, sprintf( _n( '%d CSS rule applies to this element', '%d CSS rules apply to this element', count, 'liteforge-site-tools' ), count ) ),
		h( 'ul', {}, info.rules.slice( 0, LIMIT ).map( ( rule ) => h( 'li', {},
			h( 'code', {}, `${ rule.when.map( ( w ) => `${ w } ` ).join( '' ) }${ rule.selector.slice( 0, 200 ) } { ${ rule.css.slice( 0, 300 ) }${ rule.css.length > 300 ? ' …' : '' } }` ),
			h( 'p', { class: 'note' }, [ rule.sheet.text, ownerName( rule.sheet.owner ), rule.sheet.note ].filter( Boolean ).join( ' – ' ) )
		) ) ),
		/* translators: %d: Number of CSS rules that are not listed. */
		count > LIMIT && h( 'p', { class: 'note' }, sprintf( __( '%d weaker rules are not listed.', 'liteforge-site-tools' ), count - LIMIT ) )
	);
	const blocked = info.blocked.length > 0 && h( 'p', { class: 'note' }, /* translators: %s: List of stylesheets. */ sprintf( __( 'The browser does not let this page read these stylesheets, so their rules are missing here: %s', 'liteforge-site-tools' ), info.blocked.map( ( s ) => s.text ).join( ', ' ) ) );
	return [ list, blocked, h( 'p', { class: 'note' }, __( 'This is how the element looks now. Rules for other screen sizes, for pointing or for keyboard focus are listed only while they are active. Animations are not included.', 'liteforge-site-tools' ) ), all ].filter( Boolean );
}
