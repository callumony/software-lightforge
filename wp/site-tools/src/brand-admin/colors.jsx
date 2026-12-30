/* @jsxRuntime classic */
import { Button, SelectControl, TextControl } from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { call } from './api.js';
import { ColorField, isColor } from './color-field.jsx';
import { contrast, readColor, toHex } from './color-math.js';
import { findRoles, format, group, mainPairs, nearest, parse, shuffle, sort } from './palette.js';

/** Keeps the parts of a colour that are saved. */
const plain = ( { slug = '', name, color } ) => ( { slug, name, color: color.trim() } );
/** Keeps the saved parts of a set of colours. */
const payload = ( colors ) => ( { theme: colors.theme.map( plain ), custom: colors.custom.map( plain ) } );

/**
 * CSS variables for a set of colours.
 *
 * @param {Object} colors   Colours being edited.
 * @param {Array}  defaults Colours of WordPress itself.
 * @return {Object} Values keyed by variable name.
 */
function variables( colors, defaults ) {
	const removed = colors.removed.map( ( c ) => ( { ...c, color: `var(${ c.by })` } ) );
	return Object.fromEntries( [ ...defaults, ...colors.theme, ...colors.custom, ...removed ].filter( ( c ) => c.var && isColor( c.color ) ).map( ( c ) => [ c.var, c.color ] ) );
}

/** Writes a colour as hex, or as an empty text when it is not a colour. */
function hexOf( value, vars, text ) {
	const color = parse( value );
	const read = color ? null : readColor( value, vars, text );
	return color ? format( color ) : read ? toHex( read ) : '';
}

/** Finds the colour that is shown for a CSS variable, also when another colour took its place. */
function behind( name, colors ) {
	let at = name;
	for ( let i = 0; i < 20; i++ ) {
		const next = colors.removed.find( ( c ) => c.var === at )?.by;
		if ( ! next ) break;
		at = next;
	}
	return [ ...colors.theme, ...colors.custom ].find( ( c ) => c.var === at );
}

/** Asks which colour takes the place of one that is removed. */
function Replace( { color, choices, first, onRemove, onCancel } ) {
	const [ by, setBy ] = useState( first );
	return (
		<div className="lfst-brand-inline lfst-brand-replace">
			{ /* The question belongs to the button that was just pressed, so the focus follows. */ }
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize autoFocus label={ sprintf( /* translators: %s: color name. */ __( 'Use instead of %s', 'liteforge-site-tools' ), color.name ) } help={ __( 'Everything on the site that has the removed color gets this one.', 'liteforge-site-tools' ) } value={ by } options={ choices.map( ( c ) => ( { value: c.slug, label: c.name } ) ) } onChange={ setBy } />
			<Button __next40pxDefaultSize variant="secondary" onClick={ () => onRemove( by ) }>{ __( 'Remove and replace', 'liteforge-site-tools' ) }</Button>
			<Button __next40pxDefaultSize variant="tertiary" onClick={ onCancel }>{ __( 'Keep it', 'liteforge-site-tools' ) }</Button>
		</div>
	);
}

