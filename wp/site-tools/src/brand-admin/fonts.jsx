/* @jsxRuntime classic */
import { Button, CheckboxControl, FormFileUpload, SelectControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const WEIGHTS = [
	{ value: '100', label: __( 'Thin (100)', 'liteforge-site-tools' ) },
	{ value: '200', label: __( 'Extra light (200)', 'liteforge-site-tools' ) },
	{ value: '300', label: __( 'Light (300)', 'liteforge-site-tools' ) },
	{ value: '400', label: __( 'Regular (400)', 'liteforge-site-tools' ) },
	{ value: '500', label: __( 'Medium (500)', 'liteforge-site-tools' ) },
	{ value: '600', label: __( 'Semi bold (600)', 'liteforge-site-tools' ) },
	{ value: '700', label: __( 'Bold (700)', 'liteforge-site-tools' ) },
	{ value: '800', label: __( 'Extra bold (800)', 'liteforge-site-tools' ) },
	{ value: '900', label: __( 'Black (900)', 'liteforge-site-tools' ) },
	{ value: '100 900', label: __( 'Variable font (all in one file)', 'liteforge-site-tools' ) },
];
const EMPTY = { name: '', weight: '400', style: 'normal', fallback: 'sans-serif', licence: false };
const loaded = new Set();

/**
 * Makes a font of the site available on this screen under a name of its own.
 *
 * @param {Object|undefined} font Font.
 */
function loadFont( font ) {
	// A font gets more files when a person uploads another thickness.
	const key = font && `${ font.slug } ${ font.faces.length }`;
	if ( ! font || font.remote || loaded.has( key ) ) return;
	loaded.add( key );
	for ( const face of font.faces ) {
		if ( ! face.files.length ) continue;
		const source = face.files.map( ( file ) => `url("${ encodeURI( decodeURI( file ) ) }")` ).join( ', ' );
		document.fonts.add( new window.FontFace( `lfst-${ font.slug }`, source, { weight: face.weight, style: face.style } ) );
	}
}

/**
 * Guesses the details of a font from its file name.
 *
 * @param {string} file File name.
 * @return {Object} Name, weight and style.
 */
function guess( file ) {
	const base = file.replace( /\.\w+$/, '' );
	const weights = [ [ /thin|hairline/i, '100' ], [ /(extra|ultra)[-_ ]?light/i, '200' ], [ /(semi|demi)[-_ ]?bold/i, '600' ], [ /(extra|ultra)[-_ ]?bold/i, '800' ], [ /variable|\bvf\b|wght/i, '100 900' ], [ /light/i, '300' ], [ /medium/i, '500' ], [ /black|heavy/i, '900' ], [ /bold/i, '700' ] ];
	return {
		name: base.split( /[-_[]/ )[ 0 ].replace( /([a-z])([A-Z])/g, '$1 $2' ).replace( /[^\p{L}\p{N} .+]/gu, '' ).trim().slice( 0, 60 ),
		weight: weights.find( ( [ pattern ] ) => pattern.test( base ) )?.[ 1 ] || '400',
		style: /italic|oblique/i.test( base ) ? 'italic' : 'normal',
	};
}

/** Form that installs a font file. */
function Upload( { state, run, busy } ) {
	const [ file, setFile ] = useState( null );
	const [ values, setValues ] = useState( EMPTY );
	const [ problem, setProblem ] = useState( '' );
	/** Handler that changes one value. */
	const set = ( key ) => ( value ) => setValues( { ...values, [ key ]: value } );
	/** Checks that the browser can read the file before it is sent. */
	const choose = async ( chosen ) => {
		setFile( null );
		setProblem( '' );
		if ( ! chosen ) return;
		if ( chosen.size > state.fonts.maxUpload ) {
			setProblem( sprintf( /* translators: %d: size in megabytes. */ __( 'This server accepts files up to %d MB.', 'liteforge-site-tools' ), Math.floor( state.fonts.maxUpload / 1048576 ) ) );
			return;
		}
		try {
			await new window.FontFace( 'lfst-check', await chosen.arrayBuffer() ).load();
		} catch {
			setProblem( sprintf( /* translators: %s: file name. */ __( '%s is not a font file, or it is damaged. Choose a file that ends in .woff2, .woff, .ttf or .otf.', 'liteforge-site-tools' ), chosen.name ) );
			return;
		}
		setFile( chosen );
		setValues( { ...values, ...guess( chosen.name ), licence: false } );
	};
	/** Sends the file. */
	const send = async ( event ) => {
		event.preventDefault();
		const form = new window.FormData();
		Object.entries( values ).forEach( ( [ key, value ] ) => form.append( key, value ) );
		form.append( 'file', file );
		if ( await run( '/fonts/upload', form, sprintf( /* translators: %s: font name. */ __( '%s is installed. Choose it above to use it.', 'liteforge-site-tools' ), values.name ) ) ) {
			setFile( null );
			setValues( EMPTY );
		}
	};
	return (
		<section>
			<h3>{ __( 'Upload a font', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'The font is stored on this site and no other website is contacted. Upload one file for each thickness and style you need. WOFF2 files are the smallest.', 'liteforge-site-tools' ) }</p>
			<FormFileUpload __next40pxDefaultSize variant="secondary" accept=".woff2,.woff,.ttf,.otf" onChange={ ( e ) => { choose( e.target.files[ 0 ] ); e.target.value = ''; } }>{ __( 'Choose font file', 'liteforge-site-tools' ) }</FormFileUpload>
			<p role="alert" className="lfst-brand-problem">{ problem }</p>
			{ file && (
				<form className="lfst-form" onSubmit={ send }>
					<p>{ file.name }</p>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name of the font', 'liteforge-site-tools' ) } help={ __( 'Use the same name for all files of one font.', 'liteforge-site-tools' ) } value={ values.name } maxLength={ 60 } required onChange={ set( 'name' ) } />
					<div className="lfst-brand-columns">
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Thickness', 'liteforge-site-tools' ) } value={ values.weight } options={ WEIGHTS } onChange={ set( 'weight' ) } />
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Style', 'liteforge-site-tools' ) } value={ values.style } options={ [ { value: 'normal', label: __( 'Upright', 'liteforge-site-tools' ) }, { value: 'italic', label: __( 'Italic', 'liteforge-site-tools' ) } ] } onChange={ set( 'style' ) } />
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'While it loads, show', 'liteforge-site-tools' ) } value={ values.fallback } options={ [ { value: 'sans-serif', label: __( 'A font without serifs', 'liteforge-site-tools' ) }, { value: 'serif', label: __( 'A font with serifs', 'liteforge-site-tools' ) }, { value: 'monospace', label: __( 'A typewriter font', 'liteforge-site-tools' ) }, { value: 'cursive', label: __( 'A handwriting font', 'liteforge-site-tools' ) } ] } onChange={ set( 'fallback' ) } />
					</div>
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'I have a licence that allows this font on a website', 'liteforge-site-tools' ) } help={ __( 'A font that came with a computer or a design program usually may not be used on a website. Check the licence of the font.', 'liteforge-site-tools' ) } checked={ values.licence } onChange={ set( 'licence' ) } />
					<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! values.licence || ! values.name.trim() } accessibleWhenDisabled>{ __( 'Install font', 'liteforge-site-tools' ) }</Button>
				</form>
			) }
		</section>
	);
}

