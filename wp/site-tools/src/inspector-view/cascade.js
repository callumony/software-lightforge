/** Finds the CSS rules that apply to an element and which one decides a property. */

const INHERITED = new Set( [ 'color', 'font-family', 'font-size', 'font-weight', 'line-height', 'letter-spacing', 'text-align', 'text-transform' ] );
const SIDES = [ 'top', 'right', 'bottom', 'left' ];

/**
 * Splits a selector list or argument at commas that are not inside brackets or quotes.
 *
 * @param {string} text Selector list.
 * @return {string[]} Selectors.
 */
function split( text ) {
	const parts = [];
	let depth = 0, quote = '', from = 0;
	for ( let i = 0; i < text.length; i++ ) {
		const c = text[ i ];
		if ( c === '\\' ) i++;
		else if ( quote ) quote = c === quote ? '' : quote;
		else if ( c === '"' || c === "'" ) quote = c;
		else if ( c === '(' || c === '[' ) depth++;
		else if ( c === ')' || c === ']' ) depth--;
		else if ( c === ',' && ! depth ) { parts.push( text.slice( from, i ).trim() ); from = i + 1; }
	}
	parts.push( text.slice( from ).trim() );
	return parts.filter( Boolean );
}

/**
 * Compares two specificities or layer positions.
 *
 * @param {number[]} a First.
 * @param {number[]} b Second.
 * @return {number} Positive when the first is higher.
 */
function compare( a, b ) {
	for ( let i = 0; i < Math.max( a.length, b.length ); i++ ) {
		const x = a[ i ] ?? Infinity, y = b[ i ] ?? Infinity;
		if ( x !== y ) return x > y ? 1 : -1;
	}
	return 0;
}

/**
 * End of the bracket that opens at a position.
 *
 * @param {string} text Selector.
 * @param {number} from Position of the opening bracket.
 * @return {number} Position of the closing bracket.
 */
function closing( text, from ) {
	let depth = 0, quote = '';
	for ( let i = from; i < text.length; i++ ) {
		const c = text[ i ];
		if ( c === '\\' ) i++;
		else if ( quote ) quote = c === quote ? '' : quote;
		else if ( c === '"' || c === "'" ) quote = c;
		else if ( c === '(' || c === '[' ) depth++;
		else if ( ( c === ')' || c === ']' ) && ! --depth ) return i;
	}
	return text.length;
}

/**
 * Specificity of one selector.
 *
 * @param {string} selector Selector without commas at the top level.
 * @return {number[]} Counts of ids, classes and types.
 */
function specificity( selector ) {
	const total = [ 0, 0, 0 ];
	const add = ( counts ) => counts.forEach( ( n, i ) => { total[ i ] += n; } );
	const highest = ( list ) => list.map( specificity ).reduce( ( a, b ) => ( compare( a, b ) >= 0 ? a : b ), [ 0, 0, 0 ] );
	const name = /^(?:\\[0-9a-f]{1,6}\s?|\\.|[\w-]|[^\x00-\x7F])+/i;
	let i = 0;
	while ( i < selector.length ) {
		const c = selector[ i ];
		const word = name.exec( selector.slice( i + 1 ) )?.[ 0 ] || '';
		if ( c === '#' ) { total[ 0 ]++; i += 1 + word.length; }
		else if ( c === '.' ) { total[ 1 ]++; i += 1 + word.length; }
		else if ( c === '[' ) { total[ 1 ]++; i = closing( selector, i ) + 1; }
		else if ( c === ':' ) {
			const element = selector[ i + 1 ] === ':';
			const pseudo = element ? name.exec( selector.slice( i + 2 ) )?.[ 0 ] || '' : word;
			i += ( element ? 2 : 1 ) + pseudo.length;
			let inner = '';
			if ( selector[ i ] === '(' ) {
				const end = closing( selector, i );
				inner = selector.slice( i + 1, end );
				i = end + 1;
			}
			if ( element || /^(before|after|first-line|first-letter)$/.test( pseudo ) ) total[ 2 ]++;
			else if ( /^(is|not|has|matches)$/.test( pseudo ) ) add( highest( split( inner ) ) );
			else if ( /^nth-(last-)?child$/.test( pseudo ) ) {
				total[ 1 ]++;
				if ( / of /.test( inner ) ) add( highest( split( inner.split( / of /, 2 )[ 1 ] ) ) );
			} else if ( pseudo !== 'where' ) total[ 1 ]++;
		} else {
			const type = name.exec( selector.slice( i ) )?.[ 0 ];
			if ( type ) { total[ 2 ]++; i += type.length; } else i++;
		}
	}
	return total;
}