/** One line of the list of colours. */
function ColorRow( { color, vars, text, choices, locked, onLock, onChange, onRemove } ) {
	const [ asking, setAsking ] = useState( false );
	/** Removes a new colour at once. A saved one may be in use, so it needs a replacement. */
	const remove = () => ( color.slug ? setAsking( ! asking ) : onRemove( '' ) );
	/** The saved colour that looks most like this one. */
	const first = () => nearest( hexOf( color.color, vars, text ), choices.map( ( c ) => ( { slug: c.slug, color: hexOf( c.color, vars, text ) } ) ) );
	const changed = color.originalColor && ( color.originalColor !== color.color || color.originalName !== color.name );
	return (
		<li>
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize hideLabelFromVision label={ sprintf( /* translators: %s: color name. */ __( 'Name of %s', 'liteforge-site-tools' ), color.name ) } value={ color.name } maxLength={ 80 } onChange={ ( name ) => onChange( { ...color, name } ) } />
			<ColorField name={ color.name } value={ color.color } vars={ vars } text={ text } onChange={ ( value ) => onChange( { ...color, color: value } ) } />
			{ changed && <Button __next40pxDefaultSize variant="tertiary" aria-label={ sprintf( /* translators: %s: color name. */ __( 'Return %s to the theme color', 'liteforge-site-tools' ), color.name ) } onClick={ () => onChange( { ...color, name: color.originalName, color: color.originalColor } ) }>{ __( 'Theme color', 'liteforge-site-tools' ) }</Button> }
			<Button __next40pxDefaultSize variant="tertiary" isPressed={ locked } aria-label={ sprintf( /* translators: %s: color name. */ __( 'Lock %s while shuffling', 'liteforge-site-tools' ), color.name ) } onClick={ onLock }>{ __( 'Lock', 'liteforge-site-tools' ) }</Button>
			{ ( ! color.slug || choices.length > 0 ) && <Button __next40pxDefaultSize variant="tertiary" isDestructive aria-expanded={ color.slug ? asking : undefined } aria-label={ sprintf( /* translators: %s: color name. */ __( 'Remove %s', 'liteforge-site-tools' ), color.name ) } onClick={ remove }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button> }
			{ asking && <Replace color={ color } choices={ choices } first={ first() } onRemove={ onRemove } onCancel={ () => setAsking( false ) } /> }
		</li>
	);
}

/** A part of a page in the colours being edited. */
function Sample( { basics, vars, card } ) {
	return (
		<div className="lfst-brand-sample" style={ { ...vars, color: basics.text, background: basics.background } } role="img" aria-label={ __( 'Example of a heading, text, a link, a card and a button in these colors', 'liteforge-site-tools' ) }>
			<strong style={ { color: basics.heading || undefined } }>{ __( 'A heading on your site', 'liteforge-site-tools' ) }</strong>
			<span>{ __( 'This is how text looks on the background of your pages.', 'liteforge-site-tools' ) } <u style={ { color: basics.link || undefined } }>{ __( 'This is a link.', 'liteforge-site-tools' ) }</u></span>
			{ card && <span className="lfst-brand-sample-card" style={ card }>{ __( 'Text on a card', 'liteforge-site-tools' ) }</span> }
			<span className="lfst-brand-sample-button" style={ { color: basics.buttonText || undefined, background: basics.buttonBackground || undefined } }>{ __( 'Button', 'liteforge-site-tools' ) }</span>
		</div>
	);
}

/**
 * Judges a contrast against WCAG 2.2 AA.
 *
 * @param {number|null} ratio Contrast.
 * @param {boolean}     large Whether only headings use it.
 * @return {string} good, large, bad or unknown.
 */
function judge( ratio, large ) {
	if ( ratio === null ) return 'unknown';
	if ( ratio >= 4.5 ) return 'good';
	return ratio >= 3 && large ? 'large' : 'bad';
}

/** One pair of colours with its contrast. */
function Pair( { pair, vars, text, label } ) {
	const verdict = {
		good: __( 'Easy to read.', 'liteforge-site-tools' ),
		large: __( 'Enough for large headings (24 pixels and up), too little for small ones.', 'liteforge-site-tools' ),
		bad: pair.large ? __( 'Too little, also for large headings, which need 3 to 1.', 'liteforge-site-tools' ) : __( 'Too little. Text needs 4.5 to 1. Make one of the two darker or lighter.', 'liteforge-site-tools' ),
		unknown: __( 'This pair cannot be calculated.', 'liteforge-site-tools' ),
	}[ pair.result ];
	const more = pair.count - pair.places.length;
	return (
		<li className={ `is-${ pair.result }` }>
			<span className="lfst-brand-pair" aria-hidden="true" style={ { ...vars, color: text } }><span style={ { color: pair.text, background: pair.background } }>Aa</span></span>
			<div>
				<strong>{ label }</strong>{ ' ' }
				{ pair.ratio !== null && sprintf( /* translators: %s: contrast ratio, for example 4.5. */ __( '%s to 1.', 'liteforge-site-tools' ), pair.ratio ) } { verdict }
				{ pair.places.length > 0 && <div className="description">{ pair.places.join( ', ' ) }{ more > 0 && ' ' + sprintf( /* translators: %d: number of places. */ _n( 'and %d other place', 'and %d other places', more, 'liteforge-site-tools' ), more ) }</div> }
			</div>
		</li>
	);
}