/** The tab with the fonts of the site. */
export function Fonts( { state, run, busy } ) {
	const { fonts } = state;
	const [ choice, setChoice ] = useState( { text: fonts.text, heading: fonts.heading } );
	useEffect( () => setChoice( { text: fonts.text, heading: fonts.heading } ), [ state.base ] );
	const bySlug = Object.fromEntries( fonts.list.map( ( f ) => [ f.slug, f ] ) );
	const usable = fonts.list.filter( ( f ) => ! f.remote );
	const remote = fonts.list.filter( ( f ) => f.remote );
	const text = bySlug[ choice.text || fonts.themeText ];
	const heading = bySlug[ choice.heading || fonts.themeHeading ] || text;
	useEffect( () => { loadFont( text ); loadFont( heading ); }, [ text, heading ] );
	/** Options of a font list, with the font of the theme first. */
	const options = ( own ) => [
		{ value: '', label: own ? sprintf( /* translators: %s: font name. */ __( 'As in the theme (%s)', 'liteforge-site-tools' ), bySlug[ own ]?.name || own ) : __( 'As in the theme', 'liteforge-site-tools' ) },
		...usable.map( ( f ) => ( { value: f.slug, label: f.source === 'theme' ? f.name : sprintf( /* translators: %s: font name. */ __( '%s (installed)', 'liteforge-site-tools' ), f.name ) } ) ),
	];
	/** CSS font family for the sample. */
	const family = ( font ) => ( font ? `"lfst-${ font.slug }", ${ font.css }` : undefined );
	const changed = choice.text !== fonts.text || choice.heading !== fonts.heading;
	return (
		<>
			<h3>{ __( 'Fonts of the site', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Choose from the fonts of the theme and the fonts installed on this site. A block that has a font of its own keeps it.', 'liteforge-site-tools' ) }</p>
			<form className="lfst-form" onSubmit={ ( e ) => { e.preventDefault(); run( '/fonts', { ...choice, base: state.base }, __( 'Fonts saved. The site and the site editor use them now.', 'liteforge-site-tools' ) ); } }>
				<div className="lfst-brand-columns">
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Headings', 'liteforge-site-tools' ) } value={ choice.heading } options={ options( fonts.themeHeading ) } onChange={ ( value ) => setChoice( { ...choice, heading: value } ) } />
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Text', 'liteforge-site-tools' ) } value={ choice.text } options={ options( fonts.themeText ) } onChange={ ( value ) => setChoice( { ...choice, text: value } ) } />
				</div>
				<div className="lfst-brand-type">
					<p style={ { fontFamily: family( heading ) } }>{ __( 'A heading on your site', 'liteforge-site-tools' ) }</p>
					<p style={ { fontFamily: family( text ) } }>{ __( 'This is how longer text looks. Check letters with accents that you need: é ü ñ ø ç ß ž. And numbers: 0123456789.', 'liteforge-site-tools' ) }</p>
				</div>
				<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! changed } accessibleWhenDisabled>{ __( 'Save fonts', 'liteforge-site-tools' ) }</Button>
			</form>
			{ remote.length > 0 && <p>{ sprintf( /* translators: %s: font names. */ __( 'Not offered, because they are loaded from another website: %s. Upload their files to use them.', 'liteforge-site-tools' ), remote.map( ( f ) => f.name ).join( ', ' ) ) }</p> }
			<Upload state={ state } run={ run } busy={ busy } />
			<p><a href={ state.urls.fonts }>{ __( 'See or delete installed fonts', 'liteforge-site-tools' ) }</a></p>
		</>
	);
}