/**
 * Reads every stylesheet of the page into a flat list of rules.
 *
 * @return {{rules: Object[], blocked: CSSStyleSheet[]}} Rules in order, and sheets the browser does not let a page read.
 */
export function readSheets() {
	const rules = [];
	const blocked = [];
	const layers = new Map();
	let anonymous = 0;

	/** Position of a cascade layer: one number per level, in order of first use. */
	const layer = ( base, name ) => {
		let key = base.key, path = base.path;
		for ( const part of name ? name.split( '.' ) : [ `(${ ++anonymous })` ] ) {
			if ( ! layers.has( key ) ) layers.set( key, [] );
			const names = layers.get( key );
			if ( ! names.includes( part ) ) names.push( part );
			path = [ ...path, names.indexOf( part ) ];
			key = `${ key }/${ part }`;
		}
		return { key, path };
	};

	/** Reads one sheet, unless it is off or belongs to another site. */
	const sheet = ( from, level, owner = from ) => {
		if ( ! from || from.disabled || ( from.media?.mediaText && ! matchMedia( from.media.mediaText ).matches ) ) return;
		let list;
		try { list = from.cssRules; } catch { blocked.push( from ); return; }
		walk( list, { level, owner, parent: '', when: [] } );
	};

	/** Reads a list of rules, following only the conditions that are met now. */
	const walk = ( list, at ) => {
		for ( const rule of list ) {
			const kind = rule.constructor.name;
			if ( kind === 'CSSStyleRule' ) {
				// A nested rule without & is relative to its parent.
				const own = rule.selectorText;
				const selector = ! at.parent ? own : split( own ).map( ( s ) => ( s.includes( '&' ) ? s : `& ${ s }` ).replaceAll( '&', `:is(${ at.parent })` ) ).join( ', ' );
				rules.push( { selector, shown: own, style: rule.style, sheet: at.owner, layer: at.level.path, when: at.when, maybe: !! at.maybe, order: rules.length } );
				if ( rule.cssRules?.length ) walk( rule.cssRules, { ...at, parent: selector } );
			} else if ( kind === 'CSSNestedDeclarations' ) {
				if ( at.parent ) rules.push( { selector: at.parent, shown: at.parent, style: rule.style, sheet: at.owner, layer: at.level.path, when: at.when, maybe: !! at.maybe, order: rules.length } );
			} else if ( kind === 'CSSImportRule' ) {
				if ( rule.media?.mediaText && ! matchMedia( rule.media.mediaText ).matches ) continue;
				sheet( rule.styleSheet, typeof rule.layerName === 'string' ? layer( at.level, rule.layerName ) : at.level );
			} else if ( kind === 'CSSMediaRule' ) {
				if ( matchMedia( rule.media.mediaText ).matches ) walk( rule.cssRules, { ...at, when: [ ...at.when, `@media ${ rule.media.mediaText }` ] } );
			} else if ( kind === 'CSSSupportsRule' ) {
				if ( CSS.supports( rule.conditionText ) ) walk( rule.cssRules, at );
			} else if ( kind === 'CSSLayerBlockRule' ) walk( rule.cssRules, { ...at, level: layer( at.level, rule.name ) } );
			else if ( kind === 'CSSLayerStatementRule' ) for ( const name of rule.nameList ) layer( at.level, name );
			// Whether these apply depends on more than the page can ask, so their rules are marked as uncertain.
			else if ( rule.cssRules && /^CSS(Container|Scope)Rule$/.test( kind ) ) walk( rule.cssRules, { ...at, maybe: true, when: [ ...at.when, rule.cssText.split( '{', 1 )[ 0 ].trim() ] } );
		}
	};

	const top = { key: '', path: [] };
	for ( const from of [ ...document.styleSheets, ...( document.adoptedStyleSheets || [] ) ] ) sheet( from, top );
	return { rules, blocked };
}