/** Contrast of the pairs in use, and of a pair to try. */
function Contrast( { base, basics, colors, vars } ) {
	const [ pairs, setPairs ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ trial, setTrial ] = useState( { text: '', background: '' } );
	useEffect( () => { call( '/pairs' ).then( setPairs, ( e ) => setError( e.message ) ); }, [ base ] );
	const all = [ ...colors.theme, ...colors.custom ];
	/** Name of a colour that a style refers to. */
	const nameOf = ( value ) => behind( /^var\((.+)\)$/.exec( value )?.[ 1 ], colors )?.name || value;
	/** Adds the contrast to a pair. */
	const measure = ( pair ) => {
		const page = readColor( basics.background, vars, basics.text );
		const ratio = contrast( readColor( pair.text, vars, basics.text ), readColor( pair.background, vars, basics.text ), page );
		return { ...pair, ratio, result: judge( ratio, pair.large ) };
	};
	/** Heading of a pair. */
	const label = ( pair ) => sprintf( /* translators: 1: text color, 2: background color. */ __( '%1$s on %2$s:', 'liteforge-site-tools' ), nameOf( pair.text ), nameOf( pair.background ) );
	const measured = ( pairs || [] ).map( measure );
	const problems = measured.filter( ( p ) => p.result === 'bad' || p.result === 'large' ).sort( ( a, b ) => a.ratio - b.ratio );
	const rest = measured.filter( ( p ) => ! problems.includes( p ) );
	const options = [ { value: '', label: __( 'Choose a color', 'liteforge-site-tools' ) }, ...all.map( ( c, i ) => ( { value: String( i ), label: c.name } ) ) ];
	const chosen = trial.text !== '' && trial.background !== '' && all[ trial.text ] && all[ trial.background ];
	return (
		<section>
			<h3>{ __( 'Can everyone read it?', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'These are the pairs of text and background that your styles, templates and pages use. Pictures, gradients and colors set in custom CSS are not checked.', 'liteforge-site-tools' ) }</p>
			{ error && <p>{ error }</p> }
			{ pairs && (
				<div role="status" className="lfst-brand-contrast">
					<p><strong>{ problems.length
						? sprintf( /* translators: 1: pairs with a problem, 2: all pairs. */ __( '%1$d of %2$d pairs are hard to read.', 'liteforge-site-tools' ), problems.length, measured.length )
						: sprintf( /* translators: %d: number of pairs. */ __( 'All %d pairs that could be calculated have enough contrast.', 'liteforge-site-tools' ), measured.filter( ( p ) => p.result === 'good' ).length ) }</strong></p>
				</div>
			) }
			{ problems.length > 0 && <ul className="lfst-brand-pairs">{ problems.map( ( p ) => <Pair key={ p.text + p.background } pair={ p } vars={ vars } text={ basics.text } label={ label( p ) } /> ) }</ul> }
			{ rest.length > 0 && (
				<details>
					<summary>{ __( 'Show the other pairs', 'liteforge-site-tools' ) }</summary>
					<ul className="lfst-brand-pairs">{ rest.map( ( p ) => <Pair key={ p.text + p.background } pair={ p } vars={ vars } text={ basics.text } label={ label( p ) } /> ) }</ul>
				</details>
			) }
			<h3>{ __( 'Try a pair', 'liteforge-site-tools' ) }</h3>
			<div className="lfst-brand-columns">
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Text', 'liteforge-site-tools' ) } value={ trial.text } options={ options } onChange={ ( text ) => setTrial( { ...trial, text } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Background', 'liteforge-site-tools' ) } value={ trial.background } options={ options } onChange={ ( background ) => setTrial( { ...trial, background } ) } />
			</div>
			{ chosen && <ul className="lfst-brand-pairs">{ [ measure( { text: all[ trial.text ].color, background: all[ trial.background ].color, large: false, places: [], count: 0 } ) ].map( ( p ) => <Pair key="trial" pair={ p } vars={ vars } text={ basics.text } label={ sprintf( /* translators: 1: text color, 2: background color. */ __( '%1$s on %2$s:', 'liteforge-site-tools' ), all[ trial.text ].name, all[ trial.background ].name ) } /> ) }</ul> }
		</section>
	);
}