/**
 * Rules that apply to an element, the strongest first.
 *
 * @param {Element}  el    Element.
 * @param {Object[]} rules Rules of the page.
 * @return {Object[]} Matching rules with their specificity.
 */
export function rulesFor( el, rules ) {
	const found = [];
	for ( const rule of rules ) {
		let weight = null;
		try {
			if ( ! el.matches( rule.selector ) ) continue;
			for ( const one of split( rule.selector ) ) {
				if ( ! el.matches( one ) ) continue;
				const own = specificity( one );
				if ( ! weight || compare( own, weight ) > 0 ) weight = own;
			}
		} catch { continue; }
		found.push( { ...rule, weight: weight || [ 0, 0, 0 ] } );
	}
	return found.sort( ( a, b ) => compare( b.layer, a.layer ) || compare( b.weight, a.weight ) || b.order - a.order );
}

/**
 * Names under which a property can be set, the exact one first.
 *
 * @param {string}              name     Property.
 * @param {CSSStyleDeclaration} computed Computed style, for the writing direction.
 * @return {string[]} Property names.
 */
function names( name, computed ) {
	const [ box, side ] = name.split( '-' );
	if ( ( box === 'margin' || box === 'padding' ) && SIDES.includes( side ) ) {
		const list = [ name, box ];
		if ( computed.writingMode === 'horizontal-tb' ) {
			const inline = side === 'left' || side === 'right';
			const start = inline ? ( side === 'left' ) === ( computed.direction !== 'rtl' ) : side === 'top';
			const axis = inline ? 'inline' : 'block';
			list.push( `${ box }-${ axis }-${ start ? 'start' : 'end' }`, `${ box }-${ axis }` );
		}
		return list;
	}
	if ( name === 'background-color' || name === 'background-image' ) return [ name, 'background' ];
	if ( /^font-|^line-height$/.test( name ) ) return [ name, 'font' ];
	return [ name ];
}

/**
 * Value a declaration block gives to a property.
 *
 * @param {CSSStyleDeclaration} style Declarations.
 * @param {string[]}            list  Names to try.
 * @return {{value: string, important: boolean}|null} Value as written.
 */
function declared( style, list ) {
	for ( const name of list ) {
		const value = style.getPropertyValue( name );
		if ( value ) return { value, important: style.getPropertyPriority( name ) === 'important' };
	}
	return null;
}

/**
 * Finds what sets a property on an element or, for inherited properties, on an element around it.
 *
 * @param {Element}  el    Element.
 * @param {string}   name  Property.
 * @param {Function} match Returns the rules of an element.
 * @return {{value: string, el: Element, rule: ?Object, inline: boolean, maybe: boolean}|null} The source, or null when no readable rule sets it.
 */
export function sourceOf( el, name, match ) {
	for ( let at = el; at; at = at.parentElement ) {
		const list = names( name, getComputedStyle( at ) );
		const inline = at.style ? declared( at.style, list ) : null;
		let best = inline && { ...inline, el: at, rule: null, inline: true, maybe: false };
		for ( const rule of match( at ) ) {
			const own = declared( rule.style, list );
			if ( ! own ) continue;
			// The list is sorted for normal declarations. Among important ones the lowest layer wins.
			const wins = ! best || ( own.important && ( ! best.important || ( best.rule && compare( best.rule.layer, rule.layer ) > 0 ) ) );
			if ( wins ) best = { ...own, el: at, rule, inline: false, maybe: !! rule.maybe };
		}
		if ( best && ! ( INHERITED.has( name ) && /^(inherit|unset)$/.test( best.value ) ) ) return best;
		if ( ! INHERITED.has( name ) ) return best;
	}
	return null;
}