/** The home page with the colours being edited, before they are saved. */
function PagePreview( { url, vars } ) {
	const frame = useRef();
	const css = `:root:root{${ Object.entries( vars ).map( ( [ name, value ] ) => `${ name }:${ value }` ).join( ';' ) }}html{margin-top:0!important}#wpadminbar{display:none!important}`;
	/** Puts the colours in the page inside the frame. */
	const paint = () => {
		const page = frame.current?.contentDocument;
		if ( ! page?.head ) return;
		const style = page.getElementById( 'lfst-brand-preview' ) || page.head.appendChild( Object.assign( page.createElement( 'style' ), { id: 'lfst-brand-preview' } ) );
		style.textContent = css;
	};
	useEffect( paint, [ css ] );
	return <iframe ref={ frame } className="lfst-brand-frame" src={ url } title={ __( 'Home page in these colors', 'liteforge-site-tools' ) } onLoad={ paint } />;
}

/** Palettes that were saved to switch between. */
function Palettes( { state, colors, draft, setDraft, run, busy, ready } ) {
	const [ name, setName ] = useState( '' );
	/** Shows a palette on this screen without saving it. */
	const preview = ( palette ) => {
		const own = new Map( state.colors.custom.map( ( c ) => [ c.slug, c ] ) );
		palette.custom.forEach( ( c ) => own.set( c.slug || c.name, { ...own.get( c.slug ), ...c, var: ( own.get( c.slug ) || state.colors.removed.find( ( x ) => x.slug === c.slug ) )?.var } ) );
		const theme = new Map( palette.theme.map( ( c ) => [ c.slug, c ] ) );
		// A palette from before a colour was removed brings that colour back.
		const back = state.colors.removed.filter( ( c ) => c.origin === 'theme' && theme.has( c.slug ) );
		setDraft( { theme: [ ...state.colors.theme, ...back ].map( ( c ) => ( { ...c, ...theme.get( c.slug ) } ) ), custom: [ ...own.values() ], removed: state.colors.removed.filter( ( c ) => ! back.includes( c ) && ! own.has( c.slug ) ), preview: palette.name } );
	};
	return (
		<section>
			<h3>{ __( 'Palettes', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Keep sets of colors and switch between them, for example for a season. Switching never removes a color, because a page may use it.', 'liteforge-site-tools' ) }</p>
			{ state.palettes.length > 0 && (
				<ul className="lfst-brand-palettes">
					{ state.palettes.map( ( palette ) => (
						<li key={ palette.id }>
							<div><strong>{ palette.name }</strong> { palette.current && <em>{ __( 'In use', 'liteforge-site-tools' ) }</em> }</div>
							<span className="lfst-brand-strip" aria-hidden="true">{ [ ...palette.theme, ...palette.custom ].map( ( c, i ) => <span key={ i } style={ { background: c.color } } /> ) }</span>
							<div>
								<Button __next40pxDefaultSize variant="tertiary" disabled={ busy } aria-label={ sprintf( /* translators: %s: palette name. */ __( 'Preview %s', 'liteforge-site-tools' ), palette.name ) } onClick={ () => preview( palette ) }>{ __( 'Preview', 'liteforge-site-tools' ) }</Button>
								<Button __next40pxDefaultSize variant="secondary" disabled={ busy || palette.current } accessibleWhenDisabled aria-label={ sprintf( /* translators: %s: palette name. */ __( 'Use %s', 'liteforge-site-tools' ), palette.name ) } onClick={ async () => { if ( await run( `/palettes/${ palette.id }/use`, { base: state.base }, __( 'The site now uses this palette.', 'liteforge-site-tools' ) ) ) setDraft( null ); } }>{ __( 'Use', 'liteforge-site-tools' ) }</Button>
								<Button __next40pxDefaultSize variant="tertiary" isDestructive disabled={ busy } aria-label={ sprintf( /* translators: %s: palette name. */ __( 'Delete %s', 'liteforge-site-tools' ), palette.name ) } onClick={ () => window.confirm( sprintf( /* translators: %s: palette name. */ __( 'Delete the palette “%s”? The colors of the site do not change.', 'liteforge-site-tools' ), palette.name ) ) && run( `/palettes/${ palette.id }`, null, __( 'Palette deleted.', 'liteforge-site-tools' ), 'DELETE' ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
							</div>
						</li>
					) ) }
				</ul>
			) }
			<form className="lfst-brand-inline" onSubmit={ async ( e ) => { e.preventDefault(); if ( await run( '/palettes', { name, ...payload( colors ) }, __( 'Palette saved.', 'liteforge-site-tools' ) ) ) setName( '' ); } }>
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name of a new palette', 'liteforge-site-tools' ) } help={ draft ? __( 'Saves the colors above, including changes that are not on the site yet.', 'liteforge-site-tools' ) : __( 'Saves the colors above. An existing palette with this name is replaced.', 'liteforge-site-tools' ) } value={ name } maxLength={ 60 } onChange={ setName } />
				<Button __next40pxDefaultSize variant="secondary" type="submit" disabled={ busy || ! name.trim() || ! ready } accessibleWhenDisabled>{ __( 'Save palette', 'liteforge-site-tools' ) }</Button>
			</form>
		</section>
	);
}

/** Names of the harmonies, for the message after a shuffle. */
const HARMONY = {
	complementary: __( 'opposite colors', 'liteforge-site-tools' ),
	analogous: __( 'neighboring colors', 'liteforge-site-tools' ),
	triadic: __( 'three colors spread evenly', 'liteforge-site-tools' ),
	split: __( 'one color and the two beside its opposite', 'liteforge-site-tools' ),
	monochrome: __( 'shades of one color', 'liteforge-site-tools' ),
};

/** Key of a colour in lists and while shuffling. A new colour has no slug yet. */
const keyOf = ( color, index ) => color.slug || `new-${ index }`;

/**
 * Works out what the colours of the site are for.
 *
 * @param {Object} state Everything the screen shows.
 * @return {{ design: Array, roles: Object, order: string[], use: Function }} Colours of the design, slug by role, slugs in
 *         the order of the palette, and a function that finds where a set of colours is used.
 */
function readDesign( state ) {
	const { basics, colors } = state;
	const vars = variables( colors, colors.defaults );
	const design = [ ...colors.theme, ...colors.removed.filter( ( c ) => c.origin === 'theme' ) ].map( ( c ) => ( { slug: c.slug, color: hexOf( c.originalColor || c.color, vars, basics.text ) } ) );
	/** Slug or colour of each main part of a page. */
	const use = ( set ) => Object.fromEntries( [ 'text', 'background', 'heading', 'link', 'buttonText', 'buttonBackground' ].map( ( part ) => {
		const name = /^var\((.+)\)$/.exec( basics[ part ] )?.[ 1 ];
		return [ part, ( name && behind( name, set )?.slug ) || hexOf( basics[ part ], vars, basics.text ) ];
	} ) );
	const roles = findRoles( design, use( colors ) );
	return { design, roles, order: sort( design, roles ).map( ( c ) => c.slug ), use };
}

/** The tab with the colours of the site. */
export function Colors( { state, draft, setDraft, run, busy } ) {
	const [ live, setLive ] = useState( false );
	const [ locks, setLocks ] = useState( [] );
	const [ past, setPast ] = useState( [] );
	const [ said, setSaid ] = useState( '' );
	const status = useRef();
	const colors = draft || state.colors;
	const vars = variables( colors, state.colors.defaults );
	const { basics } = state;
	const { design, roles, order, use } = useMemo( () => readDesign( state ), [ state ] );
	const ready = [ ...colors.theme, ...colors.custom ].every( ( c ) => c.name.trim() && isColor( c.color ) );
	const saved = [ ...colors.theme, ...colors.custom ].filter( ( c ) => c.slug );
	const groups = group( [ ...colors.theme ].sort( ( a, b ) => order.indexOf( a.slug ) - order.indexOf( b.slug ) ), roles );
	const titles = {
		brand: __( 'Brand', 'liteforge-site-tools' ),
		page: __( 'Page', 'liteforge-site-tools' ),
		text: __( 'Text and lines', 'liteforge-site-tools' ),
		extra: __( 'Other colors', 'liteforge-site-tools' ),
	};
	// Steps back belong to the version of the styles they started from.
	useEffect( () => setPast( [] ), [ state.base ] );

	/** Shows a message and moves the focus to it, because the button that was pressed is gone. */
	const tell = ( text ) => {
		setSaid( text );
		status.current?.focus();
	};
	/** Replaces one colour in the draft. */
	const change = ( list, old ) => ( color ) => setDraft( { ...colors, [ list ]: colors[ list ].map( ( c ) => ( c === old ? color : c ) ) } );
	/** Takes a colour out of the draft, with the slug of its replacement. */
	const remove = ( list, color ) => ( slug ) => {
		const by = saved.find( ( c ) => c.slug === slug );
		const removed = by ? [ ...colors.removed, { ...color, origin: list, by: by.var, isNew: true } ] : colors.removed;
		setDraft( { ...colors, [ list ]: colors[ list ].filter( ( c ) => c !== color ), removed } );
		tell( by ? sprintf( /* translators: 1: removed color, 2: color that replaces it. */ __( '%1$s was removed. %2$s takes its place when you save.', 'liteforge-site-tools' ), color.name, by.name ) : sprintf( /* translators: %s: color name. */ __( '%s was removed.', 'liteforge-site-tools' ), color.name ) );
	};
	/** Puts a removed colour back into the draft. */
	const restore = ( color ) => {
		const { origin, by, isNew, ...own } = color;
		setDraft( { ...colors, [ origin ]: [ ...colors[ origin ], own ], removed: colors.removed.filter( ( c ) => c !== color ) } );
		tell( sprintf( /* translators: %s: color name. */ __( '%s is back in the palette.', 'liteforge-site-tools' ), color.name ) );
	};
	/** Makes a new set of colours in the draft. */
	const mix = () => {
		const now = [ ...colors.theme, ...colors.custom ].map( ( c, i ) => ( { slug: keyOf( c, i ), color: hexOf( c.color, vars, basics.text ) } ) );
		/** Slug that stands for another one in this draft. */
		const at = ( slug ) => behind( [ ...colors.theme, ...colors.removed ].find( ( c ) => c.slug === slug )?.var, colors )?.slug || slug;
		const result = shuffle( { design, colors: now, roles: Object.fromEntries( Object.entries( roles ).map( ( [ role, slug ] ) => [ role, at( slug ) ] ) ), use: use( colors ), locked: locks } );
		/** Gives a colour its new value. */
		const paint = ( from ) => ( c, i ) => ( { ...c, color: result.colors[ keyOf( c, from + i ) ] || c.color } );
		setPast( [ ...past.slice( -19 ), draft ] );
		setDraft( { ...colors, theme: colors.theme.map( paint( 0 ) ), custom: colors.custom.map( paint( colors.theme.length ) ), preview: '' } );
		setSaid( sprintf( /* translators: %s: kind of palette, for example "opposite colors". */ __( 'New palette: %s.', 'liteforge-site-tools' ), HARMONY[ result.harmony ] ) + ( result.failed.length ? ' ' + __( 'Some text is still hard to read, because locked or fixed colors do not go together. See “Can everyone read it?” below.', 'liteforge-site-tools' ) : '' ) );
	};
	/** Goes back to the colours before the last shuffle. */
	const stepBack = () => {
		setDraft( past[ past.length - 1 ] );
		setPast( past.slice( 0, -1 ) );
		tell( __( 'These are the colors from before the last shuffle.', 'liteforge-site-tools' ) );
	};
	/** Puts the colours of the design in the draft. Own colours stay. */
	const reset = () => {
		const { theme, custom, removed } = colors;
		const back = removed.filter( ( c ) => c.origin === 'theme' ).map( ( { origin, by, isNew, ...own } ) => own );
		setDraft( { theme: [ ...theme, ...back ].map( ( c ) => ( c.originalColor ? { ...c, name: c.originalName, color: c.originalColor } : c ) ), custom, removed: removed.filter( ( c ) => c.origin === 'custom' ) } );
		setSaid( __( 'These are the colors of the design. Your own colors stay.', 'liteforge-site-tools' ) );
	};
	const isDesign = ! colors.removed.some( ( c ) => c.origin === 'theme' ) && colors.theme.every( ( c ) => ! c.originalColor || ( c.color === c.originalColor && c.name === c.originalName ) );
	/** Saves the draft to the site. */
	const save = async () => {
		const removed = colors.removed.filter( ( c ) => c.isNew ).map( ( c ) => ( { slug: c.slug, by: behind( c.var, colors ).slug } ) );
		if ( await run( '/colors', { ...payload( colors ), removed, base: state.base }, __( 'Colors saved. The site and the site editor use them now.', 'liteforge-site-tools' ) ) ) {
			setDraft( null );
			setSaid( '' );
		}
	};
	/** One colour with everything that can be done to it. */
	const row = ( list ) => ( color ) => {
		const key = keyOf( color, [ ...colors.theme, ...colors.custom ].indexOf( color ) );
		return <ColorRow key={ key } color={ color } vars={ vars } text={ basics.text } choices={ saved.filter( ( c ) => c !== color ) } locked={ locks.includes( key ) } onLock={ () => setLocks( locks.includes( key ) ? locks.filter( ( k ) => k !== key ) : [ ...locks, key ] ) } onChange={ change( list, color ) } onRemove={ remove( list, color ) } />;
	};
	const pair = mainPairs( design, roles, use( state.colors ) ).find( ( p ) => p.id === 'surface' );
	/** Value of one side of the pair of a card. */
	const side = ( slug ) => slug.startsWith( '#' ) ? slug : `var(${ [ ...colors.theme, ...colors.custom, ...colors.removed ].find( ( c ) => c.slug === slug )?.var })`;
	const card = pair && { color: side( pair.text ), background: side( pair.background ) };
	return (
		<>
			<h3>{ sprintf( /* translators: %s: theme name. */ __( 'Colors of %s', 'liteforge-site-tools' ), state.theme ) }</h3>
			<p>{ __( 'A change here applies everywhere the color is used. The site editor shows the same values under Styles.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-brand-tools">
				<Button __next40pxDefaultSize variant="secondary" disabled={ busy || ! ready || ! saved.length } accessibleWhenDisabled onClick={ mix }>{ __( 'Shuffle', 'liteforge-site-tools' ) }</Button>
				{ past.length > 0 && <Button __next40pxDefaultSize variant="tertiary" disabled={ busy } onClick={ stepBack }>{ __( 'Previous colors', 'liteforge-site-tools' ) }</Button> }
				<Button __next40pxDefaultSize variant="tertiary" disabled={ busy || isDesign } accessibleWhenDisabled onClick={ reset }>{ __( 'Back to the design’s colors', 'liteforge-site-tools' ) }</Button>
			</div>
			<p className="description">{ __( 'Shuffle makes a new set that fits together and keeps text readable. Locked colors stay. Nothing changes on the site until you save.', 'liteforge-site-tools' ) }</p>
			<p role="status" tabIndex={ -1 } ref={ status }>{ said }</p>
			{ ! colors.theme.length && <p>{ __( 'This theme has no colors of its own. You can add colors below.', 'liteforge-site-tools' ) }</p> }
			{ Object.keys( titles ).filter( ( id ) => groups[ id ].length ).map( ( id ) => (
				<div key={ id } role="group" aria-labelledby={ `lfst-brand-${ id }` }>
					<h4 id={ `lfst-brand-${ id }` }>{ titles[ id ] }</h4>
					<ul className="lfst-brand-colors">{ groups[ id ].map( row( 'theme' ) ) }</ul>
				</div>
			) ) }
			<h3>{ __( 'Your own colors', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'They appear next to the theme colors in the editor.', 'liteforge-site-tools' ) }</p>
			<ul className="lfst-brand-colors">{ colors.custom.map( row( 'custom' ) ) }</ul>
			<Button __next40pxDefaultSize variant="secondary" disabled={ colors.custom.length >= 60 } onClick={ () => setDraft( { ...colors, custom: [ ...colors.custom, { slug: '', name: sprintf( /* translators: %d: number. */ __( 'Color %d', 'liteforge-site-tools' ), colors.custom.length + 1 ), color: '#3858e9' } ] } ) }>{ __( 'Add a color', 'liteforge-site-tools' ) }</Button>
			{ colors.removed.length > 0 && (
				<>
					<h3>{ __( 'Removed colors', 'liteforge-site-tools' ) }</h3>
					<p>{ __( 'Another color takes their place on the site. The editor no longer offers them.', 'liteforge-site-tools' ) }</p>
					<ul className="lfst-brand-palettes">
						{ colors.removed.map( ( color ) => (
							<li key={ color.slug }>
								<span>{ sprintf( /* translators: 1: removed color, 2: color that replaces it. */ __( '%1$s, replaced by %2$s', 'liteforge-site-tools' ), color.name, behind( color.var, colors )?.name || color.by ) }</span>
								<Button __next40pxDefaultSize variant="tertiary" disabled={ busy } aria-label={ sprintf( /* translators: %s: color name. */ __( 'Bring back %s', 'liteforge-site-tools' ), color.name ) } onClick={ () => restore( color ) }>{ __( 'Bring back', 'liteforge-site-tools' ) }</Button>
							</li>
						) ) }
					</ul>
				</>
			) }

			<div className="lfst-brand-save">
				<Button __next40pxDefaultSize variant="primary" isBusy={ busy } disabled={ ! draft || busy || ! ready } accessibleWhenDisabled onClick={ save }>{ __( 'Save colors', 'liteforge-site-tools' ) }</Button>
				{ draft && <Button __next40pxDefaultSize variant="tertiary" disabled={ busy } onClick={ () => { setDraft( null ); setPast( [] ); setSaid( '' ); } }>{ __( 'Discard changes', 'liteforge-site-tools' ) }</Button> }
				<span role="status">{ draft && ( draft.preview ? sprintf( /* translators: %s: palette name. */ __( 'You are previewing “%s”. The site has not changed.', 'liteforge-site-tools' ), draft.preview ) : __( 'Not saved yet. The site has not changed.', 'liteforge-site-tools' ) ) }</span>
			</div>

			<h3>{ __( 'Preview', 'liteforge-site-tools' ) }</h3>
			<Sample basics={ basics } vars={ vars } card={ card } />
			<p><Button __next40pxDefaultSize variant="secondary" aria-expanded={ live } onClick={ () => setLive( ! live ) }>{ live ? __( 'Hide the home page', 'liteforge-site-tools' ) : __( 'Show on the home page', 'liteforge-site-tools' ) }</Button></p>
			{ live && <PagePreview url={ state.urls.home } vars={ vars } /> }

			<Contrast base={ state.base } basics={ basics } colors={ colors } vars={ vars } />
			<Palettes state={ state } colors={ colors } draft={ draft } setDraft={ setDraft } run={ run } busy={ busy } ready={ ready } />
		</>
	);
}
